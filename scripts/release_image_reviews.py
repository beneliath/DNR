"""Screen deployed inventories and carry forward only verified, unexpired reviews."""
from contextlib import contextmanager, nullcontext
import datetime
import hashlib
import json
from pathlib import Path
import subprocess
import tempfile
import zipfile

import grype_scan
from release_manifest import DIGEST
from security_scans import (UPGRADE_REQUIRED, advisory_failures, fresh_database, image_assignments,
                            inventory_matches, scan_file)

ROOT = Path(__file__).resolve().parents[1]
REGISTER = 'operations/release-image-reviews.json'
API = 'repos/beneliath/DNR/actions'


def validate_reviews(root, reviews, today):
    seen = set()
    for entry in reviews:
        repo = entry['repository']
        if (repo in seen or not entry['owner'].strip() or not entry['findings']
                or not DIGEST.fullmatch(entry['reviewed_image'])
                or not entry['reviewed_image'].startswith(repo + '@')):
            raise ValueError(f'Check the image review identity and owner for {repo}')
        seen.add(repo)
        if datetime.date.fromisoformat(entry['review_by']) < today:
            raise ValueError(f'Image review expired for {repo}. Review current findings before release.')
        if hashlib.sha256((root / entry['dockerfile']).read_bytes()).hexdigest() != entry['dockerfile_sha256']:
            raise ValueError(f'{repo} build recipe changed. Review its new scan before release.')


def download_verified_scan(evidence, dest):
    """Read only a non-expired artifact from the successful deployment's CI run."""
    run_id, commit = str(evidence['ci_run_id']), evidence['commit']
    if not run_id.isdigit():
        raise ValueError('Invalid deployed CI run ID')
    response = subprocess.check_output(['gh', 'api', f'{API}/runs/{run_id}/artifacts'], timeout=60)
    matches = [a for a in json.loads(response)['artifacts']
               if a['name'] == 'release-' + commit and not a['expired']
               and a['workflow_run']['head_sha'] == commit and a['workflow_run']['head_branch'] == 'main']
    if len(matches) != 1:
        raise ValueError('No unique, unexpired release scan. Review candidate images explicitly.')
    artifact = matches[0]
    with dest.open('wb') as out:
        subprocess.run(['gh', 'api', f"{API}/artifacts/{int(artifact['id'])}/zip"],
                       stdout=out, check=True, timeout=180)
    if 'sha256:' + hashlib.sha256(dest.read_bytes()).hexdigest() != artifact.get('digest'):
        raise ValueError('Release scan archive checksum mismatch')


def verified_manifest(archive, evidence):
    manifest = json.loads(archive.read('manifest.json'))
    fingerprint = hashlib.sha256(json.dumps(manifest, sort_keys=True).encode()).hexdigest()
    if (fingerprint != evidence['manifest_sha256'] or manifest['commit'] != evidence['commit']
            or str(manifest['ci_run_id']) != str(evidence['ci_run_id'])
            or manifest['images'] != json.loads(archive.read('images.json'))):
        raise ValueError('Release scan does not match the verified s1 deployment')
    return manifest


def verified_images(archive, evidence, reviews, today):
    """Match the recorded manifest, package scan and bound reviews without extracting files."""
    def read(name):
        return json.loads(archive.read(name + '.json'))

    manifest = verified_manifest(archive, evidence)
    assignments = read('scans/image-advisories')
    images = {}
    for entry in reviews:
        repo = entry['repository']
        kind = repo.rsplit('/', 1)[-1]
        digest = manifest['images'][kind]
        report = read('scans/' + kind + '.vulnerabilities')
        meta = report['Metadata']
        labels = meta['ImageConfig']['config']['Labels']
        if (not DIGEST.fullmatch(digest) or not digest.startswith(repo + '@')
                or entry['version'] != manifest['version']
                or meta['ImageConfig']['architecture'] != 'amd64'
                or labels['org.opencontainers.image.revision'] != manifest['commit']
                or labels['org.opencontainers.image.version'] != manifest['version']
                or entry['os'] != f"{meta['OS']['Family']} {meta['OS']['Name']}"):
            raise ValueError(f'Deployed image identity changed for {repo}')
        bound = {(a['id'], a['package'], a['version'], a['severity']): a for a in assignments
                 if a['image'] == a['digest'] == digest and a['image_id'] == digest.split('@')[1]
                 and a['commit'] == manifest['commit'] and a['owner'] == entry['owner']
                 and a['review_by'] == entry['review_by'] and a['reviewed_image'] == entry['reviewed_image']}
        signed = {(row['id'], package, row['version'], row['severity'])
                  for row in entry['findings'] for package in row['packages']}
        found = {(v['VulnerabilityID'], v['PkgName'], v['InstalledVersion'], v['Severity'])
                 for result in report['Results'] for v in result.get('Vulnerabilities') or []
                 if v['Severity'] in ('HIGH', 'CRITICAL')}
        lookup = {(digest, *key[:3]): a for key, a in bound.items()}
        if not signed or signed != found or signed != set(bound) or any(advisory_failures(report, digest, lookup, today)):
            raise ValueError(f'Review {repo} findings against its scan before release')
        images[repo] = digest
    return images


@contextmanager
def verified_scan(evidence):
    """Keep one private, checksum-verified archive open for both review steps."""
    if not evidence.get('manifest_sha256'):
        raise ValueError('No verified s1 scan reference. Review candidate images explicitly.')
    with tempfile.TemporaryDirectory(prefix='dnr-prior-scan-') as directory:
        file = Path(directory) / 'release.zip'
        download_verified_scan(evidence, file)
        with zipfile.ZipFile(file) as archive:
            yield archive


def verified_sbom(archive, manifest, kind, source):
    """Bind the package list to the qualified image before scanning it."""
    source.write_bytes(archive.read('scans/' + source.name))
    sbom = json.loads(source.read_text())
    meta = json.loads(archive.read(f'scans/{kind}.vulnerabilities.json'))['Metadata']
    labels = {'org.opencontainers.image.revision': manifest['commit'],
              'org.opencontainers.image.version': manifest['version']}
    if meta['ImageConfig']['architecture'] != 'amd64' or not inventory_matches(sbom, meta, labels):
        raise ValueError('Package inventory does not match ' + kind)
    return meta


def grype_rescan(database, digest, meta, directory):
    # A CycloneDX import loses some source package mappings in Grype. Scan the
    # complete immutable image and bind its config and layers to the verified SBOM.
    local = subprocess.run(['docker', 'image', 'inspect', digest], stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, timeout=30)
    if local.returncode:
        subprocess.run(['docker', 'pull', '--quiet', '--platform', 'linux/amd64', digest],
                       check=True, timeout=300)
    with tempfile.TemporaryDirectory(dir=directory) as work:
        image = Path(work) / 'image.tar'
        subprocess.run(['docker', 'image', 'save', '-o', str(image), digest], check=True, timeout=240)
        report = grype_scan.scan(database, image, Path(work) / 'grype.json')
    if any(report['Metadata'][key] != meta[key] for key in ('ImageID', 'DiffIDs')):
        raise ValueError('Grype scan does not match the verified deployment')
    return report


def screen_deployed_images(root, evidence, archive):
    """Re-evaluate the last verified inventories before starting a release notice.

    The old image is evidence for early review only. A new candidate must
    still pass the full image scan, including any newly available upgrades.
    """
    today = datetime.datetime.now(datetime.timezone.utc).date()
    reviews = json.loads((root / REGISTER).read_text())
    validate_reviews(root, reviews, today)
    assignments = image_assignments(root)
    problems = []
    with tempfile.TemporaryDirectory(prefix='dnr-screen-') as directory:
        manifest = verified_manifest(archive, evidence)
        images = manifest['images']
        if (set(images) != {'app', 'ingress', 'database', 'bridge', 'scanner'}
                or {ref: [kind] for kind, ref in images.items()} != json.loads(archive.read('scans/inventory.json'))):
            raise ValueError('Incomplete release image inventory')
        database = fresh_database(directory)
        for kind, digest in images.items():
            if not DIGEST.fullmatch(digest) or not digest.startswith(f'ghcr.io/beneliath/dnr/{kind}@'):
                raise ValueError('Unexpected image identity for ' + kind)
            source = Path(directory) / (kind + '.sbom.json')
            meta = verified_sbom(archive, manifest, kind, source)
            if isinstance(database, grype_scan.Database):
                report = grype_rescan(database, digest, meta, directory)
                meta = report['Metadata']
            else:
                with tempfile.TemporaryFile() as result:
                    scan_file(database, 'sbom', source, 'json', result)
                    result.seek(0)
                    report = json.load(result)
            if not report.get('Results'):
                raise ValueError('No package scan results for ' + kind)
            for entry in reviews:
                if (entry['repository'] != digest.split('@')[0]
                        or entry['os'] != f"{meta['OS']['Family']} {meta['OS']['Name']}"):
                    continue
                for row in entry['findings']:
                    for package in row['packages']:
                        assignments[(digest, row['id'], package, row['version'])] = dict(
                            severity=row['severity'], owner=entry['owner'], review_by=entry['review_by'])
            for finding in advisory_failures(report, digest, assignments, today):
                print('Deployed inventory:', kind, *finding, flush=True)
                # The build upgrades OS packages. The final scan must verify the
                # upgrade on the rebuilt image, never waive a fixable advisory.
                if finding[-1] != UPGRADE_REQUIRED:
                    problems.append(finding)
    if problems:
        raise ValueError('Review newly reported advisories before release preparation')


def prepare(root, evidence, target, *, archive=None):
    """An explicitly reviewed target version is preserved, including during a retry."""
    today = datetime.datetime.now(datetime.timezone.utc).date()
    path = root / REGISTER
    original = path.read_text()
    entries = json.loads(original)
    validate_reviews(root, entries, today)
    pending = [r for r in entries if r['version'] != target]
    if not pending:
        return 0
    if not evidence.get('manifest_sha256'):
        raise ValueError('No verified s1 scan reference. Review candidate images explicitly.')
    deployed = json.loads(subprocess.check_output(
        ['git', 'show', evidence['commit'] + ':' + REGISTER], cwd=root))
    if any(entry not in deployed for entry in pending):
        raise ValueError('Changed image reviews must explicitly identify the target version')
    try:
        with (nullcontext(archive) if archive else verified_scan(evidence)) as scan:
            images = verified_images(scan, evidence, pending, today)
    except (KeyError, zipfile.BadZipFile, subprocess.TimeoutExpired) as error:
        raise ValueError('Incomplete release scan evidence. Review candidate images explicitly.') from error

    # Preserve the compact formatting and all unrelated fields. Verify the whole
    # result before writing so a package version can never be advanced by accident.
    updated = original
    for entry in pending:
        image = images[entry['repository']]
        updated = updated.replace(json.dumps(entry['reviewed_image']), json.dumps(image))
        updated = updated.replace('    "version": ' + json.dumps(entry['version']) + ',\n',
                                  '    "version": ' + json.dumps(target) + ',\n')
        entry.update(version=target, reviewed_image=image)
    if json.loads(updated) != entries or path.read_text() != original:
        raise ValueError('Image register changed unexpectedly. Review the pending records.')
    path.write_text(updated)
    return len(pending)

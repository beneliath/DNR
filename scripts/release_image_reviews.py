"""Carry forward only verified, unexpired image findings for a version bump."""
import datetime
import hashlib
import json
from pathlib import Path
import subprocess
import tempfile
import zipfile

from release_manifest import DIGEST
from security_scans import advisory_failures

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


def verified_images(archive, evidence, reviews, today):
    """Match the recorded manifest, package scan and bound reviews without extracting files."""
    def read(name):
        return json.loads(archive.read(name + '.json'))

    manifest = read('manifest')
    fingerprint = hashlib.sha256(json.dumps(manifest, sort_keys=True).encode()).hexdigest()
    if (fingerprint != evidence['manifest_sha256'] or manifest['commit'] != evidence['commit']
            or str(manifest['ci_run_id']) != str(evidence['ci_run_id'])
            or manifest['images'] != read('images')):
        raise ValueError('Release scan does not match the verified s1 deployment')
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


def prepare(root, evidence, target):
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
    with tempfile.TemporaryDirectory(prefix='dnr-prior-scan-') as directory:
        file = Path(directory) / 'release.zip'
        try:
            download_verified_scan(evidence, file)
            with zipfile.ZipFile(file) as archive:
                images = verified_images(archive, evidence, pending, today)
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

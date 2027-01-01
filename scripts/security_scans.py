#!/usr/bin/env python3
"""Scan tracked files, immutable release candidates or exact deployed Docker image IDs."""
import argparse
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
import tempfile

from ci_fetch import fetch, transient
import grype_scan

ROOT = Path(__file__).resolve().parents[1]
SCANNER = 'aquasec/trivy@sha256:62b1e65e8869bc4b4c6aa4fa2b21595256c7c2f6018a9d9ad61caf87187c1969'
DIGEST = re.compile(r'(?:[a-zA-Z0-9./:_-]+@)?sha256:[0-9a-f]{64}')
UPGRADE_REQUIRED = 'upgrade required'


def output(*args):
    return subprocess.check_output(args, cwd=ROOT, text=True, timeout=90).strip()


def tracked_secrets():
    # Export the index without .git, ignored runtime files or deployment credentials.
    with tempfile.TemporaryDirectory(prefix='moed-index-') as directory:
        checkout = Path(directory) / 'tracked'
        checkout.mkdir()
        subprocess.run(['git', 'checkout-index', '--all', '--prefix=' + str(checkout) + '/'], cwd=ROOT, check=True)
        report = Path(directory) / 'results.json'
        with report.open('wb') as stream:
            subprocess.run(['docker', 'run', '--rm', '--network', 'none', '--read-only',
                            '--tmpfs', '/tmp:rw,noexec,nosuid,size=128m', '-e', 'TRIVY_CACHE_DIR=/tmp/trivy',
                            '-v', str(checkout) + ':/tracked:ro', SCANNER, 'fs', '--scanners', 'secret',
                            '--skip-version-check', '--format', 'json', '/tracked'], stdout=stream, check=True)
        # Never log matched bytes, even on a pull request.
        hits = [(r['Target'], s['RuleID'], s['StartLine']) for r in json.loads(report.read_text())['Results']
                for s in r.get('Secrets') or []]
        for path, rule, line in hits:
            print(f'{path!r} line {line} matched {rule}')
        if hits:
            raise ValueError('Review tracked-file secret findings before release')
        print('Tracked-file secret scan passed.')


def deployed_images(project):
    from recovery_accounts import account_directory
    inventory = {}
    for account in account_directory(ROOT, project, ready_only=True):
        project_name = account['project']
        ids = output('docker', 'ps', '-aq', '--filter', 'label=com.docker.compose.project=' + project_name,
                     '--filter', 'label=com.docker.compose.oneoff=False').split()
        if not ids:
            raise ValueError('Missing deployment inventory for ' + project_name)
        # Image is the immutable local config digest, even if a tag has moved.
        rows = output('docker', 'inspect', '--format',
            '{{.Image}} {{index .Config.Labels "com.docker.compose.service"}}', *ids)
        for row in rows.splitlines():
            image, service = row.split()
            if not DIGEST.fullmatch(image):
                raise ValueError('Expected a Docker image ID')
            inventory.setdefault(image, []).append(project_name + '/' + service)
    if not inventory:
        raise ValueError('No deployed images discovered')
    return inventory


def release_images():
    images = {(ROOT / 'release' / (kind + '.digest')).read_text().strip(): [kind]
              for kind in ('app', 'ingress', 'bridge', 'database', 'scanner')}
    if len(images) != 5:
        raise ValueError('Incomplete release image inventory')
    return images


def bind_release_reviews(reviews, image, metadata, os_info, commit, version):
    """Resolve a reviewed package list to this build's immutable ID and repository digest."""
    labels = metadata['Config'].get('Labels') or {}
    if (labels.get('org.opencontainers.image.revision') != commit or
            labels.get('org.opencontainers.image.version') != version or
            metadata.get('Architecture') != 'amd64'):
        return
    for review in reviews:
        repo = review['repository']
        recipe = ROOT / review['dockerfile']
        if (review['version'] != version or
                review['os'] != f"{os_info.get('Family')} {os_info.get('Name')}" or
                not DIGEST.fullmatch(review['reviewed_image']) or
                not review['reviewed_image'].startswith(repo + '@') or
                hashlib.sha256(recipe.read_bytes()).hexdigest() != review['dockerfile_sha256']):
            continue
        for ref in metadata.get('RepoDigests') or []:
            if not (ref.startswith(repo + '@') and DIGEST.fullmatch(ref)
                    and image in (ref, metadata['Id'])):
                continue
            for row in review['findings']:
                for package in row['packages']:
                    yield dict(image=image, digest=ref, image_id=metadata['Id'], commit=commit,
                               reviewed_image=review['reviewed_image'], id=row['id'], package=package,
                               version=row['version'], severity=row['severity'],
                               owner=review['owner'], review_by=review['review_by'])


def image_assignments(root):
    entries = json.loads((root / 'operations/image-advisories.json').read_text())
    return {(e['image'], e['id'], e['package'], e['version']): e for e in entries}


def advisory_failures(report, image, assignments, today):
    for result in report['Results']:
        for finding in result.get('Vulnerabilities') or []:
            if finding['Severity'] not in ('HIGH', 'CRITICAL'):
                continue
            key = (finding['VulnerabilityID'], finding['PkgName'], finding['InstalledVersion'])
            if finding.get('FixedVersion'):
                yield (*key, UPGRADE_REQUIRED)
                continue
            assignment = assignments.get((image, *key))
            if (not assignment or assignment.get('severity', finding['Severity']) != finding['Severity']
                    or not assignment.get('owner', '').strip()
                    or datetime.date.fromisoformat(assignment['review_by']) < today):
                yield (*key, 'owner and current review date required')


def verify_scanned_image(archive, metadata, report):
    # Docker may use an OCI index as its image ID. Trivy identifies the config
    # of the selected platform. Verify that config and every filesystem layer.
    with tarfile.open(archive) as saved:
        manifest, = json.load(saved.extractfile('manifest.json'))
        digest = 'sha256:' + hashlib.sha256(saved.extractfile(manifest['Config']).read()).hexdigest()
    if digest != report['Metadata']['ImageID'] or metadata['RootFS']['Layers'] != report['Metadata']['DiffIDs']:
        raise ValueError('Scanned content does not match the selected image')


def trivy_expired(database):
    meta = json.loads((database / 'metadata.json').read_text())
    deadline = datetime.datetime.fromisoformat(meta['NextUpdate'].replace('Z', '+00:00'))
    if not deadline.tzinfo:
        raise ValueError('Trivy database deadline has no timezone')
    return deadline <= datetime.datetime.now(datetime.timezone.utc)


def fresh_database(folder):
    """Choose once, before scanning. Never retry a scan or finding with another engine."""
    cache = Path(folder) / 'trivy'
    cache.mkdir(mode=0o700)
    result = fetch(['docker', 'run', '--rm', '--user', f'{os.getuid()}:{os.getgid()}',
                    '-v', f'{cache}:/cache', '-e', 'TRIVY_CACHE_DIR=/cache', SCANNER,
                    'image', '--download-db-only'])
    if result.returncode:
        if transient(result):
            return grype_scan.download(folder, 'database download unavailable after retries')
        sys.stderr.buffer.write(result.stderr)
        result.check_returncode()
    database = cache / 'db'
    if not (database / 'trivy.db').stat().st_size:
        raise ValueError('Empty vulnerability database')
    if trivy_expired(database):
        return grype_scan.download(folder, 'database is overdue')
    return database


def scan_file(database, kind, source, fmt, stream):
    # The vulnerability DB is read-only. Scanner state and scan results are
    # private to each invocation. Never mount a Docker socket or prior reports.
    if trivy_expired(database):
        raise ValueError('Vulnerability database is due for refresh')
    args = ['docker', 'run', '--rm', '-v', f'{database}:/root/.cache/trivy/db:ro',
            '-v', f'{source}:/scan/{source.name}:ro']
    path = '/scan/' + source.name
    options = ['--skip-db-update', '--format', fmt]
    if kind == 'image':
        args += [SCANNER, 'image', *options, '--input', path, '--scanners', 'vuln']
    elif kind == 'sbom':
        args += ['--network', 'none', SCANNER, 'sbom', *options, '--skip-version-check', path]
    else:
        raise ValueError('Unknown vulnerability scan type')
    subprocess.run(args, stdout=stream, check=True)


def inventory_matches(inventory, metadata, labels=None):
    props = inventory['metadata']['component']['properties']

    def values(key):
        return sorted(p['value'] for p in props if p['name'] == 'aquasecurity:trivy:' + key)

    return (bool(inventory.get('components')) and bool(metadata['DiffIDs'])
            and values('ImageID') == [metadata['ImageID']]
            and values('DiffID') == sorted(metadata['DiffIDs'])
            and all(values('Labels:' + key) == [value] for key, value in (labels or {}).items()))


def grype_inventory(archive, path, metadata):
    # Trivy can still inventory packages offline without consulting its vulnerability DB.
    with path.open('wb') as out:
        subprocess.run(['docker', 'run', '--rm', '--network', 'none', '-v', f'{archive}:/scan/image.tar:ro',
                        SCANNER, 'image', '--offline-scan', '--skip-db-update', '--skip-java-db-update',
                        '--skip-version-check', '--input', '/scan/image.tar', '--format', 'cyclonedx'],
                       stdout=out, check=True, timeout=300)
    labels = metadata['ImageConfig']['config'].get('Labels') or {}
    release_labels = {key: labels[key] for key in ('org.opencontainers.image.revision',
                                                   'org.opencontainers.image.version') if key in labels}
    if not inventory_matches(json.loads(path.read_bytes()), metadata, release_labels):
        raise ValueError('Grype and Trivy inventory identities differ')


def scan_images(inventory, directory):
    directory.mkdir(parents=True, exist_ok=True)
    (directory / 'inventory.json').write_text(json.dumps(inventory, indent=2) + '\n')
    reviews = json.loads((ROOT / 'operations/release-image-reviews.json').read_text())
    commit = output('git', 'rev-parse', 'HEAD')
    version = (ROOT / 'VERSION').read_text().strip()
    assignments = image_assignments(ROOT)
    bound = []
    today = datetime.datetime.now(datetime.timezone.utc).date()
    failed = False
    with tempfile.TemporaryDirectory(prefix='moed-scan-') as folder:
        database = fresh_database(folder)
        archive = Path(folder) / 'image.tar'
        for image, names in inventory.items():
            if not DIGEST.fullmatch(image):
                raise ValueError('Image scan requires an immutable digest')
            name = names[0] if '/' not in names[0] else image.split(':')[-1]
            # Mount only the exported image, never the Docker socket or the reports.
            subprocess.run(['docker', 'image', 'save', '-o', str(archive), image], check=True)
            report_path = directory / (name + '.vulnerabilities.json')
            sbom_path = directory / (name + '.sbom.json')
            if isinstance(database, grype_scan.Database):
                report = grype_scan.scan(database, archive, directory / (name + '.grype.json'))
                grype_inventory(archive, sbom_path, report['Metadata'])
                report_path.write_text(json.dumps(report) + '\n')
            else:
                for path, fmt in [(report_path, 'json'), (sbom_path, 'cyclonedx')]:
                    with path.open('wb') as stream:
                        scan_file(database, 'image', archive, fmt, stream)
                report = json.loads(report_path.read_text())
            metadata = json.loads(output('docker', 'image', 'inspect', image))[0]
            verify_scanned_image(archive, metadata, report)
            for entry in bind_release_reviews(reviews, image, metadata, report['Metadata'].get('OS') or {}, commit, version):
                assignments[(image, entry['id'], entry['package'], entry['version'])] = entry
                bound.append(entry)
            for failure in advisory_failures(report, image, assignments, today):
                failed = True
                print(name, *failure)
            archive.unlink()
    (directory / 'image-advisories.json').write_text(json.dumps(bound, indent=2) + '\n')
    if failed:
        raise ValueError('Image security review required')


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=['release', 'deployed', 'secrets'])
    parser.add_argument('--compose-project', default='moed')
    args = parser.parse_args()
    if args.mode == 'secrets':
        tracked_secrets()
    elif args.mode == 'release':
        scan_images(release_images(), ROOT / 'release/scans')
    else:
        day = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
        scan_images(deployed_images(args.compose_project), Path.home() / '.local/state/moed-scans' / day)


if __name__ == '__main__':
    main()

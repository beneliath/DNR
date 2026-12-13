#!/usr/bin/env python3
"""Scan tracked files, immutable release candidates or exact deployed Docker image IDs."""
import argparse
import datetime
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCANNER = 'aquasec/trivy@sha256:62b1e65e8869bc4b4c6aa4fa2b21595256c7c2f6018a9d9ad61caf87187c1969'
DIGEST = re.compile(r'(?:[a-zA-Z0-9./:_-]+@)?sha256:[0-9a-f]{64}')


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
              for kind in ('app', 'ingress', 'bridge', 'database')}
    scanner = output('docker', 'compose', '--env-file', '/dev/null', '-f', 'docker-compose.yaml',
                     '--profile', 'scanning', 'config', '--images', 'document-scanner')
    if not DIGEST.fullmatch(scanner):
        raise ValueError('Document scanner requires an immutable digest')
    subprocess.run(['docker', 'pull', '--platform', 'linux/amd64', scanner], check=True)
    images[scanner] = ['document-scanner']
    if len(images) != 5:
        raise ValueError('Incomplete release image inventory')
    return images


def advisory_failures(report, image, assignments, today):
    for result in report['Results']:
        for finding in result.get('Vulnerabilities') or []:
            if finding['Severity'] not in ('HIGH', 'CRITICAL'):
                continue
            key = (finding['VulnerabilityID'], finding['PkgName'], finding['InstalledVersion'])
            if finding.get('FixedVersion'):
                yield (*key, 'upgrade required')
                continue
            assignment = assignments.get((image, *key))
            if not assignment or not assignment.get('owner', '').strip() or (
                    datetime.date.fromisoformat(assignment['review_by']) < today):
                yield (*key, 'owner and current review date required')


def scan_images(inventory, directory):
    directory.mkdir(parents=True, exist_ok=True)
    (directory / 'inventory.json').write_text(json.dumps(inventory, indent=2) + '\n')
    entries = json.loads((ROOT / 'operations/image-advisories.json').read_text())
    assignments = {(e['image'], e['id'], e['package'], e['version']): e for e in entries}
    today = datetime.datetime.now(datetime.timezone.utc).date()
    failed = False
    with tempfile.TemporaryDirectory(prefix='moed-scan-') as folder:
        archive = Path(folder) / 'image.tar'
        for image, names in inventory.items():
            if not DIGEST.fullmatch(image):
                raise ValueError('Image scan requires an immutable digest')
            name = names[0] if '/' not in names[0] else image.split(':')[-1]
            # Mount only the exported image, never the Docker socket or the reports.
            subprocess.run(['docker', 'image', 'save', '-o', str(archive), image], check=True)
            for kind, fmt in [('vulnerabilities', 'json'), ('sbom', 'cyclonedx')]:
                path = directory / (name + '.' + kind + '.json')
                with path.open('wb') as stream:
                    subprocess.run(['docker', 'run', '--rm', '-v', folder + ':/scan:ro', SCANNER, 'image',
                        '--input', '/scan/image.tar', '--scanners', 'vuln', '--format', fmt], stdout=stream, check=True)
            report = json.loads((directory / (name + '.vulnerabilities.json')).read_text())
            for failure in advisory_failures(report, image, assignments, today):
                failed = True
                print(name, *failure)
            archive.unlink()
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

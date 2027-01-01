"""Offline Grype qualification of immutable Docker exports when Trivy data is unavailable."""
import base64
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
from urllib.parse import parse_qs, urlsplit

from ci_fetch import fetch


VERSION = '0.124.0'
IMAGE = 'anchore/grype@sha256:4a04a5aa499cf7b31034a7a64adc098d642ab35b76535db878503dfacf8e9a77'
MAX_AGE = timedelta(hours=24)
PROVIDERS = {'debian': 'debian', 'ubuntu': 'ubuntu', 'alpine': 'alpine', 'oraclelinux': 'oracle'}


@dataclass(frozen=True)
class Database:
    cache: Path
    status: dict


def check_status(status):
    built = datetime.fromisoformat(status['built'].replace('Z', '+00:00'))
    if (status['valid'] is not True or not built.tzinfo
            or not timedelta(0) <= datetime.now(timezone.utc) - built < MAX_AGE
            or not re.fullmatch(r'v6\.\d+\.\d+', status['schemaVersion'])
            or not re.fullmatch(r'https://grype\.anchore\.io/databases/v6/[\w.:-]+\.tar\.zst'
                                r'\?checksum=sha256%3A[0-9a-f]{64}', status['from'])):
        raise ValueError('Grype needs a valid, current Anchore database with a checksum')


def container(cache, *, update=False):
    args = ['docker', 'run', '--rm', '--read-only', '--user', f'{os.getuid()}:{os.getgid()}',
            '-e', 'GRYPE_DB_CACHE_DIR=/cache', '-e', 'GRYPE_CHECK_FOR_APP_UPDATE=false',
            '-e', 'GRYPE_DB_VALIDATE_BY_HASH_ON_START=true', '-e', 'GRYPE_DB_VALIDATE_AGE=true',
            '-e', 'GRYPE_DB_MAX_ALLOWED_BUILT_AGE=24h']
    if update:
        return args + ['--tmpfs', '/tmp:rw,noexec,nosuid,mode=1777,size=512m', '-v', f'{cache}:/cache']
    return args + ['--network', 'none', '-e', 'GRYPE_DB_AUTO_UPDATE=false', '-v', f'{cache}:/cache:ro']


def download(folder, reason):
    print(f'Trivy {reason}. Qualifying Grype {VERSION} with fresh Anchore data.', flush=True)
    cache = Path(folder) / 'grype'
    cache.mkdir(mode=0o700)
    result = fetch(container(cache, update=True) + [IMAGE, 'db', 'update'], timeout=420)
    if result.returncode:
        raise ValueError('Grype database update failed: ' + result.stderr.decode(errors='replace')[-500:])
    status = json.loads(subprocess.check_output(container(cache) + [IMAGE, 'db', 'status', '-o', 'json'],
                                                timeout=120))
    check_status(status)
    print(f"Grype database validated, built {status['built']}.", flush=True)
    return Database(cache, status)


# Oracle's security-validation channel uses epoch 10. Its RPMs are not
# upgrades for BaseOS. Each entry pairs one exact other-channel build with
# the standard errata covering all its CVEs (see docs/security-hardening.md).
ORACLE_FIPS = {
    'ELSA-2026-50075': ('10:3.5.1-7.0.1.el9_7_fips', ['ELSA-2026-1473']),
    'ELSA-2026-500448': ('10:3.5.8-2.0.1.el9_8_fips', ['ELSA-2026-77396']),
    'ELSA-2026-500743': ('10:3.5.10-1.0.1.el9_9_fips', ['ELSA-2026-111466']),
    'ELSA-2026-50346': ('10:3.8.10-4.el9_8_fips', ['ELSA-2026-4188', 'ELSA-2026-20612']),
}


def oracle_baseos_errata(match, distro, architecture):
    v, rpm = match['vulnerability'], match['artifact']
    if (v['id'] not in ORACLE_FIPS or architecture != 'amd64'
            or (distro['name'], distro['version']) != ('oraclelinux', '9.9')
            or v.get('namespace') != 'oracle:distro:oraclelinux:9'
            or v.get('dataSource') != f"https://linux.oracle.com/errata/{v['id']}.html"
            or v['severity'] != 'High' or rpm.get('type') != 'rpm'):
        return
    other, errata = ORACLE_FIPS[v['id']]
    if v['fix']['state'] != 'fixed' or v['fix']['versions'] != [other]:
        return
    qualifiers = parse_qs(urlsplit(rpm.get('purl', '')).query)
    if qualifiers.get('arch') != ['x86_64'] or qualifiers.get('distro') != ['ol-9.9']:
        return
    if v['id'] == 'ELSA-2026-50346':
        if (rpm['name'], rpm['version']) == ('gnutls', '3.8.10-10.el9_9'):
            return errata
    elif rpm['name'] in ('openssl', 'openssl-libs') and rpm['version'] == '1:3.5.10-1.0.1.el9_9':
        return errata


def finding(match, distro, architecture):
    vulnerability, package = match['vulnerability'], match['artifact']
    severity = vulnerability['severity'].upper()
    fix = vulnerability['fix']
    versions = fix['versions']
    if (severity not in {'UNKNOWN', 'NEGLIGIBLE', 'LOW', 'MEDIUM', 'HIGH', 'CRITICAL'}
            or not all(isinstance(v, str) and v.strip() for v in
                       [vulnerability['id'], package['name'], package['version']])
            or fix['state'] not in {'fixed', 'not-fixed', 'wont-fix', 'unknown', ''}
            or not isinstance(versions, list) or not all(isinstance(v, str) and v.strip() for v in versions)
            or (fix['state'] == 'fixed' and not versions)):
        raise ValueError('Incomplete Grype finding')
    result = dict(VulnerabilityID=vulnerability['id'], PkgName=package['name'],
                  InstalledVersion=package['version'], Severity=severity, FixedVersion=', '.join(versions))
    errata = oracle_baseos_errata(match, distro, architecture)
    if errata:
        # Retain the High finding for mandatory image-bound ownership and expiry.
        result['OtherChannelFixedVersion'] = result.pop('FixedVersion')
        result['InstalledBaseOSErrata'] = errata
    return result


def normalize(report, database):
    """Preserve native IDs and fix information for the same review policy used by Trivy."""
    descriptor = report['descriptor']
    status = descriptor['db']['status']
    check_status(status)
    distro = report['distro']
    provider = PROVIDERS.get(distro['name'])
    if (descriptor['name'] != 'grype' or descriptor['version'] != VERSION or status != database.status
            or provider is None or not distro['version']
            or not {provider, 'github', 'nvd'} <= descriptor['db']['providers'].keys()
            or report['source']['type'] != 'image' or not isinstance(report['matches'], list)
            or report.get('ignoredMatches')):
        raise ValueError('Unexpected Grype scan, database, coverage or suppressed matches')
    target = report['source']['target']
    config_bytes = base64.b64decode(target['config'], validate=True)
    config = json.loads(config_bytes)
    layers = [layer['digest'] for layer in target['layers']]
    if (not layers or config['rootfs']['diff_ids'] != layers
            or target['imageID'] != 'sha256:' + hashlib.sha256(config_bytes).hexdigest()):
        raise ValueError('Grype image configuration or layers differ')
    return dict(Scanner=dict(name='grype', version=VERSION, image=IMAGE, database=status),
                Metadata=dict(ImageID=target['imageID'], ImageConfig=config, DiffIDs=layers,
                              OS=dict(Family=distro['name'], Name=distro['version'])),
                Results=[dict(Vulnerabilities=[finding(m, distro, config['architecture'])
                                               for m in report['matches']])])


def scan(database, archive, raw):
    check_status(database.status)
    # Grype needs working space for the unpacked layers. Expose only this export,
    # a disposable working directory and the read-only DB to the offline scanner.
    with tempfile.TemporaryDirectory(prefix='grype-layers-') as scratch, raw.open('wb') as out:
        args = container(database.cache) + ['-v', f'{scratch}:/tmp', '-v', f'{archive}:/scan/image.tar:ro',
                                            IMAGE, 'docker-archive:/scan/image.tar', '-o', 'json']
        result = subprocess.run(args, stdout=out, stderr=subprocess.PIPE, timeout=360, check=True)
    if result.stderr.strip():
        raise ValueError('Grype could not confirm complete image coverage: '
                         + result.stderr.decode(errors='replace')[-500:])
    return normalize(json.loads(raw.read_bytes()), database)

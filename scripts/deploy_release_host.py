#!/usr/bin/env python3
"""s1-only deployment transaction, invoked over SSH with a qualified manifest."""
from concurrent.futures import ThreadPoolExecutor
import datetime
import fcntl
import hashlib
import importlib
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import time
from ci_fetch import fetch
from deployment_backup import create_verified_backup
from storage_encryption_preflight import require_encrypted_upload_storage
from deployment_notice import DeploymentNotice, earliest_save_window, login_restoration_estimate
from deployment_guard import DeploymentGuard
from deployment_preflight import require_compose_version
from release_timestamp import release_clock, timestamp_utc
from release_migration_rehearsal import candidate_migration_verifier
import install_test_account_refresh_schedule as refresh_schedule
from account_release import (discover_members, pause_members, backup_members, apply_members,
                             compose_options, start_services, start_and_verify_members, public_login_available)


def run(args, **kwargs):
    if args[:2] == ['docker', 'pull']:
        # Read only. No direct deployment retries once maintenance has started.
        result = fetch(args, timeout=300)
        if result.returncode:
            raise ValueError(f'Registry pull failed for {args[-1]} (exit {result.returncode})')
        return result.stdout.decode().strip()
    return subprocess.check_output(args, text=True, **kwargs).strip()


def backup_concurrency(root, members):
    """Two isolated restores at most. Missing resource measurements mean serial backups."""
    if not members or (os.cpu_count() or 1) < 4:
        return 1
    try:
        available = next(int(line.split()[1]) * 1024 for line in Path('/proc/meminfo').read_text().splitlines()
                         if line.startswith('MemAvailable:'))
        docker_root = run(['docker', 'info', '--format', '{{.DockerRootDir}}'], timeout=10)
        if available < 8 * 1024**3 or not docker_root.startswith('/'):
            return 1
        for path in (root, docker_root):
            fs = os.statvfs(path)
            if fs.f_bavail * fs.f_frsize < 20 * 1024**3 or (fs.f_files and fs.f_favail < 20000):
                return 1
    except (OSError, StopIteration, ValueError, subprocess.SubprocessError):
        return 1
    return 2


def verified_backups(primary, others, keys, workers):
    # Each account owns its recovery directory, lock and isolated restore container.
    # Always join both workers, including on failure, before leaving the writer pause.
    if workers == 2:
        with ThreadPoolExecutor(max_workers=2) as pool:
            primary_job = pool.submit(primary)
            other_job = pool.submit(others)
            backup, member_backups = primary_job.result(), other_job.result()
    else:
        backup, member_backups = primary(), others()
    if ([entry['account_key'] for entry in member_backups] != keys or
            backup.get('restore_verified') is not True or
            any(entry['backup'].get('restore_verified') is not True for entry in member_backups)):
        raise ValueError('Every Account must have a fresh restore-verified backup')
    return backup, member_backups


def retry_targets(compose, member, images):
    if member is None:
        # The provenance wrapper prints one banner line before Compose's JSON.
        output = compose('config', '--format', 'json')
        if output.startswith('DNR build provenance:'):
            output = output.partition('\n')[2]
        services = json.loads(output)['services']
        targets = [name for name, service in services.items()
                   if name != 'db' and service.get('restart') in ('always', 'unless-stopped')]
    else:
        services, targets = member['document']['services'], member['active']
    if (not {'web', 'ingress'}.issubset(targets)
            or set(targets) & {'db', 'migrator', 'file-migrator', 'maintenance', 'key-rotation'}
            or any(services[name]['image'] not in images.values() for name in targets)):
        raise ValueError('Unsafe or unqualified Compose recovery targets')
    return targets


def account_release_configuration(root, running_environment):
    """Fail closed if an enabled platform would lose its durable release input."""
    path = Path(os.environ.get('DNR_ACCOUNT_PRIMARY_OVERLAY_FILE') or
                root / 'var/deployment/account-production/primary.compose.json')
    active = 'DNR_ACCOUNTS_ENABLED=1' in running_environment
    if not path.is_file():
        if active or os.environ.get('DNR_ACCOUNT_PRIMARY_OVERLAY_FILE'):
            raise ValueError('Active Account deployment is missing its persistent overlay')
        return None
    canonical = root / 'var/deployment/account-production/primary.compose.json'
    if path.resolve() != canonical.resolve():
        raise ValueError('Release transactions require the canonical prepared Account configuration')
    config = path.with_name('config.json')
    if not config.is_file() or not path.with_name('control.conf').is_file():
        raise ValueError('Prepared Account configuration is incomplete')
    return {'config':json.loads(config.read_text()), 'overlay':json.loads(path.read_text())}


def verify_app_replicas(service, output, expected_image_id, inspect):
    # The provenance wrapper writes a human-readable banner before Compose output.
    identifiers = [line for line in output.splitlines() if re.fullmatch('[0-9a-f]{12,64}', line)]
    if not identifiers:
        raise ValueError(service + ' has no running containers')
    for identifier in identifiers:
        state = inspect(identifier)
        if state['Image'] != expected_image_id:
            raise ValueError(service + ' is running a different image')
        if state['State'].get('Health', {}).get('Status') != 'healthy':
            raise ValueError(service + ' failed its health/progress check')


def reload_account_operators(root):
    """Replace preflight imports from the previous checkout after the qualified fast-forward."""
    importlib.invalidate_caches()
    for name in ('provision_local_account', 'integration_environment', 'account_lifecycle_local',
                 'account_ingress_security', 'account_map_configuration', 'account_production'):
        module = sys.modules.get(name)
        if module is None:
            continue
        if Path(module.__file__).resolve() != (root / 'scripts' / (name + '.py')).resolve():
            raise ValueError('Account operator was loaded outside the deployment checkout: ' + name)
        importlib.reload(module)


def active_account_worker(root):
    """Reload only an already-running, verified operator service for this checkout."""
    command = ['systemctl', '--user']
    try:
        result = subprocess.run(command + ['show', 'moed-account-worker.service',
            '--property=ActiveState,Type,ExecStart'], text=True, capture_output=True)
    except FileNotFoundError:
        return None
    fields = dict(line.split('=', 1) for line in result.stdout.splitlines() if '=' in line)
    if result.returncode or fields.get('ActiveState') != 'active':
        return None
    invocation = fields.get('ExecStart', '')
    if fields.get('Type') != 'simple' or str(root / 'scripts/account_production.py') not in invocation \
        or str(root / 'var/deployment/account-production/config.json') not in invocation or '--apply --watch' not in invocation:
        raise ValueError('Active Account worker does not match this deployment')
    return command + ['restart', 'moed-account-worker.service']


def main():
    project, expected, manifest_path, backup_password_file, public_url, notice_id = sys.argv[1:7]
    speaker_seed_sha256 = sys.argv[7] if len(sys.argv) > 7 else ''
    root = Path(project)
    os.chdir(root)
    records = root / '.git/dnr-deploy'
    records.mkdir(mode=0o700, exist_ok=True)
    # Covers preflight, checkout, migration, internal and public health, and final record.
    with (records / 'deploy.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        release = json.loads(Path(manifest_path).read_text())
        if release.get('commit') != expected or not re.fullmatch('[0-9a-f]{40}', expected):
            raise ValueError('Invalid requested release')
        if release.get('migration_mode') != 'pause-writers':
            raise ValueError('Unknown migration compatibility policy')
        images = release['images']
        if set(images) != {'app', 'ingress', 'bridge', 'database', 'scanner'} or not all(re.fullmatch(r'ghcr\.io/[a-z0-9._/-]+@sha256:[0-9a-f]{64}', image) for image in images.values()):
            raise ValueError('Release images must be immutable GHCR digests')
        # The first rollout may publish a notice before the old checkout has its
        # .gitignore entry. Exclude only these runtime files, not source changes.
        clean_status = ['git', 'status', '--porcelain', '--untracked-files=normal', '--', '.',
                        ':!var/deployment/notice.json', ':!var/deployment/notice.lock',
                        ':!var/deployment/notice.tmp']
        if run(['git', 'branch', '--show-current']) != 'main' or run(clean_status):
            raise ValueError('s1 must have a clean main checkout')
        previous_commit = run(['git', 'rev-parse', 'HEAD'])
        run(['git', 'fetch', 'origin', 'main'])
        # Verify BEFORE changing any active file; merge the exact SHA, never a moving ref.
        if run(['git', 'rev-parse', 'origin/main']) != expected:
            raise ValueError('Requested main moved; checkout remains unchanged')
        subprocess.run(['git', 'merge-base', '--is-ancestor', previous_commit, expected], check=True)
        if release['version'] != run(['git', 'show', expected + ':VERSION']):
            raise ValueError('Release version differs from requested source')
        names = run(['git', 'show', expected + ':migrations/order.txt']).splitlines()
        checksums = {n: hashlib.sha256(subprocess.check_output(['git', 'show', expected + ':migrations/' + n])).hexdigest()
                     for n in names if n and not n.startswith('#')}
        if checksums != release['migrations']:
            raise ValueError('Release migration manifest differs from requested source')
        # Direct deployments and changes since the runner's preflight must
        # pass the same version check before the first Compose operation.
        compose_version = require_compose_version()
        env = os.environ.copy()
        env.update({f'DNR_{kind.upper()}_IMAGE': image for kind, image in images.items()})
        # Set explicit provenance during the transition; the image itself contains this same SHA.
        env['DNR_BUILD_COMMIT'] = expected
        env['DNR_BUILD_TIMESTAMP'] = timestamp_utc(run(['git', 'show', '-s', '--format=%cI', expected]))
        mode = 'production-ubuntu-proton-mattermost'
        def compose(*args, **options):
            return run(['sh', 'scripts/compose_with_provenance.sh', mode, *args], **compose_options(env, **options))
        def application_writers():
            configured = set(compose('config', '--services').splitlines())
            return [name for name in ('web', 'backup', 'receipt-previews', 'document-scans', 'audience-jobs', 'data-maintenance', 'file-monitor', 'downloads', 'geocoder', 'mail-ingest', 'correspondence-ingest', 'mail-dispatch', 'notes-cache', 'ai-coach-worker')
                    if name in configured]
        def container(service):
            return compose('ps', '-aq', service).splitlines()[-1]
        def inspect(identifier):
            return json.loads(run(['docker', 'inspect', identifier]))[0]
        account_configuration = account_release_configuration(root, inspect(container('web'))['Config']['Env'])
        account_worker = active_account_worker(root) if account_configuration else None
        members = discover_members(root, account_configuration['config']) if account_configuration else []
        if account_configuration is None:
            raise ValueError('s1 maintenance routing requires the prepared Account configuration')
        refresh_scheduled = any(member['key'] == 'test-account' for member in members)
        if refresh_scheduled:
            refresh_schedule.require_managed_schedule()
        guard = DeploymentGuard(root, account_configuration['config'], images['ingress'], notice_id,
            [account_configuration['config']['primary_key']] + [member['key'] for member in members])
        storage_encryption = require_encrypted_upload_storage(container('web'))
        seed_path = Path(manifest_path).resolve().with_name('speaker-seed.json')
        def speaker_seed(action):
            if not re.fullmatch('[0-9a-f]{64}', speaker_seed_sha256) or not seed_path.is_file() \
                    or seed_path.stat().st_size > 8 * 1024 * 1024 \
                    or hashlib.sha256(seed_path.read_bytes()).hexdigest() != speaker_seed_sha256:
                raise ValueError('Initial speaker seed checksum mismatch')
            # The host directory remains owner-only; the read-only mount must
            # also be readable by the maintenance container's unprivileged user.
            seed_path.parent.chmod(0o700)
            seed_path.chmod(0o444)
            return compose('run', '--rm', '--no-deps', '--entrypoint', 'php',
                           '-v', str(seed_path) + ':/run/dnr/initial-speaker.json:ro',
                           'maintenance', '/opt/dnr/bin/initial_speaker_seed.php',
                           action, '/run/dnr/initial-speaker.json')
        previous = {service: inspect(container(service))['Config']['Image']
                    for service in ('db', 'web', 'ingress', 'geocoder', 'mail-ingest', 'mail-dispatch', 'proton-bridge')}
        configured_services = set(compose('config', '--services').splitlines())
        for optional in ('notes-cache', 'correspondence-bridge', 'correspondence-ingest'):
            if optional in configured_services:
                existing = [line for line in compose('ps', '-aq', optional).splitlines()
                            if re.fullmatch('[0-9a-f]{12,64}', line)]
                if existing:
                    previous[optional] = inspect(existing[-1])['Config']['Image']
        previous_database_image_id = inspect(container('db'))['Image']
        for image in images.values():
            run(['docker', 'pull', image])
            if inspect(image)['Config']['Labels'].get('org.opencontainers.image.revision') != expected:
                raise ValueError('Image provenance mismatch')
        if speaker_seed_sha256:
            speaker_seed('validate')
        record = dict(commit=expected, previous_commit=previous_commit, previous_images=previous,
                      compose_version=compose_version,
                      backup=None, manifest=release, storage_encryption=storage_encryption,
                      mirrors=json.loads(Path(manifest_path).with_name('mirrors.json').read_text()),
                      phase='preflight', outcome='running', speaker_seed_sha256=speaker_seed_sha256 or None,
                      previous_account_configuration=account_configuration,
                      maintenance_guard={'container': guard.name, 'draining_marker': str(guard.marker)})
        record_path = records / (expected + '.json')
        def save(phase):
            record.setdefault('phase_times', {}).setdefault(phase, time.time())
            record['phase'] = phase
            temporary = record_path.with_suffix('.tmp')
            temporary.write_text(json.dumps(record, indent=2) + '\n')
            temporary.replace(record_path)

        def before_retry(member):
            # A single retry budget covers the primary and all member Accounts.
            if 'compose_retry' in record:
                raise ValueError('Compose startup already retried for this deployment')
            active = notice.current(notice_id)
            if (not guard.started or active['phase'] != 'deploying' or active['commit'] != expected
                    or run(['git', 'rev-parse', 'HEAD']) != expected
                    or not record['backup']['restore_verified']
                    or any(not m['backup']['restore_verified'] for m in members)):
                raise ValueError('Compose startup recovery requires guarded maintenance and verified backups')
            guard.wait_for_route(protected=True)
            targets = retry_targets(compose, member, images)
            record['compose_retry'] = dict(phase=record['phase'], reason='concurrent map writes',
                account_key=member['key'] if member else account_configuration['config']['primary_key'],
                parallel_limit=1)
            save(record['phase'])
            print('RELEASE: Compose crashed stopping dependencies. Retrying service startup once '
                  'with parallelism limited under maintenance.', flush=True)
            return targets

        save('preflight')
        notice = DeploymentNotice(root)
        save('awaiting-save-window')
        # CI and image downloads finish before starting the five-minute save window.
        # Cancellation or interruption here must not stop application writers.
        try:
            earliest = earliest_save_window()
            if earliest > notice.clock():
                print('RELEASE: Checks passed. Holding the save warning until ' + release_clock(earliest), flush=True)
            pending = notice.begin_countdown(notice_id, expected)
            estimate_seconds = login_restoration_estimate(records, len(members))
            print('RELEASE: Save window active. Cut-over no earlier than '
                  + release_clock(pending['not_before']), flush=True)
            record['notice'] = notice.wait_and_claim(notice_id, expected, estimate_seconds)
        except BaseException as error:
            record.update(outcome='failed', error=str(error))
            save('awaiting-save-window')
            raise
        writers_paused = False
        try:
            print('RELEASE: Maintenance started ' + release_clock(record['notice']['updated_at'])
                  + '. Estimated sign-in ' + release_clock(record['notice']['expected_back_at']), flush=True)
            save('protecting-public-routes')
            guard.start()
            writers_paused = True
            compose('stop', *application_writers())
            pause_members(members)
            save('backing-up')
            # Standing deployment directive: finish and verify a NEW backup before
            # changing the checkout, database version, schema, or application image.
            with candidate_migration_verifier(root, previous_commit, release) as verify_migrations:
                workers = backup_concurrency(root, members)
                record['backup_workers'] = workers
                print(f'RELEASE: Verifying backups for {1 + len(members)} Accounts with {workers} worker(s)', flush=True)
                database = container('db')
                prior_version = run(['git', 'show', previous_commit + ':VERSION'])
                def primary_backup():
                    return create_verified_backup(
                        database, previous_database_image_id, images['app'], previous_commit,
                        prior_version, backup_password_file, records / 'backups',
                        restore_verifier=lambda restored: verify_migrations(
                            restored, account_configuration['config']['primary_key']))
                def other_backups():
                    return backup_members(members, images['app'], backup_password_file, records,
                                          verify_migrations=verify_migrations)
                record['backup'], record['account_backups'] = verified_backups(
                    primary_backup, other_backups, [m['key'] for m in members], workers)
            save('backup-verified')
            run(['git', 'merge', '--ff-only', expected])
            # After the verified backup, stage only missing per-worker passwords.
            run(['python3', 'scripts/storage_worker_secrets.py', str(root / 'secrets')])
            if account_configuration is not None:
                reload_account_operators(root)
                # Still within the writer pause and the shared deployment lock.
                # The saved operator topology persists; only qualified release
                # images/commit change. The worker reloads this manifest per cycle.
                run(['python3','scripts/account_production.py',
                     str(root/'var/deployment/account-production/config.json'),
                     '--prepare-primary','--release-manifest',str(Path(manifest_path).resolve())])
            # DDL and a possible database upgrade happen with every application writer stopped.
            compose('up', '-d', '--no-build', '--no-deps', '--wait', 'db')
            save('migrating')
            compose('run', '--rm', '--no-deps', 'migrator')
            compose('run', '--rm', '--no-deps', 'file-migrator')
            save('migrating-accounts')
            apply_members(root, members, release, env['DNR_BUILD_TIMESTAMP'])
            if speaker_seed_sha256:
                save('seeding-speaker')
                # The import checks every profile field/photo and all presentation
                # references in one transaction before reopening production writes.
                output = speaker_seed('apply')
                record['speaker_seed'] = json.loads(output.splitlines()[-1])
                save('speaker-seed-verified')
            save('optimizing-photos')
            # Re-encode legacy profile, contact and speaker photos through the
            # same bounded portrait pipeline used for all new uploads.
            record['photo_optimization'] = compose(
                'run', '--rm', '--no-deps', '--entrypoint', 'php',
                'maintenance', '/opt/dnr/bin/optimize_existing_photos.php'
            )
            save('photos-optimized')
            save('preparing-qr-images')
            # Render existing links once while writers remain paused. Page and
            # download requests only serve the stored PNG/SVG files.
            record['qr_images'] = compose('run', '--rm', '--no-deps', '--entrypoint', 'php',
                '-e', 'DNR_PUBLIC_BASE_URL=' + public_url,
                'maintenance', '/opt/dnr/bin/backfill_short_link_qr.php')
            save('starting')
            start_services(compose, before_retry)
            for service in ('web', 'downloads', 'document-scans', 'receipt-previews', 'document-scanner'):
                instance = inspect(container(service))
                if service == 'document-scanner' and instance['Image'] != inspect(images['scanner'])['Id']:
                    raise ValueError('Document scanner is not using the qualified image')
                if instance['State'].get('Health', {}).get('Status') != 'healthy' or (
                        service != 'document-scanner' and 'DNR_DOCUMENT_SCANNING=1' not in instance['Config']['Env']):
                    raise ValueError('Document scanning readiness failed for ' + service)
            for service in application_writers():
                verify_app_replicas(service, compose('ps', '-aq', service), inspect(images['app'])['Id'], inspect)
            if 'correspondence-bridge' in compose('config', '--services').splitlines():
                verify_app_replicas('correspondence-bridge', compose('ps', '-aq', 'correspondence-bridge'),
                                    inspect(images['bridge'])['Id'], inspect)
            if 'ai-coach-tunnel' in compose('config', '--services').splitlines():
                tunnel = inspect(container('ai-coach-tunnel'))
                if tunnel['Image'] != inspect(images['app'])['Id'] or tunnel['State'].get('Health', {}).get('Status') != 'healthy':
                    raise ValueError('ai coach tunnel failed its image/connectivity check')
            version = run(['docker', 'exec', container('web'), 'cat', '/opt/dnr/VERSION'])
            if version != release['version']:
                raise ValueError('Running application version differs from the release')
            ready = json.loads(run(['curl', '--fail', '--silent', '--show-error', '--max-time', '20', *guard.probe_options, public_url + '/ready.php']))
            health = json.loads(run(['curl', '--fail', '--silent', '--show-error', '--max-time', '20', *guard.probe_options, public_url + '/health.php']))
            if ready.get('status') != 'ready' or ready.get('version') != version or health.get('status') != 'ok':
                raise ValueError('Public readiness failed')
            public_login_available(public_url, guard.probe_options)
            save('primary-login-ready')
            save('verifying-accounts')
            record['accounts'] = start_and_verify_members(members, account_configuration['config'], release,
                                                          guard.probe_options, before_retry=before_retry)
            if refresh_scheduled:
                save('verifying-test-account-refresh')
                record['test_account_refresh'] = refresh_schedule.sync_release(
                    root, release, record['account_backups'])
            save('accounts-login-ready')
            if account_worker:
                # The new process loads the qualified checkout. Its lifecycle
                # cycle observes this same deployment lock before doing work.
                run(account_worker)
                if run(['systemctl', '--user', 'is-active', 'moed-account-worker.service']) != 'active':
                    raise ValueError('Account worker failed to restart on the qualified checkout')
                record['account_worker_restarted'] = True
            save('restoring-public-routes')
            guard.withdraw()
            # Measure when ordinary users can actually sign in, after the guard
            # has drained and every restored route has been observed publicly.
            record['primary_login_available_at'] = public_login_available(public_url)
            for account in record['accounts']:
                account['public_ready_at'] = public_login_available(
                    account_configuration['config']['origin'] + '/a/' + account['account_key'])
            record['all_accounts_login_available_at'] = max(
                [record['primary_login_available_at']] + [account['public_ready_at'] for account in record['accounts']])
            record['outcome'] = 'success'
            save('verified')
            (records / 'current.json').write_text(json.dumps(record, indent=2) + '\n')
            print('Deployment verified: ' + expected + ', version ' + version
                  + ', all accounts accepting sign-in at ' + release_clock(record['all_accounts_login_available_at']))
        except BaseException as error:
            record['outcome'] = 'failed'
            record['error'] = str(error)
            if writers_paused and guard.started:
                try: guard.protect()
                except (OSError, RuntimeError) as protection_error:
                    print('Maintenance route requires operator attention: ' + str(protection_error), file=sys.stderr)
            # Schema may have advanced. Do not restart old writers or attempt a MySQL downgrade.
            if writers_paused:
                try: compose('stop', *application_writers())
                except subprocess.CalledProcessError: pass
                try: pause_members(members)
                except subprocess.CalledProcessError: pass
            save(record['phase'])
            notice.finish(notice_id, 'failed')
            print('Deployment failed; ' + ('writers remain paused' if writers_paused else 'writers were not stopped')
                  + '. Recovery record: ' + str(record_path), file=sys.stderr)
            raise
        notice.finish(notice_id, 'complete')
        try: guard.remove()
        except subprocess.CalledProcessError:
            # The route has already drained; cleanup failure must not pause a
            # verified release or withdraw its working public ingress.
            print('Remove drained maintenance container: ' + guard.name, file=sys.stderr)

if __name__ == '__main__':
    def interrupted(signum, frame):
        raise RuntimeError('Deployment interrupted by signal ' + str(signum))
    for signum in (signal.SIGHUP, signal.SIGINT, signal.SIGTERM):
        signal.signal(signum, interrupted)
    try: main()
    except (ValueError, OSError, RuntimeError, subprocess.CalledProcessError) as error: sys.exit(str(error))

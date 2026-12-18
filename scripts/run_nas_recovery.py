#!/usr/bin/env python3
"""Create and verify an online recovery set, then publish a read-back-verified NAS replica."""
import argparse
import datetime
import fcntl
import json
import os
from pathlib import Path
import signal
import shutil
import subprocess
import sys
import time
from uuid import UUID
from online_recovery_backup import create_online_backup, inspect, utc_now
from deployment_backup import query
from recovery_host_files import host_recovery_files
from recovery_key_setup import key_fingerprint, verify_key_copy
from replicate_verified_backup import SMB, replicate, inventory
from recovery_retention import prune_recorded_replicas
from recovery_accounts import account_directory, resolve_account, resolve_service

MAX_SNAPSHOT_AGE_SECONDS = 4 * 3600 + 30 * 60
BOOT_CHECKS = 5
BOOT_WAIT_SECONDS = 120


class BackupInterrupted(Exception):
    """SIGTERM during shutdown, distinct from the backup deadline."""


def current_boot_id():
    try:
        return str(UUID(Path('/proc/sys/kernel/random/boot_id').read_text().strip()))
    except (OSError, ValueError):
        # Lack of a reliable boot identity must never stop a normal backup.
        return None


def interrupted_on_previous_boot(status, boot_id):
    pending = status.get('pending_boot_id')
    if not boot_id or not isinstance(pending, str):
        return False
    try:
        return str(UUID(pending)) != boot_id
    except ValueError:
        return False


def write_status(path, status):
    temporary = path.with_suffix('.tmp')
    with temporary.open('w') as handle:
        handle.write(json.dumps(status, indent=2) + '\n')
        handle.flush(); os.fsync(handle.fileno())
    os.replace(temporary, path)


def age_seconds(status):
    timestamp = status.get('last_success', {}).get('snapshot_started_at')
    if not timestamp:
        return None
    then = datetime.datetime.fromisoformat(timestamp)
    return max(0, (datetime.datetime.now(datetime.timezone.utc) - then).total_seconds())


def coverage_current(status, expected_keys):
    accounts = status.get('last_success', {}).get('accounts', {})
    if not expected_keys or set(accounts) != set(expected_keys):
        return False
    try:
        now = datetime.datetime.now(datetime.timezone.utc)
        for success in accounts.values():
            stamp = datetime.datetime.fromisoformat(success['snapshot_started_at'])
            if stamp.tzinfo is None or stamp > now + datetime.timedelta(minutes=2) or (now - stamp).total_seconds() > MAX_SNAPSHOT_AGE_SECONDS:
                return False
            if not success.get('remote_directory'):
                return False
        return not status.get('last_error')
    except (KeyError, TypeError, ValueError):
        return False


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', type=Path, default=Path('/home/dgilmore/moed'))
    parser.add_argument('--compose-project', default='moed')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--check', action='store_true')
    mode.add_argument('--retry-after-reboot', action='store_true',
                      help='Retry only a backup left unfinished on a previous Linux boot')
    args = parser.parse_args()
    os.umask(0o077)
    state = Path.home() / '.local/state/moed-backup'
    state.mkdir(parents=True, mode=0o700, exist_ok=True)
    status_path = state / 'status.json'
    status = json.loads(status_path.read_text()) if status_path.exists() else {}
    if args.check:
        try:
            keys = [a['key'] for a in account_directory(args.project, args.compose_project)]
            healthy = coverage_current(status, keys)
        except Exception:
            healthy = False
        if not healthy:
            print('RECOVERY ALERT: an account lacks a fresh verified NAS snapshot, discovery failed, or the latest attempt failed.', file=sys.stderr)
            return 1
        print('Verified NAS coverage: %d accounts; oldest snapshot age: %d minutes.' % (len(keys), age_seconds(status) / 60))
        return 0
    boot_id = current_boot_id()
    if not args.retry_after_reboot:
        return run_job(args, state, boot_id)
    if not interrupted_on_previous_boot(status, boot_id):
        return 0
    print('Interrupted NAS backup detected. Waiting for startup before retrying.', flush=True)
    for attempt in range(BOOT_CHECKS):
        # Hold neither the backup nor the deployment lock while services start.
        time.sleep(BOOT_WAIT_SECONDS)
        result = run_job(args, state, boot_id, defer_unready=attempt < BOOT_CHECKS - 1)
        if result is not None:
            return result


def run_job(args, state, boot_id, *, defer_unready=False):
    """Return None only when the boot hook should wait and recheck readiness."""
    status_path = state / 'status.json'
    with (state / 'job.lock').open('a') as job_lock:
        try:
            fcntl.flock(job_lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return None if defer_unready else 0  # the existing job owns the lock
        # A scheduled or manual run may have superseded us during startup.
        status = json.loads(status_path.read_text()) if status_path.exists() else {}
        if args.retry_after_reboot and not interrupted_on_previous_boot(status, boot_id):
            return 0
        def begin_attempt():
            status['last_attempt_at'] = utc_now()
            status['pending_boot_id'] = boot_id
            status.pop('current_account', None)
            write_status(status_path, status)

        if not defer_unready:
            begin_attempt()
        started = time.monotonic()
        def deadline(signum, _frame):
            if signum == signal.SIGTERM:
                raise BackupInterrupted()
            raise TimeoutError('Recovery job exceeded its deadline')
        old_alarm = signal.signal(signal.SIGALRM, deadline)
        old_term = signal.signal(signal.SIGTERM, deadline)
        signal.alarm(60 if defer_unready else 1200)
        try:
            config = Path.home() / '.config/moed-backup'
            password = args.project / 'secrets/deployment_backup_password'
            coverage = json.loads((config / 'recovery-key-coverage.json').read_text())
            if not coverage.get('decrypted_and_verified') or coverage.get('key_fingerprint') != key_fingerprint(password):
                raise ValueError('A separately protected recovery copy of the current backup key is required')
            smb = SMB('//192.168.1.18/MOED_Backups', config / 'nas.credentials')
            verify_key_copy(smb, coverage)
            # Same lock as release deployments: exclude schema changes while the
            # source snapshot, configuration and release identity are captured.
            with (args.project / '.git/dnr-deploy/deploy.lock').open('a') as deploy_lock:
                fcntl.flock(deploy_lock, fcntl.LOCK_EX | (fcntl.LOCK_NB if defer_unready else 0))
                commit = subprocess.check_output(['git', '-C', str(args.project), 'rev-parse', 'HEAD'], text=True).strip()
                version = (args.project / 'VERSION').read_text().strip()
                accounts = [resolve_account(a, args.project, version) for a in account_directory(args.project, args.compose_project)]
                if defer_unready:
                    # From here on, make exactly one full attempt. Never loop on a
                    # snapshot, transfer, verification or retention failure.
                    defer_unready = False
                    signal.alarm(1200)
                    begin_attempt()
                status['expected_account_keys'] = [a['key'] for a in accounts]
                write_status(status_path, status)
                history_path = state / 'replicas.json'
                history = json.loads(history_path.read_text()) if history_path.exists() else []
                # Untagged receipts predate account coverage and belong to primary.
                primary = next(a['key'] for a in accounts if a['primary'])
                for entry in history:
                    entry.setdefault('account_key', primary)
                successes = {}
                for account in accounts:
                    status['current_account'] = account['key']
                    write_status(status_path, status)
                    db, web = account['db'], account['web']
                    file_bytes = int(query(db, 'SELECT COALESCE(SUM(size),0) FROM dnr.stored_files'))
                    database_bytes = int(query(db, "SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.tables WHERE TABLE_SCHEMA='dnr'"))
                    if shutil.disk_usage(state).free < 2 * (file_bytes + database_bytes) + 4 * 1024**3:
                        raise ValueError('Insufficient spare host space for recovery; keeping application reserve')
                    receipt = create_online_backup(db, web, password, state / 'snapshots', commit, version)
                    directory = Path(receipt['backup_path']).parent
                    receipt['account_key'] = account['key']
                    receipt['compose_project'] = account['project']
                    receipt['runtime_files'] = account['runtime_files']
                    receipt['recovery_files'] = host_recovery_files(args.project, directory, account['image'], password, account['required_files'])
                    receipt['recovery_key'] = coverage
                    receipt['release_images'] = {
                        container['Config']['Labels'].get('com.docker.compose.service'): container['Config']['Image']
                        for container in json.loads(subprocess.check_output(['docker', 'inspect', *subprocess.check_output(
                            ['docker', 'ps', '-aq', '--filter', 'label=com.docker.compose.project=' + account['project']], text=True).split()]))}
                    write_status(directory / 'receipt.json', receipt)
                    remote = replicate(directory, smb)
                    # Persist each published copy immediately, including on a later
                    # account failure, so retention never loses its ownership ledger.
                    history.append(dict(account_key=account['key'], remote_directory=remote, source_backup_id=directory.name,
                        snapshot_started_at=receipt['snapshot_started_at'], files=inventory(directory)))
                    write_status(history_path, history)
                    successes[account['key']] = dict(snapshot_started_at=receipt['snapshot_started_at'],
                        completed_at=utc_now(), remote_directory=remote, local_directory=str(directory))
                    print('Verified NAS snapshot for ' + account['key'] + ': ' + remote, flush=True)
                if [a['key'] for a in account_directory(args.project, args.compose_project)] != list(successes):
                    raise ValueError('Account directory changed during backup')
            history = prune_recorded_replicas(history, smb, state / 'snapshots', lambda value: write_status(history_path, value))
            write_status(history_path, history)
            status['last_success'] = dict(snapshot_started_at=min(s['snapshot_started_at'] for s in successes.values()),
                completed_at=utc_now(), accounts=successes, elapsed_seconds=round(time.monotonic() - started, 1))
            status.pop('last_error', None)
            status.pop('current_account', None)
            status.pop('pending_boot_id', None)
            write_status(status_path, status)
            return 0 if coverage_current(status, list(successes)) else 1
        except Exception as error:
            # No command output or secret-bearing exception details in status.
            if defer_unready and not isinstance(error, BackupInterrupted):
                print('NAS backup startup check failed (' + type(error).__name__ + '). Will recheck.', flush=True)
                return None
            if not isinstance(error, BackupInterrupted):
                status.pop('pending_boot_id', None)
            status['last_error'] = {'at': utc_now(), 'type': type(error).__name__}
            write_status(status_path, status)
            print('RECOVERY FAILED (' + type(error).__name__ + '). Previous successful copies retained.', file=sys.stderr)
            return 1
        finally:
            signal.alarm(0)
            signal.signal(signal.SIGALRM, old_alarm)
            signal.signal(signal.SIGTERM, old_term)


if __name__ == '__main__':
    sys.exit(main())

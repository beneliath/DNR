#!/usr/bin/env python3
"""Download and restore every account's latest NAS copy in disposable isolation."""
import argparse
import datetime
import time
import fcntl
import json
import os
from pathlib import Path
import signal
import tempfile
from recovery_accounts import account_directory
from recovery_restore_drill import drill
from replicate_verified_backup import SMB, retrieve
from run_nas_recovery import coverage_current, write_status, MAX_SNAPSHOT_AGE_SECONDS
from recovery_key_setup import key_fingerprint, verify_key_copy
from online_recovery_backup import utc_now


def recovery_metrics(snapshot, start, elapsed, target):
    # Snapshot age at the simulated failure is the recovery-point bound.
    stamp = datetime.datetime.fromisoformat(snapshot)
    age = (datetime.datetime.fromisoformat(start) - stamp).total_seconds()
    if age < -120:
        raise ValueError('Recovery receipt timestamp is in the future')
    return dict(snapshot_started_at=snapshot, snapshot_age_seconds=round(max(0, age), 1),
                recovery_seconds=round(elapsed, 1), recovery_target_seconds=target,
                snapshot_target_seconds=MAX_SNAPSHOT_AGE_SECONDS,
                targets_met=age <= MAX_SNAPSHOT_AGE_SECONDS and elapsed <= target)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', type=Path, default=Path('/home/dgilmore/moed'))
    parser.add_argument('--compose-project', default='moed')
    parser.add_argument('--report', type=Path, required=True)
    parser.add_argument('--recovery-target-seconds', type=int, default=1200)
    parser.add_argument('--recovery-key-file', type=Path, help='Independent key supplied by the recovery operator')
    args = parser.parse_args()
    if not 0 < args.recovery_target_seconds <= 1200:
        parser.error('Recovery target must fit the 20-minute per-account deadline')
    os.umask(0o077)
    state = Path.home() / '.local/state/moed-backup'
    def deadline(_signum, _frame):
        raise TimeoutError('NAS restore verification exceeded its deadline')
    signal.signal(signal.SIGALRM, deadline)
    signal.signal(signal.SIGTERM, deadline)
    with (state / 'job.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        status = json.loads((state / 'status.json').read_text())
        keys = [a['key'] for a in account_directory(args.project, args.compose_project)]
        if not coverage_current(status, keys):
            raise ValueError('Run a fresh complete account backup before the NAS restore drill')
        history = json.loads((state / 'replicas.json').read_text())
        smb = SMB('//192.168.1.18/MOED_Backups', Path.home() / '.config/moed-backup/nas.credentials')
        password = args.recovery_key_file or args.project / 'secrets/deployment_backup_password'
        report = dict(independent_key_used=not password.samefile(args.project / 'secrets/deployment_backup_password'),
                      started_at=utc_now(), nas_source='//192.168.1.18/MOED_Backups', accounts={}, complete=False)
        write_status(args.report, report)
        try:
            for key in keys:
                started = time.monotonic()
                signal.alarm(1200)
                remote = status['last_success']['accounts'][key]['remote_directory']
                entries = [e for e in history if e['remote_directory'] == remote and e.get('account_key') == key]
                if len(entries) != 1:
                    raise ValueError('Account NAS copy is not recorded in the scheduler ledger')
                with tempfile.TemporaryDirectory(prefix='moed-nas-drill-') as temporary:
                    directory = retrieve(remote, smb, Path(temporary) / remote[:-17], entries[0]['files'])
                    receipt = json.loads((directory / 'receipt.json').read_text())
                    if receipt.get('account_key') != key:
                        raise ValueError('Downloaded receipt belongs to a different account')
                    coverage = receipt.get('recovery_key', {})
                    if not coverage.get('decrypted_and_verified') or coverage.get('key_fingerprint') != key_fingerprint(password):
                        raise ValueError('Recovery key does not match the verified archive')
                    verify_key_copy(smb, coverage)
                    checks = drill(directory, password)
                    metrics = recovery_metrics(receipt['snapshot_started_at'], report['started_at'],
                                               time.monotonic() - started, args.recovery_target_seconds)
                    report['accounts'][key] = dict(**checks, **metrics, remote_directory=remote, nas_download_verified=True, encrypted_key_copy_verified=True)
                    write_status(args.report, report)
                    if not metrics['targets_met']:
                        raise ValueError('Recovery target missed')
                    print('NAS restore verified for ' + key + '.', flush=True)
            report.update(complete=True, completed_at=utc_now())
            report['total_elapsed_seconds'] = round((datetime.datetime.fromisoformat(report['completed_at'])
                - datetime.datetime.fromisoformat(report['started_at'])).total_seconds(), 1)
            write_status(args.report, report)
        except Exception as error:
            report.update(error_type=type(error).__name__, failed_at=utc_now())
            write_status(args.report, report)
            raise
        finally:
            signal.alarm(0)


if __name__ == '__main__':
    main()

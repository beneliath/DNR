import contextlib
import datetime
import fcntl
import hashlib
import json
import os
from pathlib import Path
import signal
import sys
import tempfile
import unittest
from unittest.mock import patch
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'scripts'))
import online_recovery_backup as backup
import run_nas_recovery as runner
import install_nas_recovery_schedule as schedule


BOOT_A = '11111111-1111-4111-8111-111111111111'
BOOT_B = '22222222-2222-4222-8222-222222222222'


class BackupContainerTests(unittest.TestCase):
    def assert_watchtower_disabled(self, command):
        self.assertEqual(command[:2], ['docker', 'run'])
        labels = [command[i + 1] for i, arg in enumerate(command) if arg == '--label']
        self.assertIn('com.centurylinklabs.watchtower.enable=false', labels)

    def test_file_pin_opts_out_and_keeps_its_owner(self):
        with patch.object(backup.subprocess, 'Popen', side_effect=OSError('fixture')) as launch:
            with self.assertRaises(OSError), backup.pin_files('app', 'files', 'pin', 'fixture'):
                self.fail('A failed launch must not acquire the lock')
        command = launch.call_args.args[0]
        self.assert_watchtower_disabled(command)
        self.assertIn('org.dnr.recovery-owner=fixture', command)

    def test_unnamed_archive_and_crypto_helpers_opt_out(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(backup, 'query', return_value=''), \
                patch.object(backup, 'encrypt_command', side_effect=OSError('fixture')) as encrypt:
            with self.assertRaises(OSError):
                backup.archive_snapshot_files('db', 'app', 'files', 'password', Path(folder))
        self.assert_watchtower_disabled(encrypt.call_args.args[0])
        for mode in ('encrypt', 'decrypt'):
            command = backup.crypto_command('app', 'password', mode)
            self.assert_watchtower_disabled(command)
            self.assertIn('com.docker.compose.oneoff=True', command)

    def test_verification_database_has_two_gib_of_temporary_storage(self):
        with tempfile.TemporaryDirectory() as folder, \
                patch.object(backup.subprocess, 'run') as run, \
                patch.object(backup, 'restore_encrypted_database'):
            with backup.restored_database('archive', 'mysql', 'app', 'password', Path(folder), 'fixture'):
                command = run.call_args.args[0]
                self.assert_watchtower_disabled(command)
                self.assertIn('org.dnr.recovery-owner=fixture', command)
                self.assertEqual(command[command.index('--network') + 1], 'none')
                self.assertIn('/var/lib/mysql:rw,nosuid,size=2g', command)


class MultiAccountRunTests(unittest.TestCase):
    @contextlib.contextmanager
    def fixture(self, fail_second=False):
        with tempfile.TemporaryDirectory() as folder, contextlib.ExitStack() as stack:
            stack.callback(os.umask, os.umask(0o077))
            home=Path(folder); root=home/'project'
            (root/'.git/dnr-deploy').mkdir(parents=True); (root/'VERSION').write_text('2.7.6')
            config=home/'.config/moed-backup'; config.mkdir(parents=True)
            config.joinpath('recovery-key-coverage.json').write_text(json.dumps(dict(decrypted_and_verified=True,
                key_fingerprint='fixture',remote_path='recovery-key-'+'a'*24+'.dnrenc',sha256=hashlib.sha256(b'fixture').hexdigest())))
            state=home/'.local/state/moed-backup'; state.mkdir(parents=True)
            previous={'snapshot_started_at':'2020-01-01T00:00:00+00:00'}
            (state/'status.json').write_text(json.dumps({'last_success':previous}))
            accounts=[dict(key=k,primary=k=='primary',project=k,db=k,web=k,image='fixture',required_files=[],runtime_files={}) for k in ('primary','test-account')]
            def create(db,web,password,snapshots,commit,version):
                if db=='test-account' and fail_second: raise ValueError('Synthetic second-account failure')
                directory=snapshots/('20261024T120000Z-'+('a'*8 if db=='primary' else 'b'*8))
                directory.mkdir(parents=True)
                return dict(backup_path=str(directory/'database.sql.gz.dnrenc'),snapshot_started_at=datetime.datetime.now(datetime.timezone.utc).isoformat())
            def remote(command): Path(command.split()[-1]).write_bytes(b'fixture')
            def output(command,**kwargs):
                if command[0]=='git': return 'fixture\n'
                if command[1]=='ps': return 'fixture\n'
                return json.dumps([{'Config':{'Labels':{'com.docker.compose.service':'web'},'Image':'fixture'}}])
            patches=[patch.object(Path,'home',return_value=home),patch.object(sys,'argv',['run','--project',str(root)]),
                patch.object(runner,'account_directory',return_value=accounts),patch.object(runner,'resolve_account',side_effect=lambda a,*_:a),
                patch.object(runner,'key_fingerprint',return_value='fixture'),patch.object(runner,'query',return_value='0'),
                patch.object(runner,'create_online_backup',side_effect=create),patch.object(runner,'host_recovery_files',return_value={}),
                patch.object(runner,'replicate',side_effect=lambda directory,smb:directory.name+'-'+'c'*16),
                patch.object(runner,'inventory',return_value={'receipt.json':{'sha256':'fixture','bytes':1}}),
                patch.object(runner,'prune_recorded_replicas',side_effect=lambda history,*_:history),
                patch.object(runner.subprocess,'check_output',side_effect=output),patch.object(runner,'SMB'),
                patch.object(runner,'current_boot_id',return_value=BOOT_A),patch.object(runner.time,'sleep'),
                patch.object(runner.signal,'signal'),patch.object(runner.signal,'alarm'),
                patch.object(runner.shutil,'disk_usage',return_value=type('Disk',(),{'free':10**12})())]
            for p in patches:
                stack.enter_context(p)
            runner.SMB.return_value.run.side_effect=remote
            yield state,previous

    def run_fixture(self, fail_second):
        with self.fixture(fail_second) as (state,previous):
            code=runner.main()
            status=json.loads((state/'status.json').read_text()); history=json.loads((state/'replicas.json').read_text())
            return code,status,history,previous

    def test_success_requires_and_records_both_accounts(self):
        code,status,history,_=self.run_fixture(False)
        self.assertEqual(code,0)
        self.assertNotIn('pending_boot_id',status)
        self.assertEqual(set(status['last_success']['accounts']),{'primary','test-account'})
        self.assertEqual({e['account_key'] for e in history},{'primary','test-account'})

    def test_partial_failure_keeps_previous_success_and_published_copy_ledger(self):
        code,status,history,previous=self.run_fixture(True)
        self.assertEqual(code,1)
        self.assertEqual(status['last_success'],previous)
        self.assertEqual(status['last_error']['type'],'ValueError')
        self.assertNotIn('pending_boot_id',status)
        self.assertEqual(status['current_account'],'test-account')
        self.assertEqual([e['account_key'] for e in history],['primary'])

    def interrupt(self, signum):
        def during_snapshot(*args):
            handler = next(call.args[1] for call in runner.signal.signal.call_args_list if call.args[0] == signum)
            handler(signum, None)
        with patch.object(runner, 'create_online_backup', side_effect=during_snapshot):
            self.assertEqual(runner.main(), 1)

    def test_sigterm_retries_both_accounts_only_after_a_new_boot(self):
        with self.fixture() as (state, previous):
            path = state / 'status.json'
            self.interrupt(signal.SIGTERM)
            interrupted = json.loads(path.read_text())
            self.assertEqual(interrupted['last_error']['type'], 'BackupInterrupted')
            self.assertEqual(interrupted['pending_boot_id'], BOOT_A)
            self.assertEqual(interrupted['last_success'], previous)
            sys.argv.append('--retry-after-reboot')
            self.assertEqual(runner.main(), 0)
            runner.time.sleep.assert_not_called()
            self.assertEqual(json.loads(path.read_text()), interrupted)
            runner.current_boot_id.return_value = BOOT_B
            self.assertEqual(runner.main(), 0)
            runner.time.sleep.assert_called_once_with(120)
            status = json.loads(path.read_text())
            self.assertNotIn('last_error', status)
            self.assertNotIn('pending_boot_id', status)
            self.assertEqual(set(status['last_success']['accounts']), {'primary', 'test-account'})
            self.assertEqual(runner.main(), 0)
            self.assertEqual(runner.replicate.call_count, 2)

    def test_hard_stop_without_error_receipt_waits_for_nas_and_docker_without_locks(self):
        with self.fixture() as (state, _):
            with patch.object(runner, 'create_online_backup', side_effect=SystemExit), self.assertRaises(SystemExit):
                runner.main()
            interrupted = (state / 'status.json').read_bytes()
            self.assertNotIn('last_error', json.loads(interrupted))
            runner.current_boot_id.return_value = BOOT_B
            sys.argv.append('--retry-after-reboot')
            def check_wait(seconds):
                self.assertEqual(seconds, 120)
                self.assertEqual((state / 'status.json').read_bytes(), interrupted)
                for lock in [state / 'job.lock', Path(sys.argv[2]) / '.git/dnr-deploy/deploy.lock']:
                    with lock.open('a') as handle:
                        fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            runner.time.sleep.side_effect = check_wait
            accounts = runner.account_directory.return_value
            runner.account_directory.side_effect = [RuntimeError('Docker not ready'), accounts, accounts]
            with patch.object(runner, 'verify_key_copy', side_effect=[OSError('NAS offline'), None, None]):
                self.assertEqual(runner.main(), 0)
            self.assertEqual(runner.time.sleep.call_count, 3)
            self.assertEqual(runner.replicate.call_count, 2)
            self.assertNotIn('pending_boot_id', json.loads((state / 'status.json').read_text()))

    def test_deadline_and_legacy_errors_do_not_trigger_retries(self):
        with self.fixture() as (state, _):
            self.interrupt(signal.SIGALRM)
            saved = (state / 'status.json').read_bytes()
            self.assertEqual(json.loads(saved)['last_error']['type'], 'TimeoutError')
            self.assertNotIn('pending_boot_id', json.loads(saved))
            runner.current_boot_id.return_value = BOOT_B
            sys.argv.append('--retry-after-reboot')
            self.assertEqual(runner.main(), 0)
            runner.time.sleep.assert_not_called()
            runner.replicate.assert_not_called()
            self.assertEqual((state / 'status.json').read_bytes(), saved)

    def test_newer_run_supersedes_waiting_hook_and_check_remains_read_only(self):
        with self.fixture() as (state, _):
            path = state / 'status.json'
            self.interrupt(signal.SIGTERM)
            saved = path.read_bytes()
            runner.current_boot_id.return_value = BOOT_B
            sys.argv.append('--check')
            self.assertEqual(runner.main(), 1)
            self.assertEqual(path.read_bytes(), saved)
            sys.argv[-1] = '--retry-after-reboot'
            runner.time.sleep.side_effect = lambda _: path.write_text(json.dumps({'last_success': {'completed_at': 'newer'}}))
            self.assertEqual(runner.main(), 0)
            runner.replicate.assert_not_called()
            self.assertEqual(json.loads(path.read_text())['last_success']['completed_at'], 'newer')

    def test_job_lock_and_unavailable_boot_id_prevent_duplicate_execution(self):
        with self.fixture() as (state, _):
            self.interrupt(signal.SIGTERM)
            saved = (state / 'status.json').read_bytes()
            sys.argv.append('--retry-after-reboot')
            runner.current_boot_id.return_value = None
            self.assertEqual(runner.main(), 0)
            runner.time.sleep.assert_not_called()
            runner.current_boot_id.return_value = BOOT_B
            with (state / 'job.lock').open('a') as lock:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                self.assertEqual(runner.main(), 0)
            self.assertEqual(runner.time.sleep.call_count, runner.BOOT_CHECKS)
            self.assertEqual((state / 'status.json').read_bytes(), saved)
            runner.replicate.assert_not_called()

    def test_unavailable_nas_stops_after_bounded_checks_and_records_failure(self):
        with self.fixture() as (state, previous):
            self.interrupt(signal.SIGTERM)
            sys.argv.append('--retry-after-reboot')
            runner.current_boot_id.return_value = BOOT_B
            with patch.object(runner, 'verify_key_copy', side_effect=OSError('offline')):
                self.assertEqual(runner.main(), 1)
            self.assertEqual(runner.time.sleep.call_count, runner.BOOT_CHECKS)
            saved = json.loads((state / 'status.json').read_text())
            self.assertNotIn('pending_boot_id', saved)
            self.assertEqual(saved['last_error']['type'], 'OSError')
            self.assertEqual(saved['last_success'], previous)
            runner.replicate.assert_not_called()

    def test_no_retry_loop_after_partial_backup(self):
        with self.fixture(fail_second=True) as (state, previous):
            self.interrupt(signal.SIGTERM)
            runner.current_boot_id.return_value = BOOT_B
            sys.argv.append('--retry-after-reboot')
            self.assertEqual(runner.main(), 1)
            runner.time.sleep.assert_called_once_with(120)
            status = json.loads((state / 'status.json').read_text())
            self.assertEqual(status['last_success'], previous)
            self.assertEqual(status['last_error']['type'], 'ValueError')
            self.assertNotIn('pending_boot_id', status)
            self.assertEqual(runner.replicate.call_count, 1)
            runner.prune_recorded_replicas.assert_not_called()


class RecoveryScheduleTests(unittest.TestCase):
    def test_new_and_existing_schedules_preserve_jobs_and_get_one_hook(self):
        before = 'SHELL=/bin/sh\n@reboot /usr/bin/other\n\n'
        after = '*/5 * * * * recovery_monitor.py\n'
        self.assertEqual(schedule.updated_crontab(before, False), before + schedule.SCHEDULE)
        original = before + schedule.LEGACY + after
        upgraded = schedule.updated_crontab(original, True)
        self.assertEqual(upgraded.replace(schedule.REBOOT + '\n', ''), original)
        self.assertEqual(upgraded.count('--retry-after-reboot'), 1)
        self.assertEqual(schedule.updated_crontab(upgraded, True), upgraded)

    def test_reject_conflicting_or_custom_schedules(self):
        for entries in ['', schedule.LEGACY * 2, schedule.LEGACY.replace('11 */4', '22 */4'),
                        schedule.LEGACY + schedule.REBOOT + '\n', schedule.LEGACY + schedule.SCHEDULE]:
            with self.subTest(entries=entries), self.assertRaises(SystemExit):
                schedule.updated_crontab(entries, True)
        with self.assertRaises(SystemExit):
            schedule.updated_crontab(schedule.LEGACY, False)


if __name__=='__main__': unittest.main()

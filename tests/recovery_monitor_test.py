import datetime
import fcntl
import io
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch, MagicMock
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'scripts'))
from recovery_monitor import recovery_health, alert_due, send_alert, ALERT_RECIPIENT
import recovery_monitor


class MonitorTests(unittest.TestCase):
    def test_deployment_excludes_health_writes_but_not_freshness_alerts(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(Path, 'home', return_value=Path(folder)), \
             patch.object(sys, 'argv', ['recovery_monitor.py', '--project', folder]), \
             patch.object(recovery_monitor, 'account_directory', return_value=[{'key': 'primary'}]), \
             patch.object(recovery_monitor, 'publish_health') as publish, \
             patch.object(recovery_monitor, 'load_smtp_configuration', return_value={}), \
             patch.object(recovery_monitor, 'send_alert') as send, patch('sys.stdout', new_callable=io.StringIO) as out:
            path = Path(folder) / '.git/dnr-deploy/deploy.lock'
            path.parent.mkdir(parents=True)
            with path.open('a') as deployment:
                fcntl.flock(deployment, fcntl.LOCK_EX)
                self.assertEqual(recovery_monitor.main(), 1)
                publish.assert_not_called()
                send.assert_called_once_with({}, False)
                self.assertIn('publication deferred', out.getvalue())
                fcntl.flock(deployment, fcntl.LOCK_UN)
                def check_lock(project, health):
                    with self.assertRaises(BlockingIOError):
                        fcntl.flock(deployment, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    return True
                publish.side_effect = check_lock
                self.assertEqual(recovery_monitor.main(), 1)
                publish.assert_called_once()
                self.assertIn('application health published', out.getvalue())
                fcntl.flock(deployment, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_publication_reports_only_safe_client_error_codes(self):
        with patch.object(recovery_monitor, 'resolve_service', return_value='fixture-db'), \
             patch.object(recovery_monitor.subprocess, 'run') as run, patch('sys.stderr', new_callable=io.StringIO) as log:
            run.return_value.returncode = 1
            run.return_value.stderr = 'ERROR 3144 (22032) at line 1: sensitive query text'
            self.assertFalse(recovery_monitor.publish_health('fixture', {'Status': 'Health report'}))
            self.assertEqual(log.getvalue(), 'Recovery health publication failed (MySQL error 3144).\n')
            self.assertNotIn('Health report', str(run.call_args.args[0]))
            run.return_value.stderr = 'Docker failure with sensitive information'
            self.assertFalse(recovery_monitor.publish_health('fixture', {}))
            self.assertIn('client exit 1', log.getvalue())
            self.assertNotIn('sensitive', log.getvalue())

    def test_publication_exception_does_not_prevent_backup_alerts(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(Path, 'home', return_value=Path(folder)), \
             patch.object(sys, 'argv', ['recovery_monitor.py']), \
             patch.object(recovery_monitor, 'account_directory', return_value=[{'key': 'primary'}]), \
             patch.object(recovery_monitor, 'publish_when_idle', side_effect=TimeoutError('sensitive query')), \
             patch.object(recovery_monitor, 'load_smtp_configuration', return_value={}), \
             patch.object(recovery_monitor, 'send_alert') as send, patch('sys.stderr', new_callable=io.StringIO) as log, \
             patch('sys.stdout', new_callable=io.StringIO) as out:
            self.assertEqual(recovery_monitor.main(), 1)
            send.assert_called_once_with({}, False)
            self.assertIn('application health publication unavailable', out.getvalue())
            self.assertEqual(log.getvalue(), 'Recovery health publication failed (TimeoutError).\n')

    def test_paused_directory_uses_receipt_but_backup_failures_and_age_still_alert(self):
        now = datetime.datetime.now(datetime.timezone.utc)
        status = {'expected_account_keys': ['primary'], 'last_success': {
            'snapshot_started_at': now.isoformat(), 'accounts': {'primary': {
                'snapshot_started_at': now.isoformat(), 'remote_directory': 'verified-copy'}}}}
        with tempfile.TemporaryDirectory() as folder:
            home = Path(folder)
            state = home / '.local/state/moed-backup'
            state.mkdir(parents=True)
            with patch.object(Path, 'home', return_value=home), \
                 patch.object(sys, 'argv', ['recovery_monitor.py', '--check-only']), \
                 patch.object(recovery_monitor, 'account_directory', side_effect=RuntimeError('Paused')), \
                 patch.object(recovery_monitor, 'deployment_status', return_value={'mode': 'maintenance'}), \
                 patch.object(recovery_monitor, 'send_alert') as send, patch('builtins.print'):
                (state / 'status.json').write_text(json.dumps(status))
                self.assertEqual(recovery_monitor.main(), 0)
                status['last_error'] = {'type': 'BackupError'}
                (state / 'status.json').write_text(json.dumps(status))
                self.assertEqual(recovery_monitor.main(), 1)
                status.pop('last_error')
                status['last_success']['accounts']['primary']['snapshot_started_at'] = (now - datetime.timedelta(hours=5)).isoformat()
                (state / 'status.json').write_text(json.dumps(status))
                self.assertEqual(recovery_monitor.main(), 1)
                send.assert_not_called()

    def test_health_requires_fresh_verified_success_and_no_error(self):
        now=datetime.datetime.now(datetime.timezone.utc)
        status={'expected_account_keys':['primary'], 'last_success':{'snapshot_started_at':now.isoformat(),'completed_at':now.isoformat(),
            'accounts':{'primary':{'snapshot_started_at':now.isoformat(),'remote_directory':'verified-copy'}}}}
        self.assertEqual(recovery_health(status)['Status'],'Healthy')
        status['last_error']={'type':'RuntimeError'}
        self.assertEqual(recovery_health(status)['Status'],'Attention required')
        for timestamp in ('invalid', (now+datetime.timedelta(hours=1)).isoformat(), now.replace(tzinfo=None).isoformat()):
            self.assertEqual(recovery_health({'last_success':{'snapshot_started_at':timestamp}})['Status'],'Attention required')
        self.assertEqual(recovery_health({})['Status'],'Attention required')
        status={'last_success':{'snapshot_started_at':(now-datetime.timedelta(hours=5)).isoformat()}}
        self.assertEqual(recovery_health(status)['Status'],'Attention required')

    def test_missing_new_or_stale_account_is_unhealthy(self):
        now=datetime.datetime.now(datetime.timezone.utc)
        accounts={key:{'snapshot_started_at':now.isoformat(),'remote_directory':key} for key in ('primary','test-account')}
        status={'expected_account_keys':list(accounts),'last_success':{'snapshot_started_at':now.isoformat(),'accounts':accounts}}
        self.assertEqual(recovery_health(status)['Status'],'Healthy')
        self.assertEqual(recovery_health(status,['primary','test-account','new-account'])['Status'],'Attention required')
        accounts['test-account']['snapshot_started_at']=(now-datetime.timedelta(minutes=271)).isoformat()
        self.assertEqual(recovery_health(status)['Status'],'Attention required')
        accounts['test-account']['snapshot_started_at']=(now-datetime.timedelta(minutes=269)).isoformat()
        self.assertEqual(recovery_health(status)['Status'],'Healthy')
        del accounts['test-account']
        self.assertEqual(recovery_health(status)['Status'],'Attention required')

    def test_alerts_are_deduplicated_and_recovery_is_sent_once(self):
        now=datetime.datetime.now(datetime.timezone.utc)
        self.assertTrue(alert_due({},False,now))
        self.assertFalse(alert_due({},True,now))
        failed={'healthy':False,'sent_at':now.isoformat()}
        self.assertFalse(alert_due(failed,False,now+datetime.timedelta(minutes=5)))
        self.assertTrue(alert_due(failed,False,now+datetime.timedelta(hours=6)))
        self.assertTrue(alert_due(failed,True,now))
        self.assertFalse(alert_due({'healthy':True,'sent_at':now.isoformat()},True,now))

    def test_tls_and_fixed_destination_without_secret_in_message(self):
        with tempfile.TemporaryDirectory() as folder:
            password=Path(folder)/'password'; password.write_text('synthetic-secret')
            config=dict(sender='backup@example.invalid',host='mail.example.invalid',connect_host='mail.example.invalid',peer='mail.example.invalid',port=587,encryption='starttls',username='fixture',password_file=str(password),ca=None)
            with patch('recovery_monitor.smtplib.SMTP') as smtp:
                send_alert(config,False)
                client=smtp.return_value
                client.starttls.assert_called_once()
                message=client.send_message.call_args.args[0]
                self.assertEqual(message['To'],ALERT_RECIPIENT)
                self.assertNotIn('synthetic-secret',message.as_string())
                client.close.assert_called_once()
            config['encryption']='none'
            with self.assertRaises(ValueError): send_alert(config,False)


if __name__=='__main__': unittest.main()

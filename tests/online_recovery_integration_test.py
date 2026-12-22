"""Online snapshot rehearsal against the runner's isolated, labelled project only."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import shutil
import threading
import time
import unittest
sys.path.insert(0, str(Path(__file__).resolve().parent.parent / 'scripts'))
from online_recovery_backup import create_online_backup, inspect
from deployment_backup import query
from recovery_host_files import host_recovery_files
from recovery_key_setup import protect_key
from recovery_monitor import publish_health, resolve_service
from replicate_verified_backup_test import FakeSMB
from recovery_restore_drill import drill


@unittest.skipUnless(os.getenv('DNR_INTEGRATION_TARGET') == 'disposable', 'isolated recovery fixture required')
class OnlineRecoveryTests(unittest.TestCase):
    def test_recovery_report_is_a_json_object_and_refreshes_in_place(self):
        db = os.environ['DNR_RECOVERY_TEST_DB']
        labels = inspect(db)['Config']['Labels']
        self.assertEqual(labels['org.dnr.disposable-test'], os.environ['DNR_ISOLATION_TOKEN'])
        project = labels['com.docker.compose.project']
        self.assertEqual(inspect(resolve_service(project, 'db'))['Id'], inspect(db)['Id'])
        read = ("SET NAMES utf8mb4; SELECT JSON_TYPE(state_json),checked_at,state_json "
                "FROM dnr.data_management_health WHERE name='recovery'")
        self.assertEqual(query(db, read), '')
        previous = ''
        for report in [{'Status': 'Attention required', 'Accounts covered': 1, 'Detail': "L'été 🔐"},
                       {'Status': 'Healthy', 'Accounts covered': 2, 'Last failure': None}]:
            self.assertTrue(publish_health(project, report))
            kind, checked_at, stored = query(db, read).split('\t', 2)
            self.assertEqual(kind, 'OBJECT')
            self.assertEqual(json.loads(stored), report)
            self.assertGreater(checked_at, previous)
            previous = checked_at

    def test_snapshot_while_writes_continue_and_files_restore(self):
        db, web = os.environ['DNR_RECOVERY_TEST_DB'], os.environ['DNR_RECOVERY_TEST_WEB']
        for container in (db, web):
            self.assertEqual(inspect(container)['Config']['Labels']['org.dnr.disposable-test'], os.environ['DNR_ISOLATION_TOKEN'])
        query(db, 'CREATE TABLE dnr.recovery_test_counter (id INT PRIMARY KEY, counter INT NOT NULL) ENGINE=InnoDB')
        query(db, 'INSERT INTO dnr.recovery_test_counter VALUES (1,0)')
        subprocess.run(['docker', 'exec', '-i', '-u', 'www-data', web, 'php'], input='''<?php
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/persistent_file_helpers.php';
storePersistentFile($conn, str_repeat('recovery fixture', 100), 'recovery-test.txt', 'text/plain');
// Exercise MessageMonkey relationships, frozen exports, and encrypted responses
// as part of the same account snapshot and replacement-host decryption check.
require_once '/var/www/html/audience_store.php';
$store = new AudienceStore($conn, 1, 1, 'Recovery fixture');
$tag = $store->saveTag('Recovery tag', 0, 0);
$contact = $store->savePerson(['email'=>'recovery@example.test', 'first_name'=>'Recovery',
    'email_status'=>'non-subscribed', 'tag_ids'=>[$tag]]);
$store->saveNote($contact, 'Restored connection history', 0, 0);
$export = $store->queueSelection('export', 'Recovery export', ['c.audience_id=? AND c.id=?', [1,$contact]]);
$store->processJob($export);
$form = $store->saveCollection(['kind'=>'survey', 'name'=>'Recovery survey']);
$store->collectionOperation($form, 1, 'publish');
$resource = $store->collectionResource($form);
$store->write('INSERT INTO marketing_collection_responses(audience_id,resource_id,revision_id,receipt_hash,visitor_hash,contact_id,payload_ciphertext) VALUES (1,?,?,?,?,?,?)',
    [$form,$resource['published_revision'],hash('sha256','recovery receipt'),hash('sha256','recovery visitor'),$contact,
    Dnr\\Security\\ApplicationKey::seal('{"answer":"Encrypted recovery fixture"}')]);
''', text=True, check=True)
        stopped = threading.Event()
        errors = []
        def writer():
            try:
                while not stopped.is_set():
                    query(db, 'UPDATE dnr.recovery_test_counter SET counter=counter+1 WHERE id=1')
                    stopped.wait(.15)
            except Exception as error:
                errors.append(error)
        thread = threading.Thread(target=writer)
        thread.start()
        try:
            with tempfile.TemporaryDirectory(prefix='dnr-online-rehearsal-') as folder:
                started = time.monotonic()
                receipt = create_online_backup(db, web, os.environ['DNR_RECOVERY_TEST_PASSWORD'], folder, 'test', 'test')
                fixture = Path(folder) / 'host-fixture'
                fixture.mkdir(); (fixture / 'secrets').mkdir()
                (fixture / '.env').write_text('TEST_CONFIGURATION=true\n')
                (fixture / 'VERSION').write_text('test')
                (fixture / 'secrets/test_key').write_text('synthetic recovery secret')
                # Build the replacement source from this checkout, but use only
                # this disposable project's synthetic secrets and data.
                source = Path(__file__).resolve().parent.parent
                shutil.copytree(source/'src', fixture/'src')
                shutil.copytree(source/'migrations', fixture/'migrations')
                for mount in inspect(web)['Mounts']:
                    if mount['Destination'] in ('/run/secrets/dnr_2fa_encryption_key', '/run/secrets/dnr_inbound_routing_key'):
                        shutil.copyfile(mount['Source'], fixture/'secrets'/Path(mount['Destination']).name)
                subprocess.run(['git', 'init', '-q', str(fixture)], check=True)
                subprocess.run(['git', '-C', str(fixture), 'add', 'VERSION', 'src', 'migrations'], check=True)
                subprocess.run(['git', '-C', str(fixture), '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'fixture'], check=True)
                work = Path(receipt['backup_path']).parent
                recovery = host_recovery_files(fixture, work, inspect(web)['Image'], Path(os.environ['DNR_RECOVERY_TEST_PASSWORD']))
                self.assertEqual(len(recovery), 2)
                phrase = Path(folder) / 'test-passphrase'
                phrase.write_text('synthetic test recovery passphrase only')
                keyfolder = Path(folder) / 'key-fixture'; keyfolder.mkdir()
                self.assertEqual(len(protect_key(Path(os.environ['DNR_RECOVERY_TEST_PASSWORD']), phrase,
                    inspect(web)['Image'], FakeSMB(), keyfolder, 'recovery-key-fixture.dnrenc')), 64)
                self.assertTrue(receipt['restore_verified'])
                self.assertGreaterEqual(receipt['persistent_files']['file_count'], 1)
                self.assertIn('recovery_test_counter', receipt['database_state']['table_checksums'])
                for table in ('marketing_contacts', 'marketing_contact_tags', 'marketing_contact_events',
                              'marketing_notes', 'marketing_job_items', 'marketing_collection_responses'):
                    self.assertIn(table, receipt['database_state']['table_checksums'])
                self.assertGreater(int(query(db, 'SELECT counter FROM dnr.recovery_test_counter WHERE id=1')), 3)
                self.assertEqual(errors, [])
                self.assertTrue(inspect(web)['State']['Running'])
                directory = Path(receipt['backup_path']).parent
                self.assertEqual({p.name for p in directory.iterdir()}, {'receipt.json', 'database.sql.gz.dnrenc', 'uploaded-files.tar.gz.dnrenc', 'recovery-config.tar.gz.dnrenc', 'application-source.tar.dnrenc'})
                self.assertEqual(json.loads((directory / 'receipt.json').read_text()), receipt)
                print('Online snapshot, continued writes and file verification passed in %.1fs' % (time.monotonic() - started))
                receipt['recovery_files'] = recovery
                (directory/'receipt.json').write_text(json.dumps(receipt))
                result = drill(directory, os.environ['DNR_RECOVERY_TEST_PASSWORD'])
                self.assertTrue(result['administrator_password_and_mfa_verified'])
                self.assertTrue(result['record_pages_verified'])
                self.assertTrue(result['database_matches'])
                self.assertTrue(result['outbound_network_blocked'])
                self.assertTrue(result['session_invalidated'])
                self.assertTrue(result['mail_held_pending_reconciliation'])
                report = os.getenv('DNR_RECOVERY_DRILL_REPORT')
                if report:
                    Path(report).write_text(json.dumps(result,indent=2)+'\n')
                print('Isolated replacement application restore passed: ' + json.dumps(result))
        finally:
            stopped.set(); thread.join(timeout=10)
            query(db, 'DROP TABLE dnr.recovery_test_counter')


if __name__ == '__main__':
    unittest.main()

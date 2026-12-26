"""Rehearse the deployment backup only in an explicitly disposable CI database."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
import unittest

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / 'scripts'))
from deploy_release_host import verified_backups
from deployment_backup import create_verified_backup, fingerprint, migrate_isolated_restore, query


@unittest.skipUnless(os.getenv('DNR_INTEGRATION_TARGET') == 'disposable'
                     and os.getenv('DNR_DEPLOYMENT_BACKUP_CONTAINER'),
                     'requires the isolated deployment-backup fixture')
class DeploymentBackupIntegration(unittest.TestCase):
    def compare_fingerprints(self, container):
        # Local benchmark only. Keep the slow reference queries out of release CI.
        start = time.monotonic()
        batched = fingerprint(container)
        elapsed = time.monotonic() - start
        start = time.monotonic()
        tables = query(container, "SELECT TABLE_NAME FROM information_schema.tables "
                       "WHERE TABLE_SCHEMA='dnr' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME").splitlines()
        self.assertEqual(tables, list(batched['row_counts']))
        counts = {name: int(query(container, f'SELECT COUNT(*) FROM dnr.`{name}`')) for name in tables}
        checksums = {name: query(container, f'CHECKSUM TABLE dnr.`{name}`').split('\t')[-1] for name in tables}
        self.assertEqual(counts, batched['row_counts'])
        self.assertEqual(checksums, batched['table_checksums'])
        print(f'{len(tables)} tables matched. Individual counts and checksums took {time.monotonic()-start:.2f}s. '
              f'Full batched fingerprint took {elapsed:.2f}s.', flush=True)

    def test_restore_and_encryption_verification(self):
        container = os.environ['DNR_DEPLOYMENT_BACKUP_CONTAINER']
        if os.getenv('DNR_DEPLOYMENT_BACKUP_BENCHMARK') == '1':
            self.compare_fingerprints(container)
        image = subprocess.check_output(['docker', 'inspect', '--format', '{{.Image}}', container], text=True).strip()
        commit = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
        with tempfile.TemporaryDirectory(prefix='dnr-backup-rehearsal-') as directory:
            migrations = Path(directory) / 'candidate-migrations'
            shutil.copytree(ROOT / 'migrations', migrations)
            name = '99999999_release_rehearsal_fixture.sql'
            migration = 'CREATE TABLE release_rehearsal_fixture (id INT PRIMARY KEY);\n'
            (migrations / name).write_text(migration)
            with (migrations / 'order.txt').open('a') as order:
                order.write('\n' + name + '\n')
            checksum = hashlib.sha256(migration.encode()).hexdigest()

            def verify(restored):
                migrate_isolated_restore(restored, migrations, ROOT / 'scripts/migrate.sh', require_encryption=True)
                self.assertEqual(query(restored, "SELECT checksum FROM dnr.schema_migrations "
                    f"WHERE migration_name='{name}' AND state='applied'"), checksum)
                self.assertEqual(query(restored, 'SELECT COUNT(*) FROM dnr.release_rehearsal_fixture'), '0')
                return {'fixture_migration': checksum}

            def backup(target):
                return create_verified_backup(container, image, os.environ['DNR_DEPLOYMENT_BACKUP_APP_IMAGE'],
                    commit, (ROOT / 'VERSION').read_text().strip(),
                    os.environ['DNR_DEPLOYMENT_BACKUP_PASSWORD_FILE'], Path(directory) / target, restore_verifier=verify)

            if os.getenv('DNR_DEPLOYMENT_BACKUP_BENCHMARK') == '1':
                # Two independent encrypted archives and isolated restores of the same paused fixture.
                receipt, members = verified_backups(lambda: backup('backups'), lambda: [
                    {'account_key': 'fixture', 'backup': backup('member')}], ['fixture'], 2)
                member = members[0]['backup']
                self.assertNotEqual(receipt['backup_path'], member['backup_path'])
                self.assertEqual(member['restore_qualification'], {'fixture_migration': checksum})
                self.assertEqual(member['database_state'], receipt['database_state'])
            else:
                receipt = backup('backups')
            self.assertEqual(receipt['restore_qualification'], {'fixture_migration': checksum})
            self.assertEqual(query(container, "SELECT COUNT(*) FROM information_schema.tables "
                "WHERE table_schema='dnr' AND table_name='release_rehearsal_fixture'"), '0')
            self.assertTrue(receipt['restore_verified'])
            self.assertTrue(receipt['database_state']['table_checksums'])
            archive = Path(receipt['backup_path'])
            self.assertTrue(archive.is_file())
            self.assertEqual(json.loads(archive.with_name('receipt.json').read_text()), receipt)
            if 'stored_files' in receipt['database_state']['row_counts']:
                self.assertIsNotNone(receipt['persistent_files'])
                self.assertTrue(Path(receipt['persistent_files']['backup_path']).is_file())
                self.assertEqual(receipt['persistent_files']['file_count'], receipt['database_state']['row_counts']['stored_files'])
                self.assertFalse(archive.with_name('uploaded-files.tar.gz').exists())
                self.assertFalse(archive.with_name('verified-files.tar.gz').exists())
            self.assertFalse(archive.with_name('database.sql.gz').exists())
            self.assertFalse(archive.with_name('verified.sql.gz').exists())


if __name__ == '__main__': unittest.main()

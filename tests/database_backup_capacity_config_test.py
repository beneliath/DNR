"""Validate effective backup budgets and timeout ordering without starting services."""
import json
import os
from pathlib import Path
import re
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
MIB = 1024 ** 2
GIB = 1024 ** 3


class BackupCapacityConfigurationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        environment = {key: value for key, value in os.environ.items()
                       if not key.startswith(('DNR_', 'COMPOSE_', 'MYSQL_'))}
        result = subprocess.run([
            'docker', 'compose', '--env-file', '/dev/null', '-p', 'backup-capacity-contract',
            '-f', str(ROOT / 'docker-compose.yaml'), '--profile', 'maintenance',
            'config', '--format', 'json',
        ], env=environment, check=True, capture_output=True, text=True)
        cls.services = json.loads(result.stdout)['services']

    def temporary_bytes(self, name):
        mount = next(item for item in self.services[name]['tmpfs'] if item.startswith('/tmp:'))
        amount, suffix = re.search(r'size=(\d+)([mg])', mount).groups()
        return int(amount) * {'m': MIB, 'g': GIB}[suffix]

    def test_export_and_restore_have_consistent_limits(self):
        for name in ['web', 'backup', 'maintenance']:
            with self.subTest(service=name):
                self.assertEqual(int(self.services[name]['environment']['DNR_DATABASE_BACKUP_MAX_BYTES']), 0)

    def test_atomic_restore_has_private_mysql_spill_space(self):
        self.assertGreaterEqual(self.temporary_bytes('db'), 2 * GIB)
        mount, = [item for item in self.services['db']['tmpfs'] if item.startswith('/tmp:')]
        self.assertTrue({'rw', 'noexec', 'nosuid'} <= set(mount.split(':', 1)[1].split(',')))
        self.assertIn('tmpdir=/tmp', (ROOT / 'docker/mysql-encryption.cnf').read_text())

    def test_disk_backed_storage_is_isolated(self):
        backup = self.services['backup']
        self.assertLessEqual(self.temporary_bytes('backup'), 64 * MIB)
        self.assertLessEqual(int(backup['mem_limit']), 2 * GIB)
        self.assertIn('/usr/local/bin/dnr-backup-entrypoint', backup['entrypoint'])
        self.assertEqual(backup['healthcheck']['test'], ['CMD', 'php', '/opt/dnr/bin/check_database_backup_health.php'])
        self.assertTrue(any(v.get('source') == 'backup_jobs' for v in backup['volumes']))
        self.assertTrue(any(v.get('source') == 'backup_restore_work' for v in self.services['maintenance']['volumes']))
        for name in ('web', 'downloads'):
            self.assertFalse(any(v.get('source') in ('backup_jobs', 'backup_restore_work') for v in self.services[name]['volumes']))
            self.assertNotIn('MYSQL_BACKUP_PASSWORD_FILE', self.services[name]['environment'])
        self.assertTrue(any(v.get('source') == 'uploaded_files' and v.get('read_only') for v in backup['volumes']))

    def test_jobs_are_independent_of_request_timeout(self):
        endpoint = (ROOT / 'scripts/backup_endpoint.php').read_text()
        self.assertNotIn('createDatabaseBackup(', endpoint)
        self.assertIn('enqueueDatabaseBackup', endpoint)
        ingress = (ROOT / 'docker/apache-ingress.conf').read_text()
        self.assertIn('database_backup_download', ingress)
        self.assertNotIn('timeout=930', ingress)
        self.assertIn('timeout --signal=TERM --kill-after=10s 6h', (ROOT / 'docker/backup-entrypoint.sh').read_text())

    def test_image_qualification_preserves_private_storage(self):
        result = subprocess.run([
            'docker', 'compose', '--env-file', '/dev/null', '-p', 'backup-capacity-contract',
            '-f', str(ROOT / 'docker-compose.yaml'),
            '-f', str(ROOT / 'docker-compose.dev.yaml'),
            '-f', str(ROOT / 'docker-compose.ci-image.yaml'),
            '--profile', 'maintenance', 'config', '--format', 'json',
        ], env={key: value for key, value in os.environ.items()
                if not key.startswith(('DNR_', 'COMPOSE_', 'MYSQL_'))},
            check=True, capture_output=True, text=True)
        qualified = json.loads(result.stdout)['services']
        private_storage = {'backup_jobs', 'backup_restore_work', 'audience_exports'}
        for name in ('backup', 'maintenance', 'web', 'downloads', 'audience-jobs'):
            def mounts(services):
                return {(v['source'], v['target'], v.get('read_only', False))
                        for v in services[name]['volumes'] if v.get('source') in private_storage}
            with self.subTest(service=name):
                self.assertEqual(mounts(qualified), mounts(self.services))

if __name__ == '__main__':
    unittest.main()

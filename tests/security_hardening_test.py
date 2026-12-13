"""Offline tests for deployment, advisory and recovery policy."""
import datetime
import hashlib
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'scripts'))
import recovery_accounts
import security_scans
from deployment_preflight import scanner_capacity_issues
from recovery_key_setup import verify_key_copy
from storage_worker_secrets import prepare
from verify_nas_recovery import recovery_metrics, MAX_SNAPSHOT_AGE_SECONDS


class SecurityHardeningTests(unittest.TestCase):
    def test_credentials_are_per_role_and_existing_files_are_preserved(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            primary = prepare(root)
            member = prepare(root, member=True)
            self.assertEqual(primary.keys(), member.keys())
            values = [p.read_bytes() for p in [*primary.values(), *member.values()]]
            self.assertEqual(4, len(set(values)))
            self.assertEqual(values[:2], [p.read_bytes() for p in prepare(root).values()])
            root.chmod(0o755)
            with self.assertRaises(ValueError):
                prepare(root)

    def test_scanner_capacity_counts_stopped_instances(self):
        containers = [{'State':{'Running':running}, 'Config':{'Labels':{
            'com.docker.compose.project':project, 'com.docker.compose.service':'document-scanner'}}}
            for project, running in [('a', True), ('b', False)]]
        ceiling = (4096 + 128) * 1024**2
        self.assertTrue(scanner_capacity_issues(['a','b'], containers, ceiling - 1))
        self.assertFalse(scanner_capacity_issues(['a','b'], containers, ceiling))

    def test_deployed_inventory_uses_exact_ids_including_optional_services(self):
        digest = 'sha256:' + 'c' * 64
        with patch.object(recovery_accounts, 'account_directory', return_value=[{'project':'a'},{'project':'b'}]), \
                patch.object(security_scans, 'output', side_effect=['c1',digest+' web','c2',digest+' document-scanner']):
            self.assertEqual({digest:['a/web','b/document-scanner']}, security_scans.deployed_images('a'))
        with patch.object(recovery_accounts, 'account_directory', return_value=[{'project':'a'}]), \
                patch.object(security_scans, 'output', return_value=''):
            with self.assertRaises(ValueError):
                security_scans.deployed_images('a')

    def test_advisories_are_version_specific_and_expire(self):
        finding = dict(Severity='HIGH', VulnerabilityID='sample', PkgName='lib', InstalledVersion='1')
        report = dict(Results=[dict(Vulnerabilities=[finding])])
        key = ('image', 'sample', 'lib', '1')
        today = datetime.date(2026, 12, 13)
        def failures(assignments):
            return list(security_scans.advisory_failures(report, 'image', assignments, today))
        self.assertTrue(failures({}))
        entry = {'owner':'', 'review_by':'2026-12-14'}
        self.assertTrue(failures({key:entry}))
        entry['owner'] = 'Platform'
        self.assertFalse(failures({key:entry}))
        self.assertTrue(failures({('other', *key[1:]):entry}))
        self.assertTrue(failures({key:dict(entry, review_by='2026-12-12')}))
        finding.update(Severity='CRITICAL', FixedVersion='2')
        self.assertTrue(failures({key:entry}))

    def test_recovery_budgets_are_independent(self):
        start = datetime.datetime(2026,12,13,12,tzinfo=datetime.timezone.utc)
        def within(age, elapsed):
            snapshot = start - datetime.timedelta(seconds=age)
            return recovery_metrics(snapshot.isoformat(), start.isoformat(), elapsed, 1200)['targets_met']
        self.assertTrue(within(MAX_SNAPSHOT_AGE_SECONDS, 1200))
        self.assertFalse(within(MAX_SNAPSHOT_AGE_SECONDS + 1, 1200))
        self.assertFalse(within(0, 1201))
        with self.assertRaises(ValueError):
            within(-300, 3)

    def test_encrypted_key_copy_is_read_back_and_verified(self):
        class Store:
            def run(self, command):
                verb, _, path = command.split()
                assert verb == 'get'
                Path(path).write_bytes(b'fixture')
        receipt = dict(remote_path='recovery-key-' + 'a'*24 + '.dnrenc',
                       sha256=hashlib.sha256(b'fixture').hexdigest())
        verify_key_copy(Store(), receipt)
        with self.assertRaises(ValueError):
            verify_key_copy(Store(), dict(receipt, sha256='0'*64))
        with self.assertRaises(ValueError):
            verify_key_copy(Store(), dict(receipt, remote_path='other-file'))


if __name__ == '__main__':
    unittest.main()

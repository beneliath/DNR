"""Offline tests for deployment, advisory and recovery policy."""
import datetime
import hashlib
import json
import subprocess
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
    def test_fresh_database_shared_read_only_across_all_ten_image_reports(self):
        inventory = {f'ghcr.io/example/{name}@sha256:' + 'a' * 64: [name]
                     for name in ('app', 'bridge', 'database', 'ingress', 'scanner')}
        commands = []

        def download(command):
            cache = Path(command[command.index('-v') + 1].removesuffix(':/cache')) / 'db'
            cache.mkdir()
            (cache / 'trivy.db').write_bytes(b'fixture')
            (cache / 'metadata.json').write_text('{"NextUpdate":"2099-01-01T00:00:00Z"}')
            return subprocess.CompletedProcess(command, 0)

        def run(command, *, check, stdout=None):
            self.assertTrue(check)
            if command[1:3] == ['image', 'save']:
                Path(command[4]).touch()
                return
            self.assertIn(security_scans.SCANNER, command)
            self.assertIn('--skip-db-update', command)
            self.assertIn('--input', command)
            self.assertNotIn('/var/run/docker.sock', ' '.join(command))
            commands.append(command)
            stdout.write(b'{"Metadata":{},"Results":[{}]}')

        with tempfile.TemporaryDirectory() as folder, patch.object(security_scans, 'fetch', side_effect=download) as fetch, \
                patch.object(security_scans, 'output', side_effect=['commit'] + ['[{"Config":{}}]'] * 5), \
                patch.object(security_scans, 'verify_scanned_image') as verify, patch.object(subprocess, 'run', side_effect=run):
            security_scans.scan_images(inventory, Path(folder))
            fetch.assert_called_once()
            self.assertIn('--download-db-only', fetch.call_args.args[0])
            self.assertEqual(verify.call_count, 5)
            self.assertEqual([c[c.index('--format') + 1] for c in commands], ['json', 'cyclonedx'] * 5)
            mounts = {c[c.index('-v') + 1] for c in commands}
            self.assertEqual(len(mounts), 1)
            self.assertTrue(mounts.pop().endswith(':/root/.cache/trivy/db:ro'))

    def test_stale_or_missing_database_never_starts_a_scan(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(subprocess, 'run') as run:
            db = Path(folder)
            for data in ({}, {'NextUpdate': 'bad'}, {'NextUpdate': '2021-01-01T01:00:00Z'}):
                (db / 'metadata.json').write_text(json.dumps(data))
                with self.subTest(data=data), self.assertRaises((KeyError, ValueError)):
                    security_scans.scan_file(db, 'image', db / 'archive.tar', 'json', None)
            run.assert_not_called()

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

    def test_release_review_is_bound_to_one_qualified_image_and_package(self):
        repo = 'ghcr.io/example/app'
        digest = repo + '@sha256:' + 'b' * 64
        image_id = 'sha256:' + 'a' * 64
        commit = 'c' * 40
        labels = {'org.opencontainers.image.version':'2.12.17',
                  'org.opencontainers.image.revision':commit}
        metadata = dict(Architecture='amd64', Id=image_id, RepoDigests=[digest], Config={'Labels':labels})
        recipe = security_scans.ROOT / 'Dockerfile'
        entry = dict(repository=repo, version='2.12.17', os='debian 13.8', dockerfile='Dockerfile',
                     dockerfile_sha256=hashlib.sha256(recipe.read_bytes()).hexdigest(),
                     reviewed_image=repo+'@sha256:'+'d'*64, owner='reviewer', review_by='2026-12-20',
                     findings=[dict(id='advisory', severity='HIGH', packages=['example'], version='1')])
        def bind(image=digest, review=entry, revision=commit, release='2.12.17', distro='13.8'):
            return list(security_scans.bind_release_reviews([review], image, metadata,
                        dict(Family='debian', Name=distro), revision, release))
        self.assertEqual(bind()[0]['image'], digest)
        self.assertEqual(bind(image_id)[0]['digest'], digest)
        self.assertFalse(bind(repo + '@sha256:' + 'e'*64))
        self.assertFalse(bind(review=dict(entry, repository='ghcr.io/example/other')))
        self.assertFalse(bind(review=dict(entry, dockerfile_sha256='0'*64)))
        self.assertFalse(bind(distro='13.9'))
        self.assertFalse(bind(revision='e'*40))
        self.assertFalse(bind(release='2.12.18'))
        assignments = {(digest,'advisory','example','1'):bind()[0]}
        finding = dict(VulnerabilityID='advisory', PkgName='example', InstalledVersion='1', Severity='HIGH')
        def failures(day=20, **changes):
            report = {'Results':[{'Vulnerabilities':[dict(finding, **changes)]}]}
            return list(security_scans.advisory_failures(report, digest, assignments, datetime.date(2026,12,day)))
        self.assertFalse(failures())
        for changes in [dict(Severity='CRITICAL'), dict(PkgName='other'), dict(InstalledVersion='2'),
                        dict(VulnerabilityID='new'), dict(FixedVersion='2'), dict(day=21)]:
            with self.subTest(changes=changes):
                self.assertTrue(failures(**changes))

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

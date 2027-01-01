"""Fallback eligibility, scanner identity, and release policy. No Docker or network."""
import base64
from copy import deepcopy
from datetime import datetime, timedelta, timezone
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'scripts'))
import grype_scan as grype
import release_image_reviews as reviews
import security_scans as scans


class GrypeTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.now = datetime.now(timezone.utc)
        status = {'valid': True, 'schemaVersion': 'v6.1.11', 'built': (self.now - timedelta(hours=1)).isoformat(),
                  'from': 'https://grype.anchore.io/databases/v6/db.tar.zst?checksum=sha256%3A' + 'a' * 64}
        self.db = grype.Database(self.root, status)
        config = json.dumps({'architecture': 'amd64', 'rootfs': {'diff_ids': ['layer']}}).encode()
        self.target = dict(imageID='sha256:' + hashlib.sha256(config).hexdigest(),
                           config=base64.b64encode(config).decode(), layers=[dict(digest='layer')])
        self.match = dict(artifact=dict(name='pkg', version='1'),
                          vulnerability=dict(id='CVE-test', severity='Critical',
                                             fix=dict(state='not-fixed', versions=[])))
        self.native = dict(
            source=dict(type='image', target=self.target), distro=dict(name='debian', version='13.8'),
            descriptor=dict(name='grype', version=grype.VERSION,
                            db=dict(status=deepcopy(status), providers=dict(nvd={}, github={}, debian={}))),
            matches=[self.match])

    def test_only_overdue_or_transient_download_selects_fallback(self):
        for case in ['fresh', 'overdue', 'transient', 'malformed', 'integrity', 'auth', 'empty']:
            def download(cmd):
                db = Path(cmd[cmd.index('-v') + 1].removesuffix(':/cache')) / 'db'
                db.mkdir()
                (db / 'trivy.db').write_bytes(b'' if case == 'empty' else b'data')
                deadline = self.now + timedelta(hours=-1 if case == 'overdue' else 1)
                (db / 'metadata.json').write_text(json.dumps(dict(
                    NextUpdate='bad' if case == 'malformed' else deadline.isoformat())))
                error = {'transient': b'503 Service Unavailable', 'integrity': b'checksum mismatch i/o timeout',
                         'auth': b'401 unauthorized'}.get(case, b'')
                return subprocess.CompletedProcess(cmd, int(bool(error)), b'', error)

            with self.subTest(case=case), tempfile.TemporaryDirectory() as folder, \
                    patch.object(scans, 'fetch', side_effect=download), patch.object(grype, 'download') as fallback, \
                    patch.object(scans.sys, 'stderr'):
                if case in ('overdue', 'transient'):
                    self.assertIs(scans.fresh_database(folder), fallback.return_value)
                    fallback.assert_called_once()
                else:
                    if case == 'fresh':
                        self.assertEqual(scans.fresh_database(folder), Path(folder) / 'trivy/db')
                    else:
                        with self.assertRaises((ValueError, subprocess.CalledProcessError)):
                            scans.fresh_database(folder)
                    fallback.assert_not_called()

    def test_database_must_be_current_valid_and_from_anchore(self):
        for change in [dict(valid=False), dict(built=(self.now - timedelta(days=1)).isoformat()),
                       dict(built=(self.now + timedelta(days=1)).isoformat()), dict(built='2027-01-01'),
                       dict(schemaVersion='v5.0.0'), {'from': 'https://example.test/db'}]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                grype.check_status({**self.db.status, **change})

    def test_normalized_findings_use_existing_review_and_upgrade_policy(self):
        key = ('image', 'CVE-test', 'pkg', '1')
        assignment = dict(owner='Reviewer', review_by=self.now.date().isoformat(), severity='CRITICAL')
        def failures(assignments):
            report = grype.normalize(self.native, self.db)
            self.assertEqual(report['Scanner']['image'], grype.IMAGE)
            return list(scans.advisory_failures(report, 'image', assignments, self.now.date()))
        self.assertTrue(failures({}))
        self.assertTrue(failures({key: dict(assignment, severity='HIGH')}))
        self.assertTrue(failures({key: dict(assignment, review_by='2020-01-01')}))
        self.assertEqual(failures({key: assignment}), [])
        self.match['vulnerability']['fix'] = dict(state='fixed', versions=['2'])
        self.assertEqual(failures({key: assignment})[0][-1], scans.UPGRADE_REQUIRED)
        self.match['vulnerability']['fix']['versions'] = []
        with self.assertRaises(ValueError):
            failures({key: assignment})

    def test_only_exact_oracle_baseos_backports_can_use_a_current_review(self):
        self.native['distro'] = dict(name='oraclelinux', version='9.9')
        self.native['descriptor']['db']['providers']['oracle'] = {}
        rpm, v = self.match['artifact'], self.match['vulnerability']
        other = '10:3.8.10-4.el9_8_fips'
        rpm.update(name='gnutls', version='3.8.10-10.el9_9', type='rpm',
                   purl='pkg:rpm/ol/gnutls@3.8.10-10.el9_9?arch=x86_64&distro=ol-9.9')
        v.update(id='ELSA-2026-50346', severity='High', namespace='oracle:distro:oraclelinux:9',
                 dataSource='https://linux.oracle.com/errata/ELSA-2026-50346.html',
                 fix=dict(state='fixed', versions=[other]))
        report = grype.normalize(self.native, self.db)
        row, = report['Results'][0]['Vulnerabilities']
        self.assertEqual(row['OtherChannelFixedVersion'], other)
        self.assertEqual(row['InstalledBaseOSErrata'], ['ELSA-2026-4188', 'ELSA-2026-20612'])
        self.assertTrue(list(scans.advisory_failures(report, 'db', {}, self.now.date())))
        key = ('db', v['id'], rpm['name'], rpm['version'])
        review = dict(owner='Reviewer', review_by=self.now.date().isoformat(), severity='HIGH')
        self.assertFalse(list(scans.advisory_failures(report, 'db', {key: review}, self.now.date())))
        for obj, changes in [
                (v['fix'], dict(versions=[other, '3.8.10-11.el9_9'])),
                (v['fix'], dict(versions=['10:3.8.10-11.el9_9_fips'])),
                (v, dict(id='ELSA-other')), (v, dict(severity='Critical')), (v, dict(namespace='nvd:cpe')),
                (rpm, dict(version='3.8.10-1.el9_8')), (rpm, dict(name='openssl')), (rpm, dict(purl='')),
                (self.native['distro'], dict(version='9.8'))]:
            with self.subTest(change=changes), patch.dict(obj, changes):
                report = grype.normalize(self.native, self.db)
                failures = list(scans.advisory_failures(report, 'db', {key: review}, self.now.date()))
                self.assertEqual(failures[0][-1], scans.UPGRADE_REQUIRED)

    def test_incomplete_or_different_scans_never_pass(self):
        descriptor = self.native['descriptor']
        for obj, changes in [
                (descriptor, dict(version='other')), (descriptor['db'], dict(providers={})),
                (descriptor['db']['status'], dict(built=(self.now - timedelta(minutes=1)).isoformat())),
                (self.native, dict(matches=None)), (self.native, dict(ignoredMatches=[self.match])),
                (self.target, dict(imageID='other')), (self.target, dict(layers=[dict(digest='other')])),
                (self.match['vulnerability'], dict(severity='typo'))]:
            with self.subTest(change=changes), patch.dict(obj, changes), self.assertRaises(ValueError):
                grype.normalize(self.native, self.db)

    def test_scan_is_offline_read_only_and_warnings_or_failures_stop_it(self):
        source, destination = self.root / 'image.tar', self.root / 'image.grype.json'
        def run(cmd, *, stdout, **options):
            self.assertIn(grype.IMAGE, cmd)
            self.assertEqual(cmd[cmd.index('--network') + 1], 'none')
            self.assertIn('GRYPE_DB_AUTO_UPDATE=false', cmd)
            self.assertIn(f'{source}:/scan/image.tar:ro', cmd)
            self.assertIn(f'{self.root}:/cache:ro', cmd)
            self.assertNotIn('docker.sock', ' '.join(cmd))
            self.assertTrue(options['check'])
            stdout.write(json.dumps(self.native).encode())
            return subprocess.CompletedProcess(cmd, 0, stderr=error)
        with patch.object(subprocess, 'run', side_effect=run) as execute:
            error = b''
            self.assertEqual(grype.scan(self.db, source, destination)['Metadata']['DiffIDs'], ['layer'])
            error = b'no vulnerability data for this distro'
            with self.assertRaises(ValueError):
                grype.scan(self.db, source, destination)
            execute.side_effect = subprocess.CalledProcessError(1, 'scan')
            with self.assertRaises(subprocess.CalledProcessError):
                grype.scan(self.db, source, destination)

    def test_preflight_checks_exact_deployed_config_and_layers(self):
        report = grype.normalize(self.native, self.db)
        meta = report['Metadata']
        with patch.object(subprocess, 'run') as run, patch.object(grype, 'scan', return_value=report):
            run.return_value.returncode = 0
            self.assertEqual(reviews.grype_rescan(self.db, 'img', meta, self.root), report)
            for change in [dict(ImageID='different'), dict(DiffIDs=['other'])]:
                with self.assertRaises(ValueError):
                    reviews.grype_rescan(self.db, 'img', dict(meta, **change), self.root)


if __name__ == '__main__':
    unittest.main()

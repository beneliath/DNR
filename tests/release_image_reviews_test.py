"""Offline checks for early release qualification and exact advisory carry-forward."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts'))
import deployment_preflight
import release_image_reviews as reviews
import release_s1


class ReleaseReviews(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.path = self.root / reviews.REGISTER
        self.path.parent.mkdir()
        (self.root / 'Dockerfile').write_bytes(b'FROM test')
        self.commit = '1' * 40
        self.repo = 'ghcr.io/beneliath/dnr/app'
        self.image = self.repo + '@sha256:' + 'a' * 64
        self.row = dict(repository=self.repo, reviewed_image=self.repo + '@sha256:' + 'b' * 64,
                        version='2.3.4', dockerfile='Dockerfile', os='debian 13.8',
                        dockerfile_sha256=hashlib.sha256(b'FROM test').hexdigest(),
                        owner='reviewer', review_by='2099-01-01', findings=[
                            dict(id='CVE-test', packages=['package'], severity='HIGH', version='1.0')])
        self.signed = json.dumps([self.row], indent=2)
        self.path.write_text(self.signed)
        images = dict(app=self.image)
        self.manifest = dict(commit=self.commit, ci_run_id='123', version='2.3.4', images=images)
        self.record = self.root / '.git/dnr-deploy/current.json'
        self.record.parent.mkdir(parents=True)
        self.record.write_text(json.dumps(dict(outcome='success', phase='verified', commit=self.commit,
                                               manifest=self.manifest, private='never return')))
        self.evidence = dict(commit=self.commit, **deployment_preflight.qualified_scan(self.root, self.commit))
        self.finding = dict(VulnerabilityID='CVE-test', PkgName='package', InstalledVersion='1.0', Severity='HIGH')
        self.binding = dict(image=self.image, digest=self.image, image_id=self.image.split('@')[1],
                            commit=self.commit, owner='reviewer', review_by=self.row['review_by'],
                            reviewed_image=self.row['reviewed_image'], id='CVE-test', package='package',
                            version='1.0', severity='HIGH')
        self.meta = {'OS': dict(Family='debian', Name='13.8'), 'ImageConfig': {
            'architecture': 'amd64', 'config': {'Labels': {
                'org.opencontainers.image.version': '2.3.4', 'org.opencontainers.image.revision': self.commit}}}}

    def download(self, evidence, filename):
        with zipfile.ZipFile(filename, 'w') as z:
            z.writestr('manifest.json', json.dumps(self.manifest))
            z.writestr('images.json', json.dumps(self.manifest['images']))
            z.writestr('scans/image-advisories.json', json.dumps([self.binding]))
            report = dict(Metadata=self.meta, Results=[dict(Vulnerabilities=[self.finding])])
            z.writestr('scans/app.vulnerabilities.json', json.dumps(report))

    def prepare(self, target='2.3.5'):
        with patch.object(reviews, 'download_verified_scan', side_effect=self.download), \
                patch.object(reviews.subprocess, 'check_output', return_value=self.signed.encode()):
            return reviews.prepare(self.root, self.evidence, target)

    def test_only_identity_changes_and_retry_does_not_touch_operator_inputs(self):
        for version in ['2.3.5', '2.4.0', '3.0.0']:
            with self.subTest(version=version):
                self.path.write_text(self.signed)
                self.assertEqual(self.prepare(version), 1)
                self.assertEqual(json.loads(self.path.read_text()),
                                 [{**self.row, 'version': version, 'reviewed_image': self.image}])
                self.assertEqual(reviews.prepare(self.root, {}, version), 0)

    def test_fails_closed_without_mutating_register(self):
        changes = [
            (self.finding, dict(InstalledVersion='2.0')), (self.finding, dict(Severity='CRITICAL')),
            (self.finding, dict(FixedVersion='1.1')), (self.finding, dict(PkgName='different')),
            (self.finding, dict(VulnerabilityID='new')), (self.binding, dict(owner='other')),
            (self.binding, dict(review_by='2099-02-01')), (self.binding, dict(digest='wrong')),
            (self.binding, dict(image_id='wrong')), (self.binding, dict(commit='wrong')),
            (self.meta['OS'], dict(Name='14')), (self.meta['ImageConfig'], dict(architecture='arm64')),
            (self.manifest, dict(commit='wrong')), (self.evidence, dict(manifest_sha256='')),
        ]
        for target, values in changes:
            with self.subTest(change=values), patch.dict(target, values), self.assertRaises(ValueError):
                self.prepare()
            self.assertEqual(self.path.read_text(), self.signed)
        for override in [dict(owner='different'), dict(owner=''), dict(review_by='2020-01-01'),
                         dict(dockerfile_sha256='not-matched'), dict(reviewed_image='bad')]:
            text = json.dumps([{**self.row, **override}])
            self.path.write_text(text)
            with self.subTest(override=override), self.assertRaises(ValueError):
                self.prepare()
            self.assertEqual(self.path.read_text(), text)

    def test_preflight_only_exposes_verified_receipt_reference(self):
        self.assertEqual(set(self.evidence), {'commit', 'ci_run_id', 'manifest_sha256'})
        self.assertEqual(deployment_preflight.qualified_scan(self.root, 'another'), {})
        record = json.loads(self.record.read_text())
        self.record.write_text(json.dumps(dict(record, outcome='failed')))
        self.assertEqual(deployment_preflight.qualified_scan(self.root, self.commit), {})
        self.record.unlink()
        self.assertEqual(deployment_preflight.qualified_scan(self.root, self.commit), {})

    def test_archive_checksum_and_run_provenance(self):
        archive = self.root / 'scan.zip'
        blob = b'archive data'
        artifact = dict(name='release-' + self.commit, id=27, expired=False,
                        digest='sha256:' + hashlib.sha256(blob).hexdigest(),
                        workflow_run=dict(head_sha=self.commit, head_branch='main'))
        def download(cmd, stdout, **kwargs):
            self.assertIn('/artifacts/27/zip', cmd[-1])
            stdout.write(blob)
        for changes in [{}, dict(expired=True), dict(digest='wrong'),
                        dict(workflow_run=dict(head_sha=self.commit, head_branch='other'))]:
            response = json.dumps(dict(artifacts=[{**artifact, **changes}]))
            with self.subTest(change=changes), patch.object(subprocess, 'check_output', return_value=response), \
                    patch.object(subprocess, 'run', side_effect=download):
                if changes:
                    with self.assertRaises(ValueError):
                        reviews.download_verified_scan(self.evidence, archive)
                else:
                    reviews.download_verified_scan(self.evidence, archive)
                    self.assertEqual(archive.read_bytes(), blob)

    def test_local_label_failure_prevents_remote_operations(self):
        calls = []
        def check(args, **kwargs):
            calls.append(args)
            if args[-1] == 'tests/label_punctuation_test.php':
                raise subprocess.CalledProcessError(1, args)
        with patch.object(release_s1, 'run', side_effect=check), \
                patch.object(release_s1, 'git') as git, self.assertRaises(subprocess.CalledProcessError):
            release_s1.quick_preflight()
        self.assertIn(['php', 'tests/ui_label_title_case_test.php'], calls)
        git.assert_not_called()


if __name__ == '__main__':
    unittest.main()

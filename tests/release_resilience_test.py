"""Offline checks for interrupted releases, exact inputs and verified backups."""
from contextlib import ExitStack, nullcontext
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import threading
from types import SimpleNamespace
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / 'scripts'))
import ci_fetch
import deploy_release_host as host
import release_cache as cache
import release_estimates as estimates
import release_s1 as runner


class ReleasePreparation(unittest.TestCase):
    def test_checks_follow_the_affected_paths(self):
        def checks(*paths):
            return [c[-1] for c in runner.preflight_commands(paths)]
        self.assertEqual(checks('docs/release-workflow.md'), [])
        self.assertEqual(checks('src/templates/audience/giving-trend.php'), ['analyse', 'release-audience'])
        self.assertEqual(checks('scripts/deploy_release_host.py'), ['deployment-backup'])
        self.assertEqual(checks('migrations/new.sql', 'src/audience_view.php'),
                         ['analyse', 'database', 'deployment-backup'])

    def test_guide_cache_requires_exact_inputs_outputs_and_verified_dpi(self):
        with tempfile.TemporaryDirectory() as tmp, patch.object(cache.metadata, 'version', return_value='1'):
            root = Path(tmp)
            record = root / 'proof'
            guide = root / 'docs/message-monkey-user-guide'
            guide.mkdir(parents=True)
            (root / 'VERSION').write_text('1.2.3')
            cache.write_json(guide / 'build-report.json', {'version': '1.2.3'})
            report = dict(source_capture_dpi=460, minimum_effective_dpi=460)
            cache.write_json(guide / 'verification.json', report)
            for name in ('scripts/manual/guide-settings.json', 'scripts/message-monkey-manual/build.py',
                         'scripts/build-asset-manifest.mjs', 'src/templates/audience/manual-content.php',
                         'src/assets/audience-logo-transparent.svg',
                         'src/assets/docs/message-monkey-comprehensive-user-guide.pdf'):
                file = root / name
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_bytes(b'original')
            proof = cache.guide_proof(root, 'message-monkey')
            cache.write_json(record, proof)
            self.assertEqual(record.stat().st_mode & 0o777, 0o600)
            self.assertTrue(cache.guide_cached(root, record, 'message-monkey'))
            for name in ['scripts/manual/guide-settings.json', 'src/templates/audience/manual-content.php',
                         'src/assets/docs/message-monkey-comprehensive-user-guide.pdf', 'VERSION']:
                file = root / name
                original = file.read_bytes()
                file.write_bytes(b'changed')
                self.assertFalse(cache.guide_cached(root, record, 'message-monkey'))
                file.write_bytes(original)
            cache.write_json(guide / 'verification.json', dict(report, minimum_effective_dpi=459))
            self.assertFalse(cache.guide_cached(root, record, 'message-monkey'))
            with self.assertRaises(ValueError):
                cache.guide_proof(root, 'message-monkey')

    def test_estimates_track_ci_jobs_without_moving_a_missed_deadline(self):
        times = dict(pre_merge=600, post_merge=1500, maintenance=420)
        jobs = [dict(name='quality', status='completed', startedAt='2026-12-01T00:00:00Z'),
                dict(name='release-image', status='in_progress', startedAt='2026-12-01T00:10:00Z')]
        self.assertEqual(estimates.active_phase(jobs, 0)[0], 'images')
        jobs[-1].update(status='completed', completedAt='2026-12-01T00:18:00Z')
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'times'
            cache.write_json(path, {'samples': 'broken'})
            estimates.load(times, path)
            times['measured']['PR'] = 300
            estimates.record(times, path, jobs)
            estimates.load(times, path)
            self.assertEqual(times['history'], [dict(PR=300, checks=600, images=480)])
            self.assertEqual(estimates.remaining(times, 'images', 60), (501, 798))
            self.assertIsNone(estimates.remaining(times, 'images', 650))


class RegistryAndRecovery(unittest.TestCase):
    def test_layer_retry_matches_only_the_requested_repository_and_upload(self):
        failure = ('failed to copy: failed to do request: Put "https://ghcr.io/v2/example/dnr/app/'
                   'blobs/uploads/id": unexpected EOF')
        self.assertTrue(ci_fetch.interrupted_layer(failure, 'example/dnr/app'))
        self.assertFalse(ci_fetch.interrupted_layer(failure, 'example/dnr/bridge'))
        for unsafe in [failure.replace('blobs/uploads', 'manifests'), failure + ' digest mismatch',
                       failure + ' unauthorized', failure + '\nother error']:
            self.assertFalse(ci_fetch.interrupted_layer(unsafe, 'example/dnr/app'))

    def test_host_pull_timeouts_are_bounded_and_authentication_stops_immediately(self):
        pull = ['docker', 'pull', 'example/app']
        timeout = subprocess.TimeoutExpired(pull, 300)
        denied = subprocess.CompletedProcess(pull, 1, b'', b'401 unauthorized: unexpected EOF')
        with patch.object(subprocess, 'run', side_effect=[timeout, timeout, timeout, denied]) as execute, \
                patch.object(ci_fetch.time, 'sleep') as sleep, patch('sys.stderr'):
            with self.assertRaisesRegex(ValueError, 'exit 124'):
                host.run(pull)
            self.assertEqual(execute.call_count, 3)
            with self.assertRaisesRegex(ValueError, 'exit 1'):
                host.run(pull)
            self.assertEqual(execute.call_count, 4)
            self.assertEqual(sleep.call_count, 2)

    def test_parallel_backups_join_on_failure_and_require_every_restore(self):
        both_started = threading.Barrier(2, timeout=5)
        member_done = threading.Event()
        ok = dict(restore_verified=True)
        members = [dict(account_key='example', backup=ok)]

        def fail():
            both_started.wait()
            raise ValueError('restore failed')

        def member():
            both_started.wait()
            member_done.set()
            return members

        with self.assertRaisesRegex(ValueError, 'restore failed'):
            host.verified_backups(fail, member, ['example'], 2)
        self.assertTrue(member_done.is_set())
        for workers in [1, 2]:
            self.assertEqual(host.verified_backups(lambda: ok, lambda: members, ['example'], workers), (ok, members))
            for primary, records in [({}, members), (ok, []), (ok, [dict(account_key='wrong', backup=ok)]),
                                     (ok, [dict(account_key='example', backup=dict(restore_verified=False))])]:
                with self.assertRaisesRegex(ValueError, 'fresh restore-verified'):
                    host.verified_backups(lambda: primary, lambda: records, ['example'], workers)

    def test_parallel_restore_requires_capacity_on_both_filesystems(self):
        space = SimpleNamespace(f_bavail=30, f_frsize=1024**3, f_files=50000, f_favail=30000)
        with patch.object(host.os, 'cpu_count', return_value=4), \
                patch.object(Path, 'read_text', return_value='MemAvailable: 10000000 kB') as memory, \
                patch.object(host, 'run', return_value='/docker'), \
                patch.object(host.os, 'statvfs', return_value=space) as fs:
            self.assertEqual(host.backup_concurrency('/app', []), 1)
            self.assertEqual(host.backup_concurrency('/app', ['member']), 2)
            self.assertEqual([call.args[0] for call in fs.call_args_list], ['/app', '/docker'])
            space.f_favail = 1
            self.assertEqual(host.backup_concurrency('/app', ['member']), 1)
            space.f_favail = 30000
            memory.return_value = 'MemAvailable: 100 kB'
            self.assertEqual(host.backup_concurrency('/app', ['member']), 1)
            memory.side_effect = OSError()
            self.assertEqual(host.backup_concurrency('/app', ['member']), 1)


class InterruptedRelease(unittest.TestCase):
    """Exercise the real checkpoint and CLI with disposable state and offline remotes."""

    def setUp(self):
        stack = ExitStack()
        self.addCleanup(stack.close)
        state = Path(stack.enter_context(tempfile.TemporaryDirectory()))
        stack.enter_context(patch.object(runner, 'STATE_DIRECTORY', state))
        stack.enter_context(patch('sys.stdout', new_callable=io.StringIO))
        self.progress = dict(bump='patch', version='1.2.3', branch='development/patch', qualify_only=False,
                             pr=dict(number=12, url='https://example.test/pr/12'), base='a' * 40, head='b' * 40,
                             deployed='a' * 40, merged='c' * 40, main_published=True, ci_run_id=123,
                             backup_review=dict(decision='unchanged', reason='Display only.', areas=[]))
        self.pr = dict(state='MERGED', baseRefName='main', headRefName=self.progress['branch'],
                       headRefOid=self.progress['head'], url=self.progress['pr']['url'],
                       mergeCommit={'oid': self.progress['merged']})
        runner.save_progress(self.progress)
        self.calls = []
        self.jobs = [dict(name=name, conclusion='success') for name in ('integration', 'release-image')]
        self.host_attempts = 0
        self.preflight = stack.enter_context(patch.object(runner, 'quick_preflight',
            return_value=dict(commit=self.progress['deployed'])))
        stack.enter_context(patch.object(runner, 'deployed_commit', return_value=self.progress['deployed']))
        stack.enter_context(patch.object(runner, 'validate_checkout', return_value='main'))
        stack.enter_context(patch.object(runner, 'require_tools'))
        stack.enter_context(patch.object(runner, 'git', side_effect=self.git))
        stack.enter_context(patch.object(runner, 'run', side_effect=self.command))
        stack.enter_context(patch.object(runner.release_image_reviews, 'verified_scan', return_value=nullcontext()))
        self.screen = stack.enter_context(patch.object(runner.release_image_reviews, 'screen_deployed_images'))

    def git(self, *args):
        return {('status', '--porcelain', '--untracked-files=normal'): '',
                ('rev-parse', 'HEAD'): self.progress['merged'],
                ('rev-parse', 'origin/main'): self.progress['merged'],
                ('rev-parse', self.progress['merged'] + '^{tree}'): 'same tree',
                ('rev-parse', self.progress['head'] + '^{tree}'): 'same tree',
                ('show', self.progress['head'] + ':VERSION'): self.progress['version']}[args]

    def command(self, args, **options):
        self.calls.append(args)
        if args[:3] == ['gh', 'pr', 'view']:
            return json.dumps(self.pr)
        if args[:3] == ['gh', 'run', 'list']:
            return json.dumps([dict(headSha=self.progress['merged'], databaseId=123, conclusion='success')])
        if args[:3] == ['gh', 'run', 'view']:
            return json.dumps(dict(status='completed', conclusion='success', jobs=self.jobs))
        if args[:3] == ['gh', 'run', 'download']:
            self.assertEqual(args[3:6], ['123', '--name', 'release-' + self.progress['merged']])
            cache.write_json(args[-1] / 'manifest.json', dict(commit=self.progress['merged'],
                             ci_run_id=123, version=self.progress['version']))
            return
        if args[:2] == ['python3', 'scripts/mirror_release.py']:
            cache.write_json(args[-1], {'remotes': ['origin', 'gitlab']})
            return
        if args == ['scripts/deployment_notice.sh', 'start']:
            return 'e' * 32
        if args == ['scripts/deploy_s1.sh', self.progress['merged']]:
            self.host_attempts += 1
            if self.host_attempts == 1:
                raise subprocess.CalledProcessError(1, args)
            return
        self.assertIn(args[:2], [['git', 'fetch'], ['git', 'switch'], ['git', 'merge'],
                                 ['python3', 'scripts/ai_help/check_source_hashes.py'],
                                 ['python3', 'scripts/release_manifest.py']])

    def test_interrupted_after_tag_rechecks_without_republishing(self):
        with self.assertRaises(subprocess.CalledProcessError):
            runner.main(['patch', '--resume'])
        self.assertTrue(cache.read_json(runner.checkpoint_path())['published'])
        runner.main(['patch', '--resume'])
        self.assertTrue(cache.read_json(runner.checkpoint_path())['completed'])
        self.assertEqual(self.preflight.call_count, 2)
        self.assertEqual(self.screen.call_count, 2)
        self.assertEqual(self.host_attempts, 2)
        self.assertEqual([('--publish' in c) for c in self.calls if c[1] == 'scripts/mirror_release.py'],
                         [True, False])
        self.assertEqual(self.calls.count(['scripts/deployment_notice.sh', 'start']), 2)
        with self.assertRaisesRegex(ValueError, 'No matching pending'):
            runner.main(['patch', '--resume'])

    def test_changed_pr_host_and_mode_block_replay(self):
        for args in [['minor', '--resume'], ['patch', '--resume', '--qualify-only']]:
            with self.assertRaisesRegex(ValueError, 'No matching pending'):
                runner.main(args)
        with patch.dict(self.pr, headRefOid='d' * 40), self.assertRaisesRegex(ValueError, 'pull request'):
            runner.main(['patch', '--resume'])
        with patch.object(runner, 'git', return_value='modified'), self.assertRaisesRegex(ValueError, 'clean checkout'):
            runner.main(['patch', '--resume'])
        self.preflight.return_value = dict(commit='e' * 40)
        with self.assertRaisesRegex(ValueError, 's1 commit changed'):
            runner.main(['patch', '--resume'])
        self.assertEqual(self.host_attempts, 0)
        self.screen.assert_not_called()

    def test_skipped_main_job_blocks_publication(self):
        self.jobs.append(dict(name='quality', conclusion='skipped'))
        with self.assertRaisesRegex(ValueError, 'Incomplete final-main'):
            runner.main(['patch', '--resume'])
        self.assertFalse(any('scripts/mirror_release.py' in c for c in self.calls))

    def test_one_explicit_retry_only_for_proven_registry_interruption(self):
        ci = dict(databaseId=123, conclusion='failure')
        job = dict(databaseId=56, name='release-image', conclusion='failure',
                   steps=[dict(name='Build or reuse immutable candidates', conclusion='failure')])
        result = dict(headSha=self.progress['merged'], attempt=1, jobs=[self.jobs[0], job])
        for step in ['Scan images and retain software inventories', 'Run tests']:
            with patch.dict(job['steps'][0], name=step), \
                    patch.object(runner, 'run', side_effect=[json.dumps(result)]) as run:
                runner.retry_interrupted_image(self.progress, ci)
                self.assertEqual(run.call_count, 1)
        for log in ['ghcr.io/ timeout: unexpected EOF', 'Temporary registry transfer failure for ' + 'd' * 40]:
            with patch.object(runner, 'run', side_effect=[json.dumps(result), log]):
                runner.retry_interrupted_image(self.progress, ci)
                self.assertNotIn('image_retry', self.progress)
        proof = 'Build  Temporary registry transfer failure for ' + self.progress['merged']
        with patch.object(runner, 'run', side_effect=[json.dumps(result), proof, None, '2']) as run:
            runner.retry_interrupted_image(self.progress, ci)
            runner.retry_interrupted_image(self.progress, ci)
            self.assertEqual(run.call_count, 4)
            self.assertEqual(run.call_args_list[2].args[0], ['gh', 'run', 'rerun', '--job', '56'])
        self.assertEqual(cache.read_json(runner.checkpoint_path())['image_retry'], '56')


if __name__ == '__main__':
    unittest.main()

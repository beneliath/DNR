import importlib.machinery
import importlib.util
import io
from contextlib import ExitStack, nullcontext
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import Mock, patch

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / 'scripts'))
import release_manifest
import account_release
import deploy_release_host
import release_s1
from deployment_notice import DeploymentNotice
from release_timestamp import timestamp_utc
loader = importlib.machinery.SourceFileLoader('prepare', str(ROOT / 'scripts/prepare_release'))
spec = importlib.util.spec_from_loader(loader.name, loader)
prepare = importlib.util.module_from_spec(spec)
loader.exec_module(prepare)


class BoundedReleaseRunner(unittest.TestCase):
    def test_scheduled_projection_uses_later_of_requested_time_and_qualification(self):
        timings = {'pre_merge': 600, 'post_merge': 1500, 'maintenance': 420}
        with patch.dict(release_s1.os.environ, {'DNR_SAVE_WINDOW_NOT_BEFORE': '1797744600',
                                                'DNR_MAINTENANCE_ESTIMATE_MINUTES': ''}), \
                patch.object(release_s1, 'release_clock', side_effect=str) as clock, \
                patch.object(release_s1, 'milestone'):
            for now, starts in [(1797744000, [1797744600]), (1797744550, [1797744703, 1797744784])]:
                clock.reset_mock()
                with patch.object(release_s1.time, 'time', return_value=now):
                    release_s1.project_cutover(timings, 'publication')
                self.assertEqual([call.args[0] for call in clock.call_args_list],
                                 [start + offset for offset in (0, 300, 720) for start in starts])

    def test_estimates_refresh_without_shortening_save_window(self):
        timings = {'pre_merge': 600, 'post_merge': 1500, 'maintenance': 420}
        with patch.object(release_s1.time, 'time', return_value=10000), \
                patch.dict(release_s1.os.environ, {'DNR_MAINTENANCE_ESTIMATE_MINUTES': ''}), \
                patch.object(release_s1, 'release_clock', side_effect=str) as clock, \
                patch.object(release_s1, 'milestone') as output:
            release_s1.project_cutover(None, 'PR')
            output.assert_not_called()
            for phase, elapsed, guides, starts in [
                    ('PR', 0, 600, [12385, 13330]), ('PR', 300, 0, [11485, 12430]),
                    ('CI', 600, 0, [10770, 11350]), ('publication', 0, 0, [10153, 10234])]:
                clock.reset_mock()
                release_s1.project_cutover(timings, phase, elapsed, guides)
                self.assertEqual([call.args[0] for call in clock.call_args_list],
                                 [start + offset for offset in (0, 300, 720) for start in starts])
            clock.reset_mock()
            release_s1.project_cutover(timings, 'CI', 1800)
            clock.assert_not_called()
            self.assertIn('ETA paused', output.call_args.args[0])

    def test_changed_moed_guide_must_match_release_before_install_and_index(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'VERSION').write_text('3.1.4')
            report = root / 'docs/user-manual/verification.json'
            report.parent.mkdir(parents=True)
            report.write_text('{"release":{"version":"3.1.3"}}')
            with patch.object(release_s1, 'ROOT', root), patch.object(release_s1, 'guide_changed_since', return_value=True), \
                    patch.object(release_s1, 'run') as run, patch.object(release_s1.shutil, 'copyfile') as install:
                with self.assertRaisesRegex(ValueError, '3.1.4'):
                    release_s1.verify_guide_if_changed('deployed')
                install.assert_not_called()
                report.write_text('{"release":{"version":"3.1.4"}}')
                run.reset_mock()
                release_s1.verify_guide_if_changed('deployed')
                install.assert_called_once()
                self.assertEqual([call.args[0][1] for call in run.call_args_list], [
                    'scripts/manual/build.py', 'scripts/manual/verify.py',
                    'scripts/ai_help/index_comprehensive_manual.py', 'scripts/build-asset-manifest.mjs'])

    def test_changed_message_monkey_guide_is_verified_before_installation(self):
        commands = []
        with patch.object(release_s1, 'guide_changed_since', return_value=True) as changed, \
                patch.object(release_s1, 'run', side_effect=lambda args: commands.append(args)), \
                patch.object(release_s1.shutil, 'copyfile', side_effect=lambda *args: commands.append(['install', *args])):
            release_s1.prepare_message_monkey_guide_if_changed('deployed')
        changed.assert_called_once_with('deployed', release_s1.MESSAGE_MONKEY_GUIDE_PATHS)
        self.assertEqual([command[1] for command in commands if command[0] == sys.executable],
                         ['scripts/message-monkey-manual/build.py', 'scripts/message-monkey-manual/verify.py'])
        self.assertEqual(commands[2][0], 'install')
        self.assertEqual(commands[3], ['node', 'scripts/build-asset-manifest.mjs'])
        with patch.object(release_s1, 'guide_changed_since', return_value=True), \
                patch.object(release_s1, 'run', side_effect=[None, subprocess.CalledProcessError(1, 'verify')]), \
                patch.object(release_s1.shutil, 'copyfile') as install:
            with self.assertRaises(subprocess.CalledProcessError):
                release_s1.prepare_message_monkey_guide_if_changed('deployed')
            install.assert_not_called()

    def test_unchanged_message_monkey_guide_is_not_rebuilt(self):
        with patch.object(release_s1, 'guide_changed_since', return_value=False), \
                patch.object(release_s1, 'run') as run:
            release_s1.prepare_message_monkey_guide_if_changed('deployed')
        run.assert_not_called()

    def test_checkout_accepts_the_same_authorized_gitlab_repository_over_ssh_or_https(self):
        for url in ('https://gitlab.beneliath.com/SiMM/dnr.git', 'git@gitlab.beneliath.com:SiMM/dnr.git'):
            def git(*args):
                if args==('branch','--show-current'):return 'codex/release-fixture'
                if args==('remote',):return 'origin\ngitlab'
                return 'git@github.com:beneliath/DNR.git' if args[-1]=='origin' else url
            with self.subTest(url=url),patch.object(release_s1,'git',side_effect=git):
                self.assertEqual(release_s1.validate_checkout(),'codex/release-fixture')
        url='git@gitlab.beneliath.com:other/repository.git'
        with patch.object(release_s1,'git',side_effect=git):
            with self.assertRaisesRegex(ValueError,'unexpected push URL'):
                release_s1.validate_checkout()

    def test_transient_github_status_reads_retry_and_return_the_result(self):
        command = ['gh', 'run', 'view', '123', '--json', 'status']
        failure = subprocess.CalledProcessError(1, command, stderr='net/http: TLS handshake timeout')
        success = subprocess.CompletedProcess(command, 0, stdout='{"status":"completed"}\n', stderr='')
        with patch.object(release_s1.subprocess, 'run', side_effect=[failure, success]) as execute, \
                patch.object(release_s1.time, 'sleep') as sleep, patch.object(release_s1, 'milestone'):
            self.assertEqual(release_s1.run(command, capture=True), '{"status":"completed"}')
        self.assertEqual(execute.call_count, 2)
        sleep.assert_called_once_with(5)

    def test_status_read_retry_is_bounded(self):
        command = ['gh', 'run', 'view', '123']
        failure = subprocess.CalledProcessError(1, command, stderr='TLS handshake timeout')
        with patch.object(release_s1.subprocess, 'run', side_effect=failure) as execute, \
                patch.object(release_s1.time, 'sleep') as sleep, patch.object(release_s1, 'milestone'), \
                patch.object(sys, 'stderr', io.StringIO()), self.assertRaises(subprocess.CalledProcessError):
            release_s1.run(command, capture=True)
        self.assertEqual(execute.call_count, 3)
        self.assertEqual([call.args[0] for call in sleep.call_args_list], [5, 10])

    def test_transient_github_http_status_failures_retry_reads(self):
        command = ['gh', 'run', 'view', '123', '--json', 'status']
        success = subprocess.CompletedProcess(command, 0, stdout='completed', stderr='')
        for status in (502, 503, 504):
            failure = subprocess.CalledProcessError(1, command, stderr=f'HTTP {status}: temporary upstream failure')
            with self.subTest(status=status), patch.object(release_s1.subprocess, 'run', side_effect=[failure, success]) as execute, \
                    patch.object(release_s1.time, 'sleep'), patch.object(release_s1, 'milestone'):
                self.assertEqual(release_s1.run(command, capture=True), 'completed')
                self.assertEqual(execute.call_count, 2)

    def test_mutations_and_nontransient_errors_are_not_retried(self):
        for command, message in (
            (['gh', 'pr', 'merge', '123'], 'TLS handshake timeout'),
            (['gh', 'pr', 'merge', '123'], 'HTTP 502: Bad Gateway'),
            (['gh', 'run', 'rerun', '123'], 'TLS handshake timeout'),
            (['git', 'push', 'origin', 'main'], 'TLS handshake timeout'),
            (['gh', 'run', 'view', '123'], 'HTTP 403: Resource not accessible'),
        ):
            with self.subTest(command=command, message=message):
                failure = subprocess.CalledProcessError(1, command, stderr=message)
                with patch.object(release_s1.subprocess, 'run', side_effect=failure) as execute, \
                        patch.object(release_s1.time, 'sleep') as sleep, \
                        patch.object(sys, 'stderr', io.StringIO()), self.assertRaises(subprocess.CalledProcessError):
                    release_s1.run(command, capture=True)
                self.assertEqual(execute.call_count, 1)
                sleep.assert_not_called()

    def test_quick_preflight_failure_precedes_notice_and_version_preparation(self):
        with patch.object(release_s1, 'require_tools'), \
                patch.object(release_s1, 'validate_checkout', return_value='codex/fixture'), \
                patch.object(release_s1, 'run') as run, \
                patch.object(release_s1, 'quick_preflight', side_effect=ValueError('Free disk space')), \
                patch.object(release_s1, 'prepare_version') as prepare_version, \
                patch.object(release_s1, 'write_receipt') as receipt, \
                self.assertRaisesRegex(ValueError, 'Free disk space'):
            release_s1.main(['patch', '--summary', 'Fixture', '--backup-review', 'unchanged', 'Label only.'])
        prepare_version.assert_not_called()
        self.assertFalse(any('scripts/deployment_notice.sh' in call.args[0] for call in run.call_args_list))
        self.assertEqual(receipt.call_args.args[0]['stage'], 'quick deployment preflight')

    def test_resume_preserves_unpublished_version_and_rejects_published_or_wrong_versions(self):
        for kind, expected, wrong_kind in (
            ('major', '3.0.0', 'minor'),
            ('minor', '2.6.0', 'patch'),
            ('patch', '2.5.10', 'major'),
        ):
            with self.subTest(bump=kind):
                self.check_resume(kind, expected, wrong_kind)

    def check_resume(self, kind, expected, wrong_kind):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'VERSION').write_text(expected + '\n')
            args = SimpleNamespace(resume_version=expected, bump=kind, plugin_bump=None)
            def git(*command):
                return {'origin/main:VERSION': expected, 'deployed:VERSION': '2.5.9'}.get(command[-1], '')
            with patch.object(release_s1, 'ROOT', root), patch.object(release_s1, 'git', side_effect=git), patch.object(release_s1, 'run') as run:
                release_s1.prepare_version(args, 'deployed')
                run.assert_called_once_with(['scripts/prepare_release', 'check', '--base-ref', 'deployed'])
                args.resume_version = '9.9.9'
                with self.assertRaisesRegex(ValueError, 'same prepared version'):
                    release_s1.prepare_version(args, 'deployed')
                args.resume_version = expected
                with patch.object(release_s1, 'git', side_effect=lambda *c: 'published' if c[0] == 'ls-remote' else git(*c)):
                    with self.assertRaisesRegex(ValueError, 'already published'):
                        release_s1.prepare_version(args, 'deployed')
                args.bump = wrong_kind
                with self.assertRaisesRegex(ValueError, 'requested bump'):
                    release_s1.prepare_version(args, 'deployed')

    def test_release_requires_backup_review_before_any_external_work(self):
        for review in ([], ['--backup-review', 'pending', 'Check later'],
                       ['--backup-review', 'unchanged', ' '], ['--backup-review', 'updated', 'a\nb']):
            with self.subTest(review=review), patch.object(release_s1, 'require_tools') as tools, \
                    patch('sys.stderr', new_callable=io.StringIO) as error, self.assertRaises(SystemExit):
                release_s1.main(['patch', '--summary', 'Fixture', '--qualify-only', *review])
            self.assertIn('--backup-review', error.getvalue())
            tools.assert_not_called()

    def test_backup_review_includes_committed_staged_deleted_and_untracked_paths(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(release_s1, 'ROOT', Path(directory)):
            root = Path(directory)
            git = release_s1.git
            git('init', '--quiet')
            (root / 'docker-compose.yaml').touch()
            git('add', 'docker-compose.yaml')
            git('-c', 'user.email=test@example.com', '-c', 'user.name=Tester', 'commit', '-qm', 'base')
            base = git('rev-parse', 'HEAD')
            (root / 'migrations').mkdir()
            (root / 'migrations/order.txt').touch()
            git('add', 'migrations')
            git('-c', 'user.email=test@example.com', '-c', 'user.name=Tester', 'commit', '-qm', 'schema')
            (root / 'docker-compose.yaml').unlink()
            (root / 'restore.php').touch()
            git('add', 'restore.php')
            (root / 'persistent_file_helpers.php').touch()
            self.assertCountEqual(release_s1.backup_review_areas(base), [
                'schema, triggers and database permissions', 'database runtime and capacity',
                'backup and restore', 'stored files and encryption',
            ])

    def test_backup_review_plan_is_read_only_and_actual_review_appears_in_pr(self):
        with patch.object(release_s1, 'require_tools'), patch.object(release_s1, 'run'), \
                patch.object(release_s1, 'validate_checkout', return_value='codex/fixture'), \
                patch.object(release_s1, 'backup_review_areas', return_value=['backup and restore']) as areas, \
                patch.object(release_s1, 'quick_preflight') as preflight, patch('sys.stdout', new_callable=io.StringIO) as out:
            release_s1.main(['minor', '--summary', 'Fixture', '--plan'])
        plan = json.loads(out.getvalue())
        areas.assert_called_once_with('origin/main')
        self.assertEqual(plan['backup_review_areas_vs_origin_main'], ['backup and restore'])
        self.assertLess(plan['stages'].index('database backup and restore review'), plan['stages'].index('notice'))
        preflight.assert_not_called()
        review = {'decision': 'updated', 'reason': 'Verified file hashes after an isolated restore.'}
        body = release_s1.release_body('3.2.17', 'Fixture', review)
        self.assertIn(review['decision'], body)
        self.assertIn(review['reason'], body)

    def test_cli_uses_semver_bumps_for_application_and_plugin(self):
        for kind in ('major', 'minor', 'patch'):
            with self.subTest(bump=kind):
                args = release_s1.parse_args([kind, '--plugin-bump', kind, '--summary', 'SemVer release',
                                              '--backup-review', 'updated', 'Verified an isolated restore.'])
                self.assertEqual((args.bump, args.plugin_bump), (kind, kind))
        for arguments in (['super'], ['patch', '--plugin-bump', 'super']):
            with self.subTest(arguments=arguments), patch('sys.stderr', new_callable=io.StringIO), \
                    self.assertRaises(SystemExit) as error:
                release_s1.parse_args([*arguments, '--summary', 'SemVer release',
                                       '--backup-review', 'unchanged', 'Label only.'])
            self.assertEqual(error.exception.code, 2)

    def test_qualification_only_retains_release_without_deploying(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'download'
            source.mkdir()
            for name in ('manifest.json', 'mirrors.json'):
                (source / name).write_text('{"commit":"' + 'a' * 40 + '"}')
            with patch.object(release_s1, 'STATE_DIRECTORY', root / 'state'), \
                    patch.object(release_s1, 'run') as run:
                saved = release_s1.finish_qualified_release(source, 'a' * 40, True)
                run.assert_not_called()
                self.assertEqual((saved / 'manifest.json').read_bytes(), (source / 'manifest.json').read_bytes())
                self.assertEqual((saved / 'mirrors.json').read_bytes(), (source / 'mirrors.json').read_bytes())
                release_s1.finish_qualified_release(source, 'a' * 40)
                run.assert_called_once_with(['scripts/deploy_s1.sh', 'a' * 40])

    def test_failed_protected_check_blocks_merge(self):
        checks = json.dumps([{
            'name': 'integration', 'state': 'FAILURE', 'bucket': 'fail',
            'link': 'https://example.test/check',
        }])
        result = subprocess.CompletedProcess([], 1, stdout=checks, stderr='')
        with patch.object(release_s1.subprocess, 'run', return_value=result), \
                self.assertRaisesRegex(ValueError, 'integration'):
            release_s1.wait_for_pr(7, 'a' * 40, 10)

    def test_changed_pr_head_blocks_merge_after_checks(self):
        checks = json.dumps([{
            'name': 'integration', 'state': 'SUCCESS', 'bucket': 'pass',
            'link': 'https://example.test/check',
        }])
        result = subprocess.CompletedProcess([], 0, stdout=checks, stderr='')
        with patch.object(release_s1.subprocess, 'run', return_value=result), \
                patch.object(release_s1, 'run', return_value='b' * 40), \
                self.assertRaisesRegex(ValueError, 'head changed'):
            release_s1.wait_for_pr(7, 'a' * 40, 10)


class ReleaseWorkflow(unittest.TestCase):
    def test_replica_verification_ignores_provenance_banner_and_checks_every_worker(self):
        output = 'DNR build provenance: aaaaaaa at 2026-09-22T00:00:00Z\n' + 'a'*64 + '\n' + 'b'*64 + '\n'
        checked = []
        def inspect(identifier):
            checked.append(identifier)
            return {'Image': 'release-image', 'State': {'Health': {'Status': 'healthy'}}}
        deploy_release_host.verify_app_replicas('ai-coach-worker', output, 'release-image', inspect)
        self.assertEqual(checked, ['a'*64, 'b'*64])
        def unhealthy_second(identifier):
            state = inspect(identifier)
            if identifier == 'b'*64:
                state['State']['Health']['Status'] = 'unhealthy'
            return state
        with self.assertRaisesRegex(ValueError, 'health'):
            deploy_release_host.verify_app_replicas('ai-coach-worker', output, 'release-image', unhealthy_second)
        with self.assertRaisesRegex(ValueError, 'different image'):
            deploy_release_host.verify_app_replicas('ai-coach-worker', output, 'wrong-image', inspect)
        with self.assertRaisesRegex(ValueError, 'no running containers'):
            deploy_release_host.verify_app_replicas('ai-coach-worker', 'DNR build provenance: test', 'release-image', inspect)

    def test_commit_timezones_produce_identical_utc_provenance(self):
        import os, subprocess
        expected = '2026-09-05T13:51:40Z'
        for value in ('2026-09-05T15:51:40+02:00', '2026-09-05T08:51:40-05:00',
                      '2026-09-05T19:21:40+05:30', '2026-09-06T03:51:40+14:00',
                      '2026-09-05T13:51:40+00:00', expected):
            with self.subTest(timestamp=value):
                normalized = timestamp_utc(value)
                self.assertEqual(normalized, expected)
                metadata = subprocess.check_output(['sh', str(ROOT/'scripts/compose_with_provenance.sh'), '--print-metadata'],
                    env=dict(os.environ, DNR_BUILD_COMMIT='a'*40, DNR_BUILD_TIMESTAMP=normalized), text=True)
                self.assertIn('DNR_BUILD_TIMESTAMP=' + expected, metadata.splitlines())
        with self.assertRaisesRegex(ValueError, 'timezone'):
            timestamp_utc('2026-09-05T13:51:40')

    def test_semver_increments_reset_lower_components(self):
        self.assertEqual(prepare.bump('1.11.6','major'),'2.0.0')
        self.assertEqual(prepare.bump('1.11.6','minor'),'1.12.0')
        self.assertEqual(prepare.bump('1.11.6','patch'),'1.11.7')
        with self.assertRaises(ValueError): prepare.version('1.01.6')
    def test_release_manifest_rejects_unqualified_inputs(self):
        m=dict(format=1,commit='a'*40,version=(ROOT/'VERSION').read_text().strip(),
               migrations=release_manifest.migration_manifest(ROOT),
               images={k:'ghcr.io/example/dnr/'+k+'@sha256:'+'b'*64 for k in ('app','ingress','bridge','database','scanner')},
               plugin_sha256='c'*64,plugin_version=json.loads((ROOT/'mattermost-plugin/plugin.json').read_text())['version'],
               migration_mode='pause-writers',ci_run_id='1')
        release_manifest.validate(m)
        for field, bad in [('commit','main'),('migrations',{}),('images',{'app':'latest'}),('migration_mode','unknown'),('ci_run_id','')]:
            with self.subTest(field=field), self.assertRaises(ValueError): release_manifest.validate(dict(m,**{field:bad}))
        with self.assertRaises(ValueError): release_manifest.validate(m,expected='d'*40)
    def test_preparation_is_idempotent(self):
        for kind, expected, plugin_expected in (
            ('major', '2.0.0', '1.0.0'),
            ('minor', '1.12.0', '0.5.0'),
            ('patch', '1.11.7', '0.4.7'),
        ):
            with self.subTest(bump=kind):
                self.check_preparation(kind, expected, plugin_expected)

    def check_preparation(self, kind, expected, plugin_expected):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory); (root/'mattermost-plugin').mkdir()
            (root/'VERSION').write_text('1.11.6\n'); (root/'mattermost-plugin/plugin.json').write_text('{"version":"0.4.6"}\n')
            def git(*args):
                return '{"version":"0.4.6"}' if args[-1].endswith('plugin.json') else '1.11.6'
            with patch.object(prepare,'ROOT',root), patch.object(prepare,'git',side_effect=git), patch.object(prepare.subprocess,'run'), patch.object(sys,'argv',['prepare_release',kind,'--plugin-bump',kind]):
                prepare.main(); prepare.main()
                self.assertEqual((root/'VERSION').read_text(),expected + '\n')
                self.assertEqual(json.loads((root/'mattermost-plugin/plugin.json').read_text())['version'],plugin_expected)
            before={path:path.read_bytes() for path in (root/'VERSION',root/'mattermost-plugin/plugin.json')}
            with patch.object(prepare,'ROOT',root), patch.object(prepare,'git',side_effect=git), patch.object(prepare.subprocess,'run'), patch.object(sys,'argv',['prepare_release','check']): prepare.main()
            for path, content in before.items():
                self.assertEqual(path.read_bytes(),content)

    def test_preparation_rejects_retired_super_bump_before_accessing_release_state(self):
        for arguments in (['super'], ['patch', '--plugin-bump', 'super']):
            with self.subTest(arguments=arguments), patch.object(sys,'argv',['prepare_release',*arguments]), \
                    patch('sys.stderr',new_callable=io.StringIO), patch.object(prepare,'git') as git, \
                    self.assertRaises(SystemExit) as error:
                prepare.main()
            self.assertEqual(error.exception.code,2)
            git.assert_not_called()

    def test_different_prepared_bump_is_rejected_without_writing(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            (root/'VERSION').write_text('1.12.0\n')
            with patch.object(prepare,'ROOT',root), patch.object(prepare,'git',return_value='1.11.6'), \
                    patch.object(sys,'argv',['prepare_release','patch']), \
                    self.assertRaisesRegex(ValueError,'different release bump'):
                prepare.main()
            self.assertEqual((root/'VERSION').read_text(),'1.12.0\n')
    def test_host_moved_main_fails_before_checkout_or_writer_stop(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory); (root/'.git').mkdir()
            manifest=root/'manifest.json'; expected='a'*40
            manifest.write_text(json.dumps(dict(commit=expected,migration_mode='pause-writers',images={k:'ghcr.io/example/dnr/'+k+'@sha256:'+'b'*64 for k in ('app','ingress','bridge','database','scanner')})))
            calls=[]
            def run(args,**kwargs):
                calls.append(args)
                if args==['git','branch','--show-current']: return 'main'
                if args[:2]==['git','status']: return ''
                if args==['git','rev-parse','HEAD']: return 'c'*40
                if args==['git','rev-parse','origin/main']: return 'd'*40
                return ''
            previous=Path.cwd()
            try:
                with patch.object(deploy_release_host,'run',side_effect=run), patch.object(sys,'argv',['host',str(root),expected,str(manifest),'/missing','https://example.test','e'*32]), self.assertRaisesRegex(ValueError,'main moved'):
                    deploy_release_host.main()
                self.assertFalse(any('merge' in call or 'stop' in call for call in calls))
            finally:
                import os; os.chdir(previous)

    def test_invalid_plugin_bump_leaves_application_version_untouched(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory); (root/'mattermost-plugin').mkdir()
            (root/'VERSION').write_text('1.11.6\n')
            (root/'mattermost-plugin/plugin.json').write_text('{"version":"0.5.0"}\n')
            def git(*args):
                return '{"version":"0.4.6"}' if args[-1].endswith('plugin.json') else '1.11.6'
            with patch.object(prepare,'ROOT',root), patch.object(prepare,'git',side_effect=git), patch.object(sys,'argv',['prepare_release','patch','--plugin-bump','patch']), self.assertRaises(ValueError):
                prepare.main()
            self.assertEqual((root/'VERSION').read_text(),'1.11.6\n')

class CandidateMigrationRehearsal(unittest.TestCase):
    def test_candidate_schema_and_demo_policy_use_the_same_qualified_inputs(self):
        import hashlib
        import tarfile
        from release_migration_rehearsal import candidate_migration_verifier

        source = b'CREATE TABLE candidate_fixture (id INT);'
        checksum = hashlib.sha256(source).hexdigest()
        archive = io.BytesIO()
        with tarfile.open(fileobj=archive, mode='w') as contents:
            for name, data in {
                'migrations/order.txt': b'candidate.sql\n',
                'migrations/candidate.sql': source,
                'scripts/migrate.sh': b'#!/bin/sh\n',
                'scripts/test_account_baseline_refresh.py': (
                    b'def qualify_release_baseline(restored, root, image, database, sources):\n'
                    b'    return dict(source=restored, image=image, database=database, staging=sources[0].name)\n'
                ),
            }.items():
                entry = tarfile.TarInfo(name)
                entry.size = len(data)
                contents.addfile(entry, io.BytesIO(data))
        release = dict(commit='a' * 40, images={'app': 'app@digest', 'database': 'db@digest'},
                       migrations={'candidate.sql': checksum})
        with patch('release_migration_rehearsal.subprocess.check_output',
                   side_effect=['migrations/candidate.sql', archive.getvalue()]), \
                patch('release_migration_rehearsal.query', side_effect=['', f'candidate.sql\t{checksum}\tapplied']), \
                patch('release_migration_rehearsal.migrate_isolated_restore') as migrate, \
                candidate_migration_verifier(ROOT, 'b' * 40, release) as verify:
            receipt = verify('verify-clone', 'test-account')
        self.assertEqual(migrate.call_args.args[0], 'verify-clone')
        self.assertTrue(migrate.call_args.kwargs['require_encryption'])
        self.assertEqual(receipt['migration_checksums'], release['migrations'])
        self.assertEqual(receipt['approved_baseline'],
                         dict(source='verify-clone', image='app@digest', database='db@digest', staging='migrations'))
        # App-only changes can invalidate PHP helpers without changing the schema.
        with patch('release_migration_rehearsal.subprocess.check_output', side_effect=['', archive.getvalue()]), \
                patch('release_migration_rehearsal.query', return_value=f'candidate.sql\t{checksum}\tapplied'), \
                patch('release_migration_rehearsal.migrate_isolated_restore') as migrate, \
                candidate_migration_verifier(ROOT, 'b' * 40, release) as verify:
            self.assertNotIn('approved_baseline', verify('primary-clone', 'primary-account'))
            member = verify('member-clone', 'test-account')
        migrate.assert_not_called()
        self.assertFalse(member['schema_rehearsed'])
        self.assertEqual(member['approved_baseline']['source'], 'member-clone')


COMPOSE_CRASH = ('fatal error: concurrent map writes\n\ngoroutine 107 [running]:\n'
                 'github.com/docker/compose/v2/pkg/compose.(*convergence).stopDependentContainers(...)\n'
                 '\tgithub.com/docker/compose/v2/pkg/compose/convergence.go:235 +0x1b4\n')


class ComposeRecovery(unittest.TestCase):
    def test_only_qualified_runtime_services_can_be_retried(self):
        images = {'app': 'app@digest', 'ingress': 'gateway@digest'}
        services = {'web': {'image': images['app']}, 'ingress': {'image': images['ingress']}}
        member = {'document': {'services': services}, 'active': ['web', 'ingress']}
        self.assertEqual(deploy_release_host.retry_targets(None, member, images), member['active'])
        for invalid in ('db', 'migrator', 'file-migrator', 'maintenance', 'key-rotation'):
            with self.subTest(service=invalid), self.assertRaisesRegex(ValueError, 'Unsafe'):
                deploy_release_host.retry_targets(None, dict(member, active=['web', 'ingress', invalid]), images)
        services['web']['image'] = 'different-image'
        with self.assertRaisesRegex(ValueError, 'unqualified'):
            deploy_release_host.retry_targets(None, member, images)

    def test_unrelated_failures_never_retry(self):
        for code, message in [(1, COMPOSE_CRASH), (2, 'unhealthy'), (2, 'fatal error: concurrent map writes'),
                              (2, COMPOSE_CRASH.replace('stopDependentContainers', 'pullRequiredImages'))]:
            with self.subTest(code=code, message=message), patch('sys.stderr', io.StringIO()):
                invoke = Mock(side_effect=subprocess.CalledProcessError(code, ['up'], stderr=message))
                retry = Mock()
                with self.assertRaises(subprocess.CalledProcessError):
                    account_release.start_services(invoke, retry)
                invoke.assert_called_once()
                retry.assert_not_called()

    def test_member_retry_is_limited_after_environment_cleanup(self):
        member = {'command': ['docker', 'compose', '-p', 'member'], 'active': ['web', 'ingress']}
        crash = subprocess.CalledProcessError(2, ['up'], stderr=COMPOSE_CRASH)
        retry = Mock(return_value=member['active'])
        with patch('provision_local_account.clean_environment', return_value={'PATH': '/bin'}), \
                patch('account_release.subprocess.check_output', side_effect=[crash, '']) as run:
            account_release.start_services(lambda *a, **kw: account_release.compose(member, *a, **kw), retry, member)
        retry.assert_called_once_with(member)
        first, second = run.call_args_list
        self.assertEqual(first.args, second.args)
        self.assertEqual(second.args[0][-3:], ['--no-deps', 'web', 'ingress'])
        self.assertEqual(first.kwargs['env'], {'PATH': '/bin'})
        self.assertEqual(second.kwargs['env'], {'PATH': '/bin', 'COMPOSE_PARALLEL_LIMIT': '1', 'GOMAXPROCS': '1'})


class DeploymentBackupGate(unittest.TestCase):
    def exercise(self, backup_fails, seed_fails=False, photo_fails=False, qr_fails=False, guard_fails=False,
                 complete_release=False, withdraw_fails=False, rehearsal_fails=False, correspondence=False,
                 compose_crashes=0, old_compose=False, test_account=False):
        import datetime, hashlib, os
        with tempfile.TemporaryDirectory() as directory, ExitStack() as member_calls:
            root=Path(directory); (root/'.git').mkdir()
            expected='a'*40; previous='c'*40
            images={k:'ghcr.io/example/dnr/'+k+'@sha256:'+'b'*64 for k in ('app','ingress','bridge','database','scanner')}
            manifest=root/'manifest.json'
            manifest.write_text(json.dumps(dict(commit=expected,version='1.11.7',migration_mode='pause-writers',images=images,
                migrations={'001.sql':hashlib.sha256(b'SELECT 1;').hexdigest()})))
            (root/'mirrors.json').write_text('{}')
            seed_sha = ''
            if seed_fails:
                (root/'speaker-seed.json').write_text('{}')
                seed_sha = hashlib.sha256(b'{}').hexdigest()
            events=[]
            members=[]
            if test_account:
                members.append({'key':'test-account'})
                member_calls.enter_context(patch.object(deploy_release_host.refresh_schedule,'require_managed_schedule',
                                                        side_effect=lambda:events.append(['cron-checked'])))
                member_calls.enter_context(patch.object(deploy_release_host,'pause_members'))
                member_calls.enter_context(patch.object(deploy_release_host,'apply_members'))
                backups=[{'account_key':'test-account','backup':{'restore_verified':True}}]
                member_calls.enter_context(patch.object(deploy_release_host,'backup_members',return_value=backups))
                member_calls.enter_context(patch.object(deploy_release_host,'start_and_verify_members',
                                                        return_value=[{'account_key':'test-account'}]))
                def verify_refresh(checkout,release,receipts):
                    self.assertEqual((checkout,release['commit'],receipts),(root,expected,backups))
                    events.append(['refresh-verified'])
                    return {'commit':expected,'code_sha256':'f'*64}
                member_calls.enter_context(patch.object(deploy_release_host.refresh_schedule,'sync_release',
                                                        side_effect=verify_refresh))
            clock=[1000.0]
            def sleep(seconds):
                self.assertEqual(len([event for event in events if event[:2] == ['docker', 'pull']]), len(images),
                                 'Download all qualified images before the countdown')
                clock[0] += seconds
            notice=DeploymentNotice(root, clock=lambda:clock[0], sleep=sleep)
            notice.start('e'*32)
            clock[0]=1180.0  # Three minutes of release preparation already elapsed.
            def run(args,**kwargs):
                events.append(args)
                if args[:2] == ['docker', 'pull']:
                    self.assertEqual(notice.read()['phase'], 'preparing')
                if args==['git','branch','--show-current']: return 'main'
                if args[:2]==['git','status']: return ''
                if args==['git','rev-parse','HEAD']:
                    return expected if ['git','merge','--ff-only',expected] in events else previous
                if args==['git','rev-parse','origin/main']: return expected
                if args[:2]==['git','show']:
                    if args[-1].endswith(':VERSION'): return '1.11.7' if args[-1].startswith(expected) else '1.11.6'
                    if args[-1].endswith(':migrations/order.txt'): return '001.sql'
                    return '2026-09-05T15:51:40+02:00'
                if args[:2]==['docker','inspect']:
                    return json.dumps([dict(Id='image-id',Image='image-id',Config={'Env':['DNR_DOCUMENT_SCANNING=1'], 'Image':'mysql:8.4@sha256:'+'e'*64,'Labels':{'org.opencontainers.image.revision':expected}},State={'Health':{'Status':'healthy'}})])
                if args[:2] == ['docker', 'exec'] and args[-1] == '/opt/dnr/VERSION': return '1.11.7'
                if args[0] == 'curl':
                    return json.dumps({'status': 'ready' if args[-1].endswith('/ready.php') else 'ok', 'version': '1.11.7'})
                if args[:3]==['sh','scripts/compose_with_provenance.sh','production-ubuntu-proton-mattermost']:
                    self.assertEqual(kwargs['env']['DNR_BUILD_TIMESTAMP'], '2026-09-05T13:51:40Z')
                    if args[3:]==['config','--format','json']:
                        return 'DNR build provenance: release\n' + json.dumps({'services': {
                            name: {'image': images['app'], 'restart': 'no' if 'migrator' in name else 'unless-stopped'}
                            for name in ('web', 'ingress', 'db', 'migrator', 'file-migrator')}})
                    if compose_crashes and '--wait-timeout' in args:
                        attempt = sum('--wait-timeout' in event for event in events)
                        if attempt == 2:
                            self.assertEqual(kwargs['env']['COMPOSE_PARALLEL_LIMIT'], '1')
                            self.assertEqual(kwargs['env']['GOMAXPROCS'], '1')
                            self.assertEqual(args[-3:], ['--no-deps', 'web', 'ingress'])
                            self.assertEqual(notice.read()['phase'], 'deploying')
                            self.assertNotIn(['guard-withdrawn'], events)
                        if attempt <= compose_crashes:
                            raise subprocess.CalledProcessError(2, args, stderr=COMPOSE_CRASH)
                    if correspondence and args[3:]==['config','--services']:
                        return 'correspondence-bridge\ncorrespondence-ingest'
                    if correspondence and args[3:5]==['ps','-aq'] and args[-1].startswith('correspondence-'):
                        return ('d' if args[-1]=='correspondence-bridge' else 'e')*64
                    if args[3:5]==['ps','-aq']: return args[-1]
                    if args[3]=='stop': self.assertGreaterEqual(clock[0],1480.0)
                    if args[3:5]==['run','--rm'] and not complete_release:
                        if not seed_fails and not photo_fails and not qr_fails: raise ValueError('synthetic migration failure')
                        if args[-1] == '/opt/dnr/bin/optimize_existing_photos.php':
                            self.assertIn(['backup'], events)
                            self.assertTrue(any(event[-1:] == ['migrator'] for event in events))
                            if photo_fails: raise ValueError('synthetic photo optimization failure')
                        if args[-1] == '/opt/dnr/bin/backfill_short_link_qr.php':
                            self.assertIn(['backup'], events)
                            self.assertTrue(any(event[-1:] == ['migrator'] for event in events))
                            self.assertIn('DNR_PUBLIC_BASE_URL=https://example.test', args)
                            raise ValueError('synthetic QR backfill failure')
                        if 'apply' in args:
                            self.assertIn(['backup'], events)
                            self.assertTrue(any(event[-1:] == ['migrator'] for event in events))
                            raise ValueError('synthetic seed failure')
                    return ''
                return ''
            def backup(*args, restore_verifier):
                events.append(['backup'])
                if backup_fails: raise ValueError('synthetic backup failure')
                qualification = restore_verifier('isolated-fixture')
                return {'backup_path':'private.sql.gz.dnrenc','restore_verified':True,
                        'restore_qualification': qualification}
            def verify(restored, account):
                self.assertEqual((restored, account), ('isolated-fixture', 'primary-account'))
                events.append(['schema-rehearsal'])
                if rehearsal_fails:
                    raise ValueError('synthetic rehearsal failure')
                return {'schema_rehearsed': True}
            cwd=Path.cwd()
            try:
                expected_result = nullcontext() if complete_release and not withdraw_fails else self.assertRaisesRegex(ValueError,'synthetic')
                if old_compose:
                    expected_result = self.assertRaisesRegex(ValueError, '2.30.0')
                elif compose_crashes == 2:
                    expected_result = self.assertRaises(subprocess.CalledProcessError)
                with patch.object(deploy_release_host, 'account_release_configuration', return_value={'config': {'primary_key': 'primary-account', 'origin': 'https://example.test'}}), \
                        patch('deployment_preflight.command', return_value='2.29.7' if old_compose else '2.40.3'), \
                        patch.object(deploy_release_host, 'active_account_worker', return_value=None), \
                        patch.object(deploy_release_host, 'discover_members', return_value=members), \
                        patch.object(deploy_release_host, 'reload_account_operators'), \
                        patch.object(deploy_release_host, 'candidate_migration_verifier', return_value=nullcontext(verify)), \
                        patch.object(deploy_release_host, 'public_login_available', side_effect=lambda url, options=(): events.append(['login-probe' if options else 'public-login']) or clock[0] + 1), \
                        patch.object(deploy_release_host, 'DeploymentGuard') as guard, \
                        patch.object(deploy_release_host,'require_encrypted_upload_storage',return_value={'encryption':'dm-crypt'}), patch.object(deploy_release_host,'DeploymentNotice',return_value=notice), patch.object(deploy_release_host,'run',side_effect=run), patch.object(deploy_release_host,'create_verified_backup',side_effect=backup), patch.object(deploy_release_host.subprocess,'run'), patch.object(deploy_release_host.subprocess,'check_output',return_value=b'SELECT 1;'), patch.object(sys,'argv',['host',str(root),expected,str(manifest),'/password','https://example.test','e'*32,seed_sha]), \
                        expected_result:
                    guard.return_value.start.side_effect = ValueError('synthetic guard failure') if guard_fails else lambda: events.append(['maintenance-protected'])
                    guard.return_value.name = 'fixture-maintenance'
                    guard.return_value.marker = root / 'var/deployment/fixture.draining'
                    guard.return_value.probe_options = ['--header', 'X-DNR-Deployment-Probe: fixture']
                    guard.return_value.withdraw.side_effect = ValueError('synthetic handoff failure') if withdraw_fails else lambda: events.append(['guard-withdrawn'])
                    guard.return_value.remove.side_effect = lambda: events.append(['guard-removed', notice.read()['phase']])
                    deploy_release_host.main()
                if old_compose:
                    self.assertEqual(notice.read()['phase'], 'preparing')
                    guard.return_value.start.assert_not_called()
                    self.assertNotIn(['backup'], events)
                    self.assertFalse(any('scripts/compose_with_provenance.sh' in event for event in events))
                    return
                record=json.loads((root/'.git/dnr-deploy'/f'{expected}.json').read_text())
                self.assertEqual(record['compose_version'], '2.40.3')
                if compose_crashes:
                    self.assertEqual(record['compose_retry']['parallel_limit'], 1)
                    self.assertEqual(sum('--wait-timeout' in event for event in events), 2)
                    self.assertEqual(events.count(['backup']), 1)
                    self.assertEqual(sum(event[-1:] == ['migrator'] for event in events), 1)
                    guard.return_value.wait_for_route.assert_called_once_with(protected=True)
                    if compose_crashes == 2:
                        self.assertEqual((record['outcome'], record['phase']), ('failed', 'starting'))
                        self.assertEqual(notice.read()['phase'], 'failed')
                        self.assertIn('stop', events[-1])
                        guard.return_value.protect.assert_called_once()
                        guard.return_value.withdraw.assert_not_called()
                        return
                if complete_release and not withdraw_fails:
                    if test_account:
                        self.assertLess(events.index(['cron-checked']),events.index(['maintenance-protected']))
                        self.assertLess(events.index(['git','merge','--ff-only',expected]),events.index(['refresh-verified']))
                        self.assertLess(events.index(['refresh-verified']),events.index(['guard-withdrawn']))
                        self.assertEqual(record['test_account_refresh']['code_sha256'],'f'*64)
                    else:
                        self.assertNotIn('test_account_refresh',record)
                    if correspondence:
                        pause = next(event for event in events if 'stop' in event)
                        self.assertIn('correspondence-ingest', pause)
                        self.assertNotIn('correspondence-bridge', pause)
                        self.assertLess(events.index(pause), events.index(['backup']))
                        for service in ('correspondence-bridge', 'correspondence-ingest'):
                            self.assertIn(service, record['previous_images'])
                            self.assertTrue(any(event[-3:] == ['ps', '-aq', service]
                                                for event in events[events.index(['backup']):]))
                    self.assertEqual(record['outcome'], 'success')
                    self.assertTrue(record['backup']['restore_qualification']['schema_rehearsed'])
                    self.assertEqual(notice.read()['phase'], 'complete')
                    self.assertEqual(record['all_accounts_login_available_at'], clock[0] + 1)
                    self.assertLess(events.index(['guard-withdrawn']), events.index(['public-login']))
                    self.assertLess(events.index(['public-login']), events.index(['guard-removed', 'complete']))
                    guard.return_value.protect.assert_not_called()
                    return
                self.assertEqual(record['outcome'],'failed')
                self.assertEqual(clock[0],1480.0, 'Give a full five-minute window after host preflight')
                self.assertEqual(notice.read()['phase'],'failed')
                if withdraw_fails:
                    self.assertEqual(record['phase'], 'restoring-public-routes')
                    self.assertNotIn(['public-login'], events)
                    guard.return_value.protect.assert_called_once()
                    guard.return_value.remove.assert_not_called()
                    return
                if guard_fails:
                    self.assertNotIn(['backup'], events)
                    self.assertFalse(any('stop' in event for event in events))
                    guard.return_value.withdraw.assert_not_called()
                    self.assertEqual(record['phase'], 'protecting-public-routes')
                    return
                merge=[i for i,event in enumerate(events) if event[:2]==['git','merge']]
                backup_index=events.index(['backup'])
                if rehearsal_fails:
                    self.assertIn(['schema-rehearsal'], events)
                    self.assertEqual(merge, [])
                    self.assertFalse(any(event[-1:] == ['migrator'] for event in events))
                    return
                self.assertLess(events.index(['maintenance-protected']), backup_index)
                guard.return_value.protect.assert_called_once()
                guard.return_value.withdraw.assert_not_called()
                guard.return_value.remove.assert_not_called()
                if backup_fails:
                    self.assertFalse(merge)
                    self.assertEqual(record['phase'],'backing-up')
                else:
                    self.assertGreater(merge[0],backup_index)
                    self.assertTrue(record['backup']['restore_verified'])
                    self.assertEqual(record['phase'], 'seeding-speaker' if seed_fails else
                        ('optimizing-photos' if photo_fails else ('preparing-qr-images' if qr_fails else 'migrating')))
                self.assertIn('stop',events[-1], 'Failure must leave writers paused')
            finally: os.chdir(cwd)
    def test_backup_failure_prevents_checkout_and_database_upgrade(self): self.exercise(True)
    def test_direct_deploy_rechecks_compose_before_countdown(self): self.exercise(False, old_compose=True)
    def test_recovered_startup_still_checks_login_and_drains_guard(self):
        self.exercise(False, complete_release=True, compose_crashes=1)
    def test_second_crash_preserves_maintenance_and_pauses_writers(self):
        self.exercise(False, complete_release=True, compose_crashes=2)
    def test_missing_maintenance_route_never_stops_writers(self): self.exercise(False, guard_fails=True)
    def test_success_drains_routes_before_recording_login_and_releasing_browsers(self): self.exercise(False, complete_release=True)
    def test_live_test_account_requires_linked_operator_before_public_handoff(self):
        self.exercise(False,complete_release=True,test_account=True)
    def test_correspondence_pauses_for_backup_and_is_verified_after_release(self):
        self.exercise(False, complete_release=True, correspondence=True)
    def test_failed_handoff_reactivates_maintenance_and_never_announces_completion(self): self.exercise(False, complete_release=True, withdraw_fails=True)
    def test_migration_failure_retains_verified_recovery_record(self): self.exercise(False)
    def test_schema_rehearsal_failure_blocks_checkout_and_live_migrations(self):
        self.exercise(False, rehearsal_fails=True)

    def test_speaker_import_failure_keeps_writers_paused_after_verified_backup(self): self.exercise(False, True)
    def test_photo_optimization_failure_keeps_writers_paused_after_verified_backup(self): self.exercise(False, photo_fails=True)
    def test_qr_backfill_failure_keeps_writers_paused_after_verified_backup(self): self.exercise(False, qr_fails=True)

if __name__ == '__main__': unittest.main()

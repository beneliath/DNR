"""Exercise release isolation with real, disposable Git repositories."""
from contextlib import ExitStack, redirect_stdout
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / 'scripts'))
import release_s1


class ReleaseCheckoutTests(unittest.TestCase):
    def setUp(self):
        self.stack = self.enterContext(ExitStack())
        self.stack.enter_context(patch.dict(os.environ, {
            'GIT_CONFIG_NOSYSTEM': '1', 'GIT_CONFIG_GLOBAL': os.devnull,
        }))
        self.source = Path(self.stack.enter_context(tempfile.TemporaryDirectory())).resolve()
        self.git('init', '-b', 'main')
        self.git('config', 'user.name', 'Release Test')
        self.git('config', 'user.email', 'release@example.test')
        (self.source / '.gitignore').write_text('/vendor/\n/.env\n/secrets/\n')
        (self.source / 'VERSION').write_text('2.12.8\n')
        (self.source / 'tracked.txt').write_text('original\n')
        (self.source / 'removed.txt').write_text('remove me\n')
        scripts = self.source / 'scripts'
        scripts.mkdir()
        notice = scripts / 'deployment_notice.sh'
        notice.write_text('#!/bin/sh\nrm -f .git/dnr-deploy/notice-id\n')
        notice.chmod(0o755)
        self.git('add', '.')
        self.git('commit', '-m', 'Previous release')
        self.base = self.git('rev-parse', 'HEAD')
        for remote, url in (('origin', 'git@github.com:beneliath/DNR.git'),
                            ('gitlab', 'git@gitlab.beneliath.com:SiMM/dnr.git')):
            self.git('remote', 'add', remote, url)
        self.git('update-ref', 'refs/remotes/origin/main', self.base)
        (self.source / 'vendor').mkdir()
        (self.source / 'vendor/autoload.php').write_text('fixture dependency')
        (self.source / '.env').write_text('PRIVATE_FIXTURE=1\n')
        (self.source / '.git/info/exclude').write_text('/local-only\n')
        (self.source / 'local-only').write_text('Ignored by the source repository')
        self.state = self.source / '.git/dnr-deploy'
        self.stack.enter_context(patch.object(release_s1, 'ROOT', self.source))
        self.stack.enter_context(patch.object(release_s1, 'STATE_DIRECTORY', self.state))
        self.stack.enter_context(patch.object(release_s1, 'milestone'))

    def git(self, *args, cwd=None):
        return subprocess.check_output(['git', '--no-optional-locks', *args], cwd=cwd or self.source,
                                       text=True, stderr=subprocess.PIPE).strip()

    def checkout(self, **kwargs):
        return release_s1.release_checkout(*release_s1.validate_checkout(), **kwargs)

    def test_snapshot_uses_pending_files_and_preserves_the_source_index(self):
        self.git('update-index', '--split-index')
        (self.source / 'tracked.txt').write_text('staged developer edit\n')
        self.git('add', 'tracked.txt')
        (self.source / 'tracked.txt').write_text('unstaged developer edit\n')
        (self.source / 'removed.txt').unlink()
        (self.source / 'new file.bin').write_bytes(b'\x00\x01\x02')
        (self.source / 'tracked-link').symlink_to('tracked.txt')
        # The source may exclude installed packages through local settings.
        (self.source / '.gitignore').write_text('/.env\n/secrets/\n')
        (self.source / '.git/info/exclude').write_text('/local-only\n/vendor/\n')
        index = (self.source / '.git/index').read_bytes()
        shared_index = self.git('rev-parse', '--shared-index-path')
        with patch.dict(os.environ, {'GIT_INDEX_FILE': str(self.source / '.git/index')}), \
                self.checkout() as (checkout, branch):
            self.assertEqual(release_s1.ROOT, checkout)
            self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.base)
            self.assertTrue(branch.startswith('codex/release-'))
            self.assertEqual(self.git('branch', '--show-current', cwd=checkout), branch)
            self.assertFalse((checkout / '.git/objects/info/alternates').exists())
            self.assertFalse((checkout / '.env').exists())
            self.assertFalse((checkout / 'local-only').exists())
            self.assertFalse((checkout / 'removed.txt').exists())
            self.assertEqual((checkout / 'tracked.txt').read_text(), 'unstaged developer edit\n')
            self.assertEqual((checkout / 'new file.bin').read_bytes(), b'\x00\x01\x02')
            self.assertEqual((checkout / 'tracked-link').readlink(), Path('tracked.txt'))
            (self.source / 'tracked.txt').write_text('later developer edit\n')
            self.assertEqual((checkout / 'tracked.txt').read_text(), 'unstaged developer edit\n')
            (checkout / 'VERSION').write_text('2.12.9\n')
            self.git('add', '-A', cwd=checkout)
            self.git('commit', '-m', 'Release', cwd=checkout)
            self.assertEqual(self.git('ls-tree', '--name-only', 'HEAD', 'vendor', cwd=checkout), '')
            self.git('tag', '-a', 'v2.12.9', '-m', 'Release', cwd=checkout)
            (checkout / 'vendor/autoload.php').write_text('isolated dependency edit')
        self.assertEqual(release_s1.ROOT, self.source)
        self.assertFalse(checkout.exists())
        self.assertEqual(self.git('branch', '--show-current'), 'main')
        self.assertEqual(self.git('branch', '--list').strip(), '* main')
        self.assertEqual(self.git('rev-parse', 'main'), self.base)
        self.assertEqual(self.git('tag', '--list'), '')
        self.assertEqual((self.source / '.git/index').read_bytes(), index)
        self.assertEqual(self.git('rev-parse', '--shared-index-path'), shared_index)
        self.assertEqual((self.source / 'VERSION').read_text(), '2.12.8\n')
        self.assertEqual((self.source / 'tracked.txt').read_text(), 'later developer edit\n')
        self.assertEqual((self.source / 'new file.bin').read_bytes(), b'\x00\x01\x02')
        self.assertEqual((self.source / 'vendor/autoload.php').read_text(), 'fixture dependency')

    def test_source_main_update_cannot_change_release_head_or_index(self):
        with self.checkout() as (checkout, _):
            self.git('switch', 'main', cwd=checkout)
            index = (checkout / '.git/index').read_bytes()
            later = self.git('commit-tree', 'HEAD^{tree}', '-p', self.base, '-m', 'Upstream update')
            # Reproduce lazygit advancing the developer repository's main while
            # the release has main checked out. Independent refs break the race.
            self.git('update-ref', '-m', 'lazygit: update to upstream branch',
                     'refs/heads/main', later, self.base)
            self.assertEqual(self.git('rev-parse', 'main'), later)
            self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.base)
            self.assertEqual((checkout / '.git/index').read_bytes(), index)
            self.assertEqual((checkout / 'VERSION').read_text(), '2.12.8\n')
            self.assertEqual(self.git('status', '--porcelain', cwd=checkout), '')

    def test_failed_release_retains_checkout_and_restores_source_context(self):
        with self.assertRaisesRegex(ValueError, 'qualification failed'):
            with self.checkout() as (checkout, _):
                raise ValueError('qualification failed')
        self.assertEqual(release_s1.ROOT, self.source)
        self.assertTrue(checkout.is_dir())
        self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.base)
        self.assertEqual(self.git('branch', '--show-current'), 'main')

    def test_qualification_checkout_is_retained_for_later_guarded_deployment(self):
        with patch.dict(os.environ, {'DNR_S1_SPEAKER_SEED_FILE': 'seed.json'}):
            with self.checkout(retain=True) as (checkout, _):
                self.assertEqual(os.environ['DNR_S1_SPEAKER_SEED_FILE'], str(self.source / 'seed.json'))
            self.assertEqual(os.environ['DNR_S1_SPEAKER_SEED_FILE'], 'seed.json')
        self.assertTrue(checkout.is_dir())
        self.assertEqual(release_s1.ROOT, self.source)

    def test_setup_failure_preserves_the_source_notice_and_removes_partial_clone(self):
        self.state.mkdir(parents=True)
        (self.state / 'notice-id').write_text('a' * 32 + '\n')
        with patch.object(release_s1.shutil, 'copytree', side_effect=OSError('No space')), \
                self.assertRaisesRegex(OSError, 'No space'):
            with self.checkout():
                self.fail('A partial checkout must not be used for publication')
        self.assertEqual(release_s1.ROOT, self.source)
        self.assertEqual((self.state / 'notice-id').read_text(), 'a' * 32 + '\n')
        self.assertEqual(list((self.state / 'checkouts').iterdir()), [])

    def exercise_runner(self, fail_ci=False, qualify_only=False, source_branch='main'):
        if source_branch != 'main':
            self.git('switch', '-c', source_branch)
        (self.source / 'committed.txt').write_text('local commit ahead of origin/main\n')
        self.git('add', 'committed.txt')
        self.git('commit', '-m', 'Local change')
        source_head = self.git('rev-parse', 'HEAD')
        source_main = self.git('rev-parse', 'main')
        (self.source / 'tracked.txt').write_text('staged change\n')
        self.git('add', 'tracked.txt')
        (self.source / 'tracked.txt').write_text('release snapshot\n')
        (self.source / 'new.txt').write_text('include this new file\n')
        source_index = (self.source / '.git/index').read_bytes()
        source_branches = self.git('branch', '--list')
        # Exercise the handoff when the operator already started a notice.
        self.state.mkdir(parents=True)
        (self.state / 'notice-id').write_text('a' * 32 + '\n')
        original_run = release_s1.run
        publications = []
        merged = None

        def merge_pr(_number, head, _timeout):
            nonlocal merged
            cwd = release_s1.ROOT
            self.assertNotEqual(cwd, self.source)
            if source_branch != 'main':
                self.assertEqual(self.git('branch', '--show-current', cwd=cwd), source_branch)
            self.assertEqual(self.git('show', f'{head}:VERSION', cwd=cwd), '2.12.9')
            self.assertEqual(self.git('show', f'{head}:committed.txt', cwd=cwd), 'local commit ahead of origin/main')
            self.assertEqual(self.git('show', f'{head}:tracked.txt', cwd=cwd), 'release snapshot')
            self.assertEqual(self.git('show', f'{head}:new.txt', cwd=cwd), 'include this new file')
            self.assertEqual(self.git('ls-tree', '--name-only', head, '.env', 'local-only', cwd=cwd), '')
            self.assertEqual(self.git('branch', '--show-current'), source_branch)
            self.assertEqual(self.git('rev-parse', 'HEAD'), source_head)
            self.assertEqual((self.source / 'VERSION').read_text(), '2.12.8\n')
            self.assertEqual((self.source / '.git/index').read_bytes(), source_index)
            (self.source / 'tracked.txt').write_text('later developer change\n')
            merged = self.git('commit-tree', f'{head}^{{tree}}', '-p', self.base, '-m', 'Protected merge', cwd=cwd)
            return merged

        def run(args, **kwargs):
            command = [str(value) for value in args]
            if command[:2] == ['python3', 'scripts/ai_help/check_source_hashes.py']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                return ''
            if command == ['scripts/deployment_notice.sh', 'start']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                self.assertEqual((release_s1.ROOT / '.git/dnr-deploy/notice-id').read_text(), 'a' * 32 + '\n')
                self.assertFalse((self.state / 'notice-id').exists())
                return 'a' * 32
            if command == ['git', 'fetch', 'origin', 'main']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                self.git('update-ref', 'refs/remotes/origin/main', merged or self.base, cwd=release_s1.ROOT)
                return None
            if command == ['scripts/prepare_release', 'patch', '--base-ref', 'origin/main']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                self.assertTrue((release_s1.ROOT / 'vendor/autoload.php').is_file())
                (release_s1.ROOT / 'VERSION').write_text('2.12.9\n')
                return None
            if command[:2] == ['git', 'push'] or command[:3] == ['gh', 'run', 'download']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                publications.append(command)
                if command[:3] == ['gh', 'run', 'download']:
                    (Path(command[-1]) / 'manifest.json').write_text(json.dumps({'commit': merged}))
                return None
            if command[:2] == ['python3', 'scripts/mirror_release.py']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                Path(command[-1]).write_text(json.dumps({'remotes': {'origin': {}, 'gitlab': {}}}))
                return None
            if command[:1] == ['scripts/deploy_s1.sh']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                self.assertEqual(self.git('branch', '--show-current', cwd=release_s1.ROOT), 'main')
                self.assertEqual(self.git('rev-parse', 'HEAD', cwd=release_s1.ROOT), merged)
                self.assertEqual(self.git('status', '--porcelain', cwd=release_s1.ROOT), '')
                (release_s1.ROOT / '.git/dnr-deploy/notice-id').unlink()
                return None
            return original_run(args, **kwargs)

        def in_release_checkout(*_args):
            self.assertNotEqual(release_s1.ROOT, self.source)

        self.stack.enter_context(patch.object(release_s1, 'require_tools'))
        for name in ('quick_preflight', 'verify_guide_if_changed', 'prepare_message_monkey_guide_if_changed'):
            self.stack.enter_context(patch.object(release_s1, name, side_effect=in_release_checkout))
        self.stack.enter_context(patch.object(release_s1, 'deployed_commit', return_value=self.base))
        self.stack.enter_context(patch.object(release_s1, 'open_or_update_pr', return_value={'number': 1, 'url': 'fixture'}))
        self.stack.enter_context(patch.object(release_s1, 'wait_for_pr', side_effect=merge_pr))
        self.stack.enter_context(patch.object(release_s1, 'find_main_ci', return_value={'databaseId': 1}))
        self.stack.enter_context(patch.object(release_s1, 'wait_for_main_ci',
                                             side_effect=ValueError('qualification failed') if fail_ci else None))
        self.stack.enter_context(patch.object(release_s1, 'run', side_effect=run))
        args = ['patch', '--summary', 'Fixture release'] + (['--qualify-only'] if qualify_only else [])
        with redirect_stdout(io.StringIO()):
            if fail_ci:
                with self.assertRaisesRegex(ValueError, 'qualification failed'):
                    release_s1.main(args)
            else:
                release_s1.main(args)
        self.assertEqual(len([c for c in publications if c[:2] == ['git', 'push']]), 4)
        self.assertEqual(self.git('branch', '--show-current'), source_branch)
        self.assertEqual(self.git('branch', '--list'), source_branches)
        self.assertEqual(self.git('rev-parse', 'HEAD'), source_head)
        self.assertEqual(self.git('rev-parse', 'main'), source_main)
        self.assertEqual((self.source / '.git/index').read_bytes(), source_index)
        self.assertEqual((self.source / 'tracked.txt').read_text(), 'later developer change\n')
        self.assertEqual((self.source / 'VERSION').read_text(), '2.12.8\n')
        self.assertFalse((self.state / 'notice-id').exists())
        receipt = json.loads((self.state / 'last-release-run.json').read_text())
        self.assertEqual(receipt['status'], 'failed' if fail_ci else ('qualified' if qualify_only else 'success'))
        checkouts = list((self.state / 'checkouts').iterdir())
        if fail_ci:
            self.assertEqual(checkouts, [Path(receipt['publication_checkout'])])
            self.assertEqual(receipt['stage'], 'final-main CI and image qualification')
            self.assertFalse((checkouts[0] / '.git/dnr-deploy/notice-id').exists())
        elif qualify_only:
            self.assertEqual(checkouts, [Path(receipt['publication_checkout'])])
            self.assertEqual((checkouts[0] / '.git/dnr-deploy/notice-id').read_text(), 'a' * 32 + '\n')
            self.assertTrue((Path(receipt['qualified_directory']) / 'manifest.json').is_file())
            self.assertEqual(self.git('show', f'{source_branch}:VERSION', cwd=checkouts[0]), '2.12.9')
        else:
            self.assertEqual(checkouts, [])

    def test_runner_prepares_publishes_and_deploys_without_switching_main(self):
        self.exercise_runner()

    def test_runner_failure_keeps_recovery_checkout_and_cancels_its_notice(self):
        self.exercise_runner(fail_ci=True)

    def test_runner_qualification_hands_notice_ownership_to_retained_checkout(self):
        self.exercise_runner(qualify_only=True, source_branch='codex/fixture')


if __name__ == '__main__':
    unittest.main()

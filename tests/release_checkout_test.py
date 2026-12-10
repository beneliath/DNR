"""Exercise publication isolation with real, disposable Git repositories."""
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
        scripts = self.source / 'scripts'
        scripts.mkdir()
        notice = scripts / 'deployment_notice.sh'
        notice.write_text('#!/bin/sh\nrm -f .git/dnr-deploy/notice-id\n')
        notice.chmod(0o755)
        self.git('add', '.')
        self.git('commit', '-m', 'Previous release')
        self.base = self.git('rev-parse', 'HEAD')
        self.branch = 'codex/release-isolation-test'
        self.git('switch', '-c', self.branch)
        (self.source / 'VERSION').write_text('2.12.9\n')
        self.git('commit', '-am', 'Prepared release')
        self.head = self.git('rev-parse', 'HEAD')
        for remote, url in (('origin', 'git@github.com:beneliath/DNR.git'),
                            ('gitlab', 'git@gitlab.beneliath.com:SiMM/dnr.git')):
            self.git('remote', 'add', remote, url)
        self.git('update-ref', 'refs/remotes/origin/main', self.base)
        (self.source / 'vendor').mkdir()
        (self.source / 'vendor/autoload.php').write_text('fixture dependency')
        (self.source / '.env').write_text('PRIVATE_FIXTURE=1\n')
        self.state = self.source / '.git/dnr-deploy'
        self.stack.enter_context(patch.object(release_s1, 'ROOT', self.source))
        self.stack.enter_context(patch.object(release_s1, 'STATE_DIRECTORY', self.state))
        self.stack.enter_context(patch.object(release_s1, 'milestone'))

    def git(self, *args, cwd=None):
        return subprocess.check_output(['git', *args], cwd=cwd or self.source,
                                       text=True, stderr=subprocess.PIPE).strip()

    def checkout(self, **kwargs):
        return release_s1.publication_checkout(self.head, self.branch, 'a' * 32, **kwargs)

    def test_publication_preserves_source_branch_index_and_later_edits(self):
        (self.source / 'VERSION').write_text('staged developer edit\n')
        self.git('add', 'VERSION')
        (self.source / 'VERSION').write_text('later unstaged edit\n')
        (self.source / 'new.txt').write_text('untracked developer work')
        index = (self.source / '.git/index').read_bytes()
        with self.checkout() as checkout:
            self.assertEqual(release_s1.ROOT, checkout)
            self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.head)
            self.assertFalse((checkout / '.git/objects/info/alternates').exists())
            self.assertFalse((checkout / '.env').exists())
            self.assertEqual((checkout / 'VERSION').read_text(), '2.12.9\n')
            self.git('switch', '-c', 'main', self.base, cwd=checkout)
            self.git('merge', '--ff-only', self.head, cwd=checkout)
            self.git('tag', '-a', 'v2.12.9', '-m', 'Release', cwd=checkout)
            (checkout / 'vendor/autoload.php').write_text('isolated dependency edit')
            self.assertEqual((checkout / '.git/dnr-deploy/notice-id').read_text(), 'a' * 32 + '\n')
        self.assertEqual(release_s1.ROOT, self.source)
        self.assertFalse(checkout.exists())
        self.assertEqual(self.git('branch', '--show-current'), self.branch)
        self.assertEqual(self.git('rev-parse', 'main'), self.base)
        self.assertEqual(self.git('tag', '--list'), '')
        self.assertEqual((self.source / '.git/index').read_bytes(), index)
        self.assertEqual((self.source / 'VERSION').read_text(), 'later unstaged edit\n')
        self.assertEqual((self.source / 'new.txt').read_text(), 'untracked developer work')
        self.assertEqual((self.source / 'vendor/autoload.php').read_text(), 'fixture dependency')

    def test_source_main_update_cannot_change_publication_head_or_index(self):
        with self.checkout() as checkout:
            self.git('switch', '-c', 'main', self.base, cwd=checkout)
            index = (checkout / '.git/index').read_bytes()
            # Reproduce lazygit advancing the developer repository's main while
            # the release has main checked out. Independent refs break the race.
            self.git('update-ref', '-m', 'lazygit: update to upstream branch',
                     'refs/heads/main', self.head, self.base)
            self.assertEqual(self.git('rev-parse', 'main'), self.head)
            self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.base)
            self.assertEqual((checkout / '.git/index').read_bytes(), index)
            self.assertEqual((checkout / 'VERSION').read_text(), '2.12.8\n')
            self.assertEqual(self.git('status', '--porcelain', cwd=checkout), '')

    def test_failed_publication_retains_checkout_and_restores_source_context(self):
        with self.assertRaisesRegex(ValueError, 'qualification failed'):
            with self.checkout() as checkout:
                raise ValueError('qualification failed')
        self.assertEqual(release_s1.ROOT, self.source)
        self.assertTrue(checkout.is_dir())
        self.assertEqual(self.git('rev-parse', 'HEAD', cwd=checkout), self.head)
        self.assertEqual(self.git('branch', '--show-current'), self.branch)

    def test_qualification_checkout_is_retained_for_later_guarded_deployment(self):
        with patch.dict(os.environ, {'DNR_S1_SPEAKER_SEED_FILE': 'seed.json'}):
            with self.checkout(retain=True) as checkout:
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

    def exercise_runner(self, fail_ci=False, qualify_only=False):
        original_run = release_s1.run
        publications = []

        def run(args, **kwargs):
            command = [str(value) for value in args]
            if command[:2] == ['python3', 'scripts/ai_help/check_source_hashes.py']:
                return ''
            if command == ['scripts/deployment_notice.sh', 'start']:
                self.state.mkdir(parents=True, exist_ok=True)
                (self.state / 'notice-id').write_text('a' * 32 + '\n')
                return 'a' * 32
            if command == ['git', 'fetch', 'origin']:
                commit = self.base if release_s1.ROOT == self.source else self.head
                self.git('update-ref', 'refs/remotes/origin/main', commit, cwd=release_s1.ROOT)
                return None
            if command[:2] == ['git', 'push'] or command[:3] == ['gh', 'run', 'download']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                publications.append(command)
                if command[:3] == ['gh', 'run', 'download']:
                    (Path(command[-1]) / 'manifest.json').write_text(json.dumps({'commit': self.head}))
                return None
            if command[:2] == ['python3', 'scripts/mirror_release.py']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                Path(command[-1]).write_text(json.dumps({'remotes': {'origin': {}, 'gitlab': {}}}))
                return None
            if command[:1] == ['scripts/deploy_s1.sh']:
                self.assertNotEqual(release_s1.ROOT, self.source)
                self.assertEqual(self.git('branch', '--show-current', cwd=release_s1.ROOT), 'main')
                self.assertEqual(self.git('rev-parse', 'HEAD', cwd=release_s1.ROOT), self.head)
                self.assertEqual(self.git('status', '--porcelain', cwd=release_s1.ROOT), '')
                (release_s1.ROOT / '.git/dnr-deploy/notice-id').unlink()
                return None
            return original_run(args, **kwargs)

        for name in ('require_tools', 'quick_preflight', 'prepare_version',
                     'verify_guide_if_changed', 'prepare_message_monkey_guide_if_changed'):
            self.stack.enter_context(patch.object(release_s1, name))
        self.stack.enter_context(patch.object(release_s1, 'deployed_commit', return_value=self.base))
        self.stack.enter_context(patch.object(release_s1, 'open_or_update_pr', return_value={'number': 1, 'url': 'fixture'}))
        self.stack.enter_context(patch.object(release_s1, 'wait_for_pr', return_value=self.head))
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
        self.assertEqual(self.git('branch', '--show-current'), self.branch)
        self.assertEqual(self.git('rev-parse', 'main'), self.base)
        self.assertEqual(self.git('status', '--porcelain'), '')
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
        else:
            self.assertEqual(checkouts, [])

    def test_runner_publishes_and_deploys_only_in_the_independent_checkout(self):
        self.exercise_runner()

    def test_runner_failure_keeps_recovery_checkout_and_cancels_source_notice(self):
        self.exercise_runner(fail_ci=True)

    def test_runner_qualification_hands_notice_ownership_to_retained_checkout(self):
        self.exercise_runner(qualify_only=True)


if __name__ == '__main__':
    unittest.main()

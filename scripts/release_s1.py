#!/usr/bin/env python3
"""Run the authorized protected release and s1 deployment as one bounded process."""

import argparse
from contextlib import contextmanager
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time


ROOT = Path(__file__).resolve().parent.parent
STATE_DIRECTORY = ROOT / '.git/dnr-deploy'
EXPECTED_REMOTES = {
    'origin': {'git@github.com:beneliath/DNR.git', 'https://github.com/beneliath/DNR.git'},
    'gitlab': {'https://gitlab.beneliath.com/SiMM/dnr.git', 'git@gitlab.beneliath.com:SiMM/dnr.git'},
}
GUIDE_PATHS = (
    'docs/user-manual',
    'scripts/manual',
    'src/assets/docs/moed-comprehensive-user-manual.pdf',
)
MESSAGE_MONKEY_GUIDE_PATHS = (
    'docs/message-monkey-user-guide',
    'scripts/message-monkey-manual',
    'src/templates/audience/manual-content.php',
    'src/assets/docs/message-monkey-comprehensive-user-guide.pdf',
)


def run(args, *, capture=False, check=True, _read_attempt=0):
    command = [str(value) for value in args]
    try:
        result = subprocess.run(
            command, cwd=ROOT, check=check, text=True,
            stdout=subprocess.PIPE if capture else None,
            stderr=subprocess.PIPE if capture else None,
        )
    except subprocess.CalledProcessError as error:
        # Status reads can fail transiently after a protected merge. Never retry mutations.
        read_only = command[:3] in (
            ['gh', 'run', 'view'], ['gh', 'run', 'list'],
            ['gh', 'pr', 'view'], ['gh', 'pr', 'list'],
        )
        temporary = re.search(
            r'TLS handshake timeout|i/o timeout|connection reset by peer|temporary failure in name resolution|HTTP (?:502|503|504)',
            error.stderr or '', re.IGNORECASE,
        )
        if capture and read_only and temporary and _read_attempt < 2:
            milestone(f'Temporary GitHub status connection failure; retry {_read_attempt + 1}/2')
            time.sleep(5 * (_read_attempt + 1))
            return run(command, capture=capture, check=check, _read_attempt=_read_attempt + 1)
        if capture:
            if error.stdout:
                print(error.stdout.rstrip(), file=sys.stderr)
            if error.stderr:
                print(error.stderr.rstrip(), file=sys.stderr)
        raise
    return result.stdout.strip() if capture else result


def succeeds(args):
    return subprocess.run(
        [str(value) for value in args], cwd=ROOT,
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    ).returncode == 0


def git(*args):
    return run(['git', *args], capture=True)


def milestone(message):
    print(f'RELEASE: {message}', flush=True)


def require_tools():
    missing = [name for name in ('git', 'gh', 'ssh', 'scp', 'python3') if not shutil.which(name)]
    if missing:
        raise ValueError('Missing release tools: ' + ', '.join(missing))


def validate_checkout():
    branch = git('branch', '--show-current')
    if not branch:
        raise ValueError('Run the release from main or a named working branch')
    remotes = {}
    for remote, allowed in EXPECTED_REMOTES.items():
        push_url = git('remote', 'get-url', '--push', remote)
        if push_url not in allowed:
            raise ValueError(f'{remote} has unexpected push URL: {push_url}')
        remotes[remote] = (git('remote', 'get-url', remote), push_url)
    configured = set(git('remote').splitlines())
    unexpected = configured - set(EXPECTED_REMOTES)
    if unexpected:
        raise ValueError('Review additional remotes before release: ' + ', '.join(sorted(unexpected)))
    return branch, remotes


def snapshot_tree(checkout):
    """Capture what git add -A would stage using the source's ignore rules."""
    source_index = Path(git('rev-parse', '--path-format=absolute', '--git-path', 'index'))
    with tempfile.TemporaryDirectory(prefix='snapshot-', dir=checkout / '.git') as directory:
        index = Path(directory) / 'index'
        shutil.copy2(source_index, index)
        env = dict(os.environ, GIT_INDEX_FILE=str(index),
                   GIT_OBJECT_DIRECTORY=str(checkout / '.git/objects'), GIT_OPTIONAL_LOCKS='0')
        # This temporary index needs no split index, file monitor, or index hooks.
        command = ['git', '-c', 'core.splitIndex=false', '-c', 'core.fsmonitor=false',
                   '-c', 'core.untrackedCache=false', '-c', f'core.hooksPath={os.devnull}']
        if subprocess.check_output([*command, 'ls-files', '--unmerged'], cwd=ROOT, env=env):
            raise ValueError('Resolve unmerged files before preparing a release')
        subprocess.run([*command, 'add', '-A'], cwd=ROOT, env=env, check=True)
        return subprocess.check_output([*command, 'write-tree'], cwd=ROOT, env=env, text=True).strip()


@contextmanager
def release_checkout(source_branch, remotes, *, retain=False):
    """Prepare and publish with an independent Git directory and working tree."""
    global ROOT
    source = ROOT
    parent = STATE_DIRECTORY / 'checkouts'
    seed_file = os.environ.get('DNR_S1_SPEAKER_SEED_FILE')
    # Repository overrides inherited from a Git hook can redirect writes to the
    # caller's index or refs. Keep transport and credential configuration.
    repo_env = {name: os.environ.pop(name) for name in git('rev-parse', '--local-env-vars').splitlines()
                if name in os.environ and not name.startswith('GIT_CONFIG')}
    checkout = None
    ready = False
    try:
        head = git('rev-parse', 'HEAD')
        parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        checkout = Path(tempfile.mkdtemp(prefix=head[:12] + '-', dir=parent))
        run(['git', 'clone', '--no-hardlinks', '--no-checkout', '--single-branch',
             '--branch', source_branch, '--origin', 'source', source, checkout])
        tree = snapshot_tree(checkout)
        if git('rev-parse', 'HEAD') != head or git('branch', '--show-current') != source_branch:
            raise ValueError('The source branch or commit changed during the snapshot. Retry the release.')
        settings = {}
        for key in ('user.name', 'user.email', 'user.signingkey', 'commit.gpgsign', 'tag.gpgsign',
                    'gpg.format', 'gpg.program', 'gpg.openpgp.program', 'gpg.ssh.program',
                    'gpg.x509.program', 'core.sshCommand'):
            setting = subprocess.run(['git', 'config', '--get', key], cwd=source,
                                     text=True, capture_output=True)
            if setting.returncode == 0:
                settings[key] = setting.stdout.rstrip('\n')
        ROOT = checkout
        git('remote', 'remove', 'source')
        for remote, (fetch_url, push_url) in remotes.items():
            git('remote', 'add', remote, fetch_url)
            git('remote', 'set-url', '--push', remote, push_url)
        for key, value in settings.items():
            git('config', key, value)
        branch = 'codex/release-' + checkout.name if source_branch == 'main' else source_branch
        git('switch', '-C', branch, head)
        git('read-tree', '--reset', '-u', tree)
        # Metadata checks need the already-installed PHP dependencies. Copy
        # them, never symlink back into the developer's mutable checkout.
        if (source / 'vendor').is_dir():
            shutil.copytree(source / 'vendor', checkout / 'vendor')
            with (checkout / '.git/info/exclude').open('a') as exclude:
                exclude.write('\n/vendor/\n')
        if seed_file:
            os.environ['DNR_S1_SPEAKER_SEED_FILE'] = str((source / seed_file).resolve())
        ready = True
        milestone('Using independent release checkout: ' + str(checkout))
        yield checkout, branch
    except BaseException:
        if ready:
            milestone('Release checkout retained for recovery: ' + str(checkout))
        elif checkout is not None:
            shutil.rmtree(checkout)
        raise
    else:
        if not retain:
            shutil.rmtree(checkout)
    finally:
        ROOT = source
        os.environ.update(repo_env)
        if seed_file is not None:
            os.environ['DNR_S1_SPEAKER_SEED_FILE'] = seed_file


@contextmanager
def release_notice():
    source_notice = STATE_DIRECTORY / 'notice-id'
    explicit_notice = os.environ.get('DNR_DEPLOYMENT_NOTICE_ID')
    if source_notice.is_file() and (not explicit_notice or explicit_notice == source_notice.read_text().strip()):
        # Move a manually started notice so its ID has one owner during recovery.
        directory = ROOT / '.git/dnr-deploy'
        directory.mkdir(mode=0o700, exist_ok=True)
        source_notice.replace(directory / 'notice-id')
    notice_id = run(['scripts/deployment_notice.sh', 'start'], capture=True)
    milestone('Preparation notice active')
    try:
        yield notice_id
    except BaseException:
        subprocess.run(['scripts/deployment_notice.sh', 'cancel', notice_id], cwd=ROOT)
        raise


def deployed_commit():
    user = os.environ.get('DNR_S1_USER', 'dgilmore')
    host = os.environ.get('DNR_S1_HOST', '192.168.1.150')
    directory = os.environ.get('DNR_S1_PROJECT_DIR', '/home/dgilmore/moed')
    if not re.fullmatch(r'[A-Za-z0-9._-]+', user) or not re.fullmatch(r'[A-Za-z0-9.:-]+', host):
        raise ValueError('Invalid s1 connection identity')
    if not re.fullmatch(r'/[A-Za-z0-9._/-]+', directory):
        raise ValueError('Invalid s1 project directory')
    commit = run([
        'ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', f'{user}@{host}',
        'git', '-C', directory, 'rev-parse', 'HEAD',
    ], capture=True)
    if not re.fullmatch(r'[0-9a-f]{40}', commit):
        raise ValueError('s1 did not return a deployed commit')
    return commit


def quick_preflight():
    run(['git', 'diff', '--check', 'HEAD'])
    run(['gh', 'auth', 'status'], capture=True)
    run(['php', 'tests/minified_assets_test.php'], capture=True)
    remote_heads = [git('ls-remote', '--exit-code', remote, 'refs/heads/main').split()[0]
                    for remote in EXPECTED_REMOTES]
    if len(set(remote_heads)) != 1:
        raise ValueError('Reconcile GitHub and GitLab main before release preparation')
    user = os.environ.get('DNR_S1_USER', 'dgilmore')
    host = os.environ.get('DNR_S1_HOST', '192.168.1.150')
    directory = os.environ.get('DNR_S1_PROJECT_DIR', '/home/dgilmore/moed')
    password = os.environ.get('DNR_S1_BACKUP_PASSWORD_FILE', directory + '/secrets/deployment_backup_password')
    if not re.fullmatch(r'[A-Za-z0-9._-]+', user) or not re.fullmatch(r'[A-Za-z0-9.:-]+', host) \
            or any(not re.fullmatch(r'/[A-Za-z0-9._/-]+', path) for path in (directory, password)):
        raise ValueError('Invalid s1 preflight connection or path')
    result = subprocess.run(['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10',
                             f'{user}@{host}', 'python3', '-', directory, password],
                            input=(ROOT / 'scripts/deployment_preflight.py').read_text(),
                            text=True, capture_output=True, timeout=90)
    if result.returncode:
        raise ValueError(result.stderr.strip() or 's1 deployment preflight failed')
    milestone('Quick deployment preflight passed: ' + result.stdout.strip())


def guide_changed_since(commit, paths=GUIDE_PATHS):
    run(['git', 'cat-file', '-e', commit + '^{commit}'])
    result = subprocess.run(
        ['git', 'diff', '--quiet', commit, '--', *paths], cwd=ROOT,
    )
    if result.returncode not in (0, 1):
        raise subprocess.CalledProcessError(result.returncode, result.args)
    untracked_or_modified = git('status', '--porcelain', '--untracked-files=all', '--', *paths)
    return result.returncode == 1 or bool(untracked_or_modified)


def prepare_version(args, deployed):
    if not args.resume_version:
        command = ['scripts/prepare_release', args.bump, '--base-ref', 'origin/main']
        if args.plugin_bump:
            command += ['--plugin-bump', args.plugin_bump]
        run(command)
        return
    # A paused release may already be merged but not tagged or deployed. Keep
    # its version while qualifying a follow-up fix through the full PR workflow.
    version = (ROOT / 'VERSION').read_text().strip()
    if args.plugin_bump or version != args.resume_version or git('show', 'origin/main:VERSION') != version:
        raise ValueError('Resume requires the same prepared version on main, without a plugin bump')
    previous = git('show', deployed + ':VERSION')
    parts = list(map(int, previous.split('.')))
    index = {'major': 0, 'minor': 1, 'patch': 2}[args.bump]
    parts[index] += 1
    for following in range(index + 1, 3):
        parts[following] = 0
    if version != '.'.join(map(str, parts)):
        raise ValueError('Resume version must be the requested bump from the deployed release')
    for remote in EXPECTED_REMOTES:
        if git('ls-remote', '--tags', remote, 'refs/tags/v' + version):
            raise ValueError('Cannot resume an already published version: ' + version)
    run(['scripts/prepare_release', 'check', '--base-ref', deployed])


def verify_guide_if_changed(commit):
    if not guide_changed_since(commit):
        milestone('Comprehensive Guide unchanged since the deployed revision')
        return
    milestone('Verifying the changed Comprehensive Guide')
    run(['python3', 'scripts/manual/verify.py'])
    version = (ROOT / 'VERSION').read_text().strip()
    report = json.loads((ROOT / 'docs/user-manual/verification.json').read_text())
    if report.get('release', {}).get('version') != version:
        raise ValueError('Changed Comprehensive Guide does not identify release ' + version)


def prepare_message_monkey_guide_if_changed(commit):
    if not guide_changed_since(commit, MESSAGE_MONKEY_GUIDE_PATHS):
        milestone('MessageMonkey guide unchanged since the deployed revision')
        return
    # Use the reviewed content and native screenshots; only the generated PDF
    # is rebuilt after VERSION changes. Never recapture live account screens.
    milestone('Building and verifying the updated MessageMonkey guide for this release')
    run([sys.executable, 'scripts/message-monkey-manual/build.py'])
    run([sys.executable, 'scripts/message-monkey-manual/verify.py'])
    shutil.copyfile(ROOT / 'output/pdf/message-monkey-comprehensive-user-guide.pdf',
                    ROOT / 'src/assets/docs/message-monkey-comprehensive-user-guide.pdf')
    run(['node', 'scripts/build-asset-manifest.mjs'])


def release_body(version, summary):
    return (
        f'{summary.rstrip(".")}.\n\n'
        f'This PR prepares application release {version}. Release metadata and migration '
        'integrity are checked locally. Protected PR checks must pass before the squash merge; '
        'the exact merged main commit must then pass final-main CI and image qualification '
        'before publication and the guarded s1 deployment.'
    )


def finish_qualified_release(directory, commit, qualify_only=False):
    if not qualify_only:
        run(['scripts/deploy_s1.sh', commit])
        return None
    saved = STATE_DIRECTORY / ('qualified-' + commit)
    saved.mkdir(parents=True, exist_ok=True, mode=0o700)
    for name in ('manifest.json', 'mirrors.json'):
        shutil.copyfile(directory / name, saved / name)
    milestone('Qualified release retained for an isolated rollout rehearsal: ' + str(saved))
    return saved


def open_or_update_pr(branch, title, body):
    existing = json.loads(run([
        'gh', 'pr', 'list', '--head', branch, '--base', 'main', '--state', 'open',
        '--limit', '1', '--json', 'number,url',
    ], capture=True))
    if existing:
        pr = existing[0]
        run(['gh', 'pr', 'edit', str(pr['number']), '--title', title, '--body', body])
        return pr
    url = run([
        'gh', 'pr', 'create', '--base', 'main', '--head', branch,
        '--title', title, '--body', body,
    ], capture=True)
    number = run(['gh', 'pr', 'view', url, '--json', 'number', '--jq', '.number'], capture=True)
    return {'number': int(number), 'url': url}


def wait_for_pr(pr, head, timeout_minutes):
    milestone(f'Waiting for protected checks on PR #{pr}')
    deadline = time.monotonic() + timeout_minutes * 60
    next_update = time.monotonic() + 300
    while time.monotonic() < deadline:
        result = subprocess.run(
            ['gh', 'pr', 'checks', str(pr), '--json', 'name,state,bucket,link'], cwd=ROOT,
            text=True, capture_output=True,
        )
        checks = json.loads(result.stdout) if result.stdout.strip() else []
        failed = [check for check in checks if check['bucket'] in ('fail', 'cancel')]
        if failed:
            summary = ', '.join(check['name'] for check in failed)
            raise ValueError(f'Protected PR checks failed: {summary} ({failed[0]["link"]})')
        if checks and all(check['bucket'] in ('pass', 'skipping') for check in checks):
            break
        if time.monotonic() >= next_update:
            pending = [check['name'] for check in checks if check['bucket'] == 'pending']
            milestone('PR checks still running' + (': ' + ', '.join(pending) if pending else ''))
            next_update = time.monotonic() + 300
        time.sleep(30)
    else:
        raise TimeoutError(f'Protected PR checks exceeded {timeout_minutes} minutes')
    current = run(['gh', 'pr', 'view', str(pr), '--json', 'headRefOid', '--jq', '.headRefOid'], capture=True)
    if current != head:
        raise ValueError('PR head changed while checks were running')
    run(['gh', 'pr', 'merge', str(pr), '--squash', '--match-head-commit', head])
    for _ in range(30):
        state = json.loads(run(['gh', 'pr', 'view', str(pr), '--json', 'state,mergeCommit'], capture=True))
        commit = (state.get('mergeCommit') or {}).get('oid')
        if state.get('state') == 'MERGED' and re.fullmatch(r'[0-9a-f]{40}', commit or ''):
            return commit
        time.sleep(2)
    raise TimeoutError('PR did not report its merge commit')


def find_main_ci(commit):
    for _ in range(60):
        runs = json.loads(run([
            'gh', 'run', 'list', '--commit', commit, '--branch', 'main', '--event', 'push',
            '--workflow', 'CI', '--limit', '1', '--json', 'databaseId,headSha,status,conclusion,url',
        ], capture=True))
        if runs and runs[0]['headSha'] == commit:
            return runs[0]
        time.sleep(5)
    raise TimeoutError('Final-main CI did not start within five minutes')


def wait_for_main_ci(run_id, timeout_minutes):
    milestone(f'Waiting internally for final-main CI run {run_id}')
    deadline = time.monotonic() + timeout_minutes * 60
    next_update = time.monotonic() + 300
    while time.monotonic() < deadline:
        state = json.loads(run([
            'gh', 'run', 'view', str(run_id), '--json', 'status,conclusion,url,jobs',
        ], capture=True))
        if state['status'] == 'completed':
            if state['conclusion'] != 'success':
                failed = [job['name'] for job in state['jobs'] if job.get('conclusion') not in ('success', 'skipped')]
                raise ValueError('Final-main CI failed: ' + ', '.join(failed) + f" ({state['url']})")
            return state
        if time.monotonic() >= next_update:
            active = [job['name'] for job in state['jobs'] if job['status'] == 'in_progress']
            milestone('CI still running' + (': ' + ', '.join(active) if active else ''))
            next_update = time.monotonic() + 300
        time.sleep(30)
    raise TimeoutError(f'Final-main CI exceeded {timeout_minutes} minutes')


def write_receipt(data):
    STATE_DIRECTORY.mkdir(parents=True, exist_ok=True)
    path = STATE_DIRECTORY / 'last-release-run.json'
    path.write_text(json.dumps(data, indent=2, sort_keys=True) + '\n')
    return path


def parse_args(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('bump', choices=('major', 'minor', 'patch'))
    parser.add_argument('--summary', required=True, help='Concise release behavior for the commit and PR')
    parser.add_argument('--plugin-bump', choices=('major', 'minor', 'patch'))
    parser.add_argument('--resume-version', help='Continue an already merged, untagged version after an interruption')
    parser.add_argument('--ci-timeout-minutes', type=int, default=90)
    parser.add_argument('--plan', action='store_true', help='Validate local configuration and print the bounded stages')
    parser.add_argument('--qualify-only', action='store_true',
                        help='Retain qualified images/manifest for a first-rollout rehearsal; do not deploy to s1')
    args = parser.parse_args(argv)
    if not 10 <= args.ci_timeout_minutes <= 180:
        parser.error('--ci-timeout-minutes must be between 10 and 180')
    if not args.summary.strip() or '\n' in args.summary:
        parser.error('--summary must be one non-empty line')
    if args.resume_version and not re.fullmatch(r'(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)', args.resume_version):
        parser.error('--resume-version must be x.y.z')
    return args


def main(argv=None):
    global STATE_DIRECTORY
    args = parse_args(argv)
    require_tools()
    source_branch, remotes = validate_checkout()
    if args.plan:
        run(['python3', 'scripts/ai_help/check_source_hashes.py'], capture=True)
        print(json.dumps({
            'branch': source_branch,
            'bump': args.bump,
            'stages': ['isolated release checkout', 'AI Coach source hashes', 'preflight', 'notice',
                       'prepare', 'commit', 'publish branch', 'protected PR checks', 'merge',
                       'publish main', 'final-main CI', 'publish tag',
                       'retain qualified release' if args.qualify_only else 'verified backup and s1 deployment', 'receipt'],
            'polling': 'internal; one progress line every five minutes',
        }, indent=2))
        return

    STATE_DIRECTORY = Path(git('rev-parse', '--path-format=absolute', '--git-path', 'dnr-deploy'))

    notice_id = None
    publication_directory = None
    stage = 'creating isolated release checkout'
    try:
        with release_checkout(source_branch, remotes, retain=args.qualify_only) as (publication_directory, branch):
            stage = 'checking AI Coach source hashes'
            run(['python3', 'scripts/ai_help/check_source_hashes.py'], capture=True)
            milestone('AI Coach source hashes match')
            stage = 'quick deployment preflight'
            quick_preflight()
            run(['git', 'fetch', 'origin', 'main'])
            if not succeeds(['git', 'merge-base', '--is-ancestor', 'origin/main', 'HEAD']):
                raise ValueError('Update the source branch to include current origin/main')
            stage = 'starting deployment notice'
            with release_notice() as notice_id:
                stage = 'preparing release metadata'
                deployed = deployed_commit()
                prepare_version(args, deployed)
                stage = 'verifying release guides'
                verify_guide_if_changed(deployed)
                prepare_message_monkey_guide_if_changed(deployed)
                version = (ROOT / 'VERSION').read_text().strip()
                title = f'Release {version}: {args.summary.strip().rstrip(".")}'
                stage = 'committing the prepared release'
                run(['git', 'add', '-A'])
                run(['git', 'diff', '--cached', '--check'])
                if not succeeds(['git', 'diff', '--cached', '--quiet']):
                    run(['git', 'commit', '-m', title])
                head = git('rev-parse', 'HEAD')
                milestone(f'Publishing release branch {branch} at {head[:12]}')
                stage = 'publishing release branch'
                for remote in EXPECTED_REMOTES:
                    run(['git', 'push', remote, f'{head}:refs/heads/{branch}'])
                stage = 'protected PR checks and merge'
                pr = open_or_update_pr(branch, title, release_body(version, args.summary.strip()))
                milestone('Release PR: ' + pr['url'])
                merged = wait_for_pr(pr['number'], head, args.ci_timeout_minutes)
                milestone(f'PR #{pr["number"]} merged as {merged[:12]}')
                run(['git', 'fetch', 'origin', 'main'])
                if git('rev-parse', 'refs/remotes/origin/main') != merged:
                    raise ValueError('GitHub main does not match the protected merge commit')
                # Local main may have supplied commits now represented by a squash
                # merge. Point the clone's main at the verified merge commit.
                run(['git', 'switch', '-C', 'main', merged])
                stage = 'publishing merged main'
                for remote in EXPECTED_REMOTES:
                    run(['git', 'push', remote, f'{merged}:refs/heads/main'])
                stage = 'final-main CI and image qualification'
                ci = find_main_ci(merged)
                wait_for_main_ci(ci['databaseId'], args.ci_timeout_minutes)
                milestone('Final-main CI and immutable image qualification passed')
                with tempfile.TemporaryDirectory(prefix='dnr-release-') as directory:
                    release_directory = Path(directory)
                    run(['gh', 'run', 'download', str(ci['databaseId']), '--name', f'release-{merged}',
                         '--dir', release_directory])
                    mirrors = release_directory / 'mirrors.json'
                    stage = 'publishing release tag and mirrors'
                    run(['python3', 'scripts/mirror_release.py', release_directory / 'manifest.json',
                         '--publish', '--output', mirrors])
                    stage = 'retaining qualified release' if args.qualify_only else 'verified backup and s1 deployment'
                    qualified_directory = finish_qualified_release(release_directory, merged, args.qualify_only)
                    mirror_state = json.loads(mirrors.read_text())
        receipt = {
            'status': 'qualified' if args.qualify_only else 'success', 'version': version, 'commit': merged,
            'pull_request': pr['url'], 'ci_run_id': ci['databaseId'],
            'remotes': mirror_state['remotes'], 'notice_id': notice_id,
        }
        if qualified_directory:
            receipt['qualified_directory'] = str(qualified_directory)
            receipt['publication_checkout'] = str(publication_directory)
        receipt_path = write_receipt(receipt)
        milestone(f'{"Release qualified; s1 unchanged" if args.qualify_only else "Deployment verified"}; receipt {receipt_path}')
        print(json.dumps(receipt, indent=2, sort_keys=True))
    except (OSError, ValueError, TimeoutError, subprocess.CalledProcessError) as error:
        write_receipt({'status': 'failed', 'stage': stage, 'error': str(error),
                       'notice_id': notice_id,
                       'publication_checkout': str(publication_directory) if publication_directory else None})
        raise


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, TimeoutError, subprocess.CalledProcessError) as error:
        raise SystemExit(str(error))

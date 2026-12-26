#!/usr/bin/env python3
"""Run the authorized protected release and s1 deployment as one bounded process."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time
import zipfile

import release_estimates
import release_image_reviews
from release_cache import guide_cached, guide_proof, read_json, write_json
from deployment_notice import SAVE_WINDOW_SECONDS, earliest_save_window
from release_timestamp import release_clock


ROOT = Path(__file__).resolve().parent.parent
STATE_DIRECTORY = ROOT / '.git/dnr-deploy'
EXPECTED_REMOTES = {
    'origin': {'git@github.com:beneliath/DNR.git', 'https://github.com/beneliath/DNR.git'},
    'gitlab': {'https://gitlab.beneliath.com/SiMM/dnr.git', 'git@gitlab.beneliath.com:SiMM/dnr.git'},
}
GUIDE_PATHS = (
    'docs/user-manual',
    'scripts/manual',
    'scripts/ai_help/index_comprehensive_manual.py',
    'src/assets/dnr-logo.svg',
    'src/assets/docs/moed-comprehensive-user-manual.pdf',
)
MESSAGE_MONKEY_GUIDE_PATHS = (
    'docs/message-monkey-user-guide',
    'scripts/message-monkey-manual',
    'scripts/manual/guide-settings.json',
    'scripts/manual/guide_quality.py',
    'src/assets/audience-logo-transparent.svg',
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


def project_cutover(timings, phase, elapsed=0, guide_seconds=0):
    """Report an advisory forecast only. The host owns the actual save deadline."""
    if not timings:
        return
    bounds = release_estimates.remaining(timings, phase, elapsed, guide_seconds)
    if not bounds:
        milestone(f'{phase} has exceeded the expected range. ETA paused until the next stage.')
        return
    now, earliest = time.time(), earliest_save_window()
    lo, hi = [max(now + seconds, earliest) for seconds in bounds]
    first, last = lo + SAVE_WINDOW_SECONDS, hi + SAVE_WINDOW_SECONDS
    override = os.environ.get('DNR_MAINTENANCE_ESTIMATE_MINUTES', '')
    maintenance = timings['maintenance']
    if re.fullmatch('[0-9]{1,3}', override) and 5 <= int(override) <= 240:
        maintenance = int(override) * 60

    def window(start, end):
        return release_clock(start) if start == end else release_clock(start) + ' to ' + release_clock(end)

    milestone(f'Projected save window {window(lo, hi)}, cut-over {window(first, last)}, '
              f'sign-in {window(first + maintenance, last + maintenance)} (estimate until host confirmation)')


def require_tools():
    missing = [name for name in ('git', 'gh', 'ssh', 'scp', 'python3', 'docker') if not shutil.which(name)]
    if missing:
        raise ValueError('Missing release tools: ' + ', '.join(missing))


def validate_checkout(*, resume=False):
    branch = git('branch', '--show-current')
    if not branch or (branch == 'main' and not resume):
        raise ValueError('Run the release from its non-main working branch')
    for remote, allowed in EXPECTED_REMOTES.items():
        actual = git('remote', 'get-url', '--push', remote)
        if actual not in allowed:
            raise ValueError(f'{remote} has unexpected push URL: {actual}')
    configured = set(git('remote').splitlines())
    unexpected = configured - set(EXPECTED_REMOTES)
    if unexpected:
        raise ValueError('Review additional remotes before release: ' + ', '.join(sorted(unexpected)))
    return branch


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


def quick_preflight(resuming=None):
    run(['git', 'diff', '--check'])
    run(['gh', 'auth', 'status'], capture=True)
    run(['php', 'tests/minified_assets_test.php'], capture=True)
    for test in ('ui_label_title_case_test.php', 'label_punctuation_test.php'):
        run(['php', 'tests/' + test])
    remote_heads = [git('ls-remote', '--exit-code', remote, 'refs/heads/main').split()[0]
                    for remote in EXPECTED_REMOTES]
    if len(set(remote_heads)) != 1:
        # An interrupted publication can leave GitLab exactly one protected merge behind.
        if (not resuming or resuming.get('main_published')
                or remote_heads != [resuming.get('merged'), resuming.get('base')]):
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
    return json.loads(result.stdout)


def guide_changed_since(commit, paths=GUIDE_PATHS):
    run(['git', 'cat-file', '-e', commit + '^{commit}'])
    result = subprocess.run(
        ['git', 'diff', '--quiet', commit, '--', *paths], cwd=ROOT,
    )
    if result.returncode not in (0, 1):
        raise subprocess.CalledProcessError(result.returncode, result.args)
    untracked_or_modified = git('status', '--porcelain', '--untracked-files=all', '--', *paths)
    return result.returncode == 1 or bool(untracked_or_modified)


def release_paths(base):
    changed = git('diff', '--name-only', '--no-renames', '-z', base, '--')
    new = git('ls-files', '--others', '--exclude-standard', '-z')
    return set(changed.split('\0') + new.split('\0')) - {''}


def backup_review_areas(base):
    """Highlight recovery concerns, including new files the runner will stage with git add -A."""
    paths = release_paths(base)
    patterns = {
        'schema, triggers and database permissions': r'^migrations/|\.sql$|^scripts/(migrate|configure_database_privileges)',
        'backup and restore': r'backup|restore|recovery',
        'stored files and encryption': r'persistent_file|file_storage|upload|encryption|two_factor',
        'database runtime and capacity': r'^docker-compose.*\.ya?ml$|^docker/mysql|^Dockerfile$',
    }
    return [area for area, pattern in patterns.items() if any(re.search(pattern, path, re.I) for path in paths)]


def preflight_commands(paths):
    commands = []
    if any(p.endswith(('.php', '.neon')) or p in ('composer.json', 'composer.lock') for p in paths):
        commands.append(['composer', 'analyse'])
    shared = any(p.startswith(('migrations/', 'scripts/configure_database_privileges', 'docker/mysql'))
                 or p.endswith('.sql') for p in paths)
    if shared or any(p.endswith('_integration_test.php') and 'audience' not in p for p in paths):
        commands.append(['python3', 'scripts/integration_environment.py', 'database'])
    elif any(p.startswith(('src/audience_', 'src/message_monkey/', 'src/templates/audience/',
                            'tests/audience_', 'src/mail_dispatch')) and p.endswith('.php') for p in paths):
        commands.append(['python3', 'scripts/integration_environment.py', 'release-audience'])
    if shared or any(p.startswith(('scripts/deployment_backup', 'scripts/deploy_release_host',
                                   'scripts/account_release', 'scripts/release_migration_rehearsal',
                                   'tests/deployment_backup')) for p in paths):
        commands.append(['python3', 'scripts/integration_environment.py', 'deployment-backup'])
    return commands


def check_changes(base):
    commands = preflight_commands(release_paths(base))
    if not commands:
        return
    milestone('Local release checks: ' + ', '.join(c[-1] for c in commands))
    # Disposable suites own the same local Docker build lock. Only PHPStan overlaps them.
    with ThreadPoolExecutor(max_workers=1) as pool:
        analysis = pool.submit(run, commands.pop(0), capture=True) if commands[0][0] == 'composer' else None
        for command in commands:
            run(command)
        if analysis:
            analysis.result()
    milestone('Local release checks passed')


def changed_guides(deployed):
    pending = []
    for name, paths, seconds, build in (
            ('moed', GUIDE_PATHS, 360, verify_guide_if_changed),
            ('message-monkey', MESSAGE_MONKEY_GUIDE_PATHS, 240, prepare_message_monkey_guide_if_changed)):
        if not guide_changed_since(deployed, paths):
            continue
        proof = STATE_DIRECTORY / ('verified-' + name + '.json')
        if guide_cached(ROOT, proof, name):
            milestone(f'Reusing the verified {name} guide for this release')
        else:
            pending.append((name, proof, seconds, build))
    return pending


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
    milestone('Building and verifying the changed Comprehensive Guide for this release')
    run([sys.executable, 'scripts/manual/build.py'])
    run([sys.executable, 'scripts/manual/verify.py'])
    version = (ROOT / 'VERSION').read_text().strip()
    report = json.loads((ROOT / 'docs/user-manual/verification.json').read_text())
    if report.get('release', {}).get('version') != version:
        raise ValueError('Changed Comprehensive Guide does not identify release ' + version)
    shutil.copyfile(ROOT / 'output/pdf/moed-comprehensive-user-manual.pdf',
                    ROOT / 'src/assets/docs/moed-comprehensive-user-manual.pdf')
    run([sys.executable, 'scripts/ai_help/index_comprehensive_manual.py'])
    run(['node', 'scripts/build-asset-manifest.mjs'])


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


def release_body(version, summary, backup_review):
    return (
        f'{summary.rstrip(".")}.\n\n'
        f'**Database backup and restore** — {backup_review["decision"]}. {backup_review["reason"]}\n\n'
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


def wait_for_pr(pr, head, timeout_minutes, timings=None):
    milestone(f'Waiting for protected checks on PR #{pr}')
    started = time.monotonic()
    project_cutover(timings, 'PR')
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
        skipped = [c['name'] for c in checks if c['bucket'] == 'skipping' and c['name'] != 'release-image']
        if skipped:
            raise ValueError('Required PR checks skipped: ' + ', '.join(skipped))
        integration_passed = any(c['name'] == 'integration' and c['bucket'] == 'pass' for c in checks)
        if result.returncode == 0 and integration_passed and all(c['bucket'] in ('pass', 'skipping') for c in checks):
            break
        if time.monotonic() >= next_update:
            pending = [check['name'] for check in checks if check['bucket'] == 'pending']
            milestone('PR checks still running' + (': ' + ', '.join(pending) if pending else ''))
            project_cutover(timings, 'PR', time.monotonic() - started)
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


def wait_for_main_ci(run_id, timeout_minutes, timings=None):
    milestone(f'Waiting internally for final-main CI run {run_id}')
    started = time.monotonic()
    deadline = started + timeout_minutes * 60
    previous_phase = None
    next_update = started
    while time.monotonic() < deadline:
        state = json.loads(run([
            'gh', 'run', 'view', str(run_id), '--json', 'status,conclusion,url,jobs',
        ], capture=True))
        if state['status'] == 'completed':
            if state['conclusion'] != 'success':
                failed = [job['name'] for job in state['jobs'] if job.get('conclusion') not in ('success', 'skipped')]
                raise ValueError('Final-main CI failed: ' + ', '.join(failed) + f" ({state['url']})")
            passed = {j['name'] for j in state['jobs'] if j['conclusion'] == 'success'}
            if not {'release-image', 'integration'} <= passed or any(j['conclusion'] != 'success' for j in state['jobs']):
                raise ValueError('Incomplete final-main CI or image qualification')
            return state
        phase, elapsed = release_estimates.active_phase(state['jobs'], time.monotonic() - started)
        if phase != previous_phase or time.monotonic() >= next_update:
            active = [job['name'] for job in state['jobs'] if job['status'] == 'in_progress']
            milestone('CI still running' + (': ' + ', '.join(active) if active else ''))
            project_cutover(timings, phase, elapsed)
            previous_phase = phase
            next_update = time.monotonic() + 300
        time.sleep(30)
    raise TimeoutError(f'Final-main CI exceeded {timeout_minutes} minutes')


def write_receipt(data):
    path = STATE_DIRECTORY / 'last-release-run.json'
    write_json(path, data)
    return path


def parse_args(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('bump', choices=('major', 'minor', 'patch'))
    parser.add_argument('--resume', action='store_true', help='Continue the exact checkpoint without preparing another version')
    parser.add_argument('--summary', help='Concise release behavior for the commit and PR')
    parser.add_argument('--backup-review', nargs=2, metavar=('DECISION', 'REASON'),
                        help='Record unchanged or updated and a short reason with checks in the PR and receipt')
    parser.add_argument('--plugin-bump', choices=('major', 'minor', 'patch'))
    parser.add_argument('--resume-version', help='Continue an already merged, untagged version after an interruption')
    parser.add_argument('--ci-timeout-minutes', type=int, default=90)
    parser.add_argument('--plan', action='store_true', help='Validate local configuration and print the bounded stages')
    parser.add_argument('--qualify-only', action='store_true',
                        help='Retain qualified images/manifest for a first-rollout rehearsal; do not deploy to s1')
    args = parser.parse_args(argv)
    if not 10 <= args.ci_timeout_minutes <= 180:
        parser.error('--ci-timeout-minutes must be between 10 and 180')
    if args.resume:
        if args.summary or args.plan or args.plugin_bump or args.resume_version or args.backup_review:
            parser.error('--resume uses the reviewed release inputs and cannot change them')
    elif not args.summary or not args.summary.strip() or '\n' in args.summary:
        parser.error('--summary must be one non-empty line')
    # A change in behavior may affect recovery even if no path matches the hints.
    if not args.plan and not args.resume and not args.backup_review:
        parser.error('Review backup and restore impact. Supply --backup-review unchanged|updated "reason and checks"')
    if args.backup_review:
        decision, reason = args.backup_review
        if decision not in ('unchanged', 'updated') or not reason.strip() or not reason.isprintable():
            parser.error('--backup-review needs unchanged or updated and a one-line reason with verification')
    try:
        earliest_save_window()
    except ValueError as exc:
        parser.error(str(exc))
    if args.resume_version and not re.fullmatch(r'(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)', args.resume_version):
        parser.error('--resume-version must be x.y.z')
    return args


RELEASE_ERRORS = (ValueError, KeyError, OSError, zipfile.BadZipFile, subprocess.SubprocessError)


def checkpoint_path():
    return STATE_DIRECTORY / 'pending-release.json'


def save_progress(progress, **changes):
    progress.update(changes)
    write_json(checkpoint_path(), progress)


def resume_progress(args, branch):
    saved = read_json(checkpoint_path())
    if (not saved or saved.get('completed') or saved.get('bump') != args.bump
            or saved.get('qualify_only') != args.qualify_only):
        raise ValueError('No matching pending release. Check the requested bump and qualification mode.')
    if git('status', '--porcelain', '--untracked-files=normal'):
        raise ValueError('Resume requires an unchanged clean checkout')
    for key in ('head', 'base', 'deployed'):
        if not re.fullmatch('[0-9a-f]{40}', saved.get(key, '')):
            raise ValueError('Invalid release checkpoint')
    pr = saved['pr']
    current = json.loads(run(['gh', 'pr', 'view', str(pr['number']), '--json',
                              'state,headRefName,headRefOid,baseRefName,mergeCommit,url'], capture=True))
    if (current['url'] != pr['url'] or current['baseRefName'] != 'main'
            or current['headRefName'] != saved['branch'] or current['headRefOid'] != saved['head']):
        raise ValueError('The protected pull request no longer matches the saved release')
    if current['state'] == 'MERGED':
        merged = current['mergeCommit']['oid']
        if not re.fullmatch('[0-9a-f]{40}', merged) or saved.get('merged', merged) != merged:
            raise ValueError('The protected merge no longer matches the saved release')
        saved['merged'] = merged
    elif current['state'] != 'OPEN' or saved.get('merged'):
        raise ValueError('The release PR is no longer open or its protected merge changed')
    if branch == 'main' and saved.get('merged'):
        if git('rev-parse', 'HEAD') not in (saved['base'], saved['merged']):
            raise ValueError('Local main moved since the release was interrupted')
    elif branch != saved['branch'] or git('rev-parse', 'HEAD') != saved['head']:
        raise ValueError('The working branch no longer matches the release checkpoint')
    if git('show', saved['head'] + ':VERSION') != saved['version']:
        raise ValueError('Saved version differs from the reviewed branch')
    return saved


def retry_interrupted_image(progress, ci):
    """One explicit resume may requeue a failed transport step, never a test or scan."""
    if ci['conclusion'] != 'failure' or progress.get('image_retry'):
        return
    run_id = str(ci['databaseId'])
    result = json.loads(run(['gh', 'run', 'view', run_id, '--json', 'headSha,jobs,attempt'], capture=True))
    failed = [job for job in result['jobs'] if job['conclusion'] != 'success']
    if (result['headSha'] != progress['merged'] or result['attempt'] != 1 or len(failed) != 1
            or failed[0]['name'] != 'release-image' or failed[0]['conclusion'] != 'failure'):
        return
    steps = [step['name'] for step in failed[0]['steps'] if step['conclusion'] == 'failure']
    if steps != ['Build or reuse immutable candidates']:
        return
    job = str(failed[0]['databaseId'])
    logs = run(['gh', 'run', 'view', run_id, '--job', job, '--log-failed'], capture=True)
    marker = 'Temporary registry transfer failure for ' + progress['merged']
    if not any(line.rstrip().endswith(marker) for line in logs.splitlines()[-10:]):
        return
    save_progress(progress, image_retry=job)
    milestone('Retrying interrupted registry transfer on the same merged commit')
    run(['gh', 'run', 'rerun', '--job', job])
    for _ in range(30):
        attempt = run(['gh', 'run', 'view', run_id, '--json', 'attempt', '--jq', '.attempt'], capture=True)
        if attempt.isdecimal() and int(attempt) > result['attempt']:
            return
        time.sleep(3)
    raise TimeoutError('GitHub has not confirmed the image retry yet')


def prepare_branch(args, branch, deployed, review, archive, evidence, timings):
    if not succeeds(['git', 'merge-base', '--is-ancestor', 'origin/main', 'HEAD']):
        raise ValueError('Update the release branch to include current origin/main')
    prepare_version(args, deployed)
    version = (ROOT / 'VERSION').read_text().strip()
    carried = release_image_reviews.prepare(ROOT, evidence, version, archive=archive)
    milestone(f'Image reviews checked. Matched {carried} records against the prior qualified scan.')
    guides = changed_guides(deployed)
    project_cutover(timings, 'PR', guide_seconds=sum(g[2] for g in guides))
    for name, proof, _, build in guides:
        build(deployed)
        write_json(proof, guide_proof(ROOT, name))
    run(['git', 'diff', '--check'])
    title = f'Release {version}: {args.summary.strip().rstrip(".")}'
    run(['git', 'add', '-A'])
    if not succeeds(['git', 'diff', '--cached', '--quiet']):
        run(['git', 'commit', '-m', title])
    head = git('rev-parse', 'HEAD')
    if not succeeds(['git', 'merge-base', '--is-ancestor', 'origin/main', head]):
        raise ValueError('Release branch must contain current origin/main')
    milestone(f'Publishing release branch {branch} at {head[:12]}')
    for remote in EXPECTED_REMOTES:
        run(['git', 'push', remote, f'{head}:refs/heads/{branch}'])
    pr = open_or_update_pr(branch, title, release_body(version, args.summary.strip(), review))
    progress = dict(branch=branch, head=head, pr=pr, base=git('rev-parse', 'origin/main'),
                    deployed=deployed, version=version, bump=args.bump, backup_review=review,
                    qualify_only=args.qualify_only)
    save_progress(progress)
    return progress


def publish_merge(progress):
    merged = progress['merged']
    run(['git', 'fetch', 'origin'])
    if (git('rev-parse', 'origin/main') != merged
            or git('rev-parse', merged + '^{tree}') != git('rev-parse', progress['head'] + '^{tree}')):
        raise ValueError('Protected main moved or differs from the reviewed release tree')
    run(['git', 'switch', 'main'])
    run(['git', 'merge', '--ff-only', 'origin/main'])
    if git('rev-parse', 'HEAD') != merged:
        raise ValueError('Local main does not match the protected merge commit')
    if not progress.get('main_published'):
        for remote in EXPECTED_REMOTES:
            run(['git', 'push', remote, f'{merged}:refs/heads/main'])
        save_progress(progress, main_published=True)


def main(argv=None):
    args = parse_args(argv)
    require_tools()
    branch = validate_checkout(resume=True) if args.resume else validate_checkout()
    run(['python3', 'scripts/ai_help/check_source_hashes.py'], capture=True)
    if args.plan:
        print(json.dumps({
            'branch': branch,
            'bump': args.bump,
            'backup_review_areas_vs_origin_main': backup_review_areas('origin/main'),
            'stages': ['AI Coach source hashes', 'preflight and UI labels', 'deployed inventory advisory check',
                       'database backup and restore review', 'local checks for affected paths', 'notice', 'prepare',
                       'image reviews', 'guides', 'commit', 'publish branch', 'protected PR checks',
                       'merge', 'publish main', 'final-main CI', 'publish tag',
                       'retain qualified release' if args.qualify_only else 'verified backup and s1 deployment', 'receipt'],
            'polling': 'internal; updates on stage changes and every five minutes',
        }, indent=2))
        return

    milestone('AI Coach source hashes match')

    notice_id = None
    completed = False
    progress = None
    stage = 'quick deployment preflight'
    try:
        if args.resume:
            stage = 'validating saved release'
            progress = resume_progress(args, branch)
        evidence = quick_preflight(progress) if progress else quick_preflight()
        timings = None if args.qualify_only else evidence.get('timings')
        history = STATE_DIRECTORY / 'release-times.json'
        release_estimates.load(timings, history)
        deployed = evidence['commit']
        if progress and deployed != progress['deployed']:
            raise ValueError('The s1 commit changed. Check the deployment receipt before continuing.')
        stage = 'screening deployed image inventories'
        with release_image_reviews.verified_scan(evidence) as archive:
            release_image_reviews.screen_deployed_images(ROOT, evidence, archive)
            milestone('Deployed inventories checked for new advisories')
            stage = 'database backup and restore review'
            if progress:
                backup_review = progress['backup_review']
            else:
                decision, reason = args.backup_review
                backup_review = dict(decision=decision, reason=reason.strip(), areas=backup_review_areas(deployed))
            milestone(f"Database backup and restore review: {backup_review['decision']}. {backup_review['reason']} "
                      f"Areas flagged: {', '.join(backup_review['areas']) or 'none'}.")
            if not progress:
                stage = 'local release checks'
                check_changes(deployed)
            run(['git', 'fetch', 'origin'])
            if deployed != deployed_commit():
                raise ValueError('Deployment changed during release preparation. Run preflight again.')
            if progress and git('rev-parse', 'origin/main') != progress.get('merged', progress['base']):
                raise ValueError('The saved main commit is no longer current')
            stage = 'starting deployment notice'
            notice_id = run(['scripts/deployment_notice.sh', 'start'], capture=True)
            milestone('Preparation notice active')
            if not progress:
                stage = 'preparing and publishing reviewed release branch'
                progress = prepare_branch(args, branch, deployed, backup_review, archive, evidence, timings)
        pr, version = progress['pr'], progress['version']
        milestone('Release PR: ' + pr['url'])
        if not progress.get('merged'):
            stage = 'protected PR checks and merge'
            started = time.monotonic()
            merged = wait_for_pr(pr['number'], progress['head'], args.ci_timeout_minutes, timings)
            if timings and not args.resume:
                timings['measured']['PR'] = round(time.monotonic() - started)
            save_progress(progress, merged=merged)
        merged = progress['merged']
        milestone(f'PR #{pr["number"]} merged as {merged[:12]}')
        stage = 'publishing merged main'
        publish_merge(progress)
        stage = 'final-main CI and image qualification'
        ci = find_main_ci(merged)
        if progress.get('ci_run_id', ci['databaseId']) != ci['databaseId']:
            raise ValueError('Final-main CI identity changed. Review the saved release.')
        save_progress(progress, ci_run_id=ci['databaseId'])
        if args.resume:
            retry_interrupted_image(progress, ci)
        qualified = wait_for_main_ci(ci['databaseId'], args.ci_timeout_minutes, timings)
        milestone('Final-main CI and immutable image qualification passed')
        if not progress.get('ci_recorded'):
            release_estimates.record(timings, history, qualified['jobs'])
            save_progress(progress, ci_recorded=True)
        project_cutover(timings, 'publication')
        with tempfile.TemporaryDirectory(prefix='dnr-release-') as directory:
            release_directory = Path(directory)
            stage = 'verifying qualified release artifact'
            run(['gh', 'run', 'download', str(ci['databaseId']), '--name', f'release-{merged}', '--dir', release_directory])
            manifest = release_directory / 'manifest.json'
            run(['python3', 'scripts/release_manifest.py', 'check', manifest, '--commit', merged])
            identity = json.loads(manifest.read_text())
            if str(identity['ci_run_id']) != str(ci['databaseId']) or identity['version'] != version:
                raise ValueError('Qualified artifact does not match the saved release')
            mirrors = release_directory / 'mirrors.json'
            stage = 'publishing release tag and mirrors'
            publish = [] if progress.get('published') else ['--publish']
            run(['python3', 'scripts/mirror_release.py', manifest, *publish, '--output', mirrors])
            mirror_state = json.loads(mirrors.read_text())
            save_progress(progress, published=True)
            stage = 'retaining qualified release' if args.qualify_only else 'verified backup and s1 deployment'
            qualified_directory = finish_qualified_release(release_directory, merged, args.qualify_only)
        receipt = {
            'status': 'qualified' if args.qualify_only else 'success', 'version': version, 'commit': merged,
            'pull_request': pr['url'], 'ci_run_id': ci['databaseId'], 'resumed': args.resume,
            'remotes': mirror_state['remotes'], 'notice_id': notice_id,
            'backup_review': backup_review,
        }
        if qualified_directory:
            receipt['qualified_directory'] = str(qualified_directory)
        receipt_path = write_receipt(receipt)
        completed = True
        save_progress(progress, completed=True)
        milestone(f'{"Release qualified; s1 unchanged" if args.qualify_only else "Deployment verified"}; receipt {receipt_path}')
        print(json.dumps(receipt, indent=2, sort_keys=True))
    except RELEASE_ERRORS as error:
        failure = {'status': 'failed', 'stage': stage, 'error': str(error)}
        if notice_id and not args.qualify_only:
            milestone('Release paused. Previous cut-over and sign-in estimates withdrawn.')
        if progress:
            failure['checkpoint'] = str(checkpoint_path())
            milestone('Check the release receipt before using --resume for this unchanged release.')
        write_receipt(failure)
        raise
    finally:
        # The host command may already have cleared its own notice after a failed pull.
        notice_file = STATE_DIRECTORY / 'notice-id'
        if notice_id and not completed and notice_file.exists() and notice_file.read_text().strip() == notice_id:
            subprocess.run(['scripts/deployment_notice.sh', 'cancel', notice_id], cwd=ROOT)


if __name__ == '__main__':
    try:
        main()
    except RELEASE_ERRORS as error:
        raise SystemExit(str(error))

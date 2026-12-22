#!/usr/bin/env python3
"""Run the authorized protected release and s1 deployment as one bounded process."""

import argparse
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

import release_image_reviews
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


def project_cutover(timings, phase, elapsed=0, guide_seconds=0):
    """Report an advisory forecast only. The host owns the actual save deadline."""
    if not timings:
        return
    # Keep time for publication, host preflight and image pulls after CI.
    publication = 3 * 60
    if phase == 'PR':
        remaining = max(60, timings['pre_merge'] - elapsed) + timings['post_merge']
    elif phase == 'CI':
        remaining = max(publication + 60, timings['post_merge'] - elapsed)
    else:
        remaining = publication
    countdown = max(time.time() + remaining + guide_seconds, earliest_save_window())
    cutover = countdown + SAVE_WINDOW_SECONDS
    maintenance = timings['maintenance']
    override = os.environ.get('DNR_MAINTENANCE_ESTIMATE_MINUTES', '')
    if re.fullmatch('[0-9]{1,3}', override) and 5 <= int(override) <= 240:
        maintenance = int(override) * 60
    milestone(f'Projected save window {release_clock(countdown)}, cut-over {release_clock(cutover)}, '
              f'sign-in {release_clock(cutover + maintenance)}')


def require_tools():
    missing = [name for name in ('git', 'gh', 'ssh', 'scp', 'python3', 'docker') if not shutil.which(name)]
    if missing:
        raise ValueError('Missing release tools: ' + ', '.join(missing))


def validate_checkout():
    branch = git('branch', '--show-current')
    if not branch or branch == 'main':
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


def quick_preflight():
    run(['git', 'diff', '--check'])
    run(['gh', 'auth', 'status'], capture=True)
    run(['php', 'tests/minified_assets_test.php'], capture=True)
    for test in ('ui_label_title_case_test.php', 'label_punctuation_test.php'):
        run(['php', 'tests/' + test])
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


def backup_review_areas(base):
    """Highlight recovery concerns, including new files the runner will stage with git add -A."""
    changed = git('diff', '--name-only', '--no-renames', '-z', base, '--')
    new = git('ls-files', '--others', '--exclude-standard', '-z')
    paths = set(changed.split('\0') + new.split('\0'))
    patterns = {
        'schema, triggers and database permissions': r'^migrations/|\.sql$|^scripts/(migrate|configure_database_privileges)',
        'backup and restore': r'backup|restore|recovery',
        'stored files and encryption': r'persistent_file|file_storage|upload|encryption|two_factor',
        'database runtime and capacity': r'^docker-compose.*\.ya?ml$|^docker/mysql|^Dockerfile$',
    }
    return [area for area, pattern in patterns.items() if any(re.search(pattern, path, re.I) for path in paths)]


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
        if checks and all(check['bucket'] in ('pass', 'skipping') for check in checks):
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
    project_cutover(timings, 'CI')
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
            project_cutover(timings, 'CI', time.monotonic() - started)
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
    if not args.summary.strip() or '\n' in args.summary:
        parser.error('--summary must be one non-empty line')
    # A change in behavior may affect recovery even if no path matches the hints.
    if not args.plan and not args.backup_review:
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


def main(argv=None):
    args = parse_args(argv)
    require_tools()
    branch = validate_checkout()
    run(['python3', 'scripts/ai_help/check_source_hashes.py'], capture=True)
    if args.plan:
        print(json.dumps({
            'branch': branch,
            'bump': args.bump,
            'backup_review_areas_vs_origin_main': backup_review_areas('origin/main'),
            'stages': ['AI Coach source hashes', 'preflight and UI labels', 'deployed inventory advisory check',
                       'database backup and restore review', 'notice', 'prepare',
                       'image reviews', 'guides', 'commit', 'publish branch', 'protected PR checks',
                       'merge', 'publish main', 'final-main CI', 'publish tag',
                       'retain qualified release' if args.qualify_only else 'verified backup and s1 deployment', 'receipt'],
            'polling': 'internal; one progress line every five minutes',
        }, indent=2))
        return

    milestone('AI Coach source hashes match')

    notice_started = False
    completed = False
    receipt = {}
    stage = 'quick deployment preflight'
    try:
        evidence = quick_preflight()
        timings = None if args.qualify_only else evidence.get('timings')
        stage = 'screening deployed image inventories'
        with release_image_reviews.verified_scan(evidence) as archive:
            release_image_reviews.screen_deployed_images(ROOT, evidence, archive)
            milestone('Deployed inventories checked for new advisories')
            stage = 'database backup and restore review'
            decision, reason = args.backup_review
            areas = backup_review_areas(evidence['commit'])
            backup_review = {'decision': decision, 'reason': reason.strip(), 'areas': areas}
            milestone(f'Database backup and restore review: {decision}. {reason.strip()} '
                      f'Areas flagged: {", ".join(areas) or "none"}.')
            stage = 'starting deployment notice'
            notice_id = run(['scripts/deployment_notice.sh', 'start'], capture=True)
            notice_started = True
            milestone('Preparation notice active')
            stage = 'preparing release metadata'
            run(['git', 'fetch', 'origin'])
            if not succeeds(['git', 'merge-base', '--is-ancestor', 'origin/main', 'HEAD']):
                raise ValueError('Update the release branch to include current origin/main')
            deployed = deployed_commit()
            if evidence['commit'] != deployed:
                raise ValueError('Deployment changed during release preparation. Run preflight again.')
            if timings:
                # Budget the native-resolution builds separately from normal CI.
                guide_seconds = (360 * guide_changed_since(deployed)
                                 + 240 * guide_changed_since(deployed, MESSAGE_MONKEY_GUIDE_PATHS))
                project_cutover(timings, 'PR', guide_seconds=guide_seconds)
            prepare_version(args, deployed)
            stage = 'checking image reviews'
            version = (ROOT / 'VERSION').read_text().strip()
            carried = release_image_reviews.prepare(ROOT, evidence, version, archive=archive)
            milestone(f'Image reviews checked. Matched {carried} records against the prior qualified scan.')
        stage = 'verifying release guides'
        verify_guide_if_changed(deployed)
        prepare_message_monkey_guide_if_changed(deployed)
        run(['git', 'diff', '--check'])
        title = f'Release {version}: {args.summary.strip().rstrip(".")}'
        run(['git', 'add', '-A'])
        staged = not succeeds(['git', 'diff', '--cached', '--quiet'])
        if staged:
            run(['git', 'commit', '-m', title])
        head = git('rev-parse', 'HEAD')
        if not succeeds(['git', 'merge-base', '--is-ancestor', 'origin/main', head]):
            raise ValueError('Release branch must contain current origin/main')
        milestone(f'Publishing release branch {branch} at {head[:12]}')
        stage = 'publishing release branch'
        for remote in EXPECTED_REMOTES:
            run(['git', 'push', remote, f'{head}:refs/heads/{branch}'])
        stage = 'protected PR checks and merge'
        pr = open_or_update_pr(branch, title, release_body(version, args.summary.strip(), backup_review))
        milestone('Release PR: ' + pr['url'])
        merged = wait_for_pr(pr['number'], head, args.ci_timeout_minutes, timings)
        milestone(f'PR #{pr["number"]} merged as {merged[:12]}')
        run(['git', 'fetch', 'origin'])
        run(['git', 'switch', 'main'])
        run(['git', 'merge', '--ff-only', 'origin/main'])
        if git('rev-parse', 'HEAD') != merged:
            raise ValueError('Local main does not match the protected merge commit')
        stage = 'publishing merged main'
        for remote in EXPECTED_REMOTES:
            run(['git', 'push', remote, f'{merged}:refs/heads/main'])
        stage = 'final-main CI and image qualification'
        ci = find_main_ci(merged)
        wait_for_main_ci(ci['databaseId'], args.ci_timeout_minutes, timings)
        milestone('Final-main CI and immutable image qualification passed')
        project_cutover(timings, 'publication')
        with tempfile.TemporaryDirectory(prefix='dnr-release-') as directory:
            release_directory = Path(directory)
            run(['gh', 'run', 'download', str(ci['databaseId']), '--name', f'release-{merged}', '--dir', release_directory])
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
            'backup_review': backup_review,
        }
        if qualified_directory:
            receipt['qualified_directory'] = str(qualified_directory)
        receipt_path = write_receipt(receipt)
        completed = True
        milestone(f'{"Release qualified; s1 unchanged" if args.qualify_only else "Deployment verified"}; receipt {receipt_path}')
        print(json.dumps(receipt, indent=2, sort_keys=True))
    except RELEASE_ERRORS as error:
        write_receipt({'status': 'failed', 'stage': stage, 'error': str(error)})
        raise
    finally:
        if notice_started and not completed:
            subprocess.run(['scripts/deployment_notice.sh', 'cancel'], cwd=ROOT)


if __name__ == '__main__':
    try:
        main()
    except RELEASE_ERRORS as error:
        raise SystemExit(str(error))

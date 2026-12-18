#!/usr/bin/env python3
"""Install the verified recovery schedule or add its guarded reboot hook on s1."""
import argparse
import datetime
import os
from pathlib import Path
import subprocess
import sys


RUNNER = Path('/home/dgilmore/.local/lib/moed-recovery/v1/run_nas_recovery.py')
BEGIN = '# BEGIN MOED VERIFIED RECOVERY'
END = '# END MOED VERIFIED RECOVERY'
BACKUP = f'11 */4 * * * /usr/bin/python3 {RUNNER} 2>&1 | /usr/bin/logger -t moed-recovery'
CHECK = (f'*/5 * * * * /usr/bin/python3 {RUNNER} --check >/dev/null 2>&1 || /usr/bin/logger '
         '-p user.err -t moed-recovery "Recovery target missed or latest backup attempt failed; inspect ~/.local/state/moed-backup/status.json"')
REBOOT = f'@reboot /usr/bin/python3 {RUNNER} --retry-after-reboot 2>&1 | /usr/bin/logger -t moed-recovery'
LEGACY = '\n'.join([BEGIN, BACKUP, CHECK, END, ''])
SCHEDULE = '\n'.join([BEGIN, BACKUP, CHECK, REBOOT, END, ''])


def updated_crontab(original, upgrade):
    """Only upgrade the exact known block. Leave all other jobs untouched."""
    if upgrade:
        current = SCHEDULE if SCHEDULE in original else LEGACY
        if original.count(current) != 1 or BEGIN not in original.splitlines():
            raise SystemExit('Expected exactly one unmodified MOED recovery schedule.')
        other = original.replace(current, '')
    else:
        other = original
    if BEGIN in other or END in other or any(
            RUNNER.name in line for line in other.splitlines() if not line.lstrip().startswith('#')):
        raise SystemExit('Conflicting recovery schedule. Inspect it before making changes.')
    if upgrade:
        return original.replace(current, SCHEDULE)
    return original + ('\n' if original and not original.endswith('\n') else '') + SCHEDULE


def read_crontab():
    result = subprocess.run(['crontab', '-l'], capture_output=True, text=True)
    if result.returncode and not (result.returncode == 1 and 'no crontab for' in result.stderr):
        raise SystemExit('Unable to inspect crontab.')
    return result.stdout


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--upgrade', action='store_true', help='Add the reboot hook to the existing managed schedule')
    args = parser.parse_args()
    os.umask(0o077)
    if Path(__file__).resolve().with_name(RUNNER.name) != RUNNER:
        raise SystemExit('Install the reviewed helper bundle in the documented s1 path first.')
    if '--retry-after-reboot' not in subprocess.check_output([sys.executable, str(RUNNER), '--help'], text=True):
        raise SystemExit('Upgrade the recovery runner before installing the reboot hook.')
    subprocess.run([sys.executable, str(RUNNER), '--check'], check=True)
    original = read_crontab()
    updated = updated_crontab(original, args.upgrade)
    if updated == original:
        print('The recovery reboot hook is already installed.')
        return
    state = Path.home() / '.local/state/moed-backup'
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')
    filename = f'crontab-before-reboot-retry-{stamp}.txt' if args.upgrade else 'crontab-before-recovery.txt'
    with (state / filename).open('x') as handle:
        handle.write(original)
    if read_crontab() != original:
        raise SystemExit('Crontab changed during preparation. No schedule installed.')
    subprocess.run(['crontab', '-'], input=updated, text=True, check=True)
    if read_crontab() != updated:
        raise SystemExit('Installed schedule verification failed. Check the saved crontab at ' + str(state / filename))
    print('Installed four-hour recovery, five-minute freshness checks and interrupted backup retry at boot.')
    print('Previous crontab saved at ' + str(state / filename))


if __name__ == '__main__':
    main()

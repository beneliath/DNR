#!/usr/bin/env python3
"""Install the qualified Test Account baseline refresh in s1's existing crontab."""
import datetime
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile

BEGIN='# BEGIN MOED TEST ACCOUNT BASELINE REFRESH'
END='# END MOED TEST ACCOUNT BASELINE REFRESH'
RUNNER=Path('/home/dgilmore/.local/lib/moed-test-account-refresh/v1/test_account_baseline_refresh.py')
STATE=Path('/home/dgilmore/.local/state/moed-test-account-refresh')


def scheduled_crontab(original):
    if BEGIN in original or END in original:
        raise ValueError('A Test Account refresh schedule already exists; inspect it before changing it.')
    block=(BEGIN+'\n'
        '# Daily at 02:00 America/Chicago, using the verified s1 cron daemon timezone.\n'
        '0 2 * * * /usr/bin/python3 '+str(RUNNER)+' --apply >>'+str(STATE/'run.log')+' 2>&1 || '
        '/usr/bin/logger -p user.err -t moed-test-account-refresh "Test Account baseline refresh failed; inspect '+str(STATE/'status.json')+' and run.log"\n'
        +END+'\n')
    return original.rstrip()+'\n\n'+block


def require_managed_schedule():
    """Check the existing job before maintenance. A release never edits crontab."""
    lines=subprocess.check_output(['crontab','-l'],text=True).splitlines()
    expected=next(line for line in scheduled_crontab('').splitlines() if RUNNER.name in line)
    jobs=[line for line in lines if RUNNER.name in line and not line.lstrip().startswith('#')]
    if (lines.count(BEGIN)!=1 or lines.count(END)!=1 or jobs!=[expected]
            or not lines.index(BEGIN)<lines.index(expected)<lines.index(END)):
        raise ValueError('Expected one managed Test Account refresh at 02:00 on the release-linked runner')
    if subprocess.check_output(['timedatectl','show','--value','-p','Timezone'],text=True).strip()!='America/Chicago':
        raise ValueError('Test Account refresh requires America/Chicago on s1')
    subprocess.run(['systemctl','is-active','--quiet','cron'],check=True)


def link_operator(refresh, expected_hash):
    """Publish only the rehearsed files. The entry point resolves its helpers beside the real script."""
    source=refresh.ROOT/'scripts'
    target=RUNNER.parent
    if (refresh.OPS!=source or source.resolve()!=source or target.resolve()!=target
            or any(not (source/name).is_file() or (source/name).is_symlink() for name in refresh.OPERATOR_FILES)
            or refresh.code_hash()!=expected_hash):
        raise ValueError('Test Account operator does not match the qualified release')
    target.mkdir(mode=0o700,parents=True,exist_ok=True)
    if target.stat().st_uid!=os.getuid() or target.stat().st_mode & 0o077:
        raise ValueError('Test Account operator directory must be private')
    with tempfile.TemporaryDirectory(dir=target) as staging:
        for name in sorted(refresh.OPERATOR_FILES,key=lambda entry:entry==RUNNER.name):
            path=target/name
            if path.is_symlink() and path.readlink()==source/name:
                continue
            link=Path(staging)/name
            link.symlink_to(source/name)
            link.replace(path)
    if RUNNER.resolve(strict=True)!=source/RUNNER.name or refresh.code_hash(target)!=expected_hash:
        raise ValueError('Installed Test Account refresh differs from the rehearsal')


def sync_release(root, release, member_backups):
    """Called under deploy.lock after the qualified checkout and member startup."""
    import test_account_baseline_refresh as refresh
    matching=[m['backup'] for m in member_backups if m['account_key']=='test-account']
    if len(matching)!=1 or not matching[0]['restore_verified'] or refresh.ROOT!=root:
        raise ValueError('Missing verified Test Account backup for the deployed release')
    check=matching[0]['restore_qualification']
    result=check['approved_baseline']
    if (check['commit']!=release['commit'] or check['account_key']!='test-account'
            or result['account']!='test-account' or result['application_image']!=release['images']['app']
            or not result['isolated_restore_verified'] or not result['baseline_unchanged']
            or result['live_business_records_changed']):
        raise ValueError('Missing Test Account refresh rehearsal for the deployed release')
    policy_path=refresh.BUNDLE/'refresh-policy.json'
    policy=json.loads(policy_path.read_text())
    if policy['account_key']!='test-account' or Path(policy['baseline_directory'])!=refresh.BASE:
        raise ValueError('Unexpected Test Account baseline policy')
    link_operator(refresh,result['code_sha256'])
    migrations=result['schema_upgrade']['current_migration_count']
    policy['daily_refresh'].update(runner=str(RUNNER),operator_code_sha256=result['code_sha256'],
        operator_source_commit=release['commit'],qualified_release=release['version'],
        operator_source_note='Linked to the deployed MOED release under the shared deployment lock.',
        operator_sample_sha256={n:hashlib.sha256((refresh.OPS/n).read_bytes()).hexdigest() for n in refresh.OPERATOR_FILES},
        last_qualified_at=result['qualified_at'],qualified_migration_count=migrations,
        qualification_source=str(root/'.git/dnr-deploy'/(release['commit']+'.json')))
    policy['schema_compatibility'].update(operator=str(RUNNER),qualified_at=result['qualified_at'],
                                          qualified_migration_count=migrations)
    write_policy(policy_path,policy)
    return dict(runner=str(RUNNER),code_sha256=result['code_sha256'],commit=release['commit'],
                qualified_at=result['qualified_at'])


def write_policy(path,policy):
    with tempfile.NamedTemporaryFile('w',dir=path.parent,delete=False) as temporary:
        json.dump(policy,temporary,indent=2)
        temporary.write('\n')
    os.replace(temporary.name,path)


def main():
    os.umask(0o077)
    import test_account_baseline_refresh as refresh
    if Path(__file__).resolve().parent!=refresh.ROOT/'scripts':
        raise SystemExit('Run the installer from the deployed release.')
    if subprocess.check_output(['timedatectl','show','--value','-p','Timezone'],text=True).strip()!='America/Chicago':
        raise SystemExit('s1 cron must use America/Chicago; no schedule installed.')
    subprocess.run(['systemctl','is-active','--quiet','cron'],check=True)
    # Debian cron uses the system zone. Do not use TZ= as a scheduling override.
    rehearsal=json.loads((STATE/'rehearsal.json').read_text())
    age=datetime.datetime.now(datetime.timezone.utc)-datetime.datetime.fromisoformat(rehearsal['qualified_at'])
    if not (rehearsal['isolated_restore_verified'] and rehearsal['baseline_unchanged']
            and rehearsal['code_sha256']==refresh.code_hash()
            and datetime.timedelta(0)<=age<datetime.timedelta(hours=24)
            and rehearsal['application_image']==refresh.inspect(refresh.WEB)['Image']):
        raise SystemExit('A successful recent rehearsal of this exact runner and live app is required.')
    result=subprocess.run(['crontab','-l'],text=True,capture_output=True)
    if result.returncode not in (0,1):raise SystemExit('Cannot read crontab.')
    original=result.stdout; replacement=scheduled_crontab(original)
    backup=STATE/('crontab-before-'+datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'.txt')
    with backup.open('x') as handle:handle.write(original)
    current=subprocess.run(['crontab','-l'],text=True,capture_output=True)
    if current.returncode!=result.returncode or current.stdout!=original:raise SystemExit('Crontab changed during preparation.')
    link_operator(refresh,rehearsal['code_sha256'])
    subprocess.run(['crontab','-'],input=replacement,text=True,check=True)
    if subprocess.check_output(['crontab','-l'],text=True)!=replacement:raise SystemExit('Installed crontab verification failed.')
    policy_path=refresh.BUNDLE/'refresh-policy.json'
    policy=json.loads(policy_path.read_text())
    policy['daily_refresh']={'schedule':'0 2 * * *','timezone':'America/Chicago','runner':str(RUNNER),
        'source':'approved immutable baseline','window_months_before':3,'window_months_after':9,
        'status_directory':str(STATE),'cron_backup':str(backup)}
    write_policy(policy_path,policy)
    print('Installed daily Test Account baseline refresh at 02:00 America/Chicago; existing cron entries preserved.')


if __name__=='__main__':main()

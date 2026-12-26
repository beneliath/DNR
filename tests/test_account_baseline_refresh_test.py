"""Date boundaries and cron preservation for the recurring baseline restore."""
import datetime
from contextlib import closing
import fcntl
import json
import os
import select
import sqlite3
from pathlib import Path
import subprocess
import sys
import tempfile
import threading
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from zoneinfo import ZoneInfo

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'scripts'))
import test_account_baseline_refresh as refresh_operator
import install_test_account_refresh_schedule as schedule
from test_account_baseline_refresh import wait_for_lock,month_shift,migration_plan,upgrade_staged_schema,check_external_references,message_monkey_settings_import_sql,MESSAGE_MONKEY_TABLES,PRESERVE,CLEAR_TABLES
from install_test_account_refresh_schedule import scheduled_crontab,BEGIN,END


class ReleaseLinkedRefreshTest(unittest.TestCase):
    def test_preflight_rejects_a_missing_duplicate_or_redirected_job(self):
        cron=scheduled_crontab('0 1 * * * other-job\n')
        with patch.object(schedule.subprocess,'check_output',side_effect=[cron,'America/Chicago\n']), \
                patch.object(schedule.subprocess,'run') as service:
            schedule.require_managed_schedule()
            service.assert_called_once_with(['systemctl','is-active','--quiet','cron'],check=True)
        for invalid in ('',cron+cron,cron.replace(str(schedule.RUNNER),'/tmp/old.py'),
                        cron.replace('--apply',''),cron.replace('0 2 *','0 3 *')):
            with self.subTest(invalid=invalid),patch.object(schedule.subprocess,'check_output',return_value=invalid), \
                    self.assertRaisesRegex(ValueError,'managed Test Account'):
                schedule.require_managed_schedule()

    def test_deployment_binds_stale_operator_and_rechecks_the_installed_code(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory).resolve()
            scripts=root/'scripts';scripts.mkdir()
            for name in refresh_operator.OPERATOR_FILES:
                (scripts/name).write_bytes((ROOT/'scripts'/name).read_bytes())
            runner=root/'private'/schedule.RUNNER.name
            runner.parent.mkdir(mode=0o700)
            helper=runner.parent/'test_account_message_monkey_samples.php'
            runner.write_text('old runner');helper.write_text('old signature')
            other=runner.parent/'private-note';other.write_text('keep')
            policy=root/'refresh-policy.json'
            policy.write_text(json.dumps(dict(account_key='test-account',baseline_directory=str(refresh_operator.BASE),
                daily_refresh={'schedule':'0 2 * * *'},schema_compatibility={},preserve='demo restrictions')))
            release=dict(commit='c'*40,version='3.2.18',images={'app':'app@digest'})
            digest=refresh_operator.code_hash(scripts)
            result=dict(account='test-account',code_sha256=digest,isolated_restore_verified=True,
                application_image='app@digest',baseline_unchanged=True,live_business_records_changed=False,
                qualified_at='2026-12-22T15:45:00Z',schema_upgrade={'current_migration_count':163})
            check=dict(account_key='test-account',commit=release['commit'],approved_baseline=result)
            backups=[dict(account_key='test-account',backup=dict(restore_verified=True,restore_qualification=check))]
            with patch.object(schedule,'RUNNER',runner),patch.multiple(refresh_operator,ROOT=root,OPS=scripts,BUNDLE=root):
                for invalid in (dict(isolated_restore_verified=False),dict(application_image='old'),
                                dict(code_sha256='0'*64),dict(live_business_records_changed=True)):
                    with self.subTest(invalid=invalid),patch.dict(result,invalid),self.assertRaises(ValueError):
                        schedule.sync_release(root,release,backups)
                    self.assertEqual(helper.read_text(),'old signature')
                installed=schedule.sync_release(root,release,backups)
                self.assertEqual(installed['code_sha256'],digest)
                self.assertEqual(schedule.sync_release(root,release,backups),installed)
                for name in refresh_operator.OPERATOR_FILES:
                    self.assertEqual((runner.parent/name).resolve(),scripts/name)
                self.assertEqual(other.read_text(),'keep')
                updated=json.loads(policy.read_bytes())
                self.assertEqual(updated['preserve'],'demo restrictions')
                self.assertEqual(updated['daily_refresh']['schedule'],'0 2 * * *')
                self.assertEqual(updated['daily_refresh']['operator_code_sha256'],digest)
                records=root/'.git/dnr-deploy';records.mkdir(parents=True)
                (records/'current.json').write_text(json.dumps(dict(outcome='success',commit=release['commit'],
                    test_account_refresh=installed)))
                with patch.object(refresh_operator.subprocess,'check_output',return_value=release['commit']):
                    refresh_operator.verify_deployed_operator(release['commit'])
                    replacement=scripts/'replacement'
                    replacement.write_text('next release')
                    replacement.replace(scripts/helper.name)
                    self.assertEqual(helper.read_text(),'next release')
                    with self.assertRaisesRegex(RuntimeError,'code differs'):
                        refresh_operator.verify_deployed_operator(release['commit'])
                    with self.assertRaisesRegex(RuntimeError,'commits differ'):
                        refresh_operator.verify_deployed_operator('a'*40)

    def test_cron_waiting_on_deployment_loads_the_new_operator(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory).resolve()
            records=root/'.git/dnr-deploy';records.mkdir(parents=True)
            scripts=root/'scripts';scripts.mkdir()
            operator=scripts/schedule.RUNNER.name
            operator.write_text((ROOT/'scripts'/operator.name).read_text().replace(str(refresh_operator.ROOT),str(root)))
            runner=root/operator.name;runner.symlink_to(operator)
            with (records/'deploy.lock').open('a') as lock:
                fcntl.flock(lock,fcntl.LOCK_EX)
                with subprocess.Popen([sys.executable,'-B',str(runner)],stdout=subprocess.PIPE,
                        stderr=subprocess.STDOUT,text=True,env=dict(os.environ,HOME=str(root))) as job:
                    try:
                        self.assertTrue(select.select([job.stdout],[],[],10)[0])
                        self.assertIn('Deployment lock is busy',job.stdout.readline())
                        operator.write_text('def refresh_locked(args):\n    print("loaded after checkout")\n')
                    finally:
                        fcntl.flock(lock,fcntl.LOCK_UN)
                    output,_=job.communicate(timeout=10)
                    self.assertEqual(job.returncode,0,output)
                    self.assertIn('loaded after checkout',output)


class BaselineRefreshTest(unittest.TestCase):
    def test_media_sample_plan_has_two_pages_per_tab_and_relative_publish_dates(self):
        script=str(ROOT/'scripts/test_account_media_samples.php')
        for date in ('2026-03-09','2026-11-02','2028-02-29'):
            anchor=datetime.date.fromisoformat(date)
            plan=json.loads(subprocess.check_output(['php',script,'--as-of='+date]))
            posts=plan['posts']
            self.assertEqual(len({p['title'] for p in posts}),52)
            for archived,count in [(False,28),(True,24)]:
                group=[p for p in posts if p['archived']==archived]
                self.assertEqual(len(group),count)
                self.assertEqual({p['speaker_id'] for p in group},{22,23,24,25})
                self.assertEqual(len({p['platform'] for p in group}),6)
            days=[(datetime.datetime.fromisoformat(p['published_at']).date()-anchor).days
                  for p in posts if p['published_at']]
            self.assertEqual(len(days),51)
            self.assertEqual(min(days),-72)
            self.assertEqual([d for d in days if d>=0],[2,4,6])
            self.assertTrue(all(p['post_url'].startswith('https://example.org/') for p in posts[:48]))
            self.assertTrue(all(not p['post_url'] and not p['archived'] for p in posts[48:]))
        invalid=subprocess.run(['php',script,'--as-of=2026-02-30'],capture_output=True)
        self.assertNotEqual(invalid.returncode,0)
        blocked=subprocess.run(['php',script,'--apply'],env={'PATH':os.environ['PATH'],
            'DNR_ACCOUNT_KEY':'test-account','DNR_MAIL_TRANSPORT':'log'},capture_output=True,text=True)
        self.assertIn('isolated Test Account staging',blocked.stdout+blocked.stderr)
        self.assertNotEqual(blocked.returncode,0)

    def test_media_validation_rejects_leftover_posts_missing_qr_codes_and_unpublished_visits(self):
        summary=dict(active=28,archived=24,links=416,visit_rows=1152,visits=7000)
        expected=['28\t24\t4\t6\t1\t3\t52','416\t416\t52\t416','1152\t7000\t48\t0']
        anchor=datetime.date(2026,12,16)
        with patch.object(refresh_operator,'query',side_effect=expected):
            refresh_operator.validate_media_samples('stage',anchor,summary)
        for index,bad in enumerate(['29\t24\t4\t6\t1\t3\t52','416\t416\t52\t415','1152\t7000\t48\t1']):
            with patch.object(refresh_operator,'query',side_effect=expected[:index]+[bad]):
                with self.assertRaises(RuntimeError):
                    refresh_operator.validate_media_samples('stage',anchor,summary)

    def test_media_links_check_both_post_and_speaker_on_restore(self):
        self.assertIn('media_posts',refresh_operator.TABLES)
        keys='short_links\tmedia_post_id\tmedia_posts\tid\nshort_links\tspeaker_id\tmedia_posts\tspeaker_id'
        with patch.object(refresh_operator,'query',side_effect=[keys,'1']) as query:
            self.assertEqual(refresh_operator.foreign_key_errors('staged'),[['short_links','media_post_id','media_posts',1]])
        sql=query.call_args.args[1]
        self.assertIn('m.id=l.media_post_id AND m.speaker_id=l.speaker_id',sql)
        self.assertIn('l.media_post_id IS NOT NULL',sql)

    def test_presentation_sample_follows_chicago_summer_and_winter_time(self):
        for anchor,hour in [('2026-03-09',16),('2026-11-02',17),('2027-01-01',17)]:
            day=datetime.date.fromisoformat(anchor)
            date=day-datetime.timedelta(days=1)
            times={897:'09:30',907:'11:00',915:'14:00',923:'09:30',939:'09:30',948:'11:00'}
            records='\n'.join(f'{link}\t{date} {at}:00' for link,at in times.items())
            future=sorted(refresh_operator.PRESENTATION_LOCATIONS.keys()-times.keys())
            records+=''.join(f'\n{link}\t{day+datetime.timedelta(days=i)} 09:30:00' for i,link in enumerate(future))
            with patch.object(refresh_operator,'query',return_value=records):
                starts=refresh_operator.sample_presentation_starts('staged',day)
            with patch.object(refresh_operator,'query',return_value='1'):
                columns,visits=refresh_operator.presentation_visit_rows('stage',starts)
                self.assertIn('visit_minute',columns)
            with patch.object(refresh_operator,'query',return_value='0'):
                columns,hourly=refresh_operator.presentation_visit_rows('stage',starts)
                self.assertNotIn('visit_minute',columns)
            rolled_up={}
            for row in visits:
                key=row[:2]+row[3:-1]
                rolled_up[key]=rolled_up.get(key,0)+row[-1]
            self.assertEqual(rolled_up,{r[:-1]:r[-1] for r in hourly})
            gifts=refresh_operator.presentation_gifts(starts)
            self.assertEqual(len({row[0] for row in gifts}),72)
            self.assertEqual(len({row[:-1] for row in visits}),len(visits))
            def utc(at):
                return datetime.datetime.fromisoformat(at).replace(tzinfo=datetime.timezone.utc)
            for link,start in starts.items():
                start=start.astimezone(datetime.timezone.utc)
                by_minute=[(utc(row[1])+datetime.timedelta(minutes=row[2]),row) for row in visits if row[0]==link]
                def locations(window):
                    end=start+datetime.timedelta(hours=window)
                    return [row for at,row in by_minute if start<=at<end]
                totals=[sum(row[-1] for row in locations(hours)) for hours in range(1,49)]
                self.assertTrue(all(start<=at<start+datetime.timedelta(hours=48) for at,_ in by_minute))
                self.assertEqual(len(set(totals[:6])),6)
                self.assertLess(len(set(totals)),24)  # Quiet hours after the initial response.
                self.assertGreater(totals[1],totals[-1]/2)
                self.assertGreater(totals[-1],totals[11])
                self.assertEqual(len({r[-2] for r in locations(2)}),5)
                host=refresh_operator.PRESENTATION_LOCATIONS[link][1]
                self.assertGreaterEqual(sum(r[-1] for r in locations(2) if r[-2]==host),totals[1]/2)
                self.assertLess(len({r[-2] for r in locations(2)}),len({r[-2] for r in locations(6)}))
                self.assertTrue(all(start<=utc(r[1]) and utc(r[1])+datetime.timedelta(hours=1)<=start+datetime.timedelta(hours=2)
                                    for r in hourly if r[0]==link and utc(r[1])<start+datetime.timedelta(hours=2)))
                self.assertTrue(any(start<=utc(r[1])<start+datetime.timedelta(hours=1) for r in gifts))
                self.assertGreaterEqual(sum(start<=utc(r[1])<start+datetime.timedelta(hours=2) for r in gifts),2)
            savannah=[row for row in visits if row[0]==939 and utc(row[1])<starts[939]+datetime.timedelta(hours=2)]
            self.assertEqual(sum(row[-1] for row in savannah),17)
            self.assertTrue(all(row[-3]=='Georgia' for row in savannah))
            original=[row for row in visits if row[0]==948 and utc(row[1])<starts[948]+datetime.timedelta(hours=2)]
            self.assertEqual(sum(row[-1] for row in original),12)
            self.assertEqual(len({row[-2] for row in original}),5)
            self.assertEqual({row[1] for row in original},{f'{date} {h}:00:00' for h in (hour,hour+1)})
            script=str(ROOT/'scripts/test_account_subsplash_samples.php')
            plan=json.loads(subprocess.check_output(['php',script,'--as-of='+anchor,'--presentation-gifts='+json.dumps(gifts)]))
            base=json.loads(subprocess.check_output(['php',script,'--as-of='+anchor]))
            self.assertEqual(plan['history_donations'],base['history_donations']+72+3*18)
            self.assertEqual(plan['donations'],base['donations']+18)
            self.assertEqual(plan['annual_donations'],4*(37+plan['donations']))
            self.assertEqual(plan['annual_net_cents'],4*(729500+plan['total_cents']))
            with patch.object(refresh_operator,'query',return_value=records.split('\n',1)[1]):
                with self.assertRaisesRegex(RuntimeError,'presentation schedule'):
                    refresh_operator.sample_presentation_starts('staged',day)

    def test_subsplash_chart_rolls_forward_by_chicago_date(self):
        script=str(ROOT/'scripts/test_account_subsplash_samples.php')
        def plan(day):
            return json.loads(subprocess.check_output(['php',script,'--as-of='+day.isoformat()]))

        for date in ['2026-03-08','2026-11-01','2026-12-14','2026-12-23','2026-12-31','2028-02-29']:
            with self.subTest(date=date):
                day=datetime.date.fromisoformat(date)
                current=plan(day)
                following=plan(day+datetime.timedelta(days=1))
                self.assertEqual((current['account'],current['anchor']),('test-account',date))
                self.assertEqual((current['donors'],current['schedules'],current['funds']),(180,18,5))
                self.assertGreater(current['history_donations'],current['donations']*5)
                self.assertGreater(current['history_cents'],current['total_cents'])
                self.assertEqual(set(current['payment_method_cents']),{'card','ach','check','cash','other'})
                self.assertGreater(min(current['payment_method_cents'].values()),0)
                self.assertEqual(sum(current['payment_method_cents'].values()),current['history_cents'])
                self.assertTrue(all(current[key]>0 for key in ['recurring_gifts','split_gifts','fee_cents']))
                self.assertEqual(len(current['bins']),90)
                self.assertEqual(len(current['cents']),90)
                self.assertEqual(sum(current['bins']),current['donations'])
                self.assertEqual(sum(current['cents']),current['total_cents'])
                self.assertEqual(current['annual_donations'],4*(37+sum(current['bins'])))
                self.assertEqual(current['annual_net_cents'],4*(729500+sum(current['cents'])))
                self.assertEqual([n>0 for n in current['bins']],[n>0 for n in current['cents']])
                self.assertTrue(85<=current['active_days']<90)
                self.assertGreaterEqual(current['peak'],25)
                self.assertLessEqual(current['today'],4)
                for key in ['bins','cents']:
                    self.assertEqual(current[key][1:-1],following[key][:-2])
                    self.assertLessEqual(current[key][-1],following[key][-2])
        self.assertEqual(plan(datetime.date(2026,12,23))['today'],0)
        self.assertNotEqual(subprocess.run(['php',script,'--as-of=2028-02-30'],capture_output=True).returncode,0)

    def test_giving_methods_validate_both_columns_and_every_net_amount(self):
        chart={'payment_method_cents':{'card':12000,'cash':5000},'history_cents':17000}
        for replies in [['0'],['2','card\t12000\ncash\t5000','0']]:
            with patch.object(refresh_operator,'query',side_effect=replies):
                refresh_operator.check_giving_payment_methods('staged',chart)
        for replies in [['1'],['2','card\t17000'],['2','card\t12000\ncash\t5000','1']]:
            with patch.object(refresh_operator,'query',side_effect=replies), self.assertRaises(RuntimeError):
                refresh_operator.check_giving_payment_methods('staged',chart)

    def test_giving_periods_use_inclusive_chicago_days(self):
        with patch.object(refresh_operator,'query',return_value='10\t9000\t40\t36000') as query:
            self.assertEqual(refresh_operator.giving_period_totals('staged',datetime.date(2026,12,15)),
                             (10,9000,40,36000))
        sql=query.call_args.args[1]
        for bound in [">='2025-12-16 06:00:00'",">='2026-09-17 05:00:00'","<'2026-12-15 08:00:00'"]:
            self.assertIn(bound,sql)

    def test_api_activity_samples_cover_24_hours_without_live_history(self):
        for local in ['2026-03-08T03:00:00','2026-11-01T02:01:02','2028-02-29T21:32:40']:
            at=datetime.datetime.fromisoformat(local).replace(tzinfo=ZoneInfo('America/Chicago'))
            rows=refresh_operator.subsplash_api_samples(at)
            self.assertEqual(len(rows),284)
            self.assertEqual(len({r[1][:13] for r in rows}),24)
            self.assertEqual(rows[-1][1],at.astimezone(datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S'))
            self.assertTrue(all(r[0]==1 and r[2].startswith('demo-') and r[4]>0 for r in rows))
            self.assertEqual(sum(r[3]!=200 for r in rows),4)
            self.assertEqual(sum(r[3]==429 for r in rows),2)
            self.assertEqual(sum(r[5] for r in rows),4)
            actual='\n'.join('\t'.join(map(str,r)) for r in rows)
            with patch.object(refresh_operator,'query',side_effect=[actual,'0',actual+'\nforeign']):
                self.assertEqual(refresh_operator.validate_subsplash_api_samples('staged',at),len(rows))
                with self.assertRaisesRegex(RuntimeError,'API Activity'):
                    refresh_operator.validate_subsplash_api_samples('staged',at)

    def test_subsplash_configuration_is_preserved_and_runtime_state_is_cleared(self):
        self.assertIn('marketing_subsplash_settings', PRESERVE)
        for table in ['marketing_giving_schedules','marketing_giving_funds']:
            self.assertIn(table,MESSAGE_MONKEY_TABLES)
            self.assertNotIn(table,CLEAR_TABLES)
        for table in ['marketing_subsplash_state','marketing_subsplash_profiles','marketing_subsplash_gifts','marketing_subsplash_requests']:
            self.assertIn(table, CLEAR_TABLES)
            self.assertNotIn(table, PRESERVE)

    def mapped(self,cases):
        result=subprocess.run(['php',str(ROOT/'scripts/test_account_baseline_remap.php'),'--map-json='+json.dumps(cases)],capture_output=True,text=True,check=True)
        return json.loads(result.stdout)

    def test_calendar_window_clamps_month_ends_and_leap_days(self):
        for anchor,start,end in [('2027-05-31','2027-02-28','2028-02-29'),('2028-05-31','2028-02-29','2029-02-28'),('2028-02-29','2027-11-29','2028-11-29')]:
            date=datetime.date.fromisoformat(anchor)
            self.assertEqual(month_shift(date,-3).isoformat(),start)
            self.assertEqual(month_shift(date,9).isoformat(),end)

    def test_monthly_event_endpoints_match_window(self):
        for anchor in ['2026-10-15','2027-01-31','2027-05-31','2028-02-29']:
            cases=[{'event':event,'source':'2026-10-12','anchor':anchor} for event in ['2026-07-12','2027-07-12']]
            date=datetime.date.fromisoformat(anchor)
            self.assertEqual(self.mapped(cases),[month_shift(date,-3).isoformat(),month_shift(date,9).isoformat()])

    def test_history_snapshot_nulls_birthdays_and_times(self):
        value={'expense_date':'2026-10-11','null':None,'time':'09:30:00','birthday':'1980-02-29',
            'context':{'submitted_at':'2026-10-12T15:30:00-05:00','date':'2026-10-13 09:15:00.123456'}}
        result=self.mapped([{'value':value,'source':'2026-10-12','anchor':'2026-10-15'}])[0]
        self.assertEqual(result,{'expense_date':'2026-10-14','null':None,'time':'09:30:00','birthday':'1980-02-29',
            'context':{'submitted_at':'2026-10-15T15:30:00-05:00','date':'2026-10-16 09:15:00.123456'}})

    def test_cron_preserves_existing_jobs_and_rejects_duplicate(self):
        original='MAILTO=operator@example.invalid\n11 */4 * * * existing-backup\n'
        updated=scheduled_crontab(original)
        self.assertTrue(updated.startswith(original))
        self.assertEqual(updated.count('0 2 * * *'),1)
        self.assertIn('--apply',updated)
        for partial in [updated,BEGIN+'\n',END+'\n']:
            with self.assertRaises(ValueError):scheduled_crontab(partial)

    def test_schema_plan_accepts_new_migrations_and_keeps_baseline_checksums(self):
        baseline='20261012_baseline.sql\t'+'a'*64+'\tapplied'
        current=baseline+'\n20261015_mileage.sql\t'+'b'*64+'\tapplied'
        self.assertEqual(migration_plan(baseline,current),{'baseline_migration_count':1,'current_migration_count':2,'added_migrations':['20261015_mileage.sql']})
        self.assertEqual(migration_plan(baseline,baseline)['added_migrations'],[])

    def test_schema_plan_rejects_missing_modified_or_failed_migrations(self):
        baseline='20261012_baseline.sql\t'+'a'*64+'\tapplied'
        for current in ['',baseline.replace('a'*64,'b'*64),baseline.replace('applied','applying'),baseline+'\n20261015_mileage.sql\t'+'b'*64+'\tfailed']:
            with self.assertRaises(RuntimeError):migration_plan(baseline,current)

    def test_missing_email_support_preserves_contacts_and_consent_checks(self):
        self.assertIn('marketing_contacts',MESSAGE_MONKEY_TABLES)
        self.assertIn('marketing_subsplash_profiles',refresh_operator.CLEAR_TABLES)
        ledger='20261226_subsplash_donors_without_email.sql\t'+'a'*64+'\tapplied'
        with patch.object(refresh_operator,'query',return_value='1\t1\taudience_id,email') as query:
            refresh_operator.check_donor_email_schema('fixture','')
            query.assert_not_called()
            refresh_operator.check_donor_email_schema('fixture',ledger)
            for invalid in ['0\t1\taudience_id,email','1\t0\taudience_id,email','1\t1\temail']:
                query.return_value=invalid
                with self.assertRaisesRegex(RuntimeError,'donor email'):
                    refresh_operator.check_donor_email_schema('fixture',ledger)

    def test_message_monkey_read_indexes_preserve_existing_refresh_tables(self):
        indexes=refresh_operator.MESSAGE_MONKEY_READ_INDEXES
        self.assertLessEqual({table for table,name in indexes},set(MESSAGE_MONKEY_TABLES))
        ledger='20261216_optimize_message_monkey_reads.sql\t'+'a'*64+'\tapplied'
        rows='\n'.join('\t'.join([table,name,columns]) for (table,name),columns in indexes.items())
        with patch.object(refresh_operator,'query',return_value=rows) as query:
            refresh_operator.check_message_monkey_read_indexes('fixture','20261216_add_media_posts.sql\t'+'b'*64+'\tapplied')
            query.assert_not_called()
            refresh_operator.check_message_monkey_read_indexes('fixture',ledger)
            for invalid in ['',rows.replace('state,delivery_id','delivery_id,state')]:
                query.return_value=invalid
                with self.assertRaisesRegex(RuntimeError,'MessageMonkey index'):
                    refresh_operator.check_message_monkey_read_indexes('fixture',ledger)

    def test_schema_upgrade_refuses_live_or_networked_databases_before_writing(self):
        for name,network,owner in [('moed-account-test-account-db-1','none','test-account-baseline-refresh'),
                ('dnr-online-restore-nightly-baseline-stage-fixture','bridge','test-account-baseline-refresh'),
                ('dnr-online-restore-nightly-baseline-stage-fixture','none','unrelated')]:
            with patch('test_account_baseline_refresh.inspect',return_value={'HostConfig':{'NetworkMode':network},'Config':{'Labels':{'org.dnr.recovery-owner':owner}}}), patch('test_account_baseline_refresh.subprocess.run') as command:
                with self.assertRaises(RuntimeError):upgrade_staged_schema(name,'','','')
                command.assert_not_called()

    def test_simulated_mail_retirement_refuses_live_or_unowned_databases(self):
        for name,network,owner in [('moed-account-test-account-db-1','none','test-account-baseline-refresh'),
                ('dnr-online-restore-nightly-baseline-stage-fixture','bridge','test-account-baseline-refresh'),
                ('dnr-online-restore-nightly-baseline-stage-fixture','none','unrelated')]:
            with patch.object(refresh_operator,'inspect',return_value={'HostConfig':{'NetworkMode':network},
                    'Config':{'Labels':{'org.dnr.recovery-owner':owner}}}),patch.object(refresh_operator,'execute') as write:
                with self.assertRaisesRegex(RuntimeError,'isolated baseline stage'):
                    refresh_operator.retire_simulated_correspondence_failures(name)
                write.assert_not_called()

    def test_simulated_mail_retirement_requires_test_account_identity(self):
        info={'HostConfig':{'NetworkMode':'none'},'Config':{'Labels':{'org.dnr.recovery-owner':'test-account-baseline-refresh'}}}
        with patch.object(refresh_operator,'inspect',return_value=info),patch.object(refresh_operator,'query',return_value='primary'),\
                patch.object(refresh_operator,'execute') as write:
            with self.assertRaisesRegex(RuntimeError,'Test Account identity'):
                refresh_operator.retire_simulated_correspondence_failures('dnr-online-restore-nightly-baseline-stage-fixture')
            write.assert_not_called()

    def test_simulated_mail_selection_excludes_real_attempts_and_mixed_messages(self):
        with closing(sqlite3.connect(':memory:')) as db:
            db.executescript('''CREATE TABLE engagement_email_messages(id INTEGER,template_label TEXT);
                CREATE TABLE engagement_email_deliveries(id INTEGER,message_id INTEGER,status TEXT,last_error TEXT,
                recipient_email TEXT,payload_ciphertext TEXT,processing_started_at TEXT,delivery_started_at TEXT,
                claim_token TEXT,sent_at TEXT);
                INSERT INTO engagement_email_messages VALUES(12,'Demo correspondence (simulated)');
                INSERT INTO engagement_email_deliveries VALUES(12,12,'failed','Simulated demo failure; no delivery attempted',
                    'fixture@example.invalid',NULL,NULL,NULL,NULL,NULL);''')
            def query(database, sql):
                return '\n'.join('\t'.join(map(str,row)) for row in db.execute(sql.replace('dnr.','main.')))
            with patch.object(refresh_operator,'query',side_effect=query):
                selected=lambda: refresh_operator.simulated_correspondence_failures('fixture')['message_ids']
                self.assertEqual(selected(),[12])
                for field,value in [('status','delivery_uncertain'),('last_error',None),('last_error','SMTP rejected'),
                        ('recipient_email','real@example.org'),('payload_ciphertext','sealed'),
                        ('processing_started_at','2026-11-24'),('delivery_started_at','2026-11-24'),
                        ('claim_token','claim'),('sent_at','2026-11-24')]:
                    db.execute('SAVEPOINT fixture')
                    db.execute('UPDATE engagement_email_deliveries SET '+field+'=?',(value,))
                    self.assertEqual(selected(),[],field)
                    db.execute('ROLLBACK TO fixture');db.execute('RELEASE fixture')
                db.execute("INSERT INTO engagement_email_deliveries(id,message_id,status,recipient_email) VALUES(13,12,'failed','fixture@example.invalid')")
                self.assertEqual(selected(),[],'A sibling with NULL/unknown error must preserve the entire message')
                db.execute('DELETE FROM engagement_email_deliveries WHERE id=13')
                db.execute("UPDATE engagement_email_messages SET template_label='Real correspondence'")
                self.assertEqual(selected(),[])

    def test_simulated_mail_retirement_is_empty_after_removal(self):
        info={'HostConfig':{'NetworkMode':'none'},'Config':{'Labels':{'org.dnr.recovery-owner':'test-account-baseline-refresh'}}}
        with patch.object(refresh_operator,'inspect',return_value=info),\
                patch.object(refresh_operator,'query',side_effect=['test-account','12\t12','']),\
                patch.object(refresh_operator,'execute') as write:
            self.assertEqual(refresh_operator.retire_simulated_correspondence_failures('dnr-online-restore-nightly-baseline-stage-fixture'),
                             {'message_ids':[12],'delivery_ids':[12]})
            self.assertEqual(write.call_count,1)
        with patch.object(refresh_operator,'inspect',return_value=info),\
                patch.object(refresh_operator,'query',side_effect=['test-account','','']),\
                patch.object(refresh_operator,'execute') as write:
            self.assertEqual(refresh_operator.retire_simulated_correspondence_failures('dnr-online-restore-nightly-baseline-stage-fixture'),
                             {'message_ids':[],'delivery_ids':[]})
            write.assert_not_called()

    def test_legacy_speaker_names_keep_automatic_sorting_after_restore(self):
        self.assertIn('speakers', refresh_operator.TABLES)
        with patch('test_account_baseline_refresh.query', side_effect=['1', '0']):
            refresh_operator.check_baseline_speaker_sort_names('isolated-stage')
        with patch('test_account_baseline_refresh.query', return_value='0') as query:
            refresh_operator.check_baseline_speaker_sort_names('pre-migration-stage')
            self.assertEqual(query.call_count, 1)
        with patch('test_account_baseline_refresh.query', side_effect=['1', '1']):
            with self.assertRaisesRegex(RuntimeError, 'automatic surname sorting'):
                refresh_operator.check_baseline_speaker_sort_names('isolated-stage')

    def test_schema_check_allows_physical_order_but_rejects_definition_changes(self):
        columns='contacts\tid\t1\tint\tNO\t<NULL>\tauto_increment\t\ncontacts\tname\t2\tvarchar(255)\tYES\t<NULL>\t\tutf8mb4_0900_ai_ci'
        reordered='contacts\tname\t1\tvarchar(255)\tYES\t<NULL>\t\tutf8mb4_0900_ai_ci\ncontacts\tid\t2\tint\tNO\t<NULL>\tauto_increment'
        expected=refresh_operator.schema_column_definitions(columns)
        self.assertEqual(expected,refresh_operator.schema_column_definitions(reordered))
        for old,new in [('varchar(255)','text'),('YES','NO'),('<NULL>','0'),('utf8mb4_0900_ai_ci','utf8mb4_bin'),('auto_increment',''),('contacts\tname','contacts\tsurname')]:
            self.assertNotEqual(expected,refresh_operator.schema_column_definitions(columns.replace(old,new)))
        self.assertNotEqual(expected,refresh_operator.schema_column_definitions(columns.splitlines()[0]))
        for invalid in ['', 'incomplete', columns+'\n'+columns.splitlines()[0]]:
            with self.assertRaises(RuntimeError):refresh_operator.schema_column_definitions(invalid)

    def test_reviewed_inbox_dependencies_are_accepted(self):
        links='marketing_inbox_inbound_parts\tinbound_email_messages\nmarketing_inbox_route_receipts\tinbound_email_messages'
        with patch('test_account_baseline_refresh.query',side_effect=[links,'1','CASCADE']):
            check_external_references()
        with patch('test_account_baseline_refresh.query',side_effect=[links,'0']):
            check_external_references()
        for rule in ['NO ACTION','']:
            with self.subTest(rule=rule), patch('test_account_baseline_refresh.query',side_effect=[links,'1',rule]):
                with self.assertRaisesRegex(RuntimeError,'attachments must cascade'):
                    check_external_references()

    def test_unknown_business_dependency_still_blocks_refresh(self):
        with patch('test_account_baseline_refresh.query',return_value='future_inbox_records\tinbound_email_messages'):
            with self.assertRaisesRegex(RuntimeError,'future_inbox_records'):check_external_references()

    def test_unknown_reference_to_cleared_inbox_metadata_also_blocks_refresh(self):
        with patch('test_account_baseline_refresh.query',return_value='future_part_metadata\tmarketing_inbox_inbound_parts'):
            with self.assertRaisesRegex(RuntimeError,'future_part_metadata'):check_external_references()

    def test_message_monkey_sample_window_and_validation(self):
        for date,start,end in [('2028-05-31','2028-02-29','2029-02-28'),('2028-02-29','2027-11-29','2028-11-29')]:
            result=subprocess.run(['php',str(ROOT/'scripts/test_account_message_monkey_samples.php'),'--as-of='+date],capture_output=True,text=True,check=True)
            plan=json.loads(result.stdout)
            self.assertEqual(plan['window'],[start,end])
            self.assertEqual((plan['content_images'],plan['brand_logos'],plan['interaction_locations']),(6,2,41))
            self.assertEqual(plan['outgoing_jobs'],0)
        invalid=subprocess.run(['php',str(ROOT/'scripts/test_account_message_monkey_samples.php'),'--as-of=2028-02-30'],capture_output=True)
        self.assertNotEqual(invalid.returncode,0)

    def test_message_monkey_dependencies_are_classified_without_settings_reset(self):
        self.assertIn('marketing_campaign_recipients',MESSAGE_MONKEY_TABLES)
        self.assertIn('marketing_inbox_attachments',MESSAGE_MONKEY_TABLES)
        self.assertIn('marketing_donations',MESSAGE_MONKEY_TABLES)
        for table in ['marketing_jobs','marketing_job_items']:
            self.assertIn(table,MESSAGE_MONKEY_TABLES)
            self.assertNotIn(table,CLEAR_TABLES)
        self.assertIn('marketing_service_mail',CLEAR_TABLES)
        self.assertIn('marketing_inbox_forwards',CLEAR_TABLES)
        self.assertIn('marketing_inbox_reply_tasks',MESSAGE_MONKEY_TABLES)
        self.assertNotIn('marketing_inbox_reply_tasks',CLEAR_TABLES)
        self.assertIn('marketing_notification_dismissals',CLEAR_TABLES)
        self.assertIn('marketing_notification_history',CLEAR_TABLES)
        self.assertIn('marketing_notification_history_state',CLEAR_TABLES)
        self.assertIn('marketing_ses_credentials',PRESERVE)
        self.assertFalse(set(PRESERVE)&set(MESSAGE_MONKEY_TABLES+CLEAR_TABLES))
        links='marketing_inbox_attachments\tmarketing_inbox_messages\nmarketing_message_events\tmarketing_campaign_recipients\nmarketing_donations\tmarketing_contacts'
        with patch('test_account_baseline_refresh.query',return_value=links):check_external_references()
        with patch('test_account_baseline_refresh.query',return_value='future_mail_records\tmarketing_service_mail'):
            with self.assertRaisesRegex(RuntimeError,'future_mail_records'):check_external_references()

    def test_correspondence_examples_use_chicago_dates_without_queuing_mail(self):
        script='test_account_correspondence_samples.php'
        self.assertIn(script,refresh_operator.OPERATOR_FILES)
        command=['php',str(ROOT/'scripts'/script)]
        for date in ['2026-12-31','2028-02-29','2026-03-08','2026-11-01']:
            plan=json.loads(subprocess.check_output(command+['--as-of='+date]))
            tomorrow=datetime.date.fromisoformat(date)+datetime.timedelta(days=1)
            self.assertEqual(plan['reply_tasks'],[date,tomorrow.isoformat()])
            self.assertEqual((plan['thank_you_emails'],plan['recipients'],plan['donor_replies']),(8,7,3))
            self.assertEqual((plan['mailing_areas'],plan['notes'],plan['review'],plan['outgoing_jobs']),(16,5,2,0))
        self.assertNotEqual(subprocess.run(command+['--as-of=2027-02-29'],capture_output=True).returncode,0)

    def test_correspondence_validation_rejects_stale_links_and_missing_samples(self):
        rows=['11\t7\t8\t3\t7','Finley\tnormal\t2027-01-01\nJamie\thigh\t2026-12-31','2\t1','16']
        anchor=datetime.date(2026,12,31)
        with patch.object(refresh_operator,'query',side_effect=rows):
            refresh_operator.check_correspondence_samples('isolated',anchor)
        for n in range(len(rows)):
            with self.subTest(query=n),patch.object(refresh_operator,'query',side_effect=rows[:n]+['0']),self.assertRaises(RuntimeError):
                refresh_operator.check_correspondence_samples('isolated',anchor)

    def test_workflow_plan_has_stable_ledger_and_rejects_invalid_dates(self):
        for date in ['2026-12-04','2028-02-29','2028-05-31','2026-03-09','2026-11-02','2027-01-01']:
            result=subprocess.run(['php',str(ROOT/'scripts/test_account_workflow_scenarios.php'),'--as-of='+date],capture_output=True,text=True,check=True)
            plan=json.loads(result.stdout)
            self.assertEqual(plan['anchor'],date)
            self.assertEqual((plan['donations'],plan['giving_total_cents']),(37,729500))
            self.assertEqual((plan['giving_segments'],plan['imports'],plan['linked_moed_contacts']),(11,2,7))
            self.assertEqual(plan['outgoing_jobs'],0)
            start=datetime.datetime.fromisoformat(date).replace(tzinfo=ZoneInfo('America/Chicago')).astimezone(datetime.timezone.utc)
            completed=datetime.datetime.fromisoformat(plan['completed_import_at']).replace(tzinfo=datetime.timezone.utc)
            draft=datetime.datetime.fromisoformat(plan['draft_import_at']).replace(tzinfo=datetime.timezone.utc)
            self.assertGreater(start-completed,datetime.timedelta(hours=24),'Historical row errors must never enter the recent-error window, even at midnight after DST changes')
            self.assertLess(start-draft,datetime.timedelta(hours=24),'The editable draft remains recent')
        result=subprocess.run(['php',str(ROOT/'scripts/test_account_workflow_scenarios.php'),'--as-of=2028-02-30'],capture_output=True)
        self.assertNotEqual(result.returncode,0)

    def test_campaign_reviews_do_not_survive_baseline_replacement(self):
        for answers in [['0'], ['3', '0']]:
            with patch('test_account_baseline_refresh.query',side_effect=answers):
                refresh_operator.check_campaign_uncertainty_reviews('isolated-stage')
        for answers in [['2'], ['3', '1']]:
            with patch('test_account_baseline_refresh.query',side_effect=answers), self.assertRaises(RuntimeError):
                refresh_operator.check_campaign_uncertainty_reviews('isolated-stage')

    def test_task_notification_reviews_are_cleared_with_outbound_work(self):
        for answers in [['0', '0'], ['5', '0']]:
            with patch('test_account_baseline_refresh.query', side_effect=answers):
                refresh_operator.check_task_notification_reconciliation('isolated-stage')
        for answers in [['4'], ['5', '1'], ['0', '1']]:
            with patch('test_account_baseline_refresh.query', side_effect=answers), self.assertRaises(RuntimeError):
                refresh_operator.check_task_notification_reconciliation('isolated-stage')

    def test_report_and_logo_transfer_decodes_json_without_replacing_other_settings(self):
        with patch('test_account_baseline_refresh.query',return_value='5B5D\t226C6F676F22\t22616C7422'):
            sql=message_monkey_settings_import_sql('stage')
            for encoded in [b'5B5D',b'226C6F676F22',b'22616C7422']:
                self.assertIn(b'CAST(CONVERT(0x'+encoded+b' USING utf8mb4) AS JSON)',sql)
            self.assertIn(b"'$.brand.logo'",sql)
            self.assertIn(b"'$.brand.secondary_logo'",sql)
        for invalid in ['NULL','',"5B5D; DELETE FROM users\t226C6F676F22\t22616C7422",'5B5D\t123\t22616C7422']:
            with patch('test_account_baseline_refresh.query',return_value=invalid):
                with self.assertRaises(RuntimeError):message_monkey_settings_import_sql('stage')


class ScanWorkerStartupTest(unittest.TestCase):
    def test_scanner_must_be_healthy_before_worker_start(self):
        events=[]
        def run(args, **kwargs):
            self.assertTrue(kwargs['check'])
            self.assertEqual(args[:9], ['compose','up','-d','--no-build','--no-deps',
                                         '--no-recreate','--wait','--wait-timeout','600'])
            events.append(args[9:])
        def inspect(container):
            self.assertEqual(container, 'moed-account-test-account-document-scanner-1')
            events.append('scanner ready')
            return {'State': {'Running':True, 'Health':{'Status':'healthy'}}}
        with patch.object(refresh_operator.subprocess, 'run', side_effect=run), \
             patch.object(refresh_operator, 'inspect', side_effect=inspect):
            refresh_operator.resume_services(['compose'], ['document-scans','backup','document-scanner'])
            self.assertEqual(events, [['backup','document-scanner'],'scanner ready',['document-scans']])
            events.clear()
            refresh_operator.resume_services(['compose'], ['backup','ingress'])
            self.assertEqual(events, [['backup','ingress']])

    def test_timeout_or_missing_scanner_health_never_starts_worker(self):
        for status in ('starting', 'unhealthy', None, 'timeout'):
            state={'Running':True}
            if status:
                state['Health']={'Status':status}
            error=subprocess.CalledProcessError(1,'compose') if status=='timeout' else None
            with self.subTest(status=status), patch.object(refresh_operator.subprocess,'run',side_effect=error) as run, \
                 patch.object(refresh_operator,'inspect',return_value={'State':state}), \
                 self.assertRaises((RuntimeError,subprocess.CalledProcessError)):
                refresh_operator.resume_services(['compose'],['document-scanner','document-scans'])
            self.assertEqual(run.call_count,1)
            self.assertNotIn('document-scans',run.call_args.args[0])


class RefreshLockTest(unittest.TestCase):
    def test_waits_for_a_real_overlap_lock_and_retains_exclusion(self):
        with tempfile.TemporaryDirectory() as directory:
            path=Path(directory)/'run.lock'
            with path.open('a') as holder,path.open('a') as waiter:
                fcntl.flock(holder,fcntl.LOCK_EX|fcntl.LOCK_NB)
                release=threading.Timer(.05,lambda:fcntl.flock(holder,fcntl.LOCK_UN))
                release.start()
                try:
                    wait_for_lock(waiter,'Fixture overlap lock',timeout=5,poll_interval=.01)
                    with path.open('a') as probe:
                        with self.assertRaises(BlockingIOError):fcntl.flock(probe,fcntl.LOCK_EX|fcntl.LOCK_NB)
                finally:
                    release.join()

    def test_overlap_timeout_replaces_stale_success_without_running_refresh(self):
        with tempfile.TemporaryDirectory() as directory:
            state=Path(directory)
            (state/'status.json').write_text(json.dumps({'ok':True,'completed_at':'2026-10-26T22:04:47+00:00'}))
            with (state/'run.lock').open('a') as holder:
                fcntl.flock(holder,fcntl.LOCK_EX|fcntl.LOCK_NB)
                with patch.object(refresh_operator,'STATE',state),patch.object(refresh_operator,'LOCK_WAIT_SECONDS',0),patch.object(refresh_operator,'refresh') as refresh,patch.object(refresh_operator.signal,'signal'):
                    with self.assertRaisesRegex(RuntimeError,'Refresh overlap lock remained busy'):
                        refresh_operator.main(['--apply'])
                    refresh.assert_not_called()
            status=json.loads((state/'status.json').read_text())
            self.assertFalse(status['ok'])
            self.assertIn('failed_at',status)
            self.assertIn('no data replaced',status['error'])
            self.assertNotIn('completed_at',status)

    def test_live_refresh_holds_overlap_lock_until_completion(self):
        with tempfile.TemporaryDirectory() as directory:
            state=Path(directory)
            def refresh(args):
                self.assertTrue(args.apply)
                with (state/'run.lock').open('a') as probe:
                    with self.assertRaises(BlockingIOError):fcntl.flock(probe,fcntl.LOCK_EX|fcntl.LOCK_NB)
            with patch.object(refresh_operator,'STATE',state),patch.object(refresh_operator,'refresh',side_effect=refresh),patch.object(refresh_operator.signal,'signal'):
                refresh_operator.main(['--apply'])
            self.assertTrue(json.loads((state/'status.json').read_text())['ok'])
            with (state/'run.lock').open('a') as probe:fcntl.flock(probe,fcntl.LOCK_EX|fcntl.LOCK_NB)

    def test_rehearsal_preserves_live_status(self):
        with tempfile.TemporaryDirectory() as directory:
            state=Path(directory);status='{"ok":true,"completed_at":"previous-live-refresh"}'
            (state/'status.json').write_text(status)
            with patch.object(refresh_operator,'STATE',state),patch.object(refresh_operator,'refresh'),patch.object(refresh_operator.signal,'signal'):
                refresh_operator.main([])
            self.assertEqual((state/'status.json').read_text(),status)

    def test_failure_after_acquiring_lock_is_recorded(self):
        with tempfile.TemporaryDirectory() as directory:
            state=Path(directory)
            with patch.object(refresh_operator,'STATE',state),patch.object(refresh_operator,'refresh',side_effect=RuntimeError('Fixture validation failure')),patch.object(refresh_operator.signal,'signal'):
                with self.assertRaisesRegex(RuntimeError,'Fixture validation failure'):refresh_operator.main(['--apply'])
            status=json.loads((state/'status.json').read_text())
            self.assertFalse(status['ok'])
            self.assertEqual(status['error'],'Fixture validation failure')

    def test_deployment_metadata_is_read_after_waiting_for_lock(self):
        class StopAfterMetadata(Exception):pass
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);(root/'.git/dnr-deploy').mkdir(parents=True)
            account=root/'var/accounts/test-account';account.mkdir(parents=True)
            def finish_deployment(lock):
                (account/'deployment.json').write_text(json.dumps({'account_key':'test-account','project':'moed-account-test-account','mode':'production'}))
            with patch.object(refresh_operator,'ROOT',root),patch.object(refresh_operator,'deployment_lock',side_effect=finish_deployment) as lock,patch.object(refresh_operator,'query',side_effect=StopAfterMetadata):
                with self.assertRaises(StopAfterMetadata):refresh_operator.refresh(SimpleNamespace(apply=False,as_of=None))
                lock.assert_called_once()


if __name__=='__main__':unittest.main()

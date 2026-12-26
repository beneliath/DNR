#!/usr/bin/env python3
"""Restore the immutable Test Account baseline; default to an isolated rehearsal."""
import argparse,calendar,datetime,fcntl,hashlib,json,os,re,shutil,signal,subprocess,sys,tarfile,tempfile,time
from contextlib import contextmanager
from pathlib import Path
from zoneinfo import ZoneInfo
ROOT=Path('/home/dgilmore/moed');sys.path.insert(0,str(ROOT/'scripts'))
# The CLI may start while git is switching releases. Load the operator and its
# application dependencies only after the CLI holds both locks.
if __name__!='__main__':
 from deployment_backup import query,root_command,crypto_command,sha,migrate_isolated_restore,stop_process
 from online_recovery_backup import create_online_backup,restored_database,upload_volume
 from account_production import saved_compose,saved_active_services,clean_environment
KEY='test-account';PROJECT='moed-account-test-account';WEB=PROJECT+'-web-1';DB=PROJECT+'-db-1'
PRIMARY_WEB='moed-web-1'
BASE=ROOT/'var/backups/test-account-demo-baseline/20261013T002933Z-9522b69c'
BUNDLE=ROOT/'var/demo/test-account';OPS=Path(__file__).resolve().parent
TABLES='''organizations contacts contact_organizations speakers engagements engagement_contacts engagement_contact_history
engagement_map_pins engagement_map_geocodes engagement_map_geocode_queue follow_up_tasks booking_inquiries
booking_inquiry_stage_history booking_inquiry_chron_entries engagement_chron_entries organization_chron_entries contact_chron_entries
engagement_email_messages engagement_email_deliveries inbound_email_messages inbound_email_import_receipts
media_posts short_links short_link_stats short_link_stats_archive short_link_qr_images presentations presentation_notes presentation_slidedecks
engagement_financial_reports engagement_financial_drafts engagement_financial_revisions
reimbursement_setup reimbursement_cost_centers reimbursement_expenses reimbursement_requests reimbursement_request_items
reimbursement_receipts reimbursement_events reimbursement_submissions standard_event_tasks'''.split()
# Reset only reviewed MessageMonkey business data; preserve delivery/identity secrets.
# subscription-notice uses the already-cleared marketing_service_mail table;
# no notices, consent challenges or outbound work may replay after a restore.
# Campaign uncertainty review fields travel with their recipient rows; there is
# no separate review table/FK to clear. Regenerated baseline samples must not
# inherit any review attribution from the replaced tester records.
MESSAGE_MONKEY_TABLES="""marketing_contacts marketing_tags marketing_contact_tags marketing_segments
marketing_contact_events marketing_fields marketing_group_categories marketing_group_options marketing_contact_groups
marketing_notes marketing_donations marketing_giving_funds marketing_giving_schedules marketing_jobs marketing_job_items marketing_campaign_folders marketing_campaigns marketing_campaign_deliveries marketing_campaign_recipients
marketing_message_events marketing_email_templates marketing_design_revisions marketing_design_comments marketing_design_library
marketing_campaign_plans marketing_campaign_touchpoints marketing_campaign_publications
marketing_collection_resources marketing_collection_revisions marketing_collection_responses marketing_collection_visits
marketing_flows marketing_flow_revisions marketing_flow_runs marketing_flow_steps
marketing_inbox_threads marketing_inbox_messages marketing_inbox_drafts marketing_inbox_attachments
marketing_inbox_labels marketing_inbox_thread_labels marketing_inbox_templates marketing_inbox_read_state
marketing_inbox_reply_tasks""".split()
TABLES += MESSAGE_MONKEY_TABLES
# Users include the selected display timezone; baseline restores preserve it.
PRESERVE=['users','account_profile','calendar_subscriptions','marketing_audiences',
 'marketing_ses_settings','marketing_ses_credentials','marketing_delivery_policy','marketing_subsplash_settings',
 'marketing_sending_domains','marketing_sending_addresses','marketing_inbox_settings','marketing_inbox_user_settings']
# Operational rows can refer to discarded tester data. Clear, never restore/replay.
CLEAR_TABLES='''document_scan_jobs reimbursement_email_deliveries
mattermost_post_reaction_notifications mattermost_reply_notifications
record_creation_operations record_merge_journal notes_cache_purge_queue
inbound_email_quarantine inbound_mail_reconciliation notification_outbox'''.split()
# Task notification reconciliation lives on these cleared operational rows. Actor
# attribution is a snapshot (no new FK); never restore reviews or pending digests.
# Both submission and void notices use reimbursement_email_deliveries and are
# cleared before business replacement. New compact/void snapshots are columns of
# reimbursement_submissions; no new external dependencies or actor FKs exist.
CLEAR_TABLES += ['marketing_ses_alert_outbox']
# Preserve encrypted Subsplash configuration; discard donor links, downloads and
# sync checkpoints. Discard all request history before inserting only the
# generated API Activity examples. Published payment methods travel with
# marketing_donations. Their staging copies are cleared with the gifts.
CLEAR_TABLES += ['marketing_subsplash_state','marketing_subsplash_profiles','marketing_subsplash_gifts','marketing_subsplash_requests']
# Bulk replacement disables foreign key checks, so clear these explicitly even
# though individual source deletions cascade to their attachment parts and receipts.
INBOUND_SOURCE_METADATA = ['marketing_inbox_inbound_parts','marketing_inbox_route_receipts']
CLEAR_TABLES += INBOUND_SOURCE_METADATA
# Forward recipients link discarded messages to their operational mail receipts.
CLEAR_TABLES += ['marketing_inbox_forwards']
# Reply links are replaced with their staged messages and tasks. The two new
# assignments have no delivery records, notification payloads or recipients.
# Dismissals refer to discarded notification identities; never carry them into
# the refreshed examples, where numeric record IDs may be reused.
CLEAR_TABLES += ['marketing_notification_dismissals','marketing_notification_history','marketing_notification_history_state']
# Jobs are regenerated business records: exactly one completed giving import and
# one draft. All tester jobs are replaced; queued/processing jobs remain forbidden.
CLEAR_TABLES += """marketing_deleted_emails marketing_email_optouts
marketing_service_mail marketing_consent_challenges marketing_collection_limits marketing_delivery_setup_jobs
marketing_inbox_notifications marketing_inbox_delivery_events marketing_inbox_preferences marketing_inbox_optout_tokens
marketing_inbox_presence marketing_inbox_routes marketing_ses_inbox marketing_ses_notifications
marketing_audience_notification_state""".split()
STATE=Path.home()/'.local/state/moed-test-account-refresh'
LOCK_WAIT_SECONDS=30*60
OPERATOR_FILES=(
 'test_account_baseline_refresh.py','test_account_baseline_remap.php','test_account_set_owner.php',
 'test_account_task_samples.php','test_account_source_fingerprint.php','test_account_message_monkey_samples.php',
 'test_account_workflow_scenarios.php','test_account_subsplash_samples.php','test_account_correspondence_samples.php',
 'test_account_media_samples.php',
 'install_test_account_refresh_schedule.py',
)

def require(condition,message):
 if not condition:raise RuntimeError(message)

def month_shift(anchor,months):
 index=anchor.year*12+anchor.month-1+months
 year,month=divmod(index,12);month+=1
 return datetime.date(year,month,min(anchor.day,calendar.monthrange(year,month)[1]))

def code_hash(directory=None):
 directory=OPS if directory is None else directory
 digest=hashlib.sha256()
 for name in OPERATOR_FILES:
  digest.update(name.encode());digest.update((directory/name).read_bytes())
 return digest.hexdigest()

def save_state(name,value):
 STATE.mkdir(mode=0o700,parents=True,exist_ok=True)
 temporary=STATE/(name+'.tmp')
 temporary.write_text(json.dumps(value,indent=2)+'\n');temporary.replace(STATE/name)

def live_php(source):
 result=subprocess.run(['docker','exec','-i',WEB,'php','/dev/stdin'],input=source,text=True,capture_output=True)
 require(result.returncode==0,(result.stdout+result.stderr)[-2000:])
 return json.loads(result.stdout)

POLICY_CHECK='''<?php require '/var/www/html/bootstrap.php'; require_once '/var/www/html/dashboard_helpers.php';
$result=[]; foreach(['TestAdmin'=>'admin','TestEditor'=>'editor','TestReviewer'=>'reviewer'] as $name=>$role){
 $u=$conn->execute_query('SELECT * FROM users WHERE username=?',[$name])->fetch_assoc();
 if(!$u || $u['role']!==$role || !demoPasswordOnlyAuthenticationAllowed($u)) throw new RuntimeException('Demo identity/pin changed');
 $result[$name]=['role'=>$role,'password_only_allowed'=>true];
}
if(accountSecurityAccessAllowed() || accountMattermostAccessAllowed()) throw new RuntimeException('Demo restrictions changed');
echo json_encode(['demo_logins'=>$result,'account_security_forbidden'=>true,'mattermost_forbidden'=>true]);'''

def service_health(services):
 for service in services:
  state=inspect(PROJECT+'-'+service+'-1')['State']
  require(state['Running'] and state.get('Health',{}).get('Status','healthy')=='healthy','Unhealthy Test Account service: '+service)

def resume_services(dc,paused):
 # --no-deps bypasses Compose's dependency handling. The worker probes
 # ClamAV immediately, so allow the scanner to load its signatures first.
 def start(batch):
  if batch:
   subprocess.run(dc+['up','-d','--no-build','--no-deps','--no-recreate','--wait','--wait-timeout','600',*batch],
                  check=True,stdout=subprocess.DEVNULL,env=clean_environment())
 worker='document-scans'
 if worker not in paused:
  start(paused)
  return
 require('document-scanner' in paused,'Missing document scanner in saved Test Account services')
 start([s for s in paused if s!=worker])
 scanner=inspect(PROJECT+'-document-scanner-1')['State']
 require(scanner['Running'] and scanner.get('Health',{}).get('Status')=='healthy',
         'Test Account document scanner is not ready')
 start([worker])

def check_external_references(db=DB):
 links=query(db,"SELECT TABLE_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA='dnr' AND REFERENCED_TABLE_NAME IS NOT NULL")
 reset_tables=set(TABLES+CLEAR_TABLES)
 unexpected=[line for line in links.splitlines() if line.split('\t')[1] in reset_tables and line.split('\t')[0] not in reset_tables]
 require(not unexpected,'Review new business references before refresh: '+str(unexpected))
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261110_cascade_inbound_attachment_parts.sql' AND state='applied'")=='1':
  rule=query(db,"""SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA='dnr' AND TABLE_NAME='marketing_inbox_inbound_parts'
     AND REFERENCED_TABLE_NAME='inbound_email_messages'""")
  require(rule=='CASCADE','Stored inbound attachments must cascade when their source email is deleted')

MIGRATIONS_SQL='SELECT migration_name,checksum,state FROM dnr.schema_migrations ORDER BY migration_name'
# These secondary indexes travel with the three existing MessageMonkey tables.
# The refresh still imports their rows by column name and has no new dependents.
MESSAGE_MONKEY_READ_INDEXES={
 ('marketing_message_events','idx_marketing_message_event_type'):'audience_id,event_type',
 ('marketing_contact_events','idx_marketing_contact_event_time'):'event_type,created_at,contact_id',
 ('marketing_campaign_recipients','idx_marketing_recipient_accepted'):'audience_id,state,delivery_id,accepted_at,contact_id',
}

def check_donor_email_schema(db,ledger):
 # No new tables or dependencies. Profiles are still cleared before restoring contacts.
 if not any(line.startswith('20261226_subsplash_donors_without_email.sql\t') for line in ledger.splitlines()):return
 result=query(db,"""SELECT
  EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='dnr' AND TABLE_NAME='marketing_contacts'
    AND COLUMN_NAME='email' AND IS_NULLABLE='YES'),
  EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='dnr' AND TABLE_NAME='marketing_contacts'
    AND CONSTRAINT_NAME='chk_marketing_contact_email_status' AND CONSTRAINT_TYPE='CHECK' AND ENFORCED='YES'),
  (SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA='dnr' AND TABLE_NAME='marketing_contacts' AND INDEX_NAME='uq_marketing_person_email' AND NON_UNIQUE=0)""")
 require(result=='1\t1\taudience_id,email','Missing donor email or subscription safeguards')

def check_message_monkey_read_indexes(db,ledger):
 if not any(line.startswith('20261216_optimize_message_monkey_reads.sql\t') for line in ledger.splitlines()):return
 rows=query(db,"""SELECT TABLE_NAME,INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
  FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='dnr' AND NON_UNIQUE=1 AND IS_VISIBLE='YES'
  AND TABLE_NAME IN ('marketing_message_events','marketing_contact_events','marketing_campaign_recipients')
  GROUP BY TABLE_NAME,INDEX_NAME""")
 indexes={(table,name):columns for table,name,columns in (line.split('\t') for line in rows.splitlines())}
 for key,columns in MESSAGE_MONKEY_READ_INDEXES.items():
  require(indexes.get(key)==columns,'Missing or changed MessageMonkey index: '+key[1])

SCHEMA_COLUMNS_SQL="""SELECT TABLE_NAME,COLUMN_NAME,ORDINAL_POSITION,COLUMN_TYPE,IS_NULLABLE,
 COALESCE(COLUMN_DEFAULT,'<NULL>'),EXTRA,COALESCE(COLLATION_NAME,'')
 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='dnr' ORDER BY TABLE_NAME,ORDINAL_POSITION"""

def schema_column_definitions(columns):
 # Full-row imports use --complete-insert (explicit column names), so physical
 # order is immaterial. The approved snapshot predates a contact-column reorder.
 # Keep every other property in the comparison, including defaults/collation.
 definitions={}
 for row in columns.splitlines():
  fields=row.split('\t')
  require(6<=len(fields)<=8 and fields[2].isdigit(),'Invalid schema column metadata')
  fields += ['']*(8-len(fields)) # query() strips empty fields at the very end.
  key=tuple(fields[:2])
  require(key not in definitions,'Duplicate schema column metadata')
  definitions[key]=tuple(fields[3:])
 require(bool(definitions),'Schema column metadata is empty')
 return definitions

def migration_plan(baseline_ledger,current_ledger):
 def parse(ledger):
  result={}
  for line in ledger.splitlines():
   fields=line.split('\t')
   require(len(fields)==3,'Invalid migration ledger row')
   name,checksum,state=fields
   require(name not in result and re.fullmatch(r'[A-Za-z0-9_.-]+\.sql',name) and re.fullmatch(r'[a-f0-9]{64}',checksum),'Invalid migration ledger identity')
   require(state=='applied','Review incomplete migration before refresh: '+name)
   result[name]=checksum
  require(bool(result),'Migration ledger is empty')
  return result
 baseline=parse(baseline_ledger);current=parse(current_ledger)
 require(all(current.get(name)==checksum for name,checksum in baseline.items()),'Applied baseline migration changed or is missing from current schema')
 return {'baseline_migration_count':len(baseline),'current_migration_count':len(current),
         'added_migrations':sorted(set(current)-set(baseline))}

def upgrade_staged_schema(staged,current_ledger,current_columns,baseline_ledger,migration_sources=None):
 # The production DB is never eligible for this migration command. The restore
 # helper creates this labeled container with no network and an ephemeral DB.
 info=inspect(staged)
 require(staged.startswith('dnr-online-restore-nightly-baseline-stage-')
         and info['HostConfig']['NetworkMode']=='none'
         and info['Config']['Labels'].get('org.dnr.recovery-owner')=='test-account-baseline-refresh',
         'Schema upgrades require the owned network-isolated disposable restore')
 require(query(staged,MIGRATIONS_SQL)==baseline_ledger,'Restored migration ledger differs from approved baseline')
 plan=migration_plan(baseline_ledger,current_ledger)
 if plan['added_migrations']:
  if migration_sources is None:
   # Nightly refresh uses the currently deployed member’s frozen migration inputs.
   targets=['/opt/dnr/migrations','/opt/dnr/bin/migrate']
   mounts={m['Destination']:Path(m['Source']).resolve() for m in inspect(DB)['Mounts']
           if m['Type']=='bind' and not m.get('RW',True) and m['Destination'] in targets}
   frozen=(ROOT/'var/accounts'/KEY/'runtime-config').resolve()
   require(all(t in mounts and mounts[t].is_relative_to(frozen) for t in targets),'Current Test Account qualified migration binds are unavailable')
   migration_sources=(mounts[targets[0]],mounts[targets[1]])
  migrate_isolated_restore(staged,*migration_sources)
 require(query(staged,MIGRATIONS_SQL)==current_ledger,'Migrated baseline ledger does not match the current Test Account schema')
 require(schema_column_definitions(query(staged,SCHEMA_COLUMNS_SQL))==schema_column_definitions(current_columns),
         'Migrated baseline columns do not match the current Test Account schema')
 return dict(plan,isolated=True,migration_ledger_verified=True,schema_columns_verified=True)

def wait_for_lock(lock,label,timeout=None,poll_interval=2):
 timeout=LOCK_WAIT_SECONDS if timeout is None else timeout
 deadline=time.monotonic()+timeout;waiting=False
 while True:
  try:
   fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
   if waiting:print(label+' acquired; continuing refresh.',flush=True)
   return
  except BlockingIOError:
   remaining=deadline-time.monotonic()
   if remaining<=0:raise RuntimeError(label+' remained busy for '+str(timeout)+' seconds; no data replaced')
   if not waiting:
    print(label+' is busy; waiting up to '+str(timeout)+' seconds before giving up.',flush=True)
    waiting=True
   time.sleep(min(poll_interval,remaining))

def deployment_lock(lock):
 wait_for_lock(lock,'Deployment lock')

def date_relationships(db):
 return [query(db,sql) for sql in [
  'SELECT id,DATEDIFF(event_end_date,event_start_date) FROM dnr.engagements ORDER BY id',
  'SELECT p.id,DATEDIFF(p.presentation_date,e.event_start_date) FROM dnr.presentations p JOIN dnr.engagements e ON e.id=p.engagement_id ORDER BY p.id',
  'SELECT t.id,DATEDIFF(t.due_date,e.event_start_date) FROM dnr.follow_up_tasks t JOIN dnr.engagements e ON e.id=t.engagement_id WHERE t.inquiry_id IS NULL ORDER BY t.id',
  'SELECT i.id,DATEDIFF(i.preferred_start_date,e.event_start_date) FROM dnr.booking_inquiries i JOIN dnr.engagements e ON e.id=i.converted_engagement_id ORDER BY i.id',
  'SELECT id,DATEDIFF(preferred_end_date,preferred_start_date),DATEDIFF(alternate_start_date,preferred_start_date),DATEDIFF(alternate_end_date,preferred_start_date) FROM dnr.booking_inquiries ORDER BY id',
  'SELECT id,DATEDIFF(end_date,start_date) FROM dnr.reimbursement_requests ORDER BY id']]
def inspect(name):return json.loads(subprocess.check_output(['docker','inspect',name]))[0]
def execute(db,sql):subprocess.run(root_command(db,'mysql','-uroot','dnr'),input=sql,text=True,check=True,stdout=subprocess.DEVNULL)
def table_state(db,tables):
 result={t:query(db,'CHECKSUM TABLE dnr.`'+t+'`').split('\t')[-1] for t in tables if t!='marketing_audiences'}
 if 'marketing_audiences' in tables:
  # Saved reports and the two demo logos are refreshed; preserve all other settings.
  result['marketing_audiences']=query(db,"""SELECT id,name,CASE
   WHEN JSON_LENGTH(JSON_REMOVE(COALESCE(JSON_EXTRACT(settings_json,'$.brand'),JSON_OBJECT()),'$.logo','$.secondary_logo'))=0
   THEN JSON_REMOVE(settings_json,'$.analytics_reports','$.brand')
   ELSE JSON_REMOVE(settings_json,'$.analytics_reports','$.brand.logo','$.brand.secondary_logo') END,created_at
   FROM dnr.marketing_audiences ORDER BY id""")
 return result
def dump(db,tables):
 return subprocess.check_output(root_command(db,'mysqldump','-uroot','--no-create-info','--skip-triggers','--skip-add-locks','--skip-disable-keys','--skip-lock-tables','--complete-insert','--hex-blob','--set-gtid-purged=OFF','--no-tablespaces','--replace','dnr',*tables))
def source_state():
 return subprocess.check_output(['docker','exec','-i',PRIMARY_WEB,'php','/dev/stdin'],input=(OPS/'test_account_source_fingerprint.php').read_bytes())
def stage_php(db,work,image,source,args=(),*,member_directory=None):
 member_directory=member_directory or ROOT/'var/accounts'/KEY
 command=['docker','run','--rm','-i','--network','container:'+db,'--read-only','--user',str(os.getuid())+':'+str(os.getgid()),'--cap-drop','ALL','--security-opt','no-new-privileges',
  '--tmpfs','/tmp:rw,nosuid,mode=1777','--tmpfs','/var/lib/php/sessions:rw,nosuid,mode=1777',
  '--mount','type=bind,src='+str(work/'files')+',dst=/var/lib/dnr/files',
  '--mount','type=bind,src='+str(work/'restore-root-password')+',dst=/run/secrets/password,readonly',
  '--mount','type=bind,src='+str(member_directory/'dnr_2fa_key_file')+',dst=/run/secrets/key,readonly',
  '--mount','type=bind,src='+str(work/'tables.json')+',dst=/run/tables.json,readonly',
  '-e','DB_HOST=127.0.0.1','-e','MYSQL_USER=root','-e','MYSQL_PASSWORD_FILE=/run/secrets/password','-e','MYSQL_DATABASE=dnr',
  '-e','DNR_ACCOUNTS_ENABLED=1','-e','DNR_ACCOUNT_MODE=member','-e','DNR_ACCOUNT_KEY=test-account',
  '-e','DNR_2FA_ENCRYPTION_KEY_FILE=/run/secrets/key','-e','DNR_REQUIRE_DATABASE_ENCRYPTION=0','-e','DNR_REQUIRE_STORAGE_MONITOR=0',
  '-e','DNR_TEST_ACCOUNT_SAMPLE_STAGE=1','-e','DNR_MAIL_TRANSPORT=log','-e','DNR_REQUIRE_HTTPS=0','-e','DNR_PUBLIC_BASE_URL=http://localhost/a/test-account',
  '--entrypoint','php',image,'/dev/stdin',*args]
 result=subprocess.run(command,input=source,text=True,capture_output=True)
 if result.returncode:raise RuntimeError((result.stdout+result.stderr)[-3500:])
 return json.loads(result.stdout)
def foreign_key_errors(db):
 result=[]
 links=query(db,"SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA='dnr' AND REFERENCED_TABLE_NAME IS NOT NULL").splitlines()
 for line in links:
  table,column,parent,key=line.split('\t')
  if parent not in TABLES+['stored_files','users']:continue
  # The nullable media reference is composite. A presentation's speaker_id
  # belongs to speakers and does not require a matching media post.
  if (table,parent)==('short_links','media_posts'):
   if column=='media_post_id':
    count=int(query(db,'''SELECT COUNT(*) FROM dnr.short_links l LEFT JOIN dnr.media_posts m
     ON m.id=l.media_post_id AND m.speaker_id=l.speaker_id
     WHERE l.media_post_id IS NOT NULL AND m.id IS NULL'''))
    if count:result.append([table,column,parent,count])
   continue
  count=int(query(db,f'SELECT COUNT(*) FROM dnr.`{table}` c LEFT JOIN dnr.`{parent}` p ON p.`{key}`=c.`{column}` WHERE c.`{column}` IS NOT NULL AND p.`{key}` IS NULL'))
  if count:result.append([table,column,parent,count])
 return result
def message_monkey_settings_import_sql(db):
 values=query(db,"""SELECT HEX(JSON_EXTRACT(settings_json,'$.analytics_reports')),
  HEX(JSON_EXTRACT(settings_json,'$.brand.logo')),
  HEX(JSON_EXTRACT(settings_json,'$.brand.secondary_logo'))
  FROM dnr.marketing_audiences WHERE id=1""").split('\t')
 require(len(values)==3 and all(re.fullmatch(r'(?:[0-9A-Fa-f]{2})+',value) for value in values),'Invalid MessageMonkey settings transfer encoding')
 # Decode each hex literal as UTF-8 before casting it to JSON. Preserve every
 # other Brand Kit field and account setting on the live Test Account.
 reports,logo,secondary=map(lambda value:'CAST(CONVERT(0x'+value+' USING utf8mb4) AS JSON)',values)
 return ("UPDATE marketing_audiences SET settings_json=JSON_SET("
         "JSON_SET(settings_json,'$.brand',COALESCE(JSON_EXTRACT(settings_json,'$.brand'),JSON_OBJECT())),"
         "'$.analytics_reports',"+reports+",'$.brand.logo',"+logo+",'$.brand.secondary_logo',"+secondary+")"
         ",version=version+1 WHERE id=1;\n").encode()

def subsplash_api_samples(as_of):
 # Match the monitor's 24 UTC hour buckets even when Chicago changes clocks.
 end=as_of.astimezone(datetime.timezone.utc).replace(microsecond=0)
 hour=end.replace(minute=0,second=0)
 volumes=(8,5,10,7,15,9,6,12,18,9,14,24,11,7,16,9,6,19,12,8,17,11,21,10)
 failures={5:503,11:429,17:502,22:429}
 resources=('demo-auth','demo-donations','demo-profiles','demo-funds','demo-schedules')
 rows=[]
 for index,count in enumerate(volumes):
  start=hour-datetime.timedelta(hours=23-index)
  seconds=min(3540,int((end-start).total_seconds()))
  for i in range(count):
   at=start+datetime.timedelta(seconds=seconds*i//(count-1))
   retry=int(index in failures and i==3)
   resource=resources[(i-retry)%len(resources)]
   status=failures.get(index,200) if i==2 else 200
   duration=80+(index*73+i*37)%360 if status==200 else 850
   rows.append((1,at.strftime('%Y-%m-%d %H:%M:%S'),resource,status,duration,retry))
 return rows

def subsplash_api_sample_sql(as_of):
 # Only timestamps, fixed demo labels and integers generated above enter this statement.
 return ('INSERT INTO marketing_subsplash_requests (audience_id,requested_at,resource,status_code,duration_ms,retry) VALUES '+
         ','.join(map(str,subsplash_api_samples(as_of)))+';\n')

def validate_subsplash_api_samples(db,as_of):
 expected=['\t'.join(map(str,row)) for row in subsplash_api_samples(as_of)]
 actual=query(db,"""SELECT audience_id,requested_at,resource,status_code,duration_ms,retry
  FROM dnr.marketing_subsplash_requests ORDER BY requested_at,id""").splitlines()
 require(actual==expected,'Unexpected or missing Test Account API Activity records')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_subsplash_settings WHERE enabled=1")=='0',
         'Test Account Subsplash sync must stay disabled')
 return len(expected)

def giving_period_totals(db,anchor):
 # Verify at refresh time. Today's scheduled presentation gifts appear later.
 zone=ZoneInfo('America/Chicago')
 def boundary(offset,hour=0):
  local=datetime.datetime.combine(anchor+datetime.timedelta(days=offset),datetime.time(hour),zone)
  return local.astimezone(datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S')
 recent=boundary(-89)
 totals=query(db,f"""SELECT SUM(d.donated_at>='{recent}'),CAST(SUM(IF(d.donated_at>='{recent}',d.amount,0))*100 AS UNSIGNED),
  COUNT(*),CAST(SUM(d.amount)*100 AS UNSIGNED)
  FROM dnr.marketing_donations d JOIN dnr.marketing_contacts c ON c.id=d.contact_id
  WHERE c.audience_id=1 AND c.deleted_at IS NULL AND d.donated_at>='{boundary(-364)}' AND d.donated_at<'{boundary(0,2)}'""")
 return tuple(map(int,totals.split('\t')))

def check_giving_payment_methods(db,chart):
 columns=int(query(db,"""SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='dnr'
  AND table_name IN ('marketing_donations','marketing_subsplash_gifts') AND column_name='payment_method'"""))
 require(columns in (0,2),'Giving payment method schema is incomplete')
 if not columns:return
 amounts=query(db,"""SELECT payment_method,CAST(SUM(amount)*100 AS UNSIGNED) FROM dnr.marketing_donations
  WHERE subsplash_id IS NOT NULL GROUP BY payment_method ORDER BY payment_method""")
 expected=chart['payment_method_cents']
 require(amounts=='\n'.join(f'{method}\t{expected[method]}' for method in sorted(expected))
         and sum(expected.values())==chart['history_cents'],'Incorrect giving payment methods')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_donations WHERE subsplash_id IS NULL AND payment_method IS NOT NULL")=='0',
         'Unexpected method on an unclassified donor-care sample')

def check_correspondence_samples(db,anchor):
 require(query(db,"""SELECT COUNT(*),COUNT(DISTINCT t.contact_id),SUM(m.direction='outbound'),
     SUM(m.direction='inbound'),COUNT(DISTINCT IF(m.direction='outbound',t.contact_id,NULL))
     FROM dnr.marketing_inbox_threads t JOIN dnr.marketing_inbox_messages m
       ON m.thread_id=t.id AND m.audience_id=t.audience_id AND m.id=t.last_message_id
     JOIN dnr.marketing_contacts c ON c.id=t.contact_id AND c.email=t.sender_email
     WHERE t.source='direct' AND t.source_ref=2 AND t.status='done' AND m.body_html=''
       AND m.actor_id IS NULL AND m.service_mail_id IS NULL AND m.rfc_message_id<>''
       AND m.sender_email LIKE '%@example.invalid' AND c.email_status='subscribed'""")=='11\t7\t8\t3\t7',
     'Missing fictional donor correspondence')
 require(query(db,"""SELECT c.first_name,k.priority,k.due_date FROM dnr.marketing_inbox_reply_tasks r
     JOIN dnr.follow_up_tasks k ON k.id=r.task_id JOIN dnr.users u ON u.id=k.assigned_to
     JOIN dnr.marketing_inbox_messages m ON m.audience_id=r.audience_id AND m.id=r.message_id
     JOIN dnr.marketing_inbox_threads t ON t.id=m.thread_id AND t.audience_id=m.audience_id
     JOIN dnr.marketing_contacts c ON c.id=t.contact_id AND c.email=t.sender_email
     WHERE u.username='TestEditor' AND k.status='open' AND k.is_archived=0 AND t.status='todo'
       AND m.direction='inbound' AND m.id=t.last_inbound_id AND m.service_mail_id IS NULL
       AND EXISTS (SELECT 1 FROM dnr.marketing_inbox_messages n JOIN dnr.marketing_inbox_messages p
          ON p.id=n.parent_id AND p.thread_id=n.thread_id WHERE n.thread_id=t.id
          AND n.direction='comment' AND p.direction='comment' AND LOCATE(k.details,p.body_text)>0)
     ORDER BY c.first_name""")==f"Finley\tnormal\t{anchor+datetime.timedelta(days=1)}\nJamie\thigh\t{anchor}",
     'Missing sample Inbox task, assignment note or link')
 require(query(db,"""SELECT COUNT(*),COUNT(c.id) FROM dnr.marketing_inbox_threads t
     LEFT JOIN dnr.marketing_contacts c ON c.audience_id=t.audience_id AND c.email=t.sender_email
     WHERE t.contact_id IS NULL AND t.status='todo' AND t.sender_verified=0
       AND t.sender_email LIKE '%@example.invalid'""")=='2\t1','Missing sample sender review cases')
 require(query(db,"""SELECT COUNT(*) FROM dnr.marketing_contacts c JOIN dnr.marketing_fields f
     ON f.audience_id=c.audience_id AND f.merge_tag='DEMO_ADDRESS' AND f.field_type='address'
     WHERE c.source='Test Account sample' AND c.is_archived=0
       AND JSON_CONTAINS_PATH(c.custom_json,'one',CONCAT('$."',f.id,'"'))""")=='16','Missing nearby search examples')

def validate_message_monkey(db,anchor,chart):
 require(chart['account']==KEY and chart['anchor']==anchor.isoformat() and chart['active_days']>=85
         and chart['donations']>0 and chart['total_cents']>0,'Invalid Subsplash sample window')
 expected={'marketing_contacts':24+chart['donors'],'marketing_campaigns':9,'marketing_collection_resources':6,
           'marketing_flows':4,'marketing_inbox_threads':21,'marketing_inbox_messages':29,
           'marketing_inbox_reply_tasks':2,'marketing_notes':29,'marketing_campaign_touchpoints':13,
           'marketing_design_library':6,'marketing_donations':37+chart['history_donations'],
           'marketing_giving_funds':chart['funds'],'marketing_giving_schedules':chart['schedules'],'marketing_jobs':2,'marketing_segments':13}
 for table,count in expected.items():
  require(int(query(db,'SELECT COUNT(*) FROM dnr.'+table))==count,'Wrong MessageMonkey sample count: '+table)
 for table,condition in {
  'marketing_contacts':"email IS NULL OR email NOT LIKE '%@example.invalid'",
  'marketing_campaign_deliveries':"state<>'completed'",
  'marketing_campaign_recipients':"state<>'accepted'",
  'marketing_campaigns':"status IN ('scheduled','sending')",
  'marketing_flows':"state='running' OR (JSON_UNQUOTE(JSON_EXTRACT(draft_json,'$.trigger.type')) LIKE 'gift_%' AND (state<>'draft' OR published_revision IS NOT NULL))",'marketing_flow_runs':"state='active'",
  'marketing_collection_resources':"state='published'",
  'marketing_tags':"archived_at IS NOT NULL",
  'marketing_segments':"archived_at IS NOT NULL",
  'marketing_group_categories':"archived_at IS NOT NULL",
  'marketing_inbox_drafts':"state<>'draft'",
  'marketing_ses_settings':"enabled<>0 OR production_access<>0 OR sending_enabled<>0 OR alert_incident<>''",
  'marketing_ses_credentials':"credential_ciphertext<>''",
  'marketing_ses_alert_outbox':'1=1',
  'marketing_service_mail':'1=1','marketing_jobs':"state IN ('queued','processing')",
  'marketing_inbox_notifications':'1=1','marketing_inbox_forwards':'1=1',
  'marketing_inbox_messages':"service_mail_id IS NOT NULL OR (sender_email<>'' AND sender_email NOT LIKE '%@example.invalid')"}.items():
  require(query(db,'SELECT COUNT(*) FROM dnr.'+table+' WHERE '+condition)=='0','Unsafe demo data: '+table)
 check_correspondence_samples(db,anchor)
 require(query(db,"SELECT MIN(DATE(start_at)),MAX(DATE(end_at)) FROM dnr.marketing_campaign_touchpoints")=='\t'.join([month_shift(anchor,-3).isoformat(),month_shift(anchor,9).isoformat()]),'MessageMonkey planner window mismatch')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_campaigns WHERE DATE(sent_at)='"+(anchor-datetime.timedelta(days=3)).isoformat()+"'")=='1','MessageMonkey reporting dates were not refreshed')
 require(query(db,"SELECT JSON_TYPE(JSON_EXTRACT(settings_json,'$.analytics_reports')),JSON_LENGTH(JSON_EXTRACT(settings_json,'$.analytics_reports')),JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.analytics_reports[0].definition.end')),JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.analytics_reports[1].definition.end')),JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.analytics_reports[2].definition.end')),JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.analytics_reports[3].definition.end')) FROM dnr.marketing_audiences WHERE id=1")=='\t'.join(['ARRAY','4',*([anchor.isoformat()]*4)]),'Saved-report type, count or date mismatch')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_design_library WHERE audience_id=1 AND item_type='image' AND deleted_at IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(data_json,'$.sample_dataset'))='test-account-message-monkey-media-v1'")=='6','Demo My Files images missing')
 require(query(db,"SELECT JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.brand.logo')) LIKE 'data:image/svg+xml;base64,%',JSON_UNQUOTE(JSON_EXTRACT(settings_json,'$.brand.secondary_logo')) LIKE 'data:image/svg+xml;base64,%' FROM dnr.marketing_audiences WHERE id=1")=='1\t1','Demo Brand Kit logos missing')
 location_where="JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.sample_dataset'))='test-account-interaction-location-v1'"
 require(query(db,'SELECT COUNT(*),COUNT(DISTINCT contact_id) FROM dnr.marketing_contact_events WHERE '+location_where)=='41\t24','Demo interaction locations missing')
 require(query(db,'SELECT event_type,COUNT(*) FROM dnr.marketing_contact_events WHERE '+location_where+' GROUP BY event_type ORDER BY event_type')=='preferences\t11\nsignup-permission\t24\nstatus\t2\nsubscription-confirmed\t4','Demo interaction location types changed')
 recent=(anchor-datetime.timedelta(days=6)).isoformat()
 city="JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.interaction_location.city'))"
 country="JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.interaction_location.country_code'))"
 added=query(db,"SELECT CONCAT("+country+",'|',"+city+") FROM dnr.marketing_contact_events WHERE "+location_where+
             " AND created_at>='"+recent+" 00:00:00' AND created_at<'"+(anchor+datetime.timedelta(days=1)).isoformat()+" 00:00:00'"+
             " AND "+city+" IN ('Tel Aviv','Nazareth','Paris','Berlin','Rome','Sydney','Melbourne','Tokyo','Osaka') ORDER BY 1")
 require(added=='\n'.join(['AU|Melbourne','AU|Sydney','DE|Berlin','FR|Paris','IL|Nazareth','IL|Tel Aviv','IT|Rome','JP|Osaka','JP|Tokyo']),'Recent regional interaction locations missing')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_contacts c WHERE c.audience_id=1 AND c.deleted_at IS NULL AND c.source='Test Account sample' AND EXISTS (SELECT 1 FROM dnr.marketing_contact_events e WHERE e.contact_id=c.id AND "+location_where+" AND JSON_CONTAINS_PATH(e.details_json,'all','$.interaction_location.ip_address','$.interaction_location.country_code'))")=='24','Demo connection without a sample location')
 # Keep the original donor-care examples separate from anonymous chart activity.
 require(query(db,"SELECT CAST(SUM(amount)*100 AS UNSIGNED),COUNT(DISTINCT contact_id) FROM dnr.marketing_donations WHERE subsplash_id IS NULL")=='729500\t21','Giving ledger total or donor count mismatch')
 require(query(db,"SELECT source,COUNT(*) FROM dnr.marketing_donations WHERE subsplash_id IS NULL GROUP BY source ORDER BY source")=='Import\t31\nManual Entry\t6','Giving sources mismatch')
 totals=query(db,"""SELECT COUNT(*),COUNT(DISTINCT d.subsplash_id),CAST(SUM(d.amount)*100 AS UNSIGNED)
  FROM dnr.marketing_donations d JOIN dnr.marketing_contacts c ON c.id=d.contact_id
  WHERE c.audience_id=1 AND c.email LIKE 'giving-%@example.invalid' AND c.source='Test Account chart'
  AND c.is_archived=1 AND c.email_status='non-subscribed' AND c.deleted_at IS NULL
  AND d.source='Subsplash' AND d.subsplash_id IS NOT NULL""")
 require(totals=='\t'.join(map(str,[chart['history_donations'],chart['history_donations'],chart['history_cents']])),'Subsplash sample count, contact or total mismatch')
 check_giving_payment_methods(db,chart)
 recent,net,annual,annual_net=giving_period_totals(db,anchor)
 require((recent,net)==(chart['donations']+37,chart['total_cents']+729500)
         and (annual,annual_net)==(4*recent,4*net)==(chart['annual_donations'],chart['annual_net_cents']),
         'Unexpected Giving Dashboard counts or net amounts for 90 and 365 days')
 require(query(db,"""SELECT SUM(fee_cents),SUM(frequency='recurring'),SUM(JSON_LENGTH(designations)>1),
      SUM(IF(gross_cents-fee_cents=amount*100,0,1)) FROM dnr.marketing_donations WHERE subsplash_id IS NOT NULL""")
      =='\t'.join(map(str,[chart['fee_cents'],chart['recurring_gifts'],chart['split_gifts'],0])),'Incorrect giving breakdown')
 require(query(db,"""SELECT COUNT(*),COUNT(DISTINCT status),SUM(status='active'),COUNT(previous_cents)
      FROM dnr.marketing_giving_schedules WHERE published=1 AND fresh=1 AND contact_id IS NOT NULL""")=='18\t4\t12\t2','Incorrect recurring sample')
 require(query(db,"""SELECT COUNT(*) FROM dnr.marketing_donations d
      LEFT JOIN dnr.marketing_giving_schedules r ON r.remote_id=d.recurring_id AND r.published=1 AND r.audience_id=1 AND r.contact_id=d.contact_id
      WHERE (d.frequency='recurring' AND r.remote_id IS NULL) OR (d.recurring_id IS NOT NULL AND COALESCE(d.frequency,'')<>'recurring')""")
      =='0','Incorrect recurring gift plan links')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_giving_funds WHERE published=1 AND parent_id IS NOT NULL")=='2','Missing sample sub-funds')
 api_time=datetime.datetime.fromisoformat(chart['api_as_of'])
 require(api_time.astimezone(ZoneInfo('America/Chicago')).date()==anchor,'Wrong API sample date')
 expected['marketing_subsplash_requests']=validate_subsplash_api_samples(db,api_time)
 require(query(db,"SELECT COUNT(*) FROM (SELECT contact_id,donated_at,amount FROM dnr.marketing_donations GROUP BY contact_id,donated_at,amount HAVING COUNT(*)>1) duplicates")=='0','Duplicate giving records')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_donations WHERE subsplash_id IS NULL AND (donated_at<'"+(anchor-datetime.timedelta(days=80)).isoformat()+"' OR donated_at>='"+(anchor+datetime.timedelta(days=1)).isoformat()+"')")=='0','Giving dates were not refreshed')
 require(query(db,"SELECT state,COUNT(*) FROM dnr.marketing_jobs WHERE job_type='import' GROUP BY state ORDER BY CAST(state AS CHAR)")=='complete\t1\ndraft\t1','Only completed/draft demonstration imports may be restored')
 require(query(db,"SELECT processed,updated,skipped,errors FROM dnr.marketing_jobs WHERE state='complete'")=='34\t31\t2\t1','Giving import duplicate/status/error outcomes mismatch')
 # Test the earliest instant of the Chicago anchor day, so an early/nightly
 # restore cannot make the historical rejected row a new operational incident.
 import_cutoff=(datetime.datetime.combine(anchor,datetime.time(),ZoneInfo('America/Chicago')).astimezone(datetime.timezone.utc)-datetime.timedelta(hours=24)).strftime('%Y-%m-%d %H:%M:%S')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_jobs WHERE state='complete' AND errors>0 AND updated_at>='"+import_cutoff+"'")=='0','Historical demo import falls inside the recent queue-error window')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_job_items i JOIN dnr.marketing_jobs j ON j.id=i.job_id WHERE j.state='draft' AND i.state='pending'")=='3','Draft giving import missing')
 require(query(db,"SELECT COUNT(*) FROM dnr.marketing_contacts m JOIN dnr.contacts c ON c.contact_email=m.email WHERE c.is_deleted=0")=='7','Shared fictional MOED/MessageMonkey identities mismatch')
 require(query(db,"SELECT email_status FROM dnr.marketing_contacts WHERE first_name='Finley'")=='non-subscribed','Imported giving changed email permission')
 require(query(db,"SELECT email_status FROM dnr.marketing_contacts WHERE first_name='Kendall'")=='unsubscribed','Giving changed an opt-out')
 return dict(expected,outgoing_jobs=0,ses_unconfigured=True,saved_reports=4,brand_logos=2,interaction_locations=41,giving_total_cents=729500+chart['history_cents'],subsplash=chart,linked_moed_contacts=7)

def check_baseline_presentation_requirement(db):
 # The approved engagements predate the checkbox. Their full-row import carries
 # the migrated default; the new column adds no dependent records to clear.
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261111_add_engagement_presentation_not_required.sql' AND state='applied'")=='1':
  require(query(db,'SELECT COUNT(*) FROM dnr.engagements WHERE presentation_not_required <> 0')=='0',
          'Restored baseline engagements must retain the default presentation requirement')

def check_baseline_speaker_sort_names(db):
 # Speakers are already restored as full rows. This nullable display-order
 # override has no dependent records; old baseline names use the fallback.
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261116_add_speaker_sort_name.sql' AND state='applied'")=='1':
  require(query(db,'SELECT COUNT(*) FROM dnr.speakers WHERE sort_name IS NOT NULL')=='0',
          'Restored baseline speakers must retain automatic surname sorting')

SIMULATED_FAILURE = """d.status='failed'
 AND d.last_error='Simulated demo failure; no delivery attempted'
 AND d.recipient_email LIKE '%@example.invalid' AND d.payload_ciphertext IS NULL
 AND d.processing_started_at IS NULL AND d.delivery_started_at IS NULL
 AND d.claim_token IS NULL AND d.sent_at IS NULL"""

def simulated_correspondence_failures(db):
 # Only complete, explicitly fictional messages qualify. A real/attempted
 # sibling delivery prevents retiring the parent or any of its deliveries.
 rows=query(db,"""SELECT m.id,d.id FROM dnr.engagement_email_messages m
  JOIN dnr.engagement_email_deliveries d ON d.message_id=m.id
  WHERE m.template_label='Demo correspondence (simulated)' AND """+SIMULATED_FAILURE+"""
  AND NOT EXISTS (SELECT 1 FROM dnr.engagement_email_deliveries sibling
    WHERE sibling.message_id=m.id AND NOT COALESCE(("""+SIMULATED_FAILURE.replace('d.','sibling.')+"""),FALSE))
  ORDER BY m.id,d.id""")
 pairs=[tuple(map(int,line.split('\t'))) for line in rows.splitlines()]
 return {'message_ids':sorted({m for m,d in pairs}),'delivery_ids':sorted({d for m,d in pairs})}

def retire_simulated_correspondence_failures(db):
 info=inspect(db)
 require(db.startswith('dnr-online-restore-nightly-baseline-stage-')
         and info['HostConfig']['NetworkMode']=='none'
         and info['Config'].get('Labels',{}).get('org.dnr.recovery-owner')=='test-account-baseline-refresh',
         'Simulated correspondence retirement requires an isolated baseline stage')
 require(query(db,'SELECT account_key FROM dnr.account_profile WHERE id=1')==KEY,'Test Account identity required')
 retired=simulated_correspondence_failures(db)
 if retired['message_ids']:
  # Existing foreign keys retain chronology entries and clear their email link;
  # only the explicitly simulated parent/delivery records are removed.
  execute(db,'DELETE FROM dnr.engagement_email_messages WHERE id IN ('+','.join(map(str,retired['message_ids']))+')')
 require(not simulated_correspondence_failures(db)['message_ids'],'Simulated failure retirement incomplete')
 return retired

def check_campaign_uncertainty_reviews(db):
 columns=int(query(db,"SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='dnr' AND table_name='marketing_campaign_recipients' AND column_name IN ('uncertainty_reviewed_at','uncertainty_reviewed_by','uncertainty_reviewed_by_label')"))
 require(columns in (0,3),'Campaign uncertainty review schema is incomplete')
 if columns:
  require(query(db,"SELECT COUNT(*) FROM dnr.marketing_campaign_recipients WHERE uncertainty_reviewed_at IS NOT NULL OR uncertainty_reviewed_by IS NOT NULL OR uncertainty_reviewed_by_label<>''")=='0','Restored campaign examples retain stale uncertainty reviews')

def check_task_notification_reconciliation(db):
 columns=int(query(db,"SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='dnr' AND table_name='notification_outbox' AND column_name IN ('reconciled_at','reconciled_by','reconciled_by_label','reconciliation_outcome','reconciliation_note')"))
 require(columns in (0,5),'Task notification reconciliation schema is incomplete')
 require(query(db,'SELECT COUNT(*) FROM dnr.notification_outbox')=='0','Restored task notifications or reconciliation metadata must not survive refresh')

# The approved baseline has several talks per venue. Keep most visits in the
# host city, with nearby towns and occasional regional follow-up traffic.
PRESENTATION_AREAS={
 (897,907,915):('Texas','Plano','Dallas','Frisco','Allen','Richardson','McKinney','Garland'),
 (923,):('Florida','Sarasota','Bradenton','Venice','Osprey','Palmetto','North Port','Tampa'),
 (939,948,956):('Georgia','Savannah','Pooler','Richmond Hill','Garden City','Port Wentworth','Rincon','Statesboro'),
 (964,):('Colorado','Colorado Springs','Fountain','Monument','Manitou Springs','Woodland Park','Pueblo','Denver'),
 (974,):('Arizona','Mesa','Gilbert','Tempe','Chandler','Scottsdale','Phoenix','Apache Junction'),
 (983,993,1001):('California','Ventura','Oxnard','Camarillo','Ojai','Port Hueneme','Santa Paula','Santa Barbara'),
 (1009,):('South Carolina','Greenville','Greer','Simpsonville','Mauldin','Taylors','Easley','Spartanburg'),
 (1017,):('Oklahoma','Tulsa','Broken Arrow','Jenks','Owasso','Bixby','Sand Springs','Claremore'),
 (1025,1034,1042):('Wisconsin','Madison','Middleton','Sun Prairie','Fitchburg','Verona','Waunakee','Milwaukee'),
 (1050,1100):('Virginia','Norfolk','Virginia Beach','Chesapeake','Portsmouth','Hampton','Newport News','Suffolk'),
 (1058,):('Texas','Georgetown','Round Rock','Austin','Cedar Park','Leander','Hutto','Pflugerville'),
 (1066,1076,1084):('Oregon','Bend','Redmond','Sisters','Sunriver','La Pine','Prineville','Portland'),
 (1092,):('Michigan','Grand Rapids','Wyoming','Kentwood','Walker','Grandville','Rockford','Holland')}
PRESENTATION_LOCATIONS={link:area for links,area in PRESENTATION_AREAS.items() for link in links}
SHORT_TALKS={948,993,1034,1076}  # 45 minutes on the approved schedule.

def presentation_visits(starts,by_minute=True):
 counts={}
 for link,local in sorted(starts.items()):
  start=local.astimezone(datetime.timezone.utc)
  region,*cities=PRESENTATION_LOCATIONS[link]
  def add(offset,place,count=1):
   at=start+datetime.timedelta(minutes=offset)
   key=(link,at.strftime('%Y-%m-%d %H:00:00'))+((at.minute,) if by_minute else ())
   key+=('Sample QR visit','Sample','US','',region,cities[place])
   counts[key]=counts.get(key,0)+count
  # A short burst around the closing appeal, then a few scans as people leave.
  # Keep the two documented Savannah examples at 17 and 12 visits in two hours.
  peak=(40 if link in SHORT_TALKS else 52)+link%4
  total={939:17,948:12}.get(link,14+(link*7)%23)
  for i in range(total):
   offset=(65+(i*7+link)%22 if i>=total-total//4 else peak+(i*5+link)%11-6)
   place=i+1 if i<4 else (1 if i%6==0 else 2 if i%11==0 else 0)
   add(offset,place)
  # Occasional link sharing and next-day visits, with quiet hours overnight.
  for i,minute in enumerate([154,213,272,332]):
   add(minute+link%11,(5,0,1,0)[i],2 if i==0 and link%2 else 1)
  if local.hour<12: add(430+link%80,0)
  add(24*60+link%130,6)
  if link%3: add(46*60+link%90,0)
 return [key+(n,) for key,n in sorted(counts.items())]

def presentation_visit_rows(db,starts):
 # A staged restore can target the deployed hourly release or the new minute schema.
 by_minute=query(db,"""SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='dnr'
  AND TABLE_NAME='short_link_stats' AND COLUMN_NAME='visit_minute'""")=='1'
 columns='link_id,visit_hour,'+('visit_minute,' if by_minute else '')+'browser,os,country,referrer,region,city,visits'
 return columns,presentation_visits(starts,by_minute)

def presentation_gifts(starts):
 # Keep gifts independent of QR activity. Use archived fictional donors only.
 gifts=[]
 amounts=(1000,2500,3500,5000,7500,10000)
 for i,(link,local) in enumerate(sorted(starts.items(),key=lambda pair:pair[1])):
  closing=45 if link in SHORT_TALKS else 55
  for j,minutes in enumerate((closing-link%8,64+link%42,127+link%107)):
   n=3*i+j
   at=local.astimezone(datetime.timezone.utc)+datetime.timedelta(minutes=minutes,seconds=11+n%47)
   gifts.append([f'de300004-0000-4000-8000-{n:012d}',at.strftime('%Y-%m-%d %H:%M:%S'),
                 amounts[(i+2*j)%len(amounts)],18+n%66])
 return gifts

def sample_presentation_starts(db,anchor):
 zone=ZoneInfo('America/Chicago')
 records=query(db,"""SELECT l.id,CONCAT(p.presentation_date,' ',p.presentation_time)
  FROM dnr.presentations p JOIN dnr.short_links l ON l.presentation_id=p.id AND l.engagement_id=p.engagement_id
  AND l.speaker_id=p.speaker_id JOIN dnr.engagements e ON p.engagement_id=e.id
  WHERE p.presentation_date IS NOT NULL AND p.presentation_time IS NOT NULL
  AND l.link_type='donation' AND l.is_enabled=1 AND p.is_archived=0 AND e.is_deleted=0""")
 starts={int(key):datetime.datetime.fromisoformat(at).replace(tzinfo=zone)
         for key,at in (line.split('\t') for line in records.splitlines())}
 require(len(starts)==24 and PRESENTATION_LOCATIONS.keys()==starts.keys()
         and starts[948]==datetime.datetime.combine(anchor-datetime.timedelta(days=1),datetime.time(11),zone),
         'Unexpected sample presentation schedule')
 return starts

def stage_presentation_visits(db,anchor):
 require(db!=DB,'Sample visits must be staged in isolation')
 columns,rows=presentation_visit_rows(db,sample_presentation_starts(db,anchor))
 execute(db,'INSERT INTO short_link_stats ('+columns+') VALUES '+
         ','.join(str(row) for row in rows))
 return len(rows)

def validate_media_samples(db,anchor,media):
 # Reject surviving tester posts, broken QR assets, and traffic on unpublished examples.
 # The operator's MySQL client can default to latin1. Keep the title marker in UTF-8.
 posts=query(db,f"""SELECT SUM(is_archived=0),SUM(is_archived=1),COUNT(DISTINCT speaker_id),
  COUNT(DISTINCT platform),SUM(published_at IS NULL),SUM(published_at>='{anchor.isoformat()}'),
  SUM(title LIKE _utf8mb4'Demo · %') FROM dnr.media_posts""")
 require(posts=='28\t24\t4\t6\t1\t3\t52' and (media['active'],media['archived'])==(28,24),
         'Unexpected restored Media post counts: '+posts)
 links=query(db,"""SELECT COUNT(*),COUNT(DISTINCT l.code),COUNT(DISTINCT l.media_post_id),
  SUM(q.encoded_url=CONCAT(SUBSTRING_INDEX(q.encoded_url,'/a/test-account/surls/',1),'/a/test-account/surls/',l.code)
      AND q.png_sha256=UNHEX(SHA2(q.png,256)) AND q.svg_sha256=UNHEX(SHA2(q.svg,256)))
  FROM dnr.short_links l LEFT JOIN dnr.short_link_qr_images q ON q.link_id=l.id
  WHERE l.media_post_id IS NOT NULL""")
 require(links=='416\t416\t52\t416' and media['links']==416,'Media links or QR images missing')
 visits=query(db,f"""SELECT COUNT(*),SUM(s.visits),COUNT(DISTINCT m.id),
  SUM(m.published_at IS NULL OR m.published_at>='{anchor.isoformat()}')
  FROM dnr.short_link_report_stats s JOIN dnr.short_links l ON l.id=s.link_id
  JOIN dnr.media_posts m ON m.id=l.media_post_id""")
 require(visits==f"{media['visit_rows']}\t{media['visits']}\t48\t0" and media['visits']>0,
         'Unexpected Media visit history')

def validate(db,anchor,media):
 check_baseline_presentation_requirement(db)
 # The immutable baseline predates city estimates. Only the exact fictional rows may survive.
 starts=sample_presentation_starts(db,anchor)
 columns,rows=presentation_visit_rows(db,starts)
 expected=['\t'.join(map(str,row)) for row in rows]
 actual=query(db,f"""SELECT {columns}
  FROM dnr.short_link_report_stats s WHERE (city<>'' OR region<>'' OR link_id=948)
  AND NOT EXISTS (SELECT 1 FROM dnr.short_links l WHERE l.id=s.link_id AND l.media_post_id IS NOT NULL)""").splitlines()
 require(sorted(actual)==sorted(expected),'Unexpected Donate scan locations after baseline restore')
 expected=[f'{key}\t{at}\t{amount}\tgiving-{donor}@example.invalid' for key,at,amount,donor in presentation_gifts(starts)]
 actual=query(db,"""SELECT d.subsplash_id,DATE_FORMAT(d.donated_at,'%Y-%m-%d %H:%i:%s'),CAST(d.amount*100 AS UNSIGNED),c.email
  FROM dnr.marketing_donations d JOIN dnr.marketing_contacts c ON c.id=d.contact_id
  WHERE d.subsplash_id LIKE 'de300004-%' AND d.frequency='one_time' ORDER BY d.subsplash_id""").splitlines()
 require(actual==expected,'Unexpected presentation sample gifts after baseline restore')
 validate_media_samples(db,anchor,media)
 check_baseline_speaker_sort_names(db)
 check_campaign_uncertainty_reviews(db)
 check_task_notification_reconciliation(db)
 for table in INBOUND_SOURCE_METADATA:
  require(query(db,'SELECT COUNT(*) FROM dnr.`'+table+'`')=='0','Stale inbox receive/routing metadata remains: '+table)
 window=[month_shift(anchor,-3).isoformat(),month_shift(anchor,9).isoformat()]
 assert query(db,"SELECT MIN(event_start_date),MAX(event_end_date) FROM dnr.engagements")=='\t'.join(window),'Date coverage failed'
 assert query(db,"SELECT COUNT(DISTINCT DATE_FORMAT(event_start_date,'%Y-%m')) FROM dnr.engagements")=='13','Missing month'
 assert query(db,'SELECT COUNT(*) FROM dnr.follow_up_tasks')=='157','Wrong task total'
 # The event-task backfill uses only existing restored business tables and adds no dependencies to clear.
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261107_complete_performed_event_tasks.sql' AND state='applied'")=='1':
  pending=query(db,"""SELECT COUNT(*) FROM dnr.follow_up_tasks task
   LEFT JOIN dnr.standard_event_tasks template ON template.template_key=task.template_key
   WHERE task.subject_type='engagement' AND task.is_archived=0 AND task.status IN ('open','in_progress','waiting')
     AND ((task.template_key='standard.financial_closeout' AND EXISTS (
       SELECT 1 FROM dnr.engagement_financial_reports r WHERE r.engagement_id=task.engagement_id))
     OR (COALESCE(template.title,task.title)='Populate event record with one or more presentations'
       AND (template.id IS NOT NULL OR task.template_key REGEXP '^(standard|custom|deployment)[.]')
       AND EXISTS (SELECT 1 FROM dnr.presentations p WHERE p.engagement_id=task.engagement_id AND p.is_archived=0)))""")
  require(pending=='0','A performed standard event task is still outstanding')
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261107_complete_confirmed_presentation_tasks.sql' AND state='applied'")=='1':
  pending=query(db,"""SELECT COUNT(*) FROM dnr.follow_up_tasks task
   WHERE task.template_key='standard.confirm_presentations' AND task.subject_type='engagement'
     AND task.is_archived=0 AND task.status IN ('open','in_progress','waiting')
     AND EXISTS (SELECT 1 FROM dnr.presentations p WHERE p.engagement_id=task.engagement_id AND p.is_archived=0
                 AND p.topic_title REGEXP '[^[:space:]]' AND p.presentation_date IS NOT NULL AND p.presentation_time IS NOT NULL)""")
  require(pending=='0','A presentation confirmation task with a saved topic, date and time is still outstanding')
 assert query(db,"SELECT COUNT(*) FROM dnr.follow_up_tasks t JOIN dnr.users u ON u.id=t.assigned_to WHERE t.title LIKE '[Demo team task] %' AND u.username IN ('TestAdmin','TestReviewer') AND t.status IN ('open','in_progress','waiting') AND t.is_archived=0")=='6','Task examples missing'
 assert query(db,"SELECT COUNT(*) FROM dnr.follow_up_tasks t JOIN dnr.users u ON u.id=t.assigned_to WHERE t.title NOT LIKE '[Demo team task] %' AND u.username<>'TestEditor'")=='0','Baseline ownership failed'
 assert not foreign_key_errors(db),'Broken foreign keys: '+str(foreign_key_errors(db))
 assert query(db,"SELECT COUNT(*) FROM dnr.engagement_email_deliveries WHERE status IN ('pending','queued','retry','processing') OR payload_ciphertext IS NOT NULL")=='0','Outbound replay risk'
 require(not simulated_correspondence_failures(db)['message_ids'],'Simulated correspondence failure remains active')
 assert query(db,'SELECT COUNT(*) FROM dnr.reimbursement_email_deliveries')=='0','Unexpected reimbursement delivery'
 if query(db,"SELECT COUNT(*) FROM dnr.schema_migrations WHERE migration_name='20261201_void_reimbursement_requests.sql' AND state='applied'")=='1':
  require(query(db,"SELECT COUNT(*) FROM dnr.reimbursement_requests WHERE status='voided' OR voided_at IS NOT NULL OR voided_by IS NOT NULL OR void_reason IS NOT NULL")=='0','Tester void history survived the approved baseline restore')
  require(query(db,'SELECT COUNT(*) FROM dnr.reimbursement_submissions WHERE void_notice_ciphertext IS NOT NULL')=='0','Void notification recovery payload survived baseline restore')
 assert query(db,"SELECT COUNT(*) FROM dnr.inbound_email_messages WHERE status IN ('queued','processing')")=='0','Unexpected inbound queue'
 assert int(query(db,"SELECT COUNT(*) FROM dnr.engagements e LEFT JOIN dnr.engagement_financial_reports r ON r.engagement_id=e.id WHERE e.is_deleted=0 AND e.lifecycle_status IN ('active','completed') AND e.event_end_date<'"+anchor.isoformat()+"' AND r.engagement_id IS NULL"))>0,'No dashboard closeout example'
 return query(db,"SELECT u.username,COUNT(*) FROM dnr.follow_up_tasks t JOIN dnr.users u ON u.id=t.assigned_to WHERE t.status IN ('open','in_progress','waiting') AND t.is_archived=0 GROUP BY u.username ORDER BY u.username")
@contextmanager
def open_baseline_archive(path,image,password):
 with path.open('rb') as ciphertext:
  decrypt=subprocess.Popen(crypto_command(image,password,'decrypt'),stdin=ciphertext,stdout=subprocess.PIPE)
  try:
   with tarfile.open(fileobj=decrypt.stdout,mode='r|gz') as archive:
    yield archive
   while decrypt.stdout.read(1048576):pass
   require(decrypt.wait()==0,'Could not authenticate the approved baseline archive: '+path.name)
  except tarfile.TarError as error:
   raise RuntimeError('Could not decrypt the approved baseline archive with the configured member backup password: '+path.name) from error
  finally:
   decrypt.stdout.close()
   stop_process(decrypt)


def read_approved_baseline(baseline_path,member_directory,image):
 (baseline_path/'README.md').read_text()
 manifest=json.loads((baseline_path/'date-remap-manifest.json').read_text())
 require(manifest['source_anchor']=='2026-10-12' and manifest['account_key']==KEY,'Wrong approved baseline manifest')
 checks=json.loads((baseline_path/'SHA256SUMS.json').read_text());assert all(sha(baseline_path/f)==h for f,h in checks.items()),'Baseline changed'
 baseline=json.loads((baseline_path/'receipt.json').read_text());password=member_directory/'dnr_backup_password_file'
 # The release reader can decrypt the captured archive even if its original image is retired.
 expected_keys={'dnr_2fa_key_file','dnr_inbound_routing_key_file'}
 with open_baseline_archive(baseline_path/'member-encryption-keys.tar.gz.dnrenc',image,password) as archive:
  names=set()
  for entry in archive:
   assert entry.isfile() and entry.name in expected_keys and entry.name not in names
   with archive.extractfile(entry) as source:
    assert hashlib.file_digest(source,'sha256').hexdigest()==sha(member_directory/entry.name),'Member key changed; re-encryption required'
   names.add(entry.name)
  assert names==expected_keys
 return baseline,manifest,checks,password


CONSISTENCY_SOURCE='<?php require "/var/www/html/bootstrap.php"; require_once "/var/www/html/data_consistency_helpers.php"; echo json_encode(applicationDataConsistencyCounts($conn));'


@contextmanager
def stage_approved_baseline(source_db,image,database_image,member_directory,baseline_path,work_directory,anchor,
                            *,policy_before=None,migration_sources=None):
 require(__debug__,'Run without Python optimization; safety assertions must remain enabled')
 baseline_manifest_sha256=sha(baseline_path/'SHA256SUMS.json')
 baseline,manifest,checks,password=read_approved_baseline(baseline_path,member_directory,image)
 current_ledger=query(source_db,MIGRATIONS_SQL)
 check_donor_email_schema(source_db,current_ledger)
 check_message_monkey_read_indexes(source_db,current_ledger)
 current_columns=query(source_db,SCHEMA_COLUMNS_SQL)
 protected_before=table_state(source_db,PRESERVE)
 window=[month_shift(anchor,-3).isoformat(),month_shift(anchor,9).isoformat()]
 with tempfile.TemporaryDirectory(prefix='nightly-baseline-stage-',dir=work_directory) as temporary:
  work=Path(temporary);files=work/'files';files.mkdir(mode=0o777);files.chmod(0o777)
  (work/'tables.json').write_text(json.dumps(TABLES)); (work/'tables.json').chmod(0o444)
  with restored_database(baseline_path/'database.sql.gz.dnrenc',database_image,image,password,work,'test-account-baseline-refresh') as staged:
   schema_upgrade=upgrade_staged_schema(staged,current_ledger,current_columns,baseline['database_state']['migrations'],migration_sources)
   check_donor_email_schema(staged,current_ledger)
   check_message_monkey_read_indexes(staged,current_ledger)
   def run_staged(source,args=()):
    return stage_php(staged,work,image,source,args,member_directory=member_directory)
   check_external_references(staged)
   print('Isolated baseline schema qualified: '+json.dumps(schema_upgrade),flush=True)
   before_counts={t:int(query(staged,'SELECT COUNT(*) FROM dnr.`'+t+'`')) for t in TABLES}
   relationships=date_relationships(staged)
   expected={k:(int(s),c) for k,s,c in (line.split('\t') for line in query(staged,'SELECT storage_key,size,checksum FROM dnr.stored_files').splitlines())}
   with open_baseline_archive(baseline_path/'uploaded-files.tar.gz.dnrenc',image,password) as archive:
    for entry in archive:
     assert entry.isfile() and entry.name in expected
     with archive.extractfile(entry) as source,(files/entry.name).open('xb') as target:shutil.copyfileobj(source,target)
     assert ((files/entry.name).stat().st_size,sha(files/entry.name))==expected[entry.name]
   assert len(list(files.iterdir()))==len(expected)
   # Staging uses current users/profile/subscriptions; these tables are never imported into live.
   sql=b'SET FOREIGN_KEY_CHECKS=0;\n'+b''.join(('DELETE FROM `'+t+'`;\n').encode() for t in PRESERVE)+dump(source_db,PRESERVE)+b'\nSET FOREIGN_KEY_CHECKS=1;'
   subprocess.run(root_command(staged,'mysql','-uroot','dnr'),input=sql,check=True,stdout=subprocess.DEVNULL)
   # Baseline migrations may add operational defaults; never replay baseline marketing data.
   execute(staged,'SET FOREIGN_KEY_CHECKS=0;'+''.join('DELETE FROM `'+t+'`;' for t in CLEAR_TABLES+list(reversed(MESSAGE_MONKEY_TABLES)))+'SET FOREIGN_KEY_CHECKS=1;')
   remap=run_staged((OPS/'test_account_baseline_remap.php').read_text(),['--tables=/run/tables.json','--source-anchor='+manifest['source_anchor'],'--as-of='+anchor.isoformat()])
   retired_mail=retire_simulated_correspondence_failures(staged)
   require(date_relationships(staged)==relationships,'Event durations, linked dates or reimbursement periods changed')
   # Rebuild every submitted package, even if the captured owner already matches.
   execute(staged,"UPDATE reimbursement_requests SET owner_name_snapshot='' WHERE status='submitted'")
   ownership=run_staged((OPS/'test_account_set_owner.php').read_text(),['--apply'])
   samples=run_staged((OPS/'test_account_task_samples.php').read_text(),['--apply','--as-of='+anchor.isoformat()])
   assert len(samples['added_task_ids'])==6 and ownership['users_and_settings_unchanged']
   message_monkey=run_staged((OPS/'test_account_message_monkey_samples.php').read_text(),['--apply','--as-of='+anchor.isoformat()])
   message_monkey['workflows']=run_staged((OPS/'test_account_workflow_scenarios.php').read_text(),['--apply','--as-of='+anchor.isoformat()])
   gifts=presentation_gifts(sample_presentation_starts(staged,anchor))
   message_monkey['subsplash']=run_staged((OPS/'test_account_subsplash_samples.php').read_text(),
       ['--apply','--as-of='+anchor.isoformat(),'--presentation-gifts='+json.dumps(gifts)])
   message_monkey['correspondence']=run_staged((OPS/'test_account_correspondence_samples.php').read_text(),
       ['--apply','--as-of='+anchor.isoformat()])
   now=datetime.datetime.now(ZoneInfo('America/Chicago'))
   api_time=now if now.date()==anchor else datetime.datetime.combine(anchor,datetime.time(2),now.tzinfo)
   message_monkey['subsplash']['api_as_of']=api_time.isoformat(timespec='seconds')
   execute(staged,subsplash_api_sample_sql(api_time))
   visit_rows=stage_presentation_visits(staged,anchor)
   media=run_staged((OPS/'test_account_media_samples.php').read_text(),['--apply','--as-of='+anchor.isoformat()])
   # Rehearse the exact saved-report transfer, including MySQL JSON typing.
   execute(staged,message_monkey_settings_import_sql(staged).decode())
   message_monkey_validation=validate_message_monkey(staged,anchor,message_monkey['subsplash'])
   protected_staged=table_state(staged,PRESERVE)
   require(protected_before==protected_staged,'Protected staging tables changed: '+
           ', '.join(t for t in PRESERVE if protected_before[t]!=protected_staged[t]))
   for t,n in before_counts.items():
    if t in MESSAGE_MONKEY_TABLES:continue
    extra=8 if t=='follow_up_tasks' else (1 if t in ['engagements','engagement_financial_drafts'] and samples['financial_closeout']['created'] else 0)
    if t=='media_posts':extra=media['active']+media['archived']
    if t in ('short_links','short_link_qr_images'):extra=media['links']
    if t=='short_link_stats':extra=visit_rows+media['visit_rows']
    removed=len(retired_mail['message_ids']) if t=='engagement_email_messages' else len(retired_mail['delivery_ids']) if t=='engagement_email_deliveries' else 0
    assert int(query(staged,'SELECT COUNT(*) FROM dnr.`'+t+'`'))==n+extra-removed,t+' changed row count'
   owners=validate(staged,anchor,media)
   staged_policy=run_staged(POLICY_CHECK)
   require(policy_before is None or staged_policy==policy_before,'Staged demo policy changed')
   consistency=run_staged(CONSISTENCY_SOURCE);assert sum(consistency.values())==0,consistency
   filecheck=run_staged('<?php require "/var/www/html/bootstrap.php"; require_once "/var/www/html/persistent_file_helpers.php"; $count=0;foreach($conn->query("SELECT storage_key,size,checksum FROM stored_files")->fetch_all(MYSQLI_ASSOC) as $r){$p=persistentFilePath($r["storage_key"]);if(!is_file($p)||filesize($p)!==(int)$r["size"]||hash_file("sha256",$p)!==$r["checksum"])throw new RuntimeException("File mismatch");$count++;} echo json_encode(["verified_files"=>$count]);')
   print('Isolated restore/remap validated: '+json.dumps({'remap':remap,'owners':owners,'files':filecheck}),flush=True)
   qualification={'account':KEY,'anchor':anchor.isoformat(),'window':window,'qualified_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),
     'code_sha256':code_hash(),'application_image':image,'baseline_unchanged':True,'isolated_restore_verified':True,'media':media,
     'live_business_records_changed':False,'baseline_manifest_sha256':baseline_manifest_sha256,'remap':remap,'retired_simulated_correspondence':retired_mail,'message_monkey':message_monkey_validation,'schema_upgrade':schema_upgrade,'consistency':consistency,'files':filecheck,'policy':staged_policy}
   require(sha(baseline_path/'SHA256SUMS.json')==baseline_manifest_sha256
           and all(sha(baseline_path/f)==h for f,h in checks.items()),'Immutable baseline changed')
   yield staged,files,qualification,ownership,samples,message_monkey


def qualify_release_baseline(restored,root,image,database_image,migration_sources):
 """Rehearse the approved demo reset against the candidate schema without writes to any account."""
 require(query(restored,"SELECT account_key FROM dnr.account_profile WHERE id=1")==KEY,
         'Baseline rehearsal requires a verified Test Account restore')
 check_external_references(restored)
 account=root/'var/accounts'/KEY
 baseline=root/BASE.relative_to(ROOT)
 work=root/BUNDLE.relative_to(ROOT)
 anchor=datetime.datetime.now(ZoneInfo('America/Chicago')).date()
 with stage_approved_baseline(restored,image,database_image,account,baseline,work,anchor,
                              migration_sources=migration_sources) as (_,_,qualification,*_details):
  return qualification


def refresh(args):
 require(not args.apply or not args.as_of,'Live refresh always uses the current Chicago date')
 with (ROOT/'.git/dnr-deploy/deploy.lock').open('a') as lock:
  deployment_lock(lock)
  # In the CLI this is the first import of the checked-out operator, even
  # when cron started before a deployment finished.
  import test_account_baseline_refresh as operator
  return operator.refresh_locked(args)


def verify_deployed_operator(commit):
 record=json.loads((ROOT/'.git/dnr-deploy/current.json').read_text())
 require(record['outcome']=='success' and record['commit']==commit
         and subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()==commit,
         'Test Account and deployed release commits differ')
 # Older successful releases predate deployment receipts for the nightly job.
 if 'test_account_refresh' in record:
  installed=record['test_account_refresh']
  require(installed['commit']==commit and installed['code_sha256']==code_hash(),
          'Test Account refresh code differs from the qualified release')


def refresh_locked(args):
  # Capture the current date, identity and qualified images after any deployment wait.
  anchor=datetime.date.fromisoformat(args.as_of) if args.as_of else datetime.datetime.now(ZoneInfo('America/Chicago')).date()
  window=[month_shift(anchor,-3).isoformat(),month_shift(anchor,9).isoformat()]
  directory=ROOT/'var/accounts'/KEY;metadata=json.loads((directory/'deployment.json').read_text())
  assert metadata['account_key']==KEY and metadata['project']==PROJECT and metadata['mode']=='production'
  if args.apply:verify_deployed_operator(metadata['commit'])
  assert query(DB,"SELECT CONCAT(account_key,'/',name) FROM dnr.account_profile WHERE id=1")=='test-account/Test Account'
  web=inspect(WEB);image=web['Image'];database_image=inspect(DB)['Image']
  assert inspect(PRIMARY_WEB)['Image']==image,'Active production image parity failed'
  require(shutil.disk_usage(BUNDLE).free>2*1024**3,'Less than 2 GiB free for staging and verified backups')
  current_ledger=query(DB,MIGRATIONS_SQL);current_columns=query(DB,SCHEMA_COLUMNS_SQL)
  dc=saved_compose(directory,PROJECT,metadata); services=saved_active_services(directory)
  service_health(services);check_external_references()
  require(all(dict(e.split('=',1) for e in inspect(PROJECT+'-'+service+'-1')['Config']['Env']).get('DNR_MAIL_TRANSPORT')=='log' for service in ['web','mail-dispatch']),'Test Account outgoing mail must remain on the non-delivering log transport')
  policy_before=live_php(POLICY_CHECK)
  require(query(DB,"SELECT COUNT(*) FROM dnr.marketing_ses_settings WHERE enabled<>0 OR sending_enabled<>0 OR production_access<>0")=='0','Test Account SES must be disabled')
  require(query(DB,"SELECT COUNT(*) FROM dnr.marketing_ses_credentials WHERE credential_ciphertext<>''")=='0','Test Account SES must be unconfigured')
  primary_before=source_state(); protected_before=table_state(DB,PRESERVE)
  password=directory/'dnr_backup_password_file'
  with stage_approved_baseline(DB,image,database_image,directory,BASE,BUNDLE,anchor,policy_before=policy_before) as (
      staged,files,qualification,ownership,samples,message_monkey):
   remap=qualification['remap']
   schema_upgrade=qualification['schema_upgrade']
   message_monkey_validation=qualification['message_monkey']
   filecheck=qualification['files']

   if not args.apply:
    require(protected_before==table_state(DB,PRESERVE),'Live protected data changed during rehearsal')
    qualification['primary_business_unchanged']=source_state()==primary_before
    save_state('rehearsal.json',qualification)
    print(json.dumps(qualification,indent=2),flush=True)
    return
   # Replay only the verified fictional samples inside the existing restore transaction.
   api_time=datetime.datetime.fromisoformat(message_monkey['subsplash']['api_as_of'])
   sql=dump(staged,TABLES)+b'\n'+subsplash_api_sample_sql(api_time).encode()
   marketing_state=table_state(staged,MESSAGE_MONKEY_TABLES)
   media_state=table_state(staged,['media_posts','short_links','short_link_qr_images','short_link_stats','short_link_stats_archive'])
   settings_sql=message_monkey_settings_import_sql(staged)
   # Merge baseline/generated file inventory while preserving pre-existing metadata.
   file_sql=dump(staged,['stored_files']).replace(b'REPLACE INTO `stored_files`',b'INSERT IGNORE INTO `stored_files`')
   paused=[s for s in services if s not in ['web','account-control']]
   changed=False;receipt_written=False
   try:
    subprocess.run(dc+['stop',*paused],check=True,stdout=subprocess.DEVNULL,env=clean_environment())
    before=create_online_backup(DB,WEB,password,ROOT/'var/backups/test-account-demo-before',metadata['commit'],'nightly-pre-baseline-refresh')
    assert protected_before==table_state(DB,PRESERVE),'Users/settings changed during staging'
    require(query(DB,MIGRATIONS_SQL)==current_ledger and query(DB,SCHEMA_COLUMNS_SQL)==current_columns,'Live schema changed during staging')
    print('Fresh encrypted backup restored and verified; replacing only Test Account business records.',flush=True)
    volume=upload_volume(WEB)
    copy=['docker','run','--rm','--network','none','--mount','type=bind,src='+str(files)+',dst=/staged,readonly',
     '--mount','type=volume,src='+volume+',dst=/live','--entrypoint','sh',image,'-c',
     'for f in /staged/*; do k=${f##*/}; case "$k" in *[!a-f0-9]*) exit 1;; esac; '
     'test ${#k} -eq 64 || exit 1; if test -e "/live/$k"; then cmp -s "$f" "/live/$k" || exit 1; '
     'else cp "$f" "/live/$k" && chown 33:33 "/live/$k" && chmod 0640 "/live/$k" || exit 1; fi; done']
    subprocess.run(copy,check=True,stdout=subprocess.DEVNULL)
    reset=('SET FOREIGN_KEY_CHECKS=0; START TRANSACTION;\n'+''.join('DELETE FROM `'+t+'`;\n' for t in CLEAR_TABLES+list(reversed(TABLES)))).encode()
    final=reset+file_sql+sql+settings_sql+b'\nCOMMIT; SET FOREIGN_KEY_CHECKS=1;'
    changed=True
    subprocess.run(root_command(DB,'mysql','-uroot','dnr'),input=final,check=True,stdout=subprocess.DEVNULL)
    assert protected_before==table_state(DB,PRESERVE),'Protected live tables changed'
    require(query(DB,MIGRATIONS_SQL)==current_ledger and query(DB,SCHEMA_COLUMNS_SQL)==current_columns,'Refresh changed the live schema or migration ledger')
    owners=validate(DB,anchor,qualification['media'])
    require(table_state(DB,media_state)==media_state,'Media or short-link staged/live data mismatch')
    validate_message_monkey(DB,anchor,message_monkey['subsplash'])
    require(table_state(DB,MESSAGE_MONKEY_TABLES)==marketing_state,'MessageMonkey staged/live data mismatch')
    live_check=subprocess.check_output(['docker','exec','-i',WEB,'php','/dev/stdin'],input=CONSISTENCY_SOURCE.encode())
    assert sum(json.loads(live_check).values())==0
    require(live_php(POLICY_CHECK)==policy_before,'Live demo policy changed')
    after=create_online_backup(DB,WEB,password,ROOT/'var/backups/test-account-demo-pitstop',metadata['commit'],'nightly-refreshed-baseline')
    checks=json.loads((BASE/'SHA256SUMS.json').read_text())
    require(sha(BASE/'SHA256SUMS.json')==qualification['baseline_manifest_sha256']
            and all(sha(BASE/f)==h for f,h in checks.items()),'Immutable baseline changed')
    receipt={'account':KEY,'anchor':anchor.isoformat(),'window':window,'approved_baseline':str(BASE),
     'before_backup':before['backup_path'],'pitstop_backup':after['backup_path'],'restore_verified':True,'remap':remap,
     'ownership':ownership,'team_task_samples':samples,'media':qualification['media'],'message_monkey':message_monkey,'message_monkey_validation':message_monkey_validation,'active_task_owners':owners,'primary_business_unchanged':source_state()==primary_before,
     'users_other_settings_calendar_subscriptions_unchanged':True,'application_commit':metadata['commit'],'application_image':image,
     'code_sha256':qualification['code_sha256'],
     'baseline_unchanged':True,'schema_upgrade':schema_upgrade,'cleared_operational_tables':CLEAR_TABLES,'consistency':json.loads(live_check),'files':filecheck}
    save_state('latest-receipt.json',receipt)
    receipt_written=True
    print('Refresh and final encrypted snapshot verified.',flush=True)
   except Exception:
    if not changed:print('No live business records changed; resuming saved services.',flush=True)
    else:print('Live replacement occurred; check the retained backup and paused services before recovery.',flush=True)
    raise
   finally:
    if not changed or receipt_written:
     resume_services(dc,paused)
     service_health(services)
   print(json.dumps({k:receipt[k] for k in ['account','anchor','window','restore_verified','active_task_owners','primary_business_unchanged','users_other_settings_calendar_subscriptions_unchanged','baseline_unchanged']},indent=2),flush=True)
def main(argv=None):
 os.umask(0o077)
 require(__debug__,'Run without Python optimization; safety assertions must remain enabled')
 def interrupted(signum,frame):raise InterruptedError('Refresh interrupted by signal '+str(signum))
 signal.signal(signal.SIGTERM,interrupted)
 parser=argparse.ArgumentParser(description=__doc__)
 parser.add_argument('--apply',action='store_true',help='Replace live Test Account business data after isolated validation and backup')
 parser.add_argument('--as-of',help='Rehearsal date only; defaults to current America/Chicago date')
 args=parser.parse_args(argv)
 STATE.mkdir(mode=0o700,parents=True,exist_ok=True)
 with (STATE/'run.lock').open('a') as lock:
  try:
   wait_for_lock(lock,'Refresh overlap lock')
   refresh(args)
   if args.apply:save_state('status.json',{'ok':True,'completed_at':datetime.datetime.now(datetime.timezone.utc).isoformat()})
  except BaseException as error:
   if args.apply:save_state('status.json',{'ok':False,'failed_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'error':str(error)[:2000]})
   raise

if __name__=='__main__':main()

<?php
declare(strict_types=1);
require_once (getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src').'/audience_store.php';

$addressFixture=['label'=>'Address','field_type'=>'address','required'=>0,'options_json'=>'[]'];
$addressValue=audienceFieldValue($addressFixture,['address1'=>'10 Example Lane','address2'=>'','city'=>'Example City','region'=>'IL','postal_code'=>'60000','country'=>'USA']);
if($addressValue!=="10 Example Lane\n\nExample City\nIL\n60000\nUSA"||audienceFieldValue($addressFixture,$addressValue)!==$addressValue)throw new RuntimeException('Structured address must preserve empty parts and round-trip as text.');
if(audienceFieldValue($addressFixture,'Legacy imported address')!=='Legacy imported address')throw new RuntimeException('Legacy addresses must remain unchanged.');
function stageExpect(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function stageReject(callable $call):void{try{$call();}catch(InvalidArgumentException $expected){return;}throw new RuntimeException('Expected validation failure.');}
$parsed=audienceParseImport("\xEF\xBB\xBFEmail,Name,Note\nfirst@example.com,\"Rivéra, Avery\",\"Line 1\nLine 2\"\n");
stageExpect(count($parsed['rows'])===1&&$parsed['rows'][0][1]==='Rivéra, Avery'&&str_contains($parsed['rows'][0][2],"\n"),'Quoted UTF-8 CSV and embedded newlines');
stageExpect(audienceParseImport("Email\tName\nx@example.com\tName")['rows'][0][1]==='Name','Clipboard TSV');
stageReject(fn()=>audienceParseImport("Email\nx\0y"));
$catalog=audienceRuleCatalog([],[],[]);$attack="' OR 1=1 --";
[$sql,$values]=audienceCompileRules(['match'=>'all','rules'=>[['field'=>'email','operator'=>'contains','value'=>$attack]]],$catalog);
stageExpect(!str_contains($sql,$attack)&&$values===[$attack],'Rule values must be bound');
stageReject(fn()=>audienceCompileRules(['field'=>'email OR 1=1','operator'=>'is','value'=>'x'],$catalog));
stageReject(fn()=>audienceCompileRules(['field'=>'email','operator'=>'gt','value'=>'1'],$catalog));
stageReject(fn()=>audienceCompileRules(['match'=>'all','rules'=>array_fill(0,101,['field'=>'email','operator'=>'is','value'=>'a'])],$catalog));
$field=['label'=>'Date','field_type'=>'date','required'=>1,'options_json'=>'[]'];stageReject(fn()=>audienceFieldValue($field,'2026-02-30'));stageExpect(audienceFieldValue($field,'2024-02-29')==='2024-02-29','Date validation');
$importPermission=['id'=>10,'details_json'=>json_encode(['source_metadata'=>['OPTIN_TIME'=>'2024-01-23 09:59:00','SOURCE'=>'Admin Add']]),'created_at'=>'2026-10-16 20:00:00'];
$permissionPerson=['email_status'=>'subscribed','source'=>'Imported'];
$detail=audienceMarketingDetails($permissionPerson,null,$importPermission);
stageExpect($detail['date']==='Jan 23, 2024, 9:59 AM (timezone not recorded)'&&!str_ends_with($detail['datetime'],'Z')&&$detail['source']==='Admin Add','Imported permission retains source date and labels its unknown timezone');
$zeroPermission=$importPermission;$zeroPermission['details_json']=json_encode(['source_metadata'=>['OPTIN_TIME'=>'0000-00-00 00:00:00']]);
stageExpect(audienceMarketingDetails($permissionPerson,null,$zeroPermission)['date']==='','Import time is not substituted for missing consent evidence');
$nativePermission=['id'=>11,'details_json'=>json_encode(['to'=>'subscribed']),'created_at'=>'2026-10-16 20:00:00'];
stageExpect(audienceMarketingDetails($permissionPerson,$nativePermission,$importPermission)['date']==='Oct 16, 2026, 8:00 PM UTC','Later native subscription transition takes precedence over imported history');
$originalDisplayTimezone=$_SESSION['display_timezone']??null;
$_SESSION['display_timezone']='America/Chicago';
stageExpect(audienceMarketingDetails($permissionPerson,null,$importPermission)===$detail,'A selected timezone must not convert imported consent with an unknown source timezone');
stageExpect(audienceMarketingDetails($permissionPerson,$nativePermission,$importPermission)['date']==='Oct 16, 2026, 3:00 PM CDT','Native consent timestamps use the selected display timezone');
if($originalDisplayTimezone===null)unset($_SESSION['display_timezone']);else $_SESSION['display_timezone']=$originalDisplayTimezone;
$listNames=['News | Events','A "quoted" name','Rivéra, Avery','0',"Two\nlines"];
stageExpect(audienceParseListCell(audienceListCell($listNames))===$listNames,'List cells preserve separators, quotes, Unicode, zero and newlines');
stageExpect(audienceParseListCell('News | Events')===['News','Events'],'Legacy pipe-separated imports remain supported');
stageExpect(audienceFieldValue(['label'=>'Choices','field_type'=>'checkboxes','required'=>0,'options_json'=>json_encode($listNames)],audienceListCell($listNames))===$listNames,'Checkbox fields round-trip quoted choices');
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable'){echo "Stage 1b pure validation passed; storage checks require a disposable database.\n";exit;}
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli(getenv('DB_HOST')?:'127.0.0.1',getenv('MYSQL_USER')?:'root',getenv('MYSQL_PASSWORD_FILE')?trim(file_get_contents(getenv('MYSQL_PASSWORD_FILE'))):(getenv('MYSQL_PASSWORD')?:''),getenv('AUDIENCE_TEST_DATABASE')?:'dnr');$db->set_charset('utf8mb4');
$db->execute_query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Other audience',JSON_OBJECT())");$other=(int)$db->insert_id;
$a=new AudienceStore($db,1,1,'Test operator');$b=new AudienceStore($db,$other,1,'Test operator');
$tag=$a->saveTag('Friends, local',0,0);$bt=$b->saveTag('Other tag',0,0);
$group=$a->saveGroup(['name'=>'Interests','display_type'=>'checkboxes','options'=>[['name'=>'News'],['name'=>'Events']]],0,0);$option=(int)$a->groups()[0]['options'][0]['id'];
$fieldId=$a->saveField(['label'=>'Score','merge_tag'=>'SCORE','field_type'=>'number'],0,0);
$base=['email'=>'same@example.com','email_status'=>'non-subscribed','first_name'=>'Avery','last_name'=>'Rivera','tag_ids'=>[$tag],'group_ids'=>[$option],'custom'=>[$fieldId=>'10']];
$id=$a->savePerson($base);$bid=$b->savePerson(array_replace($base,['tag_ids'=>[],'group_ids'=>[],'custom'=>[]]));stageExpect($id!==$bid,'Identical email can belong to independent audiences');
stageReject(fn()=>$a->person($bid));stageReject(fn()=>$a->savePerson(array_replace($base,['email'=>'foreign@example.com','tag_ids'=>[$bt]])));stageReject(fn()=>$a->savePerson($base,$id,99));
$tree=['match'=>'all','rules'=>[['match'=>'any','rules'=>[['field'=>'custom:'.$fieldId,'operator'=>'gt','value'=>'9'],['field'=>'email','operator'=>'contains','value'=>'absent']]],['field'=>'tags','operator'=>'all','value'=>[$tag]],['field'=>'groups','operator'=>'any','value'=>[$option]]]];
[$where,$params]=$a->where(audienceListFilters([]),$tree);stageExpect(count($a->all("SELECT c.id FROM marketing_contacts c WHERE $where",$params))===1,'Nested typed segments and group/tag membership');
$segment=$a->saveSegment('Engaged connections',$tree,0,0);stageReject(fn()=>$b->saveSegment('bad',$tree,0,0));
$a->saveNote($id,'First attributed note',0,0);$person=$a->person($id);stageExpect((int)$person['version']===2,'Notes invalidate stale profile edits');
$a->savePerson(array_replace($base,['source'=>'Forged origin','email_status'=>'subscribed','consent_note'=>'Paper signup today']),$id,2);stageExpect($a->person($id)['source']==='Manual Entry','Acquisition source is immutable');
$a->mutatePerson($id,3,'unsubscribe');
$csv=audienceParseImport("Email,Name,Score,Tags\nsame@example.com,Updated,12,Imported\nnew@example.com,New,20,Imported\nbad-email,Wrong,7,Imported\n");$job=$a->createImport($csv,'Fixture import');
$settings=['mapping'=>['email','first_name','custom:'.$fieldId,'tags'],'import_status'=>'subscribed','consent_note'=>'Signed signup forms','permission_confirmed'=>'1','update_existing'=>'1'];
stageReject(fn()=>$a->configureImport($job,array_replace($settings,['permission_confirmed'=>'']),true));$a->configureImport($job,$settings,true);
$a->processJob($job,1);$a->processJob($job,1);$done=$a->processJob($job,1);$again=$a->processJob($job,1);
stageExpect($done['state']==='complete'&&(int)$done['added']===1&&(int)$done['updated']===1&&(int)$done['errors']===1&&$again['processed']===$done['processed'],'Chunk resume/results and idempotence');
stageExpect($a->person($id)['email_status']==='unsubscribed','Import never resubscribes opted-out connection');
stageReject(fn()=>$b->job($job));
$export=$a->queueSelection('export','All connections',$a->where(audienceListFilters([])));
try{
$beforeExport=$a->person($id);$a->savePerson(array_replace($beforeExport,['first_name'=>'Changed after snapshot']),$id,(int)$beforeExport['version']);$a->processJob($export);stageExpect((int)$a->job($export)['updated']===2,'Export has matching selected connections');
$exported=$a->one("SELECT result_json FROM marketing_job_items WHERE job_id=? AND contact_id=?",[$export,$id]);$savedRecord=audienceJson($exported['result_json']);$record=array_combine(audienceExportHeaders($a->job($export)['params'],$savedRecord['status']),$savedRecord['row']);stageExpect($record['First Name']==='Updated'&&$savedRecord['status']==='unsubscribed'&&$record['Score']==='12'&&str_contains($record['TAGS'],'Friends, local'),'Export freezes status, custom fields and tags in Mailchimp columns');
$undone=$a->undoImport($job);stageExpect($undone['undone']===1&&$a->person($id)['first_name']==='Changed after snapshot','Undo archives new members but does not revert updated existing connections');
$person=$a->person($id);$a->mutatePerson($id,(int)$person['version'],'delete');stageReject(fn()=>$a->person($id));stageReject(fn()=>$a->savePerson($base));
stageExpect($a->one('SELECT COUNT(*) n FROM marketing_notes WHERE contact_id=?',[$id])['n']==0,'Deletion removes private notes');
stageExpect($a->one('SELECT COUNT(*) n FROM marketing_job_items WHERE contact_id=? AND result_json IS NOT NULL',[$id])['n']==0,'Deletion removes exported personal data');
stageExpect($b->person($bid)['email']==='same@example.com','Deletion stays in its audience');
}finally{
    // This snapshot fixture has no authenticated export actor. Retire only its
    // job, including the archive requeued by erasure, before later worker tests.
    $db->execute_query("UPDATE marketing_jobs
        SET state=IF(state IN ('draft','queued','processing'),'cancelled',state),
            params_json=JSON_SET(params_json,'$.history_deleted',true)
        WHERE id=? AND audience_id=? AND job_type='export'",[$export,$a->audienceId]);
}
$g=$a->saveGroup(['name'=>'Temporary choices','display_type'=>'checkboxes','options'=>[['name'=>'One'],['name'=>'Two']]],0,0);
$groupData=array_values(array_filter($a->groups(),fn($row)=>(int)$row['id']===$g))[0];
$probe=$a->savePerson(['email'=>'group-check@example.test','email_status'=>'non-subscribed','group_ids'=>[(int)$groupData['options'][0]['id']]]);
$a->deleteGroup($g,1);stageExpect($a->person($probe)['group_ids']===[]&&(int)$a->person($probe)['version']===2,'Group deletion updates memberships and optimistic versions');
$choiceField=$a->saveField(['label'=>'Choice','merge_tag'=>'CHOICE','field_type'=>'dropdown','options_text'=>"One\nTwo"],0,0);
$p=$a->person($probe);$a->savePerson(array_replace($p,['custom'=>[$choiceField=>'Two']]),$probe,(int)$p['version']);
stageReject(fn()=>$a->saveField(['label'=>'Choice','merge_tag'=>'CHOICE','field_type'=>'dropdown','options_text'=>'One'],$choiceField,1));
$bulkOne=$a->saveTag('Bulk one',0,0);$bulkTwo=$a->saveTag('Bulk two',0,0);
$bulkPerson=$a->savePerson(['email'=>'bulk-definitions@example.test','email_status'=>'non-subscribed','tag_ids'=>[$bulkOne,$bulkTwo]]);
stageReject(fn()=>$a->deleteSelectedDefinitions('tags',[$bulkOne,$bulkTwo],[$bulkOne=>1,$bulkTwo=>99]));
stageExpect(count($a->person($bulkPerson)['tag_ids'])===2,'Stale bulk selection rolls back all memberships');
stageReject(fn()=>$a->deleteSelectedDefinitions('tags',[$bulkOne,$bt],[$bulkOne=>1,$bt=>1]));
stageExpect(count($a->person($bulkPerson)['tag_ids'])===2,'Foreign selection leaves local tags intact');
stageExpect($a->deleteSelectedDefinitions('tags',[$bulkOne,$bulkTwo],[$bulkOne=>1,$bulkTwo=>1])===2&&$a->person($bulkPerson)['tag_ids']===[],'Bulk tag deletion preserves Connections');
$bulkSegment=$a->saveSegment('Bulk segment',['match'=>'all','rules'=>[]],0,0);
stageReject(fn()=>$a->deleteSelectedDefinitions('segments',[$bulkSegment],[$bulkSegment=>9]));
stageExpect($a->deleteSelectedDefinitions('segments',[$bulkSegment],[$bulkSegment=>1])===1,'Versioned bulk segment deletion');
$oddTag=$a->saveTag('News | "updates"',0,0);
$oddPerson=$a->savePerson(['email'=>'quoted-list@example.test','email_status'=>'non-subscribed','tag_ids'=>[$oddTag]]);
$exported=$a->exportPerson($a->person($oddPerson),['fields'=>$a->fields(),'tag_names'=>array_column($a->tags(),'name','id'),'group_names'=>$a->catalog()['groups']['options']]);
$stream=fopen('php://temp','w+');fputcsv($stream,['Email','Tags'],',','"','');fputcsv($stream,['round-trip@example.test',$exported['Tags']],',','"','');rewind($stream);$parsed=audienceParseImport(stream_get_contents($stream));fclose($stream);
$roundJob=$a->createImport($parsed,'Quoted-list round trip');$a->configureImport($roundJob,['mapping'=>['email','tags'],'import_status'=>'non-subscribed'],true);$result=$a->processJob($roundJob);
$roundPerson=$a->one('SELECT id FROM marketing_contacts WHERE audience_id=1 AND email=?',['round-trip@example.test']);
stageExpect((int)$result['errors']===0&&$a->person((int)$roundPerson['id'])['tag_ids']===[$oddTag],'Export/import retains a literal pipe-and-quote tag as one tag');
$addressId=$a->saveField(['label'=>'Postal address','merge_tag'=>'POSTAL','field_type'=>'address'],0,0);
$addressPerson=$a->savePerson(['email'=>'address@example.test','email_status'=>'non-subscribed','custom'=>[$addressId=>['address1'=>'10 Example Lane','city'=>'Example City','region'=>'IL','postal_code'=>'60000','country'=>'USA']]]);
stageExpect($a->person($addressPerson)['custom'][$addressId]===$addressValue,'Structured addresses use existing scalar storage');
$addressExport=$a->exportPerson($a->person($addressPerson),['fields'=>$a->fields(),'tag_names'=>[],'group_names'=>[]]);
stageExpect($addressExport['Postal address (POSTAL)']===$addressValue,'Address export preserves blank component lines');
// A separate audience keeps the duplicate/blank-field matrix independent of
// the export counts and contact mutations above.
$db->execute_query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Import regression matrix',JSON_OBJECT())");
$matrix=new AudienceStore($db,(int)$db->insert_id,1,'Test operator');
$existing=$matrix->savePerson(['email'=>'duplicate@example.test','first_name'=>'Original','last_name'=>'Keep me','email_status'=>'non-subscribed']);
$importMatrix=static function(string $csv,bool $update)use($matrix):array{
    $job=$matrix->createImport(audienceParseImport($csv),'Duplicate handling');
    $matrix->configureImport($job,['mapping'=>['email','first_name'],'import_status'=>'non-subscribed','update_existing'=>$update?'1':''],true);
    return $matrix->processJob($job);
};
$skipped=$importMatrix("Email,First name\n DUPLICATE@example.test ,Replacement\n",false);
stageExpect((int)$skipped['skipped']===1&&$matrix->person($existing)['first_name']==='Original','Skip existing matches normalized email and preserves the profile');
$updated=$importMatrix("Email,First name\n DUPLICATE@example.test ,Updated\nduplicate@example.test,Second value\n",true);
stageExpect((int)$updated['updated']===1&&(int)$updated['skipped']===1&&$matrix->person($existing)['first_name']==='Updated','Update existing applies the first occurrence once and skips repeated rows');
stageExpect($matrix->person($existing)['last_name']==='Keep me','Unmapped fields survive an update');
$importMatrix("Email,First name\nduplicate@example.test,\n",true);
stageExpect($matrix->person($existing)['first_name']===''&&$matrix->person($existing)['last_name']==='Keep me','Mapped blank values clear only the mapped field');
$added=$importMatrix("Email,First name\nnew-duplicate@example.test,First\nNEW-DUPLICATE@example.test,Second\n",false);
stageExpect((int)$added['added']===1&&(int)$added['skipped']===1,'Repeated new email creates only one connection');
echo "Stage 1b storage passed: audience isolation, custom fields, groups/tags, nested rules, concurrency, notes, permission-safe import, duplicate and blank-field matrix, resumable jobs, exports, undo and deletion.\n";

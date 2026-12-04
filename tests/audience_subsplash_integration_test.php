<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Subsplash integration tests require a disposable database.\n");
require_once __DIR__.'/audience_subsplash_test.php';
$source=getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src';require_once $source.'/bootstrap.php';require_once $source.'/audience_subsplash_worker.php';
$db=applicationDatabaseConnection();$suffix=bin2hex(random_bytes(4));
$db->execute_query('INSERT INTO marketing_audiences (name,settings_json) VALUES (?,?)',['Subsplash '.$suffix,'{}']);
$s=new AudienceStore($db,(int)$db->insert_id,0,'Subsplash fixture');
$settings=subsplashSettings($s);$secret=bin2hex(random_bytes(32));
$input=['version'=>$settings['version'],'org_key'=>'TEST0001','client_id'=>subsplashFixtureId(999),'client_secret'=>$secret,'interval_minutes'=>60];
subsplashReject(fn()=>subsplashSaveSettings($s,$input+['enabled'=>1,'replace_history'=>'1']));
subsplashSaveSettings($s,$input);
$stored=subsplashSettings($s);subsplashExpect(!str_contains($stored['credential_ciphertext'],$secret),'Only encrypted credentials stored.');
subsplashExpect(json_decode(Dnr\Security\ApplicationKey::open($stored['credential_ciphertext']),true)['secret']===$secret,'Stored secret decrypts with application key.');
$ids=[];$profiles=[];$gifts=[];$expected=[];
foreach (['subscribed','unsubscribed','pending','cleaned','non-subscribed'] as $i=>$status) {
    $email="sync-$i-$suffix@example.invalid";$id=$s->savePerson(['email'=>$email,'first_name'=>'Preserved','email_status'=>'non-subscribed']);$ids[]=$id;
    $s->write('UPDATE marketing_contacts SET email_status=?,is_archived=1 WHERE id=?',[$status,$id]);
    $expected[$id]=$s->one('SELECT email,first_name,email_status,is_archived,custom_json FROM marketing_contacts WHERE id=?',[$id]);
    $profiles[subsplashFixtureId($i+1)]=['id'=>subsplashFixtureId($i+1),'org_key'=>'TEST0001','email'=>$email,'first_name'=>'Source name','last_name'=>'Donor','status'=>'active'];
}
$profiles[subsplashFixtureId(6)]=['id'=>subsplashFixtureId(6),'org_key'=>'TEST0001','email'=>"new-$suffix@example.invalid",'first_name'=>'New','last_name'=>'Donor','status'=>'active'];
$profiles[subsplashFixtureId(7)]=['id'=>subsplashFixtureId(7),'org_key'=>'TEST0001','status'=>'active'];
for($n=1;$n<=103;$n++)$gifts[]=subsplashFixtureGift($n,1+($n%7));
$gifts[]=array_replace(subsplashFixtureGift(104),['status'=>'pending']);
$s->saveDonation($ids[0],['amount'=>'999.00','donated_at'=>'2026-01-01']);
$original=$s->all('SELECT * FROM marketing_donations WHERE contact_id=?',[$ids[0]]);
$s->write('INSERT INTO marketing_audiences (name,settings_json) VALUES (?,?)',['Isolation '.$suffix,'{}']);$otherId=(int)$db->insert_id;
$other=new AudienceStore($db,$otherId,0,'Isolation');$otherPerson=$other->savePerson(['email'=>"other-$suffix@example.invalid",'email_status'=>'non-subscribed']);$other->saveDonation($otherPerson,['amount'=>'5.00','donated_at'=>'2026-01-01']);
$backup=['account_key'=>currentAccountKey(),'sha256'=>hash('sha256','disposable-backup'),'expires_at'=>time()+3600];
$input['version']=$stored['version'];$input['client_secret']='';$input['enabled']=1;$input['replace_history']='1';subsplashSaveSettings($s,$input,$backup);
$fail=false;$pauseDuringRequest=false;
$transport=static function(string $url,?string $body,array $headers)use(&$gifts,&$profiles,&$fail,&$pauseDuringRequest,$s):array {
    if($body!==null)return ['status'=>200,'body'=>'{"access_token":"fixture-access","expires_in":3600}'];
    parse_str((string)parse_url($url,PHP_URL_QUERY),$q);
    subsplashExpect(($q['filter']['org_key']??'')==='TEST0001','Every resource request is organization-scoped.');
    if($pauseDuringRequest){$pauseDuringRequest=false;$settings=subsplashSettings($s);subsplashSaveSettings($s,['version'=>$settings['version'],'org_key'=>'TEST0001','client_id'=>subsplashFixtureId(999),'interval_minutes'=>60]);}
    if(str_contains($url,'/people/')){$kind='profiles';$rows=isset($q['filter']['id'])?array_values(array_filter($profiles,fn($p)=>$p['id']===$q['filter']['id'])):array_slice(array_values($profiles),0,1);$total=isset($q['filter']['id'])?count($rows):count($profiles);}
    else {if($fail && (int)$q['page']['number']===2)return ['status'=>500,'body'=>'private failure'];$kind='donations';$size=(int)$q['page']['size'];$source=($q['filter']['hidden']??'false')==='true'?[]:$gifts;$rows=array_slice($source,((int)$q['page']['number']-1)*$size,$size);$total=count($source);}
    return ['status'=>200,'body'=>json_encode(['_embedded'=>[$kind=>$rows],'total'=>$total,'count'=>count($rows)],JSON_THROW_ON_ERROR)];
};
$fail=true;processSubsplashSync($db,$transport);processSubsplashSync($db,$transport);
subsplashExpect($s->all('SELECT * FROM marketing_donations WHERE contact_id=?',[$ids[0]])===$original,'A failed second page never clears history.');
subsplashExpect(!$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(6)]['email']]),'Failed downloads do not create donor contacts.');
subsplashExpect(subsplashSettings($s)['last_error']!=='','Failure is visible in settings.');
$fail=false;subsplashQueue($s,false);
$finish=static function()use($db,$s,$transport):void {for($n=0;$n<30;$n++){processSubsplashSync($db,$transport);$state=subsplashSettings($s);if($state['last_error']!=='')throw new RuntimeException($state['last_error']);if($state['phase']==='idle' && $state['last_success_at'])return;}throw new RuntimeException('Sync did not finish.');};
$finish();
foreach($expected as $id=>$person)subsplashExpect($s->one('SELECT email,first_name,email_status,is_archived,custom_json FROM marketing_contacts WHERE id=?',[$id])===$person,'All five email states, archive flags and contact details are preserved.');
subsplashExpect($s->givingSummary($ids[0])['amount']!=='999.00','First sync replaces prior imported history.');
$new=$s->one('SELECT id,email_status FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(6)]['email']]);subsplashExpect($new['email_status']==='non-subscribed','New donors are Non-Subscribed.');
subsplashExpect($other->givingSummary($otherPerson)['amount']==='5.00','Other audiences remain untouched.');
$total=(int)$s->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?',[$s->audienceId])['n'];
subsplashExpect($total===89,'Distinct source IDs with identical date/amount are retained; missing-email and pending gifts excluded.');
subsplashQueue($s,false);$finish();subsplashExpect((int)$s->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?',[$s->audienceId])['n']===$total,'Repeated full sync is idempotent.');
subsplashReject(fn()=>$s->saveDonation($ids[0],['amount'=>'1.00','donated_at'=>'2026-01-01']));
$gift=$s->one('SELECT * FROM marketing_donations WHERE contact_id=? LIMIT 1',[$ids[0]]);subsplashReject(fn()=>$s->deleteDonation($ids[0],(int)$gift['id'],(int)$gift['version']));
$s->mutatePerson($ids[1],(int)$s->person($ids[1])['version'],'delete');
$gifts[0]['status']='refunded';$profiles[subsplashFixtureId(2)]['email']="changed-$suffix@example.invalid";
$profiles[subsplashFixtureId(1)]['email']="changed-existing-$suffix@example.invalid";
subsplashQueue($s,false);$finish();
subsplashExpect(!$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(2)]['email']]),'Deleted donors cannot be recreated even after their source email changes.');
subsplashExpect((int)$s->one('SELECT COUNT(*) n FROM marketing_donations WHERE contact_id=?',[$ids[1]])['n']===0,'Deleted donor gifts stay deleted.');
subsplashExpect($s->person($ids[0])['email']===$expected[$ids[0]]['email'],'Stable IDs preserve local email after source changes.');
$before=$s->givingSummary($ids[0]);$pauseDuringRequest=true;subsplashQueue($s,false);processSubsplashSync($db,$transport);
subsplashExpect(!subsplashSettings($s)['enabled'] && $s->givingSummary($ids[0])===$before,'In-flight responses cannot override a settings change.');
subsplashReject(fn()=>$s->saveDonation($ids[0],['amount'=>'1.00','donated_at'=>'2026-01-01']));
subsplashQueue($s,true);processSubsplashSync($db,$transport);processSubsplashSync($db,$transport);subsplashExpect(subsplashSettings($s)['last_test_at']!==null,'Connection test checks both resource permissions while paused.');
putenv('DNR_ACCOUNTS_ENABLED=1');putenv('DNR_ACCOUNT_KEY=test-account');subsplashExpect(processSubsplashSync($db,fn()=>throw new RuntimeException('No demo API calls'))===0,'Test Account never accesses Subsplash.');putenv('DNR_ACCOUNTS_ENABLED=0');
echo "Subsplash scheduled sync, replacement safety, consent, isolation, identity and retry integration passed.\n";

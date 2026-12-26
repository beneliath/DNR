<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Daily summary checks require a disposable database.\n");
$source=getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src';require_once $source.'/bootstrap.php';require_once $source.'/audience_notification_runtime.php';require_once $source.'/audience_delivery_lifecycle.php';
$db=applicationDatabaseConnection();$store=new AudienceStore($db,1,0,'Daily summary qualification');$checks=0;
$expect=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);++$checks;};
foreach([
    ['2026-10-29 04:10:59','2026-10-28 04:11:00'],
    ['2026-10-29 04:11:00','2026-10-29 04:11:00'],
    ['2026-10-29 05:00:00','2026-10-29 04:11:00'],
    ['2026-11-02 05:10:59','2026-11-01 04:11:00'],
    ['2026-11-02 05:11:00','2026-11-02 05:11:00'],
    ['2027-03-15 04:10:59','2027-03-14 05:11:00'],
    ['2027-03-15 04:11:00','2027-03-15 04:11:00'],
]as[$now,$due])$expect(gmdate('Y-m-d H:i:s',audienceDailySummaryDue(strtotime($now.' UTC')))===$due,'23:11 Chicago slot, midnight and DST boundary: '.$now);
$oldAudience=$store->one('SELECT * FROM marketing_audiences WHERE id=1');$oldSettings=audienceJson($oldAudience['settings_json']);$oldState=$store->one('SELECT * FROM marketing_audience_notification_state WHERE audience_id=1');$oldSes=$store->sesSettings();
$oldQueued=$store->all("SELECT id,next_attempt_at FROM marketing_service_mail WHERE state='queued'");
foreach($oldQueued as$row)$store->write('UPDATE marketing_service_mail SET next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY) WHERE id=?',[$row['id']]);
$suffix=bin2hex(random_bytes(6));$email='daily-summary-'.$suffix.'@example.test';$actor=0;$person=0;$confirmed=0;$waiting=0;
try{
    $db->execute_query("INSERT INTO users(username,password,role,account_status,email,email_verified_at) VALUES (?,?,'admin','active',?,UTC_TIMESTAMP())",['daily-summary-'.$suffix,password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT),$email]);$actor=(int)$db->insert_id;
    $store=new AudienceStore($db,1,$actor,'Daily summary qualification');
    // Isolate the fixture's original observation point from other suites.
    $initial=$oldSettings;unset($initial['subscriber_notifications']);$store->write('UPDATE marketing_audiences SET settings_json=? WHERE id=1',[json_encode($initial,JSON_THROW_ON_ERROR)]);
    $input=['name'=>$oldAudience['name'],'from_name'=>'Fixture','from_email'=>'sender@example.test','default_subject'=>'Fixture','permission_reminder'=>'Fixture','mailing_address'=>'Fixture','notifications_present'=>'1','signup_emails'=>'','unsubscribe_emails'=>'','digest_emails'=>$email,'in_app_digest'=>'1'];
    $save=static function(array $values)use($store):array{$version=(int)$store->one('SELECT version FROM marketing_audiences WHERE id=1')['version'];$store->saveAudienceDefaults($values,$version);return audienceJson($store->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json'])['subscriber_notifications'];};
    $prefs=$save($input);$baseline=$prefs['digest_start_event'];
    $store->write("UPDATE marketing_ses_settings SET enabled=1,from_email='sender@example.test',access_key_tail='TEST',check_state='ready',checked_at=UTC_TIMESTAMP(),production_access=1,sending_enabled=1,max_daily=1000,max_rate=1000,subscription_arn='fixture-confirmed' WHERE audience_id=1");
    $day='2025-11-18';$first=strtotime('2025-11-19 05:11:00 UTC');$before=$first-1;$marker=gmdate('Y-m-d',audienceDailySummaryDue($before));
    $store->write('INSERT INTO marketing_audience_notification_state(audience_id,generation,event_cursor,digest_day) VALUES (1,?,?,?) ON DUPLICATE KEY UPDATE generation=VALUES(generation),event_cursor=VALUES(event_cursor),digest_day=VALUES(digest_day)',[$prefs['generation'],$prefs['start_event'],$marker]);
    $jobs=static fn()=>$store->all("SELECT * FROM marketing_service_mail WHERE audience_id=1 AND kind='audience-alert' AND actor_id=? ORDER BY id",[$actor]);
    $message=static fn(array $job)=>audienceJson(\Dnr\Security\ApplicationKey::open($job['payload_ciphertext']))['message'];
    $last=static function()use($jobs):array{$rows=$jobs();return $rows[array_key_last($rows)];};
    $checkpoint=static fn()=>$store->one('SELECT digest_day FROM marketing_audience_notification_state WHERE audience_id=1')['digest_day'];
    $expect(queueAudienceChangeAlerts($db,100,$before)===0&&$jobs()===[],'No daily summary before 23:11');
    $expect(queueAudienceChangeAlerts($db,100,$first)===1,'A quiet day queues a summary at 23:11');
    $quiet=$last();
    $beforeCounts=$store->connectionCounts();
    $db->begin_transaction();
    try {
        foreach (['subscribed','unsubscribed','non-subscribed','cleaned','pending','subscribed','cleaned','subscribed'] as $i=>$status) {
            $db->execute_query("INSERT INTO marketing_contacts(audience_id,email,notes,custom_json,email_status,is_archived,deleted_at)
                VALUES (1,?,'',JSON_OBJECT(),?,?,IF(?,UTC_TIMESTAMP(),NULL))",
                ["summary-status-$i-$suffix@example.test",$status,(int)in_array($i,[5,6],true),(int)($i===7)]);
        }
        $db->query("INSERT INTO marketing_contacts(audience_id,email,notes,custom_json,email_status)
            VALUES (1,NULL,'',JSON_OBJECT(),'no_email_address')");
        $totals = $store->connectionCounts();
        $snapshot = audienceChangeAlertReady($db,$message($quiet));
        foreach (['total'=>['Total Connections',3], 'subscribed'=>['Subscribed',1], 'unsubscribed'=>['Unsubscribed',1],
            'non_subscribed'=>['Non-Subscribed',1], 'no_email_address'=>['No Email Address',1],
            'cleaned'=>['Total Cleaned',1], 'archived'=>['Total Archived',2]] as $key=>[$label,$change]) {
            $expected=number_format($beforeCounts[$key]+$change);
            $expect($totals[$key]===$beforeCounts[$key]+$change && str_contains($snapshot['text'],$label.' · '.$expected)
                && preg_match('~>'.preg_quote($label,'~').'</td>\s*<td[^>]*>'.$expected.'</td>~',$snapshot['html'])===1, 'Both summary formats include '.$label);
        }
    } finally {
        $db->rollback();
    }
    $quietMessage=audienceChangeAlertReady($db,$message($quiet));
    $expect(str_contains($quietMessage['text'],'0 subscriptions · 0 pending sign-ups · 0 unsubscribes')&&str_contains($quietMessage['html'],'No pending sign-ups.'),'Quiet-day email explicitly reports all three empty categories');
    foreach (['text','html'] as $part) $expect(!str_contains($quietMessage[$part],'Current IP Estimate')&&!str_contains($quietMessage[$part],'IP Geolocation by DB-IP'),'Quiet days omit location estimates and attribution in '.$part);
    foreach (['text','html'] as $part) {
        $expect(str_contains($quietMessage[$part],'Reporting window (Chicago time)')
            &&str_contains($quietMessage[$part],'Nov 17, 2025, 11:11 PM CST to Nov 18, 2025, 11:11 PM CST'),
            'The summary shows the 24 hours ending at 23:11 Chicago time in '.$part);
    }
    foreach ([
        ['2026-11-02 05:11:00', 'Nov 1, 2026, 12:11 AM CDT to Nov 1, 2026, 11:11 PM CST'],
        ['2027-03-15 04:11:00', 'Mar 13, 2027, 10:11 PM CST to Mar 14, 2027, 11:11 PM CDT'],
    ] as [$endUtc,$expectedWindow]) {
        $dst=$message($quiet);$dst['audience_notice']['window_end']=strtotime($endUtc.' UTC');
        $expect(str_contains(audienceChangeAlertReady($db,$dst)['text'],$expectedWindow),
            'The window is 24 elapsed hours across the Chicago clock change at '.$endUtc);
    }
    $header=new DOMDocument();@$header->loadHTML($quietMessage['html']);
    $logos=$header->getElementsByTagName('img');
    $expect($logos->length===1&&$logos->item(0)->getAttribute('src')===emailBrandLogoUrl()
        &&!str_contains($quietMessage['html'],'audience-logo-email.png')
        &&str_contains($quietMessage['html'],'MessageMonkey'),'The header keeps the MessageMonkey name with only the MOED logo');
    $legacy=$message($quiet);unset($legacy['audience_notice']['window_end']);
    $legacy['audience_notice']['day']=$day;
    $legacyMessage=audienceChangeAlertReady($db,$legacy);
    $expect(str_contains($legacyMessage['text'],'Nov 17, 2025, 6:00 PM CST to Nov 18, 2025, 6:00 PM CST'),'An already queued UTC-day summary preserves its window and displays it in Chicago time');
    unset($legacy['audience_notice']['day'],$legacy['audience_notice']['start_event']);
    $legacy['text']="Former audience\nAudience changes for ".$day." (UTC): 0 subscriptions, 0 unsubscribes.\n";
    $expect(audienceChangeAlertReady($db,$legacy)['html']===$legacyMessage['html'],'A legacy plain-text heading preserves the same original UTC window');
    $expect(queueAudienceChangeAlerts($db,100,$first+60)===0&&count($jobs())===1,'Repeated passes do not duplicate a daily email');
    $changed=$input;$changed['in_app_signup']='1';$prefs=$save($changed);
    audienceChangeAlertReady($db,$quietMessage);$expect(true,'An unrelated preference edit does not invalidate a prepared daily summary');
    $expect(queueAudienceChangeAlerts($db,100,$first+120)===0&&$checkpoint()===gmdate('Y-m-d',$first),'A new preference generation preserves the daily checkpoint');
    // Exercise the real service-mail worker with a controlled callback, never SES.
    $makeDeliverable=static fn(int $id)=>$store->write('UPDATE marketing_service_mail SET next_attempt_at=UTC_TIMESTAMP(),expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id=?',[$id]);
    $makeDeliverable((int)$quiet['id']);$delivered=[];
    $capture=static function(array $outgoing,string $kind)use(&$delivered,$email):string{if($kind!=='audience-alert'||$outgoing['email']!==$email)throw new RuntimeException('Unexpected outgoing fixture.');$delivered[]=$outgoing;return 'accepted';};
    processAudienceServiceMail($db,5,$capture);
    $expect(count($delivered)===1&&$delivered[0]['html']===$quietMessage['html']&&$store->one('SELECT state FROM marketing_service_mail WHERE id=?',[$quiet['id']])['state']==='accepted','The worker delivers the rendered HTML summary');
    $addressField=$store->saveField(['label'=>'Summary address','merge_tag'=>'ADDR'.strtoupper($suffix),'field_type'=>'address'],0,0);
    $person=$store->savePerson(['email'=>'summary-contact-'.$suffix.'@example.test','first_name'=>'Avery','last_name'=>'O\'Neil & Lee','email_status'=>'non-subscribed',
        'custom'=>[$addressField=>['address1'=>'Private Street','city'=>'Evanston','region'=>'IL']]]);
    $unnamed=$store->savePerson(['email'=>'unnamed-'.$suffix.'@example.test','first_name'=>'private@example.test','email_status'=>'non-subscribed']);
    $confirmed=$store->savePerson(['email'=>'confirmed-'.$suffix.'@example.test','first_name'=>'Casey','email_status'=>'non-subscribed']);
    $waiting=$store->savePerson(['email'=>'waiting-'.$suffix.'@example.test','first_name'=>'Jordan','email_status'=>'non-subscribed',
        'custom'=>[$addressField=>['address1'=>'Private Street','city'=>'Oak Park','region'=>'IL']]]);
    $eventDay=gmdate('Y-m-d',$first);
    $second=$first+86400;
    $nextDay=gmdate('Y-m-d',$second);
    $event=static function(int $id,string $type,array $detail,string $time,?string $day=null)use($store,$eventDay):void{
        $store->write('INSERT INTO marketing_contact_events(contact_id,event_type,details_json,actor_label,created_at) VALUES (?,?,?,?,?)',[$id,$type,json_encode($detail,JSON_THROW_ON_ERROR),'Summary fixture',($day??$eventDay).' '.$time]);
    };
    // Public DNS resolver addresses exercise the same offline data the mail worker uses.
    $ipv4='8.8.8.8';$ipv6='2001:4860:4860::8888';
    $current4=audienceInteractionIpLookup($ipv4);$current6=audienceInteractionIpLookup($ipv6);
    $expect(isset($current4['region'],$current4['city'],$current6['region'],$current6['city']),'The bundled database resolves both fixture addresses for the delivery user');
    $event($unnamed,'signup-permission',['opt_in'=>'single'], '05:10:59');
    $event($person,'signup-permission',['opt_in'=>'double'], '05:11:00');
    $boundaryRows=audienceDailySummaryRows($store,$first,$second,$baseline);
    $expect($boundaryRows['signup']===[]&&array_column($boundaryRows['pending'],'contact_id')===[$person],
        'The reporting window includes its first second and excludes the preceding second');
    $event($person,'subscription-confirmed',['from'=>'pending','to'=>'subscribed','interaction_location'=>['country_code'=>'US','region'=>'Wisconsin','city'=>'Madison','ip_address'=>$ipv4]], '10:02:03');
    $event($confirmed,'signup-permission',['opt_in'=>'double','prior_status'=>null], '11:02:03');
    $event($confirmed,'subscription-confirmed',['from'=>'pending','to'=>'subscribed'], '11:02:03');
    $confirmedRows=audienceDailySummaryRows($store,$first,$second,$baseline);
    $expect(array_column($confirmedRows['signup'],'contact_id')===[$confirmed,$person]&&$confirmedRows['pending']===[],
        'Two confirmed double opt-ins appear only under Subscriptions, including a legacy receipt and a confirmation in the same second');
    $event($person,'collection-converted',['method'=>'double'], '10:02:03');
    $event($person,'signup-permission',['opt_in'=>'double'], '11:00:00');
    $event($person,'status',['from'=>'subscribed','to'=>'unsubscribed','interaction_location'=>['country_code'=>'GB','ip_address'=>$ipv4]], '14:03:04');
    $event($unnamed,'signup-permission',['opt_in'=>'single','prior_status'=>null,'interaction_location'=>['ip_address'=>'192.0.2.42']], '05:10:59',$nextDay);
    $event($person,'contact_added',['status'=>'subscribed','origin'=>'Import'], '15:00:00');
    $event($person,'subscription-confirmed',['from'=>'subscribed','to'=>'subscribed'], '15:00:01');
    $event($person,'signup-permission',['opt_in'=>'double','prior_status'=>'subscribed'], '15:00:02');
    $event($waiting,'signup-permission',['opt_in'=>'double','prior_status'=>'non-subscribed'], '08:01:02');
    $event($waiting,'signup-permission',['opt_in'=>'double','prior_status'=>'non-subscribed','interaction_location'=>['country_code'=>'CA','city'=>'Toronto','ip_address'=>$ipv6]], '09:12:13');
    $event($waiting,'subscription-confirmed',['from'=>'non-subscribed','to'=>'subscribed'], '05:11:00',$nextDay);
    $store->write("UPDATE marketing_contacts SET email_status='subscribed' WHERE id=?",[$waiting]);
    $event($person,'subscription_changed',['from'=>'unsubscribed','to'=>'pending'], '05:11:00',$nextDay);
    $changed['in_app_unsubscribe']='1';$prefs=$save($changed);
    $expect($prefs['digest_start_event']===$baseline&&$prefs['start_event']>$baseline,'Preference edits retain the summary baseline while renewing individual alerts');
    $expect(queueAudienceChangeAlerts($db,100,$second+600)===1,'Next daily email is queued after preference edits even if the worker runs late');$queued=$message($last());
    $expect($queued['audience_notice']['window_end']===$second,'A late worker preserves the scheduled cutoff');
    $tagNames=['Newsletter '.$suffix,'Prayer & <Care> '.$suffix,'0','private@example.test'];
    $tagIds=array_map(static fn(string $name):int=>$store->ensureTag($name),$tagNames);
    foreach ([[$person,$tagIds[0]],[$person,$tagIds[1]],[$person,$tagIds[3]],[$waiting,$tagIds[0]],[$unnamed,$tagIds[2]]] as [$contactId,$tagId]) {
        $store->write('INSERT INTO marketing_contact_tags(contact_id,tag_id) VALUES (?,?)',[$contactId,$tagId]);
    }
    // Gifts recorded after queueing include history outside the daily activity window.
    $store->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label) VALUES
        (?,'2023-01-01 12:00:00',1200.25,'Import','Summary fixture'),
        (?,'2025-11-19 12:00:00',45.25,'Manual Entry','Summary fixture'),
        (?,'2024-05-01 12:00:00',75.01,'Import','Summary fixture'),
        (?,'2024-06-01 12:00:00',20.00,'Import','Summary fixture')",[$person,$person,$waiting,$unnamed]);
    $givingByContact=[$person=>'$1,245.50',$waiting=>'$75.01',$unnamed=>'$20.00',$confirmed=>'$0.00'];
    $taggedRows=audienceDailySummaryRows($store,$first,$second,$baseline);
    foreach (['signup'=>$person,'pending'=>$waiting,'unsubscribe'=>$person] as $kind=>$contactId) {
        $rowsByContact=array_column($taggedRows[$kind],null,'contact_id');
        $expectedTags=$kind==='pending'?[$tagNames[0]]:[$tagNames[0],$tagNames[1],$tagNames[3]];
        $expect($rowsByContact[$contactId]['tags']===$expectedTags,'Current assigned tags are loaded in name order for '.$kind);
    }
    $changes=audienceChangeAlertReady($db,$queued);
    $expect(substr_count($changes['text'],'Tags · '.$tagNames[0].', '.$tagNames[1])===2
        &&str_contains($changes['text'],'Tags · '.$tagNames[0]."\n")
        &&str_contains($changes['text'],"Tags · 0\n")&&str_contains($changes['text'],"Tags · None\n"),
        'Both subscription and unsubscribe rows include every visible tag, pending rows have their own tags, and untagged members show None');
    $expect(substr_count($changes['html'],htmlspecialchars($tagNames[1],ENT_QUOTES,'UTF-8'))===2
        &&!str_contains($changes['html'],'<Care>'),'Tag labels are HTML escaped in every occurrence');
    $tagDocument=new DOMDocument();@$tagDocument->loadHTML($changes['html']);$tagPath=new DOMXPath($tagDocument);
    foreach ([$person=>[$tagNames[0],$tagNames[1]],$waiting=>[$tagNames[0]],$unnamed=>['0'],$confirmed=>['None']] as $contactId=>$expectedTags) {
        $contactUrl=applicationPublicUrl('audience.php',['view'=>'contact','id'=>$contactId]);
        foreach ($tagPath->query('//a[@href="'.$contactUrl.'"]') as $link) {
            foreach ($expectedTags as $tagName) $expect(str_contains($link->textContent,$tagName),'The HTML profile row includes its assigned tag or empty state');
            $expect(str_contains($link->textContent,'Lifetime Giving · '.$givingByContact[$contactId]),'The HTML row shows lifetime giving for this connection');
        }
    }
    $expect(str_contains($changes['text'],'3 subscriptions · 1 pending sign-up · 1 unsubscribe'),'Only the outstanding request counts as pending alongside confirmations, a single opt-in and an unsubscribe');
    foreach ([$person=>2,$confirmed=>1,$waiting=>1,$unnamed=>1] as $id=>$expected) {
        $contactUrl=applicationPublicUrl('audience.php',['view'=>'contact','id'=>$id]);
        $expect(substr_count($changes['text'],$contactUrl."\n")===$expected&&substr_count($changes['html'],'href="'.htmlspecialchars($contactUrl,ENT_QUOTES).'"')===$expected,
            'Confirmed sign-ups, the latest outstanding request and the unsubscribe link to their respective contacts in both alternatives');
    }
    $analyticsUrl=applicationPublicUrl('audience.php',['view'=>'analytics','section'=>'audience']);
    $expect(str_contains($changes['text'],$analyticsUrl)&&str_contains($changes['html'],'href="'.htmlspecialchars($analyticsUrl,ENT_QUOTES).'"'),'Both alternatives link to account audience analytics');
    foreach(['text','html'] as $part){
        $body=html_entity_decode(strip_tags($changes[$part]),ENT_QUOTES,'UTF-8');
        $expect(!preg_match('/[\w.+-]+@[\w.-]+/',$body)&&!str_contains($body,'Private Street')&&!str_contains($changes[$part],'192.0.2.42')&&!str_contains($changes[$part],$ipv4)&&!str_contains($changes[$part],$ipv6),'Email addresses, street addresses and IPs are absent from '.$part);
        $expect(substr_count($body,'Evanston, IL')===1&&substr_count($body,'Oak Park, IL')===1&&str_contains($body,"Avery O'Neil & Lee")&&str_contains($body,'Connection #'.$unnamed),'Only subscriptions and pending sign-ups carry the mailing locality, with a safe unnamed fallback in '.$part);
        $expect(!str_contains($body,'2:01:02 AM CST'),'Superseded sign-up receipts are omitted from '.$part);
        foreach(['Subscription Location · Madison, Wisconsin','Sign-Up Location · Toronto, Canada','Unsubscribe Location · United Kingdom','Subscription Location · Not Recorded','3:12:13 AM CST','4:02:03 AM CST','8:03:04 AM CST','Nov 19, 2025 · 11:10:59 PM CST']as$value)$expect(str_contains($body,$value),'Interaction-specific detail and Chicago event times in '.$part.': '.$value);
        $flat=preg_replace('/\s+/u',' ',$body);
        $expect(substr_count($body,'Lifetime Giving · ')===5 && substr_count($body,'Lifetime Giving · $1,245.50')===2
            && str_contains($body,'Lifetime Giving · $75.01') && str_contains($body,'Lifetime Giving · $20.00')
            && str_contains($body,'Lifetime Giving · $0.00'),'Each event shows its connection’s lifetime total, including zero, in '.$part);
        foreach (['Sign-Up Location · Toronto, Canada'=>$current6,'Unsubscribe Location · United Kingdom'=>$current4] as $recorded=>$current) {
            $expect(str_contains($flat,$recorded.' Current IP Estimate · '.audienceInteractionPlace($current)),'The current estimate follows its original observation in '.$part);
        }
        $expect(substr_count($body,'Current IP Estimate')===2&&substr_count($body,'IP Geolocation by DB-IP')===1,'Only incomplete, resolvable rows receive estimates and the source is credited once in '.$part);
    }
    foreach ([
        ['123 Example Street, St. Louis, MO 63101 US', ['St. Louis','MO']],
        ['PO Box 937 Dallas, TX 75201', ['Dallas','TX']],
        ['Example Street, IL 60601', ['','IL']],
        ['Unstructured text', ['','']],
    ] as [$legacy,$expected]) $expect(audienceSummaryAddress($legacy)===$expected,'Legacy mailing lines return only a recognizable locality');
    $expect(str_contains($changes['html'],'O&#039;Neil &amp; Lee'),'Contact names are HTML escaped');
    $changeJob=$last();$delivered=[];
    $makeDeliverable((int)$changeJob['id']);
    processAudienceServiceMail($db,1,$capture);
    $expect(count($delivered)===1&&$delivered[0]['text']===$changes['text']&&$delivered[0]['html']===$changes['html'],'The worker hands both alternatives with location estimates to the delivery transport');
    $store->write('DELETE FROM marketing_contact_tags WHERE contact_id=? AND tag_id=?',[$person,$tagIds[1]]);
    $retagged=audienceChangeAlertReady($db,$queued);
    $expect(!str_contains($retagged['text'],$tagNames[1])&&!str_contains($retagged['html'],htmlspecialchars($tagNames[1],ENT_QUOTES,'UTF-8')),
        'A removed tag is omitted when a queued summary is prepared again');
    $store->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$unnamed]);
    $redacted=audienceChangeAlertReady($db,$queued);
    $expect(!str_contains($redacted['text'],'Connection #'.$unnamed)&&!str_contains($redacted['html'],'Connection #'.$unnamed),'Profiles removed after queueing are omitted at delivery');
    $expect(!str_contains($redacted['text'],'$20.00')&&!str_contains($redacted['html'],'$20.00'),'Removed profiles leave no giving amount in the email');
    $third=(new DateTimeImmutable('@'.$second))->setTimezone(new DateTimeZone('America/Chicago'))->modify('+1 day')->getTimestamp();
    $store->write('UPDATE marketing_ses_settings SET enabled=0 WHERE audience_id=1');$priorDay=$checkpoint();
    $expect(queueAudienceChangeAlerts($db,100,$third)===0&&$checkpoint()===$priorDay,'Disabled sending does not silently consume a summary day');
    $store->write('UPDATE marketing_ses_settings SET enabled=1 WHERE audience_id=1');
    $expect(queueAudienceChangeAlerts($db,100,$third+30)===1&&queueAudienceChangeAlerts($db,100,$third+60)===0,'Sending recovery queues the due summary exactly once');
    $next=audienceChangeAlertReady($db,$message($last()));
    $expect(str_contains($next['text'],'1 subscription · 1 pending sign-up · 0 unsubscribes'),'A confirmation at the 23:11 cutoff counts in the next report, alongside a new pending request');
    $fourth=(new DateTimeImmutable('@'.$third))->setTimezone(new DateTimeZone('America/Chicago'))->modify('+1 day')->getTimestamp();
    $store->write('UPDATE users SET email_verified_at=NULL WHERE id=?',[$actor]);$priorDay=$checkpoint();
    $expect(queueAudienceChangeAlerts($db,100,$fourth)===0&&$checkpoint()===$priorDay,'Ineligible recipients do not silently consume a due summary');
    $store->write('UPDATE users SET email_verified_at=UTC_TIMESTAMP() WHERE id=?',[$actor]);
    $expect(queueAudienceChangeAlerts($db,100,$fourth+30)===1,'An eligible recipient can receive the still-due summary');
    $prepared=$message($last());$changed['digest_emails']='';$save($changed);$blocked=false;try{audienceChangeAlertReady($db,$prepared);}catch(DomainException){$blocked=true;}
    $expect($blocked,'Removing the recipient revokes a prepared daily summary');
    $count=count($jobs());$fifth=(new DateTimeImmutable('@'.$fourth))->setTimezone(new DateTimeZone('America/Chicago'))->modify('+1 day')->getTimestamp();
    $expect(queueAudienceChangeAlerts($db,100,$fifth)===0&&count($jobs())===$count,'An empty recipient list keeps daily email disabled');
    echo "Daily summary: $checks checks passed; no external email.\n";
}finally{
    $store->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE audience_id=1 AND id IN (?,?)',[$confirmed,$waiting]);
    if($actor){$store->write("UPDATE marketing_service_mail SET state='cancelled' WHERE kind='audience-alert' AND actor_id=? AND state IN ('queued','processing')",[$actor]);$store->write("UPDATE users SET account_status='inactive' WHERE id=?",[$actor]);}
    $store->write('UPDATE marketing_audiences SET settings_json=?,version=version+1 WHERE id=1',[$oldAudience['settings_json']]);
    $restore=$oldState??['generation'=>str_repeat('0',32),'event_cursor'=>0,'digest_day'=>gmdate('Y-m-d',audienceDailySummaryDue(time()))];
    $store->write('UPDATE marketing_audience_notification_state SET generation=?,event_cursor=?,digest_day=? WHERE audience_id=1',[$restore['generation'],$restore['event_cursor'],$restore['digest_day']]);
    $keys=['enabled','from_email','access_key_tail','check_state','checked_at','production_access','sending_enabled','max_daily','max_rate','subscription_arn'];
    $store->write('UPDATE marketing_ses_settings SET '.implode(',',array_map(static fn($key)=>$key.'=?',$keys)).' WHERE audience_id=1',array_map(static fn($key)=>$oldSes[$key],$keys));
    foreach($oldQueued as$row)$store->write('UPDATE marketing_service_mail SET next_attempt_at=? WHERE id=?',[$row['next_attempt_at'],$row['id']]);
}

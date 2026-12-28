<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Subsplash integration tests require a disposable database.\n");
require_once __DIR__.'/audience_subsplash_test.php';
$source=getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src';require_once $source.'/bootstrap.php';require_once $source.'/audience_subsplash_worker.php';
require_once $source.'/audience_giving_dashboard.php';
require_once $source.'/audience_giving_review.php';
require_once $source.'/audience_ai.php';
// Report the failing check in disposable CI without logging credentials or provider data.
set_exception_handler(static function (Throwable $error): never {
    $caller = $error->getTrace()[0] ?? [];
    $line = ($caller['file'] ?? '') === __FILE__ ? $caller['line'] : $error->getLine();
    fwrite(STDERR, 'Subsplash integration failed at line '.$line.' ('.$error::class.' at '
        .basename($error->getFile()).':'.$error->getLine().")\n");
    exit(1);
});
$db=applicationDatabaseConnection();$suffix=bin2hex(random_bytes(4));
$db->execute_query('INSERT INTO marketing_audiences (name,settings_json) VALUES (?,?)',['Subsplash '.$suffix,'{}']);
$s=new AudienceStore($db,(int)$db->insert_id,0,'Subsplash fixture');
$settings=subsplashSettings($s);$secret=bin2hex(random_bytes(32));
$input=['version'=>$settings['version'],'org_key'=>'TEST0001','client_id'=>subsplashFixtureId(999),'client_secret'=>$secret,'interval_minutes'=>60];
subsplashReject(fn()=>subsplashSaveSettings($s,$input+['enabled'=>1,'replace_history'=>'1']));
subsplashSaveSettings($s,$input);
$stored=subsplashSettings($s);subsplashExpect(!str_contains($stored['credential_ciphertext'],$secret),'Only encrypted credentials stored.');
subsplashExpect(json_decode(Dnr\Security\ApplicationKey::open($stored['credential_ciphertext']),true)['secret']===$secret,'Stored secret decrypts with application key.');
subsplashExpect(subsplashSecretMask(null)==='' && subsplashSecretMask('unreadable-fixture')==='','Missing or unreadable credentials leave the replacement field usable.');
$ids=[];$profiles=[];$gifts=[];$expected=[];
foreach (['subscribed','unsubscribed','pending','cleaned','non-subscribed'] as $i=>$status) {
    $email="sync-$i-$suffix@example.invalid";$id=$s->savePerson(['email'=>$email,'first_name'=>'Preserved','email_status'=>'non-subscribed']);$ids[]=$id;
    $s->write('UPDATE marketing_contacts SET email_status=?,is_archived=1 WHERE id=?',[$status,$id]);
    $expected[$id]=$s->one('SELECT email,first_name,last_name,email_status,is_archived,custom_json FROM marketing_contacts WHERE id=?',[$id]);
    $profiles[subsplashFixtureId($i+1)]=['id'=>subsplashFixtureId($i+1),'org_key'=>'TEST0001','email'=>$email,'first_name'=>'Source name','last_name'=>'Donor','status'=>'active'];
}
$profiles[subsplashFixtureId(6)]=['id'=>subsplashFixtureId(6),'org_key'=>'TEST0001','email'=>"new-$suffix@example.invalid",'first_name'=>'New','last_name'=>'Donor','status'=>'active'];
$profiles[subsplashFixtureId(7)]=['id'=>subsplashFixtureId(7),'org_key'=>'TEST0001','status'=>'restricted'];
$profiles[subsplashFixtureId(6)]['phone_number']=['country'=>['calling_code'=>'+1'],'significant'=>'2535550101'];
$profiles[subsplashFixtureId(6)]['_embedded']['address']=['street'=>'123 Example Street','city'=>'Example City','state'=>'TN','postal_code'=>'37024','country'=>'US'];

for($n=1;$n<=103;$n++)$gifts[]=subsplashFixtureGift($n,1+($n%7))+['updated_at'=>'2026-11-01T18:00:00Z'];
$gifts[0]['_embedded']['instrument']=['type'=>'visa'];
$gifts[3]['instrument_type']='Check';
$gifts[3]['status']='batched';
$gifts[4]['instrument_type']='Cash';
$gifts[5]['instrument_type']='ACH';
$gifts[12]['instrument_type']='MasterCard';
$gifts[14]['instrument_type']='DAF';
unset($gifts[5]['_embedded']['profile']); // One of the 14 unmatched gifts has no profile at all.
$gifts[5]['status']='transfer pending'; // Anonymous.
$gifts[12]['status']='transfer_pending'; // Unmatched profile.
$gifts[]=array_replace(subsplashFixtureGift(104),['status'=>'pending','updated_at'=>'2026-11-01T18:00:00Z']);
$s->saveDonation($ids[0],['amount'=>'999.00','donated_at'=>'2026-01-01']);
$original=$s->all('SELECT * FROM marketing_donations WHERE contact_id=?',[$ids[0]]);
$s->write('INSERT INTO marketing_audiences (name,settings_json) VALUES (?,?)',['Isolation '.$suffix,'{}']);$otherId=(int)$db->insert_id;
$other=new AudienceStore($db,$otherId,0,'Isolation');$otherPerson=$other->savePerson(['email'=>"other-$suffix@example.invalid",'email_status'=>'non-subscribed']);$other->saveDonation($otherPerson,['amount'=>'5.00','donated_at'=>'2026-01-01']);
$zone = new DateTimeZone('America/Chicago');
$db->begin_transaction();
try {
    // A mixed ledger, like the Test Account, has no published Subsplash snapshot.
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label) VALUES
        (?,'2026-01-01 10:00:00',10.25,'Import','Fixture'),
        (?,'2025-12-01 10:00:00',15.75,'Manual Entry','Fixture'),
        (?,'2025-08-01 10:00:00',50.00,'Import','Fixture')",[$ids[0],$ids[1],$ids[1]]);
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,subsplash_id,gross_cents,fee_cents)
        VALUES (?,'2026-01-01 10:00:00',10.25,'Subsplash','Fixture',?,1100,75)",[$ids[0],subsplashFixtureId(800)]);
    $now=new DateTimeImmutable('2026-01-02 12:00:00 UTC');
    $linked=givingDashboard($s,givingWindow(['scope'=>'audience'],$now));
    $inclusive=givingDashboard($s,givingWindow([],$now));
    subsplashExpect($linked['paymentMethods']===['unknown'=>103525] && $linked['grossPaymentMethods']===['unknown'=>1100],
        'Gifts without a method stay unclassified. Only the gift with fee details contributes to gross giving.');
    subsplashExpect($inclusive===$linked && $inclusive['count']===4 && $inclusive['net']===103525
        && $inclusive['unmatchedCount']===0 && $inclusive['unmatchedNet']===0,
        'Without a checkpoint, both views retain every linked manual, imported and Subsplash gift.');
    subsplashExpect($inclusive['priorCount']===1 && $inclusive['previous']===5000 && $inclusive['retention']===100.0
        && (int)$inclusive['summary']['mtd']===101950 && (int)$inclusive['summary']['ytd']===101950
        && $inclusive['timeline']['2026-01-01']===[3,101950] && $inclusive['known']===1
        && $inclusive['grossTimeline']['2026-01-01']===[1,1100] && $inclusive['grossTimeline']['2025-12-01']===[0,0]
        && $inclusive['gross']===1100 && $inclusive['fees']===75,
        'Comparison, retention, calendar totals, trend and partial fee coverage reconcile to the mixed ledger.');
    $annual=givingDashboard($s,givingWindow(['range'=>'365'],$now));
    $dayGifts=givingTrendGifts($s,givingWindow([],$now),'2026-01-01','net');
    $grossGifts=givingTrendGifts($s,givingWindow(['range'=>'365'],$now),'2026-01','gross');
    $syncedGiftId=(int)$s->one('SELECT id FROM marketing_donations WHERE contact_id=? AND subsplash_id=?',[$ids[0],subsplashFixtureId(800)])['id'];
    subsplashExpect(count($dayGifts['gifts'])===3 && $dayGifts['net']==='$1,019.50' && $dayGifts['known']===1
        && count(array_unique(array_column($dayGifts['gifts'],'donation_id')))===3
        && count($grossGifts['gifts'])===1 && $grossGifts['gross']==='$11.00'
        && $grossGifts['gifts'][0]===['contact_id'=>$ids[0],'donation_id'=>$syncedGiftId,'recurring'=>false,'manually_recurring'=>false,'manual_frequency'=>null,'thanked'=>false,'no_email'=>false,'cleaned'=>false,'unmatched'=>false,'name'=>'Preserved','timestamp'=>'Jan 1, 2026, 10:00:00 AM UTC',
            'method'=>'Unknown','net'=>'$10.25','gross'=>'$11.00','lifetime'=>'$1,019.50'],
        'The daily and monthly gift lists preserve duplicates, contact links, gross coverage and lifetime net giving.');
    $priorGift=givingTrendGifts($s,givingWindow([],$now),'2025-12-01','net')['gifts'][0];
    subsplashExpect($priorGift['lifetime']==='$65.75' && $priorGift['gross']==='—',
        'Lifetime includes gifts outside the plotted period without inventing gross amounts.');
    subsplashExpect(array_keys($annual['grossTimeline'])===array_keys($annual['timeline'])
        && $annual['grossTimeline']['2026-01']===[1,1100] && $annual['grossTimeline']['2025-12']===[0,0],
        'Monthly gross giving keeps the same dates as net giving and includes only gifts with fee details.');

    // March 8 is a 23-hour day in Chicago. Import time, recipient and gift dates are irrelevant.
    $letters = [
        ['2026-03-08 05:59:59',false,$ids[2]], ['2026-03-08 06:00:00',false,$ids[0]],
        ['2026-03-08 13:00:00',true,$ids[1]], ['2026-03-09 04:59:59',false,$ids[0]], ['2026-03-09 05:00:00',false,$ids[2]],
    ];
    foreach ($letters as $i=>[$sent,$incoming,$recipient]) {
        $email = $expected[$recipient]['email'];
        $s->recordDonorCorrespondence(
            ['contact'=>$recipient,'email'=>$email,'verified'=>true,'id'=>"<letter-$i@example.test>",'key'=>random_bytes(32)],
            ['subject'=>'Thank you','sender_name'=>'','sender_address'=>$incoming ? $email : 'gratitude@example.test'],
            $incoming, 'Fixture', $sent);
    }
    $letterIds = array_map('intval',array_column($s->all('SELECT id FROM marketing_inbox_messages WHERE audience_id=? ORDER BY id',[$s->audienceId]),'id'));
    $s->write("INSERT INTO marketing_inbox_threads (audience_id,contact_id,sender_email,subject,source)
        VALUES (?,?,?,'Ordinary correspondence','direct')",[$s->audienceId,$ids[2],$expected[$ids[2]]['email']]);
    $s->inboxRecordProtonReply((int)$db->insert_id, ['rfc_message_id'=>'regular@example.test','deduplication_hash'=>random_bytes(32),
        'sender_address'=>'team@example.test','sender_name'=>'','subject'=>'Thank you'], [], 'Fixture', [], '2026-03-08 12:00:00');
    $march = new DateTimeImmutable('2026-03-09 12:00:00',$zone);
    $day = givingWindow(['range'=>'custom','start'=>'2026-03-08','end'=>'2026-03-08'],$march);
    $report = givingDashboard($s,$day,['thank_you_page'=>999,'thank_you_size'=>10]);
    $page = $report['thankYouEmails'];
    subsplashExpect($page['total']===2
        && givingDashboard($s,array_replace($day,['scope'=>'audience']))['thankYouEmails']['total']===2
        && givingDashboard($s,givingWindow(['range'=>'today'],$march))['thankYouEmails']['total']===1
        && givingDashboard($other,$day)['thankYouEmails']['total']===0,
        'Count each sent donor letter in the selected local days, excluding replies, ordinary mail and other audiences.');
    subsplashExpect($page['page']===1 && $page['size']===10 && !isset($page['rows'][0]['body_text'])
        && array_map('intval',array_column($page['rows'],'id'))===[$letterIds[3],$letterIds[1]],
        'Clamp the requested page and list metadata newest first.');
    $bounds = givingPeriodBounds($day);
    $letter = $s->sentDonorEmail($letterIds[3],...$bounds);
    subsplashExpect((int)$letter['contact_id']===$ids[0] && $letter['recipient']===$expected[$ids[0]]['email'],
        'The reader links the recipient to the stored connection in this audience.');
    subsplashExpect($letter['body_text']==='Fixture'
        && $s->sentDonorEmail($letterIds[0],...$bounds)===null && $s->sentDonorEmail($letterIds[2],...$bounds)===null
        && $other->sentDonorEmail($letterIds[3],...$bounds)===null,
        'The reader is limited to sent letters in this audience and period.');
    [$where,$params] = $s->where(['archived'=>'all'],['field'=>'giving:thank_you','operator'=>'between',
        'value'=>'2026-03-08','end_date'=>'2026-03-08','timezone'=>'America/Chicago']);
    subsplashExpect(array_map('intval',array_column($s->all("SELECT c.id FROM marketing_contacts c WHERE $where",$params),'id'))===[$ids[0]],
        'Matching Connections lists a repeat recipient once. Replies, ordinary mail and adjacent days do not qualify.');
    subsplashExpect($page['uniqueDonors']===0 && $page['percentages']===array_fill_keys(['all','first','returning','retained','reactivated','other','lapsed'],null)
        && $report['donorShares']===array_fill_keys(['first','returning','retained','reactivated','other','lapsed','needs_thanks','unmatched_pending'],null),
        'A category without donors has no percentage, even when emails were sent.');
    // One retained donor, one other returning donor, a first-time donor and two lapsed donors.
    foreach ([7=>[0,2,4],8=>[0,1,3]] as $dayNumber=>$members) {
        foreach ($members as $index) $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
            VALUES (?,?,10.00,'Import','Fixture')",[$ids[$index],sprintf('2026-03-%02d 15:00:00',$dayNumber)]);
    }
    foreach ([$ids[4], ...array_fill(0,10,$ids[3])] as $i=>$recipient) {
        $s->recordDonorCorrespondence(
            ['contact'=>$recipient,'email'=>$expected[$recipient]['email'],'verified'=>true,'id'=>"<thanks-$i@example.test>",'key'=>random_bytes(32)],
            ['subject'=>'Thank you','sender_name'=>'','sender_address'=>'gratitude@example.test'],
            false,'Fixture','2026-03-08 16:00:00');
    }
    $report = givingDashboard($s,$day,['thank_you_page'=>2,'thank_you_size'=>10]);
    $sent = $report['thankYouEmails'];
    $marchGifts = givingTrendGifts($s,$day,'2026-03-08','net');
    $badges = array_column($marchGifts['gifts'],'thanked','contact_id');
    subsplashExpect($badges[$ids[0]] && !$badges[$ids[1]] && $badges[$ids[3]],
        'Gift badges use verified outbound donor mail, including repeat recipients and excluding incoming replies.');
    $cleaned = array_column($marchGifts['gifts'],'cleaned','contact_id');
    subsplashExpect(!$cleaned[$ids[0]] && !$cleaned[$ids[1]] && $cleaned[$ids[3]],
        'A cleaned address is flagged even on thanked gifts, while an unsubscribed address is not.');
    $twoDays = givingWindow(['range'=>'custom','start'=>'2026-03-07','end'=>'2026-03-08'],$march);
    $earlierGifts = givingTrendGifts($s,$twoDays,'2026-03-07','net');
    $earlier = array_column($earlierGifts['gifts'],'thanked','contact_id');
    subsplashExpect($earlier[$ids[4]] && $earlierGifts['unthanked_url']===null,
        'Thank-you emails from a later day in the range count for earlier gifts and leave no segment when everyone was thanked.');
    $onlySeven = givingWindow(['range'=>'custom','start'=>'2026-03-07','end'=>'2026-03-07'],$march);
    $isolated = array_column(givingTrendGifts($s,$onlySeven,'2026-03-07','net')['gifts'],'thanked','contact_id');
    subsplashExpect($isolated[$ids[4]] && $isolated[$ids[2]], 'An earlier report still credits thank-you emails sent after its end date.');
    subsplashExpect($report['donorShares']===['first'=>33.3,'returning'=>66.7,'retained'=>33.3,'reactivated'=>33.3,'other'=>0.0,'lapsed'=>66.7,'needs_thanks'=>33.3,'unmatched_pending'=>0.0],
        'Lapsed share uses prior donors. Only two current donors were thanked despite repeat emails.');
    subsplashExpect($report['cohorts']['needs_thanks']===[$ids[1]] && $report['cohorts']['reactivated']===[$ids[1]]
        && array_sum($report['comparison']['net'])===$report['previous'],'Follow-up counts distinct posted donors and the comparison series reconciles.');
    $s->write('UPDATE marketing_contacts SET is_archived=1 WHERE id=?',[$ids[1]]);
    $assertUnthanked = static function(array $details, array $expectedIds) use ($s): void {
        parse_str(parse_url($details['unthanked_url'],PHP_URL_QUERY),$query);
        $rules=json_decode($query['rules'],true,flags:JSON_THROW_ON_ERROR);
        [$where,$params]=$s->where(['archived'=>$query['archived']],$rules);
        $matches=array_map('intval',array_column($s->all("SELECT c.id FROM marketing_contacts c WHERE $where ORDER BY c.id",$params),'id'));
        sort($expectedIds);
        subsplashExpect($query['view']==='contacts' && $query['archived']==='all' && $matches===$expectedIds,
            'Unthanked opens only the distinct unthanked connections for the displayed gifts.');
    };
    $assertUnthanked($marchGifts,[$ids[1]]);
    $assertUnthanked(givingTrendGifts($s,$twoDays,'2026-03-08','net'),[$ids[1]]);
    // The January link was made before these March letters were imported.
    // A live segment now excludes that fully thanked donor.
    $assertUnthanked($grossGifts,[]);
    $growth = givingDashboard($s,$day);
    subsplashExpect($growth['cohorts']['needs_thanks']===[$ids[1]] && $growth['cohorts']['reactivated']===[$ids[1]] && !$growth['cohorts']['other'],
        'An archived donor who skipped the prior period counts once as reactivated.');
    $cohortRules = givingCohortRules($day);
    foreach ($growth['cohorts'] as $cohort=>$expectedIds) {
        [$where,$params]=$s->where(['archived'=>'all'],['match'=>'all','rules'=>$cohortRules[$cohort]]);
        $matchIds=array_map('intval',array_column($s->all("SELECT c.id FROM marketing_contacts c WHERE $where",$params),'id'));
        sort($matchIds);sort($expectedIds);
        subsplashExpect($matchIds===$expectedIds,"The $cohort link returns the matching archived and active donors.");
    }
    $previousStatus=$s->person($ids[1])['email_status'];
    $s->write("UPDATE marketing_contacts SET email_status='cleaned' WHERE id=?",[$ids[1]]);
    $updatedGifts = array_column(givingTrendGifts($s,$day,'2026-03-08','net')['gifts'],null,'contact_id');
    subsplashExpect($updatedGifts[$ids[1]]['cleaned'] && !$updatedGifts[$ids[1]]['no_email'] && !$updatedGifts[$ids[1]]['thanked'],
        'Existing gifts reflect the current cleaned address separately from a missing address or a thank-you.');
    $hiddenCleaned=givingDashboard($s,$day);
    $showCleaned=givingWindow(['hide_cleaned'=>'0','range'=>'custom','start'=>'2026-03-08','end'=>'2026-03-08'],$march);
    $visibleCleaned=givingDashboard($s,$showCleaned);
    $assertUnthanked($marchGifts,[]); // A previously opened segment also follows the new status.
    $cleanedOnly = givingTrendGifts($s,$showCleaned,'2026-03-08','net');
    subsplashExpect($cleanedOnly['unthanked_url']===null && $cleanedOnly['unthanked_count']===0 && $cleanedOnly['net']===$marchGifts['net']
        && count($cleanedOnly['gifts'])===count($marchGifts['gifts']),
        'Only cleaned donors need thanks. Keep all gifts and hide Segment Unthanked even when the dashboard includes cleaned donors.');
    subsplashExpect($day['hideCleaned'] && !$showCleaned['hideCleaned'] && $showCleaned['hideNoEmail']
        && !isset(givingDashboardParams($showCleaned)['hide_cleaned'])
        && $hiddenCleaned['cohorts']['needs_thanks']===[] && $hiddenCleaned['donorShares']['needs_thanks']===0.0
        && $visibleCleaned['cohorts']['needs_thanks']===[$ids[1]] && $visibleCleaned['donorShares']['needs_thanks']===33.3
        && $hiddenCleaned['cohorts']['all']===$visibleCleaned['cohorts']['all']
        && $hiddenCleaned['net']===$visibleCleaned['net'] && $hiddenCleaned['thankYouEmails']===$visibleCleaned['thankYouEmails']
        && $s->person($ids[1])['email_status']==='cleaned','Hide Cleaned changes only follow-up and leaves suppression intact.');
    $assertUnthanked(['unthanked_url'=>givingConnectionsUrl(givingCohortRules($day)['needs_thanks'])],[]);
    $assertUnthanked(['unthanked_url'=>givingConnectionsUrl(givingCohortRules($showCleaned)['needs_thanks'])],[$ids[1]]);
    $s->write('UPDATE marketing_contacts SET email_status=? WHERE id=?',[$previousStatus,$ids[1]]);
    subsplashExpect($sent['total']===13 && count($sent['rows'])===3 && $sent['uniqueDonors']===2
        && $sent['percentages']===['all'=>66.7,'first'=>100.0,'returning'=>50.0,'retained'=>100.0,'reactivated'=>0.0,'other'=>null,'lapsed'=>100.0]
        && $sent['percentages']===givingDashboard($s,$day)['thankYouEmails']['percentages'],
        'Count fully thanked donors once per group across email pages. Lapsed donors use gifts in the comparison period.');
    $gift = ['field'=>'giving:date','operator'=>'between','value'=>'2026-03-08','end_date'=>'2026-03-08','timezone'=>'America/Chicago'];
    $missing = ['field'=>'giving:thank_you','operator'=>'not_between']+$gift;
    [$where,$params] = $s->where(['archived'=>'all'],['match'=>'all','rules'=>[$gift,$missing]]);
    subsplashExpect(array_map('intval',array_column($s->all("SELECT c.id FROM marketing_contacts c WHERE $where",$params),'id'))===[$ids[1]],
        'Only current donors without a sent thank-you are listed. Inbound messages do not count.');

    // This donor already has surplus letters in March. Neither those nor a
    // same-instant letter can be used for a new April gift.
    $donor = $ids[3];
    $sendThanks = static function(string $at) use ($s,$donor,$expected): void {
        $s->recordDonorCorrespondence(
            ['contact'=>$donor,'email'=>$expected[$donor]['email'],'verified'=>true,
                'id'=>'<gift-'.bin2hex(random_bytes(8)).'@example.test>','key'=>random_bytes(32)],
            ['subject'=>'Thank you','sender_name'=>'','sender_address'=>'gratitude@example.test'],false,'Fixture',$at);
    };
    // Different UTC dates, but both are April 10 in Chicago.
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,gross_cents,fee_cents)
        VALUES (?,'2026-04-10 12:00:00',10,'Import','Fixture',1100,100),
               (?,'2026-04-11 04:59:59.999999',20,'Import','Fixture',NULL,NULL)",[$donor,$donor]);
    $april = givingWindow(['range'=>'custom','start'=>'2026-04-10','end'=>'2026-04-10'],new DateTimeImmutable('2026-04-14 12:00:00',$zone));
    $sendThanks('2026-04-10 11:59:59');
    $sendThanks('2026-04-10 12:00:00');
    $detail = givingTrendGifts($s,$april,'2026-04-10','net');
    subsplashExpect(array_column($detail['gifts'],'thanked')===[false,false] && $detail['unthanked_url']===null,
        'The cleaned donor remains unthanked until a later email, but is excluded from the segment.');
    $s->write("UPDATE marketing_contacts SET email_status='non-subscribed' WHERE id=?",[$donor]);
    $assertUnthanked(givingTrendGifts($s,$april,'2026-04-10','net'),[$donor]);
    $sendThanks('2026-04-11 14:00:00');
    $detail = givingTrendGifts($s,$april,'2026-04-10','net');
    $complete = givingDashboard($s,$april);
    subsplashExpect(array_column($detail['gifts'],'thanked')===[true,true] && $detail['unthanked_url']===null
        && !$complete['cohorts']['needs_thanks'] && $complete['thankYouEmails']['uniqueDonors']===1
        && $complete['count']===2 && $complete['net']===3000 && $complete['thankYouEmails']['total']===2,
        'One later email covers both same-day gifts without changing gift totals or the two earlier sent emails.');
    $grossDetail = givingTrendGifts($s,$april,'2026-04-10','gross');
    subsplashExpect(array_column($grossDetail['gifts'],'thanked')===[true] && $grossDetail['unthanked_url']===null,
        'Gross shows the same coverage even when the later gift has no fee details.');
    [$where,$params]=$s->where(['archived'=>'all'],givingUnthankedRule($april));
    subsplashExpect(!$s->all("SELECT c.id FROM marketing_contacts c WHERE $where",$params),
        'The saved Chicago filter removes the donor after one letter covers both gifts.');
    $utcApril = givingWindow(['range'=>'custom','start'=>'2026-04-10','end'=>'2026-04-10'],$april['now']->setTimezone(new DateTimeZone('UTC')));
    subsplashExpect(givingTrendGifts($s,$utcApril,'2026-04-10','net')['unthanked_url']===null,
        'A different local gift date cannot limit how far back a later thank-you reaches.');

    // A gift one microsecond after the second gift belongs to the next local date.
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
        VALUES (?,'2026-04-11 05:00:00',25,'Import','Fixture')",[$donor]);
    $detail = givingTrendGifts($s,$april,'2026-04-10','net');
    subsplashExpect(array_column($detail['gifts'],'thanked')===[true,true] && !$detail['unthanked_url']
        && !givingDashboard($s,$april)['cohorts']['needs_thanks'],
        'A letter after a newer gift outside the report also clears all earlier gift dates.');
    $sendThanks('2026-04-12 14:00:00');
    $detail = givingTrendGifts($s,$april,'2026-04-10','net');
    subsplashExpect(array_column($detail['gifts'],'thanked')===[true,true] && $detail['unthanked_url']===null,
        'Another letter leaves the older gifts thanked.');

    // Two late-arriving gifts belong before the second letter, outside the original report.
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
        VALUES (?,'2026-04-12 13:59:59.999999',30,'Import','Fixture'),
               (?,'2026-04-12 13:59:59.999999',40,'Import','Fixture')", [$donor,$donor]);
    $detail = givingTrendGifts($s,$april,'2026-04-10','net');
    subsplashExpect(array_column($detail['gifts'],'thanked')===[true,true] && !$detail['unthanked_url'],
        'Late-arriving newer gifts never take credit away from older gifts.');
    $later = givingWindow(['range'=>'custom','start'=>'2026-04-12','end'=>'2026-04-12'],$april['now']);
    $ties = givingTrendGifts($s,$later,'2026-04-12','net')['gifts'];
    subsplashExpect(array_column($ties,'thanked')===[true,true] && $ties[0]['donation_id']>$ties[1]['donation_id'],
        'A letter one microsecond later covers both simultaneous gifts.');
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
        VALUES (?,'2026-04-12 14:00:00',50,'Import','Fixture'),(?,'2026-04-12 15:00:00',60,'Import','Fixture')",[$donor,$donor]);
    $detail = givingTrendGifts($s,$later,'2026-04-12','net');
    subsplashExpect(array_column($detail['gifts'],'thanked')===[false,false,true,true],
        'Gifts at and after the send time still need thanks even on the same day.');
    subsplashExpect($detail['unthanked_count']===1, 'Two unthanked gifts from the same donor count once on the button.');
    $assertUnthanked($detail,[$donor]);
    $sendThanks('2026-04-13 12:00:00');
    subsplashExpect(array_column(givingTrendGifts($s,$later,'2026-04-12','net')['gifts'],'thanked')===[true,true,true,true],
        'One more letter covers the remaining same-day gifts.');
} finally { $db->rollback(); }
$until = strtotime('2026-12-14 21:30:00 UTC');
subsplashExpect(subsplashDonationChart($s,strtotime('2026-01-02 UTC'),$zone)['bins']===array_fill(0,90,0),
    'Manual gifts do not populate the Subsplash chart.');
$db->begin_transaction();
try {
    $s->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$ids[1]]);
    foreach ([
        // First midnight, both occurrences of 1:30 AM on Nov 1, and the next local midnight.
        [$ids[0],'2026-09-16 04:59:59.999999'], [$ids[0],'2026-09-16 05:00:00'],
        [$ids[0],'2026-11-01 04:59:59.999999'], [$ids[0],'2026-11-01 05:00:00'],
        [$ids[0],'2026-11-01 06:30:00'], [$ids[0],'2026-11-01 07:30:00'],
        [$ids[0],'2026-11-02 05:59:59.999999'], [$ids[0],'2026-11-02 06:00:00'],
        [$ids[0],'2026-12-14 05:59:59.999999'], [$ids[0],'2026-12-14 06:00:00'],
        [$ids[0],'2026-12-14 21:29:59.999999'], [$ids[0],'2026-12-14 21:30:00'],
        [$otherPerson,'2026-12-14 11:59:00'], [$ids[1],'2026-12-14 11:59:00'],
        // Spring forward moves the next local midnight one hour earlier in UTC.
        [$ids[0],'2026-03-08 05:59:59.999999'], [$ids[0],'2026-03-08 06:00:00'],
        [$ids[0],'2026-03-09 04:59:59.999999'], [$ids[0],'2026-03-09 05:00:00'],
    ] as $i=>[$contact,$when]) {
        $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,subsplash_id)
            VALUES (?,?,12345.67,'Subsplash','Subsplash Sync',?)",[$contact,$when,subsplashFixtureId(200+$i)]);
    }
    $chart = subsplashDonationChart($s,$until,$zone);
    subsplashExpect(count($chart['bins'])===90 && array_filter($chart['bins'])===[0=>1,45=>1,46=>4,47=>1,88=>1,89=>2],
        'Calendar days include the repeated hour and stop at today so far, excluding other audiences and deleted contacts.');
    subsplashExpect(array_filter($chart['cents'])===[0=>1234567,45=>1234567,46=>4938268,47=>1234567,88=>1234567,89=>2469134],
        'Each day includes its own net USD cents, including the repeated hour.');
    subsplashExpect($chart['total_label']==='10 donations totaling $123,456.70','The USD total uses the exact gifts in the daily bins.');
    subsplashExpect(subsplashDonationChart($s,strtotime('2026-09-16 05:00 UTC'),$zone)['total_label']==='1 donation totaling $12,345.67',
        'One donation uses the singular label and two decimal places.');
    subsplashExpect($chart['days'][47]-$chart['days'][46]===25*3600,'Fall back is one 25-hour day.');
    $spring = subsplashDonationChart($s,strtotime('2026-03-09 08:00 UTC'),$zone);
    subsplashExpect($spring['days'][89]-$spring['days'][88]===23*3600 && array_filter($spring['bins'])===[87=>1,88=>2,89=>1],
        'Spring forward is one 23-hour day ending at the next local midnight.');
} finally { $db->rollback(); }
$backup=['account_key'=>currentAccountKey(),'sha256'=>hash('sha256','disposable-backup'),'expires_at'=>time()+3600];
$input['version']=$stored['version'];$input['client_secret']='';$input['enabled']=1;$input['replace_history']='1';subsplashSaveSettings($s,$input,$backup);
$fail=false;$pauseDuringRequest=false;$requests=[];$unexpectedProfile=false;
require_once $source.'/audience_subsplash_monitor.php';
$extraSchedule=null;
$scheduledAmount=4500;
$denySchedules=false;
$gifts[0]['frequency']='recurring';
$gifts[0]['status']='transfer_pending';
$gifts[0]['_embedded']['recurring']=['id'=>subsplashFixtureId(910)];
$gifts[0]['designations']=[
    ['fund'=>subsplashFixtureId(808),'amount'=>['currency'=>'USD','value'=>2345]],
    ['fund'=>subsplashFixtureId(809),'amount'=>['currency'=>'USD','value'=>10000]],
];
$transport=static function(string $url,?string $body,array $headers)use(&$extraSchedule,&$scheduledAmount,&$denySchedules,&$gifts,&$profiles,&$fail,&$pauseDuringRequest,&$requests,&$unexpectedProfile,$s):array {
    if($body!==null)return ['status'=>200,'body'=>'{"access_token":"fixture-access","expires_in":3600}'];
    parse_str((string)parse_url($url,PHP_URL_QUERY),$q);
    $requests[]=['path'=>parse_url($url,PHP_URL_PATH),'query'=>$q];
    subsplashExpect(($q['filter']['org_key']??'')==='TEST0001','Every resource request is organization-scoped.');
    if($pauseDuringRequest){$pauseDuringRequest=false;$settings=subsplashSettings($s);subsplashSaveSettings($s,['version'=>$settings['version'],'org_key'=>'TEST0001','client_id'=>subsplashFixtureId(999),'interval_minutes'=>60]);}
    if(str_contains($url,'/payments/v1/funds')){
        $kind='funds';
        $rows=[['id'=>subsplashFixtureId(808),'name'=>'Missions','org_key'=>'TEST0001'],
            ['id'=>subsplashFixtureId(809),'name'=>'Pantry','org_key'=>'TEST0001','_embedded'=>['parent-fund'=>['id'=>subsplashFixtureId(808)]]]];
        $total=2;
    } elseif (str_contains($url,'/recurring-donations')) {
        if($denySchedules)return ['status'=>403,'body'=>'private failure'];
        $kind='recurring-donations';
        $status=$q['filter']['status'];
        $rows=[['id'=>subsplashFixtureId(910+array_search($status,SUBSPLASH_SCHEDULE_STATUSES,true)),
            'org_key'=>'TEST0001','currency'=>'USD','status'=>$status,'created_at'=>'2024-02-15T16:00:00Z',
            'next_process_at'=>'2027-01-03T15:00:00Z','recurrence_rule'=>"DTSTART:20261214T070000Z\r\nRRULE:FREQ=WEEKLY;INTERVAL=2",
            'designations'=>[['fund'=>subsplashFixtureId(809),'amount'=>['currency'=>'USD','value'=>$scheduledAmount]]],
            '_embedded'=>['profile'=>['id'=>subsplashFixtureId(2)]]]];
        if (($extraSchedule['status']??null)===$status) $rows[]=array_replace($rows[0],$extraSchedule);
        $total=count($rows);
    } elseif(str_contains($url,'/people/')){
        $kind='profiles';$rows=isset($q['filter']['id'])?array_values(array_filter($profiles,fn($p)=>in_array($p['id'],explode(',',$q['filter']['id']),true))):array_slice(array_values($profiles),0,1);
        if($unexpectedProfile && $rows)$rows[0]['id']=subsplashFixtureId(9876);
        $total=isset($q['filter']['id'])?count($rows):count($profiles);
    } else {
        if($fail && (int)$q['page']['number']===2)return ['status'=>500,'body'=>'private failure'];
        $kind='donations';$size=(int)$q['page']['size'];
        $source=array_values(array_filter($gifts,static function($gift)use($q):bool {
            if((bool)($gift['hidden']??false)!==(($q['filter']['hidden']??'false')==='true'))return false;
            if(isset($q['filter']['updated_at.min'])){
                $updated=strtotime($gift['updated_at']);
                return $updated>=strtotime($q['filter']['updated_at.min']) && $updated<=strtotime($q['filter']['updated_at.max']);
            }
            return !isset($q['filter']['auth_date.max']) || strtotime($gift['auth_date'])<=strtotime($q['filter']['auth_date.max']);
        }));
        $rows=array_slice($source,((int)$q['page']['number']-1)*$size,$size);$total=count($source);
    }
    return ['status'=>200,'body'=>json_encode(['_embedded'=>[$kind=>$rows],'total'=>$total,'count'=>count($rows)],JSON_THROW_ON_ERROR)];
};
$fail=true;processSubsplashSync($db,$transport);processSubsplashSync($db,$transport);
subsplashExpect($s->all('SELECT * FROM marketing_donations WHERE contact_id=?',[$ids[0]])===$original,'A failed second page never clears history.');
subsplashExpect(!$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(6)]['email']]),'Failed downloads do not create donor contacts.');
subsplashExpect(subsplashSettings($s)['last_error']!=='','Failure is visible in settings.');
$fail=false;subsplashQueue($s,false);
$finish=static function()use($db,$s,$transport):void {for($n=0;$n<30;$n++){processSubsplashSync($db,$transport);$state=subsplashSettings($s);if($state['last_error']!=='')throw new RuntimeException($state['last_error']);if($state['phase']==='idle' && $state['last_success_at'])return;}throw new RuntimeException('Sync did not finish.');};
$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect(($s->one('SELECT recurring_id FROM marketing_donations WHERE subsplash_id=?',[$gifts[0]['id']])['recurring_id']??null)===subsplashFixtureId(910),'Published gift retains its recurring plan.');
subsplashExpect($stats['mode']==='full' && $stats['fetched']===104 && $stats['checkpoint']['version']===SUBSPLASH_SNAPSHOT_VERSION,'The first successful full download establishes a checkpoint.');
$allWindow=givingWindow([],new DateTimeImmutable('2026-11-01 23:30:00',$zone));
$linkedWindow=givingWindow(['scope'=>'audience'],$allWindow['now']);
$review=givingUnmatchedReview($s,$linkedWindow,[],true);
subsplashExpect($review['total']===2 && (int)$review['summary']['profiles']===1 && (int)$review['summary']['gifts']===14
    && (int)$review['summary']['net']===14*12000 && (int)$review['summary']['missing']===1,
    'Review counts unmatched processed gifts even when hidden, and does not count anonymous gifts as a donor.');
$byIssue=array_column($review['rows'],null,'issue');
$reviewId=$byIssue['restricted']['id'];
$details=givingUnmatchedReview($s,$allWindow,['profile'=>$reviewId,'per_page'=>10,'page'=>2],false);
subsplashExpect($details['total']===13 && count($details['rows'])===3 && !isset($details['rows'][0]['gift_id'])
    && !isset($details['rows'][0]['profile_id']) && isset($byIssue['missing']),'Gift review paginates and keeps provider IDs private.');
$outside=givingWindow(['range'=>'today'],$allWindow['now']->modify('+1 day'));
subsplashExpect(givingUnmatchedReview($s,$outside,[],true)['total']===0
    && givingUnmatchedReview($s,$outside,['history'=>'all','search_id'=>subsplashFixtureId(13)],true)['summary']['gifts']==1
    && givingUnmatchedReview($s,$allWindow,['profile'=>'none'],true)['total']===1,
    'The review honors local dates, all history, exact donation search, and the no-profile group.');
$dashboard=givingDashboard($s,$linkedWindow);
subsplashExpect($dashboard['count']===89 && $dashboard['net']===89*12000 && $dashboard['fees']===89*345,'Published fee and net totals reconcile.');
subsplashExpect($dashboard['groups']['Funds and Sub-Funds']['Missions › Pantry']===10000 && $dashboard['groups']['Funds and Sub-Funds']['Missions']===2345,'Splits and sub-funds are allocated only once.');
subsplashExpect($dashboard['schedules']['active']===1 && $dashboard['schedules']['forecast']===4500*26 && count($dashboard['schedules']['rows'])===4,'Only active schedules count toward projections.');
subsplashExpect(count(givingSchedules($s,$ids[1])['rows'])===4 && !givingSchedules($other)['rows'],'Profiles and audiences isolate schedules.');
$allGifts=givingDashboard($s,$allWindow);
subsplashExpect($dashboard['recurringDonors']===1 && $allGifts['recurringDonors']===1,
    'Both dashboard scopes count connections with posted recurring gifts.');
$dailyGifts=givingTrendGifts($s,$allWindow,'2026-11-01','net')['gifts'];
$byName=array_column($dailyGifts,null,'name');
subsplashExpect(count(array_filter($dailyGifts,static fn($gift)=>$gift['recurring']))===1,
    'Only the recurring gift is marked, even for a donor who also gives one-time gifts.');
subsplashExpect(count($dailyGifts)===103 && count(givingTrendGifts($s,$linkedWindow,'2026-11-01','gross')['gifts'])===89
    && count(array_filter($dailyGifts,static fn($gift)=>$gift['unmatched']))===13 && !$byName['Anonymous']['unmatched']
    && $byName['Anonymous']['lifetime']==='—' && $byName['Anonymous']['contact_id']===null
    && !$byName['Anonymous']['no_email'] && !$byName['Restricted Subsplash Profile']['no_email']
    && !$byName['Anonymous']['thanked'] && !$byName['Restricted Subsplash Profile']['thanked']
    && $byName['Restricted Subsplash Profile']['lifetime']==='$1,560.00' && $byName['Restricted Subsplash Profile']['contact_id']===null
    && in_array('Card',array_column($dailyGifts,'method'),true),
    'The dialog follows the match switch and never exposes a profile link or combined lifetime for anonymous gifts.');
subsplashExpect($dashboard['paymentMethods']==['card'=>12000,'check'=>12000,'cash'=>12000,'other'=>12000,'unknown'=>85*12000]
    && $allGifts['paymentMethods']==['card'=>24000,'check'=>12000,'cash'=>12000,'other'=>12000,'ach'=>12000,'unknown'=>97*12000],
    'Net payment categories count each linked, anonymous and unmatched gift once under the selected scope.');
subsplashExpect($dashboard['grossPaymentMethods']['card']===12345 && $allGifts['grossPaymentMethods']['card']===24690
    && $allGifts['grossPaymentMethods']['ach']===12345 && array_sum($dashboard['grossPaymentMethods'])===$dashboard['gross']
    && array_sum($allGifts['grossPaymentMethods'])===$allGifts['gross'],
    'Both gross payment breakdowns include fees and follow the same scope as Gross Giving.');
subsplashExpect($allGifts['count']===103 && $allGifts['net']===103*12000 && $allGifts['gross']===103*12345 && $allGifts['fees']===103*345
    && $allGifts['unmatchedCount']===14 && $allGifts['unmatchedNet']===14*12000 && $allGifts['anonymousCount']===1,
    'The default dashboard counts processed gifts once, including unlinked Transfer Pending gifts and excluding pending payments.');
subsplashExpect($allGifts['timeline']['2026-11-01']===[103,103*12000] && (int)$allGifts['summary']['mtd']===103*12000
    && $allGifts['grossTimeline']['2026-11-01']===[103,103*12345]
    && (int)$allGifts['summary']['ytd']===103*12000 && array_sum($allGifts['groups']['Gift Type'])===$allGifts['net']
    && array_sum($allGifts['groups']['Funds and Sub-Funds'])===$allGifts['gross'],
    'The trend, calendar totals and breakdowns use the same gift population.');
subsplashExpect(count($allGifts['cohorts']['all'])===7 && count($dashboard['cohorts']['all'])===6
    && $dashboard['unmatchedCount']===0 && $allGifts['donors']['profile:'.subsplashFixtureId(7)]['gifts']===13,
    'An unlinked profile counts once. A gift without a profile adds no donor.');
foreach (['audience'=>$dashboard,'subsplash'=>$allGifts] as $scope=>$totals) {
    $reportWindow=audienceAiReportWindow(['dataset'=>'giving','scope'=>$scope,'timezone'=>$zone->getName(),
        'start'=>$allWindow['start']->format('Y-m-d'),'end'=>$allWindow['end']->format('Y-m-d')]);
    $reports=new AudienceAiQueries($s,$reportWindow);
    $noModel=static fn()=>throw new RuntimeException('Preset giving questions must use dashboard calculations.');
    foreach (AUDIENCE_AI_GIVING_QUESTIONS as $topic=>$prompt) {
        $answer=$reports->givingReply($prompt,'',microtime(true)+10,null,$noModel);
        $evidence=$answer['evidence'];
        $rows=$evidence['tables'][0]['rows'];
        subsplashExpect($answer['interpretation']==='calculated' && $evidence['window']===$reportWindow
            && !str_contains(json_encode($answer,JSON_THROW_ON_ERROR),'@example.invalid') && match ($topic) {
                'change'=>$rows[0]['net']===givingUsd($totals['net']) && $rows[0]['gifts']===(string)$totals['count'],
                'fees'=>$rows[0]['fees']===givingUsd($totals['fees']) && $rows[0]['gross']===givingUsd($totals['gross']),
                'recurring'=>array_column($rows,'net','type')['Recurring']==='$120.00'
                    && array_column($rows,'share','type')['Recurring']===number_format(100/$totals['count'],1).'%',
            },'Analytics AI reconciles '.$topic.' to the '.$scope.' dashboard without contact details.');
    }
}
$db->begin_transaction();
try {
    $s->write("UPDATE marketing_subsplash_gifts SET donated_at='2026-07-16 12:00:00' WHERE audience_id=? AND run_key=? AND remote_id=?",
        [$s->audienceId,$stats['checkpoint']['run'],subsplashFixtureId(13)]);
    $s->write("INSERT INTO marketing_subsplash_gifts (audience_id,run_key,remote_id,donated_at,amount,source_status)
        VALUES (?,?,?,'2026-11-01 18:00:00',123,'paid')",[$s->audienceId,bin2hex(random_bytes(16)),subsplashFixtureId(1)]);
    $s->write("UPDATE marketing_giving_schedules SET contact_id=NULL WHERE audience_id=? AND status='active'",[$s->audienceId]);
    $comparison=givingDashboard($s,$allWindow);
    subsplashExpect($comparison['priorCount']===1 && $comparison['previous']===12000 && $comparison['count']===102
        && $comparison['cohorts']['retained']===['profile:'.subsplashFixtureId(7)] && $comparison['retention']===100.0,
        'The comparison tracks unmatched profiles across periods and excludes unpublished runs.');
    subsplashExpect($comparison['schedules']['active']===1 && givingSchedules($s)['active']===0,
        'Only the all-gifts view projects unmatched schedules.');
    $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,subsplash_id) VALUES
        (?,'2026-11-01 18:00:00',120.00,'Import','Fixture',NULL),
        (?,'2026-07-16 12:00:00',20.01,'Manual Entry','Fixture',NULL),
        (?,'2026-11-01 18:00:00',120.00,'Subsplash','Fixture',?)",[$ids[0],$ids[0],$otherPerson,subsplashFixtureId(6)]);
    $mixed=givingDashboard($s,$allWindow);
    $matched=givingDashboard($s,array_replace($allWindow,['scope'=>'audience']));
    subsplashExpect($mixed['count']===$matched['count']+13 && $mixed['unmatchedCount']===13
        && $mixed['net']===$matched['net']+$mixed['unmatchedNet'] && $mixed['net']===103*12000
        && $mixed['previous']===$matched['previous']+12000 && $mixed['previous']===14001
        && $mixed['priorCount']===2 && $mixed['known']===102 && $mixed['anonymousCount']===1,
        'Only unposted gifts in this audience are added, even with equal amounts and dates or a provider ID in another audience.');
    subsplashExpect(array_sum(array_column($mixed['timeline'],1))===$mixed['net']
        && array_sum($mixed['groups']['Gift Type'])===$mixed['net']
        && (int)$mixed['summary']['mtd']===$mixed['net'] && (int)$mixed['summary']['ytd']===$mixed['net']+$mixed['previous'],
        'Including unmatched gifts preserves the mixed ledger in all time windows and breakdowns.');
} finally { $db->rollback(); }
$api=subsplashApiActivity($s,subsplashSettings($s));
subsplashExpect($api['failed']>0 && $api['last'] && $api['requests']===array_sum($api['hours']) && $stats['added']===89,'Only measured calls appear in the activity monitor.');
$scheduledAmount=5500;
$profileRequests=array_values(array_filter($requests,fn($request)=>isset($request['query']['filter']['id'])));
subsplashExpect(count($profileRequests)===1 && count(explode(',',$profileRequests[0]['query']['filter']['id']))===7 && $profileRequests[0]['query']['include']==='address','Donor profiles and expanded mailing addresses are downloaded together in a bounded batch.');
foreach($expected as $id=>$person)subsplashExpect($s->one('SELECT email,first_name,last_name,email_status,is_archived,custom_json FROM marketing_contacts WHERE id=?',[$id])
    ===array_replace($person,['first_name'=>'Source name','last_name'=>'Donor']),'First sync refreshes names and preserves all five email states, archive flags and unrelated fields.');
subsplashExpect($s->givingSummary($ids[0])['amount']!=='999.00','First sync replaces prior imported history.');
$new=$s->one('SELECT id,email_status FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(6)]['email']]);subsplashExpect($new['email_status']==='non-subscribed','New donors are Non-Subscribed.');
subsplashExpect($other->givingSummary($otherPerson)['amount']==='5.00','Other audiences remain untouched.');
$contactFields=$s->fields();$phoneField=array_values(array_filter($contactFields,fn($field)=>$field['field_type']==='phone'))[0];$addressField=array_values(array_filter($contactFields,fn($field)=>$field['field_type']==='address'))[0];
$newPerson=$s->person((int)$new['id']);
subsplashExpect($newPerson['custom'][$phoneField['id']]==='+12535550101' && str_contains($newPerson['custom'][$addressField['id']],'123 Example Street'),'New donors receive available mailing address and phone details in audience fields.');
$profiles[subsplashFixtureId(6)]['first_name']=' Updated ';
$profiles[subsplashFixtureId(6)]['last_name']='Name';
$profiles[subsplashFixtureId(6)]['phone_number']['significant']='2535550199';
$profiles[subsplashFixtureId(6)]['_embedded']['address']['street']="Different source street\nUnit 2";
$sparePhone=$s->saveField(['merge_tag'=>'ALTERNATE','label'=>'Alternate','field_type'=>'phone'],0,0);
$s->write('UPDATE marketing_contacts SET custom_json=JSON_SET(custom_json,?,?) WHERE id=?',['$."'.$sparePhone.'"','2535550177',$new['id']]);
$updates=static fn()=>$s->all("SELECT details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='contact_updated' AND actor_label='Subsplash Sync' ORDER BY id",[$new['id']]);
$beforeUpdates=count($updates());
$profiles[subsplashFixtureId(1)]['phone']='2535550123';
$total=(int)$s->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?',[$s->audienceId])['n'];
subsplashExpect($total===89,'Distinct source IDs with identical date/amount are retained; restricted profiles and pending gifts excluded.');
subsplashExpect(array_filter(subsplashDonationChart($s,strtotime('2026-11-02 06:00:00 UTC'),$zone)['bins'])===[88=>89],
    'The chart counts each included donation once at the provider time, regardless of the date of the sync.');
$requests=[];subsplashQueue($s,false);$finish();subsplashExpect((int)$s->one('SELECT COUNT(*) n FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=?',[$s->audienceId])['n']===$total,'An empty incremental download preserves all prior gifts.');
$stats=audienceJson(subsplashSettings($s)['stats_json']);
$refreshedDonor=$s->person((int)$new['id']);
subsplashExpect($refreshedDonor['first_name']==='Updated' && $refreshedDonor['last_name']==='Name'
    && $refreshedDonor['custom'][$phoneField['id']]==='+12535550199' && $refreshedDonor['custom'][$sparePhone]==='2535550177'
    && $refreshedDonor['custom'][$addressField['id']]==="Different source street\nUnit 2\nExample City\nTN\n37024\nUS"
    && $refreshedDonor['version']===$newPerson['version']+1,'An empty donation delta still updates existing details together, leaving secondary fields alone.');
subsplashExpect(count($updates())===$beforeUpdates+1 && audienceJson($updates()[$beforeUpdates]['details_json'])===
    ['origin'=>'Subsplash','changed_fields'=>['first_name','last_name','custom:'.$addressField['id'],'custom:'.$phoneField['id']]],
    'One audit event records only the fields that changed, without new contact values.');
$again=givingDashboard($s,$linkedWindow);
subsplashExpect($again['paymentMethods']===$dashboard['paymentMethods']
    && givingDashboard($s,$allWindow)['paymentMethods']===$allGifts['paymentMethods'],
    'Incremental copies preserve payment methods in both scopes.');
subsplashExpect($again['groups']===$dashboard['groups'] && $again['schedules']['forecast']===5500*26 && $stats['updated']===0 && $stats['added']===0,'Incremental copies preserve metadata and refresh commitments.');
foreach (['active','increased','canceled','failed','long_term'] as $op) {
    [$sql,$params]=audienceCompileRules(['field'=>'giving:schedule','operator'=>$op],audienceRuleCatalog([],[],[]));
    subsplashExpect((bool)$s->one("SELECT c.id FROM marketing_contacts c WHERE c.id=? AND ($sql)",[$ids[1],...$params]),'Recurring condition '.$op);
}
$denySchedules=true;subsplashQueue($s,false);$finish();
subsplashExpect(!givingSchedules($s)['available'] && $s->givingSummary($ids[1])['total']>0,'An unavailable optional feed suppresses stale projections but keeps published giving.');
$denySchedules=false;
subsplashExpect(($s->one('SELECT recurring_id FROM marketing_donations WHERE subsplash_id=?',[$gifts[0]['id']])['recurring_id']??null)===subsplashFixtureId(910),'Published gift retains its recurring plan.');
subsplashExpect($stats['mode']==='incremental' && $stats['fetched']===0 && $stats['downloaded']===104,'Later runs request only changed donations and retain the full published snapshot.');
subsplashExpect(isset($requests[0]['query']['filter']['updated_at.min'],$requests[0]['query']['filter']['updated_at.max']) && !isset($requests[0]['query']['filter']['auth_date.max']),'Incremental requests use a bounded updated-at window.');
subsplashExpect($s->person((int)$new['id'])['version']===$refreshedDonor['version'] && count($updates())===$beforeUpdates+1,
    'Identical profile refreshes do not increment the version or trigger another update.');
subsplashExpect($s->person($ids[0])['custom'][$phoneField['id']]==='2535550123' && $s->person($ids[0])['email_status']===$expected[$ids[0]]['email_status'],'Existing contacts receive missing phone details without changing email permission.');
subsplashReject(fn()=>$s->saveDonation($ids[0],['amount'=>'1.00','donated_at'=>'2026-01-01']));
$gift=$s->one('SELECT * FROM marketing_donations WHERE contact_id=? LIMIT 1',[$ids[0]]);subsplashReject(fn()=>$s->deleteDonation($ids[0],(int)$gift['id'],(int)$gift['version']));
$s->mutatePerson($ids[1],(int)$s->person($ids[1])['version'],'delete');
$recent=gmdate('Y-m-d\TH:i:s\Z',time()-90);
$gifts[1]['status']='refunded';$gifts[1]['updated_at']=$recent;
$gifts[2]['status']='deleted';$gifts[2]['updated_at']=$recent;
$gifts[]=subsplashFixtureGift(105)+['updated_at'=>$recent,'hidden'=>true];
$profiles[subsplashFixtureId(2)]['email']="changed-$suffix@example.invalid";
$profiles[subsplashFixtureId(1)]['email']="changed-existing-$suffix@example.invalid";
$profiles[subsplashFixtureId(1)]['last_name']='Corrected';
$profiles[subsplashFixtureId(6)]['first_name']=' ';
$profiles[subsplashFixtureId(6)]['last_name']=['invalid'];
$profiles[subsplashFixtureId(6)]['phone_number']=null;
$profiles[subsplashFixtureId(6)]['_embedded']['address']=['street'=>'Partial street'];
subsplashQueue($s,false);$finish();
subsplashExpect(!$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(2)]['email']]),'Deleted donors cannot be recreated even after their source email changes.');
subsplashExpect((int)$s->one('SELECT COUNT(*) n FROM marketing_donations WHERE contact_id=?',[$ids[1]])['n']===0,'Deleted donor gifts stay deleted.');
subsplashExpect($s->person((int)$new['id'])['custom']===$refreshedDonor['custom']
    && $s->person((int)$new['id'])['first_name']==='Updated' && $s->person((int)$new['id'])['last_name']==='Name'
    && count($updates())===$beforeUpdates+1,'Missing, malformed and partial details never erase existing data.');
$stats=audienceJson(subsplashSettings($s)['stats_json']);
$linkedDonor=$s->person($ids[0]);
subsplashExpect($linkedDonor['last_name']==='Corrected' && $linkedDonor['email']===$expected[$ids[0]]['email']
    && $linkedDonor['email_status']==='subscribed' && $linkedDonor['is_archived']
    && !$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(1)]['email']])
    && $stats['contact_review']===[$ids[0]=>'email'],'Stable identities follow name corrections while preserving subscribed addresses and flagging only the local ID for review.');
subsplashExpect($stats['mode']==='incremental' && $stats['fetched']===3 && $stats['downloaded']===105,'Incremental downloads merge changed and new hidden gifts with the previous snapshot.');
subsplashExpect(!$s->one('SELECT id FROM marketing_donations WHERE subsplash_id IN (?,?)',[subsplashFixtureId(2),subsplashFixtureId(3)]) && $s->one('SELECT id FROM marketing_donations WHERE contact_id=? AND subsplash_id=?',[$ids[0],subsplashFixtureId(105)])!==null,'Refund and deletion updates remove old giving while new hidden gifts are included.');

// A failed delta must not advance the checkpoint or discard its published base.
$published=$s->all('SELECT d.* FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=? ORDER BY d.id',[$s->audienceId]);
$checkpoint=$stats['checkpoint'];
foreach($gifts as &$changedGift)$changedGift['updated_at']=$recent;
unset($changedGift);
$fail=true;subsplashQueue($s,false);processSubsplashSync($db,$transport);processSubsplashSync($db,$transport);
$failedStats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect(subsplashSettings($s)['last_error']!=='' && $failedStats['checkpoint']===$checkpoint,'An interrupted incremental run retains its previous checkpoint.');
subsplashExpect($s->all('SELECT d.* FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=? ORDER BY d.id',[$s->audienceId])===$published,'An interrupted incremental run leaves published history untouched.');
$fail=false;subsplashQueue($s,false);$finish();
subsplashExpect((int)$s->one('SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=?',[$s->audienceId])['n']===105,'A successful retry removes abandoned staging rows without duplicating gifts.');

$checkpoint=audienceJson(subsplashSettings($s)['stats_json'])['checkpoint'];$unexpectedProfile=true;subsplashQueue($s,false);
for($n=0;$n<20 && subsplashSettings($s)['last_error']==='';$n++)processSubsplashSync($db,$transport);
subsplashExpect(str_contains(subsplashSettings($s)['last_error'],'unexpected donor profile') && audienceJson(subsplashSettings($s)['stats_json'])['checkpoint']===$checkpoint,'An unexpected profile in a batch fails safely without publishing or advancing the checkpoint.');
$unexpectedProfile=false;

$readGifts = fn()=>$s->all('SELECT d.* FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id WHERE c.audience_id=? ORDER BY d.id',[$s->audienceId]);
$readVersions = fn()=>$s->all('SELECT id,version FROM marketing_contacts WHERE audience_id=? ORDER BY id',[$s->audienceId]);
$unchanged=$readGifts();$versions=$readVersions();$completeProfiles=$profiles;
$withoutStatus=$completeProfiles;
unset($withoutStatus[subsplashFixtureId(1)]['status']);
foreach ([array_slice($completeProfiles,1,null,true),[],$withoutStatus] as $profiles) {
    subsplashQueue($s,false);
    for($n=0;$n<20 && subsplashSettings($s)['last_error']==='';$n++)processSubsplashSync($db,$transport);
    subsplashExpect(str_contains(subsplashSettings($s)['last_error'],'omitted')
        && audienceJson(subsplashSettings($s)['stats_json'])['checkpoint']===$checkpoint
        && $readGifts()===$unchanged && $readVersions()===$versions,'Missing profile results cannot replace published history.');
}
$profiles=$completeProfiles;subsplashQueue($s,false);$finish();
subsplashExpect($readGifts()===$unchanged && $readVersions()===$versions,'No-op sync retains gift IDs and connection versions.');

// Version 3 stored only the status and ID of a transfer awaiting payout. It may
// never change inside the next incremental window, so re-read it on upgrade.
$stats=audienceJson(subsplashSettings($s)['stats_json']);
$stats['checkpoint']['version']=3;
$s->write('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=?',[json_encode($stats,JSON_THROW_ON_ERROR),$s->audienceId]);
$s->write("UPDATE marketing_subsplash_gifts SET source_status='transfer pending' WHERE audience_id=? AND run_key=? AND remote_id=?",
    [$s->audienceId,$stats['checkpoint']['run'],subsplashFixtureId(104)]);
$gifts[103]['status']='transfer pending';
$gifts[3]['instrument_type']='Cash';
$gifts[103]['updated_at']='2026-11-01T18:00:00Z';
$beforeTransfer=$s->givingSummary($ids[0]);
subsplashQueue($s,false);$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
$awaiting=$s->givingSummary($ids[0]);
subsplashExpect($stats['mode']==='full' && $stats['added']===1 && (int)$awaiting['total']===(int)$beforeTransfer['total']+1
    && (int)$awaiting['amount']===(int)$beforeTransfer['amount']+120,'An existing Transfer Pending gift enters lifetime giving during the upgrade refresh.');
$pendingRows=$readGifts();
// A completed sync updates the timestamp even when every giving figure stays the same.
$withLatestSync=static fn(array $report): array => array_replace($report,['lastSync'=>subsplashSettings($s)['last_success_at']]);
// Exercise a distinct timestamp even when both syncs finish in the same second.
$s->write('UPDATE marketing_subsplash_state SET last_success_at=last_success_at-INTERVAL 1 MINUTE WHERE audience_id=?',[$s->audienceId]);
$pendingTotals=givingDashboard($s,$allWindow);
subsplashExpect(!isset($pendingTotals['paymentMethods']['check']) && $pendingTotals['paymentMethods']['cash']===24000,
    'A payment method correction alone updates the published gift.');
foreach ([5,12,103] as $index) {
    $gifts[$index]['status']='paid';
    $gifts[$index]['updated_at']=gmdate('Y-m-d\TH:i:s\Z',time()-90);
}
subsplashQueue($s,false);$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect($pendingTotals['lastSync'] < subsplashSettings($s)['last_success_at'],'The completed sync advances the last successful sync time.');
subsplashExpect($stats['mode']==='incremental' && $stats['added']===0 && $stats['updated']===0
    && (int)$s->one("SELECT COUNT(*) n FROM marketing_subsplash_gifts WHERE audience_id=? AND run_key=? AND source_status='paid' AND remote_id IN (?,?,?)",
        [$s->audienceId,$stats['checkpoint']['run'],subsplashFixtureId(6),subsplashFixtureId(13),subsplashFixtureId(104)])['n']===3
    && $s->givingSummary($ids[0])===$awaiting && $readGifts()===$pendingRows && givingDashboard($s,$allWindow)===$withLatestSync($pendingTotals),
    'Paid replaces Transfer Pending by gift ID without changing donation rows, lifetime giving or inclusive dashboard totals.');

// Legacy checkpoints have donation amounts but no pre-fee breakdown. A fresh delta would miss unchanged gifts.
$legacyKey=audienceJson(subsplashSettings($s)['stats_json'])['checkpoint']['run'];
$s->write('UPDATE marketing_subsplash_gifts SET gross_cents=NULL,fee_cents=NULL WHERE audience_id=? AND run_key=? AND amount>0',[$s->audienceId,$legacyKey]);
$s->write('UPDATE marketing_donations d JOIN marketing_contacts c ON d.contact_id=c.id SET d.gross_cents=NULL,d.fee_cents=NULL
    WHERE c.audience_id=? AND d.subsplash_id IS NOT NULL',[$s->audienceId]);
subsplashQueue($s,false);$finish();
$backfill=givingDashboard($s,$linkedWindow);
subsplashExpect(audienceJson(subsplashSettings($s)['stats_json'])['mode']==='full'
    && $backfill['count']>0 && $backfill['known']===$backfill['count'] && $backfill['gross']-$backfill['fees']===$backfill['net'],
    'The first authorized sync backfills unchanged gifts and reconciles all gross amounts and fees.');

// A daily full refresh reconciles hard removals that cannot appear in a delta.
$stats=audienceJson(subsplashSettings($s)['stats_json']);$stats['checkpoint']['full_at']=gmdate('Y-m-d H:i:s',time()-90000);
$s->write('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=?',[json_encode($stats,JSON_THROW_ON_ERROR),$s->audienceId]);
$gifts=array_values(array_filter($gifts,fn($gift)=>$gift['id']!==subsplashFixtureId(105)));
subsplashQueue($s,false);$finish();$stats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect($stats['mode']==='full' && $stats['fetched']===104 && !$s->one('SELECT id FROM marketing_donations WHERE contact_id=? AND subsplash_id=?',[$ids[0],subsplashFixtureId(105)]),'The daily full refresh removes gifts absent from the source and renews its checkpoint.');

// Even a matching provider total of zero cannot explain the loss of every gift.
$validGifts=$gifts;
$gifts=[];
$published=$readGifts();
$stats['checkpoint']['full_at']=gmdate('Y-m-d H:i:s',time()-90000);
$s->write('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=?',[json_encode($stats,JSON_THROW_ON_ERROR),$s->audienceId]);
subsplashQueue($s,false);
for($n=0;$n<20 && subsplashSettings($s)['last_error']==='';$n++)processSubsplashSync($db,$transport);
$failed=subsplashSettings($s);
subsplashExpect(str_contains($failed['last_error'],'empty donation history')
    && audienceJson($failed['stats_json'])['checkpoint']===$stats['checkpoint']
    && $published!==[] && $readGifts()===$published,'An unexpectedly empty full refresh must preserve published gifts and the checkpoint.');
$gifts=$validGifts;
subsplashQueue($s,false);$finish();
subsplashExpect($readGifts()===$published,'A complete retry after an empty refresh keeps the same donations.');

// Simulate an opted-in flow after a clean baseline. The fixture never sends messages.
$cutoff=['at'=>gmdate('Y-m-d H:i:s',time()-3600),'contact'=>(int)$s->one('SELECT MAX(id) id FROM marketing_contact_events')['id']];
$flowId=$s->saveFlow('Sync test '.$suffix,audienceFlowDefault('donor-large'));
$s->write("UPDATE marketing_flows SET state='running',cursor_json=? WHERE id=?",[json_encode(['giving_after'=>$cutoff],JSON_THROW_ON_ERROR),$flowId]);
$newAt=gmdate('Y-m-d\TH:i:s\Z',time()-90);
$events=static fn()=>array_column($s->all("SELECT event_type FROM marketing_contact_events WHERE contact_id=? AND id>?
    AND event_type IN ('gift_recurring','gift_canceled','donation_added') ORDER BY id",[$new['id'],$cutoff['contact']]),'event_type');
$gifts[]=array_replace(subsplashFixtureGift(702,6),['updated_at'=>$newAt,'auth_date'=>gmdate('Y-m-d\TH:i:s\Z',time()-7200)]);
subsplashQueue($s,false);$finish();
$achNow=(new DateTimeImmutable($newAt))->setTimezone($zone);
$achWindow=givingWindow(['range'=>'30','scope'=>'audience'],$achNow);
$inclusiveWindow=givingWindow(['range'=>'30'],$achNow);
$baseline=givingDashboard($s,$achWindow);
$lifetime=$s->givingSummary((int)$new['id']);
$newIndex=count($gifts);
$ach=['updated_at'=>$newAt,'auth_date'=>$newAt,'status'=>'pending','instrument_type'=>'ACH','frequency'=>'recurring',
    'total_amount'=>['value'=>50505,'currency'=>'USD'],'total_fee'=>['value'=>505,'currency'=>'USD']];
$gifts[]=$ach+subsplashFixtureGift(701,6);
subsplashQueue($s,false);$finish();
$processing=givingDashboard($s,$achWindow);
subsplashExpect($processing['recurringDonors']===$baseline['recurringDonors'],'Pending recurring ACH does not qualify as a posted payment.');
subsplashExpect($processing['count']===$baseline['count']+1 && $processing['net']===$baseline['net']+50000
    && $processing['gross']===$baseline['gross']+50505 && $processing['fees']===$baseline['fees']+505
    && $processing['pendingCount']===1 && $processing['pendingNet']===50000
    && (int)$processing['summary']['pending_mtd']===50000 && (int)$processing['summary']['pending_ytd']===50000
    && $processing['donors'][$new['id']]['net']===($baseline['donors'][$new['id']]['net']??0)+50000
    && $processing['paymentMethods']['ach']===($baseline['paymentMethods']['ach']??0)+50000
    && array_sum(array_column($processing['timeline'],1))===$processing['net']
    && array_sum(array_column($processing['grossTimeline'],1))===$processing['gross']
    && $s->givingSummary((int)$new['id'])===$lifetime && $events()===[],
    'Matched pending ACH is provisional across the dashboard and has no impact on lifetime giving or flows.');
$gifts[$newIndex]['status']='transfer pending';
$extraSchedule=['id'=>subsplashFixtureId(988),'created_at'=>$newAt,'status'=>'active','_embedded'=>['profile'=>['id'=>subsplashFixtureId(6)]]];
subsplashQueue($s,false);$finish();
subsplashExpect($events()===['donation_added','gift_recurring'],'Only a new, post-activation gift and a fresh recurring commitment publish events.');
$transferring=givingDashboard($s,$achWindow);
subsplashExpect($transferring['recurringDonors']===$baseline['recurringDonors']+1,'The donor qualifies once ACH is posted.');
$processedLifetime=$s->givingSummary((int)$new['id']);
subsplashExpect($transferring['pendingCount']===0 && $transferring['pendingNet']===0
    && $transferring['net']===$processing['net'] && $transferring['count']===$processing['count']
    && $transferring['gross']===$processing['gross'] && $transferring['fees']===$processing['fees']
    && $transferring['timeline']===$processing['timeline'] && $transferring['donors']===$processing['donors']
    && (int)$processedLifetime['total']===(int)$lifetime['total']+1,
    'Transfer Pending moves ACH into history without changing the dashboard amounts, counts or attribution.');
$gifts[$newIndex]['status']='paid';
subsplashQueue($s,false);$finish();
subsplashExpect($events()===['donation_added','gift_recurring'] && givingDashboard($s,$achWindow)===$withLatestSync($transferring)
    && $s->givingSummary((int)$new['id'])===$processedLifetime,
    'Pending ACH to Transfer Pending to Paid produces one gift and one giving event.');
$extraSchedule['status']='canceled';
subsplashQueue($s,false);$finish();
subsplashExpect($events()===['donation_added','gift_recurring','gift_canceled'],'Explicit cancellation publishes one event.');
subsplashExpect(givingDashboard($s,$achWindow)['recurringDonors']===$transferring['recurringDonors'],
    'A later cancellation retains the recurring donor in the payment period.');
$extraSchedule=null;
subsplashQueue($s,false);$finish();
subsplashExpect(count($events())===3,'A missing schedule is not a cancellation.');

// A previous release kept only the IDs of pending payments. The next authorized
// full refresh must restore unchanged ACH payments even outside the delta window.
$oldCheckpoint=audienceJson(subsplashSettings($s)['stats_json']);
$oldCheckpoint['checkpoint']['version']=SUBSPLASH_SNAPSHOT_VERSION-1;
$s->write('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=?',[json_encode($oldCheckpoint,JSON_THROW_ON_ERROR),$s->audienceId]);
$beforeLinked=givingDashboard($s,$achWindow);
$beforeInclusive=givingDashboard($s,$inclusiveWindow);
$achEmail="ach-existing-$suffix@example.invalid";
$achContact=$s->savePerson(['email'=>$achEmail,'email_status'=>'non-subscribed']);
foreach ([8=>$achEmail,9=>"ach-new-$suffix@example.invalid"] as $profileId=>$mail) {
    $profiles[subsplashFixtureId($profileId)]=['id'=>subsplashFixtureId($profileId),'org_key'=>'TEST0001',
        'email'=>$mail,'phone'=>'2535550155','status'=>'active'];
}
$beforePerson=$s->person($achContact);
$achStart=count($gifts);
$unchangedAch=['updated_at'=>'2020-01-01T00:00:00Z']+$ach;
foreach ([6,8,9,7] as $i=>$profileId) $gifts[]=$unchangedAch+subsplashFixtureGift(703+$i,$profileId);
unset($gifts[$achStart+3]['_embedded']['profile']);
subsplashQueue($s,false);$finish();
$linkedAch=givingDashboard($s,$achWindow);
$allAch=givingDashboard($s,$inclusiveWindow);
subsplashExpect(!in_array($achContact,$linkedAch['cohorts']['needs_thanks'],true)
    && $linkedAch['donorShares']['unmatched_pending']===round(100/count($linkedAch['cohorts']['all']),1)
    && $linkedAch['donorShares']['needs_thanks']===round(100*count($linkedAch['cohorts']['needs_thanks'])/count($linkedAch['cohorts']['all']),1),
    'Pending-only donors count in the period total but not in the unthanked group.');
$unlinkedProfiles=count(array_filter($allAch['cohorts']['all'],'is_string'));
subsplashExpect($unlinkedProfiles>0 && $allAch['donorShares']['unmatched_pending']===round(100*(1+$unlinkedProfiles)/count($allAch['cohorts']['all']),1),
    'Each unmatched profile and pending-only donor counts once, excluding anonymous gifts and donors with a posted gift.');
$achDay=givingTrendGifts($s,$inclusiveWindow,$achNow->format('Y-m-d'),'net');
$pendingRowsForContact=array_values(array_filter($achDay['gifts'],static fn($gift)=>$gift['contact_id']===$achContact));
$achMember=static function(string $method,string $basis='net')use($s,$achContact,$achNow):bool{
    $rule=['field'=>'giving:payment_method','operator'=>$basis,'value'=>$method,'period'=>'between',
        'start_date'=>$achNow->format('Y-m-d'),'end_date'=>$achNow->format('Y-m-d'),'timezone'=>$achNow->getTimezone()->getName()];
    [$where,$params]=$s->where(['archived'=>'all'],$rule);
    return (bool)$s->one("SELECT c.id FROM marketing_contacts c WHERE c.id=? AND $where",[$achContact,...$params]);
};
subsplashExpect($achMember('any') && $achMember('ach') && $achMember('ach','gross') && !$achMember('card'),
    'The pending-only connection belongs to Gifts and both ACH segments.');
subsplashExpect(count($pendingRowsForContact)===1 && $pendingRowsForContact[0]['method']==='ACH (pending)'
    && $pendingRowsForContact[0]['net']==='$500.00' && $pendingRowsForContact[0]['gross']==='$505.05'
    && $pendingRowsForContact[0]['donation_id']===null && !$pendingRowsForContact[0]['thanked'] && $pendingRowsForContact[0]['lifetime']==='$0.00',
    'Pending ACH is shown but has no posted gift to highlight or include in lifetime net.');
subsplashExpect($linkedAch['pendingCount']===2 && $linkedAch['pendingNet']===100000
    && $linkedAch['count']===$beforeLinked['count']+2 && $linkedAch['donors'][$achContact]['net']===50000
    && $allAch['pendingCount']===4 && $allAch['pendingNet']===200000 && $allAch['count']===$beforeInclusive['count']+4
    && $allAch['unmatchedCount']===$beforeInclusive['unmatchedCount']+2 && $allAch['anonymousCount']===$beforeInclusive['anonymousCount']+1
    && !$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(9)]['email']])
    && $s->person($achContact)===$beforePerson && count($events())===3,
    'Equal pending ACH payments retain distinct IDs, respect the visibility switch and never create or enrich contacts.');
$yesterday=$achNow->modify('-1 day')->format('Y-m-d');
$historic=givingDashboard($s,givingWindow(['range'=>'custom','start'=>$yesterday,'end'=>$yesterday,'scope'=>'audience'],$achNow));
subsplashExpect(!$historic['pendingCount'] && !$historic['pendingNet'] && (int)$historic['summary']['pending_ytd']===100000,
    'The selected-period notice is independent of year-to-date pending amounts.');
subsplashQueue($s,false);$finish();
$allAch=$withLatestSync($allAch);
subsplashExpect(givingDashboard($s,$inclusiveWindow)===$allAch,'An unchanged incremental sync keeps pending ACH once.');
foreach (['paid','failed','failed','failed'] as $i=>$status) {
    $gifts[$achStart+$i]['updated_at']=$newAt;
    $gifts[$achStart+$i]['status']=$status;
}
subsplashQueue($s,false);processSubsplashSync($db,$transport);
subsplashExpect(givingDashboard($s,$inclusiveWindow)===$allAch,'Staged status changes cannot alter published dashboard totals.');
subsplashExpect($achMember('ach'),'Segments keep the last completed snapshot during a sync.');
$finish();
$afterAch=givingDashboard($s,$inclusiveWindow);
subsplashExpect(!$achMember('any') && !$achMember('ach'),'A failed pending payment leaves dashboard segments after publication.');
subsplashExpect(!$afterAch['pendingCount'] && !$afterAch['pendingNet'] && $afterAch['count']===$beforeInclusive['count']+1
    && $afterAch['net']===$beforeInclusive['net']+50000 && $afterAch['gross']===$beforeInclusive['gross']+50505
    && $afterAch['fees']===$beforeInclusive['fees']+505 && $afterAch['unmatchedCount']===$beforeInclusive['unmatchedCount']
    && (int)$s->givingSummary((int)$new['id'])['total']===(int)$processedLifetime['total']+1
    && (int)$s->givingSummary($achContact)['total']===0 && $events()===['donation_added','gift_recurring','gift_canceled','donation_added'],
    'Direct Pending to Paid posts one gift and one event. Failed payments disappear and never enter lifetime giving.');
$s->write("UPDATE marketing_flows SET state='paused' WHERE id=?",[$flowId]);

// The profile, never a blank email or a shared name, identifies donors without email.
$beforeNoEmail=$s->connectionCounts();
foreach([10=>null,11=>'invalid',12=>''] as $number=>$mail) {
    $profiles[subsplashFixtureId($number)]=['id'=>subsplashFixtureId($number),'org_key'=>'TEST0001',
        'first_name'=>'Example','last_name'=>'Donor','status'=>'active','email'=>$mail];
    $gifts[]=subsplashFixtureGift(9100+$number,$number)+['updated_at'=>$newAt];
}
$gifts[]=subsplashFixtureGift(9120,10)+['updated_at'=>$newAt];
subsplashQueue($s,false);$finish();
$linkedId=static fn(int $number)=>(int)$s->one('SELECT contact_id FROM marketing_subsplash_profiles WHERE audience_id=? AND remote_id=?',
    [$s->audienceId,subsplashFixtureId($number)])['contact_id'];
$missingId=$linkedId(10);
$showAll = givingWindow(['hide_no_email'=>'0','hide_cleaned'=>'0'],$allWindow['now']);
foreach (['net','gross'] as $basis) {
    $mixedGifts = givingTrendGifts($s,$showAll,'2026-11-01',$basis);
    $eligible = array_filter($mixedGifts['gifts'],static fn($gift)=>$gift['donation_id']!==null
        && !$gift['thanked'] && !$gift['no_email'] && !$gift['cleaned']);
    $eligibleIds = array_values(array_unique(array_column($eligible,'contact_id')));
    $assertUnthanked($mixedGifts,$eligibleIds);
    subsplashExpect($mixedGifts['unthanked_count']===count($eligibleIds),
        "The $basis button count matches the distinct donors in the filtered Connections list.");
    $withoutEmail=array_filter($mixedGifts['gifts'],static fn($gift)=>$gift['no_email']);
    subsplashExpect(count($withoutEmail)===4 && count(array_unique(array_column($withoutEmail,'contact_id')))===3
        && count(array_filter($withoutEmail,static fn($gift)=>$gift['contact_id']===$missingId))===2,
        'The gift list marks every gift from a known donor without email, including repeated gifts.');
}
$missingPerson=$s->person($missingId);
subsplashExpect(count(array_unique(array_map($linkedId,[10,11,12])))===3 && $missingPerson['email']===null
    && $missingPerson['email_status']==='no_email_address' && $missingPerson['first_name']==='Example' && $missingPerson['last_name']==='Donor'
    && (int)$s->givingSummary($missingId)['total']===2,'Names and giving history stay with each stable profile without a placeholder address.');
$afterNoEmail=$s->connectionCounts();
[$noEmailWhere,$noEmailParams]=$s->where(['status'=>['no_email_address']]);
subsplashExpect($afterNoEmail['no_email_address']===$beforeNoEmail['no_email_address']+3
    && $afterNoEmail['total']===$beforeNoEmail['total'] && $afterNoEmail['records']===$beforeNoEmail['records']+3
    && (int)$s->one("SELECT COUNT(*) n FROM marketing_contacts c WHERE $noEmailWhere",$noEmailParams)['n']===$afterNoEmail['no_email_address'],
    'The new filter counts active connections outside the email totals.');
$allFollowUp=givingDashboard($s,givingWindow(['hide_no_email'=>'0'],$allWindow['now']));
$hiddenWindow=givingWindow([],$allWindow['now']);
subsplashExpect($hiddenWindow['hideNoEmail'] && !isset(givingDashboardParams($hiddenWindow)['hide_no_email']),
    'Fresh dashboard loads hide No Email Address by default without remembering earlier switch choices.');
$hidden=givingDashboard($s,$hiddenWindow);
$expectedIds=array_values(array_diff($allFollowUp['cohorts']['needs_thanks'],array_map($linkedId,[10,11,12])));
subsplashExpect(count($expectedIds)===count($allFollowUp['cohorts']['needs_thanks'])-3
    && $hidden['cohorts']['needs_thanks']===$expectedIds && $hidden['cohorts']['all']===$allFollowUp['cohorts']['all']
    && $hidden['donorShares']['needs_thanks']===round(100*count($expectedIds)/count($allFollowUp['cohorts']['all']),1)
    && $hidden['thankYouEmails']===$allFollowUp['thankYouEmails'] && $hidden['net']===$allFollowUp['net'],
    'Hide No Email Address removes three distinct donors from follow-up only and retains the all-donor denominator.');
$assertUnthanked(['unthanked_url'=>givingConnectionsUrl(givingCohortRules($hiddenWindow)['needs_thanks'])],$expectedIds);
subsplashExpect($s->dispatchCandidateCount(['recipients_saved'=>true,'recipient_rules'=>['match'=>'all','rules'=>[
    ['field'=>'email_status','operator'=>'is','value'=>'no_email_address']]]])===0
    && $s->inboxRecipientEligibility(['contact_id'=>$missingId,'thread_id'=>null])['reasons']!==[],
    'A donor without an address is ineligible for both campaign and inbox delivery.');
foreach(['subscribe','unsubscribe'] as $action) subsplashReject(fn()=>$s->mutatePerson($missingId,(int)$missingPerson['version'],$action,['consent_note'=>'Test']));
$manualAddress=$s->person($linkedId(12));
$s->saveProfileSection((int)$manualAddress['id'],(int)$manualAddress['version'],'marketing',['email'=>"entered-$suffix@example.invalid"]);
subsplashExpect($s->person($linkedId(12))['email_status']==='non-subscribed','Adding an address does not supply consent.');
subsplashExpect(in_array($linkedId(12),givingDashboard($s,$hiddenWindow)['cohorts']['needs_thanks'],true),
    'A non-subscribed connection with an address still appears when No Email Address is hidden.');
$sharedEmail="shared-$suffix@example.invalid";
$profiles[subsplashFixtureId(10)]['email']=$sharedEmail;
$profiles[subsplashFixtureId(11)]['email']=strtoupper($sharedEmail);
$profiles[subsplashFixtureId(12)]['email']="proposed-$suffix@example.invalid";
subsplashQueue($s,false);$finish();
$review=audienceJson(subsplashSettings($s)['stats_json'])['contact_review'];
subsplashExpect($s->person($linkedId(10))['email']===null && $s->person($linkedId(11))['email']===null
    && isset($review[$linkedId(10)],$review[$linkedId(11)],$review[$linkedId(12)])
    && $s->person($linkedId(12))['email']==="entered-$suffix@example.invalid",
    'Two existing donors cannot claim one new address by processing order. Manually entered addresses also stay local.');
$profiles[subsplashFixtureId(10)]['email']=$expected[$ids[1]]['email'];
$profiles[subsplashFixtureId(11)]['email']=null;
subsplashQueue($s,false);$finish();
subsplashExpect($s->person($missingId)['email']===null,'An erased email cannot be assigned to a different donor.');
$profiles[subsplashFixtureId(10)]['email']="later-$suffix@example.invalid";
$profiles[subsplashFixtureId(11)]['email']=$expected[$ids[0]]['email'];
subsplashQueue($s,false);$finish();
subsplashExpect($linkedId(10)===$missingId && $s->person($missingId)['email']===$profiles[subsplashFixtureId(10)]['email']
    && $s->person($missingId)['email_status']==='non-subscribed' && $s->person($linkedId(11))['email']===null
    && $s->person($linkedId(12))['email']==="entered-$suffix@example.invalid",'Later email fills only an empty, unique address and never merges or subscribes donors.');
$toRemove=$s->person($linkedId(11));
$s->mutatePerson((int)$toRemove['id'],(int)$toRemove['version'],'delete');
$profiles[subsplashFixtureId(11)]['email']=null;
subsplashQueue($s,false);$finish();
subsplashExpect(!$linkedId(11) && $s->connectionCounts()['no_email_address']===$beforeNoEmail['no_email_address'],
    'Deleting a donor without an email still prevents automatic recreation.');

// A remote account deletion cannot wipe a previously matched local donor or detach their gifts.
$localDonor = static fn() => $s->one('SELECT id, first_name, last_name, email, email_status, custom_json, is_archived, deleted_at
    FROM marketing_contacts WHERE audience_id=? AND id=?', [$s->audienceId, $missingId]);
$localGifts = static fn() => $s->all('SELECT id, subsplash_id, amount FROM marketing_donations WHERE contact_id=? ORDER BY id', [$missingId]);
$beforeDonor = $localDonor();
$beforeGifts = $localGifts();
subsplashExpect(count($beforeGifts)===2, 'Retention fixture starts with two linked gifts.');
$profiles[subsplashFixtureId(10)] = ['id'=>subsplashFixtureId(10),'org_key'=>'TEST0001','status'=>'gdpr',
    'first_name'=>'Removed','email'=>$expected[$ids[0]]['email']];
$profiles[subsplashFixtureId(11)]['status']='gdpr'; // Also deleted locally.

// A People merge can happen without changing a gift's updated_at. The surviving
// owner must be confirmed separately on each donation, including hidden gifts.
$profiles[subsplashFixtureId(7)]['status']='gdpr';
$profiles[subsplashFixtureId(13)]=['id'=>subsplashFixtureId(13),'org_key'=>'TEST0001',
    'status'=>'restricted','email'=>$expected[$ids[0]]['email']];
$move=count($gifts);
foreach ([9130,9131] as $n) $gifts[]=subsplashFixtureGift($n,13)+['updated_at'=>$newAt,'hidden'=>$n===9130];
subsplashQueue($s,false);$finish();
$oldReview=givingUnmatchedReview($s,$allWindow,['search_id'=>subsplashFixtureId(13)],true);
subsplashExpect(in_array('gdpr',array_column(givingUnmatchedReview($s,$allWindow,[],true)['rows'],'issue'),true)
    && !$linkedId(7) && !$linkedId(13),'Unavailable and restricted profiles stay unassigned without a usable identity.');
subsplashExpect($linkedId(10)===$missingId && $localDonor()===$beforeDonor && $localGifts()===$beforeGifts && !$linkedId(11)
    && givingUnmatchedReview($s,$allWindow,['search_id'=>subsplashFixtureId(10)],true)['total']===0,
    'Only the established live Connection retains its details, consent and original gift IDs after a remote deletion.');
$afterDeletion = givingTrendGifts($s,$allWindow,'2026-11-01','net')['gifts'];
subsplashExpect(count(array_filter($afterDeletion,static fn($gift)=>$gift['contact_id']===$missingId))===2
    && in_array('Subsplash Profile Unavailable', array_column($afterDeletion,'name'),true)
    && givingDashboard($s,$allWindow)['donors']['profile:'.subsplashFixtureId(7)]['name']==='Subsplash Profile Unavailable',
    'The gift list and donor breakdown explain unavailable profiles while existing donors remain linked.');
$eventCount=static fn()=>(int)$s->one("SELECT COUNT(*) n FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id
    WHERE c.audience_id=? AND e.event_type='donation_added'",[$s->audienceId])['n'];
$beforeReconnect=$eventCount();
$profiles[subsplashFixtureId(13)]['status']='merged';
$gifts[$move]['_embedded']['profile']['id']=subsplashFixtureId(1);
foreach ([$move,$move+1] as $index) $gifts[$index]['updated_at']='2026-11-01T18:00:00Z';
$requests=[];subsplashQueue($s,false);
for ($n=0;$n<16 && subsplashSettings($s)['phase']!=='publish';$n++) processSubsplashSync($db,$transport);
subsplashExpect(subsplashSettings($s)['phase']==='publish'
    && givingUnmatchedReview($s,$allWindow,['search_id'=>subsplashFixtureId(13)],true)===$oldReview,
    'Staged profile changes do not alter a published review.');
subsplashExpect(in_array('Restricted Subsplash Profile',array_column(givingTrendGifts($s,$allWindow,'2026-11-01','net')['gifts'],'name'),true),
    'A staged merger cannot change the published reason in the gift list.');
$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
$giftOwners=static fn()=>array_map('intval',array_column($s->all("SELECT d.contact_id FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
    WHERE c.audience_id=? AND d.subsplash_id IN (?,?)",[$s->audienceId,subsplashFixtureId(9130),subsplashFixtureId(9131)]),'contact_id'));
$remaining=givingUnmatchedReview($s,$allWindow,['search_id'=>subsplashFixtureId(9131)],true);
subsplashExpect(isset($requests[0]['query']['filter']['updated_at.min']) && $stats['mode']==='full'
    && $remaining['reconnected']===1 && $giftOwners()===[$ids[0]] && $remaining['rows'][0]['issue']==='merged'
    && givingUnmatchedReview($s,$allWindow,['search_id'=>subsplashFixtureId(9130)],true)['total']===0,
    'A fresh provider read confirms only the moved gift. Its sibling stays in review.');
subsplashQueue($s,false);$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect($stats['mode']==='incremental' && !$stats['reconnected'] && $giftOwners()===[$ids[0]]
    && $eventCount()===$beforeReconnect,'A known merge causes no repeated full downloads, duplicate gifts or donation events.');

subsplashExpect($localDonor()===$beforeDonor && $localGifts()===$beforeGifts,
    'Full and incremental refreshes preserve an established donor without duplicating gifts.');
foreach ($gifts as $i=>$record) {
    if ($record['id']===subsplashFixtureId(9120)) {
        $gifts[$i]['status']='refunded';
        $gifts[$i]['updated_at']=$newAt;
    }
}
$sharedId=$ids[4];
$sharedPerson=$s->person($sharedId);
$profiles[subsplashFixtureId(5)]['first_name']='One';
$profiles[subsplashFixtureId(14)]=['id'=>subsplashFixtureId(14),'org_key'=>'TEST0001','status'=>'active',
    'email'=>$sharedPerson['email'],'first_name'=>'Another','phone'=>'2535550101'];
$profiles[subsplashFixtureId(15)]=['id'=>subsplashFixtureId(15),'org_key'=>'TEST0001','status'=>'active',
    'email'=>$profiles[subsplashFixtureId(1)]['email'],'first_name'=>'Ambiguous'];
foreach ([14,15] as $n) $gifts[]=subsplashFixtureGift(9200+$n,$n)+['updated_at'=>$newAt];
subsplashQueue($s,false);$finish();
$stats=audienceJson(subsplashSettings($s)['stats_json']);
subsplashExpect($linkedId(14)===$sharedId && $stats['contact_review'][$sharedId]==='shared'
    && $s->person($sharedId)['first_name']===$sharedPerson['first_name'] && $s->person($sharedId)['custom']===$sharedPerson['custom'],
    'Competing profiles on one Connection retain the gift links without overwriting the shared contact by processing order.');
subsplashExpect(!$linkedId(15) && in_array('conflict',$stats['unmatched_profiles'],true)
    && !$s->one('SELECT id FROM marketing_contacts WHERE email=?',[$profiles[subsplashFixtureId(15)]['email']]),
    'A new profile claiming another linked donor’s proposed address cannot create a duplicate Connection.');

subsplashExpect(count($localGifts())===1 && $localDonor()===$beforeDonor && $linkedId(10)===$missingId,
    'A refund still updates giving history independently of the donor account deletion.');

// Reconcile previously skipped history on upgrade, including unchanged gifts
// from both download partitions. No donor-specific mapping is installed.
$address="returning-$suffix@example.invalid";
$returning=$s->savePerson(['email'=>$address,'first_name'=>'Casey','last_name'=>'Example','email_status'=>'non-subscribed']);
$s->write("UPDATE marketing_contacts SET email_status='unsubscribed' WHERE id=?",[$returning]);
$returningProfile=['id'=>subsplashFixtureId(16),'org_key'=>'TEST0001','status'=>'gdpr'];
$profiles[subsplashFixtureId(16)]=$returningProfile;
$giftIds=[];
$first=count($gifts);
for ($n=0;$n<16;$n++) {
    $giftIds[]=subsplashFixtureId(9400+$n);
    $gifts[]=subsplashFixtureGift(9400+$n,16)+['updated_at'=>$newAt,'hidden'=>$n%2===1];
}
$postedGifts=static fn()=> $s->all("SELECT id,subsplash_id,amount FROM marketing_donations WHERE contact_id=? ORDER BY subsplash_id",[$returning]);
subsplashQueue($s,false);$finish();
subsplashExpect(!$linkedId(16) && !$postedGifts(),'An unknown donor without a name or address stays unassigned.');
$identity=['email'=>strtoupper($address),'first_name'=>'Casey','last_name'=>'Example'];
$profiles[subsplashFixtureId(16)]+=$identity;
for ($n=$first;$n<$first+16;$n++) {
    $gifts[$n]['updated_at']='2020-01-01T00:00:00Z';
    $gifts[$n]['_embedded']['profile']=$returningProfile+$identity;
}
// A second donor has usable identity only on Giving, plus a recurring schedule.
$profiles[subsplashFixtureId(17)]=['id'=>subsplashFixtureId(17)]+$returningProfile;
$extraSchedule=['id'=>subsplashFixtureId(989),'created_at'=>$newAt,'status'=>'active','_embedded'=>['profile'=>['id'=>subsplashFixtureId(17)]]];
$giftOnly=['email'=>"gift-only-$suffix@example.invalid",'first_name'=>'Sam','last_name'=>'Example'];
$gifts[]=['_embedded'=>['profile'=>$profiles[subsplashFixtureId(17)]+$giftOnly],'updated_at'=>'2020-01-01T00:00:00Z']+subsplashFixtureGift(9420,17);
// Conflicting gift addresses must not be resolved by whichever page arrives last.
$profiles[subsplashFixtureId(18)]=['id'=>subsplashFixtureId(18)]+$returningProfile;
foreach ([0,1] as $i) {
    $candidate=['email'=>"ambiguous-$i-$suffix@example.invalid"]+$giftOnly;
    $gifts[]=['_embedded'=>['profile'=>$profiles[subsplashFixtureId(18)]+$candidate],'updated_at'=>'2020-01-01T00:00:00Z',
        'hidden'=>(bool)$i]+subsplashFixtureGift(9430+$i,18);
}
$profiles[subsplashFixtureId(19)]=['id'=>subsplashFixtureId(19),'email'=>$expected[$ids[1]]['email']]+$returningProfile+$identity;
$gifts[]=['updated_at'=>'2020-01-01T00:00:00Z']+subsplashFixtureGift(9440,19);
// Existing signup Connections with retained deletion markers. Only one has a
// fresh confirmation for its own address. The gifts predate the upgrade.
$renewals=[];
foreach ([20,21] as $number) {
    $mail="renewed-$number-$suffix@example.invalid";
    $hash=audienceDispatchEmailHash($mail);
    $cid=$s->savePerson(['email'=>$mail,'email_status'=>'non-subscribed']);
    $renewals[$number]=$cid;
    $s->write("UPDATE marketing_contacts SET email_status='subscribed' WHERE id=?",[$cid]);
    $s->write('INSERT INTO marketing_deleted_emails (audience_id,email_hash,deleted_at) VALUES (?,?,UTC_TIMESTAMP()-INTERVAL 1 DAY)',[$s->audienceId,$hash]);
    $s->write("INSERT INTO marketing_contact_events(contact_id,actor_type,event_type,details_json,created_at)
        VALUES (?,'recipient','subscription-confirmed',JSON_OBJECT('resubscribed_email_hash',?),UTC_TIMESTAMP()-INTERVAL 2 DAY),
               (?,'recipient','subscription-confirmed',JSON_OBJECT('resubscribed_email_hash',?),UTC_TIMESTAMP())",
        [$cid,$hash,$cid,$number===20 ? $hash : audienceDispatchEmailHash('different@example.invalid')]);
    $profiles[subsplashFixtureId($number)]=['id'=>subsplashFixtureId($number),'org_key'=>'TEST0001',
        'status'=>'active','first_name'=>'Test','last_name'=>'Donor','email'=>strtoupper($mail)];
    $gifts[]=['updated_at'=>'2020-01-01T00:00:00Z','total_amount'=>['currency'=>'USD','value'=>1054],
        'total_fee'=>['currency'=>'USD','value'=>54]]+subsplashFixtureGift(9450+$number,$number);
}
$renewedGift=static fn()=> $s->all('SELECT id,contact_id,amount FROM marketing_donations WHERE subsplash_id=?',[subsplashFixtureId(9470)]);
$oldCheckpoint=audienceJson(subsplashSettings($s)['stats_json']);
$oldCheckpoint['checkpoint']['version']=SUBSPLASH_SNAPSHOT_VERSION-1;
$s->write('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=?',[json_encode($oldCheckpoint,JSON_THROW_ON_ERROR),$s->audienceId]);
subsplashQueue($s,false);$finish();
$published=$postedGifts();
$renewedRows=$renewedGift();
subsplashExpect($linkedId(20)===$renewals[20] && count($renewedRows)===1 && (int)$renewedRows[0]['contact_id']===$renewals[20]
    && $renewedRows[0]['amount']==='10.00' && $s->person($renewals[20])['email_status']==='subscribed'
    && $s->one('SELECT 1 FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=?',
        [$s->audienceId,audienceDispatchEmailHash($profiles[subsplashFixtureId(20)]['email'])]),
    'Upgrade links the historical gift to the confirmed signup and retains the deletion marker and email status.');
subsplashExpect(!$linkedId(21) && !$s->one('SELECT id FROM marketing_donations WHERE contact_id=?',[$renewals[21]]),
    'A subscribed status, an old confirmation and a confirmation for another email cannot lift the deletion block.');
$giftOnlyPerson=$s->person($linkedId(17));
subsplashExpect(audienceJson(subsplashSettings($s)['stats_json'])['mode']==='full'
    && $linkedId(16)===$returning && array_column($published,'subsplash_id')===$giftIds
    && array_sum(array_column($published,'amount'))==1920 && $s->person($returning)['email_status']==='unsubscribed',
    'The upgrade matches all 16 unchanged gifts once to the existing donor without granting email permission.');
subsplashExpect($giftOnlyPerson['email']===$giftOnly['email'] && $giftOnlyPerson['first_name']==='Sam'
    && $giftOnlyPerson['last_name']==='Example' && $giftOnlyPerson['email_status']==='non-subscribed',
    'A name and email embedded only in a gift survive schedule and People lookups.');
$issues=audienceJson(subsplashSettings($s)['stats_json'])['unmatched_profiles'];
subsplashExpect(!$linkedId(18) && !$linkedId(19) && in_array('erased',$issues,true)
    && !$s->one('SELECT id FROM marketing_contacts WHERE audience_id=? AND email LIKE ?',[$s->audienceId,"ambiguous-%-$suffix@example.invalid"]),
    'Conflicting gift identities and locally erased addresses cannot create Connections.');
$profiles[subsplashFixtureId(16)]=$returningProfile;
$extraSchedule=null;
subsplashQueue($s,false);$finish();
subsplashExpect($renewedGift()===$renewedRows && $linkedId(20)===$renewals[20] && !$linkedId(21),
    'Another sync keeps one copy of the verified gift and leaves the unverified signup blocked.');
subsplashExpect(audienceJson(subsplashSettings($s)['stats_json'])['mode']==='incremental'
    && $linkedId(16)===$returning && $postedGifts()===$published && $linkedId(17)===(int)$giftOnlyPerson['id']
    && $s->person($returning)['email_status']==='unsubscribed',
    'A later sync without donor details preserves every posted gift ID, donor and email preference.');
$s->mutatePerson($renewals[20],(int)$s->person($renewals[20])['version'],'delete');
subsplashQueue($s,false);$finish();
subsplashExpect(!$linkedId(20) && !$renewedGift(),'Deleting the new Connection blocks the gift again.');

$before=$s->givingSummary($ids[0]);$pauseDuringRequest=true;subsplashQueue($s,false);processSubsplashSync($db,$transport);
subsplashExpect(!subsplashSettings($s)['enabled'] && $s->givingSummary($ids[0])===$before,'In-flight responses cannot override a settings change.');
subsplashReject(fn()=>$s->saveDonation($ids[0],['amount'=>'1.00','donated_at'=>'2026-01-01']));
subsplashQueue($s,true);processSubsplashSync($db,$transport);processSubsplashSync($db,$transport);subsplashExpect(subsplashSettings($s)['last_test_at']!==null,'Connection test checks both resource permissions while paused.');
subsplashExpect(subsplashSecretMask(subsplashSettings($s)['credential_ciphertext'])===str_repeat('●',mb_strlen($secret,'UTF-8')),'Cached API tokens do not change the saved-secret circle count.');
$stored=subsplashSettings($s);$input=['version'=>$stored['version'],'org_key'=>'TEST0001','client_id'=>subsplashFixtureId(999),'client_secret'=>bin2hex(random_bytes(24)),'interval_minutes'=>60];
subsplashSaveSettings($s,$input);subsplashExpect(subsplashSettings($s)['last_test_at']===null,'Replacing credentials requires a fresh connection test.');
putenv('DNR_ACCOUNTS_ENABLED=1');putenv('DNR_ACCOUNT_KEY=test-account');subsplashExpect(processSubsplashSync($db,fn()=>throw new RuntimeException('No demo API calls'))===0,'Test Account never accesses Subsplash.');putenv('DNR_ACCOUNTS_ENABLED=0');
echo "Subsplash scheduled sync, replacement safety, consent, isolation, identity and retry integration passed.\n";

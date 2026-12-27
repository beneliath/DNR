<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('DNR_MANUAL_FIXTURE')!=='disposable'||getenv('DNR_ACCOUNT_KEY')!=='message-monkey-guide')exit(64);
require '/var/www/html/bootstrap.php';require '/var/www/html/audience_store.php';
require '/opt/dnr/tests/audience_analytics_fixtures.php';
$db=applicationDatabaseConnection();$user=$db->query("SELECT id FROM users WHERE username='avery.guide'")->fetch_assoc();
if(!$user)throw new RuntimeException('Create the guide account first.');
$_SESSION=['user_id'=>(int)$user['id'],'role'=>'admin','username'=>'avery.guide'];
$s=new AudienceStore($db,1,(int)$user['id'],'Guide example');
if (($argv[1] ?? '') === '--archive-examples') {
    // Seed a matched pair with the same subscription status and different archive states.
    $people = [];
    foreach (['Nora', 'Sam'] as $first) {
        $email = strtolower($first).'.ashford@example.org';
        $people[$first] = $s->savePerson(['first_name'=>$first, 'last_name'=>'Ashford', 'email'=>$email,
            'email_status'=>'subscribed', 'consent_note'=>'Signed up for the volunteer newsletter.']);
    }
    $id = $people['Sam'];
    $s->saveNote($id, 'Sam Ashford can help at the registration desk on Saturday.', 0, 0);
    $s->inboxReceive('direct', 0, 'sam.ashford@example.org', 'Sam Ashford', 'Volunteer schedule',
        'Please add Sam Ashford to the Saturday morning shift.', hash('sha256', 'guide-ashford-example'), true);
    $s->mutatePerson($id, (int)$s->person($id)['version'], 'archive');
    echo json_encode(['active'=>$people['Nora'], 'archived'=>$id], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$handoff = 'Please confirm the meeting point and whether two more volunteers can join.';
if (($argv[1] ?? '') === '--inbox-examples') {
    // Run after both guide seeds. Create the linked task without queuing an email.
    require_once '/var/www/html/audience_inbox_tasks.php';
    $owner = $s->one("SELECT id FROM users WHERE username='casey.manual' AND email_verified_at IS NOT NULL");
    $contact = $s->one("SELECT id,email,first_name,last_name FROM marketing_contacts WHERE email='person001@audience.example.test'");
    if (!$owner || !$contact || $s->one('SELECT id FROM marketing_inbox_threads WHERE contact_id=?', [$contact['id']])) {
        throw new RuntimeException('Start with the original guide data and the MOED task examples.');
    }
    $s->saveNote((int)$contact['id'], 'Avery can greet new arrivals with the welcome team. Confirm the meeting point on Friday.', 0, 0);
    $thread = 0;
    $reply = "We have two more volunteers. Can they join the welcome team?\n\n"
        ."On Dec 18, 2026, at 9:00 AM, team@community.example.test wrote:\n\nWe will confirm the meeting point on Friday.";
    foreach (['Where should volunteers meet on Saturday?', $reply] as $i => $body) {
        $thread = $s->inboxReceive('email', 0, $contact['email'], 'Avery Rivera', 'Saturday volunteer meeting',
            $body, hash('sha256', 'guide-meeting-'.$i), true, thread: $thread,
            receivedAt: gmdate('Y-m-d H:i:s', time() - (1 - $i) * 3600 - 1200));
    }
    $email = $s->inboxThread($thread)['last_inbound_id'];
    $task = $s->transaction(fn() => insertInboxReplyTask($s, normalizeFollowUpTaskInput($db, [
        'title'=>inboxReplyTaskTitle($contact), 'details'=>$handoff,
        'assigned_to'=>$owner['id'], 'priority'=>'high', 'due_date'=>gmdate('Y-m-d', strtotime('+2 days')),
    ]), (int)$email));
    foreach (['done'=>['Volunteer schedule', 'Newsletter feedback'], 'trash'=>['Earlier event question', 'Updated reading list']] as $folder=>$subjects) {
        foreach ($subjects as $subject) {
            $id = $s->inboxReceive('direct', 0, $contact['email'], 'Avery Rivera', $subject,
                'Thanks for the update. I have everything I need.', hash('sha256', 'guide-'.$subject), true);
            $s->inboxThreadOperation($id, (int)$s->inboxThread($id)['version'], $folder);
        }
    }
    echo json_encode(compact('thread','email','task'), JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (($argv[1] ?? '') === '--inbox-notes') {
    // Capture the two incoming messages first. Then show the same task in the team discussion.
    $meeting = $s->one('SELECT thread_id FROM marketing_inbox_messages WHERE source_key=?', [hash('sha256','guide-meeting-1')]);
    $owner = $s->one("SELECT id FROM users WHERE username='casey.manual'");
    if (!$meeting || !$owner || $s->one("SELECT id FROM marketing_inbox_messages WHERE thread_id=? AND direction='comment'", [$meeting['thread_id']])) {
        throw new RuntimeException('Run once after capturing the original Inbox examples.');
    }
    $thread = (int)$meeting['thread_id'];
    $casey = new AudienceStore($db, 1, (int)$owner['id'], 'Casey Taylor');
    $root = $s->inboxComment($thread, '<p>Reply task sent to <strong>casey.manual</strong>.</p><p>'.$handoff.'</p>', inAppOnly: true);
    $other = $s->inboxComment($thread, '<p>The new badges are ready for pickup.</p>', inAppOnly: true);
    $reply = $casey->inboxComment($thread, '<p>We have room for both. I will send directions to the east entrance.</p>', $root, true);
    foreach ([$root=>12, $other=>7, $reply=>2] as $id=>$minutes) {
        $s->write('UPDATE marketing_inbox_messages SET occurred_at=UTC_TIMESTAMP() - INTERVAL ? MINUTE WHERE id=?', [$minutes, $id]);
    }
    echo json_encode(compact('thread','root','other','reply'), JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (($argv[1] ?? '') === '--giving-response') {
    // Both guides use the same disposable account. Only touch its named fictional examples.
    require_once '/var/www/html/short_link_helpers.php';
    require_once '/var/www/html/audience_design.php';
    $s->transaction(function () use ($s, $db): void {
        $presentation=$s->one("SELECT p.id,p.speaker_id FROM presentations p JOIN engagements e ON e.id=p.engagement_id
            JOIN organizations o ON o.id=e.organization_id WHERE o.organization_name='Cedar Grove Community - Manual Example'
            AND p.topic_title='Building Lasting Connections' AND p.presentation_date='2026-09-12'");
        $delivery=$s->one("SELECT * FROM marketing_campaign_deliveries WHERE audience_id=1 AND state='completed' ORDER BY id LIMIT 1");
        $snapshot=$delivery ? audienceJson(\Dnr\Security\ApplicationKey::open($delivery['snapshot_ciphertext'])) : [];
        if (!$presentation || ($snapshot['sample_dataset']??'')!=='stage7-local' ||
            $s->one("SELECT id FROM marketing_donations WHERE actor_label='Guide response example'")) {
            throw new RuntimeException('Seed the fictional campaign and presentation once before creating the response examples.');
        }
        $url='https://example.org/give';
        $s->write('UPDATE speakers SET donation_url=? WHERE id=?',[$url,$presentation['speaker_id']]);
        ensurePresentationShortLinks($db,(int)$presentation['id']);
        $link=$s->one("SELECT id FROM short_links WHERE presentation_id=? AND link_type='donation'",[$presentation['id']]);
        foreach ([['Chicago','Illinois',6],['Evanston','Illinois',3],['Oak Park','Illinois',2],['Madison','Wisconsin',1]] as $i=>[$city,$region,$count]) {
            $s->write("INSERT INTO short_link_stats(link_id,visit_hour,browser,os,country,referrer,region,city,visits)
                VALUES (?,?,'Sample QR visit','Sample','US','',?,?,?)",[$link['id'],'2026-09-12 '.(15+$i%2).':00:00',$region,$city,$count]);
        }
        $gift=static function(int $contact,string $time,int $amount,?string $schedule=null) use ($s):void {
            $s->write("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label,frequency,recurring_id)
                VALUES (?,?,?,'Subsplash','Guide response example',?,?)",[$contact,$time,$amount,$schedule?'recurring':'one_time',$schedule]);
        };
        $people=array_column($s->all("SELECT id FROM marketing_contacts WHERE audience_id=1 AND is_archived=0 AND deleted_at IS NULL AND first_name<>'' ORDER BY id LIMIT 4"),'id');
        $plan='f0050000-0000-4000-8000-000000000001';
        $gift($people[1],'2026-08-12 15:30:00',50,$plan);
        $gift($people[1],'2026-09-12 15:30:00',50,$plan);
        $gift($people[2],'2026-09-12 15:41:00',25);
        $gift($people[3],'2026-09-12 16:28:00',75,'f0050000-0000-4000-8000-000000000002');
        $snapshot['draft']['design']=audienceDesign(['schema'=>1,'rows'=>[['columns'=>[[['type'=>'button','donate'=>true,'text'=>'Donate','url'=>$url]]]]]]);
        $snapshot['draft']['tracking']=['clicks'=>true];
        $s->write('UPDATE marketing_campaign_deliveries SET snapshot_ciphertext=? WHERE id=?',
            [\Dnr\Security\ApplicationKey::seal(json_encode($snapshot,JSON_THROW_ON_ERROR)),$delivery['id']]);
        $recipients=$s->all("SELECT id,contact_id,accepted_at FROM marketing_campaign_recipients WHERE delivery_id=? AND state='accepted' ORDER BY id LIMIT 4",[$delivery['id']]);
        foreach ([0=>50,1=>25,3=>100] as $i=>$amount) {
            $recipient=$recipients[$i];
            if ($i<2) $s->write("UPDATE marketing_message_events SET details_json=JSON_SET(details_json,'$.link_hash',?,'$.link_label','Donate')
                WHERE recipient_id=? AND event_type='click'",[hash('sha256',$url),$recipient['id']]);
            $gift($recipient['contact_id'],gmdate('Y-m-d H:i:s',strtotime($recipient['accepted_at'].' UTC')+3600*($i+1)),$amount);
        }
        echo json_encode(['donate'=>(int)$link['id'],'campaign'=>(int)$delivery['campaign_id']],JSON_THROW_ON_ERROR),PHP_EOL;
    });
    exit;
}
if (($argv[1] ?? '') === '--giving-examples') {
    if ($s->one('SELECT id FROM marketing_donations LIMIT 1')) {
        throw new RuntimeException('Start with a fresh guide preview without donation examples.');
    }
    $person = $s->one('SELECT id,email FROM marketing_contacts WHERE audience_id=1 AND is_archived=0 AND deleted_at IS NULL ORDER BY id LIMIT 1');
    if (!$person) throw new RuntimeException('Seed the fictional audience first.');
    $personId = (int) $person['id'];
    $s->saveDonation($personId, ['donated_at'=>'2026-10-15 15:00:00', 'amount'=>'125.00']);
    $csv = "Email,Transaction Date,Transaction Timestamp,Net Amount,Status\n"
        .$person['email'].",2026-11-12,12:00:00-06:00,75.00,paid\n"
        .$person['email'].",2026-12-01,09:00:00-06:00,200.00,batched\n"
        .$person['email'].",2026-11-12,12:00:00-06:00,75.00,paid\n"
        .$person['email'].",2026-12-02,10:00:00-06:00,50.00,pending";
    $parsed = audienceParseImport($csv);
    $settings = ['mapping'=>audienceDefaultImportMapping($parsed['headers'], $s->fields()),
        'import_status'=>'non-subscribed', 'donation_timezone'=>'America/Chicago'];
    $completed = $s->createImport($parsed, 'Giving history - completed donations');
    $s->configureImport($completed, $settings, true);
    while ($s->processJob($completed)['state'] !== 'complete') {}
    $draft = $s->createImport($parsed, 'Donation import - review mappings');
    $s->configureImport($draft, $settings, false);
    $segment = $s->saveSegment('Giving - at least $100 in the last 30 days', ['match'=>'all', 'rules'=>[
        ['field'=>'giving:period_total', 'operator'=>'gte', 'value'=>'100', 'period'=>'last_days',
            'days'=>'30', 'timezone'=>'America/Chicago'],
    ]], 0, 0);
    $summary = $s->givingSummary($personId);
    if ((int) $summary['total'] !== 3 || $summary['amount'] !== '400.00') {
        throw new RuntimeException('The giving example must contain three completed gifts totaling $400.');
    }
    echo json_encode(['contact_id'=>$personId, 'completed_import_id'=>$completed,
        'draft_import_id'=>$draft, 'segment_id'=>$segment, 'external_messages_sent'=>0], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (($argv[1] ?? '') === '--giving-follow-up') {
    // Add these examples after the Inbox captures so the extra letters do not change those lists.
    $s->transaction(function () use ($s): void {
        $people = $s->all("SELECT DISTINCT c.id,c.email FROM marketing_contacts c
            JOIN marketing_donations d ON d.contact_id=c.id
            WHERE c.audience_id=1 AND d.subsplash_id LIKE 'f0020000-%' ORDER BY c.id");
        if (count($people)!==41 || $s->one("SELECT id FROM marketing_donations WHERE actor_label='Guide follow-up example'")) {
            throw new RuntimeException('Run --giving-dashboard first and add the follow-up examples only once.');
        }
        $s->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,
            '$.giving_goals',JSON_OBJECT('monthly',2000000,'annual',12500000)) WHERE id=1");
        // One earlier gift makes a donor who skipped the previous 90 days reactivated.
        $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label)
            VALUES (?,UTC_TIMESTAMP() - INTERVAL 210 DAY,50.00,'Manual','Guide follow-up example')", [$people[31]['id']]);
        // Extend three one-time donors' histories before the two 90-day comparison windows.
        // Their more recent gifts already cover the last five complete months.
        $month = new DateTimeImmutable('first day of this month 12:00', new DateTimeZone('America/Chicago'));
        $utc = new DateTimeZone('UTC');
        foreach ([8=>range(6,12), 11=>[8,11], 14=>[18]] as $index=>$monthsAgo) {
            foreach ($monthsAgo as $offset) {
                $when = $month->modify("-$offset months")->setTimezone($utc)->format('Y-m-d H:i:s');
                $s->write("INSERT INTO marketing_donations
                    (contact_id,donated_at,amount,source,actor_label,subsplash_id,gross_cents,fee_cents,frequency,payment_method)
                    VALUES (?,?,25.00,'Subsplash','Guide giving pattern',?,2500,0,'one_time','check')",
                    [$people[$index]['id'],$when,sprintf('f0040000-0000-4000-8000-%06d%06d',$index,$offset)]);
            }
        }
        $s->write("UPDATE marketing_contacts SET email=NULL,email_status='no_email_address'
            WHERE audience_id=1 AND id=?", [$people[17]['id']]);
        foreach ([0,1,32,31,0] as $i=>$index) {
            $person = $people[$index];
            // Send the letter for the eight-gift walkthrough before the donor's next gift.
            $sent = $index === 32 ? (new DateTimeImmutable('19 days ago noon', $month->getTimezone()))->setTimezone($utc)->format('Y-m-d H:i:s')
                : gmdate('Y-m-d H:i:s',time()-(9-$i)*86400);
            $s->recordDonorCorrespondence(
                ['contact'=>$person['id'],'email'=>$person['email'],'verified'=>true,
                    'id'=>"<guide-thanks-$i@example.test>",'key'=>random_bytes(32)],
                ['subject'=>$i===4?'Thank you for giving again':'Thank you for your gift',
                    'sender_name'=>'Community Team','sender_address'=>'team@example.test'],
                false,'Your gift helps us stock the community pantry. Thank you for your support.',
                $sent);
        }
    });
    echo "Fictional giving goals and correspondence ready. No messages sent.\n";
    exit;
}
if (($argv[1] ?? '') === '--giving-dashboard') {
    require_once '/var/www/html/audience_subsplash.php';
    $s->transaction(function () use ($s): void {
        $people = array_column($s->all('SELECT id FROM marketing_contacts WHERE audience_id=1 AND is_archived=0
            AND deleted_at IS NULL ORDER BY id LIMIT 41 OFFSET 1'), 'id');
        if (count($people) < 41 || $s->one('SELECT remote_id FROM marketing_giving_funds LIMIT 1')
            || $s->one('SELECT id FROM marketing_subsplash_requests LIMIT 1')) {
            throw new RuntimeException('Use a freshly seeded disposable guide preview.');
        }
        $s->write("INSERT INTO marketing_fields (audience_id,label,merge_tag,field_type,default_value,options_json)
            VALUES (1,'Guide Mailing Address','GUIDE_ADDRESS','address','','[]')");
        $address = (int)$s->db->insert_id;
        $regions = ['IL','IL','IL','IL','WI','WI','WI','CA','CA','NY','OH','TX'];
        foreach ($people as $i=>$personId) {
            $example = "100 Sample Lane\n\nExample City\n".$regions[$i%count($regions)]."\n\nUS";
            $s->write('UPDATE marketing_contacts SET custom_json=JSON_SET(COALESCE(custom_json,JSON_OBJECT()),?,?) WHERE audience_id=1 AND id=?',
                ['$."'.$address.'"',$example,$personId]);
        }
        $run = str_repeat('a', 32);
        $funds = [];
        foreach (['Community Fund', 'Outreach', 'Food Pantry', 'Education'] as $n=>$name) {
            $funds[] = sprintf('f0010000-0000-4000-8000-%012d', $n);
            $s->write('INSERT INTO marketing_giving_funds (audience_id,run_key,remote_id,label,parent_id,published)
                VALUES (1,?,?,?,?,1)', [$run,$funds[$n],$name,$n===2 ? $funds[1] : null]);
        }
        $today = new DateTimeImmutable('today', new DateTimeZone('America/Chicago'));
        $utc = new DateTimeZone('UTC');
        $date = static fn($day) => $day->setTimezone($utc)->format('Y-m-d H:i:s');
        $gift = 0;
        // Keep the original $400 example intact. Include new, lapsed and returning donors.
        for ($ago=179; $ago>=1; --$ago) {
            $day = $today->modify("-$ago days");
            // Keep the eight examples for the Gifts legend on one day in both Chicago and UTC.
            $count = $ago === 20 ? 8 : ($day->format('w')==='0' ? 8 : 1) + $ago*31%5;
            for ($i=0; $i<$count; ++$i) {
                $n = ($ago*7+$i*3)%36;
                if ($ago>=90 && $n>=31) $n+=5;
                $gross = [2500,5000,7500,10000,12500,25000,50000][($ago*11+$i*5)%7];
                $fee = (int)round($gross*.029)+30;
                $parts = $i===2 ? [$funds[0]=>$gross-1000,$funds[2]=>1000] : [$funds[$n%4]=>$gross];
                // Include one current gift for Today and a mix of payment methods for both charts.
                $hour = 8 + ($ago === 20 ? $i : ($i*5+$ago)%13);
                $when = $ago===1 && $i===0 ? gmdate('Y-m-d H:i:s') : $date($day->setTime($hour,15));
                $method = ['card','ach','card','check','cash','card','ach','other'][$gift % 8];
                $s->write("INSERT INTO marketing_donations
                    (contact_id,donated_at,amount,source,actor_label,subsplash_id,gross_cents,fee_cents,frequency,designations,payment_method)
                    VALUES (?,?,?,'Subsplash','Guide example',?,?,?,?,?,?)",
                    [$people[$n],$when,number_format(($gross-$fee)/100,2,'.',''),
                    sprintf('f0020000-0000-4000-8000-%012d',++$gift),$gross,$fee,$n<8?'recurring':'one_time',
                    json_encode($parts,JSON_THROW_ON_ERROR),$method]);
            }
        }
        foreach (['active','active','active','active','active','paused','failed','canceled'] as $n=>$status) {
            $amount = ($n+1)*2500;
            $s->write('INSERT INTO marketing_giving_schedules
                (audience_id,run_key,remote_id,contact_id,status,amount_cents,cadence,started_at,next_at,designations,published)
                VALUES (1,?,?,?,?,?,?,?,?,?,1)', [$run,sprintf('f0030000-0000-4000-8000-%012d',$n),$people[$n],$status,
                $amount,['FREQ=MONTHLY','FREQ=WEEKLY','FREQ=WEEKLY;INTERVAL=2'][$n%3],
                $date($today->modify('-'.(23+31*$n).' days')),$status==='active'?$date($today->modify('+'.($n+1).' days')):null,
                json_encode([$funds[$n%4]=>$amount],JSON_THROW_ON_ERROR)]);
        }
        // Simulate completed requests for the guide. Never configure credentials or enable a worker.
        for ($hour=0; $hour<24; ++$hour) {
            for ($i=0; $i<3+($hour*7)%11; ++$i) {
                $s->write("INSERT INTO marketing_subsplash_requests
                    (audience_id,requested_at,resource,status_code,duration_ms,retry) VALUES (1,?,'donations',?,?,?)",
                    [gmdate('Y-m-d H:i:s',time()-3600*$hour),$hour===8 && $i===0 ? 429 : 200,
                        180+13*$i,$hour===8 && $i===1?1:0]);
            }
        }
        subsplashSettings($s);
        $s->write('UPDATE marketing_subsplash_state SET run_key=?,last_success_at=UTC_TIMESTAMP(),stats_json=? WHERE audience_id=1',
            [$run,json_encode(['mode'=>'incremental','fetched'=>5,'downloaded'=>$gift+3,'included'=>$gift,'excluded'=>3,
                'needs_attention'=>0,'added'=>4,'updated'=>1,'profiles'=>count($people),'funds'=>true,'schedules'=>true],JSON_THROW_ON_ERROR)]);
    });
    echo "Fictional dashboard and API activity ready. No external requests made.\n";
    exit;
}
if (($argv[1] ?? '') === '--signup-examples') {
    $form = $s->one("SELECT id FROM marketing_collection_resources WHERE name='Community newsletter signup'");
    if (!$form || $s->one("SELECT id FROM marketing_contacts WHERE email='pending-guide@example.test'")) {
        throw new RuntimeException('Start with the existing fictional guide seed and a fresh signup example.');
    }
    $id = (int) $form['id'];
    $resource = $s->collectionResource($id);
    $document = array_replace($resource['draft'], [
        'title' => 'Community Newsletter Signup',
        'intro' => 'Get community event dates, stories, and volunteer opportunities by email.',
        'background' => '#e7f6f3',
        'fields' => ['email'],
        'required' => ['email'],
        'group_ids' => [],
        'tag_ids' => [$s->ensureTag('Community newsletter')],
        'opt_in' => 'double',
    ]);
    $s->saveCollection(['name' => $resource['name'], 'document' => $document], $id, (int) $resource['version']);
    $s->collectionOperation($id, (int) $resource['version'] + 1, 'publish');
    $published = $s->collectionPublished($resource['public_key']);

    // Temporarily simulate SES readiness while creating a pending consent record.
    // This preview has no dispatch worker or SES credentials.
    $ses = $s->sesSettings();
    $settings = [
        'enabled' => 1, 'from_email' => 'newsletter@example.test', 'access_key_tail' => 'TEST',
        'check_state' => 'ready', 'checked_at' => gmdate('Y-m-d H:i:s'), 'production_access' => 1,
        'sending_enabled' => 1, 'max_daily' => 1000, 'max_rate' => 10,
        'aws_account_id' => '111122223333', 'region' => 'us-east-2',
        'subscription_arn' => 'arn:aws:sns:us-east-2:111122223333:fixture:confirmed',
    ];
    $columns = array_keys($settings);
    $sql = 'UPDATE marketing_ses_settings SET ' . implode(',', array_map(static fn($key) => $key . '=?', $columns)) . ' WHERE audience_id=1';
    $s->write($sql, array_values($settings));
    try {
        $challenge = audienceJson(\Dnr\Security\ApplicationKey::open(
            $s->collectionChallenge($published, bin2hex(random_bytes(32)))
        ));
        $challenge['issued'] -= 5;
        $s->submitCollection($published, [
            'proof' => \Dnr\Security\ApplicationKey::seal(json_encode($challenge, JSON_THROW_ON_ERROR)),
            'email' => 'pending-guide@example.test', 'permission' => '1',
        ], 'guide-signup-example', 'https://newsletter.example.test');
    } finally {
        $s->write($sql, array_map(static fn($key) => $ses[$key], $columns));
    }
    $contact = $s->one("SELECT id, email_status FROM marketing_contacts WHERE email='pending-guide@example.test'");
    if (($contact['email_status'] ?? '') !== 'pending') {
        throw new RuntimeException('The fictional subscriber should be pending confirmation.');
    }
    // The public appearance figure uses single opt-in so the hosted page can
    // be shown without any simulated delivery configuration left enabled.
    $publicName = 'Public signup appearance example';
    $publicId = $s->saveCollection([
        'name' => $publicName, 'kind' => 'hosted',
        'document' => array_replace($document, ['opt_in' => 'single']),
    ]);
    $s->collectionOperation($publicId, 1, 'publish');
    echo json_encode([
        'public_key' => $s->collectionResource($publicId)['public_key'],
        'contact_id' => (int) $contact['id'],
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if($s->one("SELECT id FROM marketing_campaigns WHERE name='Community news - November'"))throw new RuntimeException('Guide examples already exist.');
$logo='data:image/png;base64,'.base64_encode(file_get_contents('/var/www/html/assets/dnr-logo-email.png'));
$context=$s->contentSettings();$s->saveBrand(['organization_name'=>'Community Learning','mailing_address'=>"100 Example Avenue\nChicago, IL 60601",'logo'=>$logo,'background'=>'#f5f7f7','body'=>'#ffffff','text'=>'#21262a','link'=>'#007c89','button'=>'#007c89','buttonText'=>'#ffffff','font'=>'Arial','fontSize'=>'16'],(int)$context['version']);
$s->saveContentItem(['name'=>'MOED community logo','image'=>$logo,'alt'=>'MOED logo']);
$campaigns=[];$templates=[];
foreach(['newsletter'=>'Community news - November','event'=>'Community gathering invitation','welcome'=>'Welcome to our community']as$key=>$name){
    $design=audienceDesignStarters()[$key]['design'];
    $templates[$key]=$s->createEmailTemplate($name.' template',$design);
    $id=$s->createCampaign(['name'=>$name,'campaign_type'=>'regular','target'=>'all']);
    foreach(['from'=>['from_name'=>'Community Learning','from_email'=>'newsletter@example.test'],'subject'=>['subject'=>$name,'preview_text'=>'Stories, events, and ways to connect.']]as$section=>$data){$c=$s->campaign($id);$s->saveCampaignSection($id,(int)$c['version'],$section,$data);}
    $c=$s->campaign($id);$s->saveEmailDesign('campaign',$id,(int)$c['version'],$design);$campaigns[$key]=$id;
}
$plain=$s->createCampaign(['name'=>'A personal thank-you','campaign_type'=>'plain-text','target'=>'all']);
foreach(['from'=>['from_name'=>'Avery Morgan','from_email'=>'avery@example.test'],'subject'=>['subject'=>'Thank you for being part of our community'],'content'=>['text'=>"Hello *|FNAME|*,\n\nThank you for joining us. We look forward to sharing our next community gathering with you.\n\nAvery"]]as$section=>$data){$c=$s->campaign($plain);$s->saveCampaignSection($plain,(int)$c['version'],$section,$data);}
$campaigns['plain']=$plain;
$plan=$s->saveCampaignPlan(['name'=>'November community outreach','goal'=>'Promote an event','start'=>'2026-11-01','end'=>'2026-11-30','notes'=>'Fictional guide example. Review invitations, reminders, and follow-up.'],0,0);
foreach([['task','Review event details','2026-11-02T09:00','2026-11-02T10:00',0],['email','Send community invitation','2026-11-05T10:00','2026-11-05T10:30',$campaigns['event']],['event','Community gathering','2026-11-14T10:00','2026-11-14T12:00',0]]as[$type,$name,$start,$end,$campaign])$s->saveCampaignTouchpoint(['plan_id'=>(string)$plan,'touchpoint_type'=>$type,'name'=>$name,'state'=>'not-started','start_at'=>$start,'end_at'=>$end,'campaign_id'=>(string)$campaign,'notes'=>'Fictional planning example.'],0,0);
$collections=[];
foreach(['hosted'=>'Community newsletter signup','embedded'=>'Website signup form','popup'=>'Stay connected popup','landing'=>'Join the community gathering','survey'=>'Community gathering feedback','preferences'=>'Subscriber preferences']as$kind=>$name)$collections[$kind]=$s->saveCollection(['kind'=>$kind,'name'=>$name,'starter'=>$kind==='survey'?'event-scale':($kind==='landing'?'grow':'')]);
$flows=[];
foreach(['welcome'=>'Welcome new connections','nurture'=>'Keep our community connected']as$starter=>$name){$doc=audienceFlowDefault($starter);foreach($doc['nodes']as&$node)if($node['type']==='email')$node['campaign_id']=$campaigns['welcome'];unset($node);$flows[$starter]=$s->saveFlow($name,$doc);}
$threads=[];
foreach(['Question about the next gathering','Thank you for the newsletter','An idea for a community story']as$i=>$subject)$threads[]=$s->inboxReceive('direct',0,['avery.rivera@example.test','morgan.chen@example.test','jordan.patel@example.test'][$i],['Avery Rivera','Morgan Chen','Jordan Patel'][$i],$subject,['Could you share the time and location for our next gathering?','Thank you for keeping us informed. I enjoyed the latest community update.','We would love to share a volunteer story in the next newsletter.'][$i],hash('sha256','guide-conversation-'.$i),false);
$s->saveInboxNamed('label',['name'=>'Event questions']);
$s->saveInboxNamed('label',['name'=>'Follow-up']);
$s->saveInboxNamed('template',['name'=>'Thanks for getting in touch','subject'=>'Thank you for your message','body_html'=>'<p>Thank you for reaching out. We appreciate hearing from you and will follow up with the details shortly.</p>']);
$analytics=audienceAnalyticsFixture($s,'Example');
$presets=audienceAnalyticsPresets();$report=$s->analyticsSaveReport(['name'=>'Monthly email performance','description'=>'Fictional guide examples; no messages were sent.','dataset'=>'email','start'=>$presets[90]['start'],'end'=>$presets[90]['end'],'shared'=>'1','messages_mode'=>'selected','messages'=>$analytics['campaigns'],'columns'=>['accepted','open_rate','click_rate','bounced'],'plots'=>['accepted','click_rate']],true);
echo json_encode(['campaigns'=>$campaigns,'templates'=>$templates,'plan'=>$plan,'collections'=>$collections,'flows'=>$flows,'threads'=>$threads,'report'=>$report,'analytics'=>$analytics,'contacts'=>$s->all('SELECT id FROM marketing_contacts WHERE is_archived=0 ORDER BY id LIMIT 3'),'jobs'=>$s->all('SELECT id,state FROM marketing_jobs ORDER BY id'),'external_messages_sent'=>0],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;

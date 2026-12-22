<?php
/** Fictional, historical mail and reply handoffs. No delivery or notification APIs. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden.'); }
$options = getopt('', ['apply', 'as-of:', 'add-only']);
$zone = new DateTimeZone('America/Chicago');
$now = new DateTimeImmutable('now', $zone);
$anchor = $options['as-of'] ?? $now->format('Y-m-d');
$today = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor, $zone);
if (!$today || $today->format('Y-m-d') !== $anchor) throw new InvalidArgumentException('Invalid Chicago date.');
$at = static fn(int $ago, int $hour): string => $today->modify("-$ago days")->setTime($hour, 0)
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

// Existing donor-care gifts, in Chicago days before the anchor. Leave Quinn and
// the major donors without acknowledgments for the follow-up list.
$letters = [
    ['Avery',40,'The first Plano discussion guides','Your gift covered another set of guides for Olive Branch. Which pages did the hosts use most?'],
    ['Avery',10,'Thank you for keeping the Plano groups supplied','Thank you for another month of support. We printed the large-print edition you suggested for the return visit.',
        'The large-print edition worked well. Please keep six copies for the next Plano weekend.'],
    ['Jordan',15,'Thank you for the volunteer welcome packs','Your increased gift means each new volunteer can take a set of welcome cards home to practice.'],
    ['Morgan',12,'The Cedar Ridge follow-up groups','Thank you for helping keep the Franklin forum going. The first group has already met twice.',
        'We have three groups now. Could we have a facilitator guide for the third leader?'],
    ['Riley',5,'Thank you for the resource table supplies','Your gift covered display stands and labels for the Colorado Springs study day.'],
    ['Casey',20,'A place for every guest in Mesa','Thank you for making the accessible seating plan possible. We have reserved a wider aisle for the next gathering.'],
    ['Jamie',4,'Thank you for starting the Harbor reading circle','Your first gift put a study guide in the hands of each of our six Savannah readers. Please tell us which lesson they choose.',
        'The Harbor reading circle chose the lesson on hospitality. Two guests would like large-print copies.'],
    ['Skyler',8,'A new study guide for each meeting','Thank you for your steady support. This month the St. Louis hosts are using the new discussion cards.'],
];
$locations = [
    'Avery'=>['Plano','TX','75074'], 'Jordan'=>['Madison','WI','53703'], 'Morgan'=>['Franklin','TN','37064'],
    'Riley'=>['Colorado Springs','CO','80903'], 'Casey'=>['Mesa','AZ','85201'], 'Taylor'=>['Ventura','CA','93001'],
    'Jamie'=>['Savannah','GA','31401'], 'Quinn'=>['Madison','WI','53704'], 'Parker'=>['St. Louis','MO','63101'],
    'Reese'=>['Chicago','IL','60614'], 'Rowan'=>['Madison','WI','53711'], 'Skyler'=>['St. Louis','MO','63108'],
    'Alex'=>['Chicago','IL','60601'], 'Cameron'=>['Madison','WI','53705'], 'Drew'=>['St. Louis','MO','63110'],
    'Finley'=>['Madison','WI','53713'],
];
$notes = [
    ['Jamie',28,'Jamie and sister Lee started the Harbor reading circle with six neighbors. Their first anniversary is in May.'],
    ['Jamie',1,'The Harbor reading circle chose hospitality. Reserve two large-print copies and check with Lee about pickup.'],
    ['Avery',7,'Six large-print guides requested for Plano. Keep them separate from the resource table stock.'],
    ['Quinn',1,'First gift after the study session. Ask which lesson Quinn would like next in a personal thank-you.'],
    ['Finley',1,'Prefers a single reply about the facilitator guide. No newsletter permission was given.'],
];
$assignments = [
    'Jamie'=>[$anchor,'high','Confirm two large-print guides for the Harbor reading circle and reply with the pickup point.',
        'I set aside two copies at the welcome desk. Lee can collect them after the session.'],
    'Finley'=>[$today->modify('+1 day')->format('Y-m-d'),'normal','Check the print permission and reply in this thread only.',
        'The facilitator guide allows six copies for one group. The permission line is on the back cover.'],
];
$plan = ['account'=>'test-account','anchor'=>$anchor,'thank_you_emails'=>count($letters),
    'recipients'=>count(array_unique(array_column($letters,0))),'donor_replies'=>count(array_column($letters,4)),
    'mailing_areas'=>count($locations),'notes'=>count($notes),'review'=>2,
    'reply_tasks'=>array_column($assignments,0),'outgoing_jobs'=>0];
if (!isset($options['apply'])) { echo json_encode($plan, JSON_THROW_ON_ERROR), "\n"; exit; }

require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
require_once '/var/www/html/audience_inbox_tasks.php';
if (!accountsEnabled() || accountIsPrimary() || currentAccountKey() !== 'test-account'
    || currentAccountProfile()['account_key'] !== 'test-account' || accountSecurityAccessAllowed()
    || accountMattermostAccessAllowed() || getenv('DNR_MAIL_TRANSPORT') !== 'log') {
    throw new RuntimeException('Restricted Test Account member required.');
}
$addOnly = isset($options['add-only']);
if ($addOnly) {
    // A one-time addition uses the exact result of the encrypted backup rehearsal.
    if ($anchor !== $now->format('Y-m-d') || !getenv('DNR_TEST_ACCOUNT_CORRESPONDENCE_IMPORT')) {
        throw new RuntimeException('Current-day rehearsal required.');
    }
} elseif (getenv('DNR_TEST_ACCOUNT_SAMPLE_STAGE') !== '1' || getenv('DB_HOST') !== '127.0.0.1' || getenv('MYSQL_USER') !== 'root') {
    throw new RuntimeException('Isolated Test Account staging required.');
}
$users = [];
foreach (['TestEditor'=>'editor','TestAdmin'=>'admin'] as $name=>$role) {
    $user = $conn->execute_query('SELECT * FROM users WHERE username=?',[$name])->fetch_assoc();
    if (!$user || $user['role'] !== $role || !demoPasswordOnlyAuthenticationAllowed($user)) throw new RuntimeException('Pinned demo user required.');
    $users[$name] = (int)$user['id'];
}
$s = new AudienceStore($conn, 1, $users['TestAdmin'], 'TestAdmin');
$result = $s->transaction(function () use ($s,$plan,$users,$letters,$locations,$notes,$assignments,$today,$at,$addOnly): array {
    if ($s->one('SELECT audience_id FROM marketing_ses_settings WHERE enabled OR production_access OR sending_enabled')
        // Credential contents are checked by the backup operator, never read by the web user.
        || $s->one('SELECT audience_id FROM marketing_subsplash_settings WHERE enabled')
        || $s->one('SELECT task_id FROM marketing_inbox_reply_tasks LIMIT 1')
        || $s->one("SELECT id FROM marketing_inbox_threads WHERE source='direct' AND source_ref=?", [AUDIENCE_INBOX_DONOR_MAIL])) {
        throw new RuntimeException('Inactive integrations and an unmodified sample set required.');
    }
    $people = $s->all("SELECT id,first_name,last_name,email,email_status,custom_json FROM marketing_contacts
        WHERE audience_id=1 AND source='Test Account sample' AND email LIKE '%@example.invalid'
        AND deleted_at IS NULL AND is_archived=0 FOR UPDATE");
    $contacts = array_column($people, null, 'first_name');
    $fields = array_column($s->fields(), 'id', 'merge_tag');
    if (count($people) !== count($contacts) || array_diff_key($locations, $contacts) || !isset($fields['DEMO_ADDRESS'],$fields['CITY'])
        || $contacts['Finley']['email_status'] !== 'non-subscribed') throw new RuntimeException('Expected sample connections missing.');
    foreach ($locations as $name=>[$city,$state,$zip]) {
        $person = $contacts[$name];
        $custom = audienceJson($person['custom_json']);
        if (($custom[$fields['CITY']] ?? '') !== $city || array_key_exists($fields['DEMO_ADDRESS'],$custom)) {
            throw new RuntimeException('Sample location changed or already populated.');
        }
        $s->write('UPDATE marketing_contacts SET custom_json=JSON_INSERT(custom_json,?,?),version=version+1 WHERE audience_id=1 AND id=?',
            ['$."'.$fields['DEMO_ADDRESS'].'"',"Fictional sample\n\n$city\n$state\n$zip\nUS",$person['id']]);
    }
    foreach ($notes as [$name,$ago,$note]) {
        $s->write('INSERT INTO marketing_notes (contact_id,actor_user_id,actor_label,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',
            [$contacts[$name]['id'],$users['TestEditor'],'TestEditor',$note,$at($ago,16),$at($ago,16)]);
    }

    $team = 'team@example.invalid';
    $key = static fn(string $id): string => hash('sha256', 'test-account-correspondence-v1-'.$id);
    $mailId = static fn(string $id): string => '<demo-'.strtolower($id).'@example.invalid>';
    foreach ($letters as $letter) {
        [$name,$ago,$subject,$body] = $letter;
        $person = $contacts[$name];
        $gift = $s->one('SELECT amount FROM marketing_donations WHERE contact_id=? AND subsplash_id IS NULL AND donated_at>=? AND donated_at<?',
            [$person['id'],$at($ago,0),$at($ago-1,0)]);
        if (!$gift || $person['email_status'] !== 'subscribed') throw new RuntimeException('Sample gift or permission mismatch.');
        foreach ([false,true] as $incoming) {
            if ($incoming && !isset($letter[4])) continue;
            $id = $name.'-'.$ago.($incoming ? '-reply' : '-thanks');
            $sender = $incoming ? $person['email'] : $team;
            $text = $incoming ? $letter[4] : "Dear $name,\n\nThank you for your $".$gift['amount']." gift. ".$body."\n\nThe teaching team";
            $s->recordDonorCorrespondence(['contact'=>$person['id'],'email'=>$person['email'],'verified'=>true,
                'key'=>hex2bin($key($id)),'id'=>$mailId($id)], ['subject'=>($incoming ? 'Re: ' : '').$subject,
                'sender_name'=>$incoming ? $name.' '.$person['last_name'] : 'Test Account','sender_address'=>$sender],
                $incoming, $text."\n\nFictional Test Account letter. No email was sent.", $at($ago-($incoming ? 2 : 1),11));
        }
    }

    // Refer to the simulated newsletter receipt, never to a real mail route.
    $receipt = $s->one("SELECT r.id,r.message_id FROM marketing_campaign_recipients r
        JOIN marketing_campaign_deliveries d ON d.id=r.delivery_id AND d.audience_id=r.audience_id
        JOIN marketing_campaigns c ON c.id=d.campaign_id AND c.audience_id=d.audience_id
        WHERE r.audience_id=1 AND r.contact_id=? AND r.state='accepted' AND c.name LIKE 'Savannah weekend%'
        AND r.message_id LIKE '%@example.invalid>'",[$contacts['Jamie']['id']]);
    if (!$receipt) throw new RuntimeException('Missing sample Savannah newsletter.');
    $threads = [
        'Jamie'=>['email',$receipt['id'],'Savannah weekend and the Harbor reading circle',[
            'Could we collect the Harbor reading circle guides after the Savannah session?',
            'Yes. Will everyone need the standard edition?',
            'Four readers have copies. Could you reserve two large-print guides for Lee to collect?']],
        'Finley'=>['direct',AUDIENCE_INBOX_PROTON_LABEL,'Printing the facilitator guide',[
            'May I print the facilitator guide for six people? Please reply here without signing me up for updates.']],
        'Quinn'=>['email',0,'A question after the study session',['Could you link my study session question to my existing contact record?']],
        'Robin'=>['direct',AUDIENCE_INBOX_PROTON_LABEL,'First visit to a reading group',['I am new to the group. May I visit once before joining a mailing list?']],
    ];
    $ids = [];
    foreach ($threads as $name=>[$source,$ref,$subject,$messages]) {
        $person = $contacts[$name] ?? ['first_name'=>'Robin','last_name'=>'Blake','email'=>'robin.blake@example.invalid'];
        $linked = isset($assignments[$name]);
        $full = $person['first_name'].' '.$person['last_name'];
        $s->write("INSERT INTO marketing_inbox_threads
            (audience_id,contact_id,sender_email,sender_name,subject,source,source_ref,sender_verified,status,created_at)
            VALUES (1,?,?,?,?,?,?,?,'todo',?)",[$linked ? $person['id'] : null,$person['email'],$full,$subject,$source,$ref,(int)$linked,$at(1,9)]);
        $thread = (int)$s->db->insert_id;
        $ids[$name] = $thread;
        $references = $name === 'Jamie' ? [$receipt['message_id']] : [];
        foreach ($messages as $i=>$body) {
            $out = $i === 1;
            $id = $name.'-message-'.$i;
            $stamp = $at(1,9+$i);
            $s->write("INSERT INTO marketing_inbox_messages
                (audience_id,thread_id,direction,email_subject,source_key,rfc_message_id,references_json,sender_email,sender_name,body_text,body_html,occurred_at,created_at)
                VALUES (1,?,?,?,?,?,?,?,?,?,'',?,?)",[$thread,$out ? 'outbound' : 'inbound',($i ? 'Re: ' : '').$subject,
                $key($id),$mailId($id),json_encode($references,JSON_THROW_ON_ERROR),$out ? $team : $person['email'],
                $out ? 'Test Account' : $full,$body."\n\nFictional Test Account conversation.",$stamp,$stamp]);
            $last = (int)$s->db->insert_id;
            if (!$out) $inbound = $last;
            $references[] = $mailId($id);
        }
        if ($linked) {
            [$due,$priority,$note,$reply] = $assignments[$name];
            $task = normalizeFollowUpTaskInput($s->db,['title'=>inboxReplyTaskTitle($person),'details'=>$note,
                'assigned_to'=>$users['TestEditor'],'due_date'=>$due,'priority'=>$priority]);
            insertInboxReplyTask($s,$task,$inbound);
            $parent = null;
            foreach (['TestAdmin'=>inboxReplyTaskNoteHtml('TestEditor',$due,$priority,$note),'TestEditor'=>"<p>$reply</p>"] as $author=>$html) {
                [$html,$text] = audienceInboxNoteContent($html);
                $stamp = $at(1,($parent ? 14 : 12)+($name === 'Jamie' ? 1 : 0));
                $s->write("INSERT INTO marketing_inbox_messages
                    (audience_id,thread_id,direction,source_key,references_json,actor_id,sender_name,body_text,body_html,parent_id,occurred_at,created_at)
                    VALUES (1,?,'comment',?,JSON_ARRAY(),?,?,?,?,?,?,?)",
                    [$thread,$key($name.'-'.$author),$users[$author],$author,$text,$html,$parent,$stamp,$stamp]);
                $last = $parent = (int)$s->db->insert_id;
            }
        }
        $s->write('UPDATE marketing_inbox_threads SET last_message_id=?,last_inbound_id=?,last_activity_at=? WHERE audience_id=1 AND id=?',
            [$last,$inbound,$stamp,$thread]);
    }

    $end = $at(0,0);
    $report = $s->sentDonorEmails($at(89,0),$end,[]);
    if ($report['total'] !== $plan['thank_you_emails'] || count($report['byRecipient']) !== $plan['recipients']
        || $s->inboxSenderReview($contacts['Quinn']['email'])['state'] !== 'match'
        || $s->inboxSenderReview('robin.blake@example.invalid')['state'] !== 'new'
        || $s->one('SELECT id FROM marketing_service_mail LIMIT 1') || $s->one('SELECT 1 FROM marketing_inbox_notifications LIMIT 1')) {
        throw new RuntimeException('Unexpected correspondence totals, sender review or mail queue.');
    }
    foreach ($ids as $name=>$thread) {
        $row = $s->inboxThread($thread);
        if ($row['folder'] !== (isset($assignments[$name]) ? 'todo' : 'review')) throw new RuntimeException('Wrong Inbox folder.');
    }
    $result = $plan + ['threads'=>$ids,'jamie'=>(int)$contacts['Jamie']['id']];
    if ($addOnly && !hash_equals(getenv('DNR_TEST_ACCOUNT_CORRESPONDENCE_IMPORT'),hash('sha256',json_encode($result,JSON_THROW_ON_ERROR)))) {
        throw new RuntimeException('Live samples differ from the isolated rehearsal.');
    }
    return $result;
});
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";

<?php
/** Coherent fictional ministry work, applied only inside the isolated daily restore. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden.'); }
$options = getopt('', ['apply', 'as-of:']);
$anchor = $options['as-of'] ?? (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('Y-m-d');
$today = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor, new DateTimeZone('America/Chicago'));
if (!$today || $today->format('Y-m-d') !== $anchor) throw new InvalidArgumentException('Invalid Chicago date.');
$day = static fn(int $offset): string => $today->modify(sprintf('%+d days', $offset))->format('Y-m-d');
$at = static fn(int $offset): string => $today->modify(sprintf('%+d days', $offset))->setTime(10, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
// USD cents, never floating-point money. All gifts are fictional completed gifts.
$gifts = [
    'Avery'=>[[-70,10000],[-40,10000],[-10,10000]],
    'Jordan'=>[[-75,5000],[-45,7500],[-15,12500]],
    'Morgan'=>[[-72,25000],[-42,25000],[-12,25000]],
    'Riley'=>[[-65,4000],[-35,4000],[-5,4000]],
    'Casey'=>[[-65,5000],[-20,15000]], 'Taylor'=>[[-55,30000],[-10,7500]],
    'Jamie'=>[[-4,6000]], 'Quinn'=>[[-2,3500]], 'Parker'=>[[-75,12500],[-50,12500]],
    'Reese'=>[[-80,20000]], 'Rowan'=>[[-7,100000]],
    'Skyler'=>[[-68,2500],[-38,2500],[-8,2500]], 'Alex'=>[[-6,250000]],
    'Cameron'=>[[-57,8000],[-17,8000]], 'Drew'=>[], 'Emerson'=>[[-25,4500]],
    'Finley'=>[[-18,9000],[-3,11000]], 'Hayden'=>[[-8,3000]],
    'Kendall'=>[[-60,6000],[-20,6000]], 'Logan'=>[[-45,10000]],
    'Marley'=>[[-9,50000]], 'Noel'=>[], 'Payton'=>[[-78,2500]], 'Sage'=>[],
];
$count = 0; $cents = 0;
foreach ($gifts as $history) foreach ($history as [$offset,$amount]) { $count++; $cents += $amount; }
$plan = ['dataset'=>'ministry-workflows-v1','account'=>'test-account','anchor'=>$anchor,
    'donations'=>$count,'giving_total_cents'=>$cents,'giving_segments'=>11,'imports'=>2,
    'completed_import_at'=>$at(-2),'draft_import_at'=>$at(-1),
    'linked_moed_contacts'=>7,'outgoing_jobs'=>0];
if (!isset($options['apply'])) { echo json_encode($plan, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR), "\n"; exit; }
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
if (!accountsEnabled() || accountIsPrimary() || currentAccountKey() !== 'test-account'
    || currentAccountProfile()['account_key'] !== 'test-account'
    || getenv('DNR_TEST_ACCOUNT_SAMPLE_STAGE') !== '1' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('MYSQL_USER') !== 'root' || getenv('DNR_MAIL_TRANSPORT') !== 'log') {
    throw new RuntimeException('Isolated Test Account baseline staging required.');
}
$user = $conn->query("SELECT * FROM users WHERE username='TestEditor'")->fetch_assoc();
if (!$user || !demoPasswordOnlyAuthenticationAllowed($user) || $user['role'] !== 'editor') throw new RuntimeException('Pinned TestEditor required.');
$_SESSION = ['user_id'=>(int)$user['id'],'username'=>'TestEditor','role'=>'editor'];
$s = new AudienceStore($conn, 1, (int)$user['id'], 'Fictional ministry workflow');
$j = static fn(mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$money = static fn(int $amount): string => intdiv($amount,100).'.'.sprintf('%02d',$amount%100);
$html = static fn(string $text): string => '<p>'.nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')).'</p>';
$result = $s->transaction(function() use ($s,$plan,$gifts,$day,$at,$anchor,$j,$money,$html): array {
    if ($s->one('SELECT id FROM marketing_donations LIMIT 1') || $s->one('SELECT id FROM marketing_jobs LIMIT 1')) throw new RuntimeException('Fresh staged business data required.');
    $people = array_column($s->all('SELECT * FROM marketing_contacts WHERE audience_id=1 ORDER BY id'), null, 'first_name');
    if (count($people) !== 24 || array_diff(array_keys($gifts), array_keys($people))) throw new RuntimeException('Expected ministry connections missing.');
    $consentBefore = array_map(static fn($p)=>[$p['email_status'],$p['is_archived']],$people);

    // Reuse the same host identities across MOED and MessageMonkey without adding
    // a second contact system or implying that a financial gift grants consent.
    $stories = [
        'Avery'=>'Olive Branch host and monthly teaching partner. The completed Plano weekend led to a request for another regional teaching weekend. Call about format before offering dates; the host record and inquiry are in MOED.',
        'Jordan'=>'Volunteer coordinator. Increased support after seeing the participant handouts used in small groups. Prefers a concise monthly update and a specific volunteer arrival time.',
        'Morgan'=>'Cedar Ridge primary host and regular partner. The Franklin forum is complete; collect feedback, check the finalized closeout, and send the resource link before discussing another visit.',
        'Riley'=>'Mountain Lantern host. Coordinate today’s study day, check the speaker arrival, and keep giving history separate from the host’s event settlement.',
        'Casey'=>'Desert Springs host. The Mesa gathering is three days away. Confirm accessible seating, volunteers, and the resource table; the event checklist is in MOED.',
        'Taylor'=>'Pacific Grove host. Planning the next teaching visit. Giving is lower this period; ask how the ministry can serve the group before making another request.',
        'Jamie'=>'New Harbor host. The Savannah weekend is underway. A first personal gift supported the preparations; thank Jamie separately from reconciling the organization’s receipts.',
        'Quinn'=>'First-time guest who gave after receiving the study notes. Send a personal thank-you and ask which future teaching topics are useful.',
        'Parker'=>'Former regular supporter whose last recorded gift was over 45 days ago. Check in personally; do not assume the missing gift is an error.',
        'Reese'=>'Earlier partner with no recent gift. Review the relationship before adding to a re-engagement message.',
        'Rowan'=>'Gave $1,000 toward teaching resources. A personal acknowledgment and an impact update are the next stewardship steps.',
        'Skyler'=>'Consistent small monthly gifts. Include this partner in the same impact updates as larger donors.',
        'Alex'=>'Gave $2,500 after a resource briefing. Arrange a personal thank-you; this gift is personal giving, not an event honorarium.',
        'Cameron'=>'Independent event planner in MOED. Supports host training and can coordinate across organizations; has no primary organization affiliation.',
        'Drew'=>'Active volunteer with no recorded gifts. Invite to serve and share resources without treating financial giving as the only kind of engagement.',
        'Emerson'=>'Past supporter whose email hard-bounced repeatedly. Retain financial history, check the cleaned status, and use a previously agreed offline contact method.',
        'Finley'=>'Gifts were imported, but newsletter permission was never recorded. Non-Subscribed must remain unchanged; giving is not marketing consent.',
        'Hayden'=>'First gift received while email confirmation is pending. A gift does not complete double opt-in.',
        'Kendall'=>'Continues to give but opted out of email. Keep gift history and respect the unsubscribe.',
        'Logan'=>'Earlier gift with an undeliverable email address. Financial history remains readable on the cleaned profile.',
        'Marley'=>'Offline supporter who gave $500. No marketing permission is recorded. Record stewardship notes without adding to an email send.',
        'Noel'=>'New guest awaiting email confirmation; no gifts yet. Review the pending profile and signup activity.',
        'Payton'=>'Former supporter, unsubscribed and archived. Retain the historical gift and activity without adding to active outreach.',
        'Sage'=>'Archived undeliverable address with no gifts. This is the finished list-cleanup example.',
    ];
    foreach ($people as $name=>$person) {
        $s->write('UPDATE marketing_contacts SET notes=? WHERE id=?',[$stories[$name].' Fictional training record.',$person['id']]);
        if ($s->one('SELECT id FROM marketing_notes WHERE contact_id=?',[$person['id']])) $s->write('UPDATE marketing_notes SET body=? WHERE contact_id=?',[$stories[$name],$person['id']]);
        else $s->write('INSERT INTO marketing_notes (contact_id,actor_user_id,actor_label,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[$person['id'],$s->actorId,$s->actorLabel,$stories[$name],$at(-1),$at(-1)]);
        $host=$s->one('SELECT c.id,c.contact_notes,o.physical_city FROM contacts c LEFT JOIN organizations o ON o.id=c.organization_id WHERE c.contact_email=? AND c.is_deleted=0',[$person['email']]);
        if ($host) {
            $s->write('UPDATE contacts SET contact_notes=? WHERE id=?',[$stories[$name].' Fictional contact; city-center map location.',$host['id']]);
            $custom=audienceJson($person['custom_json']);
            $field=$s->one("SELECT id FROM marketing_fields WHERE audience_id=1 AND merge_tag='CITY'");
            if ($host['physical_city']) $custom[(string)$field['id']]=$host['physical_city'];
            $s->write('UPDATE marketing_contacts SET custom_json=? WHERE id=?',[$j($custom),$person['id']]);
        }
    }

    // Real import processing demonstrates duplicate/status/error handling. Only
    // completed or draft jobs leave staging; no worker-ready job is installed.
    $csv="Email,Transaction Date,Transaction Timestamp,Net Amount,Status\n";
    $importRows=[]; $manual=0;
    foreach ($gifts as $name=>$history) foreach ($history as $index=>[$offset,$amount]) {
        $person=$people[$name];
        if ($index===0 && in_array($name,['Avery','Morgan','Jamie','Rowan','Alex','Cameron'],true)) {
            $s->saveDonation((int)$person['id'],['donated_at'=>$at($offset),'amount'=>$money($amount)]); $manual++;
        } else $importRows[]=$person['email'].','.$day($offset).',10:00:00,'.$money($amount).','.($index%2?'batched':'paid');
    }
    $csv.=implode("\n",$importRows)."\n".$importRows[0]."\n"
        .$people['Finley']['email'].','.$day(-2).",10:00:00,900.00,pending\n"
        .$people['Jordan']['email'].','.$day(-2).",10:00:00,not-an-amount,paid";
    $parsed=audienceParseImport($csv);
    $settings=['mapping'=>audienceDefaultImportMapping($parsed['headers'],$s->fields()),'import_status'=>'non-subscribed','donation_timezone'=>'America/Chicago'];
    $completed=$s->createImport($parsed,'Teaching ministry gifts — reconciled history');
    $s->configureImport($completed,$settings,true);
    for ($attempt=0;$attempt<10;$attempt++) { $job=$s->processJob($completed); if ($job['state']==='complete') break; }
    if ($job['state']!=='complete' || (int)$job['errors']!==1 || (int)$job['skipped']!==2 || (int)$job['updated']!==count($importRows)) throw new RuntimeException('Giving import outcomes differ from the reviewed scenario.');
    $draftCsv="Email,Transaction Date,Transaction Timestamp,Net Amount,Status\n"
        .$people['Avery']['email'].','.$day(-1).",14:00:00,75.00,paid\n"
        .$people['Finley']['email'].','.$day(-1).",14:30:00,50.00,batched\n"
        .$people['Jamie']['email'].','.$day(-1).",15:00:00,100.00,pending";
    $draft=$s->createImport(audienceParseImport($draftCsv),'Latest giving export — review before importing');
    $s->configureImport($draft,$settings,false);
    // The completed history includes an intentional rejected row. Keep it older
    // than the queue monitor's 24-hour window throughout the Chicago anchor day,
    // including early refreshes and DST changes; the editable draft stays recent.
    $s->write('UPDATE marketing_jobs SET created_at=?,updated_at=? WHERE id=?',[$plan['completed_import_at'],$plan['completed_import_at'],$completed]);
    $s->write('UPDATE marketing_jobs SET created_at=?,updated_at=? WHERE id=?',[$plan['draft_import_at'],$plan['draft_import_at'],$draft]);
    $s->write('UPDATE marketing_donations SET created_at=?,updated_at=?',[$plan['completed_import_at'],$plan['completed_import_at']]);
    $s->write("UPDATE marketing_contact_events SET created_at=? WHERE event_type LIKE 'donation%'",[$plan['completed_import_at']]);

    $subscribed=['field'=>'email_status','operator'=>'is','value'=>'subscribed'];
    $period=['period'=>'between','start_date'=>$day(-29),'end_date'=>$anchor,'timezone'=>'America/Chicago'];
    $rules=[
        'Partners — three or more gifts'=>[['field'=>'giving:count','operator'=>'gte','value'=>'3','period'=>'all'],$subscribed],
        'First gifts — personal thank-you'=>[['field'=>'giving:first','operator'=>'after','value'=>$day(-14),'timezone'=>'America/Chicago'],$subscribed],
        'Lapsed partners — personal check-in'=>[['field'=>'giving:last','operator'=>'before','value'=>$day(-45),'timezone'=>'America/Chicago'],$subscribed],
        'Giving increased — share the impact'=>[['field'=>'giving:change','operator'=>'increased']+$period,$subscribed],
        'Giving decreased — relationship review'=>[['field'=>'giving:change','operator'=>'decreased']+$period,$subscribed],
        'Recent partners — $100 this period'=>[['field'=>'giving:period_total','operator'=>'gte','value'=>'100']+$period,$subscribed],
        'Major gifts — personal acknowledgment'=>[['field'=>'giving:largest','operator'=>'gte','value'=>'1000'],$subscribed],
        'Long-term impact — $500 all time'=>[['field'=>'giving:total','operator'=>'gte','value'=>'500'],$subscribed],
        'Volunteers and guests — no gifts recorded'=>[['field'=>'giving:history','operator'=>'never'],$subscribed],
        'Donor care — no email permission'=>[['field'=>'giving:history','operator'=>'ever'],['field'=>'email_status','operator'=>'is_not','value'=>'subscribed']],
        'Recent gift reconciliation'=>[['field'=>'giving:date','operator'=>'between','value'=>$day(-7),'end_date'=>$anchor,'timezone'=>'America/Chicago']],
    ];
    $segments=[];
    foreach ($rules as $name=>$nodes) {
        $tree=['match'=>'all','rules'=>$nodes];
        $id=$s->saveSegment($name,$tree,0,0);
        $matches=[];
        foreach ($people as $first=>$person) if (!$person['is_archived'] && $s->flowMatches((int)$person['id'],$tree)) $matches[]=$first;
        if (!$matches) throw new RuntimeException('Empty teaching segment: '.$name);
        $segments[$name]=['id'=>$id,'matches'=>$matches];
    }
    if (!in_array('Finley',$segments['Donor care — no email permission']['matches'],true)
        || $segments['Volunteers and guests — no gifts recorded']['matches']!==['Drew']
        || $segments['Major gifts — personal acknowledgment']['matches']!==['Rowan','Alex']) throw new RuntimeException('Giving segment membership mismatch.');

    $events=$s->all('SELECT e.*,o.organization_name FROM engagements e JOIN organizations o ON o.id=e.organization_id ORDER BY e.event_start_date,e.id');
    foreach ($events as $event) {
        $description=$event['organization_name'].' is hosting '.$event['event_title'].' on '.$event['event_start_date'].'. ';
        $description.=match($event['lifecycle_status']) {
            'completed'=>'The teaching visit is complete. Review the presentations, host correspondence, finalized receipts and expense package before planning a return visit.',
            'postponed'=>'The host requested another date. Keep this history and open the linked replacement engagement for the current plan.',
            'canceled'=>'The host could not proceed. Keep the cancellation reason and completed work; do not continue the archived event checklist.',
            default=>'Confirm the speaker’s arrival with the travel contact, review the presentation schedule, and agree on room access, resource-table staffing and the host’s settlement process.',
        };
        if (str_starts_with($event['event_title'],'[Demo closeout]')) $description='The host meeting ended yesterday. Reconcile the receipt draft against the host’s remittance, distinguish confirmed zero from an unknown amount, and finalize only when all four receipt categories are confirmed.';
        $s->write('UPDATE engagements SET event_description=? WHERE id=?',[$description.' Fictional ministry workflow.',$event['id']]);
        $s->write("UPDATE follow_up_tasks SET details=? WHERE engagement_id=? AND status IN ('open','in_progress','waiting')",['For '.$event['event_title'].': use the event’s assigned host/travel/billing contacts, record the outcome in its history, and complete this step when the underlying work is finished.',$event['id']]);
    }
    $nextActions=[
        'new'=>'Call Avery at Olive Branch about audience size, teaching goals and two possible weekends.',
        'contacted'=>'Confirm the Sarasota host’s audience, retreat format and lodging responsibility.',
        'qualified'=>'Review Franklin’s venue access, room capacity and proposed speaker schedule.',
        'awaiting_details'=>'Ask the Savannah coordinator for venue access times and two alternative dates.',
        'proposal_sent'=>'Follow up with Mountain Lantern on the proposed fee, travel plan and decision date.',
    ];
    foreach ($s->all('SELECT * FROM booking_inquiries ORDER BY id') as $inquiry) {
        $next=$nextActions[$inquiry['stage']]??null;
        if (str_contains($inquiry['title'],'Madison')) $next='Ask Lakeside for the host-training group size and review the proposed discussion format.';
        $summary=$inquiry['title'].': the host wants practical teaching with time for questions and resources for small-group leaders. ';
        $summary.=match($inquiry['stage']) {'booked'=>'Dates are agreed; continue preparation in the linked engagement.','declined'=>'The timing or scope did not fit this visit; retain the decision for future conversations.',default=>'Confirm the audience, format, travel and lodging expectations before committing a speaker.'};
        $s->write('UPDATE booking_inquiries SET request_summary=?,next_action=?,source=IF(source=\'mattermost\',\'website\',source),source_detail=? WHERE id=?',[$summary,$next,'Fictional host conversation; related outreach is in MessageMonkey.',$inquiry['id']]);
        if ($inquiry['next_action_task_id'] && $next) $s->write('UPDATE follow_up_tasks SET title=?,details=? WHERE id=?',[$next,$summary,$inquiry['next_action_task_id']]);
    }
    $teamDetails=[
        'Confirm the shared planning call'=>'Coordinate the Desert Springs host and speaker call for the Mesa gathering; record arrival time and the venue contact.',
        'Review the venue accessibility checklist'=>'Review Casey’s Mesa access question in MessageMonkey Inbox and compare it with the MOED on-site contact’s notes.',
        'Check the host welcome materials'=>'Check that the Savannah host packet includes the speaker biography, session outline and resource-table instructions.',
        'Review the draft session handouts'=>'Read the attached teaching notes before the next host briefing; flag any mismatch with the presentation topic.',
        'Coordinate the volunteer arrival schedule'=>'Jordan is waiting for the host to confirm when volunteers can enter the room and set up the book table.',
        'Review the resource-table preparation notes'=>'Check book-table staffing and the process for recording proceeds separately from personal donations in MessageMonkey.',
    ];
    foreach ($teamDetails as $title=>$detail) $s->write('UPDATE follow_up_tasks SET details=? WHERE title=?',[$detail,'[Demo team task] '.$title]);

    $eventByCity=[]; foreach ($events as $event) if (!str_starts_with($event['event_title'],'[Demo')) $eventByCity[$event['event_city']]=$event;
    $savannah=$eventByCity['Savannah']; $mesa=$eventByCity['Mesa']; $ventura=$eventByCity['Ventura']; $norfolk=$eventByCity['Norfolk'];
    $campaignStories=[
        ['Savannah weekend — arrival and access','Your Savannah teaching weekend starts '.$savannah['event_start_date'],"Hello *|FNAME|*,\n\nWe look forward to the New Harbor teaching weekend on ".$savannah['event_start_date'].". Please review the session outline, let Jamie know about access needs, and arrive 30 minutes before your first session. The host team will direct volunteers to the resource table.\n\nAfter the weekend, we will share study notes and invite your feedback."],
        ['Mesa gathering — reserve your seat','Join the Mesa gathering on '.$mesa['event_start_date'],"Hello *|FNAME|*,\n\nDesert Springs is preparing Faith and Friendship Gathering on ".$mesa['event_start_date'].". Bring your questions and stay for the discussion. Reply with any seating or access needs so Casey can plan with the host team."],
        ['Cedar Ridge — thanks for joining the forum','Study notes and a question for your group',"Hello *|FNAME|*,\n\nThank you for the thoughtful discussion at Cedar Ridge. Use the study notes with your small group this week. Which question would you like us to cover on a return visit? Reply and Morgan will bring your suggestions to the planning call."],
        ['Host resources — plan your teaching weekend','A useful first step for your host team',"Hello *|FNAME|*,\n\nPlanning a teaching visit starts with the people in the room. Tell us your audience, two possible dates and the discussion you hope to begin. We will then agree on the format, speaker travel, lodging and resource-table needs."],
        ['Partner update — teaching resources in use','What your partnership makes possible',"Hello *|FNAME|*,\n\nYour gifts help us prepare teaching resources and equip local hosts. The Cedar Ridge team is using the discussion guide in its small groups, and New Harbor is preparing its next weekend. Thank you for supporting this work. Tell us which stories you would like to hear next."],
        ['Olive Branch weekend — stories and next steps','Continue the conversation from Plano',"Hello *|FNAME|*,\n\nThe Olive Branch weekend opened useful conversations about hope and responsibility. Avery is gathering questions for a return visit. Read the study notes, share one question, and let the host know if you can help with the next gathering."],
        ['Next month’s field update','From Savannah to Ventura — the next teaching visit',"Hello *|FNAME|*,\n\nThis month we are following up with New Harbor and preparing the Pacific Grove visit on ".$ventura['event_start_date'].". Volunteers can help prepare handouts and welcome guests. Reply with your availability, and we will connect you with the local host.\n\nBefore sending: add the host’s approved story and review the recipients."],
        ['Thank you for supporting the teaching fund','Thank you for your first gift',"Hello *|FNAME|*,\n\nThank you for supporting our teaching ministry. Your gift helps us prepare resources that hosts can keep using after a visit. I would love to know what prompted your interest and which teaching topics matter to you.\n\nWith thanks,\nThe ministry team"],
        ['Harbor Bridge — revised event date','A new date for the Norfolk forum',"Hello *|FNAME|*,\n\nThe Harbor Bridge forum has moved to ".$norfolk['event_start_date'].". Please hold the new date while the host confirms the final arrangements. We will send the updated details after that confirmation."],
    ];
    $campaigns=$s->all('SELECT * FROM marketing_campaigns ORDER BY id');
    foreach ($campaigns as $i=>$campaign) {
        [$name,$subject,$body]=$campaignStories[$i]; $draft=audienceJson($campaign['draft_json']);
        $draft['subject']=$subject; $draft['preview_text']=strtok(explode("\n\n",$body)[1],"\n");
        $draft['text']=$body."\n\nFictional Test Account correspondence; no message was sent.";
        $draft['from_name']='Teaching Ministry';
        if ($i===7) $draft['target']='segment:'.$segments['First gifts — personal thank-you']['id'];
        $s->campaignTarget($draft);
        if ($campaign['campaign_type']==='regular') $draft['design']=audienceDesign(['schema'=>1,'rows'=>[
            ['columns'=>[[['type'=>'heading','text'=>$subject],['type'=>'text','text'=>$draft['text']]]]],
            ['columns'=>[[in_array($i,[1,6],true)
                ? ['type'=>'button','text'=>'Support the teaching fund','donate'=>true,'url'=>'https://example.invalid/give/teaching']
                : ['type'=>'button','text'=>'Read the teaching resources','url'=>'https://example.org/teaching-resources']]]],
        ]]);
        $s->write('UPDATE marketing_campaigns SET name=?,draft_json=? WHERE id=?',[$name,$j($draft),$campaign['id']]);
        if (isset($draft['design'])) $s->write("UPDATE marketing_design_revisions SET design_json=? WHERE owner_type='campaign' AND owner_id=?",[$j($draft['design']),$campaign['id']]);
        foreach ($s->all('SELECT id,snapshot_ciphertext FROM marketing_campaign_deliveries WHERE campaign_id=?',[$campaign['id']]) as $delivery) {
            if ($i===1) {
                $s->write("UPDATE marketing_message_events e JOIN marketing_campaign_recipients r ON r.id=e.recipient_id AND r.audience_id=e.audience_id
                    SET e.details_json=JSON_SET(e.details_json,'$.link_hash',?,'$.link_label','example.invalid/give/teaching')
                    WHERE r.audience_id=? AND r.delivery_id=? AND e.event_type='click'",
                    [hash('sha256','https://example.invalid/give/teaching'),$s->audienceId,$delivery['id']]);
            }
            $snapshot=audienceJson(Dnr\Security\ApplicationKey::open($delivery['snapshot_ciphertext'])); $snapshot['draft']=$draft;
            $s->write('UPDATE marketing_campaign_deliveries SET snapshot_ciphertext=? WHERE id=?',[Dnr\Security\ApplicationKey::seal($j($snapshot)),$delivery['id']]);
        }
    }
    $s->write("UPDATE marketing_campaign_folders SET name='Teaching visits and partner care'");
    $s->write("UPDATE marketing_design_comments SET body='Review the host-approved story and event date, then confirm the intended audience and the clear next step before sending.'");
    foreach ($s->all('SELECT id FROM marketing_email_templates ORDER BY id') as $i=>$template) {
        $campaign=$s->one('SELECT draft_json FROM marketing_campaigns WHERE id=?',[$campaigns[[6,0,1][$i]]['id']]);
        $s->write('UPDATE marketing_email_templates SET name=?,folder=?,design_json=? WHERE id=?',[[ 'Monthly field update','Host arrival briefing','Teaching visit invitation'][$i],'Ministry communications',$j(audienceJson($campaign['draft_json'])['design']),$template['id']]);
    }
    $s->write("UPDATE marketing_campaign_plans SET name='Teaching visits and supporter care',data_json=JSON_SET(data_json,'$.notes','Coordinate host preparation, invitations, event follow-up and partner updates. Check the corresponding MOED engagement before confirming a date.')");
    foreach ($s->all('SELECT * FROM marketing_campaign_touchpoints ORDER BY start_at') as $i=>$point) {
        $name=['Review host feedback and closed receipts','Share study notes with past guests','Reconcile giving and acknowledge partners','Prepare the next field update','Brief the Pacific Grove host team','Invite guests and volunteer coordinators','Review attendance questions with the host','Share the next teaching resource','Confirm the postponed host’s new plan','Prepare travel and speaker materials','Review the resource-table checklist','Check cancellation and replacement notices','Follow up after the Norfolk forum'][$i];
        $s->write('UPDATE marketing_campaign_touchpoints SET name=?,data_json=? WHERE id=?',[$name,$j(['notes'=>'Review the linked MOED host/event and the relevant MessageMonkey audience before completing this work. This planner item does not schedule a send.']),$point['id']]);
    }

    $formNames=['hosted'=>'Stay connected after a teaching visit','embedded'=>'Teaching updates — website signup','popup'=>'Get the next study guide','landing'=>'Plan a teaching visit','survey'=>'Teaching weekend feedback','preferences'=>'Choose your ministry updates'];
    foreach ($s->all('SELECT * FROM marketing_collection_resources ORDER BY id') as $resource) {
        $doc=audienceJson($resource['draft_json']); $name=$formNames[$resource['kind']]??'Stay connected with the teaching ministry';
        $doc['title']=$name; $doc['intro']=$resource['kind']==='survey'?'Help the host plan the next visit: what worked, and what should change?':'Receive useful teaching resources and event updates. Tell us your interests so we can send relevant information.';
        if ($resource['kind']==='survey') $doc['questions'][0]['label']='How useful was the teaching weekend for your group?';
        $s->write('UPDATE marketing_collection_resources SET name=?,draft_json=? WHERE id=?',[$name,$j($doc),$resource['id']]);
        $s->write('UPDATE marketing_collection_revisions SET document_json=? WHERE resource_id=?',[$j($doc),$resource['id']]);
    }
    foreach ($s->all('SELECT * FROM marketing_flows ORDER BY id') as $i=>$flow) {
        $doc=audienceJson($flow['draft_json']);
        if ($i===0) { $doc['entry']=['match'=>'all','rules'=>$rules['First gifts — personal thank-you']]; foreach ($doc['nodes'] as &$node) if ($node['type']==='email') $node['campaign_id']=(int)$campaigns[7]['id']; unset($node); }
        if ($i===2) foreach ($doc['nodes'] as &$node) { if ($node['type']==='condition') $node['rules']=['match'=>'all','rules'=>[['field'=>'giving:history','operator'=>'ever']]]; } unset($node);
        $doc=audienceFlowDocument($doc); if ($errors=$s->flowValidate($doc)) throw new RuntimeException(implode('; ',$errors));
        $s->write('UPDATE marketing_flows SET name=?,draft_json=? WHERE id=?',[[ 'Welcome a new partner after signup','Archive opted-out or undeliverable addresses','After a host tag — partner or guest follow-up'][$i],$j($doc),$flow['id']]);
        $s->write('UPDATE marketing_flow_revisions SET document_json=? WHERE flow_id=?',[$j($doc),$flow['id']]);
    }

    // A draft has no published revision, enrollment or pending work.
    $followUp=audienceFlowDefault('donor-large');
    $followUp['nodes'][0]['assignee']=$s->actorId;
    $followUp=audienceFlowDocument($followUp);
    if ($errors=$s->flowValidate($followUp)) throw new RuntimeException(implode('; ',$errors));
    $s->write("INSERT INTO marketing_flows (audience_id,name,state,draft_json,cursor_json,paused_nodes_json,created_at,updated_at)
        VALUES (?,?,'draft',?,JSON_OBJECT(),JSON_ARRAY(),?,?)",[$s->audienceId,'Personal follow-up after a large gift',$j($followUp),$at(-2),$at(-2)]);

    $threads=$s->all('SELECT * FROM marketing_inbox_threads ORDER BY id');
    $conversations=[
        ['Plano return visit — room access','We would like to host another teaching weekend. Can the speaker use the side entrance, and should we reserve two tables for books and handouts? I can confirm room access on our planning call.'],
        ['Volunteer briefing received','Thank you for the volunteer briefing. I have shared it with the welcome team. We will arrive 30 minutes early and direct guests to the right room.'],
        ['Franklin forum — study notes','Our group would like to keep discussing the questions from the forum. Can you send the study-note link and suggest a topic for a return visit?'],
        ['Colorado Springs — resource table','The study-day volunteers are ready. Please confirm which handouts go on the resource table and who will record book proceeds for the host closeout.'],
        ['Mesa gathering — access feedback','The last gathering’s discussion was helpful. For the Mesa visit, please leave a clear path to the seating area and include more time for audience questions.'],
        ['Ventura visit — duplicate planning question','This duplicates the planning question already answered in the host conversation. Keep the active thread for the current arrangements.'],
    ];
    foreach ($threads as $i=>$thread) {
        [$subject,$body]=$conversations[$i];
        $s->write('UPDATE marketing_inbox_threads SET subject=? WHERE id=?',[$subject,$thread['id']]);
        $s->write("UPDATE marketing_inbox_messages SET email_subject=IF(email_subject IS NULL,NULL,?),body_text=?,body_html=? WHERE thread_id=? AND direction='inbound'",[$subject,$body,$html($body),$thread['id']]);
        $s->write('UPDATE marketing_inbox_drafts SET subject=?,body_html=? WHERE thread_id=?',['Re: '.$subject,$html('Thanks, Avery. I have added the room-access question to our host follow-up. Please confirm when the side entrance opens and who will receive the speaker. We will agree on the resource-table layout on our call.'),$thread['id']]);
        $s->write("UPDATE marketing_inbox_messages SET body_text=?,body_html=? WHERE thread_id=? AND direction='comment'",['Check the Olive Branch inquiry in MOED. Confirm access with the on-site contact before promising the arrival route.',$html('Check the Olive Branch inquiry in MOED. Confirm access with the on-site contact before promising the arrival route.'),$thread['id']]);
    }
    $s->write("UPDATE marketing_inbox_messages SET body_text=?,body_html=? WHERE direction='outbound'",['Thank you, Jordan. The welcome-team arrival plan is confirmed. Please bring the attendee list to the host briefing. (Fictional historical reply; never sent.)',$html('Thank you, Jordan. The welcome-team arrival plan is confirmed. Please bring the attendee list to the host briefing. (Fictional historical reply; never sent.)')]);
    foreach ($s->all('SELECT id FROM marketing_inbox_templates ORDER BY id') as $i=>$template) {
        $texts=[['Host planning reply','Let’s plan your teaching visit','Hello *|FNAME|*, please share your audience, two possible dates, venue access needs and local coordinator. We will then agree on the format, travel and resource-table arrangements.'],['Personal gift acknowledgment','Thank you for supporting the teaching ministry','Hello *|FNAME|*, thank you for your support. Your gift helps local hosts equip their groups with useful teaching resources. Which topics would you like us to develop next?'],['Event feedback reply','Thank you for helping us improve','Hello *|FNAME|*, thank you for the specific feedback. We have shared it with the host team and will use it when planning the next visit. Please tell us if there is anything else we should consider.']];
        [$name,$subject,$body]=$texts[$i]; $s->write('UPDATE marketing_inbox_templates SET name=?,subject=?,body_html=? WHERE id=?',[$name,$subject,$html($body),$template['id']]);
    }
    $settings=$s->one('SELECT settings_json FROM marketing_audiences WHERE id=1'); $reports=audienceJson($settings['settings_json'])['analytics_reports'];
    $reports[0]['name']='Teaching outreach — message performance'; $reports[1]['name']='Ministry connections — growth and permission';
    foreach ($reports as &$report) $report['description']='Fictional ministry activity. Use this report to decide which outreach needs follow-up; sends and responses are simulated.'; unset($report);
    foreach (['forms'=>'Host forms — interest and feedback','flows'=>'Partner care — automation outcomes'] as $dataset=>$name) {
        $input=['dataset'=>$dataset,'start'=>$day(-90),'end'=>$anchor];
        $window=audienceAnalyticsWindow($input,new DateTimeImmutable($anchor.' 23:59:59',new DateTimeZone('UTC')));
        $reports[]=['key'=>substr(hash('sha256','ministry-workflows-'.$dataset),0,24),'owner'=>$s->actorId,'version'=>1,'favorites'=>[],'shared'=>true,'name'=>$name,'description'=>'Fictional historical activity; draft forms and paused automations do not send messages.','created_at'=>$anchor.'T10:00:00Z','updated_at'=>$anchor.'T10:00:00Z','definition'=>audienceAnalyticsReportDefinition($input)+array_intersect_key($window,array_flip(['start','end','bots','compare','channel','messages','messages_mode','segment']))];
    }
    $s->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.analytics_reports',CAST(? AS JSON)) WHERE id=1",[$j($reports)]);
    $actual=$s->one('SELECT COUNT(*) n,CAST(SUM(amount)*100 AS UNSIGNED) cents FROM marketing_donations');
    if ((int)$actual['n']!==$plan['donations'] || (int)$actual['cents']!==$plan['giving_total_cents']) throw new RuntimeException('Giving ledger total mismatch.');
    $after=array_column($s->all('SELECT * FROM marketing_contacts ORDER BY id'),null,'first_name');
    if ($consentBefore!==array_map(static fn($p)=>[$p['email_status'],$p['is_archived']],$after)) throw new RuntimeException('Giving altered consent or archive state.');
    $linked=(int)$s->one('SELECT COUNT(*) n FROM marketing_contacts m JOIN contacts c ON c.contact_email=m.email WHERE c.is_deleted=0')['n'];
    if ($linked!==$plan['linked_moed_contacts']) throw new RuntimeException('Cross-workspace host identities do not match.');
    return $plan+['segments'=>$segments,'completed_import_id'=>$completed,'draft_import_id'=>$draft,'manual_donations'=>$manual,'imported_donations'=>count($importRows),'import_skipped'=>2,'import_errors'=>1,'consent_preserved'=>true,'saved_reports'=>count($reports)];
});
echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";

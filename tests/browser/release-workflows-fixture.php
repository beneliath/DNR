<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DNR_INTEGRATION_TEST') !== '1'
    || getenv('DNR_INTEGRATION_TARGET') !== 'disposable' || getenv('DNR_MAIL_TRANSPORT') !== 'log') {
    throw new RuntimeException('Browser workflows require a disposable database and log mail transport.');
}
require '/var/www/html/bootstrap.php';
require '/var/www/html/audience_store.php';

$suffix = $argv[2] ?? '';
if (!preg_match('/\A[a-f0-9]{12}\z/', $suffix)) {
    throw new InvalidArgumentException('Invalid browser fixture identifier.');
}
$email = "recipient-$suffix@example.test";
$name = "Browser Campaign $suffix";
$store = new AudienceStore($conn, 1, 0, 'Browser fixture');
if ($argv[1] === 'dispatch') {
    require '/var/www/html/audience_dispatch_worker.php';
    $campaign = $store->one('SELECT id FROM marketing_campaigns WHERE name=?', [$name]);
    $delivery = $campaign ? $store->campaignDelivery((int) $campaign['id']) : null;
    if (!$delivery || (int) $delivery['recipient_count'] !== 1) {
        throw new RuntimeException('The browser did not queue exactly one fixture recipient.');
    }
    $sent = [];
    processAudienceCampaignDelivery($conn, 3, static function (array $message) use (&$sent, $email): string {
        if ($message['email'] !== $email) {
            throw new RuntimeException('Unexpected simulated campaign recipient.');
        }
        $sent[] = $message['email'];
        return 'accepted';
    });
    if ($sent !== [$email] || $store->campaignDelivery((int) $campaign['id'])['state'] !== 'completed') {
        throw new RuntimeException('The simulated delivery did not produce a completed receipt.');
    }
    exit;
}
if ($argv[1] !== 'seed') {
    throw new InvalidArgumentException('Unknown browser fixture action.');
}

$conn->execute_query("UPDATE users SET is_superadmin=1 WHERE username=?", ["http-admin-$suffix"]);

$conn->execute_query('INSERT INTO organizations (organization_name) VALUES (?)', ["Browser Organization $suffix"]);
$organization = (int) $conn->insert_id;
require_once '/var/www/html/short_link_helpers.php';
$day = applicationBusinessDate();
$conn->execute_query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,
    event_type,confirmation_status,event_address_line_1,event_city,event_state)
    VALUES (?,'Community Gathering',?,?,'conference','under_review','123 Main Street','Chicago','IL')",
    [$organization,$day,$day]);
$event = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO contacts (organization_id,contact_first_name,contact_last_name,contact_role,contact_email,contact_phone)
    VALUES (?,'Morgan','Bennett','pastor',?,'+13125550117')", [$organization,"host-$suffix@example.test"]);
$host = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO engagement_contacts(engagement_id,contact_id,contact_role,created_by)
    SELECT ?,?,'primary_host',id FROM users WHERE username=?", [$event,$host,"http-editor-$suffix"]);
$conn->execute_query("INSERT INTO speakers (name,email,phone,website_url)
    VALUES ('Avery Fisher',?,'+13125550118','https://speaker.example.test')", ["speaker-$suffix@example.test"]);
$speaker = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO presentations(engagement_id,topic_title,presentation_date,presentation_time,speaker_id,duration_minutes)
    VALUES (?,'Welcome and Opening Remarks',?,'09:30:00',?,45)", [$event,$day,$speaker]);
ensurePresentationShortLinks($conn, (int) $conn->insert_id);
$conn->execute_query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status)
    VALUES (?,'Planning Session',?,?,'conference','work_in_progress')", [$organization,$day,$day]);
$planning = (int) $conn->insert_id;
$conn->execute_query("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,
    '$.brand', JSON_OBJECT('mailing_address', '12 Fictional Browser Test Road')) WHERE id=1");
$conn->query("UPDATE marketing_ses_settings SET enabled=1, from_email='sender@example.test',
    access_key_tail='TEST', check_state='ready', checked_at=UTC_TIMESTAMP(),
    production_access=1, sending_enabled=1, max_daily=1000, max_rate=10,
    aws_account_id='111122223333', region='us-east-2', configuration_set='fixture',
    topic_arn='arn:aws:sns:us-east-2:111122223333:fixture',
    subscription_arn='arn:aws:sns:us-east-2:111122223333:fixture:confirmed' WHERE audience_id=1");
$conn->execute_query('INSERT INTO marketing_tags(audience_id,name) VALUES (1,?)', ["Browser recipients $suffix"]);
$tag = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes)
    VALUES (1,?,'Browser Recipient','subscribed','')", [$email]);
$conn->execute_query('INSERT INTO marketing_contact_tags(contact_id,tag_id) VALUES (?,?)', [(int) $conn->insert_id, $tag]);

$campaign = $store->createCampaign(['name' => $name, 'campaign_type' => 'plain-text']);
foreach ([
    'to' => ['target' => 'tag:' . $tag],
    'from' => ['from_name' => 'Fixture Team', 'from_email' => 'sender@example.test'],
    'subject' => ['subject' => 'Browser release qualification'],
    'content' => ['text' => 'Fictional test newsletter.'],
    'send_time' => ['send_mode' => 'now', 'timezone' => 'UTC', 'delivery' => 'specific'],
] as $section => $input) {
    $version = (int) $store->campaign($campaign)['version'];
    $store->saveCampaignSection($campaign, $version, $section, $input);
}

$store->reviewCampaignDispatch($campaign, $store->one('SELECT * FROM marketing_audiences WHERE id=1'), currentAccountPublicUrl());

// A separate relationship keeps the event-day dashboard fixtures and campaign recipients independent.
$conn->query("INSERT INTO organizations (organization_name) VALUES ('Grace Community Church')");
$church = (int) $conn->insert_id;
$address = "grace-$suffix@example.test";
$conn->execute_query("INSERT INTO contacts (organization_id, contact_first_name, contact_last_name, contact_role, contact_email)
    VALUES (?, 'Morgan', 'Bennett', 'pastor', ?)", [$church, $address]);
$contact = (int) $conn->insert_id;
foreach ([-48 => 'Community Supper', -36 => 'Volunteer Workshop', -24 => 'Family Service Day',
          -14 => 'Fall Leadership Retreat', 2 => 'Community Outreach Workshop'] as $months => $title) {
    $date = (new DateTimeImmutable($day))->modify("$months months")->format('Y-m-d');
    $conn->execute_query("INSERT INTO engagements (organization_id,event_title,event_start_date,event_end_date,
        event_type,confirmation_status,lifecycle_status) VALUES (?,?,?,?,'conference','confirmed',?)",
        [$church,$title,$date,$date,$months < 0 ? 'completed' : 'active']);
    $session = (int) $conn->insert_id;
    if ($months >= -14) {
        $conn->execute_query("INSERT INTO engagement_contacts (engagement_id,contact_id,contact_role)
            VALUES (?,?,'primary_host'),(?,?,'on_site_contact')", [$session,$contact,$session,$contact]);
    }
}
$conn->execute_query("INSERT INTO booking_inquiries(organization_id, primary_contact_id, title, stage, converted_at, converted_engagement_id, created_at)
    VALUES (?,?,'Return visit for the outreach team','booked',UTC_TIMESTAMP() - INTERVAL 7 DAY,?,UTC_TIMESTAMP() - INTERVAL 21 DAY)", [$church,$contact,$session]);
$conn->execute_query("INSERT INTO follow_up_tasks (engagement_id,subject_type,title,due_date,created_at)
    VALUES (?,'engagement','Send the revised workshop guide',DATE_ADD(?, INTERVAL 1 DAY),UTC_TIMESTAMP() - INTERVAL 2 DAY)", [$session,$day]);
$promise = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO organization_chron_entries (organization_id,entry_text,created_at)
    VALUES (?, 'Morgan asked for a shorter workshop and a printable guide for the volunteer team.',UTC_TIMESTAMP() - INTERVAL 1 DAY)", [$church]);
$note = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO contact_chron_entries (contact_id,entry_text,created_at)
    VALUES (?, 'Morgan prefers a phone call on Thursday mornings.',UTC_TIMESTAMP() - INTERVAL 5 DAY)", [$contact]);
$conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,first_name,last_name,email_status,notes)
    VALUES (1,?,'Morgan','Bennett','non-subscribed','')", [$address]);
$connection = (int) $conn->insert_id;
$conn->execute_query("INSERT INTO marketing_notes(contact_id,actor_label,body,created_at)
    VALUES (?,'Staff','Asked about resources for new volunteers.',UTC_TIMESTAMP() - INTERVAL 12 DAY)", [$connection]);
$store->inboxReceive('direct',0,$address,'Morgan Bennett','Workshop materials for our volunteer team',
    'Private message body',hash('sha256',$suffix.'briefing'),true);

echo json_encode(compact('church', 'contact', 'note', 'promise') + ['event'=>$event, 'planning'=>$planning, 'organization' => $organization, 'campaign' => $campaign, 'recipient' => $email], JSON_THROW_ON_ERROR);

<?php
/** Fictional, repeatable connection-note samples for the localhost:8080 preview. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DNR_LOCAL_SAMPLE_DATA') !== 'localhost:8080') {
    exit("Explicit localhost sample-data opt-in required.\n");
}
if (!is_file('/usr/local/etc/php/conf.d/zz-dnr-development.ini')
    || getenv('DNR_REQUIRE_HTTPS') !== '0'
    || !in_array(parse_url(getenv('DNR_PUBLIC_BASE_URL') ?: '', PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('The local development runtime is required.');
}
require_once '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
if (currentAccountKey() !== 'shalom-in-messiah') {
    throw new RuntimeException('Only the local primary account may be seeded.');
}

$db = applicationDatabaseConnection();
$profile = $db->query('SELECT account_key FROM account_profile WHERE id=1')->fetch_assoc();
if (($profile['account_key'] ?? '') !== 'shalom-in-messiah') throw new RuntimeException('Unexpected account database.');
$actor = $db->query("SELECT id FROM users WHERE role='admin' AND account_status='active' ORDER BY id LIMIT 1")->fetch_assoc();
if (!$actor) throw new RuntimeException('An active local administrator is required.');
$store = new AudienceStore($db, 1, (int)$actor['id'], 'Fictional localhost note samples');
$marker = 'localhost-notes-browser-v1';
$today = new DateTimeImmutable('today 09:15:00', new DateTimeZone('America/Chicago'));
$authors = ['Sample: Sam Lee', 'Sample: Dana Kim', 'Sample: Chris Morgan'];
$fixtures = [
    ['alex-rivera', 'Alex', 'Rivera', false, [
        "Volunteer follow-up: Alex can help at the welcome desk.\nConfirm the arrival time and share the volunteer checklist.",
        'Newsletter request: Interested in the monthly community update and upcoming workshops.',
        'Community meal: Asked whether vegetarian options will be available. Follow up with the event coordinator.',
        'Welcome call completed. Prefers an afternoon phone appointment for planning conversations.',
    ]],
    ['morgan-chen', 'Morgan', 'Chen', false, [
        'Translation volunteer: Offered to review the event welcome sheet in English and Spanish.',
        "Workshop planning:\n- Reserve a quiet meeting space.\n- Bring printed handouts.\n- Confirm accessibility arrangements.",
        'Newsletter feedback: Enjoyed the project updates and requested more volunteer stories.',
        'Follow-up completed: Shared the proposed community workshop schedule for review.',
    ]],
    ['jamie-brooks', 'Jamie', 'Brooks', false, [
        'Volunteer orientation: Available on Saturday mornings. Interested in setting up chairs and supplies.',
        'Event reminder: Requested a parking map and an estimated finish time.',
        'Community garden: Suggested a planning meeting with the neighborhood volunteer team.',
        'Checklist review is 100% complete. Keep the reference code welcome_packet for a literal-text search.',
    ]],
    ['casey-patel', 'Casey', 'Patel', false, [
        'Welcome conversation: Interested in learning about community service opportunities.',
        'Newsletter follow-up: Asked where past updates can be found.',
        'Volunteer schedule: Prefers a short weekday shift during the afternoon.',
        'Event feedback: The welcome signs were helpful. Suggested adding clearer directions to the meeting room.',
    ]],
    ['taylor-reed', 'Taylor', 'Reed', false, [
        'Community meal follow-up: Offered to help organize the serving tables.',
        'Workshop materials: Requested a large-print copy of the handout.',
        "Volunteer planning:\nTaylor and the coordinator will review the checklist together.\nNext step: Confirm the room setup.",
        'Welcome packet review: Suggested including a short list of frequently asked questions.',
    ]],
    ['jordan-ellis', 'Jordan', 'Ellis', false, [
        'Newsletter topic idea: Feature the neighborhood cleanup and volunteer appreciation event.',
        'Event planning: Can assist with checking supplies before attendees arrive.',
        'Follow-up reminder: Send the community workshop agenda when it is finalized.',
        'Volunteer thank-you: Appreciated the clear instructions and friendly welcome team.',
    ]],
    ['avery-lane', 'Avery', 'Lane', true, [
        'Archived sample: Previous volunteer coordinator. Keep these notes available for historical reference.',
        'Past event feedback: Recommended allowing more time for questions at the workshop.',
        'Newsletter archive: Requested a copy of an earlier community project update.',
        'Historical follow-up: The welcome desk checklist was reviewed and filed.',
    ]],
    ['riley-quinn', 'Riley', 'Quinn', true, [
        'Archived sample: Former community meal volunteer. This note demonstrates archived connection search results.',
        'Past workshop planning: Helped arrange the meeting room and printed handouts.',
        'Historical newsletter feedback: Short project summaries were especially useful.',
        'Volunteer record: Completed the final follow-up and returned the event supplies.',
    ]],
];

$result = $store->transaction(function () use ($store, $marker, $today, $authors, $fixtures): array {
    $createdContacts = $createdNotes = 0;
    $contactIds = [];
    foreach ($fixtures as $personIndex => [$key, $first, $last, $archived, $bodies]) {
        $email = 'note-preview-'.$key.'@example.invalid';
        $existing = $store->one('SELECT id,notes FROM marketing_contacts WHERE audience_id=? AND email=? FOR UPDATE', [$store->audienceId, $email]);
        if ($existing) {
            if ($existing['notes'] !== $marker) throw new RuntimeException('The sample address already belongs to a different record: '.$email);
            $contactIds[] = (int)$existing['id'];
            // Preserve any edits or deletions made while trying the sample data.
            continue;
        }
        $store->write("INSERT INTO marketing_contacts(audience_id,email,first_name,last_name,email_status,is_archived,source,notes)
            VALUES (?,?,?,?,'unsubscribed',?,'Localhost note samples',?)",
            [$store->audienceId, $email, $first, $last.' (Sample)', (int)$archived, $marker]);
        $contactId = (int)$store->db->insert_id;
        $contactIds[] = $contactId;
        $createdContacts++;
        foreach ($bodies as $noteIndex => $body) {
            $index = $personIndex * 4 + $noteIndex;
            $created = $today->modify('-'.(intdiv($index, 2) * 3).' days')->setTimezone(new DateTimeZone('UTC'));
            $edited = $index === 9;
            $store->write('INSERT INTO marketing_notes(contact_id,actor_user_id,actor_label,body,version,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
                [$contactId, $store->actorId, $authors[$index % count($authors)],
                    sprintf('[Localhost sample %02d] %s', $index + 1, $body), $edited ? 2 : 1,
                    $created->format('Y-m-d H:i:s'), ($edited ? $created->modify('+1 day') : $created)->format('Y-m-d H:i:s')]);
            $createdNotes++;
        }
    }
    $count = $store->one('SELECT COUNT(*) total FROM marketing_notes n INNER JOIN marketing_contacts c ON c.id=n.contact_id WHERE c.audience_id=? AND c.notes=? AND c.deleted_at IS NULL', [$store->audienceId, $marker]);
    return ['account'=>'shalom-in-messiah', 'created_connections'=>$createdContacts, 'created_notes'=>$createdNotes,
        'sample_notes'=>(int)$count['total'], 'connection_ids'=>$contactIds,
        'url'=>'http://localhost:8080/a/shalom-in-messiah/audience.php?view=notes&note_search=Localhost+sample'];
});
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";

<?php

declare(strict_types=1);
require_once __DIR__ . '/../src/record_workspace_helpers.php';
require_once __DIR__ . '/../src/user_time_helpers.php';
require_once __DIR__ . '/../src/moed/relationships/briefing.php';

function expectRecordWorkspace(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$map = 'map.php?lifecycle=active&location=needs_address&page=2';
expectRecordWorkspace(recordReturnLabel('inbound_mail.php?status=review&id=1') === 'Mailroom', 'Record links return to Mailroom');
expectRecordWorkspace(recordReturnLabel($map) === 'Map' && recordReturnLabel('view_organization.php?id=2') === 'Organization', 'Return labels identify the actual source screen');
expectRecordWorkspace(safeRecordReturnUrl($map, 'engagements.php') === $map, 'Map filters must survive a section edit');
expectRecordWorkspace(safeRecordReturnUrl('index.php', '') === 'index.php', 'Creating an organization can return to a new engagement.');
$filtered = 'contacts.php?q=Church&sort_by=organization&cursor=abc&per_page=50';
$detail = recordUrlWithQuery('view_contact.php?id=42#chron-log', ['return_to' => $filtered]);
expectRecordWorkspace(safeRecordReturnUrl($detail, '') === $detail, 'Record activity may retain a nested list destination');
expectRecordWorkspace(str_ends_with($detail, '#chron-log'), 'Query changes must not destroy the record section');
foreach (['https://example.com', '//example.com', '/\\example.com', 'logout.php', 'view_contact.php\r\nLocation: https://example.com', "view_contact.php?x=\nfoo", '../contacts.php', ['contacts.php']] as $unsafe) {
    expectRecordWorkspace(safeRecordReturnUrl($unsafe, 'contacts.php') === 'contacts.php', 'Reject unsafe destinations');
}
$created = recordUrlWithQuery('edit_inquiry.php?id=12#request-details', ['created_organization_id' => 8]);
expectRecordWorkspace($created === 'edit_inquiry.php?id=12&created_organization_id=8#request-details', 'Creation resumes the inquiry with its new selected record');
$trail = ['', 'cursor-one', 'cursor-two'];
expectRecordWorkspace(recordCursorTrail(recordEncodedCursorTrail($trail)) === $trail, 'Previous retains cursor history including the first-page empty cursor');
foreach (['not base64', base64_encode('{"x":4}'), base64_encode('[1,2]')] as $invalid) {
    expectRecordWorkspace(recordCursorTrail($invalid) === [], 'Malformed cursor history must be discarded');
}
require_once __DIR__ . '/../src/functions.php';
$nameOnly = \Dnr\Domain\OrganizationInput::normalize(['organization_name' => ' New relationship ']);
expectRecordWorkspace($nameOnly['errors'] === [] && $nameOnly['data']['organization_name'] === 'New relationship', 'Name-only intake must be valid before any address is known');
$partial = \Dnr\Domain\OrganizationInput::normalize(['organization_name' => 'Partial address', 'physical_country' => 'US', 'physical_city' => 'Chicago']);
expectRecordWorkspace($partial['errors'] === [], 'A partial address must not block relationship intake');
$badRegion = \Dnr\Domain\OrganizationInput::normalize(['organization_name' => 'Bad region', 'physical_country' => 'US', 'physical_state' => 'Atlantis']);
expectRecordWorkspace($badRegion['errors'] !== [], 'Optional address fields must still reject invalid supplied values');
$contactInput = ['contact_first_name' => 'Avery', 'contact_last_name' => 'Morgan', 'contact_role' => 'admin', 'contact_email' => 'avery@example.org'];
expectRecordWorkspace(\Dnr\Domain\ContactInput::normalize($contactInput)['errors'] === [], 'A contact needs only one valid email entry');
expectRecordWorkspace(\Dnr\Domain\ContactInput::normalize(array_merge($contactInput, ['contact_email' => 'invalid']))['errors'] !== [], 'A single email entry must still be validated');
expectRecordWorkspace(\Dnr\Domain\ContactInput::normalize($contactInput + ['contact_email_confirm' => 'someone@example.org'])['errors'] !== [], 'Legacy callers submitting a confirmation must still match');
$_SESSION['display_timezone'] = 'America/Chicago';
$messages = relationshipChronEntries([
    ['created_at' => '2026-01-01 03:00:00', 'id' => 17, 'outbound_email_message_id' => 5,
     'entry_text' => "OUTBOUND EMAIL\nBcc: private@example.test\nSubject: Workshop guide\n\nPrivate body"],
    ['created_at' => '2025-12-31 03:00:00', 'id' => 16, 'inbound_email_message_id' => 4,
     'entry_text' => "Email captured by MOED\nFrom: private@example.test\nSubject: Return visit\n\nPrivate body"],
], 'view_contact.php?id=4');
expectRecordWorkspace(array_column($messages, 'title') === ['Workshop guide', 'Return visit']
    && $messages[0]['url'] === 'view_contact.php?id=4#chron-log-entry-17', 'Mail summaries expose only the subject and link to the Chron source');
expectRecordWorkspace($messages[0]['date'] === '2025-12-31'
    && relationshipEntry('2026-01-01', 'Past Engagement', 'Service', 'view_engagement.php?id=2')['date'] === '2026-01-01',
    'Display mail in the user timezone without shifting the scheduled event day');
expectRecordWorkspace(relationshipElapsed('2025-10-28', '2026-12-28') === '14 months ago'
    && relationshipElapsed('2026-12-27', '2026-12-28') === 'Yesterday', 'Use calendar months and singular day labels');
echo "Record workspace tests passed.\n";

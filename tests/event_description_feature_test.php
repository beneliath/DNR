<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/engagement_view_helpers.php';

function expectEventDescriptionFeature($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$migration = file_get_contents(__DIR__ . '/../migrations/20260817_add_event_description.sql');
$create_engagement = file_get_contents(__DIR__ . '/../src/index.php');
$edit_engagement = file_get_contents(__DIR__ . '/../src/edit_engagement.php');
$engagement_write = file_get_contents(__DIR__ . '/../src/app/Service/EngagementWrite.php');
$engagement_update_plan = file_get_contents(__DIR__ . '/../src/app/Service/EngagementUpdatePlan.php');
$view_engagement = file_get_contents(__DIR__ . '/../src/view_engagement.php');

expectEventDescriptionFeature(
    str_contains($migration, 'ADD COLUMN event_description TEXT'),
    'the forward migration must include the event description.'
);
expectEventDescriptionFeature(
    str_contains($create_engagement, 'name="event_description"')
        && str_contains($engagement_write, 'organization_id, event_title, event_description'),
    'new engagements must accept and save an event description.'
);
expectEventDescriptionFeature(
    str_contains($edit_engagement, 'name="event_description"')
        && str_contains($engagement_write, 'EngagementUpdatePlan::build')
        && str_contains($engagement_update_plan, "'event_description'"),
    'existing engagements must display and save an event description.'
);
$engagement = [
    'event_start_date' => '2026-12-29',
    'event_end_date' => '2026-12-29',
    'event_description' => "Setup & welcome\n<em>Opening</em>",
];
$venue = 'Hall';
$has_location = $event_day = false;
$lead_contact = null;
$contacts = $presentations = [];
$event_type_label = 'Event';
ob_start();
require __DIR__ . '/../src/templates/engagement_overview.php';
$overview = ob_get_clean();
expectEventDescriptionFeature(
    str_contains($view_engagement, '/templates/engagement_overview.php')
        && str_contains($overview, "Setup &amp; welcome<br />\n&lt;em&gt;Opening&lt;/em&gt;"),
    'engagement details must safely preserve description line breaks.'
);

echo "Event description feature tests passed.\n";

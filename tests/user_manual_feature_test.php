<?php

function expectUserManual(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "User manual feature test failed: {$message}\n");
        exit(1);
    }
}

$manual = file_get_contents(__DIR__ . '/../src/help.php');
expectUserManual(str_contains($manual, 'Find a page') && str_contains($manual, 'MOED M') && str_contains($manual, 'Menu → Edit'), 'Phone navigation should cover finding a page, going home and changing shortcuts.');
$header = file_get_contents(__DIR__ . '/../src/templates/header.php');
$profile = file_get_contents(__DIR__ . '/../src/profile.php');
$styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/help.css');
$behavior = file_get_contents(__DIR__ . '/../src/assets/js/user-manual.js');
$package = file_get_contents(__DIR__ . '/../package.json');
$assetCatalog = file_get_contents(__DIR__ . '/../scripts/frontend-assets.mjs');

foreach (['quick-jump', 'dashboard', 'task-focus', 'task-closeout', 'reply-task', 'reply-task-edit', 'new-engagement-toolbar', 'presentation-giving', 'media-list'] as $example) {
    expectUserManual(str_contains($manual, "renderManualExample('$example',"), "Missing illustrated topic for $example");
    expectUserManual(is_file(__DIR__ . "/../src/assets/docs/examples/$example.png"), "Missing browser screenshot for $example");
}
foreach (['Track a Media Post', 'Speaker Statistics', 'Media Only', 'Administration → Switch Account', 'Control + Enter', 'Control + Command + A', 'Control + Command + S', 'Command + Shift + I'] as $topic) {
    expectUserManual(str_contains($manual, $topic), "Missing manual guidance for $topic");
}
expectUserManual(
    str_contains($manual, 'Hover over a sidebar entry or use <kbd>Tab</kbd>')
        && str_contains($manual, 'Press <kbd>Esc</kbd> to dismiss the tooltip.')
        && str_contains($manual, 'expanded sidebar shows shortcut keys beside the menu label')
        && str_contains($manual, '<kbd>Shift + Control + Command + L</kbd>')
        && str_contains($manual, 'Select the date above the landscape')
        && str_contains($manual, 'Hover over the <strong>AI Coach</strong> button'),
    'The manual should explain how to reveal navigation and AI Coach shortcuts.'
);
foreach ([$manual, $header, $profile, $styles, $behavior, $package] as $source) {
    expectUserManual(is_string($source), 'all manual source files should be readable.');
}

expectUserManual(
    str_contains($manual, 'requireLogin();')
        && str_contains($manual, "\$manual_role = (string) (\$_SESSION['role'] ?? 'reviewer');")
        && str_contains($manual, "'assets/css/pages/help.min.css'")
        && str_contains($manual, "'assets/js/user-manual.min.js'"),
    'the manual should be authenticated, role-aware, and load committed production assets.'
);

$chapters = [
    'orientation',
    'roles',
    'dashboard',
    'booking-pipeline',
    'engagements',
    'organizations-contacts',
    'work-queue',
    'chron-mail',
    'map-calendar',
    'reimbursements',
    'profile-security',
    'mattermost',
    'administration',
    'troubleshooting',
];
foreach ($chapters as $chapter) {
    expectUserManual(
        str_contains($manual, 'id="' . $chapter . '" data-manual-section')
            && str_contains($manual, 'href="#' . $chapter . '" data-manual-toc'),
        "the {$chapter} chapter should have matching content and table-of-contents anchors."
    );
}
expectUserManual(
    substr_count($manual, 'data-manual-section') === count($chapters)
        && str_contains($manual, 'data-manual-search')
        && str_contains($manual, 'data-manual-status')
        && str_contains($manual, 'data-manual-empty'),
    'the searchable manual should expose all chapters and accessible result feedback.'
);

foreach ([
    'dashboard.php',
    'inquiries.php',
    'engagements.php',
    'organizations.php',
    'contacts.php',
    'tasks.php',
    'standard_tasks.php',
    'inbound_mail.php',
    'map.php',
    'view_calendar.php#calendar-subscriptions-title',
    'profile.php',
    'two_factor_settings.php',
    'users.php',
    'audit_log.php',
    'database_maintenance.php',
    'operations.php',
] as $destination) {
    expectUserManual(
        str_contains($manual, 'href="' . $destination . '"'),
        "the manual should link to {$destination}."
    );
}

expectUserManual(
    str_contains($manual, 'Reviewer')
        && str_contains($manual, 'Editor')
        && str_contains($manual, 'Administrator')
        && str_contains($manual, 'Lifecycle and confirmation are independent.')
        && str_contains($manual, 'applicationInboundMarkerExample(123)')
        && str_contains($manual, 'Permanent Means Permanent'),
    'the manual should explain role boundaries, event state, email routing, and destructive actions.'
);

expectUserManual(
    str_contains($manual, 'Inquiry and Booking Pipeline')
        && str_contains($manual, 'New Inquiry')
        && str_contains($manual, 'next action')
        && str_contains($manual, 'Review the booking')
        && str_contains($manual, 'read-only')
        && str_contains($manual, 'source record'),
    'the manual should give users a concise, high-level path from inquiry capture through booking.'
);

expectUserManual(
    str_contains($manual, '/moed connect CODE')
        && str_contains($manual, '/moed today')
        && str_contains($manual, '/moed event search TEXT')
        && str_contains($manual, 'an email routing marker you can copy')
        && str_contains($manual, 'Both cards show the email routing marker')
        && str_contains($manual, '/moed link-event ID')
        && str_contains($manual, 'On desktop and mobile, a linked channel’s sidebar label begins with a compact marker')
        && str_contains($manual, 'leaving more room for the channel title')
        && str_contains($manual, 'full signed routing marker remains available')
        && str_contains($manual, 'colored chain control')
        && str_contains($manual, '<strong>MOED engagement</strong> from the channel menu')
        && str_contains($manual, 'MOED is authoritative')
        && str_contains($manual, '<strong>Message actions</strong> using the grid/apps icon')
        && str_contains($manual, 'not the three-dot menu')
        && str_contains($manual, '<strong>Add MOED task</strong> creates follow-up work')
        && str_contains($manual, 'Add to MOED Chron')
        && str_contains($manual, "adds the post to the linked engagement's history")
        && str_contains($manual, 'Send Engagement Email from Mattermost')
        && str_contains($manual, 'Send via MOED email')
        && str_contains($manual, 'Send and add to Chron')
        && str_contains($manual, 'Each unique address receives a separate message')
        && str_contains($manual, 'the MOED bot privately notifies')
        && str_contains($manual, 'Read the Receipt Reactions')
        && str_contains($manual, '<code>:memo:</code> reaction')
        && str_contains($manual, '<code>:email:</code> reaction')
        && str_contains($manual, 'Both may appear')
        && str_contains($manual, 'Earlier Chron entries and emails are not marked retroactively')
        && str_contains($manual, 'Opening, reviewing, or canceling a form changes nothing')
        && str_contains($manual, 'Reviewers stay read only')
        && str_contains($manual, 'Private by default')
        && str_contains($manual, 'select <strong>Mattermost</strong> next to <strong>Account Security</strong>')
        && str_contains($profile, 'href="mattermost.php"'),
    'the manual should explain the Mattermost entry point on My Profile, plugin workflow, privacy, and role boundaries.'
);

expectUserManual(
    str_contains($manual, 'PDF Speaker Notes')
        && str_contains($manual, 'PDF up to 100 MB')
        && str_contains($manual, 'Speaker QR Codes')
        && str_contains($manual, 'Giving Response for a Presentation')
        && str_contains($manual, 'Hide Non-First Recurring Gifts')
        && str_contains($manual, 'Download Selected QR Codes')
        && str_contains($manual, 'website, bio, donations, connection, blog, books, custom links, notes, and PPT Slidedeck')
        && str_contains($manual, '<strong>Copy Link</strong> icon')
        && str_contains($manual, 'Speakers → Edit Speaker → Custom Links')
        && str_contains($manual, 'Download PNG or SVG')
        && str_contains($manual, 'Save Changes')
        && str_contains($manual, 'copy icon immediately beside the marker'),
    'the manual should explain presentation assets, nearby saving, and routing-marker copying.'
);

expectUserManual(
    str_contains($manual, 'Send and Track Event Email')
        && str_contains($manual, 'Booking confirmation')
        && str_contains($manual, 'Select recipients')
        && str_contains($manual, 'Speakers assigned to active presentations are optional and unchecked by default')
        && str_contains($manual, 'To and Cc addresses are visible')
        && str_contains($manual, 'Bcc addresses stay hidden')
        && str_contains($manual, '<strong>Cc Me</strong>')
        && str_contains($manual, '<strong>Bcc Me</strong>')
        && str_contains($manual, 'share-safe brief')
        && str_contains($manual, 'Queue Email')
        && str_contains($manual, 'Retry Failed Deliveries')
        && str_contains($manual, 'Automatic Chron History')
        && str_contains($manual, 'Sending a booking, reconfirmation, or thank-you message')
        && str_contains($manual, 'How Inbound Email Finds Its Records')
        && str_contains($manual, 'An Outbound Email Failed or Cannot Be Queued'),
    'the manual should explain outbound correspondence as a concise workflow integrated with tasks, Chron, and inbound email.'
);

expectUserManual(
    str_contains($manual, 'Enter Organization Addresses')
        && str_contains($manual, 'countries worldwide')
        && str_contains($manual, 'Choose the country before the region')
        && str_contains($manual, 'United States of America')
        && str_contains($manual, 'Canadian address')
        && str_contains($manual, 'State/Province')
        && str_contains($manual, 'A contact can be saved without an organization.'),
    'the manual should explain international organization addresses and optional contact organizations.'
);

expectUserManual(
    str_contains($manual, 'Enter a required event title')
        && str_contains($manual, 'Set the start date, end date, and event type in the toolbar')
        && str_contains($manual, '<strong>Use Organization Address</strong>')
        && str_contains($manual, '<strong>Replace Event Location</strong>')
        && str_contains($manual, 'A rounded outline pulses around the selected card')
        && str_contains($manual, 'Initial standard tasks go to the selected <strong>Caller</strong>')
        && str_contains($manual, 'Changing the Caller later does not reassign these tasks')
        && str_contains($manual, 'reassign those tasks in the Work Queue')
        && str_contains($manual, 'creates absent standard items on an active engagement and assigns them to the acting user')
        && str_contains($manual, 'reschedules its active generated tasks')
        && str_contains($manual, 'due date was manually overridden keeps that date')
        && str_contains($manual, '<strong>My Tasks</strong>, <strong>Everyone’s Tasks</strong>, or <strong>Unassigned Tasks</strong>')
        && str_contains($manual, 'The counts in the landscape reflect that choice, your search, and any related-record filter')
        && str_contains($manual, 'Confirm that the amounts are final')
        && str_contains($manual, 'View Financial Closeout')
        && str_contains($manual, 'Finalizing the report completes it automatically')
        && str_contains($manual, 'bulk <strong>Complete</strong> update skips it')
        && str_contains($manual, 'Finalized financial history prevents permanent deletion')
        && str_contains($manual, 'Deleting a contact removes')
        && str_contains($manual, 'pending invitations can be deleted directly'),
    'the manual should prioritize accurate scheduling, ownership, reminders, and data-safety guidance.'
);

expectUserManual(
    str_contains($manual, 'Duplicate a Task to Another Event')
        && str_contains($manual, '<strong>Duplicate to Another Event</strong>')
        && str_contains($manual, '<strong>Search events</strong>')
        && str_contains($manual, 'choose a different event from the results')
        && str_contains($manual, 'duplicate starts <strong>Open</strong>')
        && str_contains($manual, 'the original is unchanged.'),
    'the manual should explain how to duplicate a task safely to a different event.'
);

expectUserManual(
    str_contains($manual, 'Monthly Calendar')
        && str_contains($manual, '<strong>Previous</strong>')
        && str_contains($manual, '<strong>Next</strong>')
        && str_contains($manual, '<strong>Events</strong>')
        && str_contains($manual, '<strong>My Tasks</strong>')
        && str_contains($manual, '<strong>All Tasks</strong>')
        && str_contains($manual, '<strong>Everything</strong>')
        && str_contains($manual, 'Your task accent color.')
        && str_contains($manual, 'rose-colored cell'),
    'the manual should explain month navigation, calendar content filters, color coding, and the current-day highlight.'
);

expectUserManual(
    str_contains($header, "'help' => ['help.php']")
        && str_contains($header, 'href="help.php"')
        && str_contains($header, '<span>User Manual</span>'),
    'the shared application shell should expose and activate the manual.'
);

expectUserManual(
    str_contains($styles, 'var(--surface)')
        && str_contains($styles, 'var(--accent)')
        && str_contains($styles, 'var(--primary-subtle)')
        && str_contains($styles, '@media (max-width: 700px)')
        && str_contains($styles, '@media (prefers-reduced-motion: no-preference)')
        && str_contains($styles, '@media print'),
    'manual styling should use the app theme, responsive layout, reduced-motion handling, and print support.'
);

expectUserManual(
    preg_match(
        '/\.manual-search-control input\[type="search"\]\s*\{[^}]*margin:\s*0\s*!important;[^}]*outline:\s*0\s*!important;[^}]*box-shadow:\s*none\s*!important;/s',
        $styles
    ) === 1,
    'the manual search input should clear global field margins and its internal focus outline so the exterior pane defines the control.'
);

expectUserManual(
    preg_match(
        '/\.manual-search-control:focus-within\s*\{[^}]*border-color:\s*var\(--primary\);[^}]*box-shadow:\s*var\(--focus-ring\),/s',
        $styles
    ) === 1,
    'the manual search pane should retain the visible focus indicator for the composite control.'
);

expectUserManual(
    preg_match('/\.manual-container\s*\{[^}]*width:\s*min\(100%, var\(--app-content-max\)\);[^}]*max-width:\s*var\(--app-content-max\);/s', $styles) === 1
        && preg_match(
        '/\.user-manual-page \.app-footer\s*\{[^}]*width:\s*min\(100%, var\(--app-content-max\)\);[^}]*padding-left:\s*calc\(clamp\(24px, 4vw, 56px\) \+ 216px \+ clamp\(30px, 5vw, 72px\)\);/s',
        $styles
    ) === 1
        && preg_match(
            '/@media \(max-width: 900px\).*?\.user-manual-page \.app-footer\s*\{[^}]*padding-left:\s*clamp\(24px, 4vw, 56px\);/s',
            $styles
        ) === 1,
    'the manual footer should align with the content-card column on wide screens and return to the page edge when the manual collapses to one column.'
);

expectUserManual(
    str_contains($manual, 'href="#manual-end"') && str_contains($manual, 'id="manual-end"')
        && !str_contains($manual, 'End of User Manual'),
    'Bottom should retain its scroll target without an extra closing label.'
);

expectUserManual(
    preg_match(
        '/@media \(forced-colors: active\)\s*\{\s*\.manual-search-control:focus-within\s*\{[^}]*outline:\s*2px solid Highlight;[^}]*outline-offset:\s*2px;/s',
        $styles
    ) === 1,
    'the exterior manual search pane should remain visibly focused in forced-colors mode.'
);

expectUserManual(
    str_contains($behavior, "terms.every")
        && str_contains($behavior, "event.key === '/'")
        && str_contains($behavior, "event.key === 'Escape'")
        && str_contains($behavior, "IntersectionObserver")
        && str_contains($behavior, "status.textContent"),
    'manual behavior should provide multi-term search, keyboard access, chapter tracking, and live status updates.'
);

expectUserManual(
    str_contains($package, 'node scripts/build-frontend-assets.mjs js')
        && str_contains($assetCatalog, "name: 'user-manual'"),
    'the production asset build should include the manual behavior.'
);

echo "User manual feature tests passed.\n";

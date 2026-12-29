<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
startSecureSession();
requireLogin();
require_once __DIR__ . '/templates/manual-example.php';

$manual_role = (string) ($_SESSION['role'] ?? 'reviewer');
$manual_role_label = ucfirst($manual_role);
$manual_can_manage = in_array($manual_role, ['admin', 'editor'], true);
$manual_is_admin = $manual_role === 'admin';
$manual_brand = applicationBrandName();
$manual_marker_example = applicationInboundMarkerExample(123);
$manual_marker_template = str_replace('123', 'ID', $manual_marker_example);
$manual_dashboard_days = applicationWorkflowSetting('dashboard_upcoming_days');
$manual_task_days = applicationWorkflowSetting('task_upcoming_days');
$manual_access_summary = match ($manual_role) {
    'admin' => 'You can manage every record and use the administrator, audit, and backup tools.',
    'editor' => 'You can create and maintain records, tasks, financial closeouts, and engagement correspondence.',
    default => 'You have read-only access to records, exports, maps, calendars, and your own account.',
};
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('User Manual'), [
    'styles' => [
        'assets/css/style.min.css',
        'assets/css/modern.min.css',
        'assets/css/pages/help.min.css',
    ],
    'scripts' => ['assets/js/user-manual.min.js'],
]); ?>
<body class="user-manual-page">
<?php include 'templates/header.php'; ?>
<main class="container manual-container">
    <section class="manual-hero" id="manual-top" tabindex="-1" aria-labelledby="manual-title">
        <span class="manual-eyebrow"><?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> Reference Guide</span>
        <section class="manual-hero-copy">
            <h1 id="manual-title" tabindex="-1">User Manual</h1>
            <?php if (aiCoachEnabled()): ?>
                <button type="button" class="manual-coach-entry button-secondary" data-coach-open aria-controls="moed-coach" aria-expanded="false">Learn with AI Coach</button>
            <?php endif; ?>
            <p>Everything you need to plan engagements, keep relationship history, coordinate follow-up work, manage reimbursements, and protect the records entrusted to <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?>.</p>
            <a class="manual-inline-link" href="<?php echo htmlspecialchars(assetUrl('assets/docs/moed-comprehensive-user-manual.pdf'), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" aria-label="View Comprehensive User Guide (PDF, Opens in a New Tab)">View Comprehensive User Guide <span aria-hidden="true">↗</span></a>
        </section>
        <section class="manual-role-summary" aria-label="Your Access">
            <span>Your Access</span>
            <strong><?php echo htmlspecialchars($manual_role_label, ENT_QUOTES, 'UTF-8'); ?></strong>
            <p><?php echo htmlspecialchars($manual_access_summary, ENT_QUOTES, 'UTF-8'); ?></p>
        </section>
        <form class="manual-search" role="search" data-manual-search-form>
            <label for="manual-search-input">Search the Manual</label>
            <section class="manual-search-control">
                <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                <input type="search" id="manual-search-input" placeholder="Try “Receipts”, “Financial Closeout”, or “Archive”" autocomplete="off" data-manual-search>
                <button data-button="tertiary" type="button" class="button-secondary" data-manual-clear hidden>Clear</button>
            </section>
            <p class="manual-search-hint"><span data-manual-status role="status" aria-live="polite">Showing all 14 chapters.</span><span>Press <kbd>/</kbd> to search</span></p>
            <section class="manual-search-results" data-manual-results hidden aria-labelledby="manual-results-title">
                <h2 id="manual-results-title">Matching Topics</h2>
                <p>Select a topic to jump to the highlighted text, or press <kbd>Enter</kbd> to open the first match.</p>
                <ol data-manual-result-list></ol>
            </section>
        </form>
        <nav class="manual-quick-links" aria-label="Popular Help Topics">
            <a href="#booking-pipeline"><span>01</span><strong>Qualify an Inquiry</strong><small>Stages, Next Actions, Booking</small></a>
            <a href="#engagements"><span>02</span><strong>Plan an Engagement</strong><small>Schedule, People, Presentations</small></a>
            <a href="#work-queue"><span>03</span><strong>Manage Follow-Up</strong><small>Owners, Due Dates, Reminders</small></a>
            <a href="#reimbursements"><span>04</span><strong>Submit Expenses</strong><small>Receipts, Review, and Delivery</small></a>
        </nav>
    </section>

    <section class="manual-shell">
        <aside class="manual-toc" aria-label="Manual Chapters">
            <span class="manual-toc-label">On This Page</span>
            <nav>
                <a href="#orientation" data-manual-toc><span>01</span>Getting Oriented</a>
                <a href="#roles" data-manual-toc><span>02</span>Roles and Access</a>
                <a href="#dashboard" data-manual-toc><span>03</span>Daily Dashboard</a>
                <a href="#booking-pipeline" data-manual-toc><span>04</span>Booking Pipeline</a>
                <a href="#engagements" data-manual-toc><span>05</span>Engagements</a>
                <a href="#organizations-contacts" data-manual-toc><span>06</span>Organizations, Contacts, and Speakers</a>
                <a href="#work-queue" data-manual-toc><span>07</span>Work Queue</a>
                <a href="#chron-mail" data-manual-toc><span>08</span>Chron and Email</a>
                <a href="#map-calendar" data-manual-toc><span>09</span>Map and Calendar</a>
                <a href="#reimbursements" data-manual-toc><span>10</span>Reimbursements</a>
                <a href="#profile-security" data-manual-toc><span>11</span>Profile and Security</a>
                <a href="#mattermost" data-manual-toc><span>12</span>Mattermost</a>
                <a href="#administration" data-manual-toc><span>13</span>Administration</a>
                <a href="#troubleshooting" data-manual-toc><span>14</span>Troubleshooting</a>
            </nav>
        </aside>

        <section class="manual-content" data-manual-content>
            <section class="manual-chapter" id="orientation" data-manual-section data-keywords="start quick jump command ctrl keyboard shortcut form sections show password navigation sidebar tooltip hover focus fixed logo profile scroll mobile theme light dark action icons archive delete keyboard getting around pagination records per page list size remember search sort footer version ai coach chatbot conversation walkthrough helpful feedback needs work enter stop answer comprehensive manual">
                <header class="manual-chapter-heading">
                    <span>Chapter 01</span>
                    <h2>Getting Oriented</h2>
                    <p><?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> keeps event planning, people, communication history, and next actions connected instead of scattering them across separate systems.</p>
                </header>

                <article class="manual-callout manual-callout-accent">
                    <span class="manual-callout-icon" aria-hidden="true">◇</span>
                    <div class="manual-callout-body">
                        <h3>The Record Model at a Glance</h3>
                        <p>An <strong>Inquiry</strong> holds a possible booking while it is being qualified. Once booked, it creates an <strong>Engagement</strong> linked to an <strong>Organization</strong> and its <strong>Contacts</strong>. These records can carry <strong>Chron Log</strong> history and <strong>Follow-Up Work</strong>.</p>
                    </div>
                </article>

                <section class="manual-subsection">
                    <h3 id="manual-topic-orientation-quick-jump">Open a Page with Quick Jump</h3>
                    <p>On a computer, choose <strong>Quick Jump</strong> above your profile or press <kbd>Command + K</kbd> on a Mac or <kbd>Ctrl + K</kbd> on Windows. If you are typing in a field, leave the field first. On a phone, tap <strong>Menu</strong> and use <strong>Find a page</strong>.</p>
                    <p>Type <strong>calendar</strong> or <strong>MessageMonkey</strong>. Select a result, or use the arrow keys and press <kbd>Enter</kbd>. Press <kbd>Esc</kbd> to cancel. Results include the pages available to your role, even in collapsed sidebar groups. To find a person or event by name, use <strong>Search Records</strong> instead.</p>
                    <p>To find a saved connection note or email, open <strong>MessageMonkey</strong> and type a phrase in <strong>Search MessageMonkey</strong> at the top. Choose <strong>Notes</strong> to narrow the results to connection notes. Editors and administrators can also choose <strong>Correspondence</strong> to search email subjects and message text.</p>
                    <p>Search includes active and archived connections. <strong>Archived Connection</strong> beside a note or email describes the person. On the profile, check <strong>Active</strong> or <strong>Archived</strong> beside the title and read <strong>Subscription Status</strong> separately. An archived subscriber is excluded from campaigns.</p>
                    <?php renderManualExample('quick-jump', 'Quick Jump with Matching Destinations', inlineDialog: true); ?>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-orientation-phone-navigation">Get Around on a Phone</h3>
                    <p>Tap the <strong>MOED M</strong> at the bottom left to return to your Dashboard from either workspace. When the menu is open, the M is at the top left.</p>
                    <p>Tap <strong>Menu</strong> and type a destination in <strong>Find a page</strong>. For example, type <strong>calendar</strong> and tap <strong>Calendar</strong>. To look up an event or a person, use <strong>Search</strong> in the top bar.</p>
                    <p>The three middle buttons are shortcuts. <strong>Mail</strong> opens MessageMonkey Home. To change a shortcut, tap <strong>Menu → Edit</strong>, tap the minus sign on a shortcut, then choose its replacement. Fill all three spaces, tap <strong>Done</strong> and close the menu. Your browser remembers separate choices for MOED and MessageMonkey for your user and account.</p>
                </section>

                <section class="manual-card-grid manual-card-grid-three">
                    <article class="manual-card">
                        <span class="manual-card-number">1</span>
                        <h3>Use the Sidebar</h3>
                        <p>Hover over a sidebar entry or use <kbd>Tab</kbd> to focus it. A tooltip explains what you can do there. Press <kbd>Esc</kbd> to dismiss the tooltip.</p>
                        <p>Choose <strong>Audience</strong> to look up a connection. Choose <strong>MessageMonkey</strong> for a summary of recent campaigns and audience growth. In its top bar, select the monkey to open MessageMonkey Home or the MOED logo to return to the Dashboard.</p>
                        <p>Scroll between the logo and your profile to reach every destination. Find <strong>Email Templates</strong> under Work and <strong>Media</strong> between Engagements and Calendar under Schedule. A teal outlined number beside <strong>Mailroom</strong> counts messages awaiting review.</p>
                        <p>In a narrow computer window, use the menu button in the top bar. Select <strong>Close navigation</strong>, tap outside the panel, or press <kbd>Esc</kbd> to close it.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-card-number">2</span>
                        <h3>Sign In and Switch the Theme</h3>
                        <p>On the sign-in screen, use the theme button in the top corner. To check a password in private, select the eye in the password field. Select it again to hide the text before signing in. Complete the usual verification step.</p>
                        <p>Select <strong>Dark Theme</strong> or <strong>Light Theme</strong> near the bottom of the sidebar to change the current screen. This browser remembers your choice for each screen in your account. You can keep the Dashboard light and Tasks dark. Changing records or filters keeps that screen’s theme.<?php if ($manual_brand === 'MOED'): ?> Look at the mountain M in the logo for an orange sun in light mode or a white moon in dark mode.<?php endif; ?></p>
                        <p>Press <kbd>Shift + Control + Command + L</kbd> to switch every screen in this account to the opposite of the current theme. This replaces individual screen choices in this browser, including open MessageMonkey tabs. You can still customize individual screens afterward.</p>
                        <p>On the sign-in and verification screens, select <strong>Pause Animation</strong> or <strong>Play Animation</strong> in the scenery. To keep the Dashboard still too, turn on reduced motion in your device settings.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-card-number">3</span>
                        <h3>Open Your Account</h3>
                        <p>Select your fixed name and picture block to open <strong>My Profile</strong>, or its adjacent sign-out icon to log out. The My Profile header contains <strong>Account Security</strong>, <strong>Mattermost</strong>, and <strong>Calendar Subscriptions</strong>. The profile tile stays highlighted on the first two pages. <strong>Calendar Subscriptions</strong> opens the subscriptions section with <strong>Calendar</strong> selected in the sidebar. <strong>User Manual</strong> and the theme switch are in the lower part of the scrollable menu.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-orientation-keyboard-shortcuts">Mac Keyboard Shortcuts</h3>
                    <section class="manual-table-wrap" tabindex="0" aria-label="Mac Keyboard Shortcuts">
                        <table class="manual-table data-table">
                            <thead><tr><th>Destination or Action</th><th>Keys</th></tr></thead>
                            <tbody>
                                <tr><td>Quick Jump</td><td><kbd>Command + K</kbd></td></tr>
                                <tr><td>MOED Dashboard</td><td><kbd>Command + Shift + Comma</kbd></td></tr>
                                <tr><td>Reimbursements</td><td><kbd>Control + Command + R</kbd></td></tr>
                                <tr><td>MessageMonkey Home</td><td><kbd>Command + Shift + Period</kbd></td></tr>
                                <tr><td>Audience</td><td><kbd>Command + Period</kbd></td></tr>
                                <tr><td>MessageMonkey Inbox</td><td><kbd>Command + Shift + I</kbd></td></tr>
                                <tr><td>Audience → Subsplash Sync</td><td><kbd>Control + Command + S</kbd></td></tr>
                                <tr><td>Campaigns</td><td><kbd>Command + C</kbd></td></tr>
                                <tr><td>Giving Dashboard</td><td><kbd>Command + Shift + Z</kbd></td></tr>
                                <tr><td>Switch the theme on this screen</td><td><kbd>Control + Command + L</kbd></td></tr>
                                <tr><td>Switch the theme on all MOED and MessageMonkey screens</td><td><kbd>Shift + Control + Command + L</kbd></td></tr>
                                <tr><td>Open or minimize AI Coach in MOED</td><td><kbd>Control + Command + A</kbd></td></tr>
                            </tbody>
                        </table>
                    </section>
                    <p>On a computer, the expanded sidebar shows shortcut keys beside the menu label. To use a shortcut, close any open dialog and click outside text fields and editors. Shortcuts follow your access. If text is selected, <kbd>Command + C</kbd> copies it.</p>
                </section>

                <section class="manual-subsection">
                    <h3>A Practical First Session</h3>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Complete your profile.</strong><p>Review your name, phone, picture, and verified recovery email in <a href="profile.php">My Profile</a>.</p></section></li>
                        <li><span>02</span><section><strong>Protect the account.</strong><p>Enroll an authenticator and store the one-time recovery codes from <a href="two_factor_settings.php">Account Security</a>.</p></section></li>
                        <li><span>03</span><section><strong>Check the daily view.</strong><p>Use the <a href="dashboard.php">Dashboard</a> to scan upcoming engagements, assigned work, and missing details.</p></section></li>
                        <li><span>04</span><section><strong>Find the relationship.</strong><p>Open the organization and relevant contacts before an event to review relationship details, financial history, Chron, and open work.</p></section></li>
                        <li><span>05</span><section><strong>Leave a clear next action.</strong><p>When a conversation creates a commitment, record the communication in Chron and create an owned, dated task.</p></section></li>
                    </ol>
                </section>

                <section class="manual-subsection" id="using-ai-coach">
                    <h3>Learn with AI Coach</h3>
                    <p>When enabled, <strong>AI Coach</strong> offers guided practice in MOED. Select the button on the right edge of the page, open it from navigation on a smaller screen, or choose <strong>Learn with AI Coach</strong> at the top of this manual.</p>
                    <p>Hover over the <strong>AI Coach</strong> button to see its shortcut. On a Mac, press <kbd>Control + Command + A</kbd> to open the panel. Press the same keys again, even while typing a question, or select the minus button to minimize it. Reopen the panel to continue your draft.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Ask about your goal.</strong><p>Type in <strong>How do I…?</strong>, then press <kbd>Enter</kbd> or select <strong>Ask</strong>. For example, ask “What does MOED do?” or “How do I add speaker notes to this presentation?” Use <kbd>Shift</kbd>+<kbd>Enter</kbd> for a new line.</p></section></li>
                        <li><span>02</span><section><strong>Follow the explanation or guided step.</strong><p>The coach uses your current page, role, and basic interface state to guide you. It can explain a feature conversationally, give numbered instructions, or offer a supported interactive walkthrough. A follow-up question can refer to the preceding conversation.</p></section></li>
                        <li><span>03</span><section><strong>Check the source and make the change yourself.</strong><p>Manual source buttons open the relevant page of the Comprehensive User Guide PDF. The coach draws on this guide and verified application procedures. It does not enter field values, upload a file, save a form, send a message, or grant additional permissions.</p></section></li>
                    </ol>
                    <p>The conversation and walkthrough cards appear in chronological order. Sending a question brings the latest question and answer into view. You can navigate to another MOED page in the same browser tab while an answer is being prepared; the panel resumes the conversation there.</p>
                </section>

                <section class="manual-subsection" id="coach-walkthroughs">
                    <h3>Follow an Interactive Walkthrough</h3>
                    <p>Select a walkthrough in the opening panel or ask in your own words. For event work, choose <strong>Add a New Event</strong>, <strong>Change Event Dates</strong>, <strong>Add Speaker Notes PDF</strong>, <strong>Add a PowerPoint</strong>, or <strong>Delete a Presentation</strong>.</p>
                    <p>For follow-up work, choose <strong>Understand Waiting Tasks</strong>, <strong>Assign a Task</strong>, <strong>Add a Task</strong>, or <strong>Subscribe to Your Calendar</strong>. Ask why a feature works to get an explanation. The coach may ask a clarifying question before offering steps.</p>
                    <p>For event tasks, select the event’s <strong>Tasks</strong> tab before <strong>Add Task</strong>. In a task form, use <strong>Change record</strong> and <strong>Find a related record</strong> to choose a different linked record. Assignment uses <strong>Assigned to</strong>; the check-mark completes a task. Calendar subscriptions are personal and available to reviewers too. The copy step appears only after the private link has been created; keep that link out of coach questions.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Choose the task.</strong><p>The card starts from your current page. If the task needs another page, use its navigation link. For a new event, go to <strong>Engagements</strong>, select <strong>+ New Engagement</strong>, and choose the organization inside the form.</p></section></li>
                        <li><span>02</span><section><strong>Locate the next control.</strong><p>Select the card’s <strong>show</strong> button to highlight the named control. You still select it yourself. For presentation files, first select the event’s <strong>Presentations</strong> tab, then <strong>Edit Presentations</strong>; the editing button is not visible on the Activity tab.</p></section></li>
                        <li><span>03</span><section><strong>Complete the step on the page.</strong><p>The coach follows supported page and form changes and updates its next instruction. If the card asks you to review details, check them before selecting <strong>i have reviewed the details</strong>. Choose and save files using the application controls, then check its success message.</p></section></li>
                        <li><span>04</span><section><strong>Ask for help or change direction.</strong><p>Select <strong>i can’t see that control</strong> if the suggested control is missing. Select <strong>read in comprehensive manual</strong> for the full procedure. <strong>end walkthrough</strong> stops the active guide. Asking another question also ends it and answers your new question.</p></section></li>
                    </ol>
                </section>

                <section class="manual-subsection" id="coach-conversation-controls">
                    <h3>Manage the Coach Conversation</h3>
                    <p><strong>Stop answer</strong> cancels an answer that is still being prepared. <strong>New conversation</strong> starts a fresh conversation and ends the active walkthrough. Minimizing the panel only hides it; it does not cancel the answer. Conversation continuity is for the current signed-in browser tab, not a shared chat history across devices.</p>
                    <p>New conversation does not delete the administrator’s request log. Questions, responses, the requesting user, and basic page context are recorded for review. The coach does not collect the contents of page fields; information you type into the question is included. Do not put passwords or other secrets in a question.</p>
                </section>

                <section class="manual-subsection" id="coach-user-feedback">
                    <h3>Rate an Answer and Report a Missing Control</h3>
                    <p>Use <strong>helpful</strong> when an answer helps you complete or understand the task, or <strong>needs work</strong> when it is incorrect, confusing, or irrelevant. You can change your rating; the latest selection is saved. During a walkthrough, <strong>i can’t see that control</strong> records the missing-control problem with the current page and guided step.</p>
                    <p>Feedback enters an administrator review queue together with failed or slow answers. It helps identify missing manual instructions, incorrect workflow steps, and service problems. A rating does not immediately rewrite the manual or train the model. Improvements are checked against the application and tested before reuse; you do not need to write a replacement answer yourself.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Find a Topic in This Manual</h3>
                    <p>Use <strong>Search the manual</strong> at the top of this page, or press <kbd>/</kbd> to move to it. Results list specific topics with a short excerpt. Select a result, or press <kbd>Enter</kbd> for the first match, to jump to the highlighted text. Matching troubleshooting entries open automatically. Use <strong>Clear</strong>, or press <kbd>Esc</kbd> in the search field, to restore the full manual.</p>
                    <p>The fixed bar at the bottom of the window has <strong>Top</strong> and <strong>Bottom</strong> links to jump to either end of the page. In the Comprehensive User Guide PDF, use your reader’s Find command, bookmarks, and the guide’s page navigation.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Browse Longer Lists</h3>
                    <p>Use <strong>Records per page</strong>, where available, to choose 20, 50, or 100 records. Each list remembers your preferred size in this browser. Use the page numbers, <strong>Previous</strong>, or <strong>Next</strong> to move through results. Search and sorting apply to the full result list, so you do not need to search each page separately.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Read Lists and Tables</h3>
                    <p>Table headings stay together where space permits, while long owner names can wrap within their column. On narrow screens, scroll wide tables horizontally or use the page’s card layout to read the full record.</p>
                    <p>When a row or card has a linked record name, you can select the surrounding row or card to open that record. Checkboxes, action buttons, and other links still perform their own actions. Keyboard users can tab to the record link and press <kbd>Enter</kbd>.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Read the Page Footer</h3>
                    <p>The footer identifies the application version and, when available, its build date and source revision. Use that information when reporting a problem.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Common Action Icons</h3>
                    <section class="manual-icon-legend">
                        <span><i class="manual-action-icon action-view" aria-hidden="true">◉</i><strong>View</strong><small>Open details</small></span>
                        <span><i class="manual-action-icon action-edit" aria-hidden="true">✎</i><strong>Edit</strong><small>Change a record</small></span>
                        <span><i class="manual-action-icon action-start" aria-hidden="true">▶</i><strong>Start</strong><small>Begin a task</small></span>
                        <span><i class="manual-action-icon action-complete" aria-hidden="true">✓</i><strong>Complete</strong><small>Confirm and finish a task</small></span>
                        <span><i class="manual-action-icon action-archive" aria-hidden="true">□</i><strong>Archive</strong><small>Hide reversibly</small></span>
                        <span><i class="manual-action-icon action-restore" aria-hidden="true">↺</i><strong>Restore</strong><small>Return to active</small></span>
                        <span><i class="manual-action-icon action-delete" aria-hidden="true">×</i><strong>Delete</strong><small>Remove permanently</small></span>
                    </section>
                    <p class="manual-note"><strong>Archive first.</strong> Archiving is reversible and keeps history. Permanent deletion is limited to administrators, requires freshly confirmed administrator access, and cannot be undone.</p>
                    <p>In a task's related-record search or the engagement search in Mailroom, <strong>Enter</strong> runs the search without saving the task or filing the message. Choose the intended result, then use the explicit Save action. Enter on a focused button activates that button.</p>
                </section>
                <section class="manual-subsection">
                    <h3 id="manual-topic-orientation-form-sections">Move Between Form Sections</h3>
                    <p>On longer forms, look below the page title for section buttons. For example, open <strong>New Engagement</strong> and select <strong>Event Location</strong> to go straight to the address fields. Selecting a section moves focus within the same form. Use the form’s save action when your changes are ready.</p>
                    <?php renderManualExample('new-engagement-toolbar', 'New Engagement Section Shortcuts'); ?>
                </section>
            <section class="manual-subsection"><h3 id="manual-topic-orientation-collapse-sidebar-sections">Collapse Sidebar Sections</h3><p>Select a sidebar section heading to collapse or expand its links. The app remembers your choice. Expand Work to reach Reimbursements; administrators find Expense Settings under Administration. If a link seems missing, check the collapsed headings and scroll the menu. The account controls remain at the bottom.</p></section><section class="manual-subsection"><h3 id="manual-topic-orientation-save-and-return">Save and Return with Confidence</h3><p>Some forms keep a draft in this browser as you type. If you return before saving, use <strong>Restore Draft</strong> to bring it back or <strong>Discard Draft</strong> to start fresh. A browser draft is not a saved record, and selected files must be chosen again. On shared computers, discard drafts you no longer need.</p><p>If someone changed the record while your form was open, compare a fresh view before saving again. Follow the message on screen; do not repeatedly submit an old form. Use the page’s Back or Cancel link to return to the list or record you came from.</p></section>
</section>

            <section class="manual-chapter" id="roles" data-manual-section data-keywords="roles media reviewer editor administrator admin permissions access read only manage create edit archive restore delete elevated email correspondence">
                <header class="manual-chapter-heading">
                    <span>Chapter 02</span>
                    <h2>Roles and Access</h2>
                    <p>Everyone can read the shared operational picture. Editing and destructive actions are deliberately narrower.</p>
                </header>

                <article class="manual-current-role">
                    <span>Signed In As</span>
                    <strong><?php echo htmlspecialchars($manual_role_label, ENT_QUOTES, 'UTF-8'); ?></strong>
                    <p><?php echo htmlspecialchars($manual_access_summary, ENT_QUOTES, 'UTF-8'); ?></p>
                </article>

                <section class="manual-subsection">
                    <h3 id="manual-topic-roles-switch-account">Switch Accounts and Preview Access</h3>
                    <p>SuperAdmins can choose <strong>Administration → Switch Account</strong> in the MOED sidebar. From MessageMonkey, return to MOED first. Select the intended account before making changes.</p>
                    <p>To check permissions, hold Control and click <strong>Administration</strong>, or focus the heading and press <kbd>Control + Enter</kbd>. In <strong>Preview Access</strong>, choose a role and select <strong>Apply</strong>. Changes you make during a preview affect real records.</p>
                    <p>Choose <strong>Return to SuperAdmin</strong> to end the preview. Choosing <strong>Switch Account</strong> also ends the preview before opening the account list.</p>
                </section>

                <section class="manual-table-wrap" tabindex="0" aria-label="Role Permissions Table">
                    <table class="manual-table manual-role-table data-table">
                        <thead><tr><th>Capability</th><th>Reviewer</th><th>Editor</th><th>Administrator</th></tr></thead>
                        <tbody>
                            <tr><td>View records, Chron, work, map, and exports</td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Manage own profile, calendar links, and security</td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Create and edit inquiries, engagements, media posts, organizations, contacts, and speakers</td><td><span class="manual-no">No</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Manage tasks, Chron entries, closeouts, and engagement email</td><td><span class="manual-no">No</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Add, edit, archive, and restore email templates</td><td><span class="manual-no">No</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Archive and restore shared records</td><td><span class="manual-no">No</span></td><td><span class="manual-yes">Yes</span></td><td><span class="manual-yes">Yes</span></td></tr>
                            <tr><td>Manage users, network diagnostics, audit history, backups, and permanent deletion</td><td><span class="manual-no">No</span></td><td><span class="manual-no">No</span></td><td><span class="manual-yes">Yes</span></td></tr>
                        </tbody>
                    </table>
                </section>

                <section class="manual-card-grid manual-card-grid-three">
                    <article class="manual-card<?php echo $manual_role === 'reviewer' ? ' is-current-role' : ''; ?>">
                        <span class="manual-role-badge role-reviewer">Reviewer</span>
                        <h3>Read and Export</h3>
                        <p>Reviewers can inspect shared records, follow links between them, use search and filters, copy presentation briefs, view presentation and QR-code PDFs, review link statistics, and subscribe to the calendar.</p>
                    </article>
                    <article class="manual-card<?php echo $manual_role === 'editor' ? ' is-current-role' : ''; ?>">
                        <span class="manual-role-badge role-editor">Editor</span>
                        <h3>Coordinate and Maintain</h3>
                        <p>Editors add reviewer capabilities plus record creation, editing, archive/restore, task management, Chron maintenance, financial closeout, engagement email, and inbound email review.</p>
                    </article>
                    <article class="manual-card<?php echo $manual_role === 'admin' ? ' is-current-role' : ''; ?>">
                        <span class="manual-role-badge role-admin">Administrator</span>
                        <h3>Govern and Recover</h3>
                        <p>Administrators add user profile and lifecycle controls, remote network diagnostics, audit inspection, encrypted backups, permanent deletion, and access to deployment signals. Sensitive actions require fresh password and 2FA confirmation.</p>
                    </article>
                </section>
            </section>

            <section class="manual-chapter" id="dashboard" data-manual-section data-keywords="dashboard my tasks due today overdue filter date tiles calendar new inquiry task engagement landscape summary cards MessageMonkey inbox Mailroom upcoming engagements my work overdue needs attention readiness financial closeouts mail review due date pulsing blinking cascade orange hover reduced motion">
                <header class="manual-chapter-heading">
                    <span>Chapter 03</span>
                    <h2>Daily Dashboard</h2>
                    <p>The Dashboard answers three questions: what is coming, what is yours, and what is incomplete.</p>
                </header>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <span class="manual-kicker">Scan</span>
                        <h3>Daily Summary</h3>
                        <p>Select the date above the landscape to open <strong>Calendar</strong>. Editors and administrators can start a record here with <strong>+ New Inquiry</strong>, <strong>+ New Task</strong>, or <strong>+ New Engagement</strong>.</p>
                        <p>Select <strong>All Active Tasks</strong> for the team’s work, <strong>My Active Tasks</strong> for your assignments, or <strong>My Overdue Tasks</strong> for missed deadlines. <strong>Booking Inquiries</strong> opens the active pipeline.</p>
                        <p>Select <strong>Mail for Review</strong> to open the Needs Review list in Mailroom. The coins beside <strong>Financial Closeouts</strong> mark the number of engagements awaiting final reports. Select a nonzero count to jump to the list.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Act</span>
                        <h3>Primary Panels</h3>
                        <p>Select a MessageMonkey reply task in <strong>My Tasks</strong> to open the original message in <strong>Inbox</strong>. To edit the assignment, open <strong>Tasks</strong> and use the pencil in the Actions column.</p>
                        <p><strong>My Tasks</strong> leads with assigned tasks by urgency and due date, alongside <strong>Upcoming Engagements</strong>. Open the <strong>Booking pipeline</strong> disclosure below Needs Attention for inquiry next actions and pipeline health.</p>
                        <p>My Tasks and Inquiry Next Actions show a short due date with a second line such as <strong>1 day overdue</strong>, <strong>Due today</strong>, <strong>Due tomorrow</strong>, or <strong>Upcoming</strong> for later dates. Items more than 3 days overdue pulse red in a repeating cascade to draw your attention. For inquiries, this is based on the next-action due date.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Prepare</span>
                        <h3>Event Readiness</h3>
                        <p>Readiness flags an unconfirmed event, a missing venue address, a missing required presentation, or a missing event contact assignment. Open the event to complete the missing details.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Close</span>
                        <h3>Financial Closeouts</h3>
                        <p>Ended events remain here until actual giving, lodging, travel, and book-table receipts are finalized. The age indicator shows how many days the report has been waiting.</p>
                    </article>
                </section>
                <?php renderManualExample('dashboard', 'Dashboard Date, Work Counts, and a MessageMonkey Reply Task'); ?>
                <section class="manual-subsection">
                    <h3 id="manual-topic-dashboard-filter-tasks">Focus on Tasks Due Today</h3>
                    <p>Use the date at the top of the Dashboard as your reference. Under <strong>My Tasks</strong>, select <strong>Due Today</strong> for work due on that date or <strong>Overdue</strong> for earlier deadlines. The count shows how many displayed tasks match. Select <strong>All</strong> to restore the panel, or <strong>Open Tasks</strong> for the full list. Changing this filter leaves assignments, due dates and summary totals unchanged.</p>
                    <p>In <strong>Upcoming Engagements</strong>, scan the month and day tiles for start dates. Check the full date range beside the organization for multiday events. Open the title to review the event and any missing details.</p>
                    <?php renderManualExample('task-focus', 'My Tasks Filtered by Due Date'); ?>
                </section>
                <p class="manual-open-area"><a href="dashboard.php">Open the Dashboard <span aria-hidden="true">→</span></a></p>
            <section class="manual-subsection"><h3 id="manual-topic-dashboard-follow-dashboard-date-windows">Follow Dashboard Date Windows</h3><p>Dashboard links to inquiries and upcoming engagements carry the relevant view or date window into the destination list. Review the destination filters before interpreting its counts. On Engagements, change the start/end date filters or clear them to see a broader period.</p></section><section class="manual-subsection"><h3 id="manual-topic-dashboard-read-task-timing">Read Task Timing and Financial Follow-Up</h3><p>In <strong>My Tasks</strong>, use the due date and urgency label to decide what needs attention first. Select the task to open its linked work. In <strong>Financial Closeouts</strong>, <strong>since event</strong> tells you how long ago the event ended. It is different from a task’s due date. Open the event’s closeout to review what remains.</p></section>
</section>

            <section class="manual-chapter" id="booking-pipeline" data-manual-section data-keywords="inquiry booking pipeline new contacted qualified awaiting details proposal sent booked declined next action owner priority source inbound email conversion schedule conflicts tasks chron reopen">
                <header class="manual-chapter-heading">
                    <span>Chapter 04</span>
                    <h2>Inquiry and Booking Pipeline</h2>
                    <p>Use an Inquiry for a possible event that is not booked yet. It keeps early communication and follow-up visible without creating a partly known Engagement.</p>
                </header>

                <article class="manual-callout manual-callout-accent">
                    <span class="manual-callout-icon" aria-hidden="true">↗</span>
                    <div class="manual-callout-body"><h3>Inquiry First, Engagement After Booking</h3><p>The Inquiry is the source record for qualification. Converting it creates the Engagement once an organization, title, and preferred date range are known. The original Inquiry then becomes read-only and remains linked for reference.</p></div>
                </article>

                <section class="manual-subsection">
                    <h3>Work the Pipeline</h3>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Capture the request.</strong><p>Select <strong>New Inquiry</strong> in the Booking Pipeline. Add the organization and contact when known; they can remain blank during early triage.</p></section></li>
                        <li><span>02</span><section><strong>Assign the next action.</strong><p>Choose an owner and priority, then state the concrete next step and its due date. The pipeline cards and Dashboard emphasize this action.</p></section></li>
                        <li><span>03</span><section><strong>Move the stage.</strong><p>Use <strong>New → Contacted → Qualified → Awaiting Details → Proposal Sent</strong> as the normal path. Move backward when the facts warrant it. Declining requires a reason and can be reopened later.</p></section></li>
                        <li><span>04</span><section><strong>Keep the history together.</strong><p>Open the Inquiry and use the <strong>Activity</strong>, <strong>Correspondence</strong>, and <strong>Tasks</strong> tabs to keep decisions, email, and follow-up work together. Open a message from Correspondence to review delivery or retry a failed delivery while the Inquiry is active.</p></section></li>
                        <li><span>05</span><section><strong>Review the booking.</strong><p>Select <strong>Convert to Engagement</strong> when the request is ready. Check the imported engagement details, availability warnings, and which open tasks should move. Clearing every task checkbox moves none. If a next action remains, explicitly carry it forward as a task or resolve it with a reason; the original action and your decision remain in history. Warnings require acknowledgement but remain a deliberate, auditable decision.</p></section></li>
                        <li><span>06</span><section><strong>Continue in the Engagement.</strong><p>Conversion creates the Engagement, assigns the Inquiry’s primary contact as Primary Host when available, moves selected work, and adds the standard event checklist. Replies to earlier Inquiry correspondence continue into the converted Engagement.</p></section></li>
                    </ol>
                    <p>On New and Edit Inquiry, expand the Draft block to save or restore work in this browser. The <strong>*Required Field</strong> note appears below Draft and above the form fields.</p>
                </section>

                <section class="manual-card-grid manual-card-grid-three">
                    <article class="manual-card"><span class="manual-kicker">Triage</span><h3>Filter the Board</h3><p>Search request text, organizations, contacts, and locations. Use the owner and next-action filters to find your inquiries, unassigned work, overdue actions, or requests that still need a next step.</p></article>
                    <article class="manual-card"><span class="manual-kicker">Communicate</span><h3>Use the Starting Templates</h3><p>Initial response, request details, date options, and proposal follow-up templates are editable before sending. Sent messages appear in Correspondence and Chron with delivery status.</p></article>
                    <article class="manual-card"><span class="manual-kicker">Protect History</span><h3>Keep the Source Record</h3><p>Do not copy pre-booking Chron Log Entries by hand. The booked Inquiry retains its source email, stage history, Chron, correspondence, and any work not moved to the Engagement. Resolve or reassign active Inquiries before archiving their Contact or Organization.</p></article>
                </section>
                <p>The default board shows active inquiries and those booked this month. Use the <strong>Stage</strong> filter for <strong>Booked</strong>, <strong>Declined</strong>, or <strong>All Stages</strong>. In All Stages, Declined starts on a separate row. The stages wrap to fit your screen; scroll down to see the remaining rows.</p>
                <section class="manual-subsection">
                    <h3>Archive Finished Inquiries</h3>
                    <p>After declining an Inquiry or converting a booked Inquiry to an Engagement, administrators and editors can select <strong>Archive Inquiry</strong> on its card or detail page. It leaves the Booking Pipeline and its Dashboard count while all details, history, correspondence, tasks, and the Engagement link remain available.</p>
                    <p>Open <strong>Archived Inquiries</strong> from the Booking Pipeline to search, filter, export, or review retained records. Select <strong>Restore Inquiry</strong> to return one to its previous outcome. Restore a declined Inquiry before editing or reopening it. Its Engagement and follow-up tasks keep their existing state.</p>
                </section>
                <p class="manual-open-area"><a href="inquiries.php">Open the Booking Pipeline <span aria-hidden="true">→</span></a></p>
            </section>

            <section class="manual-chapter" id="engagements" data-manual-section data-keywords="media posts platform speaker statistics engagement giving response donation attribution recurring visits scans location event search quote terms lifecycle scheduled active postponed canceled completed confirmation work in progress under review confirmed caller initial task owner creator schedule presentations speaker attendance contacts primary host travel materials logistics compensation closeout PDF Speaker Notes PPT Slidedeck PowerPoint pptx download replace upload QR code copy link speaker notes website donations copy clipboard marker markdown archive restore save changes outbound correspondence send email template library add edit archive restore delete display order event fields placeholders booking confirmation travel lodging reconfirmation thank you delivery retry event brief">
                <header class="manual-chapter-heading">
                    <span>Chapter 05</span>
                    <h2>Engagements</h2>
                    <p>An engagement is the operational record for one event: the schedule, assigned people, presentations, logistics, planning state, communication history, work, and final receipts.</p>
                </header>

                <section class="manual-subsection">
                    <h3>Find and Read an Engagement</h3>
                    <section class="manual-card-grid manual-card-grid-two">
                        <article class="manual-card">
                            <h4>Search Broadly</h4>
                            <p>The Engagements search checks event titles and descriptions, organizations, contacts, caller names, active Chron text, and Chron authors. Unquoted words are alternatives; words inside one quoted group must all match. Terms shorter than three characters are ignored.</p>
                            <p class="manual-example"><span>Example</span><code>conference "travel confirmed"</code></p>
                        </article>
                        <article class="manual-card">
                            <h4>Filter Precisely</h4>
                            <p>Select a count in the landscape to filter by <strong>Scheduled</strong>, <strong>Postponed</strong>, <strong>Canceled</strong>, or <strong>Completed</strong>. Choose <strong>All</strong> under Lifecycle to see every status. Use <strong>Active</strong> and <strong>Archived</strong> separately to control which records appear.</p>
                        </article>
                    </section>
                    <p>The table shows event dates, lifecycle, confirmation, and whether financial closeout is open, closed, or not applicable. Select the title or View icon for the full record.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Create or Edit an Engagement</h3>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Open the form, then choose Organization.</strong><p>Editors and administrators: open Engagements and select + New Engagement. Choose the active Organization inside the New Engagement form; Organization Details does not provide a new-event action. If needed, create the organization first, then return to this form. To change an existing event, open its details and select Edit Engagement instead.</p></section></li>
                        <li><span>02</span><section><strong>Name and schedule the event.</strong><p>Enter a required event title and an optional description in Event Details. Set the start date, end date, and event type in the toolbar. Use Other when the preset types do not fit.</p></section></li>
                        <li><span>03</span><section><strong>Assign event contacts.</strong><p>Select multiple existing contacts and give each any applicable event roles: Primary host, On-site contact, Billing, Travel, or Materials. Search the directory to add another person, or use Add new contact repeatedly. New contacts and organization affiliations are saved with the event.</p></section></li>
                        <li><span>04</span><section><strong>Add presentations.</strong><p>Choose a saved speaker from the dropdown; add missing speakers in <a href="speakers.php">Relationships → Speakers</a>. Presentation details can be filled in later. Dates must fall within the event range, and duration is entered in minutes. Record actual attendance afterward, including zero when applicable. To choose Confirmed, add a presentation or select <strong>No Presentation Required</strong>. Selecting the checkbox collapses the presentation fields and clears the presentation warning on the dashboard and in the Daily Digest.</p></section></li>
                        <li><span>05</span><section><strong>Capture logistics.</strong><p>Record book-table and brochure permissions, travel coverage, planned compensation, travel and lodging estimates, and lodging type. Under Event Location, select <strong>Use Organization Address</strong> to copy the selected organization’s saved physical address. If there is already a venue location, confirm <strong>Replace Event Location</strong> before the fields change. You can still edit the copied address before saving.</p></section></li>
                        <li><span>06</span><section><strong>Set planning states and ownership.</strong><p>Choose lifecycle and confirmation, then select the Caller when that person should own the initial standard checklist. If no Caller is selected, the checklist belongs to the user creating the engagement. Add an initial Chron entry when there is context worth preserving.</p></section></li>
                    </ol>
                    <p>The engagement toolbar keeps the schedule, event type, lifecycle, confirmation, and form actions together. Use <strong>Create Engagement</strong> on a new record or <strong>Save Changes</strong> when editing. Save Changes saves the entire form, including presentation details and pending file changes. Expand the Draft block above <strong>*Required Field</strong> to save or restore a browser draft. Restored fields are highlighted so you can review them before saving the record.</p>
                    <?php if ($manual_can_manage): ?><p class="manual-open-area"><a href="index.php">Create a New Engagement <span aria-hidden="true">→</span></a></p><?php endif; ?>
                </section>

                <section class="manual-split">
                    <article class="manual-definition-panel">
                        <span class="manual-kicker">Operational State</span>
                        <h3>Lifecycle</h3>
                        <dl>
                            <div><dt>Scheduled</dt><dd>The event is on the calendar, including tentative plans.</dd></div>
                            <div><dt>Postponed</dt><dd>The original is paused and may link to its replacement.</dd></div>
                            <div><dt>Canceled</dt><dd>A reason is required. Pending event tasks are canceled and all associated tasks are archived; completed work retains its completion history.</dd></div>
                            <div><dt>Completed</dt><dd>The event has finished. Finalizing its financial report also sets this state.</dd></div>
                        </dl>
                    </article>
                    <article class="manual-definition-panel">
                        <span class="manual-kicker">Planning Confidence</span>
                        <h3>Confirmation</h3>
                        <dl>
                            <div><dt>Work in Progress</dt><dd>Details are still being assembled.</dd></div>
                            <div><dt>Under Review</dt><dd>The plan is ready for checking or decision.</dd></div>
                            <div><dt>Confirmed</dt><dd>The commitment is agreed. For a scheduled event, add a presentation or select No presentation required.</dd></div>
                        </dl>
                    </article>
                </section>
                <p class="manual-note"><strong>Lifecycle and confirmation are independent.</strong> A postponed event can retain its former confirmation state, while a completed event may reflect the confirmation state it reached during planning.</p>
                <p>The Engagements list opens with <strong>Active</strong> visibility and <strong>Scheduled</strong> lifecycle. Use the column headings to sort and <strong>Lifecycle</strong> to select All, Scheduled, Postponed, Canceled, or Completed. The separate <strong>Active</strong>/<strong>Archived</strong> tabs control record visibility. To broaden a search, check both visibility views, select All under Lifecycle, clear the search, and use Reset Dates. Records Per Page is remembered for your account.</p>

                <section class="manual-subsection">
                    <h3 id="manual-topic-engagements-cancel-an-engagement">Cancel an Engagement</h3>
                    <p>Editors and administrators can select the red lightning-bolt <strong>Cancel Engagement</strong> action in the Engagements list. Check the event name, enter a cancellation reason, and type <code>CANCEL</code> exactly before selecting <strong>Cancel Engagement</strong>. Select <strong>Keep Engagement</strong> or press <kbd>Esc</kbd> to leave it unchanged.</p>
                    <p>Cancellation changes the lifecycle to <strong>Canceled</strong> and archives every associated task, including completed and pending work. Pending tasks become canceled; completed tasks keep their completion history. The engagement itself remains in the Active visibility view. Archived engagements, engagements already canceled, and events with a finalized financial report do not offer this action.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Presentation Files, QR Codes, and History</h3>
                    <p>Files belong to an individual presentation. From an event’s detail page, select the <strong>Presentations</strong> tab, then <strong>Edit Presentations</strong>. Find the intended presentation and its speaker before choosing a file. A PowerPoint is not attached directly to an organization or to the engagement as a whole.</p>
                    <section class="manual-card-grid manual-card-grid-two">
                        <article class="manual-card">
                            <h4>PDF Speaker Notes</h4>
                            <p>Attach one PDF up to 100 MB to each presentation with <strong>Choose PDF</strong>, or drag one file onto <strong>Drop PDF here</strong>. Select <strong>Save Changes</strong> to upload it. Select <strong>View PDF Speaker Notes</strong> on the event detail page to open it in a new tab. Use <strong>Replace PDF</strong> or <strong>Remove current PDF</strong> on the edit page and save to update it.</p>
                            <p>Use this file for notes you intend to share: anyone with its QR code can open the PDF without signing in.</p>
                        </article>
                        <article class="manual-card">
                            <h4>PPT Slidedeck</h4>
                            <p>Attach one PowerPoint .ppt or .pptx file up to 500 MB with <strong>Choose PPT</strong>, or drag one file onto <strong>Drop PowerPoint here</strong>. Select <strong>Save Changes</strong> to upload it. Use <strong>Replace PPT</strong> or <strong>Remove current PPT</strong> and save to update it. <strong>Download PPT Slidedeck</strong>, next to the notes button, downloads the file to open in PowerPoint.</p>
                            <p>When editing an engagement, Save Changes uploads PowerPoint and PDF files in small pieces, with a progress indicator. Keep the page open until saving finishes. Interrupted transfers retry automatically; if an error remains, select Save Changes to retry. PowerPoint files may be up to 500 MB; PDFs may be up to 100 MB.</p>
                            <p>Anyone with the PPT Slidedeck QR link can download the file without signing in. Replacing it keeps the same QR code and statistics. Removing it hides the code and stops downloads; uploading again restores the same link.</p>
                        </article>
                        <article class="manual-card">
                            <h4>Speaker QR Codes</h4>
                            <p>On the <strong>Presentations</strong> tab, <strong>Files and QR Codes</strong> opens automatically for each presentation. Check the speaker, date and time before sharing a code.</p>
                            <p>Saving creates separate codes for each presentation’s available speaker resources: website, bio, donations, connection, blog, books, custom links, notes, and PPT Slidedeck. Select a displayed code to copy its image. Select the <strong>Copy Link</strong> icon beneath a code’s image to copy its web address for an email, message, or document. These controls appear when viewing or editing a presentation. Download PNG or SVG images when you prefer to save a file for your slides or handouts.</p>
                            <p>File codes appear after you upload and save the corresponding PDF or PowerPoint. Replacing a file keeps its existing QR code and link, so shared slides and handouts continue to work. Removing a file hides its code; uploading it again reuses the link and its statistics.</p>
                        </article>
                    </section>
                    <p>Choose <strong>Statistics</strong> on a code to see its visits, or use the presentation’s Statistics button to review all its codes together. Scans and visits through the copied link count together. Each code records anonymous visits by minute. IP-based estimates can include a city, state or region, and country when available. Older visits may have only a country. The totals do not identify visitors or store their IP addresses.</p>
                    <p>Select <strong>Download Selected QR Codes</strong>, choose the codes to include, then select <strong>Prepare PDF</strong> to view, save, or print a single landscape sheet with those labeled codes, schedule, and venue. Use <strong>Select all</strong> to include every available code. Drag any code by its handle to reorder the list, whether checked or unchecked. Only checked codes appear in the PDF, in that order from left to right and then top to bottom. Keyboard users can focus a handle and press the Up or Down arrow key. Missing schedule details show <strong>To be confirmed</strong>. Disabled codes are labeled; file codes without an uploaded PDF or PowerPoint and previous speakers’ codes are left out. Viewing the sheet does not add visits.</p>
                    <p>Use <strong>Edit Presentations</strong> on the event’s Presentations tab to open the presentation section of Edit Engagement. Numbered headings such as <strong>Presentation 1</strong> and <strong>Presentation 2</strong> separate the entries; check the topic and speaker before changing a file. File replacement and removal remain pending until you select <strong>Save Changes</strong> in the engagement toolbar; the notice beside the PDF or PPT identifies the pending change. Choose replacement or removal, not both, then save and check the updated file details. Presentations can be archived and restored separately from the event. When restoring, update any date that falls outside the event’s current date range. Administrators can permanently delete presentations after confirming their access; their scoped statistics reset actions appear with the saved presentation’s management controls.</p>
                    <p>When postponing or canceling an event, link it to a replacement from the same organization. <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> displays both “rescheduled as” and “rescheduled from” references and prevents circular links.</p>
                </section>

                <section class="manual-subsection" id="presentation-giving">
                    <h3>Giving Response for a Presentation</h3>
                    <p>Editors and administrators can compare visits to a presentation’s Donate link with giving across the account. Visits are anonymous. A gift during the same period cannot be traced to a scan.</p>
                    <ol>
                        <li>Open the engagement, choose <strong>Presentations</strong> and find <strong>Donate</strong> under <strong>Files and QR Codes</strong>. The card shows the number of donations and net amount for the first two hours. Select <strong>Giving Response</strong>.</li>
                        <li>Check the scheduled start and time zone under <strong>Presentation Attribution</strong>. Choose an <strong>Attribution Window</strong> of 1 to 48 hours. When <strong>Apply</strong> pulses, select it to update the report. The card keeps its two-hour view.</li>
                        <li>Read <strong>Donate QR Visit Locations</strong> for estimated locations of scans and copied-link visits. New visits are counted by minute. Older hourly totals that overlap only part of the window appear as possible visits, separate from confirmed visits.</li>
                        <li>Under <strong>Account Donations</strong>, select a highlighted row to open the donor’s Giving History. Account gifts can appear even when the Donate link had no visits.</li>
                    </ol>
                    <p><strong>Hide Non-First Recurring Gifts</strong> is on by default. It keeps one-time gifts and the first recorded payment on each recurring plan, checking history before the window too. Gifts without a matching plan identifier stay visible. Turn the switch off to include later payments and recalculate donors, donations and net giving. Visit counts stay the same.</p>
                    <p>In the example, three gifts total $342.45. Including a later $50 installment brings the total to $392.45 across four gifts. Both views show 12 visits.</p>
                    <?php renderManualExample('presentation-giving', 'Compare Anonymous Visits and Account Donations'); ?>
                    <p>If the card asks for a schedule, use <strong>Edit Presentations</strong> to add a date and time. Results appear once the presentation starts. While the window is open, totals cover only activity recorded so far.</p>
                </section>

                <section class="manual-subsection" id="email-templates">
                    <h3>Manage Email Templates</h3>
                    <p>Open <a href="email_templates.php">Email Templates</a> under <strong>Work</strong> in the sidebar, or select <strong>Manage Email Templates</strong> in the engagement email composer. This library supplies engagement email in the browser and Mattermost. Inquiry emails use their own starting templates.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Add or edit a template.</strong><p>Select <strong>+ New Email Template</strong>, or open an active template by its name or Edit action. Enter the template name, subject, and plain-text message. The original Booking confirmation, Travel and lodging request, Final-detail reconfirmation, Presentation schedule, and Post-event thank-you templates can all be edited.</p></section></li>
                        <li><span>02</span><section><strong>Personalize the starting text.</strong><p>Expand <strong>Personalize with event fields</strong>. Click where the field belongs in the subject or message, then choose a field button. Event name, organization, dates, location, and speaker names are available; Presentation schedule belongs in the message only. For example, <code>Welcome to {{event_name}}</code> uses that engagement's event name when composing. The routing marker is added automatically.</p></section></li>
                        <li><span>03</span><section><strong>Choose suggestions and order.</strong><p>Select event contact roles under <strong>Recipient Suggestions</strong> or leave them clear. Choose speakers when composing. Lower <strong>Display Order</strong> numbers appear first. On wide screens, Display Order sits beside Template Name and Recipient Suggestions sits beside Subject.</p></section></li>
                        <li><span>04</span><section><strong>Save and review.</strong><p>Select <strong>Create Template</strong> or <strong>Save Changes</strong>. Choose the saved template in an engagement email to review the filled subject, message, and recipients before queuing. When you entered the library from an engagement, <strong>Return to Email</strong> takes you back to its composer.</p></section></li>
                    </ol>
                    <section class="manual-card-grid manual-card-grid-two">
                        <article class="manual-card"><h4>Archive and Restore</h4><p>Search the library by name or subject. <strong>Archive</strong> removes a template from new emails in both composers. Open <strong>Archived</strong> to view it or select <strong>Restore</strong> to make it available again. Restore an archived template before editing it.</p></article>
                        <article class="manual-card"><h4>Delete and Access</h4><p>Editors and administrators can add, edit, archive, and restore templates. Reviewers can view them. Only administrators can permanently <strong>Delete</strong> an archived template, after confirming their access. Deletion cannot be undone; sent messages, their template names, and Chron history remain available.</p></article>
                    </section>
                    <p><strong>Keep unfinished template edits.</strong> Expand Draft above <strong>*Required Field</strong>. Select <strong>Save Draft</strong> to keep changes in this browser for 30 days. Reopen the same form and select <strong>Restore Draft</strong>. If the template changed, reload and compare values before restoring selected fields. Saving the template clears the draft. <strong>Discard Draft</strong> removes it without saving.</p>
                    <p class="manual-note"><strong>Changes apply to future messages.</strong> An open composer keeps its reviewed text. If the template is archived or deleted before sending, review the text as <strong>Custom message</strong> or choose another template. <strong>Custom message</strong> is always available.</p>
                </section>

                <section class="manual-subsection" id="qr-statistics">
                    <h3>Review QR Code Activity</h3>
                    <ul class="manual-check-list">
                        <li>In the <strong>Presentations</strong> tab or on a media post, select <strong>Statistics</strong> beneath a code to see its visits. On a speaker’s profile, choose <strong>Statistics</strong> to open <strong>Speaker Statistics</strong>.</li>
                        <li>Set <strong>Source</strong> to <strong>Presentations and Media</strong>, <strong>Presentations Only</strong>, or <strong>Media Only</strong>. The speaker link on a media post starts with Media Only.</li>
                        <li>Choose a date range to focus on a recent event or a longer period. In the speaker view, use <strong>Link Type</strong> to focus on notes, donations, or <strong>Custom Links</strong>, then select <strong>Apply Filters</strong>.</li>
                        <li>Use the charts to see when and where links were opened. Hover or tap for details, or expand the data tables for exact counts. These are visits to links, not an attendance count. Opening a shared QR link records a visit. Use <strong>Copy Link</strong> to share that same link; copying an image or link does not itself add a visit.</li>
                    </ul>
                    <p>To change where an existing code leads, editors and administrators can open that code’s <strong>Statistics</strong>, edit <strong>Destination</strong>, and select <strong>Save Link</strong>. The printed code continues to work. Clear <strong>Link enabled</strong> and save to stop access through that code. For Speaker Notes or PPT Slidedeck, replace the file on the presentation instead of editing a destination.</p>
                    <p>Select <strong>Combined Presentation Statistics</strong> in the upper-right of a presentation’s pane to see total visits, activity over time, and combined referrer, browser, country, and operating system breakdowns. Date filters use the configured local time zone, and <strong>Clear Filters</strong> keeps the report scoped to that presentation. Disabled codes and previous speakers’ codes retain their historical visits. A person opening multiple codes contributes multiple visits. Use <strong>Statistics</strong> on an individual code for its own report, or <strong>Back to Presentation</strong> to return to the presentation.</p>
                    <p>Editing a speaker’s profile does not change destinations already shared with audiences. Previous speakers’ links and uploaded files remain separate when you change a presentation’s speaker.</p>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-engagements-media">Track a Media Post</h3>
                    <p>Use a separate post for each placement. For example, create one record for a YouTube video and another for the Instagram clip. Each gets a different tracking link for the same speaker resource, so you can compare the two posts.</p>
                    <ol>
                        <li>Check the speaker’s profile under <strong>Relationships → Speakers</strong>. Add any extra destinations under <strong>Custom Links</strong>.</li>
                        <li>As an Editor or administrator, open <strong>Schedule → Media</strong> and choose <strong>New Media Post</strong>. Enter a title, choose the speaker and select or type the platform. You cannot change the speaker after saving.</li>
                        <li>Enter the optional <strong>Post URL</strong> and <strong>Publication Time</strong> if known. You can add them later with <strong>Edit Post</strong>. Use the time zone beside the field.</li>
                        <li>Select <strong>Create Post and Generate Links</strong>. On the resource card, choose <strong>Copy Link</strong> for a caption or description. Click the QR image to copy it, or download PNG or SVG for a video or graphic. Publish on the platform yourself.</li>
                    </ol>
                    <?php renderManualExample('media-list', 'Compare Posts Across Platforms'); ?>
                    <p><strong>Open Post</strong> takes you to the public post. Share the tracked links from its resource cards to measure visits. Visits count immediately. Choose <strong>View Statistics</strong> for the whole post or <strong>Statistics</strong> for one destination.</p>
                    <p>Once you set a publication time, the Donate card shows account net giving for the next two hours. Editors and administrators can open <strong>Giving Response</strong> to adjust the window. A gift in that period cannot be attributed to a specific visitor.</p>
                    <a href="media.php" class="manual-inline-link">Open Media</a>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-engagements-media-archive">Find, Archive, or Restore a Media Post</h3>
                    <p>Choose <strong>Active</strong> or <strong>Archived</strong>. Search by title, public URL, or speaker. Narrow by speaker or platform and select <strong>Filter</strong>. Select a column heading to sort. Use the page controls to change pages or the number of rows shown.</p>
                    <p>Editors and administrators can choose <strong>Archive Post</strong> in the Actions column. The post leaves the active list and calendar. Its links keep working and its visits remain in Speaker Statistics. Use <strong>Restore Post</strong> under Archived to bring it back.</p>
                    <p>To permanently remove an archived post, an administrator must use <strong>Admin Unlock</strong> and confirm <strong>Delete</strong>. This removes the tracked links, QR images, and visit history. Any copies already shared will stop working.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Send and Track Event Email</h3>
                    <p>Editors and administrators can send email from an active engagement. Use <strong>Send Email</strong> near the page heading or <strong>Send Message</strong> in the Correspondence section. Every message remains easy to find there afterward.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Choose a starting template.</strong><p>Choose an active template from the shared library, or <strong>Custom message</strong> to write from scratch. Event fields are filled from this engagement. Template text is only a starting point; edit the subject and body before sending. Use <a href="#email-templates">Manage Email Templates</a> to learn how to maintain the library.</p></section></li>
                        <li><span>02</span><section><strong>Select recipients.</strong><p>Use the Primary host, On-site contact, Billing, Travel, Materials, or Speaker shortcuts, or select individual recipient cards. Speakers assigned to active presentations are optional and unchecked by default. Choose the Speaker shortcut or check a speaker card to include them. You may send to speakers alone. Changing templates keeps your speaker selection. Choose <strong>To</strong>, <strong>Cc</strong>, or <strong>Bcc</strong> in each selected card. To and Cc addresses are visible to everyone receiving the email; Bcc addresses stay hidden. Under <strong>Send yourself a copy</strong>, choose <strong>Cc Me</strong> or <strong>Bcc Me</strong> to include your account email. Only valid email addresses can receive a message. Matching addresses receive one copy; use the same recipient type for a shared address.</p></section></li>
                        <li><span>03</span><section><strong>Review the routing marker.</strong><p>The exact engagement marker is included in every template subject and is added automatically if removed. When inbound mail is enabled, replies return through the shared mailbox and the marker helps place them in the right engagement Chron.</p></section></li>
                        <li><span>04</span><section><strong>Optionally append the event brief.</strong><p>The share-safe brief includes the public event schedule, venue, description, and presentations. It deliberately excludes Chron, internal notes, compensation, giving, and financial-closeout information. Preview it before queuing.</p></section></li>
                        <li><span>05</span><section><strong>Send and check the result.</strong><p>Select <strong>Queue Email</strong>, then use the Correspondence list to see whether each recipient is waiting, sent, or failed. If a recipient remains failed, open the message and select <strong>Retry Failed Deliveries</strong>. If it says <strong>Delivery Uncertain</strong>, check with your mail provider or recipient before selecting <strong>Retry Reviewed Deliveries</strong>; the message may already have arrived.</p></section></li>
                    </ol>
                    <section class="manual-card-grid manual-card-grid-two">
                        <article class="manual-card"><h4>One Place to Check</h4><p>Open the outbound message to review what was sent, who it was sent to, and the result for each address.</p></article>
                        <article class="manual-card"><h4>Automatic Chron History</h4><p>The message is added to the Engagement, Organization, and selected Contact Chron logs. Select <strong>View Outbound Message</strong> from a Chron entry to return to its delivery record.</p></article>
                    </section>
                </section>

                <section class="manual-subsection">
                    <h3>View, Share, and Close the Event</h3>
                    <p>The event detail page shows its unique email routing marker. The built-in outbound composer inserts it automatically. When using another mail application, select the copy icon immediately beside the marker and keep it in the email subject or plain-text body when that message should route to the engagement’s Chron log.</p>
                    <p>In the <strong>Presentations</strong> tab, open <strong>Export Presentation</strong> at the bottom of a presentation card. Briefs include that presentation’s speaker, schedule, duration, and attendance, with its event and venue context.</p>
                    <section class="manual-card-grid manual-card-grid-two">
                        <article class="manual-card"><h4>Copy Text</h4><p>Copies a plain-text presentation brief for messages or notes.</p></article>
                        <article class="manual-card"><h4>Copy MD</h4><p>Copies a Markdown-formatted presentation brief for systems that support structured text.</p></article>
                        <article class="manual-card"><h4>View PDF</h4><p>Opens a branded brief for the selected presentation in your browser for viewing, saving, or printing.</p></article>
                        <article class="manual-card"><h4>Download Selected QR Codes</h4><p>Lets you choose which of that presentation’s QR codes to include, then opens a themed landscape sheet.</p></article>
                    </section>
                    <p>Editors and administrators can use <strong>Financial Closeout</strong> to save a receipt draft. Before finalizing, enter Giving Received, Lodging Received, Travel Received, and Book Table Received. Leave unknown amounts blank in a draft. Enter zero only when nothing was received. Drafts stay out of finalized financial history. The original planning estimates remain unchanged.</p>
                    <p>Leave the standard closeout task open. If you canceled it and it is due on or before the last dated presentation, reopen it first. Complete all other tasks due by that date, including canceled tasks. Confirm that the amounts are final to complete the engagement and its outstanding closeout task. Later corrections preserve the original close date and record the update.</p>
                </section>

                <article class="manual-callout manual-callout-warning">
                    <span class="manual-callout-icon" aria-hidden="true">!</span>
                    <div class="manual-callout-body"><h3>Archive and Delete Carefully</h3><p>Archive removes the engagement from current views but keeps its history available for restoration. When deletion is permitted, it removes the event and its event-specific presentations, Chron, tasks, and contact role assignments. Finalized financial history prevents permanent deletion; archive that event to retain its history. Prefer archive unless removal is explicitly required.</p></div>
                </article>
                <p class="manual-open-area"><a href="engagements.php">Open Engagements <span aria-hidden="true">→</span></a></p>
            <section class="manual-subsection"><h3 id="manual-topic-engagements-inspect-tracked-visit-details">Inspect Tracked Visit Details</h3><p>Presentation QR/resource cards show tracked visit totals. Open the event statistics and filter by Speaker, Link Type, From, and Through. Expand the detailed visits, group dates as offered, and select chart points or table rows to inspect the matching activity. Dates use the configured local time zone shown by the controls. A tracked visit is not proof that a person read a document; downloading a resource through its tracked link and directly opening an untracked file URL are different paths.</p></section><section class="manual-subsection"><h3 id="manual-topic-engagements-archive-or-delete-a-presentation">Archive or Delete a Presentation</h3><ol class="manual-steps"><li><span>01</span><section><strong>Open the right presentation.</strong><p>Open the engagement, select <strong>Presentations</strong>, then <strong>Edit Presentations</strong>. Find the numbered presentation block and check its topic and speaker.</p></section></li><li><span>02</span><section><strong>Choose the action at the bottom of that block.</strong><p><strong>Archive</strong> hides a saved presentation while keeping it available to restore. Editors and administrators can archive. <strong>Delete</strong> permanently removes that saved presentation and its associated resources and visit history; only administrators can delete. You can delete an active presentation directly; archiving first is not required.</p></section></li><li><span>03</span><section><strong>Review and confirm.</strong><p>For Delete, unlock administrator actions if prompted, then select Delete again and read the confirmation. Select <strong>Delete Permanently</strong> only after checking the presentation, or choose <strong>Archive Instead</strong> to keep a restorable record. Cancel leaves it in place. Archive and Delete are separate actions: they do not save other unsaved edits on the page.</p></section></li></ol><p>To undo an archive, use <strong>Restore Archived Presentations</strong> for this engagement. Check that the restored presentation’s date fits the event’s current dates. Permanent deletion cannot be undone. If the event requires a presentation, removing the last active presentation from a confirmed active engagement returns its confirmation to <strong>Under Review</strong>.</p><p><strong>Remove</strong> on a newly added, unsaved presentation only removes that draft block. The file-removal checkboxes remove a PDF or PowerPoint when you save; they do not delete the presentation.</p></section>
<section class="manual-subsection"><h3 id="manual-topic-engagements-review-planning-and-history">Review Planning and Retained History</h3><p>The engagement overview groups <strong>Next Action</strong>, <strong>Workflow</strong>, and <strong>Readiness</strong> so you can see the next step, event state, and missing essentials together. Use the tabs for Activity, Correspondence, Tasks, Presentations, Contacts, Logistics, and Financials. Edit Engagement groups related fields into cards; save with the persistent <strong>Save Changes</strong> bar.</p><p>Event contacts can retain the name and role they had when assigned even if their organization affiliation later changes. Historical contact details explain earlier work; they are not automatically offered as current email recipients. Final financial reports retain correction history. Enter a reason when correcting one; archive events and organizations whose finalized financial history prevents permanent deletion.</p></section>
<section class="manual-subsection"><h3 id="manual-topic-engagements-reset-qr-statistics">Reset One QR Link or All Presentation Statistics</h3><p>Administrators can use <strong>Reset Link Statistics</strong> beside a saved presentation’s individual QR link to clear only that link’s visits. <strong>Reset All Presentation Statistics</strong> at the bottom of the presentation block clears visits for all its links. Unlock administrator actions, check the named link or presentation on the review screen, and confirm the intended scope. Resetting visits keeps the presentation, files, and QR codes; cleared visit history cannot be recovered.</p></section>
</section>

            <section class="manual-chapter" id="organizations-contacts" data-manual-section data-keywords="organization contact speaker directory profile bio biography custom links resources QR statistics optional address country international flag state province Canada United States affiliation distinctives website phone fax email financial history giving photo role pastor admin other describe notes search archive dependencies move active">
                <header class="manual-chapter-heading">
                    <span>Chapter 06</span>
                    <h2>Organizations, Contacts, and Speakers</h2>
                    <p>Organizations hold relationship history, contacts identify the people involved, and speaker profiles keep presentation details and audience resources ready to reuse.</p>
                </header>

                <section class="manual-split">
                    <article class="manual-definition-panel">
                        <span class="manual-kicker">Organization</span>
                        <h3>Relationship Record</h3>
                        <p>Store the organization name, notes, affiliation, distinctives, website, phone, fax, and physical and mailing addresses. You can use one address for both or maintain them separately.</p>
                        <p>Only the organization name is required; add address and relationship details when known. A new organization can create its first contact at the same time, and can add more contacts before saving.</p>
                        <?php if ($manual_can_manage): ?><a href="add_organization.php" class="manual-inline-link">Add an Organization</a><?php endif; ?>
                    </article>
                    <article class="manual-definition-panel">
                        <span class="manual-kicker">Contact</span>
                        <h3>Person Record</h3>
                        <p>Store first and last name, optional primary organization, additional organization affiliations with their own roles or titles, email, phone, incidental notes, and an optional JPEG, PNG, or WebP photo up to 5 MB. A contact can be saved without an organization. Use Create Organization in the contact form to add a missing organization without losing the contact details or selected photo.</p>
                        <p>The organization role is Pastor, Admin, or Other. When you choose Other, enter the custom description in <strong>Describe Other Role</strong> beside the Role field. Additional organizations each have their own role or title, such as Pastor at a church and Chairman at a research center. Event-specific roles are assigned separately on each engagement.</p>
                        <?php if ($manual_can_manage): ?><a href="add_contact.php" class="manual-inline-link">Add a Contact</a><?php endif; ?>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Enter Organization Addresses</h3>
                    <ul class="manual-check-list">
                        <li>Choose the country before the region. The Country picker includes countries worldwide and defaults to <strong>United States of America</strong> for a new address.</li>
                        <li>For a United States address, the region field is labeled <strong>State</strong> and provides a dropdown of state names.</li>
                        <li>For a Canadian address, the region field is labeled <strong>Province</strong> and provides a dropdown of province and territory names.</li>
                        <li>For every other country, the field is labeled <strong>State/Province</strong> and accepts typed regional information.</li>
                        <li>The same behavior applies to both physical and mailing addresses. Select <strong>Same as Physical Address</strong> when the mailing address does not differ.</li>
                    </ul>
                </section>

                <section class="manual-subsection">
                    <h3>Lists, Details, and Financial History</h3>
                    <ul class="manual-check-list">
                        <li>Search organizations by their details or active contacts; sort by name and switch between Active and Archived.</li>
                        <li>The organization list shows location, active contacts, Last Receipts, and Lifetime Receipts. Both receipt columns combine giving, lodging, travel, and book-table amounts from finalized reports.</li>
                        <li>Last Receipts uses the latest finalized event by event date; Lifetime Receipts includes all finalized history, including archived events. Drafts do not count toward either total.</li>
                        <li>An organization detail page summarizes lifetime giving, last and average event giving, lodging, travel, and recent finalized reports.</li>
                        <li>Search contacts by person or organization, sort by last name or organization, and choose 20, 50, or 100 records per page.</li>
                        <li>A contact detail page links to all its organizations and shows that person’s Chron and open follow-up work.</li>
                    </ul>
                </section>

                <section class="manual-subsection">
                    <h3>Choose a Profile, Contact, or Speaker Photo</h3>
                    <p>Use a JPEG, PNG, or WebP image up to 5 MB. Keep the face near the center: saved portraits use a centered square crop and appear in circular frames. The application creates compact list and detail images so contact directories and profile views load faster.</p>
                    <p>Review the selected picture before saving. Choose a different source image if the crop cuts off important detail, or use the remove-picture option to return to the default portrait. Administrators can also update a user’s picture from the user editor after unlocking sensitive actions.</p>
                </section>

                <section class="manual-subsection" id="speakers">
                    <h3>Keep Speaker Profiles Ready to Use</h3>
                    <p>Open <strong>Relationships → Speakers</strong> to find a speaker by name, email, or phone. Select the <strong>Speaker</strong> column label to switch alphabetical order by last name, then open the speaker’s name or View icon for their details. Administrators and editors can use <strong>New Speaker</strong> or <strong>Edit Speaker</strong>; reviewers can view profiles and statistics.</p>
                    <ul class="manual-check-list">
                        <li>Save the speaker’s name, email address, and phone number once, then choose that speaker when adding presentations.</li>
                        <li>Use the optional <strong>Sort Name</strong> field for compound surnames or a different alphabetical placement, such as <strong>García Márquez, Gabriel</strong>. This does not change the displayed name.</li>
                        <li>Add a biography and an optional photo to make the profile useful and recognizable. Photos can be JPEG, PNG, or WebP, up to 5 MB.</li>
                        <li>Add the speaker’s website and other audience links. The written <strong>Bio</strong> is for the profile; <strong>Bio URL</strong> is the web page opened by the biography QR code.</li>
                        <li>For videos, social pages, or other resources, use <strong>Speakers → Edit Speaker → Custom Links</strong>. Give each link a clear name and full web address; select <strong>Add Custom Link</strong> for more, then <strong>Save speaker</strong>.</li>
                    </ul>
                    <p>Saving a new custom link adds a separate QR code to that speaker’s presentations and active media posts. Future posts and presentations get their own codes. To add missing profile destinations to an existing post, edit and save the post.</p>
                    <p>Renaming or removing a profile link keeps already-published links and their statistics intact. To change or disable a shared code, select <strong>Statistics</strong> beneath that code on its presentation or media post.</p>
                    <p>Speakers cannot be archived. Administrators can delete unused speakers individually or with the selection checkboxes. Speakers referenced by presentations, media posts, short links, notes, or slide decks remain protected.</p>
                </section>

                <article class="manual-callout manual-callout-neutral">
                    <span class="manual-callout-icon" aria-hidden="true">i</span>
                    <div class="manual-callout-body"><h3>Organization Archive Rule</h3><p>An organization cannot be archived while it still has active contacts, engagements, or inquiries. Archive those child records first, or move them to another active organization. Restoring a contact or engagement also requires its organization to be active.</p></div>
                </article>

                <section class="manual-link-row">
                    <a href="organizations.php"><strong>Organizations</strong><span>Search and Review Relationship Records →</span></a>
                    <a href="contacts.php"><strong>Contacts</strong><span>Find People and Communication History →</span></a>
                    <a href="speakers.php"><strong>Speakers</strong><span>Maintain Profiles and Audience Resources →</span></a>
                </section>
            <section class="manual-subsection"><h3 id="manual-topic-organizations-contacts-find-relationships-in-large-lists">Find Relationships in Large Lists</h3><p>Organization and related-record selectors show bounded search results. If the item is missing, type a more specific name and use the search controls rather than assuming it was deleted. Validation summaries link to fields needing attention; correct those fields and save again.</p></section><section class="manual-subsection"><h3 id="manual-topic-organizations-contacts-check-similar-records">Check Similar Records Before Creating Another</h3><p>If a new contact or organization looks similar to an existing one, review the suggested matches before saving. Open the existing record if it is the same person or organization; confirm that yours is a distinct record only when it really is. A shared name alone does not prove that two records are the same.</p><p>Administrators can review a contact or organization merge, choose the surviving record and field values, and confirm after checking the relationships that will move. The merge screen also offers <strong>Undo Merge</strong> for eligible merges for up to 90 days. Later changes to either record or its affected relationships can prevent undo. Ask an administrator to review a mistaken merge promptly.</p></section>
</section>

            <section class="manual-chapter" id="work-queue" data-manual-section data-keywords="work queue MessageMonkey inbox assign reply email urgency follow up owner assigned caller creator engagement creation due overdue today next seven days waiting unassigned completed canceled priority low normal high urgent standard checklist digest reminder assign to me start complete reopen confirmation confirm cancel check mark duplicate copy another event destination pulsing blinking cascade orange hover reduced motion">
                <header class="manual-chapter-heading">
                    <span>Chapter 07</span>
                    <h2>Work Queue</h2>
                    <p>Tasks turn relationship context into an explicit next action with an owner, timing, priority, and state. They may stay attached to an Inquiry until selected work moves during booking.</p>
                </header>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <h3>My Reminders</h3>
                        <p>The sidebar <strong>Tasks</strong> badge counts your assigned active tasks that are <strong>overdue or due today</strong>, including Waiting. It hides zero and shows <strong>99+</strong> above 99. Dashboard <strong>My Active Tasks</strong> also includes future and undated assignments.</p>
                        <p>Choose <strong>My Tasks</strong>, <strong>Everyone’s Tasks</strong>, or <strong>Unassigned Tasks</strong>. The counts in the landscape reflect that choice, your search, and any related-record filter.</p>
                    </article>
                    <article class="manual-card">
                        <h3>Queue Views</h3>
                        <p>Select a count to filter the list by <strong>All Active</strong>, <strong>Overdue</strong>, <strong>Due Today</strong>, <strong>Next <?php echo $manual_task_days; ?> Days</strong>, <strong>Waiting</strong>, or <strong>Completed or canceled</strong>. The Dashboard’s <strong>My Overdue Tasks</strong> opens <strong>Overdue</strong> for your assignments. Search matches task content, related records, and assignees.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Due Dates and Overdue Pulses</h3>
                    <p>The due date appears as a short date, such as <strong>Sep 4</strong>, with a second line showing the number of days overdue, <strong>Due today</strong>, <strong>Due tomorrow</strong>, or <strong>Upcoming</strong> for later dates. Days are counted by calendar date in the application’s time zone. Priority and workflow status appear separately.</p>
                    <p>Active tasks <strong>more than 3 days overdue</strong>—starting at 4 days overdue—have a pulsing red row background. When several items qualify, the pulse moves down the list in a repeating cascade, with each pulse overlapping the next. Tasks 1–3 days overdue keep a steady red highlight; tasks due today have a blue highlight. Completed and canceled tasks do not pulse.</p>
                    <p>The same attention cues appear in the Dashboard’s <strong>My Tasks</strong> and <strong>Inquiry Next Actions</strong> lists. An active inquiry qualifies when its <strong>next-action due date</strong> is more than 3 days overdue.</p>
                    <p>Hovering over a row, or moving keyboard focus to a control within it, shows an <strong>orange highlight</strong> over the pulse so you can clearly follow the item you are using. The pulse becomes visible again when the pointer and focus leave the row. If your device or browser prefers <strong>reduced motion</strong>, overdue items use a steady stronger red highlight instead of blinking.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Create a Useful Task</h3>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Write a concrete title.</strong><p>Use notes for supporting detail, not as a substitute for the next action.</p></section></li>
                        <li><span>02</span><section><strong>Link the right record.</strong><p>Search for an engagement, organization, or contact; choose <?php echo htmlspecialchars(applicationGeneralWorkLabel(), ENT_QUOTES, 'UTF-8'); ?> when no record applies.</p></section></li>
                        <li><span>03</span><section><strong>Name an owner and due date.</strong><p>Tasks may be unassigned or have no date, but explicit ownership keeps them out of limbo.</p></section></li>
                        <li><span>04</span><section><strong>Set priority and status.</strong><p>Choose Low, Normal, High, or Urgent and one of the workflow states below.</p></section></li>
                    </ol>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-work-queue-reply-task">Assign and Complete a MessageMonkey Reply Task</h3>
                    <p>In <strong>MessageMonkey → Inbox</strong>, open a conversation linked to a connection with an email address. You can assign a reply to an email, direct message, contact form or survey response. Restore conversations from Trash first. Assignment and forwarding require unrestricted sending access and MOED SMTP delivery.</p>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Choose the message and owner.</strong><p>Select <strong>Assign Reply Task</strong>. Check the date and preview under <strong>Message to Reply To</strong> if several sent or received messages are available. Choose one active editor or administrator in this account with a verified address.</p></section></li>
                        <li><span>02</span><section><strong>Set the priority and explain the request.</strong><p>Enter an optional <strong>Due Date</strong>. Choose Low, Normal (the default), High or Urgent under <strong>Urgency</strong>. Use <strong>Note to Assignee</strong> for instructions your team can see. Select <strong>Assign Task</strong>.</p></section></li>
                        <li><span>03</span><section><strong>Find the original message.</strong><p>MOED creates an <strong>Open</strong> task and emails the assignee the task link, deadline or <strong>No due date</strong>, urgency and any instructions. Select the task in <strong>My Tasks</strong> on the Dashboard to open that message in MessageMonkey. From the email, choose <strong>Open Task</strong>, then the task row or <strong>Open Message in MessageMonkey</strong>.</p></section></li>
                        <li><span>04</span><section><strong>Reply and complete the work.</strong><p>Choose <strong>Reply</strong>, review the recipient and select <strong>Send Reply</strong>. Check delivery in Inbox. Mark the conversation done when appropriate and complete the task separately in MOED.</p></section></li>
                    </ol>
                    <?php renderManualExample('reply-task', 'Open the Original Message from a Reply Task'); ?>
                </section>

                <section class="manual-subsection">
                    <h3>Edit a Reply Task or Its Internal Note</h3>
                    <p>Select the pencil in <strong>Actions</strong>. The link under <strong>Original Message</strong> stays fixed. Editing <strong>Notes</strong> changes the task instructions only. If you see <strong>Original Message Unavailable</strong>, ask the person who assigned the task for context.</p>
                    <p>Inbox records the assignee and instructions in a team-only note. If you cannot see it, turn off <strong>Hide Internal Notes</strong>. Turn on <strong>Hide Emails</strong> to focus on the team discussion. The badges count notes and emails across all pages of this conversation.</p>
                    <p>Choose <strong>Reply to Note</strong> to discuss the assignment or <strong>Add an Internal Note</strong> in the toolbar to start a separate discussion. The dated <strong>Re Internal Note on</strong> link opens the original note. Only the author or an administrator can edit or delete a note. The task, email and replies stay intact.</p>
                    <p><strong>View Connection</strong> opens the profile in a new tab. Return to the Inbox tab to continue with your filters and unsent text intact.</p>
                    <p>To share a copy without creating a task, use <strong>Forward Email</strong>. Only the recipients see your <strong>Note to Recipients</strong>.</p>
                    <?php renderManualExample('reply-task-edit', 'Original Message Link and Editable Task Notes'); ?>
                </section>

                <section class="manual-subsection">
                    <h3 id="manual-topic-work-queue-financial-closeout">Finish the Financial Closeout Task</h3>
                    <p>For <strong>Complete the event financial closeout</strong>, choose <strong>View Financial Closeout</strong> in the Work Queue or on the engagement’s Tasks tab. If you are editing the task, follow the <strong>Financial Closeout</strong> link under <strong>Status</strong>. The task stays linked to its event.</p>
                    <p>Saving a draft keeps the task open. Finalizing the report completes it automatically. Until then, the editor omits <strong>Completed</strong> for an open closeout task and a bulk <strong>Complete</strong> update skips it. If an older task already says Completed, check the engagement for a final report.</p>
                    <?php renderManualExample('task-closeout', 'Financial Closeout Link Under Task Status'); ?>
                </section>
                <section class="manual-subsection">
                    <h3>Fast Actions and Record-Level Work</h3>
                    <p>The green check-mark icon opens <strong>Complete Task?</strong> and asks, “Are you sure you want to mark this task complete?” Select <strong>Complete Task</strong> to save the change, or <strong>Cancel</strong> or <kbd>Esc</kbd> to leave the task unchanged. This confirmation applies in the Work Queue and in record-level Follow-Up Work.</p>
                    <p>From the queue, editors and administrators can assign an unowned task to themselves, start, complete, reopen, edit, or—administrators only—delete it. Engagement, organization, and contact detail pages show their open tasks in <strong>Follow-Up Work</strong>, where you can add a task or open a filtered queue.</p>
                    <p>Administrators can also select the trash icon beside a task in <strong>Follow-Up Work</strong>, including on an engagement’s <strong>Tasks</strong> tab. If admin actions are locked, complete the unlock workflow first, then select the trash icon again. Confirm <strong>Delete Task</strong> to permanently remove the task and return to the record. Deletion cannot be undone.</p>
                    <p>Editors and administrators can select the <strong>Archive task</strong> box icon beside a task in Follow-Up Work or the Work Queue. Archiving removes it from active work, reminders, calendars, and digests while keeping its details and status. Use <strong>View Archived Tasks</strong> on the record or <strong>Archived</strong> in the Work Queue, then select <strong>Restore task</strong> to bring it back. Archived checklist tasks are retained when you add missing checklist tasks.</p>
                    <p>Archiving an engagement or inquiry also hides its tasks from active work and reminders. Restoring the record brings back its <strong>Open</strong>, <strong>In Progress</strong>, and <strong>Waiting</strong> tasks. Completed, canceled, and individually archived tasks stay out of active work; all task details and statuses are preserved.</p>
                </section>

                <section class="manual-table-wrap" tabindex="0" aria-label="Task Status Reference">
                    <table class="manual-table data-table">
                        <thead><tr><th>Status</th><th>Use It When</th><th>What Happens Next</th></tr></thead>
                        <tbody>
                            <tr><td><span class="manual-status-pill status-open">Open</span></td><td>The task is known but not started.</td><td>Start it, complete it, or edit the owner/timing.</td></tr>
                            <tr><td><span class="manual-status-pill status-progress">In Progress</span></td><td>Someone is actively working it.</td><td>Complete it or move it to Waiting if blocked.</td></tr>
                            <tr><td><span class="manual-status-pill status-waiting">Waiting</span></td><td>Progress depends on a person, organization, or decision.</td><td>The “Waiting on” description becomes required.</td></tr>
                            <tr><td><span class="manual-status-pill status-completed">Completed</span></td><td>The action is finished.</td><td>It moves to Completed and can be reopened.</td></tr>
                            <tr><td><span class="manual-status-pill status-canceled">Canceled</span></td><td>The action is no longer needed.</td><td>It leaves active views and can be reopened.</td></tr>
                        </tbody>
                    </table>
                </section>

                <section class="manual-subsection">
                    <h3>Duplicate a Task to Another Event</h3>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Open the task for editing.</strong><p>Select <strong>Duplicate to Another Event</strong> at the bottom of the Edit Task page.</p></section></li>
                        <li><span>02</span><section><strong>Choose the destination event.</strong><p>In <strong>Search events</strong>, type at least three characters and choose a different event from the results.</p></section></li>
                        <li><span>03</span><section><strong>Review the copied work.</strong><p>Adjust the copied title, notes, assignee, due date, and priority. The duplicate starts <strong>Open</strong> with “Waiting on” cleared.</p></section></li>
                        <li><span>04</span><section><strong>Create the duplicate.</strong><p>Select <strong>Duplicate task</strong>. The new task is added to the destination event; the original is unchanged.</p></section></li>
                    </ol>
                </section>



                <section class="manual-subsection">
                    <h3>Standard Event Tasks</h3>
                    <p>Standard tasks are reusable definitions copied when a new active engagement is first saved. When adding or editing a standard task, enter the title and notes under <strong>Task</strong>. Set priority, display order, and the due-date rule under <strong>Scheduling</strong>. These panes sit side by side on wide screens and stack on smaller screens.</p>
                    <p>Saving or restoring a presentation completes the event’s <strong>Populate event record with one or more presentations</strong> task. When one active presentation has a saved topic, date, and time, MOED also completes <strong>Confirm presentation topics, dates, and times</strong>. Finalizing the financial report completes <strong>Complete the event financial closeout</strong>. A receipt draft leaves that task open.</p>
                    <p>Administrators can select <strong>Also add this task to all scheduled, open engagements</strong> when creating a definition, or <strong>Add to Scheduled, Open Engagements</strong> afterward. This generates its checklist item for existing unarchived engagements with a Scheduled lifecycle and open financial closeout. Each copy follows the definition’s due-date rule and goes to the active Caller, or to the administrator if none is active. Existing copies, including completed and canceled tasks, are not duplicated.</p>
                    <p>Initial standard tasks go to the selected <strong>Caller</strong>, or to the event creator when no Caller is selected. Changing the Caller later does not reassign these tasks; each remains independently editable.</p>
                    <p>Changing an engagement’s dates reschedules its active generated tasks from the standard schedule. A task whose due date was manually overridden keeps that date. Editing a standard definition does not rewrite an existing task’s title, notes, priority, or current due date.</p>
                    <p>Editors and administrators manage definitions in <strong>Standard Event Tasks</strong>. <strong>Add Missing Checklist Tasks</strong> creates absent standard items on an active engagement and assigns them to the acting user. The built-in financial closeout reminder is due one week after event end and cannot be edited, archived, or deleted.</p>
                    <p>Sending a booking, reconfirmation, or thank-you message from an engagement does not complete its related checklist task automatically. Check the Correspondence result, then complete the task when the follow-up itself is finished.</p>
                    <?php if ($manual_can_manage): ?><p><a href="standard_tasks.php" class="manual-inline-link">Manage Standard Event Tasks</a></p><?php endif; ?>
                </section>
                <p class="manual-open-area"><a href="tasks.php">Open the Work Queue <span aria-hidden="true">→</span></a></p>
            <section class="manual-subsection"><h3 id="manual-topic-work-queue-filters-and-bulk-updates">Filter Work and Update Several Tasks</h3><p>Choose <strong>My Tasks</strong>, <strong>Everyone’s Tasks</strong>, or <strong>Unassigned Tasks</strong>, then use the summary cards, search, and Active/Archived tabs to focus the Work Queue. If a task is missing, check its ownership and visibility, select All Active, and clear the search. <strong>Records Per Page</strong> is remembered separately for each ownership view. Open a task to review its owner, due date, and status. <strong>Waiting</strong> work should name what or whom you are waiting for. For event work, check the related event and any scheduling rule before changing the date.</p><p>Select the title of an open engagement task to open the engagement’s <strong>Tasks</strong> tab at that task. A rounded outline pulses around the selected card and stays steady when reduced motion is enabled. For direct editing, select the pencil icon in <strong>Actions</strong>.</p><p>Editors and administrators can select eligible tasks and use <strong>Complete</strong>, <strong>Reassign</strong>, or <strong>Change Due Date</strong>. The selection toolbar is inside the table pane and stays visible while scrolling. Choose <strong>Preview Updates</strong>, review the selected titles and proposed change, then apply it. Tasks that changed or became ineligible are skipped and reported. Bulk completion does not send checklist emails. Use an individual task’s email action when correspondence is needed, and check its delivery status.</p></section>
</section>

            <section class="manual-chapter" id="chron-mail" data-manual-section data-keywords="chron log communication call email meeting history archive restore outbound correspondence send template recipient delivery pending processing retry sent failed partial event brief inbound mail mailbox mailroom marker <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> routing approve reject processed source email purge Bcc Cc sender review attachment">
                <header class="manual-chapter-heading">
                    <span>Chapter 08</span>
                    <h2>Chron and Email</h2>
                    <p>Chron is the durable communication history. Add concise Chron Log Entries directly, send tracked engagement correspondence, or route copied inbound email into the relevant records.</p>
                </header>

                <section class="manual-subsection">
                    <h3>Use the Chron Log</h3>
                    <ul class="manual-check-list">
                        <li>Use <strong>Add Chron Log Entry</strong> on an inquiry, engagement, organization, or contact to save activity without editing the full record. Contact Chron records communication with that person only; Organization Chron records organization-level history; Engagement Chron records event-specific planning.</li>
                        <li>Entries show created time and author, newest first. Edited entries also show the last update time and editor.</li>
                        <li>Editors and administrators add, edit, and archive entries from the record’s edit page. Administrators can permanently delete them.</li>
                        <li>Restore archived entries in batches from the Restore page. An archived parent record must be active before its Chron can be restored.</li>
                        <li>Email-generated entries link to their retained inbound or outbound source message while it exists.</li>
                    </ul>
                </section>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <span class="manual-kicker">Send</span>
                        <h3>Start from an Engagement</h3>
                        <p>Open an active engagement and select <strong>Send Message</strong>. Choose assigned contacts or speakers as <strong>To</strong>, <strong>Cc</strong>, or <strong>Bcc</strong> recipients, and optionally use <strong>Cc Me</strong> or <strong>Bcc Me</strong> for your account email. To and Cc addresses are visible; Bcc addresses stay hidden. Review the message, then queue it. The engagement marker and related Chron history are handled for you. Check the Correspondence section for the result.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Receive</span>
                        <h3>Route Outside Email</h3>
                        <p>When using another mail application, copy the inbound address and keep the exact engagement marker in the subject or plain-text body: <code><?php echo htmlspecialchars($manual_marker_example, ENT_QUOTES, 'UTF-8'); ?></code>. Use the copy icon beside the marker on the engagement page.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>How Inbound Email Finds Its Records</h3>
                    <p>Reading a message in your mail application does not prevent MOED from importing it. Importing leaves the original message and its read/unread state unchanged. If older mail is missing after mailbox setup or recovery, ask the deployment operator to review historical mail; marking it unread will not trigger an import.</p>
                    <p>One unique, valid signed engagement marker routes directly to that active engagement only when the sender also uniquely matches an active record. Unknown senders and unsigned legacy markers require review. When participant matching is uncertain, only the signed engagement receives the Chron entry.</p>
                </section>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <h3>Address Matching</h3>
                        <p><?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> matches exact email addresses for active verified users, contacts, and organizations. A unique contact participant routes to the Contact and its Organization. A direct organization address routes there. <strong>Cc</strong> and <strong>Bcc</strong> delivery both work.</p>
                    </article>
                    <article class="manual-card">
                        <h3>What Inbound Mail Retains</h3>
                        <p>The Chron entry includes normalized headers, subject, timestamps, inert plain-text body, attachment names, and a source link. Attachment contents are not stored. Duplicate delivery of the same message ID is ignored.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Review Messages in Mailroom</h3>
                    <p>Use <strong>Mailroom</strong> to file incoming email in the Chron logs of contacts, organizations, inquiries, and engagements. For audience replies, open <strong>MessageMonkey Inbox</strong> with <kbd>Command + Shift + I</kbd> on a Mac. Its manual covers automatic reply tracking, sender review and the <strong>Correspondence</strong> tab on a connection profile.</p>
                    <p>Editors and administrators see messages grouped as Needs review, Pending, Processing, Failed, Processed, or Rejected. Without a valid signed marker, every message requires review. Unknown or ambiguous senders, shared addresses, messages with no unique target, and invalid, conflicting, unknown, or archived engagement markers also require review.</p>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Inspect the source.</strong><p>Open <strong>Mailroom</strong> under Work in the sidebar. On a wide screen, the message list is on the left, the reader is in the middle, and the filing panel is on the right. Search by subject, sender, or content; use Order and the queue pages to find a message. Needs review starts oldest first. Selecting a message keeps Search messages visible at the same vertical position. Expand Message details for recipients, sent time, and attachment names, or Routing details for matching reasons. On a phone, use Back to messages to return to the list.</p></section></li>
                        <li><span>02</span><section><strong>Choose the Chron Logs.</strong><p>In the filing panel, review the reason under Review needed. Select the intended Contact, Organization, or Inquiry suggestions when available. Find an active engagement by name, ID, or email marker and choose it from the Engagement list. Check the count of selected Chron logs before saving.</p></section></li>
                        <li><span>03</span><section><strong>Choose an outcome.</strong><p><strong>Save to Chron logs</strong> saves the conversation to the selected records. <strong>Find matches again</strong> checks routing again after record corrections. Expand <strong>Other actions</strong> to <strong>Reject message</strong> while retaining the source without writing Chron. For a processed message, review <strong>Message status</strong> and <strong>Saved to Chron</strong> to confirm where it was filed.</p></section></li>
                    </ol>
                    <?php if ($manual_can_manage): ?><p class="manual-open-area"><a href="inbound_mail.php">Open Mailroom <span aria-hidden="true">→</span></a></p><?php endif; ?>
                </section>

                <article class="manual-callout manual-callout-warning">
                    <span class="manual-callout-icon" aria-hidden="true">!</span>
                    <div class="manual-callout-body"><h3>Treat Address Matching as a Routing Aid</h3><p>An exact visible From address is not independent proof of identity. Respect the mailbox provider’s spam and SPF/DKIM/DMARC signals. Leave suspicious messages for review. Administrators can expand <strong>Manage retained email</strong> below the reader and choose <strong>Purge Mail Entry</strong> after confirmation. Purge removes the retained <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> mail card and source links, but preserves Chron entries and never deletes the original IMAP message.</p></div>
                </article>
            <section class="manual-subsection"><h3 id="manual-topic-chron-mail-review-composer-cards">Review Recipients, Message, and Follow-Up</h3><p>The engagement email composer separates recipient choices, the message, and reply follow-up into cards. Choose an active template or <strong>Custom Message</strong>, then review each selected contact or speaker and its <strong>To</strong>, <strong>Cc</strong>, or <strong>Bcc</strong> setting. The copy-to-yourself choice is separate. Review the message and the optional event brief before <strong>Queue Email</strong>. Correspondence shows what was queued and its delivery result. To track a reply, select <strong>Create a Task to Review the Reply</strong> in <strong>Reply Follow-Up</strong> and check the <strong>Follow-Up Date</strong>. The task belongs to you. Receiving a reply does not complete it; review the correspondence before marking it complete.</p><p>In <strong>Mailroom</strong>, read the message and check the filing panel before saving it to Chron logs. The divider separates the reader from the filing choices; on narrow screens, use the page’s navigation to return to the message list.</p></section>
</section>

            <section class="manual-chapter" id="map-calendar" data-manual-section data-keywords="media posts publication map location geocode pins lifecycle confirmation filters dates fit visible OpenStreetMap calendar scroll weeks adjacent months retry previous next today selector Events My Tasks All Tasks Everything color due date subscription private link webcal device revoke purge presentations one hour schedule privacy">
                <header class="manual-chapter-heading">
                    <span>Chapter 09</span>
                    <h2>Map and Calendar</h2>
                    <p>Use the map for geographic planning, the graphical month calendar for events and due work, and private subscription links for an external calendar application.</p>
                </header>

                <section class="manual-card-grid manual-card-grid-three">
                    <article class="manual-card">
                        <span class="manual-kicker">Explore</span>
                        <h3>Engagement Map</h3>
                        <p>The initial view shows scheduled engagements in a bounded date window. Filter by lifecycle, confirmation, and date. Pin colors show confirmation, with lifecycle shown by the outline or symbol. Select a pin for the event, organization, dates, lifecycle, and a link to details.</p>
                        <p>Use <strong>Fit visible pins</strong> after filtering. The companion list includes On map, Needs address, Awaiting lookup, and Not located views for the current page, with Edit location links. Find missing addresses searches the selected date and lifecycle scope; Previous and Next reach additional pages. A new address may take time to resolve.</p>
                        <a href="map.php" class="manual-inline-link">Open the Map</a>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">View</span>
                        <h3>Monthly Calendar</h3>
                        <p>The Calendar page opens to the current month. On a desktop, scroll up or down inside the calendar to see consecutive weeks across month boundaries, such as late October beside early November. More weeks and their items load as you scroll; weekday headings stay visible. Use <strong>Previous</strong> or <strong>Next</strong> to show the complete month before or after the month named in the heading. <strong>Today</strong> returns to the current month from its first week.</p>
                        <p>The current day has its own rose-colored cell and <strong>Today</strong> badge, distinct from every event and task color. Your content filter stays selected while you browse. If more weeks cannot load, use <strong>Retry loading weeks</strong> or try the month controls again.</p>
                        <p>Select an event to open its details. Tasks with due dates link to task work; editors and administrators return to the same calendar view after editing.</p>
                        <a href="view_calendar.php#event-calendar" class="manual-inline-link">Open the Month View</a>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Subscribe</span>
                        <h3>Private Calendar</h3>
                        <p>Select <strong>Calendar Subscriptions</strong> in <strong>My Profile</strong> to jump to the subscriptions section on the Calendar page.</p>
                        <p>Create a separate subscription for each device or service. The secret URL is shown only once; copy it or open it directly in a calendar app. Choose Events, Presentations, My Active Work, All Active Work, and/or Birthdays (from Contacts) for each link. All Active Work includes everyone’s due-dated active tasks and disables My Active Work. Events, Presentations, and Birthdays are selected by default.</p>
                        <p>Revoke one link without affecting the others. Revoked token records can be purged. Share a subscription URL only with the intended device or calendar service: it grants access to the selected schedule, task titles, and contact birthday names. Internal Chron, travel, lodging, and compensation are excluded.</p>
                        <a href="view_calendar.php#calendar-subscriptions-title" class="manual-inline-link">Manage Calendar Links</a>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Choose What the Month Calendar Shows</h3>
                    <section class="manual-table-wrap" tabindex="0" aria-label="Calendar Display Selector Reference">
                        <table class="manual-table data-table">
                            <thead><tr><th>Selector</th><th>Calendar Content</th><th>Color Coding</th></tr></thead>
                            <tbody>
                                <tr><td><strong>Events</strong></td><td>Engagements that overlap the displayed dates.</td><td>Event color, with distinct border tones for tentative/postponed, canceled, and completed events.</td></tr>
                                <tr><td><strong>Media</strong></td><td>Active posts with a publication time in the displayed dates.</td><td>Cyan. Select a post to see its links and statistics.</td></tr>
                                <tr><td><strong>My Tasks</strong></td><td>Your active tasks that have a due date in the displayed calendar grid.</td><td>Your task accent color.</td></tr>
                                <tr><td><strong>All Tasks</strong></td><td>Every active due-dated task in the grid, including unassigned work.</td><td>Your tasks use the accent color; other or unassigned tasks use a contrasting color.</td></tr>
                                <tr><td><strong>Birthdays</strong></td><td>Annual birthday reminders from active contacts.</td><td>Birthday styling; open the contact for details.</td></tr>
                                <tr><td><strong>Everything</strong></td><td>Events, media posts, active due-dated tasks, and contact birthdays.</td><td>Each keeps its own color.</td></tr>
                            </tbody>
                        </table>
                    </section>
                    <p>On a phone, the calendar becomes a daily agenda with previous/next day controls and Today. The selected filter remains active as you move between dates. The summary counts matching items for the month.</p>
                </section>
            <section class="manual-subsection"><h3 id="manual-topic-map-calendar-understand-the-map-provider">Understand the Map Provider</h3><p>The map uses Amazon Location when it is configured for the installation; otherwise the supported OpenStreetMap-based view remains available. Attribution identifies the actual provider. Expand map credits when needed. Date, lifecycle, confirmation, and location filters still control the same engagement records. An unavailable tile service is different from an event with a missing or unresolved address.</p></section><section class="manual-subsection"><h3 id="manual-topic-map-calendar-apply-map-filters">Apply Map Filter Changes</h3><p>When you change a map filter, the highlighted <strong>Apply Filters</strong> control reminds you that the map is still showing the previous selection. Apply the change, then use <strong>Fit Visible Pins</strong> if needed. Check the missing-address or unlocated lists for records that cannot appear as pins. Clear filters before assuming an event has disappeared.</p></section>
</section>

            <section class="manual-chapter" id="reimbursements" data-manual-section data-keywords="reimbursements expense receipt clipboard camera draft submit bookkeeper delivery retry correction ZIP report chart of accounts COA reviewer Bcc">
<header class="manual-chapter-heading"><span>Chapter 10</span><h2>Reimbursements</h2><p>Record expenses, review receipts, and submit a complete package to the bookkeeper.</p></header>
<section class="manual-card-grid manual-card-grid-three manual-reimbursement-pipeline" aria-label="Reimbursement Workflow">
<article class="manual-card"><div class="manual-pipeline-step"><span class="manual-card-number">1</span><svg aria-hidden="true" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M7 3h8l4 4v14H5V3zM15 3v5h4M8 12h8M8 16h5"/></svg></div><h3>Record Expenses</h3><p>Enter the date, merchant, amount, and account. Upload, paste, or photograph the receipts, then save.</p><a class="manual-inline-link" href="#manual-topic-reimbursements-add-an-expense-and-receipts">Add an Expense and Receipts</a></article>
<article class="manual-card"><div class="manual-pipeline-step"><span class="manual-card-number">2</span><svg aria-hidden="true" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="m7 9 2 2 4-4m-6 9 2 2 4-4M15 9h2M15 16h2"/></svg></div><h3>Build a Draft</h3><p>Select your available expenses, set the request dates, and check the totals and receipt filenames.</p><a class="manual-inline-link" href="#manual-topic-reimbursements-create-and-edit-a-draft-request">Create and Edit a Draft Request</a></article>
<article class="manual-card"><div class="manual-pipeline-step"><span class="manual-card-number">3</span><svg aria-hidden="true" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="m21 3-7 18-4-7-7-4zM10 14 21 3"/></svg></div><h3>Review and Submit</h3><p>Check the recipients, email, and ZIP package. Confirm when ready, then follow the delivery history.</p><a class="manual-inline-link" href="#manual-topic-reimbursements-review-and-submit-a-reimbursement">Review and Submit a Reimbursement</a></article>
</section>
<article class="manual-callout manual-callout-accent"><div class="manual-callout-body"><h3>After Submission</h3><p>The request, expenses, and receipts are locked. <strong>Submitted is not a payment status.</strong> Check Email Delivery for email progress and coordinate corrections with the bookkeeper. Archive keeps the original package and history.</p><a class="manual-inline-link" href="#manual-topic-reimbursements-track-delivery-and-handle-corrections">Delivery and Corrections</a></div></article>

<section class="manual-subsection"><h3 id="manual-topic-reimbursements-reimbursements-at-a-glance">Reimbursements at a Glance</h3><p>Use <strong>Reimbursements</strong> in the sidebar to record your own expenses, attach receipts, and send a reviewed request to the bookkeeper. Start with <strong>+ Add Expense</strong>; select available expenses to create a draft; open <strong>Requests</strong> to review and submit it. Payment tracking stays in the bookkeeper's system.</p><p>Editors and administrators can create and edit their own expenses and drafts. Reviewers have read-only access to their own records. Administrators can view other owners and manage shared settings, but viewing another owner does not permit changing or submitting that person's expenses. Submitted expenses stay locked.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-add-an-expense-and-receipts">Add an Expense and Receipts</h3><ol><li>Open <strong>Reimbursements → + Add Expense</strong>. Enter <strong>Expense Date</strong>, <strong>Merchant or Payee</strong>, <strong>Amount (USD)</strong>, and <strong>Account</strong>. Add a useful <strong>Description or Purpose</strong>.</li><li>Use <strong>Upload Receipt</strong>, drop files into the receipt area, select <strong>Paste Image</strong>, or use <strong>Take a Receipt Photo</strong> where available. If clipboard permission is denied, focus the paste area and use your normal paste shortcut.</li><li>Check the selected filenames, count, and size. Remove a staged file if it is wrong. Select <strong>Save Expense</strong> to store the expense and selected files. Selecting a file alone does not upload it.</li></ol><p>JPEG, PNG, WebP, and PDF are supported. An expense may have up to 20 receipts and 15 MB of receipt files in total. If a save fails, check the message; files may need to be selected again. A duplicate warning is advisory. If another tab changed the expense, reload and reconcile your changes before saving again.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-find-and-select-expenses">Find and Select Expenses</h3><p>Use <strong>Search Expenses</strong>, date filters, Active/Archived views, and sort controls to narrow the list. Administrators default to their own <strong>Expense Owner</strong> and can deliberately choose another owner or All Users. Open a row to view its expense; icons expose permitted View, Edit, Archive/Restore, and Delete actions.</p><p>Only your available active expenses can be included in a new draft. Draft and submitted entries are already assigned; submitted rows are light green. Use <strong>Select All Available</strong> to select eligible expenses across all pages of the current filters, or select individual checkboxes. Review the selected count, total, and missing-receipt count, and use <strong>Clear Selection</strong> above or below the list to start over. Selection can span pages in the same browser tab; changing filters clears it.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-create-and-edit-a-draft-request">Create and Edit a Draft Request</h3><ol><li>Select available expenses. Expand <strong>Dates for New Request</strong> if the proposed request dates need changing; these dates are separate from browsing filters.</li><li>Select <strong>Create Draft Request from Selected Expenses</strong>. It is disabled until an eligible expense is selected.</li><li>Open the draft and select <strong>Edit Draft</strong>. Use <strong>Request Date Range → Update Dates</strong>, <strong>Add an Expense in This Date Range → Add Expense</strong>, or <strong>Remove</strong> beside an included expense. The date range must cover all included expenses.</li><li>Check <strong>Download Report PDF</strong> or <strong>Download Package ZIP</strong>, then select <strong>Review and Submit</strong>.</li></ol><p>Removing an expense or deleting an eligible draft request keeps the expense and its receipts. Deleting an expense is a separate administrator action. Saving, editing, or downloading a draft does not send it.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-review-and-submit-a-reimbursement">Review and Submit a Reimbursement</h3><ol><li>From the Requests list, use the <strong>Submit</strong> icon beside your eligible draft reference, or open it and select <strong>Review and Submit</strong>.</li><li>Review <strong>Email Details</strong>, <strong>Email Preview</strong>, <strong>Submission Readiness</strong>, and <strong>Package Contents</strong>. The bookkeeper is To; the owner, personal reviewer, and settings Cc address receive Cc copies. The settings Bcc address receives a hidden copy.</li><li>Check the amounts and exact receipt filenames. The ZIP contains the expense report PDF, an expense CSV, and receipts. If large photos exceed a size limit, choose <strong>Reduce Photo Sizes</strong>, then download the package and confirm readability. Original uploads are preserved. Missing receipts are flagged; pending or rejected required security checks block submission.</li><li>Select <strong>I Have Reviewed the Recipients, Email, and Package</strong>, then <strong>Submit Reimbursement Request</strong>. If details changed after preview, review the refreshed content before trying again.</li></ol><p>Submission changes the request to Submitted and locks its expenses and receipts. Email delivery runs separately. Submitted does not mean paid, and <strong>Accepted by SMTP</strong> does not prove that the recipient read the email.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-track-delivery-and-handle-corrections">Track Delivery and Handle Corrections</h3><p>Open a submitted request to inspect <strong>Email Delivery</strong> and <strong>Request History</strong>. Known failures offer <strong>Retry Failed Delivery</strong>; accepted, uncertain, or cancelled copies may offer <strong>Send Another Copy</strong>. Read the history, check with the recipient/provider, enter a reason, and confirm before sending again. An uncertain copy may already have arrived.</p><p>To correct a submitted request, the request owner or an administrator can select <strong>Void Request</strong>, provide a reason, and confirm. Restore an archived request to Active first. Everyone on the original email distribution, including the owner, receives the reason. The expenses become available for correction and a future request. The original request and package are available in a read-only VOID record. The owner or an administrator can archive or delete it. Deleting the record keeps the expenses, receipts, and any replacement requests. Voiding cannot recall emails already sent.</p><p>Recovery uses the original approved message and package for up to 365 days; older messages may lack a recoverable snapshot. Use the original package and contact the bookkeeper if recovery is unavailable.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-download-reports-and-match-receipts">Download Reports and Match Receipts</h3><p><strong>Download Submitted Package</strong> returns the original ZIP that was sent. The submitted PDF download comes from that same package. Later profile, account, settings, or template changes do not rewrite the original. Older records without a saved original package show an explanation rather than silently generating a substitute.</p><p>The report includes account subtotals, Total Amount Due, and Expense Detail. Each detail entry names its matching receipt files, including the expense number and amount. The <strong>Receipt Files</strong> index matches the ZIP's receipts/ folder. When you choose <strong>Reduce Photo Sizes</strong> during email review, smaller photo copies appear in the ZIP and report; the uploaded originals remain available on the expenses.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-manage-the-chart-of-accounts">Manage the Chart of Accounts</h3><p>Editors and administrators open <strong>Chart of Accounts</strong> from Reimbursements or Requests. Search by COA number or description; choose <strong>Active</strong>, <strong>In Use</strong>, or <strong>Archived</strong>; sort by <strong>COA Number</strong>, <strong>Description</strong>, or <strong>Expenses</strong> in either direction. Use <strong>Add Account</strong>, Edit, Archive, or Restore as appropriate.</p><p>COA numbers must be unique even among archived accounts. Administrators may delete unused accounts; accounts linked to expenses must be archived instead. An expense may keep its previously assigned archived account, but new assignments must use an active account.</p></section><section class="manual-subsection"><h3 id="manual-topic-reimbursements-set-reimbursement-recipients">Set Reimbursement Recipients</h3><section class="manual-card-grid manual-card-grid-three" aria-label="Reimbursement Email Recipients">
<article class="manual-card"><h4>To: Bookkeeper</h4><p>The bookkeeper email configured through Expense Settings receives the request for processing. Both the request and a later void notice show the daylight scene. Match the <strong>Request ID</strong> and check for <strong>VOIDED</strong> before processing a payment.</p></article>
<article class="manual-card"><h4>Cc: Visible Copies</h4><p>The submitting user, personal reviewer, and setup Cc address receive copies, when configured.</p></article>
<article class="manual-card"><h4>Bcc: Hidden Copy</h4><p>The setup Bcc address receives a hidden copy and is excluded from recipient-visible report content.</p></article>
</section><p>Administrators open <strong>Expense Settings</strong> in the sidebar to reach Reimbursement Setup. The Account Name comes from <strong>Account Settings</strong>. Set the bookkeeper first/last name, bookkeeper email and phone, <strong>Cc Email Address</strong>, and <strong>Bcc Email Address</strong>; save with administrator actions unlocked. The Bcc address is not printed in recipient-visible reports or email bodies.</p><p>Each user can open <strong>My Profile → Personal Details</strong>, set <strong>Reimbursement Reviewer Email</strong>, and save the profile. This person receives a Cc copy when that user submits. Verify the actual recipients on every submission preview. Settings changes affect new submissions, not previously approved messages.</p></section>
<section class="manual-subsection"><h3 id="manual-topic-reimbursements-review-and-download-a-request">Review the Request and Its Downloads</h3><p>Follow the four steps at the top: <strong>Select Expenses</strong>, <strong>Review Request</strong>, <strong>Review Email</strong>, and <strong>Submit</strong>. The count and total help you check the current selection. <strong>Select All Available</strong> includes eligible expenses across pages within the browsing filters; check the selection before creating the draft. Browsing filters and the new request’s date range serve different purposes.</p><p>In the draft, add an optional <strong>Note to the Bookkeeper</strong> and save it before reviewing the email. Expense links open a read-only detail view; use <strong>Edit Expense</strong> when it is yours and still editable. A submitted request locks its expenses and receipts.</p><p>Download the report PDF or package ZIP when available; the CSV is inside the ZIP. The email carries one ZIP containing the PDF, CSV, and receipts. The CSV has one row per expense. The PDF includes receipt previews, including supported PDF receipt pages. Original files remain in the ZIP unless you choose smaller photo copies during email review. Match receipt filenames to the report’s receipt list.</p><p>On <strong>Review Reimbursement Email</strong>, verify recipients, note, amounts, and package contents. The size gauge shows usage of the 18 MB ZIP limit. The line below checks the complete encoded email against 25 MB, including message, headers, and encoding. A request allows up to 100 receipts. If large photos exceed a size limit, choose <strong>Reduce Photo Sizes</strong> to create smaller JPEG copies for the ZIP and report while preserving the original uploads in MOED. Review the new size, download the package, and check that the receipts are readable. <strong>Use Original Photos</strong> reverses this choice. PDFs stay unchanged; split the request if the reduced package is still too large. After submitting, wait for the progress message instead of clicking repeatedly. Check the request’s delivery result afterward; Submitted does not mean paid.</p></section>
</section>

<section class="manual-chapter" id="profile-security" data-manual-section data-keywords="profile picture name email verified password recovery notification digest dashboard snapshot upcoming engagement my work readiness closeout inbound mail review delivery time weekdays weekends phone security two factor 2FA authenticator QR setup key recovery codes change password disable login invitation reset theme">
                <header class="manual-chapter-heading">
                    <span>Chapter 11</span>
                    <h2>Profile and Security</h2>
                    <p>Your profile makes ownership recognizable; the security controls protect your identity and provide safe recovery paths.</p>
                </header>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <h3>Profile and Notifications</h3>
                        <p>Maintain your name, phone, optional profile picture, and notification schedule. Select the collapsed <strong>Change Recovery Email</strong> heading to reveal the verification form; the current recovery address remains active until verification succeeds. Successful verification signs out all sessions and pauses the daily digest. Resending verification preserves the profile draft and chosen photo; disabled digest schedules do not require a delivery time or day.</p>
                        <p>A verified email enables password recovery and a Dashboard-style Daily Digest of upcoming engagements, My Work, event readiness, and financial closeouts. Overdue and due-today tasks are highlighted, and editor/admin digests also include inbound mail awaiting review. The digest defaults to enabled on weekdays at 7:00 a.m.; disable it or choose a different time and set of days at any time.</p>
                        <p>To adjust delivery, open <strong>My Profile → Notifications</strong>, choose the time and days, then select <strong>Save Changes</strong>. The Daily Digest always shows the daylight scene, even if you receive it at night. Use the links in the email to open the Dashboard or an individual record.</p>
                        <a href="profile.php" class="manual-inline-link">Open My Profile</a>
                    </article>
                    <article class="manual-card">
                        <h3>Password Rules</h3>
                        <p>To change your own password, open <strong>My Profile</strong>, select <strong>Account Security</strong> in the upper right, then find <strong>Change Password</strong>. Enter <strong>Current Password</strong>, <strong>New Password</strong>, and <strong>Confirm New Password</strong>, then select <strong>Change Password</strong>. Use at least 12 characters and no more than 72 UTF-8 bytes. Other sessions are signed out. If prompted, sign in with two-factor authentication again. The <strong>Change Recovery Email</strong> form on My Profile changes the recovery address, not your password. A temporary password must be replaced before using other areas.</p>
                        <a href="two_factor_settings.php" class="manual-inline-link">Open Account Security</a>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Set Up Two-Factor Authentication</h3>
                    <p>Two-factor authentication is required for Administrators, Editors, and Reviewers. Complete setup when prompted at sign-in, then save your recovery codes.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Confirm your password.</strong><p>If replacing an existing authenticator, also enter a current code.</p></section></li>
                        <li><span>02</span><section><strong>Add the account.</strong><p>Scan the QR code in your authenticator app or enter the manual setup key.</p></section></li>
                        <li><span>03</span><section><strong>Verify enrollment.</strong><p>Enter the six-digit code generated by the app.</p></section></li>
                        <li><span>04</span><section><strong>Save recovery codes.</strong><p>Each code works once and the page will not show them again. Store them in an approved password manager or another secure location.</p></section></li>
                    </ol>
                    <p>At sign-in, enter either the current six-digit authenticator code or one unused recovery code. Generating new recovery codes invalidates all old ones. Every account type must keep 2FA enabled. If your account does not have an authenticator yet, your next successful password login will open setup before you can access the application. New invitations and accounts whose 2FA was reset follow the same setup process. Existing password-only sessions must sign in again.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Recover Access</h3>
                    <ul class="manual-check-list">
                        <li><strong>Forgotten password:</strong> choose “Forgot your password?” on sign-in and enter the verified email on the active account. The single-use link lets you set a new password and invalidates existing sessions.</li>
                        <li><strong>Lost authenticator:</strong> use one saved recovery code at the 2FA prompt, then replace the authenticator and generate a fresh set of codes.</li>
                        <li><strong>No recovery factor:</strong> contact an administrator. They can issue a temporary password or reset another user’s 2FA after elevated confirmation; they cannot reveal an old password or recovery code.</li>
                        <li><strong>New account:</strong> open the invitation link within seven days, create a private password, and complete required authenticator enrollment.</li>
                    </ul>
                </section>
            <section class="manual-subsection"><h3 id="manual-topic-profile-security-choose-a-reimbursement-reviewer">Choose a Reimbursement Reviewer</h3><p>In <strong>My Profile → Personal Details</strong>, set <strong>Reimbursement Reviewer Email</strong> and save. The address receives a Cc copy of your reimbursement submission. It is separate from your verified account/recovery email, and entering it does not create a MOED login.</p></section></section>

            <section class="manual-chapter" id="mattermost" data-manual-section data-keywords="mattermost moed plugin slash command connect link account code today tasks dashboard event search show link-event unlink-event channel engagement indicator chain card routing marker copy context menu create task save chron send email template recipient post thread preview delivery reply notification reaction receipt memo button assign start complete reopen permission reviewer editor administrator open in moed privacy">
                <header class="manual-chapter-heading">
                    <span>Chapter 12</span>
                    <h2>Mattermost</h2>
                    <p>The MOED plugin brings daily summaries, engagement context, follow-up actions, and carefully reviewed engagement email into Mattermost while MOED remains the system of record.</p>
                </header>

                <article class="manual-callout manual-callout-accent">
                    <span class="manual-callout-icon" aria-hidden="true">◇</span>
                    <div class="manual-callout-body">
                        <h3>Link Your Account First</h3>
                        <p>In MOED, open <a href="profile.php">My Profile</a> and select <strong>Mattermost</strong> next to <strong>Account Security</strong> to generate a one-time code. The code is shown once, expires after 10 minutes, and becomes invalid after use. In Mattermost, run <code>/moed connect CODE</code>. Command responses are private to you. Never paste the code into an ordinary channel message.</p>
                    </div>
                </article>

                <section class="manual-subsection">
                    <h3>Commands</h3>
                    <div class="manual-table-wrap" tabindex="0" aria-label="Mattermost Command Reference">
                        <table class="manual-table data-table">
                            <thead><tr><th>Command</th><th>What It Does</th><th>Who Can Use It</th></tr></thead>
                            <tbody>
                                <tr><td><code>/moed help</code></td><td>Shows the command reference and account-linking reminder.</td><td>Everyone</td></tr>
                                <tr><td><code>/moed status</code></td><td>Checks the plugin connection and reports which MOED account is linked.</td><td>Everyone</td></tr>
                                <tr><td><code>/moed connect CODE</code></td><td>Consumes a one-time code from the MOED Mattermost page and links your identities.</td><td>Everyone</td></tr>
                                <tr><td><code>/moed today</code></td><td>Shows a private dashboard with Overdue, Due today, Next 7 days, and Waiting counts, active assigned tasks, and a link back to MOED.</td><td>Linked users</td></tr>
                                <tr><td><code>/moed tasks</code></td><td>Shows the same task dashboard with up to 15 active tasks assigned to you. Editors and administrators also receive permitted action buttons.</td><td>Linked users</td></tr>
                                <tr><td><code>/moed event search TEXT</code></td><td>Searches active and historical non-archived engagements by event or organization name.</td><td>Linked users</td></tr>
                                <tr><td><code>/moed event show ID</code></td><td>Shows a private engagement card with dates, status, location, work counts, and an email routing marker you can copy.</td><td>Linked users</td></tr>
                                <tr><td><code>/moed link-event ID</code></td><td>Binds the current channel to an engagement, adds its routing marker to the channel name, and posts its card.</td><td>Editors and administrators with native channel-management and posting permission</td></tr>
                                <tr><td><code>/moed unlink-event</code></td><td>Removes the channel’s engagement binding and its channel-name marker.</td><td>Editors and administrators with native channel-management and posting permission</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <span class="manual-kicker">Channel Context</span>
                        <h3>Engagement Cards</h3>
                        <p>Run <code>/moed event show ID</code> for a private engagement card. Linking a channel posts the same useful engagement context for the channel. Both cards show the email routing marker with a <strong>Copy</strong> control so it can be kept in a related email subject or message. Use <strong>Open in MOED</strong> for the complete record.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Follow-Up</span>
                        <h3>Task Buttons</h3>
                        <p>Mattermost hides connection names and notes on MessageMonkey reply tasks. Open <strong>My Tasks</strong> in MOED for the instructions and original message.</p>
                        <p>Editors and administrators can assign an unowned task to themselves, start it, complete it, or reopen it. Each button checks the task version before changing MOED; if someone already changed the task, refresh with <code>/moed tasks</code>. Waiting details, reassignment to someone else, editing, cancellation, and deletion remain in MOED.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Recognize the Engagement Linked to a Channel</h3>
                    <p>On desktop and mobile, a linked channel’s sidebar label begins with a compact marker such as <code>[MOED#17]</code>, leaving more room for the channel title. The full signed routing marker remains available in engagement cards and email tools wherever it is needed for routing. The colored chain control provides the same link signal; select it, or choose <strong>MOED engagement</strong> from the channel menu, to see the engagement, open it in MOED, copy its routing marker, or begin an email. Unlinking removes the marker from the channel name.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Send Engagement Email from Mattermost</h3>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Start from the right engagement.</strong><p>In a linked channel, select the MOED chain icon and choose <strong>Send MOED email</strong>. To include a particular conversation, open that post's <strong>Message actions</strong> and choose <strong>Send via MOED email</strong>.</p></section></li>
                        <li><span>02</span><section><strong>Choose a starting point.</strong><p>Select an active template from the shared Email Templates library, or Custom message, then choose from the contacts already assigned to the engagement. To include an assigned speaker, use the engagement email composer in MOED. Each unique address receives a separate message.</p></section></li>
                        <li><span>03</span><section><strong>Decide what to include.</strong><p>Edit the subject and message. You may append the share-safe event brief and, when you started from a post, the selected post or a short thread excerpt.</p></section></li>
                        <li><span>04</span><section><strong>Review before sending.</strong><p>Check the recipients, routing marker, subject, message, and any added context on the review screen. Nothing is sent until you choose <strong>Send and add to Chron</strong>.</p></section></li>
                        <li><span>05</span><section><strong>Confirm the result.</strong><p>The form shows whether each delivery is pending, sent, or failed and links to the full delivery record in MOED. The message is also recorded in the Engagement, Organization, and selected Contact Chron logs.</p></section></li>
                        <li><span>06</span><section><strong>Watch for replies.</strong><p>When a marked reply is routed back to the engagement, the MOED bot privately notifies the Mattermost user who most recently emailed that person about the engagement. Open the notification to continue in the engagement Chron.</p></section></li>
                    </ol>
                </section>

                <section class="manual-subsection">
                    <h3>Turn a Mattermost Post into MOED Work</h3>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Link the channel.</strong><p>An editor or administrator runs <code>/moed link-event ID</code>. The link establishes which engagement receives work from that channel.</p></section></li>
                        <li><span>02</span><section><strong>Open Message actions.</strong><p>Hover over a channel post and choose <strong>Message actions</strong> using the grid/apps icon—not the three-dot menu. Then choose <strong>Add MOED task</strong>, <strong>Add to MOED Chron</strong>, or <strong>Send via MOED email</strong>.</p></section></li>
                        <li><span>03</span><section><strong>Review before saving or sending.</strong><p>Confirm the task, Chron entry, or email details in the form. Nothing changes in MOED and no email is sent until you submit the final review.</p></section></li>
                        <li><span>04</span><section><strong>Continue in MOED.</strong><p>The resulting task, Chron entry, or email delivery record appears on the linked engagement, with the selected Mattermost context when you chose to include it.</p></section></li>
                    </ol>
                </section>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <span class="manual-kicker">Add MOED Task</span>
                        <h3>Create Follow-Up Work</h3>
                        <p><strong>Add MOED task</strong> creates follow-up work on the engagement linked to the channel. MOED suggests a title and notes from the post. Review them, choose a due date and priority if needed, then save. The task appears with the engagement's other work in MOED.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Add to MOED Chron</span>
                        <h3>Preserve Context as History</h3>
                        <p><strong>Add to MOED Chron</strong> adds the post to the linked engagement's history. Review or edit the suggested entry, then choose <strong>Save to Chron</strong>. Use this for decisions, outcomes, commitments, and useful conversation context that should remain with the engagement.</p>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Send via MOED Email</span>
                        <h3>Continue the Conversation</h3>
                        <p><strong>Send via MOED email</strong> creates a reviewed message to assigned engagement contacts. You can include the selected post or a short thread excerpt, and MOED keeps the routing marker, delivery result, and Chron history together.</p>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Read the Receipt Reactions</h3>
                    <ul class="manual-check-list">
                        <li><strong>📝 Chron receipt:</strong> the MOED bot adds the <code>:memo:</code> reaction after <strong>Add to MOED Chron</strong> successfully writes the selected post to the linked engagement.</li>
                        <li><strong>✉️ Email receipt:</strong> the MOED bot adds the <code>:email:</code> reaction when a MOED email includes the selected post or thread and at least one recipient delivery succeeds.</li>
                        <li><strong>Both may appear:</strong> the reactions are independent, so one post can show both. They are visual receipts rather than counters; MOED remains the authoritative record.</li>
                        <li><strong>New actions only:</strong> reactions appear for Chron saves and email deliveries completed after this feature is deployed. Earlier Chron entries and emails are not marked retroactively.</li>
                    </ul>
                </section>

                <section class="manual-callout">
                    <span class="manual-callout-icon" aria-hidden="true">✓</span>
                    <div class="manual-callout-body">
                        <h3>Before You Save</h3>
                        <p>Task, Chron, and email actions all show what will be saved or sent. They are available in channels linked to a MOED engagement when your account has permission. Opening, reviewing, or canceling a form changes nothing.</p>
                    </div>
                </section>

                <section class="manual-subsection">
                    <h3>Permissions, Privacy, and Unlinking</h3>
                    <ul class="manual-check-list">
                        <li><strong>MOED decides access:</strong> linking does not grant a new role. Reviewers stay read only; editors and administrators receive only the task actions their MOED role permits.</li>
                        <li><strong>Private by default:</strong> personal summaries, searches, email forms, delivery results, reply alerts, errors, and action confirmations are visible only to the requesting user. <code>link-event</code> deliberately posts a channel-visible engagement card, including its routing marker and Copy control.</li>
                        <li><strong>MOED is authoritative:</strong> task, Chron, and email actions use MOED's permissions, delivery service, and records. The plugin does not connect to the MOED database or keep a second copy of engagement email.</li>
                        <li><strong>Post actions are scoped:</strong> the plugin verifies that you can read the selected post and obtains the engagement from the channel's link. MOED permits task, Chron, and email actions only for linked editors and administrators.</li>
                        <li><strong>Remove access:</strong> select <strong>Mattermost</strong> from <a href="profile.php">My Profile</a> and choose <strong>Unlink</strong>. The Mattermost account immediately loses command access until it is linked again.</li>
                    </ul>
                </section>
            </section>

            <section class="manual-chapter" id="administration" data-manual-section data-keywords="administrator users invite activation deactivate reactivate reset password reset 2FA delete audit log retention prune backup uploaded files photos documents database operations readiness migrations geocoding elevated five minutes add extend countdown profile first last name phone picture crop upload network IPv4 IPv6 traffic statistics reset rose refresh latency TTFB contact images percentile ai coach requests improvements feedback review helpful needs work delete individual coach request clear log verified guidance approve revalidation">
                <header class="manual-chapter-heading">
                    <span>Chapter 13</span>
                    <h2>Administration</h2>
                    <p>Administrator tools control identity, accountability, continuity, and deployment health. Use them deliberately and keep a second administrator available.</p>
                </header>

                <?php if (!$manual_is_admin): ?>
                    <article class="manual-callout manual-callout-neutral">
                        <span class="manual-callout-icon" aria-hidden="true">i</span>
                        <div class="manual-callout-body"><h3>Administrator Access Required</h3><p>This chapter explains how <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> is governed, but its linked controls appear only to administrators.</p></div>
                    </article>
                <?php endif; ?>

                <section class="manual-subsection" id="coach-request-review">
                    <h3>Review AI Coach Requests</h3>
                    <p>SuperAdmins can open <strong>AI Coach Requests</strong> under Administration in the sidebar when the coach is enabled. The log shows each question and originating page, the requesting user and role, the date and time, the result and response duration, and the administrator’s assessment. <strong>Completed</strong> describes processing, not a guarantee that the answer was correct.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Find a request.</strong><p>Use <strong>Search questions or corrections</strong> and the <strong>Assessment</strong> filter, then select <strong>Filter</strong>. Open the linked question to inspect its original answer, manual sources, user feedback, and page or walkthrough context.</p></section></li>
                        <li><span>02</span><section><strong>Record the assessment.</strong><p>Under <strong>Review and correction</strong>, choose an Assessment, describe what worked or needs improvement, and add <strong>Correct step-by-step guidance</strong> if you have verified it. Start from the user’s page, name the next visible control, and explain how to confirm success. Select <strong>Save review</strong>.</p></section></li>
                        <li><span>03</span><section><strong>Choose the follow-up.</strong><p>The original response is preserved. The administrator assessment is separate from the user’s helpful or needs work rating. Saving review notes alone does not replace future answers. Use <strong>Create improvement case</strong> for guidance that should be checked and reused, or <strong>Guidance improvements</strong> to inspect the wider review queue.</p></section></li>
                    </ol>
                </section>

                <section class="manual-subsection" id="coach-improvement-cycle">
                    <h3>Turn Coach Feedback into Verified Improvements</h3>
                    <p>On <strong>ai coach Improvements</strong>, the <strong>Feedback review queue</strong> collects ratings, missing-control reports, failed answers, and responses taking more than 15 seconds. Related requests are grouped for investigation; a group does not imply that every question needs the same answer. <strong>Recent development reviews</strong> records completed investigations as Fixed, Verified, or Deferred with a summary and date.</p>
                    <ol class="manual-steps">
                        <li><span>01</span><section><strong>Create a case from evidence.</strong><p>Open a request and select <strong>Create improvement case</strong>, or select <strong>New improvement</strong> on the improvements page. Remove names and private record details from the Question. Select the category, user role, page, guided step, and expected workflow that apply.</p></section></li>
                        <li><span>02</span><section><strong>Verify the correct guidance.</strong><p>Follow the real application controls and check the Comprehensive Manual. Enter <strong>Verified expected guidance</strong>. Use <strong>Find current Comprehensive Manual topic IDs</strong> to locate source topics. Add required or forbidden words or phrases where they will help detect a recurring error.</p></section></li>
                        <li><span>03</span><section><strong>Save a draft or approve.</strong><p>Keep the Status as Draft while investigating. To approve, choose Approved and confirm both that you checked the current application and manual and that the case contains no private information. Select <strong>Save improvement</strong>. Approved guidance can be reused for a matching question in the same role, page, and guided-step context.</p></section></li>
                        <li><span>04</span><section><strong>Recheck after changes.</strong><p>When the application guidance changes, an approved case can show <strong>Needs revalidation</strong>. Recheck and approve it before its answer can be reused. <strong>Export approved test cases</strong> downloads reviewed cases for development regression checks; redact private details before approval and export.</p></section></li>
                    </ol>
                    <p>The improvement process is to investigate a real request, verify the intended workflow, correct the manual or application guidance, and test the result. Development reviews are performed by the maintainer or a separately configured review automation. The queue itself does not run a development agent, publish changes, or retrain the language model.</p>
                </section>

                <section class="manual-subsection" id="coach-delete-request">
                    <h3>Delete an AI Coach Request</h3>
                    <p>SuperAdmins can select <strong>Delete</strong> beside an entry in AI Coach Requests, or <strong>Delete request</strong> on its detail page. Review the identified request, then select <strong>Delete request</strong> to confirm or <strong>Cancel</strong> to keep it.</p>
                    <p>Deletion permanently removes that question, its answer, feedback, review notes, and corrections. Linked improvement cases are kept. If the request is still being answered or has changed since confirmation, reload it before trying again. Deleting an entry does not clear the whole log, end an open conversation, or train the model.</p>
                </section>

                <section class="manual-subsection" id="coach-clear-log">
                    <h3>Clear the AI Coach Request Log</h3>
                    <p>On the request list, select the red <strong>Clear request log</strong> button and review the number of entries in the confirmation. The final <strong>Delete entries</strong> button includes that count; select it to confirm or <strong>Cancel</strong> to keep the log.</p>
                    <p>This permanently removes the requests included in the confirmation and their answers, review notes, and corrections for <strong>all users</strong>, regardless of the current search or assessment filter. Requests still being answered and newly submitted requests are kept. Improvement cases and development-review records are preserved. Clearing the log does not clear anyone’s open conversation or change the model; new requests continue to be recorded.</p>
                </section>

                <section class="manual-subsection">
                    <h3>Unlock Sensitive Actions</h3>
                    <p>Select <strong>Admin Unlock</strong> in the sidebar, on Users, or from a protected action to open the <strong>Confirm Administrator Access</strong> dialog. Enter your administrator password plus a fresh authenticator or recovery code, then select <strong>Unlock Sensitive Actions</strong>. Your current page, edits, and scroll position stay in place. Locked user controls appear after confirmation succeeds. Cancel closes the dialog without carrying out the pending action.</p>
                    <p>The <strong>Administrator actions unlocked</strong> banner shows the remaining time beside <strong>Automatically locks in</strong>. Unlock starts with five minutes in the current signed-in session; select <strong>Add 5 Minutes</strong> in the banner while it is unlocked to extend the deadline. The countdown updates to the new deadline; another administrator or browser session does not inherit it. Moving between pages preserves the current deadline. At expiry the banner disappears and the server requires a new unlock for sensitive actions. Deactivating or deleting users preserves the current deadline without restarting the countdown.</p>
                    <p>Buttons with an orange outline require Admin Unlock. The outline disappears while the session is unlocked and returns when it locks. Select <strong>Lock Admin Actions</strong> in the center of the orange banner to end the unlock immediately while staying signed in. Protected delete and sensitive-action confirmations check your current session first. When needed, unlock in the dialog before reviewing the action’s confirmation.</p>
                </section>

                <section class="manual-card-grid manual-card-grid-two">
                    <article class="manual-card">
                        <span class="manual-kicker">Identity</span>
                        <h3>Users</h3>
                        <p>Invite a username, verified-on-acceptance email, and Reviewer, Editor, or Admin role. Review account status, profile, email verification, 2FA, password-change requirement, and activity timestamps.</p>
                        <p>Each user card shows the <strong>Daily Digest</strong> delivery days and whether delivery is off or paused. Use <strong>Edit</strong> after unlocking administrator actions to review its time, time zone, and days; users can also adjust their own Notification Preferences in My Profile.</p>
                        <p>Elevated actions can resend invitations, edit profile details, username, role, and daily work digest settings, set a temporary password, reset another user’s 2FA, deactivate/activate, or delete an invited or inactive account. Deactivation revokes sessions and calendar links and unassigns tasks; activation does not restore those links or assignments.</p>
                        <?php if ($manual_is_admin): ?><a href="users.php" class="manual-inline-link">Manage Users</a><?php endif; ?>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Accountability</span>
                        <h3>Audit Log</h3>
                        <p>Inspect login, security, and database-change activity with actor, affected record, IP address, and local time. Filter by category, text, date range, and exact IP. Entries are newest first and append-only during normal use; individual records cannot be edited or deleted.</p>
                        <p>In the Retention panel, administrators choose how many days to keep and preview the exact local cutoff and affected count. Pruning requires freshly confirmed administrator access, the literal <code>PRUNE</code> phrase, and a final themed in-app confirmation. The completed operation is recorded in the log.</p>
                        <?php if ($manual_is_admin): ?><a href="audit_log.php" class="manual-inline-link">Review the Audit Log</a><?php endif; ?>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Continuity</span>
                        <h3>Encrypted Backup</h3>
                        <p>The encrypted backup includes application records and uploaded files, including PDF Speaker Notes, PPT Slidedecks, and profile, contact, and speaker photos. The backup page shows current files, retained replacements, and storage health. Ask your administrator to resolve any storage warning before relying on a new backup. <strong>Last backup created</strong> records successful archive creation; it does not confirm that a browser download finished.</p>
                        <p>Enter your administrator password, then choose and confirm a unique backup password of at least 16 characters. Select <strong>Create Encrypted Backup</strong>, enter a fresh authenticator code or unused recovery code in the confirmation dialog, and select <strong>Verify and Create Backup</strong>. Cancel closes the dialog without starting a backup and keeps your password fields intact. The verified encrypted snapshot is downloaded as a <code>.dnrbackup</code> file.</p>
                        <p>Creation continues in the background if you leave the page; return in the same signed-in browser to check progress. Once the archive is verified, select <strong>Download Backup</strong>. The download is available for 24 hours and can be retried or resumed. Check your browser’s Downloads to verify the file finished saving. If a job fails or is interrupted, resolve the reported issue and create a new backup with a fresh authenticator or recovery code.</p>
                        <p>Keep the file, its password, and the separate DNR 2FA encryption key securely backed up. None can be recovered from the others. Ask the deployment operator to restore records and uploaded files together; restoration is handled outside the web application.</p>
                        <?php if ($manual_is_admin): ?><a href="database_maintenance.php" class="manual-inline-link">Export a Backup</a><?php endif; ?>
                    </article>
                    <article class="manual-card">
                        <span class="manual-kicker">Health</span>
                        <h3>Operations</h3>
                        <p>The internal operations view summarizes task backlog, geocoding retries, inbound mail review/failures, recent authentication failures, migration readiness, and the last encrypted backup. Use it to identify operational work that needs attention before it becomes a user-facing problem.</p>
                        <p><strong>Mail Ingestion</strong> shows the latest mailbox check and import separately, plus failures and historical messages awaiting review. Ask the deployment operator to resolve a failing scan or review historical mail; use Mailroom for messages already imported that need routing.</p>
                        <p>Under <strong>Data and Recovery Health</strong>, check the report time and the result of the network storage (NAS) backup and read-back check. A recovery report older than 15 minutes is marked overdue. If the host restarts during a scheduled backup, the recovery job can retry the interrupted run. Ask the operator to investigate a missing, overdue or failed check. <strong>Last Encrypted Backup</strong> under <strong>Deployment State</strong> tracks a separate download.</p>
                        <?php if ($manual_is_admin): ?><a href="operations.php" class="manual-inline-link">Open Operations</a><?php endif; ?>
                    </article>
                </section>

                <section class="manual-subsection">
                    <h3>Edit a User’s Profile</h3>
                    <p>User cards group editing and security actions separately from account access and deletion. Amber <strong>Deactivate</strong> suspends access; red <strong>Delete user</strong> permanently removes an inactive or invited account. Active accounts and your own account remain protected from deletion.</p>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Unlock and choose the account.</strong><p>Open Users, unlock sensitive actions, and select the account’s Edit control.</p></section></li>
                        <li><span>02</span><section><strong>Review identity and contact details.</strong><p>Edit the first name, last name, country-aware phone number, username, and role. Upload, replace, or remove the profile picture; JPEG, PNG, and WebP files up to 5 MB are supported.</p></section></li>
                        <li><span>03</span><section><strong>Review the daily digest.</strong><p>Adjust notification preferences and save. A paused digest remains paused when you only change profile details. Recovery-email changes still use the account holder’s separate verification flow.</p></section></li>
                    </ol>
                    <p>The updated name and portrait appear wherever that account is shown. Profile edits retain the user’s authentication and recovery protections and are recorded in the audit history.</p>
                </section>

                <section class="manual-subsection" id="network-performance">
                    <h3>Compare Remote Network Performance</h3>
                    <p>SuperAdmins open <strong>Network</strong> in the sidebar to view <strong>Remote Network Performance</strong>. It compares measured page loads from signed-in public IPv4 and IPv6 clients. Choose a data window from 1 to 7 days, then select <strong>Apply</strong>. Select <strong>Refresh</strong> for current results; the page also refreshes every 30 seconds.</p>
                    <ul class="manual-check-list">
                        <li><strong>IPv4 and IPv6 cards:</strong> review the median page-load time, sample count, 75th percentile, median TTFB (time to first byte), and most-seen Cloudflare edge when available. Lower durations mean faster observed loads.</li>
                        <li><strong>Contact images:</strong> compare the median duration of the slowest contact image on pages that loaded at least one contact photo. The accompanying count is the number of those pages.</li>
                        <li><strong>Slowest Observed Pages:</strong> compare each page’s IPv4 and IPv6 75th-percentile load times and sample counts. On narrow screens, each page becomes a labeled card.</li>
                        <li><strong>Assessment:</strong> the banner highlights a material gap between the two families. Compare sample counts and page mix as well as timing; the samples come from ordinary traffic on different devices and connections.</li>
                    </ul>
                    <p>Local and private-address sessions are excluded. An empty card means no sample from that public address family has arrived; it does not establish whether the connection is healthy or broken. The server determines the family from the trusted client connection. Measurements store page names and timings without client IP addresses or user identities. Samples older than 30 days expire automatically; the dashboard shows the newest 24 hours.</p>
                    <?php if (isSuperAdmin()): ?><p><a href="network_diagnostics.php" class="manual-inline-link">Open Network</a></p><?php endif; ?>
                </section>

                <section class="manual-subsection" id="reset-network-statistics">
                    <h3>Reset Network Traffic Statistics</h3>
                    <ol class="manual-steps manual-steps-compact">
                        <li><span>01</span><section><strong>Choose Reset Statistics.</strong><p>Select the rose button beside Refresh on Remote Network Performance. If access is locked, confirm your administrator password and a fresh authenticator or recovery code, then return to Network.</p></section></li>
                        <li><span>02</span><section><strong>Check the countdown and scope.</strong><p>The shared unlock banner shows the remaining time; use Add 5 Minutes before it expires if you need more time. Select Reset Statistics again to review the confirmation. It clears all recorded IPv4 and IPv6 samples, including page and image timings outside the 24-hour dashboard window.</p></section></li>
                        <li><span>03</span><section><strong>Confirm or cancel.</strong><p>Select Reset Statistics in the dialog to clear the measurements, or Cancel to keep them. The reset is permanent and recorded in the audit log. QR and presentation-link statistics are preserved.</p></section></li>
                        <li><span>04</span><section><strong>Watch new traffic arrive.</strong><p>A success message appears and the dashboard loads current results. New public page loads begin accumulating immediately, so a fresh sample may already appear. If the unlock expired, authenticate again before resetting.</p></section></li>
                    </ol>
                </section>

                <article class="manual-callout manual-callout-warning">
                    <span class="manual-callout-icon" aria-hidden="true">!</span>
                    <div class="manual-callout-body"><h3>Permanent Means Permanent</h3><p>Deleting an organization preserves contacts who have another organization affiliation, and removes its remaining contacts and engagements together with their Chron, tasks, presentations, contact assignments, and financial reports. Deleting an engagement removes the same event-specific data. Deleting a contact removes that contact’s Chron, tasks, and event role assignments. Active users must be deactivated before deletion; pending invitations can be deleted directly. Use archive for ordinary record retirement.</p><p>Administrators can use individual Delete actions or select multiple items on the Organizations, Contacts, Speakers, Engagements, Tasks, and Users lists. Select all applies only to the current page. Review the selected names and related data, complete admin unlock when needed, and confirm the “Are you sure?” dialog. For inactive or invited users, type DELETE USER for an individual account or DELETE USERS for a batch.</p></div>
                </article>
            <section class="manual-subsection"><h3 id="manual-topic-administration-review-document-and-recovery-health">Review Document and Recovery Health</h3><p>Network diagnostics includes <strong>Remote Document Responses</strong> for PDF and PowerPoint activity as well as page/image measurements. Read the response and timing labels before comparing servers. Operations shows deployment and ingestion status; failures require diagnosis, not repeated submission of financial records. Background backups include uploaded files and are limited by available backup disk space. The browser streams the verified download. The deployment operator restores the target Account with every application pool and worker stopped, enough private disk space for decrypted staging and restored files, and the matching release and original encryption key. Follow the complete restore runbook in the Comprehensive Guide appendix.</p></section></section>

            <section class="manual-chapter" id="troubleshooting" data-manual-section data-keywords="troubleshooting cannot edit missing button search no result map pin missing email template archived deleted changed another session event fields speaker recipient did not route outbound failed waiting retry unavailable calendar item task owner caller checklist standard recurring unnecessary customize future events financial closeout restore filter month refresh QR paste copy link clipboard PDF PPT PowerPoint Slidedeck upload download save pending logout session invalid token error help FAQ ai coach missing control wrong answer slow unavailable walkthrough feedback">
                <header class="manual-chapter-heading">
                    <span>Chapter 14</span>
                    <h2>Troubleshooting and Good Practice</h2>
                    <p>Most surprises come from role limits, archived parent records, delayed background work, or intentionally strict safety checks.</p>
                </header>

                <section class="manual-faq">
                    <details id="coach-unavailable">
                        <summary><span>AI Coach Is Slow or Cannot Answer</span><i aria-hidden="true">+</i></summary>
                        <p>Keep the panel open or move to another MOED page in the same browser tab while the answer is being prepared. Use <strong>Stop answer</strong> if you want to cancel it. If it reports that it cannot answer, try the question again after the service recovers. The User Manual and supported guided walkthroughs remain available even when conversational answers are unavailable.</p>
                        <p>A failed answer does not mean your event or file was not saved; check the application’s own save confirmation. SuperAdmins can open the request to inspect its result, duration, and failure details. If the ai coach button is absent throughout the application, ask an administrator whether the feature is enabled.</p>
                    </details>
                    <details id="coach-missing-control">
                        <summary><span>The Coach Names a Control I Cannot See</span><i aria-hidden="true">+</i></summary>
                        <p>Check the page and selected tab. For example, <strong>Edit Presentations</strong> appears under the event’s <strong>Presentations</strong> tab. Creating an event starts at <strong>Engagements → + New Engagement</strong>, not Organization Details. Editing also requires an editor or administrator role.</p>
                        <p>Use <strong>i can’t see that control</strong> on the walkthrough card to report the mismatch, or rate the answer <strong>needs work</strong>. Open its Comprehensive Manual source for the complete procedure. The coach cannot make a hidden or unauthorized control available.</p>
                    </details>
                    <details id="coach-wrong-answer">
                        <summary><span>The Coach Answer Is Wrong or Does Not Fit My Question</span><i aria-hidden="true">+</i></summary>
                        <p>Select <strong>needs work</strong> on the answer. You can ask a follow-up describing the task you are trying to complete; a new question ends any current walkthrough. Use <strong>New conversation</strong> if the earlier discussion is no longer relevant.</p>
                        <p>Feedback is recorded for investigation; it does not correct the model immediately. Follow the actual application controls and check the linked manual before making a change. You do not need to supply training material or write the corrected procedure to report a problem.</p>
                    </details>
                    <details>
                        <summary><span>Network Shows Only IPv4 or Only IPv6</span><i aria-hidden="true">+</i></summary>
                        <p>The dashboard needs signed-in public traffic from both address families. Local or private-address browsing does not add samples. Wait for public page loads, then select Refresh; a missing family alone is not evidence of a network failure. After Reset Statistics, previous samples have been cleared and new traffic must arrive.</p>
                    </details>
                    <details>
                        <summary><span>The Administrator Countdown Has Ended</span><i aria-hidden="true">+</i></summary>
                        <p>Unlock sensitive actions again with your password and a fresh factor. The current unlock deadline is shared by pages in your session and does not restart when you navigate. While unlocked, Add 5 Minutes extends it. Another browser session needs its own unlock.</p>
                    </details>
                    <details>
                        <summary><span>I Cannot See an Edit or Delete Button</span><i aria-hidden="true">+</i></summary>
                        <p>Reviewers are read only. Editors can edit and archive but cannot permanently delete. Administrators must freshly unlock sensitive access before many delete and user-management controls appear. Archived records are viewed separately and generally must be restored before editing.</p>
                    </details>
                    <details>
                        <summary><span>An Organization Will Not Archive</span><i aria-hidden="true">+</i></summary>
                        <p>Archive or move every active contact, engagement, and inquiry belonging to it first. <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> prevents archiving the parent while active child records would become stranded.</p>
                    </details>
                    <details>
                        <summary><span>Search Did Not Find an Engagement</span><i aria-hidden="true">+</i></summary>
                        <p>Use terms of at least three characters. Remove quotation marks to match any word; quote a group when all its words must match. Check the Archived view and the lifecycle filter. Search indexes active Chron entries, not archived ones.</p>
                    </details>
                    <details>
                        <summary><span>A New Address Has No Map Pin</span><i aria-hidden="true">+</i></summary>
                        <p>Confirm that the engagement contains a usable location and fits the current lifecycle/date filters. New addresses are processed asynchronously; keep the Map page open and the pin will appear automatically when the lookup finishes. If it remains pending, ask an administrator to check the geocoding queue and provider health.</p>
                    </details>
                    <details>
                        <summary><span>An Email Still Needs Review</span><i aria-hidden="true">+</i></summary>
                        <p>Confirm the sender or participant address exactly matches one active record. Correct missing contact/organization email data, preserve a single valid <code><?php echo htmlspecialchars($manual_marker_template, ENT_QUOTES, 'UTF-8'); ?></code> marker in the subject or plain-text body where applicable, then choose <strong>Find matches again</strong>, or select the intended destinations and choose <strong>Save to Chron logs</strong>.</p>
                    </details>
                    <details>
                        <summary><span>An Outbound Email Failed or Cannot Be Queued</span><i aria-hidden="true">+</i></summary>
                        <p>Confirm that the engagement has a selected contact or a speaker assigned to an active presentation with a valid email address. Open the outbound message to see which recipient failed. Correct the address if needed, then select <strong>Retry Failed Deliveries</strong>. If sending is unavailable for every message, ask an administrator to check the mail setup.</p>
                    </details>
                    <details>
                        <summary><span>A Template Is Missing or My Changes Cannot Be Saved</span><i aria-hidden="true">+</i></summary>
                        <p>Clear the library search and check <strong>Archived</strong>. Restore a template to make it available for new emails; permanently deleted templates cannot be restored. If another session changed the template, keep a copy of your edits, reload, and compare with the current version. Use only the listed event fields with matching double braces; Presentation schedule is allowed in the message only.</p>
                    </details>
                    <details>
                        <summary><span>A Speaker Is Missing from Email Recipients</span><i aria-hidden="true">+</i></summary>
                        <p>Check that the speaker is assigned to an active presentation on this engagement. Add or correct their email on the speaker record, then reload the composer and select the speaker. Archived presentations do not supply recipients. Putting a speaker's name in template text does not select that person as a recipient.</p>
                    </details>
                    <details>
                        <summary><span>A Calendar Stopped Refreshing</span><i aria-hidden="true">+</i></summary>
                        <p>Check whether that device’s subscription is still Active. A revoked URL cannot be recovered; create a new device-specific link and replace the old subscription in the calendar application.</p>
                    </details>
                    <details>
                        <summary><span>An Event, Post, or Task Is Missing from the Month Calendar</span><i aria-hidden="true">+</i></summary>
                        <p>For a post, choose <strong>Media</strong> or <strong>Everything</strong>. Check that the post is active and has a publication date and time.</p>
                        <p>Confirm the displayed month and selector. <strong>Events</strong> does not include tasks, <strong>My Tasks</strong> includes only work assigned to you, and task views include only active tasks with due dates. Use <strong>Everything</strong> when you want events and all due-dated work together.</p>
                    </details>
                    <details>
                        <summary><span>Every New Event Includes Tasks We Do Not Need</span><i aria-hidden="true">+</i></summary>
                        <p><strong>Standard Event Tasks</strong> are a customizable starting checklist. Editors and administrators can go to <strong>Work Queue → Standard Event Tasks</strong> to adjust it to the team’s workflow.</p>
                        <p><strong>Edit</strong> a standard task to change its title, notes, priority, display order, or due-date rule. Due dates can be relative to the event’s start or end; for example, select Event start and enter a Day offset of <strong>-7</strong> for seven days before the start. Use <strong>+ New Standard Task</strong> to add a recurring checklist item.</p>
                        <p>In the <strong>Active</strong> list, use a standard task’s <strong>Archive</strong> action when it should no longer be created automatically for new events. Use <strong>Restore</strong> in the <strong>Archived</strong> tab to include it in future events again. This is the shared checklist: changes apply to everyone creating events, so agree on the team’s recurring needs before changing it.</p>
                        <p>If a task is unnecessary for just one event, archive that event’s copy in <strong>Follow-Up Work</strong> or the <strong>Work Queue</strong>. Archiving an individual event task does not disable its standard template. Likewise, archiving a standard task does not remove copies already created on existing events; archive those copies individually when appropriate.</p>
                        <p>The exception is the required built-in <strong>financial closeout reminder</strong>, due one week after the event ends. It cannot be edited, archived, or deleted.</p>
                    </details>
                    <details>
                        <summary><span>Changing the Caller Did Not Move Existing Tasks</span><i aria-hidden="true">+</i></summary>
                        <p>The Caller is used only to choose the owner of the initial standard checklist when the engagement is created. Later Caller changes do not alter existing task ownership. If responsibility changes, reassign those tasks in the Work Queue.</p>
                    </details>
                    <details>
                        <summary><span>A QR Code Will Not Copy</span><i aria-hidden="true">+</i></summary>
                        <p>Use the PNG or SVG download links to save a generated code. You can also select the QR preview to copy it; if clipboard access is unavailable, the application opens a preview. To share a web address instead of an image, use the <strong>Copy Link</strong> icon beneath the code’s image. If copying is blocked, allow clipboard access for this site and retry. Save the presentation first if its QR codes are not yet available.</p>
                    </details>
                    <details>
                        <summary><span>A Presentation File or Its QR Code Is Missing</span><i aria-hidden="true">+</i></summary>
                        <p>Open <strong>Edit Presentations</strong> on the event’s Presentations tab and check the selected speaker. Choose a PDF for Speaker Notes or a .ppt or .pptx file for PPT Slidedeck. PDF files may be up to 100 MB and PowerPoint files up to 500 MB; keep all files in one save under 600 MB total.</p>
                        <p>Choosing a file or selecting Remove only prepares a change. Select <strong>Save Changes</strong> in the engagement toolbar, then check the saved filename and upload details. The corresponding QR code appears after the file is saved successfully. Removing the file hides its code until a replacement is saved.</p>
                    </details>
                    <details>
                        <summary><span>A Save Reports an Expired Request</span><i aria-hidden="true">+</i></summary>
                        <p>Reload the page and repeat the change. <?php echo htmlspecialchars($manual_brand, ENT_QUOTES, 'UTF-8'); ?> rejects stale or missing request tokens, and concurrent edits may require you to reopen the newest record before saving.</p>
                    </details>
                    <details>
                        <summary><span>I Was Signed Out Unexpectedly</span><i aria-hidden="true">+</i></summary>
                        <p>Password changes, password recovery, administrator resets, account changes, deactivation, and database restoration invalidate existing sessions by design. Sign in again with the current credentials or contact an administrator if the account is unavailable.</p>
                    </details>
                </section>

                <section class="manual-principles">
                    <article><span>01</span><h3>Record the Why</h3><p>Chron should preserve the decision and context a future teammate needs, not just “called.”</p></article>
                    <article><span>02</span><h3>Name the Next Action</h3><p>Turn commitments into tasks with an owner and date while the conversation is fresh.</p></article>
                    <article><span>03</span><h3>Archive Before Deleting</h3><p>Relationship history and event outcomes are usually more valuable than a perfectly tidy active list.</p></article>
                    <article><span>04</span><h3>Protect Private Links</h3><p>Calendar URLs, invitation links, verification links, recovery links, and recovery codes are credentials.</p></article>
                </section>
            </section>

            <section class="manual-empty" data-manual-empty hidden>
                <span aria-hidden="true">⌕</span>
                <h2>No Matching Topic</h2>
                <p>Try a broader term such as “task,” “email,” “security,” or “archive.”</p>
                <button type="button" class="button-secondary" data-manual-empty-clear>Show the Full Manual</button>
            </section>
        </section>
    </section>
</main>
<?php include 'templates/footer.php'; ?>
<div id="manual-end" tabindex="-1"></div>
<nav class="manual-page-nav" aria-label="Manual Page Navigation">
    <span>User Manual</span>
    <a href="#manual-top"><span aria-hidden="true">↑</span> Top</a>
    <a href="#manual-end"><span aria-hidden="true">↓</span> Bottom</a>
</nav>
</body>
</html>

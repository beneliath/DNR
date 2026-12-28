<?php
declare(strict_types=1);

// Trusted, application-authored HTML. Keep chapter/topic IDs stable for bookmarks.
return [
    [
        'id'=>'getting-started', 'title'=>'Getting Started',
        'summary'=>'Find your way around MessageMonkey and choose the right starting point.',
        'links'=>[['Home', ['view'=>'home']], ['Connections', ['view'=>'contacts']]],
        'topics'=>[
            ['workspace', 'Your MessageMonkey Workspace', <<<'HTML'
<p>MessageMonkey is MOED’s email and audience workspace. Use it to organize connections, create campaigns, collect signups and survey responses, run automations, and review results. Each account has one shared audience. SuperAdmins can check or change the current account in the MOED sidebar under <strong>Administration → Switch Account</strong>.</p>
<p>A MessageMonkey connection is an audience record with an email status, tags, and profile fields. Do not assume that editing an audience record also updates an organization or contact elsewhere in MOED.</p>
<p>Start at <strong>Home</strong> for a snapshot of activity. For a first campaign, review your connections, prepare your content, and check delivery setup before sending.</p>
HTML],
            ['home-numbers', 'Read the Home Overview', <<<'HTML'
<p>Start with the reporting dates at the top of <strong>Home</strong>. In <strong>Audience</strong>, Total Connections and Email Subscribers show current counts. Only <strong>Active Connections Added in This Period</strong> uses the selected dates. Changing the range will not reconstruct your audience on a past date.</p>
<p>Use <strong>View Connections</strong> to see the people behind the totals. For campaign results, check the reporting period and the bot indicator in <strong>Email Snapshot</strong>. Open <strong>Email Dashboard</strong> to investigate a change in delivery, opens or clicks.</p>
HTML],
            ['phone-navigation', 'Use MessageMonkey on a Phone', <<<'HTML'
<p>Tap the <strong>MOED M</strong> at the bottom left to return to the MOED Dashboard. If the menu is open, tap the M at the top left. The monkey in the top bar opens MessageMonkey Home.</p>
<p>Tap <strong>Menu</strong> and use <strong>Find a page</strong> to reach any listed tool. Available pages depend on your role. Use the top search icon to look up a person or message.</p>
<p>To replace a shortcut, tap <strong>Menu → Edit</strong>. Tap the minus sign on a shortcut, choose a replacement and tap <strong>Done</strong> once all three spaces are filled. Close the menu to see the updated bar. Your choices stay in this browser, separately for each user, account and workspace.</p>
<p>Tap <strong>People</strong> or open <strong>Connections</strong> from the menu. Tap a name, then choose a section under the name. <strong>Messages</strong> opens Correspondence. Choose <strong>Giving</strong> for that person’s gifts if your role allows it.</p>
<p>For giving across the account, editors and administrators can open <strong>Giving Dashboard</strong>. Tap <strong>Trends</strong>, <strong>Donors</strong> or <strong>Recurring</strong> to jump to a section. Tap <strong>Dates &amp; comparison</strong> to adjust the reporting period. In <strong>Inbox</strong>, use <strong>Folders</strong> to change queues.</p>
HTML],
            ['quick-jump', 'Go Directly to a Page with Quick Jump', <<<'HTML'
<ol><li>On a computer, choose <strong>Quick Jump</strong> in the sidebar. From outside a text field or editor, you can also press <kbd>Command + K</kbd> on Mac or <kbd>Ctrl + K</kbd> on Windows.</li><li>Type a page name such as <strong>Campaigns</strong>. Results reflect the destinations available to your role.</li><li>Choose a result or use the arrow keys and press <kbd>Enter</kbd>. Press <kbd>Esc</kbd> to stay on the current page.</li></ol>
<p>To find a connection, a note, an email or a campaign, use <strong>Search MessageMonkey</strong> in the top bar.</p>
<p>On a computer, the expanded sidebar shows the keys beside the menu label. The same keys appear in the submenu when the sidebar is collapsed. On a Mac, click outside the editor or search field and close any open dialog before using these navigation shortcuts.</p>
<ul>
<li><strong>Home</strong> opens with <kbd>Command + Shift + Period</kbd>. Use <kbd>Command + Period</kbd> for <strong>Audience</strong>.</li>
<li>Editors and administrators can press <kbd>Command + Shift + I</kbd> in MOED or MessageMonkey to open the <strong>MessageMonkey Inbox</strong>.</li>
<li>Editors and administrators can press <kbd>Control + Command + S</kbd> in MOED or MessageMonkey to open <strong>Audience → Subsplash Sync</strong>.</li>
<li>Press <kbd>Command + C</kbd> for <strong>Campaigns</strong>. If you have selected text, the same keys copy it.</li>
<li>Editors and administrators can press <kbd>Command + Shift + Z</kbd> for the <strong>Giving Dashboard</strong>. The email designer keeps its Redo shortcut while you edit.</li>
<li>Select the MOED logo in the top bar to return to the <strong>MOED Dashboard</strong>, or press <kbd>Command + Shift + Comma</kbd>. Press <kbd>Control + Command + R</kbd> for <strong>Reimbursements</strong>.</li>
</ul>
HTML],
            ['navigation', 'Navigation, Search, and Display', <<<'HTML'
<p>Hover over a sidebar entry or use <kbd>Tab</kbd> to focus it. With the sidebar expanded, the tooltip explains the action. With it collapsed, the tooltip names the icon. Press <kbd>Esc</kbd> to dismiss the tooltip.</p>
<p>Select the monkey in the top bar for <strong>Home</strong>. Choose <strong>Audience</strong> to find individual connections. Choose <strong>Analytics → Audience</strong> to see how your audience has grown and where new connections came from.</p>
<p>Related pages appear beneath the active section. For example, <strong>Groups</strong> follows <strong>Segments</strong> under Audience. With the sidebar collapsed, hover over the active section to open its submenu. Select the icon or label at the top to open the section itself, or choose a page below it.</p>
<p>Use <strong>Search MessageMonkey</strong> in the top bar to find connections, notes, correspondence, campaigns, flows, pages, quick actions and help articles. The filters reflect your access. Use the search box on an individual page to narrow that list.</p>
<p>Use the sun or moon in the top bar, select the theme in the sidebar, or press <kbd>Control + Command + L</kbd> on a Mac. This browser remembers your choice for each screen in your account. You can keep <strong>Inbox</strong> dark and the <strong>Giving Dashboard</strong> light. Changing filters, pages or records keeps the current screen’s theme. Each Inbox panel and each Analytics section can have its own theme.</p>
<p>Press <kbd>Shift + Control + Command + L</kbd> to switch all MessageMonkey and MOED screens in this account to the opposite of the current theme. This replaces individual screen choices in this browser, including open tabs. You can still customize individual screens afterward.</p>
<p>On <strong>Home</strong>, birds cross the valley in light mode and moonlight shimmers on the lake in dark mode. To keep the scene still, turn on reduced motion in your device settings.</p>
<p>Return here through <strong>User Manual</strong>. Search this guide with words such as “import”, “unsubscribe”, or “schedule”. Press <kbd>/</kbd> to focus the manual search, <kbd>Enter</kbd> to open the first matching topic, and <kbd>Escape</kbd> in the search field to clear it.</p>
HTML],
            ['connection-search', 'Find a Note or Email by Its Wording', <<<'HTML'
<p>If you remember a phrase but forget who wrote it, open <strong>Search MessageMonkey</strong> in the top bar. Type a few words together, such as “welcome team”. Leave the filters off to search all available categories, or choose a filter to narrow the results. Choose it again to remove it.</p>
<ul>
<li><strong>Notes</strong> searches saved connection notes. Choose a result to open the profile with that note highlighted. To search by author, use <strong>Audience → Notes</strong>.</li>
<li><strong>Correspondence</strong> lets editors and administrators search subject lines and message text. Each conversation shows its latest matching message. Select it to open the message in Inbox or a donor letter on the profile.</li>
</ul>
<p>The <strong>Archived Connection</strong> badge identifies notes and messages linked to an archived profile. Each category shows up to ten matches. Use a longer phrase to narrow the list. For messages in <strong>Trash</strong>, open the connection’s <strong>Correspondence</strong> tab. Internal Inbox notes and attachments are outside this search.</p>
HTML],
            ['archived-search', 'Find Active and Archived Records', <<<'HTML'
<p>Enter a name or email address in <strong>Search MessageMonkey</strong>. The results include both active and archived connections. Look for the purple <strong>Archived</strong> badge. Select an email address to open that profile.</p>
<p>When both lists have matches, choose <strong>View Active Connections</strong> or <strong>View Archived Connections</strong> to keep the search on that list. Within <strong>Audience</strong>, the search box uses the selected <strong>Active</strong> or <strong>Archived</strong> tab.</p>
<p>Search by name to find archived campaigns and flows. Select an archived result to open its report. The badge appears alongside the last campaign or flow status, such as <strong>Sent</strong> or <strong>Paused</strong>. Permanently deleted records stay out of search.</p>
HTML],
            ['lists-actions', 'Lists, Selection, and Action Icons', <<<'HTML'
<p>Search, filters, sorting, and pagination work together. If an item seems missing, clear the filters and check the archived or removed view. The page arrows move through the current result set; the page-size control changes how many rows you see.</p>
<p>Before a bulk action, read the selection count and scope. Selected rows and all matching results are different scopes. Hover over an action icon, or focus it with the keyboard, to read its label. Forms, Surveys, and Automations show <strong>Results</strong> before <strong>Edit</strong>.</p>
<p>Action icons gain a background on hover or focus. An orange outline that remains visible indicates an action protected by <strong>Admin Unlock</strong>. The outline is a permission cue; it does not mean the action has already run.</p>
HTML],
        ],
    ],
    [
        'id'=>'roles', 'title'=>'Roles and Protected Actions',
        'summary'=>'Understand which tools are available and how confirmation protects important changes.',
        'links'=>[],
        'topics'=>[
            ['permissions', 'Reviewer, Editor, and Administrator', <<<'HTML'
<div class="manual-table-wrap"><table class="data-table"><caption>Common role permissions</caption><thead><tr><th scope="col">Role</th><th scope="col">What You Can Do</th></tr></thead><tbody>
<tr><th scope="row">Reviewer</th><td>Browse permitted audience records, including Giving History, campaigns, forms, automations, and reports. Use Ask Analytics AI and this manual. The Giving Dashboard, editing, imports, exports, Inbox, and Write with AI require an editor or administrator.</td></tr>
<tr><th scope="row">Editor</th><td>Create and edit content, manage audience records, use the Giving Dashboard, set giving goals, review Subsplash API activity, add or edit unmanaged donations, use imports and exports, and work in Inbox. Sending also requires unrestricted access and successful delivery checks.</td></tr>
<tr><th scope="row">Administrator</th><td>Use editor tools plus administrative delivery settings and protected deletion or cleanup actions. Some actions also require a recent Admin Unlock.</td></tr>
</tbody></table></div>
<p>Demo restrictions, account security requirements, and role preview can further limit these capabilities. A role name alone does not guarantee that sending or account configuration is available.</p>
HTML],
            ['admin-unlock', 'Admin Unlock and Confirmation', <<<'HTML'
<p>An orange outline marks a control that needs Admin Unlock. An administrator must complete the unlock prompt before the protected operation can proceed. If an unlock expires, complete it again when prompted.</p>
<p>Unlocking does not replace the action’s confirmation. Read the item name, count, and consequences before confirming. If a dialog requests a particular word, type that word exactly. Do not use permanent deletion when archiving or removing an item from a list would meet your need.</p>
HTML],
            ['subscriber-notifications', 'Subscriber Notifications and Daily Summary', <<<'HTML'
<p>Administrators can open <strong>Audience → Settings → Subscriber Notifications</strong> and choose which events appear in the notification bell or go to verified staff email addresses. Leave an email field blank to disable its alerts.</p>
<p>The <strong>Daily Summary</strong> is queued even on days with no changes. Individual alerts start with new activity after settings are saved. Imported activity snapshots are excluded. The sending queue and provider limits can delay delivery past the reporting cutoff.</p>
<p>The <strong>Daily Audience Summary</strong> always shows the night scene. Use the reporting window below the activity counts to check which day the email covers.</p>
<p>Read the <strong>Daily Audience Summary</strong> in two parts. Subscriptions, pending sign-ups and unsubscribes describe activity in the Chicago reporting window. The audience totals show the current snapshot. <strong>Total Connections</strong> adds Subscribed, Unsubscribed and Non-Subscribed. Pending sign-ups and records marked <strong>No Email Address</strong> are excluded. <strong>Total Cleaned</strong> and <strong>Total Archived</strong> appear separately.</p>
HTML],
            ['audience-settings', 'Audience Settings and Bounce Cleaning', <<<'HTML'
<p>Admins and SuperAdmins can open <strong>Audience → Settings</strong> to edit the audience name, default sender, optional subject, permission reminder, and mailing address in <strong>Audience Name and Defaults</strong>. The <strong>Cleaning and Notifications</strong> pane sits beside it on desktop and below it on smaller screens. <strong>Save Audience Defaults</strong> saves both panes together.</p>
<p><strong>Consecutive Hard Bounces Before Cleaning</strong> accepts <strong>1 through 5</strong>. The default is <strong>1</strong>: the first permanent delivery failure marks the address as <strong>Cleaned</strong> and excludes it from future campaign email. A larger value allows more distinct emails to hard-bounce before cleaning. A successful delivery, temporary bounce, or rejection breaks the consecutive streak.</p>
<p class="manual-caution"><span class="manual-caution-icon" aria-hidden="true">⚠</span> <strong>Caution: Protect sender reputation.</strong> Repeated hard bounces can damage your reputation with receiving email providers and reduce delivery of future messages, including messages to valid addresses. Amazon SES may review or pause sending when bounce rates are too high. Keep the threshold at <strong>1</strong> and do not resubscribe Cleaned addresses simply to test whether they now work. Changing a status or resetting a bounce count does not undo past bounces at the provider.</p>
<p>In <strong>Connections</strong>, select <strong>Cleaned</strong> and choose <strong>Review Next</strong>. MessageMonkey flags active addresses that had a successful delivery on a separate message in the 30 days before the hard bounce. Compare the two messages and expand <strong>Mail Server Response</strong> when available.</p>
<p>Choose <strong>Keep Cleaned</strong> to finish the review and leave the address excluded from sends. If the recipient confirms their address and permission through another channel, choose <strong>Review Subscription</strong>. Check the address, confirm verification and consent, then enter how you verified them in <strong>Permission Record</strong>. Both decisions appear in the connection’s Activity. Restoring a subscription starts a new bounce streak and does not resend earlier messages.</p>
<p>Saving this setting does not itself clean existing connections, resubscribe anyone, or clear opt-outs. <strong>Automatically Archive Connections on Unsubscribe</strong> is a separate option for future unsubscribes; it preserves their email status and activity. Configure staff alerts in <strong>Subscriber Notifications</strong> below, then save the form.</p>
<p>Provider guidance, reviewed December 3, 2026: <a href="https://docs.aws.amazon.com/ses/latest/dg/success-metrics.html">Amazon SES email program success metrics</a> and <a href="https://docs.aws.amazon.com/ses/latest/dg/monitor-sender-reputation.html">Monitoring your Amazon SES sender reputation</a>.</p>
HTML],
            ['saving-conflicts', 'Saving and Concurrent Edits', <<<'HTML'
<p>Use the page’s Save or Save draft control and wait for the saved confirmation. A preview, AI suggestion, or open editor is not proof that a change has been saved.</p>
<p>If MessageMonkey says a record changed, another save may have happened since you opened it. Preserve your unsaved text, reload the current record, compare the changes, and apply what is still needed. Repeatedly submitting an old screen will not resolve a version conflict.</p>
HTML],
        ],
    ],
    [
        'id'=>'connections', 'title'=>'Connections, Imports, and Exports',
        'summary'=>'Maintain audience profiles and giving history, and import or export data with the correct scope.',
        'links'=>[['Connections', ['view'=>'contacts']], ['Import Connections', ['view'=>'import'], 'manage'], ['Import History', ['view'=>'jobs','kind'=>'import'], 'manage'], ['Subsplash Sync', ['view'=>'subsplash'], 'manage']],
        'topics'=>[
            ['find-connection', 'Find a Connection and Read Correspondence', <<<'HTML'
<p>Open <strong>Audience</strong>, search by name or email and check the number of matching connections. Choose <strong>Columns</strong> to show or hide fields. Scroll within the list and use <strong>Items Per Page</strong> to show up to 200 records. Select an email address to open the profile.</p>
<p>Read the numbers beside the profile tabs. <strong>Notes</strong> counts saved connection notes. <strong>Giving</strong> counts individual donations across all pages. The <strong>All-Time Giving</strong> card shows their total value. These counts stay the same when you change the activity filters.</p>
<p>Editors and administrators also see <strong>Correspondence</strong>. Its badge counts linked conversations, so several replies in one thread count once. Check the latest sender, date and folder. Choose a subject to open the conversation in Inbox or read a donor letter on the profile.</p>
<p>Conversations in <strong>Trash</strong> remain accessible here until permanently deleted. If a message is missing, check <strong>Inbox → Needs Review</strong> for an unlinked sender.</p>
HTML],
            ['recurring-badges', 'Read Recurring Giving Badges', <<<'HTML'
<p>Editors and administrators can see a badge next to the email address or name in <strong>Connections</strong>. Open the <strong>Connection Profile</strong> to see the same badge beside the donor’s name.</p>
<ul><li>A filled <strong>r</strong> means the donor had an active automatic schedule at the latest sync. It can appear before the first payment.</li>
<li>An outlined <strong>m</strong>, <strong>q</strong> or <strong>a</strong> means the donor makes regular one-time gifts monthly, quarterly or annually. Only the most frequent qualifying pattern appears. An active schedule takes priority.</li></ul>
<p>Manual patterns use complete months in your display time zone. Choosing <strong>Annually</strong> on the Giving Dashboard includes monthly donors, who keep their <strong>m</strong>. Connections linked for thank-you matching keep separate giving histories and badges.</p>
HTML],
            ['profile-archive', 'Check Whether a Connection Is Archived', <<<'HTML'
<p>Read the badge beside <strong>Connection Profile</strong>. Green means <strong>Active</strong>. Purple means <strong>Archived</strong>. Check <strong>Subscription Status</strong> separately. In this example, Sam is still subscribed, but archiving excludes the address from campaigns.</p>
<p>To return the connection to the active list, an editor or administrator can choose <strong>Actions → Unarchive</strong>. Check the badge again. Restoring the connection preserves any opt-out or suppression.</p>
HTML],
            ['profile-activity', 'Read and Filter the Overview Timeline', <<<'HTML'
<p><strong>Overview</strong> opens with <strong>All Activity</strong> for the <strong>Last 90 Days</strong>. The event count reflects the filters. Cards start with the newest event in <strong>Reverse Chronological</strong> order. Choose <strong>Chronological</strong> to start with the oldest. The arrows always point from earlier events to later ones.</p>
<ol>
<li>Open <strong>Filtered By</strong>. All event types start checked. Uncheck the ones you want to hide, or choose <strong>Clear All</strong> and check one or more types. Choose <strong>Apply</strong>. To restore all types, choose <strong>Select All</strong> and <strong>Apply</strong>.</li>
<li>Use <strong>Range</strong> to choose the last 30 or 90 days, a year with activity or <strong>All Time</strong>. For a gift entered recently but made earlier, choose the year the donor gave it.</li>
<li>Select a <strong>Donation added</strong> amount to open <strong>Giving</strong> with the gift highlighted. Editors and administrators can select a heart-marked <strong>Thank-you email sent</strong> card to read the letter in <strong>Correspondence</strong>.</li>
</ol>
HTML],
            ['add-connection', 'Add or Update a Connection', <<<'HTML'
<ol><li>Open <strong>Audience</strong>. Choose <strong>Add connections → Add a single connection</strong>, or open an existing connection.</li><li>Enter or review the email address, name, profile fields, and email subscription status. Use the person’s actual consent when choosing a status.</li><li>Add relevant tags and groups. Use notes for useful context that does not belong in a structured field.</li><li>Save, then review the profile and its activity. For multiple records, filter the list and check the selection before applying a bulk change.</li></ol>
<p>Custom fields and merge tags are managed from the audience menu. Required fields and validation messages must be resolved before saving.</p>
<p>The <strong>Interaction locations</strong> card summarizes signup, subscription confirmation, preference, unsubscribe, and linked survey activity. Open <strong>Activity</strong> to see individual events, including tracked email opens and clicks. Each interaction records the approximate city, state or region, and country available from its IP address. If an older event has a saved public IP and its location is incomplete, <strong>Current IP estimate</strong> shows any additional detail available today alongside the original location. The <strong>Daily Audience Summary</strong> email also shows these locations for subscriptions, pending sign-ups, and unsubscribes. It covers the 24 hours ending at 11:11 p.m. in Chicago and shows both the reporting window and event times in Chicago time. Tracked email activity and one-click unsubscribes may reflect a mail service or scanner. Editors and administrators can also see the recorded IP address on the profile. <strong>Analytics → Interaction Locations</strong> groups events by their recorded country.</p>
HTML],
            ['giving-history', 'Giving History and All-Time Giving', <<<'HTML'
<p>To check a filled <strong>r</strong> beside a donor’s name, open <strong>Giving</strong> and look under <strong>Recurring Gifts</strong> for an active schedule. If the donor cancels their only schedule, the profile loses its <strong>r</strong> after the next sync. Earlier automatic payments still show <strong>r</strong> in the dashboard’s <strong>Gifts</strong> window.</p>
<p>The connection list includes a sortable <strong>All-Time Giving</strong> column in USD. If it is hidden in your saved layout, enable it in the column chooser. Open a connection to see its All-Time Giving card, then choose <strong>View Giving History</strong> or the <strong>Giving</strong> tab.</p>
<p><strong>Giving History</strong> lists each donation's date and time, amount, running total, and source (<strong>Import</strong>, <strong>Manual Entry</strong>, or <strong>Subsplash</strong>). Dates display in your profile time zone. Sort <strong>Date and Time</strong> to change the display order or use the page controls for a longer history. Each running total is the cumulative amount through that donation in chronological order; changing the sort order or page does not restart it. All-Time Giving includes every recorded donation for the connection.</p>
<p>Editors and administrators can also check gross amounts, processing fees, fund allocations and gift type when available. Scroll across the table on smaller screens. For connections with a recurring schedule, <strong>Recurring Gifts</strong> shows its status, frequency and next gift. A scheduled gift does not increase the running total until a donation appears in Giving History.</p>
<p>If Subsplash manages this audience, make donation changes in Subsplash. The following manual-entry controls are unavailable, including while scheduled sync is paused. Distinct Subsplash donation IDs can have matching dates and amounts.</p>
<ol><li>Editors and administrators can choose <strong>Add Donation</strong>, or <strong>Edit Donation</strong> on an existing row.</li><li>Enter the <strong>Donation Date and Time</strong>, or choose <strong>Use Current Time</strong>. Use <code>YYYY-MM-DD</code> or <code>MM/DD/YYYY</code>, with an optional time and UTC offset. Without an offset, the time zone shown below the field applies; a date alone means midnight in that zone.</li><li>Enter a positive <strong>Donation Amount (USD)</strong> with no more than two decimal places. Record completed donations, then choose <strong>Save Donation</strong>.</li><li>Review the saved row, running totals, and All-Time Giving card. A matching date, time, and amount can appear only once for the same connection.</li></ol>
<p>Reviewers can read giving history. Permanent <strong>Delete Donation</strong> requires an administrator, <strong>Admin Unlock</strong>, and confirmation. Deletion removes the gift from the history and totals and can change giving-based segment membership. If a donation changed since you opened it, reload the current record before editing or deleting it.</p>
HTML],
            ['connection-notes', 'Find Notes Across Connections', <<<'HTML'
<p>To read one person’s notes, open the connection and select <strong>Notes</strong>. The badge counts saved notes. Editing a note keeps the count the same. Adding or deleting a note updates it.</p>
<ol><li>Open <strong>Audience → Notes</strong>. The list includes notes from active and archived connections.</li><li>In <strong>Search Notes</strong>, enter a phrase, name, email address or note author. Select <strong>Search</strong>. Use <strong>Sort By</strong> to read the oldest or newest entries first.</li><li>Choose a name to open that connection’s Notes tab. The <strong>Archived</strong> label identifies a connection outside the active audience.</li></ol>
<p>As you scroll, the search controls stay within reach when screen height allows. Wide screens bring the title and controls together in one row. Choose <strong>Clear All</strong> to restore the full list with the newest notes first.</p>
<p>When AI is available, editors and administrators can select the sparkle icon on a profile to generate an <strong>AI Connection Briefing</strong>. Check the giving history, dates and personal details against the original records. Choose <strong>Copy to Clipboard</strong> to reuse the text or <strong>Save as Note</strong> to share it with everyone who can read this connection’s notes.</p>
HTML],
            ['subscription-status', 'Subscription Status, Archive, and Delete', <<<'HTML'
<p>Check <strong>Subscription Status</strong> for email permission. An active record, tag or group membership alone does not give permission to send.</p>
<div class="manual-table-wrap"><table class="data-table"><caption>Audience member email statuses</caption><thead><tr><th scope="col">Status</th><th scope="col">What It Means</th><th scope="col">Email Eligibility and Next Steps</th></tr></thead><tbody>
<tr><th scope="row"><strong>Subscribed</strong></th><td>Permission to receive campaign email has been recorded.</td><td>May receive campaigns and automation emails when active, selected, and otherwise eligible. This status does not guarantee delivery.</td></tr>
<tr><th scope="row"><strong>Unsubscribed</strong></th><td>The person has opted out of campaign email, or the record was explicitly marked unsubscribed.</td><td>Excluded from campaign email. A public signup must complete a fresh email confirmation before this address can rejoin, even on a single opt-in form.</td></tr>
<tr><th scope="row"><strong>Non-Subscribed</strong></th><td>The audience record exists, but permission to receive campaign email has not been obtained or recorded. This is different from an opt-out.</td><td>Excluded from campaign email. Obtain and record permission, or have the person subscribe through a signup form, before treating them as subscribed.</td></tr>
<tr><th scope="row"><strong>No Email Address</strong></th><td>The donor has a Connection and no usable email address. Select this count in Connections to see these donors.</td><td>Email delivery is unavailable. Adding an address changes the status to Non-Subscribed. Sending campaigns still requires permission.</td></tr>
<tr><th scope="row"><strong>Cleaned</strong></th><td>The address has been identified as invalid or undeliverable, such as after a permanent bounce.</td><td>Excluded from campaign email. An Editor or Admin can restore the same address in the profile’s Subscription Status dialog by confirming Email Subscription Consent, or use bulk Subscribe for other cleaned addresses that do not require individual verification. Both require a Permission Record explaining the permission and reason for retrying, saved to each connection’s activity. Resubscribing starts a new count toward the hard bounce threshold in Audience Settings: 1 through 5, with 1 as the default. Review the sender-reputation caution in Audience Settings and Bounce Cleaning before restoring an address.</td></tr>
</tbody></table></div>
<p><strong>Pending</strong> is an additional confirmation state: a double opt-in signup is awaiting email confirmation and is not yet subscribed. Imports and repeated signups do not restore a cleaned address. Editors and Admins can restore cleaned connections with recorded permission. Flagged addresses require individual verification in Subscription Status, even after choosing Keep Cleaned.</p>
<p><strong>Non-subscribed versus Unsubscribed:</strong> both are excluded from campaign email, but Non-subscribed means permission is missing, while Unsubscribed records an opt-out. Importing a record or adding a tag does not supply missing permission.</p>
<p>Archiving removes a connection from the active audience view while retaining its record and email status. Find it under <strong>Archived connections</strong> to review or restore it. Restoring a record does not create new consent or clear an email suppression.</p>
<p>Administrators can enable <strong>Automatically Archive Connections on Unsubscribe</strong> in <strong>Audience Settings</strong>. This moves future unsubscribes to Archived Connections and keeps their opt-out and Activity history.</p>
<p>Permanent deletion is different from unsubscribing and requires an administrator, a recent <strong>Admin Unlock</strong>, and the requested typed confirmation. Use <strong>Unsubscribe</strong> to honor an opt-out.</p>
<p>A permanently deleted address can subscribe again through a published signup form. The recipient must confirm a fresh email, even when the form normally uses single opt-in. This creates a new connection without recovering erased profile data. Imports remain blocked for that address, including after the recipient confirms.</p>
HTML],
            ['import-connections', 'Import Connections', <<<'HTML'
<ol><li>Choose <strong>Add connections → Import connections</strong> and upload a file accepted by the import screen.</li><li>Map columns to email, names, custom fields, groups, or tags. Inspect the preview instead of relying only on column names.</li><li>Review subscription status, existing-record handling, and the target tags or groups. Confirm that the source supports the intended email permissions.</li><li>Start the import. Follow its progress in the job view or <strong>Import history</strong>.</li><li>Read the completion summary and row errors. Correct rejected data and verify a few imported profiles before using the audience in a campaign.</li></ol>
<p>A queued or partially processed job is not a completed import. Use the available job controls to resume or cancel as appropriate. <strong>Undo Import</strong> is a protected operation that archives newly created connections that have not changed afterward. It does not revert updates to existing connections or remove their imported donations. Review the job and individual giving histories before correcting an import.</p>
HTML],
            ['import-tags', 'Create and Select Tags During an Import', <<<'HTML'
<ol><li>In the import wizard, open the <strong>Tag</strong> step. Search the existing tags and select the labels and group choices needed for this import.</li><li>To add a label without leaving the wizard, choose <strong>Create Tag</strong>, enter its <strong>Tag Name</strong>, and confirm <strong>Create Tag</strong> in the dialog.</li><li>The created tag is selected automatically. Review the selected tags before continuing to <strong>Match</strong>; your other tag and group selections remain available.</li></ol>
<p>Creating a tag saves the audience label immediately; the import applies assignments when it processes the applicable connection details. Canceling the dialog does not create a tag. If creation fails, correct the displayed error and try again. An archived tag must be restored from <strong>Audience → Tags → Archived</strong> before it can be assigned.</p>
HTML],
            ['import-donations', 'Import Completed Donations', <<<'HTML'
<p>If Subsplash manages this audience’s giving history, use <strong>Audience → Subsplash Sync</strong> instead. Donation entry, editing, deletion, and donation imports are disabled, including while scheduled sync is paused. Contact-only imports remain available.</p>
<p>Use <strong>Add connections → Import connections</strong> to upload or paste a table with an email address and one donation per row. Repeated email addresses can carry multiple gifts for the same connection. Review the source file and only import completed donations.</p>
<ol><li>In <strong>Organize</strong>, decide whether to <strong>Update Existing Connections</strong>. Mapped donations can still be added to matching existing connections when this is unchecked. Connection details for repeated emails are reconciled once, while donations are processed for every row.</li><li>In <strong>Match Your Columns</strong>, map the email address, <strong>Donation Date / Timestamp</strong>, and <strong>Donation Amount (USD)</strong>. Map <strong>Donation Time (Separate Column)</strong> if the time is in its own column.</li><li>Map <strong>Donation Status</strong> when provided. Imports count <strong>Paid</strong>, <strong>Batched</strong>, and <strong>Transfer Pending</strong> gifts. A <strong>Pending</strong> payment is still processing and is skipped. If no status column is mapped, check <strong>If No Status Is Mapped, I Confirm All Gifts Are Paid, Batched, or Transfer Pending</strong>.</li><li>Choose <strong>Donation Time Zone</strong> for dates and times without an explicit UTC offset. Dates accept <code>YYYY-MM-DD</code> or <code>MM/DD/YYYY</code>; a date without a time uses midnight. A timestamp with its own offset identifies the instant independently of the selected zone.</li><li>Review the new-connection subscription status, consent, mappings, and donation settings before starting the import. Read the job results and row errors, then check several connections' Giving History and All-Time Giving totals.</li></ol>
<p>For exports containing <strong>Transaction Date</strong> and <strong>Net Amount</strong>, the wizard suggests Net Amount for the donation, Transaction Date for its date, Transaction Timestamp for a separate time when present, and Status for donation status. Gross Amount, Fee, Transfer ID, and Transfer Date are left as <strong>Do Not Import</strong>. Verify these suggestions against your file; you can change them before importing.</p>
<p>Amounts must be positive USD values with up to two decimal places; dollar signs and correctly grouped thousands separators are accepted. A matching date, time, and amount counts only once per connection, including across imports. Invalid donation data produces a row error. Skipping a donation because of its status does not necessarily skip that row's connection details.</p>
<p>Donation imports preserve every existing connection's subscription status and archived state. A gift does not grant permission to send email. The subscription choice in the wizard applies to newly created connections; choose it from actual consent.</p>
HTML],
            ['subsplash-sync', 'Scheduled Subsplash Giving Sync', <<<'HTML'
<p>Editors, Admins and Superadmins can open <strong>Audience → Subsplash Sync</strong> to see donations for the last 90 calendar days. The bars show daily counts on the left scale. The line shows daily totals after fees in USD on the right scale. Hover over a bar, tap it or use the arrow keys for exact figures. Today’s bar includes gifts made so far. Expand <strong>How Donations Are Counted</strong> or <strong>How Donors Are Matched</strong> for details.</p>
<p><strong>API Activity</strong> shows 24 hours of requests, including sign-ins. Hover over a bar, tap it or use the arrow keys to see that hour’s request count, average response time, failures, rate limits and retries. One request can retrieve many donations or none. Quiet hours are normal between syncs.</p>
<p><strong>Last Completed Sync</strong> shows new and updated donations, profiles refreshed, exclusions and skipped or unmatched gifts. Reload the page to see the latest totals. Reviewers cannot open this page. The Test Account uses sample donations and makes no live requests.</p>
<p>Only Admins and Superadmins outside the Test Account can set up Subsplash API access under <strong>Connect Subsplash Giving</strong>, run a sync or view individual skipped donations. Open <strong>Skipped Donation Details</strong> to search by donation ID or reason. <strong>Export CSV</strong> includes every matching row. Correct source data in Subsplash. MessageMonkey reads giving records and donor profiles without changing them in Subsplash.</p>
<p>Request API access from your Subsplash Client Success Manager. Their current contact details appear on your Subsplash Dashboard Home page. Ask for read-only Giving and People access, your Organization Key, and OAuth Client ID and Client Secret, and confirm any plan requirements, costs, rate limits, and permitted sync frequency. The developer documentation access form does not issue credentials. See the <a href="https://support.subsplash.com/en/articles/11610463-subsplash-api">Subsplash API access guidance</a>.</p>
<ol><li>Enter your Subsplash <strong>Organization Key</strong>, <strong>Client ID</strong>, and <strong>Client Secret</strong>, then choose <strong>Save Settings</strong>. Obtain API credentials with Giving and People read access from Subsplash. Credentials belong in this page, never in source files or a repository.</li><li>Choose <strong>Test Connection</strong>, then <strong>Refresh Status</strong>. A successful test shows <strong>Connection verified</strong>, confirms Giving and People read access, and records <strong>Connection Verified At</strong>. <strong>Schedule off</strong> means scheduled sync has not been enabled; testing alone does not start a sync. A test in progress or a failed test has its own status.</li><li>Before the first sync, create and download a verified <strong>Database Backup</strong>, retaining its encryption password. Return in the same signed-in session. The primary account requires a Superadmin for Database Backup. A restore-verified recovery backup recorded by your operator also satisfies this requirement. The backup must be less than 24 hours old.</li><li>Confirm replacement of existing MessageMonkey donation history, select a <strong>Sync Schedule</strong>, check <strong>Enable Scheduled Sync</strong>, and save with <strong>Admin Unlock</strong>. The complete first download is validated before history is replaced. A failed or incomplete download leaves existing history intact.</li><li>Use <strong>Sync Now</strong> for an earlier refresh. Check <strong>Last Successful Sync</strong>, <strong>Next Run or Retry</strong>, counts, and any <strong>Skipped Donation Details</strong> after the sync completes. A spinner and progress bar beside <strong>Sync Activity</strong> show donation and donor-profile download counts. Status updates automatically while the page is visible; after measuring download speed, an approximate time remaining for the current step appears. The final validation and saving step has no fixed time estimate. <strong>Refresh Status</strong> also updates the result without clearing the settings form. Skipped records are informational and require no action in MessageMonkey; expand their details only if you want to review why they were excluded.</li></ol>
<p>The first sync downloads the full donation history, including hidden gifts. Later runs download new or changed donations from the last successful checkpoint. They still refresh donor profiles in batches, so independent changes to contact information are picked up. A full history refresh runs daily to catch removed records; upgrading from an older sync also starts with one full refresh. Downloads are validated before history is refreshed together. A failed run retains the previous history and checkpoint for its retry. Giving History includes <strong>Paid</strong>, <strong>Batched</strong>, and <strong>Transfer Pending</strong> gifts with positive net amounts in USD. Only the Giving Dashboard includes pending ACH payments. Failed, disputed, deleted, and fully or partially refunded gifts are excluded. Each Subsplash gift ID counts once, even when a transfer becomes Paid. Separate IDs count separately even if dates and amounts match.</p>
<p>MessageMonkey first matches a donor by email when available. Later syncs use the Subsplash profile ID, so changing an email in Subsplash does not create a second Connection or move past gifts. A donor with a posted gift or a schedule and no valid email gets a separate <strong>No Email Address</strong> Connection. A shared name alone never links donors.</p>
<p>Each sync updates first and last names, primary phone numbers and mailing addresses, even when there are no new gifts. Make lasting corrections in Subsplash because the next sync can replace local edits. Blank or invalid fields leave saved details intact. An incomplete address cannot replace one that has more location details. MessageMonkey creates a phone or address field if needed. Pending ACH payments alone never create or update a Connection.</p>
<p>The sync keeps existing email addresses, subscription permissions and archive status. It can fill an empty email field when the new address is valid, unique and has never been permanently deleted. New addresses start as <strong>Non-Subscribed</strong>. A donation never provides email consent.</p>
<p>Admins and Superadmins can check <strong>Last Completed Sync → Review Connection Details</strong> for email differences and conflicting profiles. If multiple Subsplash profiles share a Connection and disagree, the sync leaves its details unchanged. Open the linked Connection and compare it with Subsplash. Before changing an email in <strong>Subscription Status</strong>, verify the address and record fresh consent to subscribe it. The next successful sync refreshes this list.</p>
<p>MessageMonkey checks donor names and email addresses on gifts as well as in Subsplash People. If the details later disappear, MessageMonkey keeps the established Connection, saved details, email preferences and gift links. Anonymous gifts do not create Connections. Permanently deleted MessageMonkey Connections stay deleted. If the donor signs up again and confirms the same email address, the next sync can link past gifts to the new Connection. Check <strong>Skipped Donation Details</strong> for unresolved profiles, including new profiles that claim the same proposed email as an existing donor. Correct the source information in Subsplash and sync again.</p>
<p>The Client Secret is encrypted in the account database and never displayed again. After saving, its field shows one solid circle per character. Leave the field unchanged to keep the saved secret, or enter its replacement. Changing the Client ID requires its matching secret. Schedule changes preserve the successful connection test; changing credentials requires a new test. Settings are account-specific; the organization cannot be changed after the first successful sync.</p>
<p>To pause downloads, clear <strong>Enable Scheduled Sync</strong> and save. The last successful giving history remains available and managed by Subsplash while paused. Make financial corrections in Subsplash. A rate limit or failed request schedules a retry and displays a safe error without exposing credentials. If no donations can be assigned during the first replacement, existing history is retained.</p>
HTML],
            ['export-connections', 'Export Connections and Job History', <<<'HTML'
<p>Editors and administrators can export permitted data. Set the desired filters, choose the export scope, and confirm whether the export contains selected connections or the complete matching set. A single connection also has an Export action on its profile.</p>
<p>The individual profile export includes its donations, with USD currency and UTC donation timestamps, alongside profile information, notes, and activity. The exported times can differ from the same instants shown in your profile time zone.</p>
<p>Open <strong>Export history</strong> from the audience menu to review progress and download completed jobs. Check the file contents and any included supporting files before sharing them. Keep exports only where the people receiving them are allowed to access the audience data.</p>
HTML],
        ],
    ],
    [
        'id'=>'organization', 'title'=>'Tags, Groups, Fields, and Segments',
        'summary'=>'Choose the right way to organize connections and target a message.',
        'links'=>[['Tags', ['view'=>'tags']], ['Groups', ['view'=>'groups']], ['Fields and Merge Tags', ['view'=>'fields']], ['Segments', ['view'=>'segments']]],
        'topics'=>[
            ['list-context', 'Switch Between Active and Archived Lists', <<<'HTML'
<p>On <strong>Tags</strong>, <strong>Segments</strong> and <strong>Groups</strong>, choose <strong>Active</strong> or <strong>Archived</strong> beside the page title. The highlighted choice tells you which list you are viewing. The number beside it counts items in that list.</p>
<p>For example, <strong>Archived</strong> beside the Tags title shows archived tags. The Archived count in a tag’s row opens archived connections with that tag. Switching lists leaves your records unchanged.</p>
HTML],
            ['tags', 'Tags: Internal Labels', <<<'HTML'
<p>Use <strong>Audience → Tags</strong> to create internal labels. Select a tag’s <strong>Active</strong> or <strong>Archived</strong> count to open that filtered connection list. Sort by <strong>Tag Name</strong>, <strong>Active</strong>, <strong>Archived</strong>, or <strong>Created</strong>. Apply tags from a profile, the connection list, or an import. Removing a tag from a connection changes only that assignment.</p>
<p>Archived tags retain existing assignments and saved filters but cannot be assigned anew until restored. Find them in <strong>Archived</strong>.</p>
HTML],
            ['bulk-tag', 'Create and Apply a Tag to Several Connections', <<<'HTML'
<ol>
<li>In <strong>Audience</strong>, select the connections and choose <strong>Actions</strong>. Check the count in <strong>Update Selected Connections</strong>. Choose <strong>Add Tag</strong>.</li>
<li>Select an existing tag or choose <strong>+ New Tag</strong> and enter a name of up to 100 characters. Choose <strong>Create &amp; Apply Tag</strong> to start the update. Other tags stay in place.</li>
<li>If the name matches an active tag, even with different capitalization, choose <strong>Apply Existing Tag</strong> to reuse it. Restore an archived tag before assigning it again.</li>
</ol>
<p>To work from email addresses, choose <strong>Audience → Tags → Bulk Tag</strong>. Choose <strong>Add Tag</strong>, pick or name the tag and paste one address per line. This updates existing connections. <strong>Remove Tag</strong> removes just the selected assignment.</p>
HTML],
            ['groups-fields', 'Groups and Profile Fields', <<<'HTML'
<p>Groups collect related choices that can appear on signup or preferences forms. Set the display type and options to fit the question. Archived groups keep existing selections but cannot be selected anew until restored.</p>
<p>Fields store structured values and merge tags. In <strong>Fields and merge tags</strong>, set each type, required setting, public visibility, and default. Removing an option can change existing data. Preview personalization with blank optional values.</p>
HTML],
            ['segments', 'Segments: Reusable Audience Rules', <<<'HTML'
<ol><li>Open <strong>Audience → Segments</strong> and create a segment.</li><li>Add profile, membership, activity, or engagement rules; choose <strong>all</strong> or <strong>any</strong> matching and review the count.</li><li>Save with a useful name, then use it when selecting a campaign audience.</li></ol>
<p>The <strong>Active</strong> and <strong>Archived</strong> columns count matching connections in each state. Select a count to open those connections. Sort by either count, <strong>Segment Name</strong>, or <strong>Last Modified</strong>. The Active and Archived tabs refer to the segments themselves. Use the <strong>Email Complaint</strong> rule under <strong>Email Engagement</strong> to identify connections with a recorded complaint. A matching connection still must meet consent and delivery requirements to receive email.</p>
<p>To find people from a specific campaign delivery, choose <strong>Email Engagement → Email Report</strong>. Select an event such as <strong>Observed Clicks</strong> and check the delivery number next to the campaign name. You can also start from that card in <strong>View Report</strong> and choose <strong>Save as Segment</strong> in Connections.</p>
<p>Membership can change, and recipient eligibility still applies at send time. Archived segments retain their rules and existing references but cannot be used for new targeting until restored from <strong>Archived</strong>.</p>
HTML],
            ['giving-segments', 'Build Segments with Giving Rules', <<<'HTML'
<ol><li>In <strong>Audience → Segments</strong>, create or edit a segment and add a <strong>Giving</strong> rule.</li><li>Choose a measure and comparison. Enter the requested amount, count, method or dates.</li><li>Set both dates and the <strong>Time Zone</strong>, or choose <strong>Last Number of Days</strong> and enter the day count.</li><li>Combine rules with <strong>all</strong> or <strong>any</strong>. Check the matches, then name and save the segment.</li></ol>
<div class="manual-table-wrap"><table class="data-table"><caption>Giving rule choices</caption><thead><tr><th scope="col">Rule</th><th scope="col">What It Measures</th></tr></thead><tbody>
<tr><th scope="row">Gift Date</th><td>Whether a posted gift falls on the selected date or in the chosen window.</td></tr>
<tr><th scope="row">Gift Activity Including Pending ACH</th><td>Check when a donor gave or skipped a period. The donor groups in Donor Statistics and Appreciation include eligible pending ACH payments.</td></tr>
<tr><th scope="row">Thank You Email Sent Date</th><td>Find connections sent a thank-you during the selected dates.</td></tr>
<tr><th scope="row">Gifts Needing a Thank-You</th><td>Find donors with a posted gift still awaiting thanks. One thank-you covers all earlier gifts, even across dates and approved donor links. Choose gift dates and whether to require fee details.</td></tr>
<tr><th scope="row">Recurring Payment Date</th><td>Find connections with a posted recurring payment in the selected period. Both dates count in the saved time zone. A pending payment or a schedule alone does not qualify.</td></tr>
<tr><th scope="row">Manually Recurring Donors</th><td>Choose a minimum frequency, <strong>As of Date</strong> and time zone. The rule looks at posted one-time gifts through the end of the preceding month. For example, choosing <strong>at least quarterly</strong> also finds monthly donors.</td></tr>
<tr><th scope="row">Gift Payment Method</th><td>Find donors who used a particular method during the chosen period. Choose <strong>Any Method</strong> for all methods or <strong>Unknown</strong> for gifts with no recorded method. <strong>Net</strong> includes all matching gifts. <strong>Gross</strong> requires a recorded gross amount and fee. Both include matching pending ACH payments.</td></tr>
<tr><th scope="row">All-Time Giving (USD)</th><td>The sum of all recorded gifts for the connection.</td></tr>
<tr><th scope="row">Total Given in Period (USD)</th><td>The sum within a Date Range or Last Number of Days.</td></tr>
<tr><th scope="row">Gift Count</th><td>The number of gifts for All Time, a Date Range, or Last Number of Days.</td></tr>
<tr><th scope="row">First Gift Date / Last Gift Date</th><td>The earliest or latest recorded gift, including whether it is more than a specified number of days ago.</td></tr>
<tr><th scope="row">Largest Gift (USD)</th><td>The largest individual gift across the full history.</td></tr>
<tr><th scope="row">Giving Changes</th><td>How the total compares with the previous period of equal length.</td></tr>
<tr><th scope="row">Giving History</th><td>Whether the connection has recorded gifts or has no recorded gifts.</td></tr>
<tr><th scope="row">Recurring Giving</th><td>Find active, paused, canceled or failed schedules. You can also find schedules started or adjusted in the last 30 days, active schedules at least a year old, and repeat donors without an active schedule. Amount changes compare successful syncs. Failed means Subsplash reported an unsuccessful attempt.</td></tr>
</tbody></table></div>
<p>Calendar ranges include both dates in the saved time zone. <strong>Total Given in Period (USD) → is at least → 100</strong> with <strong>Last Number of Days → 30</strong> finds donors who gave $100 or more in the past 30 days. <strong>Giving Changes</strong> compares those 30 days with the previous 30.</p>
<p>Without recorded gifts, totals and counts are zero and gift dates are blank. Choose <strong>Giving History → has no recorded gifts</strong> to find these connections. Imports and corrections can change the results.</p>
<p>Giving rules work in automation entry and exit filters and If/Else conditions. They do not start a flow when a gift arrives. Email consent, archive status and delivery checks still apply.</p>
HTML],
        ],
    ],
    [
        'id'=>'campaigns', 'title'=>'Campaigns and Planning',
        'summary'=>'Move from an idea to a complete email draft and an organized campaign plan.',
        'links'=>[['Campaigns', ['view'=>'campaigns']], ['Campaign Manager', ['view'=>'campaign-manager']]],
        'topics'=>[
            ['campaign-draft', 'Create an Email Draft', <<<'HTML'
<ol><li>Choose <strong>Create Campaign</strong> and select the available email type. Give the draft an internal name you can recognize later.</li><li>Complete the recipient selection, sender details, subject, and preview text. Review any exclusions.</li><li>Choose or create the email content. Save your edits before returning to the campaign checklist.</li><li>Review settings and tracking, preview the email, and send an appropriate test when delivery access allows it.</li><li>Use <strong>Finish later</strong> to return to the campaign list, or continue to the separate send review when the draft is ready.</li></ol>
<p>Under <strong>From</strong>, choose <strong>Edit</strong>. Enter a person or organization in <strong>Name</strong> and check the authorized <strong>Email Address</strong>. The name applies to this campaign and leaves the reply address unchanged. Send a test to check both.</p>
<p>Saving keeps the email as a draft. Sending or scheduling runs a separate readiness check.</p>
HTML],
            ['campaign-list', 'Find, Duplicate, and Archive Campaigns', <<<'HTML'
<p>Open the menu in the date column heading to choose <strong>Date Edited</strong>, <strong>Date Created</strong>, <strong>Send Date</strong> or <strong>Alphabetical</strong>. The check mark shows the current choice. Use the arrow beside the menu to reverse the order.</p>
<p>Search or filter by folder and status, then open a campaign by name. <strong>Sent</strong> emails are locked. Duplicate one to create a new draft and recheck its recipients, dates, sender, links and subject. The original stays unchanged.</p>
<p>Archiving removes a campaign from the active list and keeps its history. Review archived campaigns before restoring or permanently deleting them.</p>
HTML],
            ['campaign-manager', 'Campaign Manager and Touchpoints', <<<'HTML'
<p>In <strong>Campaign Manager</strong>, create a plan and add a touchpoint for each message or activity. Open a touchpoint from the calendar or list to adjust its details.</p>
<p>Check each linked email’s actual send time separately. When an event date changes, review all affected touchpoints and scheduled emails.</p>
HTML],
        ],
    ],
    [
        'id'=>'editor', 'title'=>'Email Templates and the Editor',
        'summary'=>'Build reusable emails and check how the final message will read.',
        'links'=>[['Email Templates', ['view'=>'templates','tab'=>'saved']]],
        'topics'=>[
            ['templates', 'Choose or Save a Template', <<<'HTML'
<p>Open <strong>Campaigns → Email templates</strong> to browse saved designs or start a new one. Choose a starter that fits the message, then replace example text, links, and images. Organize reusable designs with clear names and folders.</p>
<p>Saving a template makes it available for future work; it does not send an email. A campaign using a template still needs its own content review and recipient settings. After changing a reusable template, check an existing campaign directly rather than assuming its draft has changed too.</p>
HTML],
            ['email-editor', 'Edit Content and Design', <<<'HTML'
<ol><li>Select a content block to edit its text, image, button, or other supported content.</li><li>Use the block and style controls for spacing, alignment, colors, and typography. Keep button labels short and descriptive.</li><li>Insert approved files and logos from Content. Add useful image descriptions and check every destination URL.</li><li>Use Undo and Redo to correct recent edits, then Save. Review the saved state before leaving the editor.</li></ol>
<p>To add quotation marks, select the words in a text block and choose <strong>Wrap Selection in Curly Quotes</strong> (“”) on the top toolbar. The button becomes available when you select text. Links and formatting stay in place, and surrounding spaces stay outside the quotes.</p>
<p>Keep essential information in text as well as images. Include a meaningful link label, such as “View the event details”, so the message remains understandable when images are blocked.</p>
<p>When an edit has not been saved, the <strong>Save</strong> button’s outline pulses. Save and wait for the saved state before leaving the designer.</p>
HTML],
            ['donate-block', 'Add a Donate Button', <<<'HTML'
<ol><li>In the email editor, open <strong>Blocks</strong> and choose <strong>Donate</strong>. Select the button in the design and edit <strong>Button Text</strong>.</li><li>Paste the HTTPS address in <strong>Subsplash Giving Link</strong>. To prepare a new destination, choose <strong>Create a Custom Giving Link</strong> and set the fund, suggested amount and frequency in Subsplash. Copy the resulting link back into the editor.</li><li>Choose <strong>Save &amp; Close</strong>, save the email and check the destination in preview. Enable click tracking in campaign settings before sending if you want to measure giving after a click.</li></ol>
<p>Use the Donate block for each giving destination you want to measure. The campaign report recognizes the exact links saved in those blocks. Changing the text of an ordinary button to “Donate” does not register a giving destination.</p>
HTML],
            ['email-preview', 'Preview, Personalization, and Test Email', <<<'HTML'
<p>Review desktop and mobile previews, the plain-text content where available, and the final subject and preview text. Check merge tags with realistic connection values and missing optional values. Confirm dates, names, amounts, contact information, and unsubscribe or preferences links.</p>
<p>Send a test through the provided test-email control when allowed, then inspect the actual received email and click its links. A visual preview does not prove that sender setup or delivery is working. Resolve any test or preflight error before attempting the real send.</p>
HTML],
        ],
    ],
    [
        'id'=>'content', 'title'=>'Content and Brand Kit',
        'summary'=>'Keep images, files, and brand choices ready for consistent messages.',
        'links'=>[['My Files', ['view'=>'content']], ['Brand Kit', ['view'=>'brand']]],
        'topics'=>[
            ['content-library', 'Upload and Organize Files', <<<'HTML'
<p>Open <strong>Content → My files</strong> to upload supported assets and organize them into folders. Choose a descriptive filename and inspect the uploaded result. Search or filter the library when selecting content for an email or form.</p>
<p>When an image-editing control is available, check the crop and dimensions in the destination layout. Avoid embedding important text only inside an image. Before removing a file, consider where it is already used: recipients may open older messages long after they were sent.</p>
HTML],
            ['brand-kit', 'Set Up the Brand Kit', <<<'HTML'
<p>Use <strong>Content → Brand Kit</strong> to manage the logos, colors, and font choices offered by MessageMonkey. Review a logo against both light and dark backgrounds and choose colors with enough contrast for readable text and controls.</p>
<p>Save the brand choices, then inspect them in the email or form you are building. Brand settings help you stay consistent, but each design still needs a preview. Verify the final appearance instead of assuming a brand update has revised every previously saved item.</p>
<p>A newly created email design or form uses the uploaded Brand Kit font for its text styles when one is available. Otherwise it uses <strong>Default font and email fallback</strong>. Review headings, body text, and footer text in the editor; previously saved explicit font choices remain in place.</p>
HTML],
        ],
    ],
    [
        'id'=>'sending', 'title'=>'Delivery, Sending, and Scheduling',
        'summary'=>'Review the audience and schedule, manage delivery, and follow the results.',
        'links'=>[['Campaigns', ['view'=>'campaigns']], ['Email Delivery', ['view'=>'delivery'], 'admin']],
        'topics'=>[
            ['delivery-setup', 'Prepare Email Delivery', <<<'HTML'
<p>An unrestricted administrator configures <strong>Campaigns → Email delivery</strong>. Follow the setup screen for the Amazon SES sending identity, domain authentication, event notifications, and public email links. Complete the displayed verification steps and review readiness results.</p>
<p>Use an address and domain the account is authorized to send from. If verification is pending or a delivery requirement fails, fix that requirement before sending. Inbox receiving sources have their own setup; a working outgoing sender does not by itself establish an inbound route.</p>
<p>When Amazon SES is connected, <strong>Disconnect</strong> requires a recent <strong>Admin Unlock</strong> and confirmation. Disconnecting stops MessageMonkey delivery until a connection is configured again.</p>
HTML],
            ['send-review', 'Send or Schedule a Campaign', <<<'HTML'
<ol><li>Open the campaign and check the audience filters and exclusions, sender, reply address, subject, and content.</li><li>Preview and test the email. Resolve any blockers.</li><li>Choose <strong>Send</strong> or <strong>Schedule</strong>. Under <strong>To</strong>, choose <strong>Preview Your Recipients</strong> to see who qualifies now. A large preview shows the first 100 connections and the full count.</li><li>For a scheduled email, check the date, time, and time zone. Confirm and wait for the delivery page before leaving.</li></ol>
<p>Sending requires an unrestricted editor or administrator, suitable account security access, and successful readiness checks. A saved draft or planning touchpoint is not a scheduled send.</p>
<p><strong>Send Now</strong> saves the recipient list when you confirm. <strong>Schedule</strong> saves the email and audience filters. When delivery begins, MessageMonkey selects the subscribers who match those filters, including new subscribers. Anyone who has left the selected audience is excluded. With Timewarp, the list is set when the first eligible recipient is due, and each recipient’s email follows their local schedule.</p>
HTML],
            ['cancel-schedule', 'Cancel a Scheduled Email and Return It to Draft', <<<'HTML'
<p>In <strong>Campaigns</strong>, open the scheduled email and choose <strong>View Delivery</strong>. Choose <strong>Cancel Remaining Delivery</strong>, then confirm with <strong>Cancel Delivery</strong>. If delivery has not started, the campaign returns to <strong>Draft</strong>. Choose <strong>Edit Email and Reschedule</strong> to make changes or set a new send time.</p>
<p><strong>Pause</strong> holds the delivery for later. If sending has already started, cancellation stops the remaining email. Messages already accepted by the provider cannot be recalled.</p>
HTML],
            ['email-report', 'Read the Email Report', <<<'HTML'
<p>In <strong>Campaigns</strong>, select <strong>View Report</strong> for a sent email. In <strong>Email Report</strong>, start with <strong>Delivery Receipts</strong>. The large number counts confirmed deliveries. The smaller number shows how many messages are still awaiting a receipt. A missing receipt alone does not mean delivery failed.</p>
<p>Each of the other seven cards divides its message count by <strong>Delivery Receipts</strong>. In this example, 7 of 11 delivered messages had an observed open (<strong>63.64%</strong>). A dash appears until the first receipt arrives. The Email Dashboard can show different rates because it uses accepted messages less recorded bounces and rejections for open and click rates.</p>
<ul>
<li><strong>Observed Opens</strong> and <strong>Observed Clicks</strong> count each message once per card. A click also counts as an open. Known bots are excluded. Image blocking and privacy tools can affect tracking.</li>
<li><strong>Bounced</strong> and <strong>Rejected</strong> record delivery failures. <strong>Delayed</strong> means the provider reported a delay. A delayed message can still arrive.</li>
<li><strong>Complaints</strong> and <strong>Unsubscribed</strong> count messages linked to a complaint or unsubscribe. A message can appear on more than one card, so do not add the percentages.</li>
</ul>
HTML],
            ['email-report-connections', 'Find Connections from an Email Report', <<<'HTML'
<ol>
<li>Select any of the eight cards to open <strong>Connections</strong> in a new tab. Check the event, campaign and delivery number above the list. For example, <strong>Observed Opens</strong> shows who opened or clicked that email.</li>
<li>The list includes matching active and archived connections, including people who have never donated. The card counts messages. The list shows each matching connection once.</li>
<li>Choose <strong>Donors Only</strong> to keep people with a posted gift at any time, even before the campaign. Choose <strong>Show All Matches</strong> to return to everyone matching that event.</li>
</ol>
<p>Use <strong>Edit Filters</strong> to refine the list or <strong>Save as Segment</strong> to reuse the filters. Saving a segment leaves subscription and archive status unchanged.</p>
HTML],
            ['campaign-giving', 'Giving Response for a Sent Campaign', <<<'HTML'
<p>Editors and administrators can open <strong>Campaigns</strong>, select <strong>View Report</strong> for a sent campaign and find <strong>Giving Response</strong>. The default is seven days. Choose 24 hours or 3, 7, 14 or 30 days in <strong>Attribution Window</strong>. A pulsing <strong>Apply</strong> button marks a pending change. Select it to refresh the figures.</p>
<ul><li><strong>After Delivery</strong> starts at confirmed delivery to each recipient. Net per Delivered Email divides the net amount by the number of delivered messages.</li><li><strong>After Any Click</strong> uses tracked clicks. The click-to-donation rate is the percentage of unique clickers who gave within the window.</li><li><strong>After a Donate Link Click</strong> appears for campaigns with a Donate destination. It considers clicks on those exact links. Without tracking, the report has no click evidence.</li></ul>
<p>Each gift counts once per column, even after several clicks. In this example, the same $25 gift appears in both click columns and is part of the $175 after delivery. Read the columns separately. Timing alone cannot establish why someone gave.</p>
<p>Known bots, bounces and rejected messages are excluded. First-time donors made their first recorded gift in the window. New recurring donors are counted by the start of a synced commitment. A dash means the measure is unavailable.</p>
HTML],
            ['delivery-results', 'Understand Delivery and Suppression', <<<'HTML'
<p><strong>Queued</strong> means work is waiting to be processed. Provider acceptance is different from confirmed delivery. Delivery events can include delivered messages, bounces, complaints, and other failures. Read the campaign’s delivery details to understand which stage has been reached.</p>
<p>Unsubscribed, cleaned, archived, or suppressed connections may be excluded from a send. Do not change status simply to force delivery. Investigate the reason, correct bad data when appropriate, and obtain valid permission where needed.</p>
<p>If sending appears stalled, check the current delivery state and error details before retrying. A repeat confirmation or a duplicate campaign can create a second send; first establish what the original operation actually did.</p>
<p><strong>Uncertain</strong> means the provider may have accepted a message but no confirmation was recorded. After investigating, an administrator can choose <strong>Review Uncertain Sends</strong> on the campaign delivery page and confirm <strong>Mark Reviewed — Outcome Unknown</strong>. This records who reviewed the attempts and when, and clears their queue alerts. It does not resend messages or mark them cancelled or delivered. New uncertain attempts still require review, and a later verified receipt can resolve a reviewed outcome.</p>
<p>The progress bar shows the percentage of recipients processed, including skipped, failed and cancelled attempts. Check <strong>Delivery Receipts</strong> for confirmed deliveries. <strong>Messages/sec</strong> counts the messages Amazon SES accepted for this campaign in the last 60 seconds and divides by 60. For example, 300 acceptances in that window give an average of 5 messages per second.</p>
<p>The delivery page refreshes every 20 seconds. Choose <strong>Refresh Status</strong> for an immediate update.</p>
HTML],
        ],
    ],
    [
        'id'=>'automations', 'title'=>'Automations',
        'summary'=>'Build a flow, review its rules, and monitor what happens to enrolled connections.',
        'links'=>[['Automations', ['view'=>'automations']], ['Flow Templates', ['view'=>'flow-templates']]],
        'topics'=>[
            ['build-flow', 'Create and Review a Flow', <<<'HTML'
<ol><li>Open <strong>Automations</strong> and choose a flow template or <strong>Build from scratch</strong>.</li><li>Configure the entry trigger and the available conditions, delays, and actions. Read each step’s description; a template still needs your account’s choices.</li><li>Review every email and recipient condition. Check for missing values, unintended branches, and delays that do not fit the intended timing.</li><li>Save the flow, choose <strong>Continue</strong>, and resolve the validation issues before turning it on.</li></ol>
<p>While editing a draft or paused flow with <strong>Rules &amp; Actions</strong> open, the outline of the selected map card pulses to match the rule or action shown in the editing column. When editing the starting point, all of its trigger cards are outlined together. With reduced motion enabled, the outline stays steady.</p>
<p>Use <strong>Reports Email as Spam</strong> to begin a flow when MessageMonkey records an email complaint. For example, add an internal follow-up tag for review. Email suppression continues to apply to the connection.</p>
<p>Keep a new flow in draft while reviewing it. Activating an email automation can lead to real sends when its trigger and conditions are met.</p>
HTML],
            ['giving-trigger', 'Start a Flow with a Giving Event', <<<'HTML'
<p>In <strong>Automations</strong>, open a draft flow and choose its <strong>Starting Point</strong>. Giving events are starting triggers. To branch within a flow, use giving conditions in a <strong>Conditional Split</strong>. Saving a draft leaves the automation inactive.</p>
<ul><li><strong>Donation Received</strong> accepts any qualifying new gift. <strong>First Donation Received</strong> requires the connection’s first recorded gift.</li><li><strong>Donation Above an Amount</strong> requires a net gift strictly over the USD threshold. <strong>Lifetime Giving Milestone Reached</strong> requires a gift that takes lifetime giving from below the threshold to at least that amount.</li><li><strong>Donation to a Fund</strong> matches a selected published Subsplash fund or sub-fund, including an allocation in a split gift.</li><li><strong>Giving Resumes After a Gap</strong> waits for another gift. <strong>Days Since Last Donation</strong> uses elapsed days without a gift. Set a gap of 1 to 3,650 days. Choose the local time for the elapsed-days trigger or <strong>First Gift Anniversary</strong>.</li><li><strong>Recurring Giving Starts</strong> and <strong>Recurring Giving Canceled</strong> use synced schedule changes.</li></ul>
<p>Review entry filters, repeat settings and email consent before activating. New manual or synced gifts can qualify after activation. Imports do not start flows. A gift matching several starting triggers enters only once. Only subscribed connections can receive email.</p>
HTML],
            ['pause-flow', 'Pause, Edit, and Resume', <<<'HTML'
<p>An active flow offers <strong>Pause &amp; Edit</strong>. Pausing keeps connections’ positions while you review the flow. Save the changes, review them, and use <strong>Turn back on</strong> when ready.</p>
<p>Inspect the flow’s history and affected steps before changing timing or branching. Do not assume that a saved edit has already resumed a paused flow, or that it rewrites messages that have already been sent.</p>
HTML],
            ['flow-results', 'Results and Flow Lifecycle', <<<'HTML'
<p>In the automation list, <strong>Results</strong> appears before <strong>Edit</strong>. Use Results to review the flow’s reported activity and execution outcomes. Investigate failed or waiting steps in context rather than treating every enrolled connection as a delivered email.</p>
<p>To rename an automation, select <strong>Rename</strong> in its row, enter the new flow name, and select <strong>Save name</strong>. An active flow keeps running, and enrolled connections keep their places.</p>
<p>In <strong>Report</strong>, <strong>Step analysis</strong> shows waiting, completed, skipped, and needs-attention counts for each step. Select a step to filter <strong>Connection activity</strong>, or use its status and step filters together. Open a connection's activity row to inspect its path and any error before retrying or removing it from the flow.</p>
<p>Archive a flow when it is no longer needed in the active list. Restoring an archived flow returns it as a draft so it can be reviewed before activation. Permanent deletion is a separate protected action. A duplicate also needs its own review before use.</p>
HTML],
        ],
    ],
    [
        'id'=>'forms', 'title'=>'Forms, Surveys, and Preferences',
        'summary'=>'Collect signups, gather feedback, and let connections manage their choices.',
        'links'=>[['Forms', ['view'=>'forms']], ['Landing Pages', ['view'=>'landing-pages']], ['Surveys', ['view'=>'surveys']], ['Subscriber Preferences', ['view'=>'preferences']]],
        'topics'=>[
            ['publish-form', 'Build and Publish a Signup Form', <<<'HTML'
<ol><li>Open <strong>Forms</strong> and choose the supported form type, such as hosted, embedded, or popup. Landing pages are available under Campaigns.</li><li>Edit the fields, wording, styling, success message, and settings. Request only information you need and make the subscription purpose clear.</li><li>Preview the form on desktop and mobile. Test required fields, validation, and the completion experience.</li><li>Publish when ready, then use the public link or supplied embed instructions. Check the published version from the place where visitors will find it.</li></ol>
<p>Saving a draft does not publish it. If confirmation or double opt-in is enabled, test the confirmation email and follow-up step too. A new pending connection shows the tags configured on the published form as soon as its record is created. It remains <strong>Pending</strong> until the recipient confirms. Existing connections keep their current memberships while a new confirmation is pending. Review both the tag list and the email status before targeting a campaign.</p>
<p>For a hosted form or landing page, open the published link in a tall desktop window and on a phone. The public page background fills the browser window even when the content is short. In the editor, use the field list to choose and reorder fields. <strong>More actions</strong> offers pause, duplicate, and archive controls. A public Address field begins with <strong>Address Line 1</strong>, followed by its other address inputs; it does not add a separate Address heading above them.</p>
HTML],
            ['survey-results', 'Create Surveys and Review Results', <<<'HTML'
<p>On <strong>Surveys</strong> and <strong>Preferences</strong>, use the <strong>Active</strong> and <strong>Archived</strong> counts in the title bar to switch lists. The highlighted count identifies the current list. Changing lists keeps your search and returns to the first page.</p>
<p>Open <strong>Audience → Surveys</strong>, choose a starting point, and edit the questions and answer choices. Preview the complete survey before publishing and sharing its public link. Check whether the questions collect the information you actually need.</p>
<p>Forms and Surveys place the <strong>Results</strong> action before <strong>Edit</strong>. Open Results to inspect the available submissions, counts, and charts. Apply the report filters and date range before interpreting totals. Export controls require the appropriate role.</p>
<p>A form visit, a submission, and a confirmed signup are different events. Use the metric label and the resource’s settings to understand what a result represents.</p>
HTML],
            ['preferences', 'Subscriber Preferences and Unsubscribe', <<<'HTML'
<p><strong>Audience → Subscriber preferences</strong> controls the experience for updating the choices exposed to connections. Review the fields and groups presented there, then test the experience using a representative connection.</p>
<p>Changing preferences is different from unsubscribing. Keep the unsubscribe path available and understandable. Use the supported personalized links in messages rather than copying one person’s private preferences URL into a campaign for everyone.</p>
<p>Archive an unused form or survey to remove it from active work while preserving its results. Restoring a resource as a draft lets you review its content and settings before publishing again.</p>
HTML],
        ],
    ],
    [
        'id'=>'inbox', 'title'=>'Inbox Conversations',
        'summary'=>'Find a reply, share an email with your team, assign follow-up and manage conversations.',
        'links'=>[['Inbox', ['view'=>'inbox'], 'manage']],
        'topics'=>[
            ['inbox-setup', 'Find a Conversation and Check Its Source', <<<'HTML'
<p>Use <strong>Inbox</strong> for audience conversations. To file email about an engagement, inquiry, organization, or contact, select the MOED logo and open <strong>Work → Mailroom</strong>.</p>
<p>Editors and administrators can open <strong>Audience → Inbox</strong> or press <kbd>Command + Shift + I</kbd> on a Mac. Start in <strong>To Do</strong>. To find a message, choose a folder, source or label, then use <strong>Search Messages</strong>. Turn off <strong>Unread Only</strong> and choose <strong>Clear All</strong> to broaden the search. Check <strong>Trash</strong> separately.</p>
<p>Each card shows the latest activity date, local time and time zone, a message count and the source at lower right. Select a card to read the conversation. <strong>Newest First</strong> and <strong>Oldest First</strong> sort the list. The history always starts with the newest message. The list and history have separate page controls. Choose up to 200 items per page.</p>
<p><strong>View Connection</strong> opens the linked profile in a new tab. Return to the Inbox tab to continue with the same conversation, filters and unsent text. In <strong>Needs Review</strong>, check the sender’s identity before using <strong>Review Sender</strong> to link a connection. Linking a profile does not verify the sender or change email permissions.</p>
HTML],
            ['inbox-routing', 'Set Up and Check Automatic Reply Tracking', <<<'HTML'
<p>An unrestricted administrator can open <strong>Inbox → Manage Sources</strong>, check <strong>Email Routing</strong> and complete the requested external test. Check outgoing delivery separately. Enable <strong>Connect Email Replies</strong> for campaigns and automations, or turn on tracking for an individual campaign.</p>
<p>For accounts using Proton Mail, open <strong>Set Up Automatic Reply Tracking</strong>. Create the <strong>MessageMonkey Replies</strong> label in Proton. Under <strong>Settings → All settings → Filters</strong>, install or replace the Sieve filter shown in Manage Sources for new mail. Keep the separate <strong>MOED Correspondence</strong> label for manual filing.</p>
<p>The Bridge checks for replies every 30 seconds by default. If a mail app omits the tracking reference, a direct reply can still match when the authenticated sender and the original Amazon SES delivery ID identify exactly one tracked delivery to that connection. A Proton label alone is insufficient. Conflicting or ambiguous matches stay out of Inbox.</p>
<p>A verified incoming reply brings the conversation back to <strong>To Do</strong>, even from <strong>Done</strong> or <strong>Trash</strong>. Verified replies to the same newsletter delivery share a conversation. If a reply is missing, refresh the list, check the filters and ask an administrator to check the latest successful poll in Manage Sources.</p>
<p>If SPF passes and DMARC returns <strong>none</strong>, check <strong>Inbox → Needs Review</strong>. A suggested connection appears when the address, original delivery ID and campaign tracking reference all match. Review the name, address, campaign and message. Choose <strong>Confirm &amp; Link</strong> to file the reply on that profile and move it to <strong>To Do</strong>. The sender remains unverified. Linking sends no email and leaves subscription preferences unchanged.</p>
HTML],
            ['inbox-proton', 'File Personal Correspondence from Proton Mail', <<<'HTML'
<p>For a message that tracking could not match, apply <strong>MOED Correspondence</strong> to the original email in the configured Proton mailbox. Check that it was addressed to the account’s receiving address. The first check includes mail already bearing this label. A verified sender matching one active connection links automatically. Check <strong>Needs Review</strong> for other senders.</p>
<p>To continue a verified conversation filed this way, reply in Inbox or send from the configured Proton address to that connection alone. Leave the sent reply unlabeled. A matched copy appears as <strong>Sent via Proton Mail</strong>. Removing the original label leaves the imported copy in place.</p>
HTML],
            ['inbox-notifications', 'Choose Your Inbox Notifications', <<<'HTML'
<p>Open <strong>Audience → Inbox → Notifications</strong>. Select <strong>Email Notifications</strong> for new conversations and internal comments, confirm your verified profile address, then choose <strong>Save Preferences</strong>. This changes only your alerts. Open the conversation in Inbox to read the message.</p>
<p>The email shows daylight before 6 p.m. and the night scene from 6 p.m. until midnight. MessageMonkey checks <strong>My Profile → Display Timezone</strong> when it sends the email. If you leave it unset, the scene follows MOED’s default time zone. Choose UTC to use UTC instead. Switching the app theme does not change these emails.</p>
HTML],
            ['inbox-history', 'Show Only Emails or Internal Notes', <<<'HTML'
<p>Beside <strong>View Connection</strong>, turn on <strong>Hide Internal Notes</strong> to read the emails alone. Choose <strong>Hide Emails</strong> to see the team discussion instead. Only one switch can be on at a time. Turn it off to show everything again.</p>
<p>Each badge counts that kind of message across the whole conversation. With one item, the label reads <strong>Hide Internal Note</strong> or <strong>Hide Email</strong>. The switch stays on as you change history pages. If this page has no matches, try another page or turn the switch off. Your unsent text stays in the editor.</p>
HTML],
            ['inbox-reply', 'Read Quoted Text, Reply or Save a Draft', <<<'HTML'
<p>Start at the top of <strong>Conversation History</strong>. When a connection’s email quotes your team’s configured mailbox, the three dots below the reply hide the earlier text. Select them to expand or collapse it. Search and forwarded copies still include the full message.</p>
<ol><li>Choose <strong>Reply</strong> in the toolbar to move to the reply box below the history. Check the recipient and any saved draft. Personalize any template you insert.</li><li>Choose <strong>Save Draft</strong> to keep unfinished work or add attachments. Find saved work in <strong>Drafts</strong>.</li><li>Check the text, links, files and delivery warnings. Select <strong>Send Reply</strong>. In <strong>Send Message</strong>, choose <strong>Continue</strong> to send to the displayed connection or <strong>Cancel</strong> to return to your draft. Check the delivery status in the conversation.</li></ol>
<p>To start a new conversation, choose <strong>Compose Message</strong> and find a subscribed connection. Personal messages and replies no longer add an automatic opt-out footer. Subscription and delivery restrictions still apply.</p>
HTML],
            ['inbox-forward', 'Forward a Message with a Private Note', <<<'HTML'
<p><strong>Forward Email</strong> and <strong>Assign Reply Task</strong> are available across email replies, direct messages, contact forms and survey responses. Open a conversation linked to a connection with an email address. Restore it from Trash first. Both actions require unrestricted sending access and MOED SMTP delivery.</p>
<p>Choose <strong>Forward Email</strong>. If several messages are available, check <strong>Message to Forward</strong>. The newest received message is selected first. Check the date and preview, or select a sent message. Internal notes stay in Inbox.</p>
<p>Select up to 25 active MOED users with verified addresses in this account. Add up to 4,000 characters in <strong>Note to Recipients</strong>. Choose <strong>Forward Email</strong> to send each recipient a separate copy with your note above the message and its attachments. The note stays out of the conversation and goes only to the recipients you chose.</p>
HTML],
            ['inbox-assign', 'Assign a Reply Task in MOED', <<<'HTML'
<ol><li>Choose <strong>Assign Reply Task</strong>. Check the selected message. If you see <strong>Message to Reply To</strong>, choose the received or sent message that needs follow-up.</li><li>Under <strong>Assign To</strong>, choose one active editor or administrator with a verified email address in this account.</li><li>Set an optional <strong>Due Date</strong>. Choose Low, Normal (the default), High or Urgent under <strong>Urgency</strong>.</li><li>Use <strong>Note to Assignee</strong> for up to 4,000 characters of instructions. Your team can read these in the conversation. Choose <strong>Assign Task</strong>.</li></ol>
<p>MOED creates an <strong>Open</strong> task and emails the assignee a task link, due date or <strong>No due date</strong>, urgency and any instructions. An internal note records the assignee and instructions. The same instructions fill the task’s <strong>Notes</strong> field. The connection receives no assignment notice.</p>
<p>On the MOED Dashboard, select the reply task under <strong>My Tasks</strong> to open the original Inbox message. From the email, choose <strong>Open Task</strong>, then select the task row or <strong>Open Message in MessageMonkey</strong>. The pencil edits the task while the original message link stays fixed. After replying, complete the MOED task separately from marking the conversation done.</p>
HTML],
            ['inbox-notes', 'Follow and Edit Internal Notes', <<<'HTML'
<p>Choose <strong>Add an Internal Note</strong> beside <strong>Mark as Unread</strong> to open the team-only editor. If you were replying to a note, this keeps your text and clears the link to the original. To continue a discussion, choose <strong>Reply to Note</strong> on the card you want to answer. Select <strong>Add Note</strong> to post it. The audience connection never receives these notes.</p>
<p>Hover over a note to highlight related notes on this page. A colored line in the left margin connects the thread. Unrelated notes and messages between its first and last entries shrink to one line. Move away to expand them again. On any device, select the dated <strong>Re Internal Note on</strong> link to jump to the original.</p>
<p><strong>Internal note by</strong> identifies the author. Only that person or an administrator can choose <strong>Edit Note</strong> and <strong>Save Changes</strong>, or confirm <strong>Delete Note</strong>. Editing preserves the author. Deleting a note leaves its replies in place. Changing an assignment note here leaves the MOED task and notification email unchanged.</p>
HTML],
            ['inbox-done', 'Mark Done, Reopen or Restore Conversations', <<<'HTML'
<p>Use <strong>Labels</strong> on a conversation to group related work. The gear beside Labels opens <strong>Manage Labels</strong>. Select <strong>Mark Done</strong> when follow-up is complete.</p>
<ul><li>In <strong>Done</strong>, select <strong>Reopen</strong> to return a conversation to <strong>To Do</strong>. For several, check the rows and choose <strong>Reopen Selected</strong>.</li><li>In <strong>Trash</strong>, choose <strong>Restore</strong> or check rows and choose <strong>Restore Selected</strong>. Each conversation returns to its previous folder. If it returns to Done and needs work, reopen it there.</li></ul>
<p><strong>Select All Shown</strong> applies to the current page. Check the selected count before you act. <strong>Delete Selected Permanently</strong> requires administrator access and removes the selected conversations and their profile links. You cannot restore them afterward.</p>
HTML],
        ],
    ],
    [
        'id'=>'analytics', 'title'=>'Analytics and Custom Reports',
        'summary'=>'Read performance in context and save useful report definitions.',
        'links'=>[['Email Dashboard', ['view'=>'analytics']], ['Giving Dashboard', ['view'=>'analytics','section'=>'giving'], 'manage'], ['Custom Reports', ['view'=>'analytics','section'=>'reports']], ['Conversion Insights', ['view'=>'analytics','section'=>'conversions']]],
        'topics'=>[
            ['analytics-filters', 'Choose the Reporting Context', <<<'HTML'
<p>Start in <strong>Analytics</strong> and select the relevant dashboard or report. Set the date range, comparison period, message scope, and other available filters. Check the bot-activity setting when interpreting opens or clicks.</p>
<p>A green up arrow means the value increased. A red down arrow means it decreased. The color follows the direction of the change, so a lower bounce rate also appears in red.</p>
<p>Email reports focus on message performance; Audience reports describe the audience; Conversion insights report the supported form or conversion activity. Recipient activity, link performance, locations and clients, and timing views answer more specific questions.</p>
<p>Read each metric’s label and denominator. A sent count differs from delivered messages, and a rate may use a different base from a nearby total. Mail privacy tools and automated link checks can affect engagement signals. An open or click is evidence of a recorded event, not proof that a person read the message.</p>
HTML],
            ['giving-dashboard', 'Giving Dashboard', <<<'HTML'
<p>Editors and administrators can open <strong>Analytics → Giving Dashboard</strong>. The default is <strong>Last 90 Days</strong>. The last 7, 30, 60, 90, 180, or 365 days include today. Choose <strong>Today</strong> for gifts since midnight, <strong>Month to Date</strong> or <strong>Year to Date</strong> for the current calendar period, or <strong>Custom Dates</strong> for up to 366 days.</p>
<p>To compare the last week with the week before it, choose <strong>Last 7 Days</strong> under <strong>Period</strong> and <strong>Previous Period</strong> under <strong>Compare With</strong>. For a year-over-year comparison, choose <strong>Same Dates Last Year</strong>. An outlined <strong>Apply</strong> means changes are pending. Select it and check both date ranges and the time zone below the controls.</p>
<p>Choose the circled <strong>i</strong> on a summary card to see its definition and dates. Press <kbd>Esc</kbd> to close the explanation. A green up arrow shows an increase and a red down arrow shows a decrease. A diagonal arrow opens matching <strong>Connections</strong> in a new tab.</p>
<ul>
<li><strong>Net Giving</strong> includes posted net gifts and eligible pending ACH transfers. Check the two amounts and the last successful Subsplash sync below the cards.</li>
<li><strong>Donor Retention</strong> shows how many donors from the comparison period gave again. Here, 32 of 36 returned (88.9%). The change in percentage points (pp) compares this rate with the previous retention rate.</li>
<li><strong>Gifts</strong> counts each gift separately. <strong>Average Gift</strong> divides net giving by that count. One person giving three times contributes three donations.</li>
<li><strong>Month to Date</strong> and <strong>Year to Date</strong> always show net giving through today, including pending ACH. They compare the same part of last month or last year, even when you select different report dates.</li>
</ul>
<p>A $100 gift with a $3 fee adds $100 to <strong>Gross Giving</strong> and $97 to <strong>Net Giving</strong>. Gross Giving and <strong>Processing Fees</strong> use only gifts with both figures recorded. For a <strong>Partial</strong> total, check how many gifts have fee details. A dash means the amount is unavailable.</p>
<p><strong>Processing Fees</strong> also shows fees as a percentage of gross for those same gifts. Gross and fee changes appear only when both periods have complete fee details. Turn on <strong>Hide Non-Attributable Gifts</strong> to exclude gifts without a matching Connection.</p>
<p>When a pending ACH payment becomes <strong>Transfer Pending</strong> or <strong>Paid</strong>, the same gift counts once on its original date. It can then enter the donor’s lifetime giving and trigger donation automations. A failed payment drops out at the next successful sync.</p>
HTML],
            ['giving-charts', 'Compare Giving Over Selected Time and by Payment Method', <<<'HTML'
<p>Choose <strong>Net</strong> or <strong>Gross</strong> on either chart to update both. In <strong>Giving Over Selected Time</strong>, the bars count donations and the solid line shows the dollar amount. Counts and dollars use separate scales. The chart groups gifts by day for up to 120 days and by month for longer periods.</p>
<p>The dashed line shows the comparison amount. Hover over a bar to see both dates and amounts. <strong>Show Comparison</strong> starts on each time the page loads or reloads. Turn it off to hide the dashed line and its details on this chart. Use <strong>Compare With</strong> and <strong>Apply</strong> to change the comparison dates across the dashboard.</p>
<p><strong>Gifts by Payment Method</strong> shows how much each method contributed. Its percentages use the total for the selected basis. <strong>Unknown</strong> covers gifts without a recorded method.</p>
HTML],
            ['giving-goals', 'Set Monthly and Annual Giving Goals', <<<'HTML'
<ol>
<li>Below the period controls, open <strong>Set Giving Goals</strong> or <strong>Edit Giving Goals</strong>. These targets apply to everyone viewing this audience.</li>
<li>Enter a positive USD amount for <strong>Monthly Net Goal</strong>, <strong>Annual Net Goal</strong> or both. Choose <strong>Save Goals</strong>. To remove one goal, clear its field and save again.</li>
<li>Read the progress bar for the current month or year. Each percentage divides net giving through today, including pending ACH, by the target. Changing the report dates leaves these calendar periods in place.</li>
</ol>
<p><strong>Projected at current pace</strong> extends the average net amount per calendar day through the end of the month or year. In this example, the audience has reached 76.7% of the monthly goal and is on pace to reach 91.5%.</p>
HTML],
            ['giving-donors', 'Read Donor Statistics and Appreciation', <<<'HTML'
<p>Compare the donor counts beside the heading. <strong>Net</strong> is the selected period’s donor count minus the prior count. Each donor counts once per period. Select the circled <strong>i</strong> for a definition. Cards with a diagonal arrow open matching connections in a new tab.</p>
<ul>
<li><strong>New Donors</strong> made their first recorded gift in the selected period.</li>
<li><strong>Retained Donors</strong> gave in both periods.</li>
<li><strong>Reactivated Donors</strong> gave before the comparison period, skipped it and gave again in the selected period.</li>
<li><strong>Other Returning Donors</strong> appears when donors first gave in the gap between the two periods and gave again in the selected period.</li>
<li><strong>Lapsed Donors</strong> gave in the comparison period and skipped the selected period. Their share uses the prior donor count. The other groups use the selected period’s donor count.</li>
</ul>
<p>The bottom line of each group card shows the share of donors thanked for every posted gift in the period. For <strong>Lapsed Donors</strong>, it uses gifts in the comparison period. Later emails count even after the period ends.</p>
<p>Expand <strong>Donor Statistics and Appreciation</strong> or select <strong>View All Donors</strong> to review lists on the dashboard. <strong>Returning Donors</strong> combines retained, reactivated and other returning donors. Choose a linked name to review giving history.</p>
HTML],
            ['giving-thanks', 'Find Donors Who Need a Thank-You', <<<'HTML'
<p>Under <strong>Donor Statistics and Appreciation</strong>, select <strong>Thank You Emails</strong> to read letters sent during the selected dates. The card also shows the share of donors thanked for every posted gift in that period.</p>
<p>A sent donor thank-you covers every earlier gift. A Tuesday email covers gifts from Sunday and Monday. Gifts made at or after the send time still need another email. The envelope records a send. Delivery is not verified.</p>
<p>Select <strong>Needing Thank-You</strong> to see donors with an unthanked posted gift. <strong>Hide No Email Address</strong> and <strong>Hide Cleaned</strong> start on each time the page loads. Turn either off to include those donors in the count and list. Both percentages use all donors in the period. Cleaned addresses stay excluded from campaign email, usually because of a hard bounce.</p>
<p>Donors with only unmatched or pending ACH gifts appear under <strong>unmatched/pending</strong> and stay off this list.</p>
<p>Administrators can select <strong>Review Duplicate Connections</strong> at the bottom left of <strong>Donor Statistics and Appreciation</strong>. In the new tab, choose <strong>Compare</strong> and check both profiles, matching evidence and affected gifts across all dates. A shared name alone is insufficient. If you verify the same donor, enter a reason, confirm and select <strong>Approve Donor Link</strong>.</p>
<p>Both profiles now show a <strong>Linked Connection</strong> banner. Select the name to open the other profile in a new tab. Either connection’s thank-yous cover both histories. Gifts, correspondence and subscriptions stay separate. Each connection can have one link. Administrators can select <strong>Review Link</strong> in the banner or under <strong>Approved Donor Links</strong> to preview and remove the link. <strong>Recent Decisions</strong> records who made the change and why.</p>
HTML],
            ['giving-payment-donors', 'Open a Donor Segment from the Giving Dashboard', <<<'HTML'
<p>Choose a period and select <strong>Apply</strong>. Each option below opens a filtered <strong>Connections</strong> list in a new tab so you can keep the dashboard open.</p>
<ul><li>Select <strong>Net Giving</strong> or <strong>Gifts</strong> for matching donors in the selected period. <strong>Gross Giving</strong> links to donors with fee details. <strong>Donor Retention</strong> opens retained donors. <strong>Month to Date</strong> and <strong>Year to Date</strong> use their own dates.</li><li>In <strong>Gifts by Payment Method</strong>, hover over a label or slice to highlight both. On a chart with several methods, the slice, line and label move together. Select either one to see donors who used that method, or tab to the label and press Enter. Percentages show each method’s share of the dollar total. <strong>Gross</strong> includes only gifts with both gross amounts and fees recorded. <strong>Net</strong> also includes gifts missing those details. Both include matching pending ACH payments.</li><li>Under <strong>Recurring Gifts</strong>, select <strong>Recurring Donors</strong> to see who made a recurring payment during the selected period.</li></ul>
<p>Each linked connection appears once, including archived connections. Three gifts from one donor give you one row. A donor who paid by card and check appears in both lists. Gifts without a matching connection cannot appear in the segment.</p>
<p>Review the list and choose <strong>Edit Filters</strong> to adjust the rule or <strong>Save as Segment</strong> to reuse it. The date range and time zone stay fixed unless you change them. Membership can change as payments clear or schedules change. Saving a segment leaves email permissions unchanged.</p>
HTML],
            ['giving-recurring', 'Compare Recurring Donors and Giving Projections', <<<'HTML'
<p>Under <strong>Recurring Gifts</strong>, select <strong>Recurring Donors</strong> to open <strong>Connections</strong> filtered by <strong>Recurring Payment Date</strong>. Each donor with a posted automatic payment during the displayed dates counts once, even if they canceled later. A pending payment or a schedule alone does not qualify.</p>
<p>Expand <strong>Recurring Gifts</strong> to compare those payments with schedules at the last sync. In the example, eight donors made recurring payments and five schedules were still active. Projections use eligible active USD schedules before fees. Paused, failed and canceled schedules contribute nothing.</p>
<p><strong>Manually Recurring Donors</strong> identifies people who regularly make one-time gifts. The card opens with <strong>Annually</strong> selected and <strong>Include in Projections</strong> on. Choose the minimum frequency beside the count. The example has one monthly, one quarterly and one annual donor.</p>
<ul><li><strong>Monthly</strong> shows one donor who gave in each of the last 12 complete months.</li>
<li><strong>Quarterly</strong> shows two donors who gave in each of four consecutive three-month periods, including the monthly donor.</li>
<li><strong>Annually</strong> shows all three. It includes the quarterly group plus anyone who gave in both of the last two consecutive 12-month periods. One gift alone never qualifies.</li></ul>
<p>Each donor counts once. Only posted one-time gifts qualify. An active automatic schedule or a recurring payment during the qualifying period excludes a donor. The periods end on the last day of the previous month in the dashboard time zone, regardless of the report dates. Select the circled <strong>i</strong> to check the dates.</p>
<p>Select the count to open matching <strong>Connections</strong> in a new tab. Unmatched Subsplash donors can count toward the total but have no connection to list. Use <strong>Edit Filters</strong> to review the frequency, <strong>As of Date</strong> and time zone.</p>
<p><strong>Annual Projection</strong> adds the qualifying donors’ one-time gifts before fees from the last 12 complete months. <strong>Monthly Projection</strong> adds one twelfth of that amount. The earlier year only helps identify annual donors. Donors with incomplete gross amounts count toward the group but contribute nothing to projections.</p>
<p>Turn off <strong>Include in Projections</strong> to see scheduled gifts alone. The donor list, schedules and net goal estimates stay the same. Changing the dashboard scope keeps your choices. Reloading restores the defaults.</p>
HTML],
            ['giving-trend-gifts', 'View Gifts by Day or Month', <<<'HTML'
<ol><li>On the <strong>Giving Dashboard</strong>, click or tap a bar in <strong>Giving Over Selected Time</strong>. With a keyboard, press <kbd>Tab</kbd> to reach the chart, choose a day or month with the arrow keys and press <kbd>Enter</kbd> or <kbd>Space</kbd>.</li>
<li>Use the arrows beside the date or the left and right arrow keys to move one day at a time, including days without gifts. For ranges longer than 120 days, each step moves one month. The arrows stop at the ends of the selected range.</li>
<li>Check the date and totals in the <strong>Gifts</strong> window. A filled <strong>r</strong> marks an automatic recurring gift. Select a purple envelope to see which thank-you email matched the gift. An amber crossed-out envelope means <strong>No Email Address</strong>. A red exclamation mark means the address is <strong>Cleaned</strong>, even when the gift was already thanked.</li>
<li>Read the outlined letters on the <strong>Manually Recurring</strong> row. <strong>m</strong> means monthly, <strong>q</strong> quarterly and <strong>a</strong> annual. Each donor gets only their most frequent qualifying badge. A monthly donor keeps <strong>m</strong> even when you select <strong>Annually</strong> or turn off projections.</li>
<li>Choose <strong>Segment Unthanked</strong> to see donors with an unthanked posted gift for the displayed day or month. The number on the button counts each donor once, even if they gave several gifts. The segment always excludes donors marked <strong>Cleaned</strong> or <strong>No Email Address</strong>. Their gifts still count toward the totals. The button appears only when there are matches. Opening the list sends no email.</li>
<li>Select a linked row to open the connection’s <strong>Giving</strong> tab in a new browser tab. The matching posted gift is highlighted in <strong>Giving History</strong>. The list stays open on the dashboard so you can review another gift. Choose <strong>×</strong> or press <kbd>Esc</kbd> to close it.</li></ol>
<p>The list follows the chart’s filters. If a gift is missing in <strong>Gross</strong>, switch to <strong>Net</strong> and reopen the bar to include gifts without fee details. <strong>Lifetime Giving</strong> counts all posted net gifts for that donor across all dates. A gift marked <strong>ACH (pending)</strong> can appear in the list before it counts toward lifetime giving or appears in Giving History.</p>
<p>A donor with <strong>No Email Address</strong> can still have a linked profile and giving history. When a gift has no matching Connection, a muted label explains why. For example, <strong>Subsplash Profile Unavailable</strong> means there was too little information to match a donor safely. These rows have no profile link.</p>
HTML],
            ['giving-breakdowns', 'Read the Giving Breakdowns', <<<'HTML'
<p>The orange percentages show each row’s share of the selected period’s total. <strong>Donor History</strong> counts each donor once. <strong>Gift Type</strong> uses net giving. <strong>Funds and Sub-Funds</strong> uses gross giving. When that panel says <strong>Partial</strong>, the shares use only gifts with recorded gross amounts and fees. A split gift counts as one donation. Each fund receives its designated share. Donor regions come from mailing addresses.</p>
<p>In <strong>Net Gift Size</strong>, the range with the most gifts fills its bar. A range with half as many gifts has a bar half as long. The percentage beside each count shows that range’s share of all gifts.</p>
<p><strong>Hour of Day</strong> opens with noon (12:00) in the middle. Scroll inside the card to see earlier or later hours.</p>
HTML],
            ['presentation-giving', 'Giving Response for a Presentation', <<<'HTML'
<p>In MOED, open <strong>Engagements → Presentations → Files and QR Codes</strong> for the scheduled event. Choose <strong>Giving Response</strong> on the Donate card. Editors and administrators can compare anonymous visits with account-wide giving for 1 to 48 hours from the scheduled start. The default is two hours.</p>
<p>New visits are counted by minute. Older visits recorded by hour appear as possible visits when only part of the hour falls inside the window. An open window shows the time of the latest count.</p>
<p>Under <strong>Account Donations</strong>, <strong>Hide Non-First Recurring Gifts</strong> starts on. Turn it off to include later installments. Visit counts stay the same. A scan or copied link cannot identify a donor. See the MOED User Manual for an illustrated example.</p>
HTML],
            ['media-giving', 'Compare Giving After a Media Post', <<<'HTML'
<p>In MOED, choose <strong>Schedule → Media</strong>. Open the post and select <strong>View Statistics</strong> for visits to its speaker links. For a video shared on two platforms, create a separate post for each platform and use its own tracked links.</p>
<p>Editors and administrators can set <strong>Publication Time</strong> and open <strong>Giving Response</strong> on the Donate card. It compares visits with account giving from publication onward. The default window is two hours. Overlapping windows can include the same gift, so avoid adding the totals together.</p>
<p>Use <strong>Speaker Statistics</strong> and the <strong>Source</strong> selector to compare presentations and media. For clicks in an email, use that campaign’s report in MessageMonkey.</p>
HTML],
            ['custom-reports', 'Create and Find Custom Reports', <<<'HTML'
<ol><li>Open <strong>Analytics → Custom reports</strong> and start a report if your role allows it.</li><li>Choose the available dataset, metrics, grouping, and filters. Preview the resulting table or chart.</li><li>Give the report a useful name and select the available visibility setting. Confirm whether it is private or shared.</li><li>Save it and return to the report list. Use Search reports and Favorites only to find reports you use often.</li></ol>
<p>Use <strong>Active</strong> for reports you can open. Owners and administrators can archive a report and restore it from <strong>Archive</strong>. Restoring brings back its saved settings, favorites, and sharing. An administrator can permanently delete an archived report after completing <strong>Admin Unlock</strong> and confirming deletion.</p>
HTML],
            ['report-sharing', 'Compare, Export, and Explain Results', <<<'HTML'
<p>Use the same date range and filters when comparing reports. If two totals differ, first check message selection, dataset, bot filtering, and whether one result counts unique recipients while another counts events.</p>
<p>Editors and administrators can use available export controls. Include the report name, date range, filters, and metric definitions when sharing results so someone else can understand the numbers. Re-run the report when fresh delivery or engagement events may have arrived.</p>
HTML],
        ],
    ],
    [
        'id'=>'ai', 'title'=>'Ask Analytics AI and Write with AI',
        'summary'=>'Use AI for evidence-based questions and editable writing suggestions.',
        'links'=>[['Ask Analytics AI', ['view'=>'assistant','mode'=>'analytics']], ['Write with AI', ['view'=>'assistant','mode'=>'content'], 'manage']],
        'topics'=>[
            ['analytics-ai', 'Ask a Question About Your Data', <<<'HTML'
<p>Open <strong>Ask Analytics AI</strong> and set the period and scope. Ask a specific question, such as which selected messages had the strongest click performance. Use <strong>Copy prompt</strong> beside a question to reuse its wording.</p>
<p>Choose <strong>Copy as HTML</strong> beside an answer, then paste into a formatted email. It copies just that response, including the current page of each table. Expand <strong>Source calculations and limitations</strong> first to include those details. Charts paste as tables. Plain-text destinations receive a text version. Check for private contact and giving details before sharing.</p>
<p>Ask about connections by location, subscription status, tag or group. Editors and administrators can combine those details with giving history. Try “How many connections in California gave every month for the last two years?” Then ask “Who are they?” to see the matching connections.</p>
<p>To plan a visit, try “Who are the five closest donors to Phoenix, Arizona?” or “Which three audience connections are nearest to 29902?” The search crosses state lines and ranks people by straight-line miles from a US city or ZIP code. The donor search uses all posted giving history unless you opened it from a specific Giving Dashboard period.</p>
<p>Try “Who are the five largest donors within 50 miles of Phoenix, Arizona? Rank them by distance.” Analytics AI selects the highest lifetime net givers inside the radius and lists them nearest first. Ask to include giving history to see lifetime giving, gift count, largest gift and last gift amount alongside the distances.</p>
<p>Check the number of records located. People without a usable US mailing ZIP or city and state are excluded. Distances use approximate area centers, so several people may tie. Driving distances may differ. The app looks up locations locally using data adapted from <a href="https://www.geonames.org/">GeoNames</a> under <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>.</p>
<p>For regular giving without gaps, Analytics AI assumes monthly gifts unless you specify another frequency. A two-year monthly streak requires at least one posted gift in each of the last 24 complete calendar months. Extra gifts cannot cover a missed month. Ask for an active recurring schedule separately if you want to require one.</p>
<p>Expand <strong>Source calculations and limitations</strong> to check the dates and filters. Connection reports use posted gifts linked to current connections. Giving Dashboard reports can also include pending or unmatched gifts. Lists use current records, so they may change after an answer is saved. Check unexpected figures in Analytics.</p>
HTML],
            ['writing-ai', 'Generate and Review Writing Suggestions', <<<'HTML'
<ol><li>Open <strong>Write with AI</strong>, available to editors and administrators.</li><li>Choose the writing task and provide the text, purpose, audience, and tone that will help shape the result. A starter button can supply an initial prompt.</li><li>Select <strong>Generate suggestions</strong>. Read the suggestions and choose the text you want to use.</li><li>Use <strong>Check content</strong> when you want feedback, then make any needed changes in the actual draft.</li><li>Review facts, dates, names, promises, links, and merge tags before saving or sending the final email.</li></ol>
<p>Your text and basic brand context go to MOED’s AI service; include only appropriate information. Suggestions do not send a campaign. Review or copy the result. Editing the request or starting a <strong>New request</strong> brings back <strong>Generate suggestions</strong> and <strong>Check content</strong>; a content check reviews the current text without an AI writing request.</p>
HTML],
            ['ai-history', 'History, Stopping, and Errors', <<<'HTML'
<p>Use request history to revisit earlier work. <strong>New request</strong> starts fresh; resetting the visible list also prepares a new request while retaining saved responses. Give each new question enough context to stand on its own.</p>
<p>If a request is taking too long, use Stop and check its state before retrying. If the AI service is unavailable, preserve your text and continue manually. A failed response is not a completed content check.</p>
HTML],
        ],
    ],
    [
        'id'=>'troubleshooting', 'title'=>'Troubleshooting and Common Questions',
        'summary'=>'Resolve the most common problems without losing work or repeating a send.',
        'links'=>[['Home', ['view'=>'home']]],
        'topics'=>[
            ['missing-items', 'An Item or Action Is Missing', <<<'HTML'
<p>Check your current account, search text, filters, page number, and selected status view. Check the archive or trash for that section. If a control is missing, check your role and any role-preview or demo restrictions.</p>
<p>For a visible orange-outlined control, complete Admin Unlock using an administrator account. If access is still denied, report the exact action and error rather than trying a bookmarked administrative URL.</p>
HTML],
            ['blocked-send', 'An Email Will Not Send or a Reply Is Missing', <<<'HTML'
<p>Read the readiness or delivery error first. Check the sender identity, recipient eligibility, required content, public links, and account security restrictions. Ask an administrator to resolve delivery configuration issues.</p>
<p>For a campaign already submitted, inspect its delivery view before retrying. For an Inbox reply, inspect the conversation’s queued message and delivery state. For missing incoming mail, check Inbox sources and routing verification as well as conversation filters.</p>
HTML],
            ['unsaved-work', 'A Save Failed or the Page Changed', <<<'HTML'
<p>Copy valuable unsaved text before refreshing. Resolve any field validation message. If another user changed the record, reopen the latest version and reconcile your edits with it. If your session expired, sign in again before continuing.</p>
<p>When a long-running import or export appears stuck, review its job status and errors. Use the supported job controls instead of starting the same operation again without checking its progress.</p>
HTML],
            ['get-help', 'A Layout Looks Wrong or You Need More Help', <<<'HTML'
<p>Preview the affected email or form at both desktop and mobile sizes. Check image dimensions, long links, oversized text, and contrast in the chosen theme. For an email, compare the preview with an actual test message because email clients render designs differently.</p>
<p>When requesting help, provide the page or item name, the steps you took, the expected result, the exact error, and the time of the problem. Include your role and whether you were using a preview or demo session. A screenshot can help, but omit passwords, private tokens, and unnecessary connection data.</p>
HTML],
        ],
    ],
];

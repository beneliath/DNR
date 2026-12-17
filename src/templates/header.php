<?php
require_once __DIR__ . '/../application_runtime.php';
require_once __DIR__ . '/../two_factor_helpers.php';
require_once __DIR__ . '/../ai_coach_helpers.php';
// Session is already started by the page entry point.
$shell_current_page = basename($_SERVER['PHP_SELF'] ?? '');
$nav_groups = [
    'dashboard' => ['dashboard.php'],
    'search' => ['search.php'],
    'inquiries' => [
        'inquiries.php', 'add_inquiry.php', 'edit_inquiry.php',
        'view_inquiry.php', 'convert_inquiry.php', 'compose_inquiry_email.php',
    ],
    'engagements' => ['engagements.php', 'index.php', 'edit_engagement.php', 'view_engagement.php', 'close_engagement.php', 'restore_chron_entries.php', 'compose_engagement_email.php'],
    'tasks' => [
        'tasks.php',
        'add_task.php',
        'edit_task.php',
        'standard_tasks.php',
        'add_standard_task.php',
        'view_standard_task.php',
        'edit_standard_task.php',
    ],
    'media' => ['media.php'],
    'map' => ['map.php', 'map_pin.php'],
    'organizations' => ['organizations.php', 'add_organization.php', 'edit_organization.php', 'view_organization.php'],
    'speakers' => ['speakers.php', 'edit_speaker.php', 'view_speaker.php', 'speaker_photo.php', 'short_links.php'],
    'contacts' => ['contacts.php', 'add_contact.php', 'edit_contact.php', 'view_contact.php', 'contact_photo.php'],
    'audience' => ['audience.php'],
    'inbound_mail' => ['inbound_mail.php'],
    'email_templates' => ['email_templates.php', 'edit_email_template.php'],
    'reimbursements' => ['reimbursements.php', 'reimbursement_expense.php', 'reimbursement_request.php', 'reimbursement_requests.php', 'reimbursement_cost_centers.php', 'reimbursement_submit.php'],
    'accounts' => ['accounts.php'],
    'account_settings' => ['account_settings.php'],
    'users' => ['users.php', 'register.php', 'edit_user.php', 'audit_log.php', 'reset_user_password.php'],
    'admin_unlock' => ['admin_elevation.php'],
    'reimbursement_setup' => ['reimbursement_setup.php'],
    'database' => ['database_maintenance.php'],
    'network' => ['network_diagnostics.php'],
    'ai_coach' => ['ai_coach_requests.php'],
    'profile' => ['profile.php', 'two_factor_settings.php', 'setup_2fa.php', 'two_factor_recovery_codes.php', 'mattermost.php'],
    'help' => ['help.php'],
];
$active_nav = '';
foreach ($nav_groups as $group => $pages) {
    if (in_array($shell_current_page, $pages, true)) {
        $active_nav = $group;
        break;
    }
}
if ($shell_current_page === 'short_links.php'
    && (isset($_GET['id']) || isset($_GET['presentation_id']) || isset($_GET['engagement_id']))
) {
    $active_nav = 'engagements';
}
if ($shell_current_page === 'short_links.php' && isset($mediaContext)) {
    $active_nav = 'media';
}
if ($shell_current_page === 'restore_entity_chron_entries.php'
    && is_scalar($_GET['entity_type'] ?? null)
) {
    $active_nav = match ((string) $_GET['entity_type']) {
        'inquiry' => 'inquiries',
        'contact' => 'contacts',
        default => 'organizations',
    };
}
$username = (string) ($_SESSION['username'] ?? 'Account');
$user_display_name = (string) ($_SESSION['profile_display_name'] ?? $username);
$user_role = (string) ($_SESSION['role'] ?? 'user');
$authenticated_superadmin = authenticatedSuperAdmin();
$demo_restricted = isRestrictedDemoSession();
$admin_unlock_available = !empty($_SESSION['user_id']) && $user_role === 'admin';
$admin_unlock_expires_at = $admin_unlock_available
    ? adminElevationExpiresAt()
    : null;
$role_preview = $authenticated_superadmin
    && in_array($_SESSION['_role_preview'] ?? null, ['admin', 'editor', 'reviewer'], true)
        ? $user_role
        : null;
$role_preview_label = $role_preview === 'admin' ? 'Administrator' : ucfirst((string) $role_preview);
$role_preview_return_url = safeRolePreviewReturnUrl(
    $shell_current_page
        . (!empty($_SERVER['QUERY_STRING']) ? '?' . (string) $_SERVER['QUERY_STRING'] : ''),
    isSuperAdmin() ? 'superadmin' : $user_role
);
$admin_unlock_url = 'admin_elevation.php?' . http_build_query([
    'return' => $shell_current_page === 'admin_elevation.php'
        ? safeAdminElevationReturnUrl($_POST['return'] ?? $_GET['return'] ?? 'dashboard.php', 'dashboard.php')
        : safeAdminElevationReturnUrl($shell_current_page
            . (!empty($_SERVER['QUERY_STRING']) ? '?' . (string) $_SERVER['QUERY_STRING'] : '')),
]);
$profile_picture_version = (int) ($_SESSION['profile_picture_version'] ?? 0);
$shell_brand_label = applicationBrandLabel();
$shell_logo_light = applicationBrandLogo('light');
$shell_logo_dark = applicationBrandLogo('dark');
$shell_mobile_light_url = htmlspecialchars(assetUrl($shell_logo_light . '?rev=mobile-crop-1'), ENT_QUOTES, 'UTF-8');
// The rail stays dark. Only the built-in logo has a separate daytime sun for it.
$shell_sidebar_day = $shell_logo_dark === 'assets/dnr-logo-dark.svg' ? 'assets/dnr-logo-sidebar.svg' : $shell_logo_dark;
$shell_sidebar_day_url = htmlspecialchars(assetUrl($shell_sidebar_day), ENT_QUOTES, 'UTF-8');
$nav_preference_user = (accountsEnabled() ? currentAccountKey() . ':' : '') . (string) ($_SESSION['user_id'] ?? $username);
$nav_preference_cookie = 'dnr_sidebar_' . substr(hash('sha256', $nav_preference_user), 0, 12);
$nav_saved_state = [];
foreach (explode(',', (string) ($_COOKIE[$nav_preference_cookie] ?? '')) as $entry) {
    if (preg_match('/\A(work|schedule|relationships|administration)=([01])\z/', $entry, $matches)) {
        $nav_saved_state[$matches[1]] = $matches[2] === '1';
    }
}
$nav_task_count = 0;
$nav_inbox_count = 0;
if (!empty($_SESSION['user_id']) && in_array($user_role, ['admin', 'editor'], true)
    && ($GLOBALS['conn'] ?? null) instanceof mysqli) {
    try {
        $nav_inbox_count = (int) applicationDatabaseConnection()->query(
            "SELECT COUNT(*) FROM inbound_email_messages WHERE status='review'"
        )->fetch_row()[0];
    } catch (Throwable $exception) {
        applicationLog('error', 'Unable to load Inbox review count', ['error' => $exception->getMessage()]);
    }
}
$nav_mail_review_count = 0;
if (isSuperAdmin() && accountMailEnabled()) {
    try {
        require_once dirname(__DIR__) . '/account_mail_helpers.php';
        $nav_mail_review_count = accountIsPrimary()
            ? platformMailReviewCount(applicationDatabaseConnection())
            : (int) (platformCall('mail_review_count', platformIdentityPayload())['count'] ?? 0);
    } catch (Throwable $exception) {
        applicationLog('error', 'Unable to load Mail Review count', ['error' => $exception->getMessage()]);
    }
}
if (!empty($_SESSION['user_id'])) {
    try {
        require_once dirname(__DIR__) . '/notification_helpers.php';
        $nav_reminders = $request_reminder_counts ?? fetchTaskReminderCounts(
            applicationDatabaseConnection(),
            (int) $_SESSION['user_id'],
            $user_role,
            badgeOnly: true
        );
        $nav_task_count = (int) $nav_reminders['dashboard_overdue']
            + (int) $nav_reminders['dashboard_today'];
    } catch (Throwable $exception) {
        applicationLog('error', 'Unable to load navigation reminders', [
            'user_id' => (int) $_SESSION['user_id'],
            'error' => $exception->getMessage(),
        ]);
    }
}
?>

<header class="app-shell-header"<?php if (aiCoachEnabled() && !empty($_SESSION['user_id'])): ?> data-coach-layout-key="<?php echo htmlspecialchars(aiCoachStorageKey(), ENT_QUOTES, 'UTF-8'); ?>" data-coach-pane-key="<?php echo aiCoachPaneKey(); ?>" data-coach-page="<?php echo htmlspecialchars(aiCoachPage(), ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>>
    <a class="skip-link" href="#app-content-start" data-skip-link>Skip to Main Content</a>
    <div class="mobile-app-bar">
        <button type="button" class="mobile-menu-button" data-nav-toggle aria-controls="app-sidebar" aria-expanded="false">
            <span class="visually-hidden">Open Navigation</span>
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        </button>
        <a href="dashboard.php" class="mobile-brand" aria-label="<?php echo htmlspecialchars($shell_brand_label . ' Home', ENT_QUOTES, 'UTF-8'); ?>">
            <?php // Let theme.js set the first src for both logos so the browser never preloads the opposite theme. ?>
            <img class="mobile-brand-logo" data-theme-logo
                 data-light-src="<?= $shell_mobile_light_url ?>" data-dark-src="<?= htmlspecialchars(assetUrl($shell_logo_dark . '?rev=mobile-dark-1'), ENT_QUOTES, 'UTF-8') ?>"
                 alt="" width="160" height="37">
            <noscript><img src="<?= $shell_mobile_light_url ?>" alt="" width="160" height="37"></noscript>
        </a>
        <a href="search.php" class="mobile-search-link" aria-label="Search All Records">Search</a>
        <button type="button" class="mobile-theme-button" data-theme-toggle aria-label="Switch to Dark Theme">
            <svg class="theme-icon-light" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"/></svg>
            <svg class="theme-icon-dark" aria-hidden="true" viewBox="0 0 24 24"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/></svg>
        </button>
    </div>

    <?php include __DIR__ . '/deployment-notice.php'; ?>

    <?php include __DIR__ . '/admin-unlock-banner.php'; ?>

    <?php include __DIR__ . '/role-preview-banner.php'; ?>

    <div class="app-sidebar" id="app-sidebar" aria-label="Application Navigation" data-nav-preference-user="<?php echo htmlspecialchars($nav_preference_user, ENT_QUOTES, 'UTF-8'); ?>" data-nav-preference-cookie="<?php echo htmlspecialchars($nav_preference_cookie, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="button" class="sidebar-close-button button-secondary" data-nav-close>Close Navigation</button>
        <a class="app-brand" href="dashboard.php" data-tooltip="Return to the dashboard. Control-click the logo to collapse all menu sections." aria-label="<?php echo htmlspecialchars($shell_brand_label . ' Home', ENT_QUOTES, 'UTF-8'); ?>">
            <img class="app-brand-logo" data-theme-logo
                 data-light-src="<?= $shell_sidebar_day_url ?>" data-dark-src="<?= htmlspecialchars(assetUrl($shell_logo_dark), ENT_QUOTES, 'UTF-8') ?>"
                 alt="" width="168" height="39">
            <noscript><img src="<?= $shell_sidebar_day_url ?>" alt="" width="168" height="39"></noscript>
        </a>

        <form class="shell-search" action="search.php" method="get" role="search" aria-label="Search All Records">
            <label for="shell-query" class="visually-hidden">Search All Records</label>
            <input id="shell-query" type="search" name="q" placeholder="Search Records" minlength="2" maxlength="100" required>
            <button type="submit" class="button-secondary" aria-label="Search All Records" data-pending-reminder="shell-search" data-tooltip="Search engagements, inquiries, organizations, contacts, and tasks together."><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/></svg></button>
        </form>
        <div class="sidebar-scroll-area">
            <nav class="site-navigation" aria-label="Primary">
                <details class="nav-group nav-group-disclosure" data-nav-group="work"<?php echo ($nav_saved_state['work'] ?? true) ? ' open' : ''; ?>>
                    <summary data-tooltip="Find your tasks, booking requests, email templates, and expense reports."><h2 class="nav-group-heading" id="nav-work">Work</h2></summary>
                    <ul>
                        <li><a href="dashboard.php" class="nav-link<?php echo $active_nav === 'dashboard' ? ' active' : ''; ?>"<?php echo $active_nav === 'dashboard' ? ' aria-current="page"' : ''; ?> data-tooltip="See tasks due today, upcoming engagements, and bookings that need attention.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg><span>Dashboard</span>
                    </a></li>
                        <li><a href="tasks.php?owner=me" class="nav-link<?php echo $active_nav === 'tasks' ? ' active' : ''; ?>"<?php echo $active_nav === 'tasks' ? ' aria-current="page"' : ''; ?> data-tooltip="Find tasks assigned to you and see what is due next or overdue.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="m8 10 2 2 4-4M8 17h8"/></svg><span>Tasks</span>
                        <?php if ($nav_task_count > 0): ?><span class="nav-notification-badge" aria-label="<?php echo $nav_task_count; ?> Overdue or Due Today Tasks Assigned to You"><?php echo $nav_task_count > 99 ? '99+' : $nav_task_count; ?></span><?php endif; ?>
                    </a></li>
                        <li><a href="inquiries.php" class="nav-link<?php echo $active_nav === 'inquiries' ? ' active' : ''; ?>"<?php echo $active_nav === 'inquiries' ? ' aria-current="page"' : ''; ?> data-tooltip="Track booking requests from the first inquiry through follow-up and confirmation.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 5h18l-7 8v5.5l-4 2V13L3 5Z"/></svg><span>Booking Pipeline</span>
                    </a></li>
                        <?php if (in_array($user_role, ['admin', 'editor'], true)): ?>
                        <li><a href="inbound_mail.php" class="nav-link<?php echo $active_nav === 'inbound_mail' ? ' active' : ''; ?>"<?php echo $active_nav === 'inbound_mail' ? ' aria-current="page"' : ''; ?> data-tooltip="Review incoming email and file each message with the right engagement.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6M7 3v4M17 3v4"/></svg><span>Inbox</span>
                            <?php if ($nav_inbox_count > 0): ?><span class="nav-notification-badge" aria-label="<?php echo $nav_inbox_count; ?> Email<?php echo $nav_inbox_count === 1 ? '' : 's'; ?> Awaiting Review"><?php echo $nav_inbox_count; ?></span><?php endif; ?>
                        </a></li>
                        <?php endif; ?>
                        <li><a href="email_templates.php" class="nav-link<?php echo $active_nav === 'email_templates' ? ' active' : ''; ?>"<?php echo $active_nav === 'email_templates' ? ' aria-current="page"' : ''; ?> data-tooltip="Find reusable messages and suggested recipients for engagement emails.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6M7 16h4"/></svg><span>Email Templates</span>
                        </a></li>
                        <li><a href="reimbursements.php" class="nav-link<?php echo $active_nav === 'reimbursements' ? ' active' : ''; ?>"<?php echo $active_nav === 'reimbursements' ? ' aria-current="page"' : ''; ?> data-tooltip="Record expenses, attach receipts, and submit a request to the bookkeeper.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="4" y="2" width="16" height="20" rx="2"/><path d="M8 7h8M8 11h8M8 15h4m3 0 2 2 3-4"/></svg><span>Reimbursements</span>
                        </a></li>
                    </ul>
                </details>
                <details class="nav-group nav-group-disclosure" data-nav-group="schedule"<?php echo ($nav_saved_state['schedule'] ?? true) ? ' open' : ''; ?>>
                    <summary data-tooltip="Browse engagements, media posts, calendar dates, and event locations."><h2 class="nav-group-heading" id="nav-schedule">Schedule</h2></summary>
                    <ul>
                        <li><a href="engagements.php" class="nav-link<?php echo $active_nav === 'engagements' ? ' active' : ''; ?>"<?php echo $active_nav === 'engagements' ? ' aria-current="page"' : ''; ?> data-tooltip="Find event dates, hosts, speakers, and logistics for each engagement.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/></svg><span>Engagements</span>
                    </a></li>
                        <li><a href="media.php" class="nav-link<?= $active_nav === 'media' ? ' active' : '' ?>"<?= $active_nav === 'media' ? ' aria-current="page"' : '' ?> data-tooltip="Check how often people use the speaker links and QR codes in each media post.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="m10 8 6 4-6 4Z"/></svg><span>Media</span>
                        </a></li>
                        <li><a href="view_calendar.php" class="nav-link<?php echo $shell_current_page === 'view_calendar.php' ? ' active' : ''; ?>"<?php echo $shell_current_page === 'view_calendar.php' ? ' aria-current="page"' : ''; ?> data-tooltip="View engagements by month or subscribe to your schedule in a calendar app.">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><span>Calendar</span>
                </a></li>
                        <li><a href="map.php" class="nav-link<?php echo $active_nav === 'map' ? ' active' : ''; ?>"<?php echo $active_nav === 'map' ? ' aria-current="page"' : ''; ?> data-tooltip="Locate engagements on a map and find addresses that need attention.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m3 6 6-3 6 3 6-3v15l-6 3-6-3-6 3V6Z"/><path d="M9 3v15M15 6v15"/><circle cx="15" cy="11" r="2"/></svg><span>Map</span>
                    </a></li>
                    </ul>
                </details>
                <details class="nav-group nav-group-disclosure" data-nav-group="relationships"<?php echo ($nav_saved_state['relationships'] ?? true) ? ' open' : ''; ?>>
                    <summary data-tooltip="Look up hosts, contacts, speakers, and MessageMonkey connections."><h2 class="nav-group-heading" id="nav-relationships">Relationships</h2></summary>
                    <ul>
                        <li><a href="organizations.php" class="nav-link<?php echo $active_nav === 'organizations' ? ' active' : ''; ?>"<?php echo $active_nav === 'organizations' ? ' aria-current="page"' : ''; ?> data-tooltip="Look up a host organization, its contacts, and previous engagements.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 21V6l8-3v18M12 9h8v12M8 8v.01M8 12v.01M8 16v.01M16 13v.01M16 17v.01M2 21h20"/></svg><span>Organizations</span>
                    </a></li>
                        <li><a href="contacts.php" class="nav-link<?php echo $active_nav === 'contacts' ? ' active' : ''; ?>"<?php echo $active_nav === 'contacts' ? ' aria-current="page"' : ''; ?> data-tooltip="Find a person’s contact details, organization, and communication history.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><span>Contacts</span>
                    </a></li>
                        <li><a href="speakers.php" class="nav-link<?php echo $active_nav === 'speakers' ? ' active' : ''; ?>"<?php echo $active_nav === 'speakers' ? ' aria-current="page"' : ''; ?> data-tooltip="Look up speaker profiles and the resource links shared with audiences.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v2a7 7 0 0 0 14 0v-2M12 19v3M8 22h8"/></svg><span>Speakers</span>
                    </a></li>
                        <li><a href="audience.php" class="nav-link<?php echo $active_nav === 'audience' ? ' active' : ''; ?>"<?php echo $active_nav === 'audience' ? ' aria-current="page"' : ''; ?> data-tooltip="Find connections in MessageMonkey and check their subscription status and activity.">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="8" cy="7" r="3"/><circle cx="17" cy="8" r="2"/><path d="M2 21v-5a6 6 0 0 1 12 0v5M15 13a5 5 0 0 1 7 4v4"/></svg><span>Audience</span>
                    </a></li>
                    </ul>
                </details>
                <?php if ($user_role === 'admin' || $role_preview !== null): ?>
                <details class="nav-group nav-group-disclosure" data-nav-group="administration"<?php echo ($nav_saved_state['administration'] ?? false) ? ' open' : ''; ?>>
                    <summary
                        <?php if ($authenticated_superadmin && $user_role === 'admin'): ?>
                            data-preview-trigger aria-keyshortcuts="Control+Enter" aria-description="Control-click or press Control and Enter to preview access"
                            data-tooltip="Manage access and account settings. Control-click or press Control and Enter to preview another role."
                        <?php elseif ($user_role === 'admin'): ?>
                            data-tooltip="Find user records, administrator controls, and reimbursement settings."
                        <?php else: ?>
                            data-tooltip="Open this section to leave role preview and switch accounts."
                        <?php endif; ?>>
                        <h2 class="nav-group-heading" id="nav-administration">Administration</h2>
                    </summary>
                    <ul>
                        <?php if ($role_preview !== null): ?>
                        <li>
                            <form method="post" action="role_preview.php" class="account-identity-switch-form">
                                <?= csrfInput() ?>
                                <input type="hidden" name="role" value="superadmin">
                                <input type="hidden" name="return_to" value="accounts.php">
                                <button type="submit" class="nav-link admin-nav-link" aria-description="Ends role preview and opens Accounts" data-tooltip="End role preview and choose another account from the account list.">
                                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h18m-4-4 4 4-4 4M21 17H3m4-4-4 4 4 4"/></svg><span>Switch Account</span>
                                </button>
                            </form>
                        </li>
                        <?php elseif (isSuperAdmin()): ?>
                        <li><a href="accounts.php" class="nav-link admin-nav-link<?php echo $active_nav === 'accounts' ? ' active' : ''; ?>"<?php echo $active_nav === 'accounts' ? ' aria-current="page"' : ''; ?> data-tooltip="Open the account list and choose which account to work in.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h18m-4-4 4 4-4 4M21 17H3m4-4-4 4 4 4"/></svg><span>Switch Account</span>
                        </a></li>
                        <?php endif; ?>
                        <?php if ($user_role === 'admin'): ?>
                        <li><a href="<?php echo htmlspecialchars($admin_unlock_url, ENT_QUOTES, 'UTF-8'); ?>" class="nav-link admin-nav-link<?php echo $active_nav === 'admin_unlock' ? ' active' : ''; ?>" data-admin-unlock-link data-tooltip="Verify your identity to temporarily unlock protected administrator actions."<?php echo $active_nav === 'admin_unlock' ? ' aria-current="page"' : ''; ?>>
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 7.5-2M12 15v2"/></svg><span>Admin Unlock</span>
                        </a></li>
                        <?php if (accountsEnabled()): ?>
                        <?php if (!$demo_restricted): ?>
                        <li><a href="account_settings.php" class="nav-link admin-nav-link<?php echo $active_nav === 'account_settings' ? ' active' : ''; ?>"<?php echo $active_nav === 'account_settings' ? ' aria-current="page"' : ''; ?> data-tooltip="Update the account name, time zone, and default speaker.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h7M15 7h5M4 17h3M11 17h9"/><circle cx="13" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg><span>Account Settings</span>
                        </a></li>
                        <?php endif; ?>
                        <?php if (isSuperAdmin() && accountMailEnabled()): ?><li><a href="mail_review.php" class="nav-link admin-nav-link" data-tooltip="Review unassigned mail and route each message to the right account."><svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 6 9 7 9-7M12 15v1"/></svg><span>Mail Review</span><?php if ($nav_mail_review_count > 0): ?><span class="nav-notification-badge" aria-label="<?php echo $nav_mail_review_count; ?> Email<?php echo $nav_mail_review_count === 1 ? '' : 's'; ?> Awaiting Review"><?php echo $nav_mail_review_count; ?></span><?php endif; ?></a></li><?php endif; ?>
                        <?php endif; ?>
                        <li><a href="users.php" class="nav-link admin-nav-link<?php echo $active_nav === 'users' ? ' active' : ''; ?>"<?php echo $active_nav === 'users' ? ' aria-current="page"' : ''; ?> data-tooltip="<?= $demo_restricted ? 'Review your own demo user record and assigned role.' : 'Manage who can sign in and which roles they have.' ?>">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg><span>Users</span>
                        </a></li>
                        <?php if (!accountIsPrimary() || isSuperAdmin()): ?>
                        <li><a href="database_maintenance.php" class="nav-link admin-nav-link<?php echo $active_nav === 'database' ? ' active' : ''; ?>"<?php echo $active_nav === 'database' ? ' aria-current="page"' : ''; ?> data-tooltip="Check file storage, export an encrypted backup, and review restore instructions.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.66 3.58 3 8 3s8-1.34 8-3V5M4 11v6c0 1.66 3.58 3 8 3s8-1.34 8-3v-6"/></svg><span>Database</span>
                        </a></li>
                        <?php endif; ?>
                        <li><a href="reimbursement_setup.php" class="nav-link admin-nav-link<?php echo $active_nav === 'reimbursement_setup' ? ' active' : ''; ?>"<?php echo $active_nav === 'reimbursement_setup' ? ' aria-current="page"' : ''; ?> data-tooltip="Set the mileage rate and choose who receives reimbursement requests.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Expense Settings</span>
                        </a></li>
                        <?php if (isSuperAdmin()): ?>
                        <?php if (function_exists('aiCoachEnabled') && aiCoachEnabled()): ?>
                        <li><a href="ai_coach_requests.php" class="nav-link admin-nav-link<?php echo $active_nav === 'ai_coach' ? ' active' : ''; ?>"<?php echo $active_nav === 'ai_coach' ? ' aria-current="page"' : ''; ?> data-tooltip="Review questions and answers and flag guidance that needs correction.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M21 15a3 3 0 0 1-3 3H8l-5 4V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/></svg><span>AI Coach Requests</span>
                        </a></li>
                        <?php endif; ?>
                        <li><a href="network_diagnostics.php" class="nav-link admin-nav-link<?php echo $active_nav === 'network' ? ' active' : ''; ?>"<?php echo $active_nav === 'network' ? ' aria-current="page"' : ''; ?> data-tooltip="Find slow pages and downloads using load times reported by remote browsers.">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg><span>Network</span>
                        </a></li>
                        <?php endif; ?>
                        <?php endif; ?>
                    </ul>
                </details>
                <?php endif; ?>
            </nav>

            <nav class="utility-navigation" aria-label="Account and Application">
                <a href="audience.php?view=home" class="nav-link" data-tooltip="Open MessageMonkey to review recent email campaigns and audience growth.">
                    <?php readfile(__DIR__ . '/../assets/icons/message-monkey.svg'); ?><span>MessageMonkey</span>
                </a>
                <a href="help.php" class="nav-link<?php echo $active_nav === 'help' ? ' active' : ''; ?>"<?php echo $active_nav === 'help' ? ' aria-current="page"' : ''; ?> data-tooltip="Search step-by-step instructions for scheduling, follow-up, and account settings.">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H11a3 3 0 0 1 3 3v15a3 3 0 0 0-3-3H6.5A2.5 2.5 0 0 0 4 20.5v-15Z"/><path d="M20 5.5A2.5 2.5 0 0 0 17.5 3H14v18a3 3 0 0 1 3-3h.5a2.5 2.5 0 0 1 2.5 2.5v-15Z"/></svg><span>User Manual</span>
                </a>
                <?php if (aiCoachEnabled() && !empty($_SESSION['user_id'])): ?>
                <button type="button" class="nav-link coach-navigation-entry" data-coach-open data-tooltip="Ask how to complete a task and get step-by-step help for the page you are on." aria-controls="moed-coach" aria-expanded="false">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M21 15a3 3 0 0 1-3 3H8l-5 4V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/></svg><span>AI Coach</span>
                </button>
                <?php endif; ?>
                <button type="button" class="nav-link theme-toggle-button" data-theme-toggle data-tooltip="Switch between light and dark themes for MOED and MessageMonkey in this browser." aria-label="Switch to Dark Theme">
                    <svg class="theme-icon-light" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"/></svg>
                    <svg class="theme-icon-dark" aria-hidden="true" viewBox="0 0 24 24"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/></svg><span class="theme-label">Dark Theme</span>
                </button>
            </nav>
        </div>

        <?php include __DIR__ . '/quick-jump.php'; ?>
        <div class="sidebar-account">
            <a href="profile.php" class="sidebar-account-link<?php echo $active_nav === 'profile' ? ' active' : ''; ?>"
                <?php if ($active_nav === 'profile'): ?>aria-current="<?php echo $shell_current_page === 'profile.php' ? 'page' : 'location'; ?>"<?php endif; ?>
                aria-label="Open Profile for <?php echo htmlspecialchars($user_display_name, ENT_QUOTES, 'UTF-8'); ?>" data-tooltip="Update your personal details, profile picture, and time zone.">
                <img class="account-avatar" src="profile_picture.php?v=<?php echo $profile_picture_version; ?>" alt="">
                <span class="account-copy"><strong><?php echo htmlspecialchars($user_display_name, ENT_QUOTES, 'UTF-8'); ?></strong><small><?php echo htmlspecialchars($role_preview === null ? (accountsEnabled() ? accountRoleLabel(['role' => $user_role, 'is_superadmin' => isSuperAdmin()]) : ucfirst($user_role)) : $role_preview_label . ' Preview', ENT_QUOTES, 'UTF-8'); ?></small></span>
            </a>
            <form method="post" action="logout.php" id="logout-form" class="sidebar-logout-form">
                <?php echo csrfInput(); ?>
                <button type="submit" class="sidebar-logout-button" aria-label="Log Out <?php echo htmlspecialchars($username); ?>" data-tooltip="End your current session and return to the sign-in page.">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5M15 12H3M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg>
                </button>
            </form>
        </div>
    </div>
    <button type="button" class="sidebar-backdrop" data-nav-backdrop aria-label="Close Navigation" tabindex="-1"></button>
</header>
<?php if ($authenticated_superadmin && $user_role === 'admin'): ?>
<dialog class="confirmation-dialog" id="role-preview-dialog" aria-labelledby="role-preview-title">
    <h2 id="role-preview-title">Preview Access</h2>
    <form method="post" action="role_preview.php" class="role-preview-control">
        <?php echo csrfInput(); ?>
        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($role_preview_return_url, ENT_QUOTES, 'UTF-8'); ?>">
        <label for="role-preview-role">View As</label>
        <select name="role" id="role-preview-role" autofocus>
            <?php if ($role_preview !== 'admin'): ?>
            <option value="superadmin"<?php echo $role_preview === null ? ' selected' : ''; ?>>SuperAdmin</option>
            <?php endif; ?>
            <option value="admin"<?php echo $role_preview === 'admin' ? ' selected' : ''; ?>>Administrator</option>
            <option value="editor"<?php echo $role_preview === 'editor' ? ' selected' : ''; ?>>Editor</option>
            <option value="reviewer"<?php echo $role_preview === 'reviewer' ? ' selected' : ''; ?>>Reviewer</option>
        </select>
        <p>Navigation and permissions reflect the selected role. Actions still affect live data.</p>
        <div class="confirmation-dialog-actions">
            <button type="button" class="button-secondary" data-cancel-preview>Cancel</button>
            <button type="submit" class="button-primary">Apply</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
<div id="app-content-start" tabindex="-1"></div>
<?php renderScript('assets/js/theme.min.js', false); ?>
<?php renderScript('assets/js/app-shell.min.js', false); ?>
<?php renderScript('assets/js/phone-input.min.js'); ?>

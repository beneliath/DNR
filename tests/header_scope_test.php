<?php

function expectHeaderScope($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "Header scope test failed: {$message}\n");
        exit(1);
    }
}

function csrfInput()
{
    return '';
}

function actionIconSvg($action)
{
    return '<svg aria-hidden="true" data-test-action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '"></svg>';
}

function renderScript($path, $defer = true)
{
    echo '<script src="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '"'
        . ($defer ? ' defer' : '') . '></script>';
}

function assetUrl($path)
{
    return $path . (str_contains($path, '?') ? '&' : '?') . 'v=test';
}

function safeRolePreviewReturnUrl($return_url, $role)
{
    return (string) $return_url;
}

function activeRolePreview()
{
    return authenticatedSuperAdmin() ? ($_SESSION['_role_preview'] ?? null) : null;
}

$_SERVER['PHP_SELF'] = '/contacts.php';
$_SERVER['QUERY_STRING'] = 'status=archived&cursor=example';
$_SESSION = [
    'username' => 'Test User',
    'role' => 'admin',
];
$current_page = 2;

ob_start();
include __DIR__ . '/../src/templates/header.php';
$header_markup = ob_get_clean();

expectHeaderScope($current_page === 2, 'The shared header must not overwrite a page\'s pagination state.');
expectHeaderScope($shell_current_page === 'contacts.php', 'The header should retain its own active-page state.');
expectHeaderScope(
    substr_count($header_markup, 'class="app-brand-logo"') === 1
        && str_contains($header_markup, 'class="app-brand-logo" data-theme-logo')
        && str_contains($header_markup, '<noscript><img src="assets/dnr-logo-sidebar.svg?v=test"')
        && str_contains($header_markup, 'data-light-src="assets/dnr-logo-sidebar.svg?v=test" data-dark-src="assets/dnr-logo-dark.svg?v=test"')
        && str_contains($header_markup, 'width="168" height="39"'),
    'The sidebar should use the sun or moon logo without changing the dark-background lettering.'
);
expectHeaderScope(
    str_contains($header_markup, 'data-nav-preference-cookie="dnr_sidebar_')
        && !str_contains($header_markup, 'nav-state-loading'),
    'The sidebar should render without hiding its search control during navigation.'
);
$nav_cookie = 'dnr_sidebar_' . substr(hash('sha256', 'Test User'), 0, 12);
$_COOKIE[$nav_cookie] = 'work=0,schedule=0,relationships=0,administration=1';
ob_start();
include __DIR__ . '/../src/templates/header.php';
$saved_header_markup = ob_get_clean();
unset($_COOKIE[$nav_cookie]);
expectHeaderScope(
    preg_match('/data-nav-group="work">\s*<summary>/', $saved_header_markup) === 1
        && preg_match('/data-nav-group="schedule">\s*<summary>/', $saved_header_markup) === 1
        && preg_match('/data-nav-group="relationships">\s*<summary>/', $saved_header_markup) === 1
        && preg_match('/data-nav-group="administration" open>\s*<summary>/', $saved_header_markup) === 1,
    'The server should render saved sidebar groups before the browser paints the next page.'
);
expectHeaderScope(
    substr_count($header_markup, 'class="mobile-brand-logo"') === 1
        && str_contains($header_markup, 'class="mobile-brand-logo" data-theme-logo')
        && str_contains($header_markup, '<noscript><img src="assets/dnr-logo.svg?rev=mobile-crop-1&amp;v=test"')
        && str_contains($header_markup, 'data-light-src="assets/dnr-logo.svg?rev=mobile-crop-1&amp;v=test"')
        && str_contains($header_markup, 'data-dark-src="assets/dnr-logo-dark.svg?rev=mobile-dark-1&amp;v=test"')
        && str_contains($header_markup, 'width="160" height="37"'),
    'The current theme-aware DNR logo should render in the mobile application bar.'
);
expectHeaderScope(!str_contains($header_markup, 'app-brand-copy'), 'The desktop sidebar should not retain the previous text-only brand.');
expectHeaderScope(
    !str_contains($header_markup, 'operations.php')
        && !str_contains($header_markup, '<span>Operations</span>'),
    'The primary navigation should not expose the internal Operations dashboard.'
);
expectHeaderScope(
    preg_match(
        '/id="nav-work">Work<\/h2>.*<span>Dashboard<\/span>.*<span>Tasks<\/span>.*<span>Booking Pipeline<\/span>.*<span>Inbox<\/span>.*id="nav-schedule">Schedule<\/h2>.*<span>Engagements<\/span>.*<span>Media<\/span>.*<span>Calendar<\/span>.*<span>Map<\/span>.*id="nav-relationships">Relationships<\/h2>.*<span>Organizations<\/span>.*<span>Contacts<\/span>.*id="nav-administration">Administration<\/h2>/s',
        $header_markup
    ) === 1,
    'Navigation should group daily work, scheduling, relationships, and administration with Calendar in Schedule.'
);
expectHeaderScope(
    str_contains($header_markup, '<a class="app-brand" href="dashboard.php"')
        && str_contains($header_markup, '<a href="dashboard.php" class="mobile-brand"'),
    'Desktop and mobile brand links should return to the daily dashboard.'
);
expectHeaderScope(
    substr_count($header_markup, 'class="nav-link admin-nav-link') === 4
        && str_contains($header_markup, '<span>Admin Unlock</span>')
        && str_contains($header_markup, '<span>Users</span>')
        && str_contains($header_markup, '<span>Database</span>')
        && !str_contains($header_markup, '<span>Network</span>')
        && !str_contains($header_markup, '<span>AI Coach Requests</span>')
        && str_contains($header_markup, '<span>Expense Settings</span>'),
    'Administrator-only navigation links should carry the dedicated visual treatment.'
);

foreach ([
    ['active' => 7, 'total' => 9, 'overdue' => 3, 'today' => 1, 'count' => 4, 'label' => '4'],
    ['active' => 7, 'total' => 9, 'overdue' => 3, 'today' => 0, 'count' => 3, 'label' => '3'],
    ['active' => 7, 'total' => 9, 'overdue' => 0, 'today' => 2, 'count' => 2, 'label' => '2'],
    ['active' => 7, 'total' => 9, 'overdue' => 0, 'today' => 0, 'count' => 0, 'label' => null],
    ['active' => 120, 'total' => 125, 'overdue' => 60, 'today' => 39, 'count' => 99, 'label' => '99'],
    ['active' => 120, 'total' => 125, 'overdue' => 60, 'today' => 40, 'count' => 100, 'label' => '99+'],
] as $badge_case) {
    $_SESSION['user_id'] = 1;
    $request_reminder_counts = [
        'active' => $badge_case['active'],
        'total' => $badge_case['total'],
        'dashboard_overdue' => $badge_case['overdue'],
        'dashboard_today' => $badge_case['today'],
    ];
    ob_start();
    include __DIR__ . '/../src/templates/header.php';
    $badge_markup = ob_get_clean();
    $has_badge = preg_match(
        '/class="nav-notification-badge" aria-label="([^"]+)">([^<]+)<\/span>/',
        $badge_markup,
        $badge_match
    ) === 1;
    expectHeaderScope(
        $badge_case['label'] === null
            ? !$has_badge
            : $has_badge
                && $badge_match[1] === $badge_case['count'] . ' Overdue or Due Today Tasks Assigned to You'
                && $badge_match[2] === $badge_case['label'],
        'Tasks should count only personal overdue and due-today tasks, exclude future tasks and shared reminders, hide zero, and cap large counts.'
    );
}
unset($_SESSION['user_id'], $request_reminder_counts);

expectHeaderScope(
    !str_contains($header_markup, 'class="role-preview-control"')
        && !str_contains($header_markup, 'data-role-preview-banner'),
    'Ordinary administrators must not see preview controls or a preview banner.'
);

foreach (['editor', 'reviewer'] as $non_admin_role) {
    $_SESSION = [
        'username' => 'Test User',
        'role' => $non_admin_role,
        'authenticated_role' => $non_admin_role,
    ];
    ob_start();
    include __DIR__ . '/../src/templates/header.php';
    $non_admin_markup = ob_get_clean();
    expectHeaderScope(
        str_contains($non_admin_markup, 'data-giving-shortcut') === ($non_admin_role === 'editor'),
        'Giving Dashboard shortcuts must follow the effective role.'
    );
    expectHeaderScope(
        !str_contains($non_admin_markup, 'class="role-preview-control"'),
        ucfirst($non_admin_role) . ' accounts must not see the Administrator role-preview control.'
    );
}

putenv('DNR_ACCOUNTS_ENABLED=1');
$_SESSION = ['username' => 'Test User', 'role' => 'admin', 'authenticated_role' => 'admin', 'auth_complete' => true];
ob_start();
include __DIR__ . '/../src/templates/header.php';
$account_admin_markup = ob_get_clean();
expectHeaderScope(!str_contains($account_admin_markup, 'Switch Account'), 'Account administrators cannot switch accounts.');
$_SESSION['is_superadmin'] = true;
$_SERVER['PHP_SELF'] = '/accounts.php';
ob_start();
include __DIR__ . '/../src/templates/header.php';
$superadmin_markup = ob_get_clean();
$_SERVER['PHP_SELF'] = '/contacts.php';
expectHeaderScope(
    !str_contains($superadmin_markup, 'account-identity-banner')
        && substr_count($superadmin_markup, 'href="accounts.php"') === 1
        && preg_match('~data-nav-group="administration"[^>]*>(?:(?!</details>).)*href="accounts.php"[^>]*aria-current="page"[^>]*>\s*<svg.*?</svg><span>Switch Account</span>~s', $superadmin_markup) === 1,
    'SuperAdmins get a single Switch Account link under Administration with the active page indicated.'
);
$_SESSION = [
    'username' => 'Test User',
    'role' => 'reviewer',
    'authenticated_role' => 'admin',
    'is_superadmin' => true,
    'auth_complete' => true,
    '_role_preview' => 'reviewer',
];
ob_start();
include __DIR__ . '/../src/templates/header.php';
$reviewer_preview_markup = ob_get_clean();
expectHeaderScope(
    !str_contains($reviewer_preview_markup, 'account-identity-banner')
        && preg_match('~data-nav-group="administration".*class="account-identity-switch-form".*name="role" value="superadmin".*name="return_to" value="accounts\.php".*<span>Switch Account</span>~s', $reviewer_preview_markup) === 1
        && !str_contains($reviewer_preview_markup, 'href="accounts.php"'),
    'Switch Account in role preview must leave preview via the SuperAdmin return form.'
);
expectHeaderScope(
    str_contains($reviewer_preview_markup, 'data-role-preview-banner')
        && str_contains($reviewer_preview_markup, '<strong>Viewing as Reviewer</strong>')
        && str_contains($reviewer_preview_markup, 'Actions still affect live data.')
        && preg_match(
            '/class="role-preview-return-form".*name="role" value="superadmin".*name="return_to" value="contacts\.php\?status=archived&amp;cursor=example".*>Return to SuperAdmin<\/button>/s',
            $reviewer_preview_markup
        ) === 1
        && str_contains($reviewer_preview_markup, '>Return to SuperAdmin</button>'),
    'Reviewer preview should show a persistent warning and return to the current page with SuperAdmin access.'
);
expectHeaderScope(
    !str_contains($reviewer_preview_markup, '<span>Inbox</span>')
        && !str_contains($reviewer_preview_markup, '<span>Users</span>')
        && !str_contains($reviewer_preview_markup, '<span>Database</span>')
        && !str_contains($reviewer_preview_markup, '<span>Network</span>')
        && !str_contains($reviewer_preview_markup, 'data-preview-trigger'),
    'Reviewer preview should hide Editor and Administrator navigation while retaining the return banner.'
);

$_SESSION = [
    'username' => 'Test User',
    'role' => 'editor',
    'authenticated_role' => 'admin',
    'is_superadmin' => true,
    'auth_complete' => true,
    '_role_preview' => 'editor',
];
ob_start();
include __DIR__ . '/../src/templates/header.php';
$editor_preview_markup = ob_get_clean();
expectHeaderScope(
    str_contains($editor_preview_markup, '<strong>Viewing as Editor</strong>')
        && str_contains($editor_preview_markup, '<span>Inbox</span>')
        && !str_contains($editor_preview_markup, '<span>Users</span>')
        && !str_contains($editor_preview_markup, '<span>Database</span>')
        && !str_contains($editor_preview_markup, '<span>Network</span>'),
    'Editor preview should retain Editor navigation while hiding Administrator-only areas.'
);
$_SESSION['role'] = $_SESSION['_role_preview'] = 'admin';
ob_start();
include __DIR__ . '/../src/templates/header.php';
$admin_preview_markup = ob_get_clean();
expectHeaderScope(
    str_contains($admin_preview_markup, '<strong>Viewing as Administrator</strong>')
        && str_contains($admin_preview_markup, '<span>Users</span>')
        && str_contains($admin_preview_markup, 'class="role-preview-control"')
        && !str_contains($admin_preview_markup, '<option value="superadmin"')
        && str_contains($admin_preview_markup, '>Return to SuperAdmin</button>')
        && !str_contains($admin_preview_markup, '<span>Network</span>')
        && !str_contains($admin_preview_markup, '<span>AI Coach Requests</span>'),
    'Administrator preview keeps account administration and the return control but hides SuperAdmin views.'
);
putenv('DNR_ACCOUNTS_ENABLED');
expectHeaderScope(
    str_contains($header_markup, 'href="help.php"')
        && str_contains($header_markup, '<span>User Manual</span>'),
    'The in-app user manual should be available from the shared utility navigation.'
);
expectHeaderScope(
    preg_match(
        '/<nav class="utility-navigation"[^>]*>\s*<a href="audience\.php\?view=home"[^>]*>.*?<span>MessageMonkey<\/span>\s*<\/a>\s*<a href="help\.php"[^>]*>.*?<span>User Manual<\/span>.*<span class="theme-label">Dark Theme<\/span>/s',
        $header_markup
    ) === 1
        && !str_contains($header_markup, 'href="two_factor_settings.php"')
        && !str_contains($header_markup, 'href="mattermost.php"'),
    'Utility navigation should list MessageMonkey Home, help, and appearance. Account Security and Mattermost belong on My Profile.'
);
expectHeaderScope(
    str_contains($header_markup, 'class="sidebar-account-link"'),
    'The profile tile should be inactive outside My Profile.'
);
$original_shell_page = $_SERVER['PHP_SELF'];
foreach (['profile.php', 'two_factor_settings.php', 'setup_2fa.php', 'two_factor_recovery_codes.php', 'mattermost.php'] as $profile_route) {
    $_SERVER['PHP_SELF'] = '/' . $profile_route;
    ob_start();
    include __DIR__ . '/../src/templates/header.php';
    $profile_header_markup = ob_get_clean();
    $expected_current = $profile_route === 'profile.php' ? 'page' : 'location';
    expectHeaderScope(
        preg_match('/<a href="profile\.php" class="sidebar-account-link active"\s+aria-current="' . $expected_current . '"/', $profile_header_markup) === 1,
        $profile_route . ' should highlight the sidebar profile tile.'
    );
}
$_SERVER['PHP_SELF'] = '/view_calendar.php';
ob_start();
include __DIR__ . '/../src/templates/header.php';
$calendar_header_markup = ob_get_clean();
expectHeaderScope(
    str_contains($calendar_header_markup, 'href="view_calendar.php" class="nav-link active" aria-current="page"')
        && str_contains($calendar_header_markup, 'href="profile.php" class="sidebar-account-link"'),
    'Calendar, including its subscription section, should highlight Calendar in the sidebar.'
);
$_SERVER['PHP_SELF'] = $original_shell_page;

foreach (['recover_password.php'] as $authentication_page) {
    $authentication_markup = file_get_contents(__DIR__ . '/../src/' . $authentication_page);
    expectHeaderScope(
        str_contains($authentication_markup, 'applicationBrandName()')
            && str_contains($authentication_markup, 'applicationBrandNativeName()'),
        $authentication_page . ' should render the configured deployment brand.'
    );
    expectHeaderScope(!str_contains($authentication_markup, 'app-brand-mark'), $authentication_page . ' should not render a separate logo mark.');
}

$login_markup = file_get_contents(__DIR__ . '/../src/login.php');
expectHeaderScope(
    substr_count($login_markup, 'class="auth-brand-logo"') === 1
        && str_contains($login_markup, 'data-theme-logo')
        && str_contains($login_markup, "assetUrl(applicationBrandLogo('light') . '?rev=sidebar-crop-1')")
        && str_contains($login_markup, "assetUrl(applicationBrandLogo('dark') . '?rev=sidebar-dark-1')")
        && str_contains($login_markup, 'width="320" height="74"'),
    'The login page should render one responsive DNR logo with light- and dark-theme sources.'
);

$verification_markup = file_get_contents(__DIR__ . '/../src/verify_2fa.php');
expectHeaderScope(
    substr_count($verification_markup, 'class="auth-brand-logo"') === 1
        && str_contains($verification_markup, 'data-theme-logo')
        && str_contains($verification_markup, "assetUrl(applicationBrandLogo('light') . '?rev=sidebar-crop-1')")
        && str_contains($verification_markup, "assetUrl(applicationBrandLogo('dark') . '?rev=sidebar-dark-1')")
        && str_contains($verification_markup, 'width="320" height="74"'),
    'The verification page should render one responsive DNR logo with light- and dark-theme sources.'
);

$configuration_source = file_get_contents(__DIR__ . '/../src/config.php');
$footer_source = file_get_contents(__DIR__ . '/../src/templates/app-footer.php');
$version = trim((string) file_get_contents(__DIR__ . '/../VERSION'));
$modern_styles = file_get_contents(__DIR__ . '/../src/assets/css/modern.css');
$theme_source = file_get_contents(__DIR__ . '/../src/assets/js/theme.js');
expectHeaderScope(
    preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?\z/', $version) === 1
        && str_contains($configuration_source, "define('APP_VERSION', applicationVersion());"),
    'The application version should be valid and come from the single release metadata file.'
);
expectHeaderScope(
    str_contains($footer_source, "defined('APP_VERSION') ? APP_VERSION : 'dev'"),
    'The footer should render the configured application version.'
);
expectHeaderScope(
    !str_contains($configuration_source, 'APP_VERSION_COMMIT')
        && !str_contains($configuration_source, 'APP_VERSION_PUSHED_AT')
        && str_contains($footer_source, 'githubPushMetadata()')
        && str_contains($footer_source, '<time datetime=')
        && !str_contains($footer_source, '> pushed <time datetime=')
        && str_contains($footer_source, "'/commit/' . \$footer_push['commit']"),
    'The footer should show build-injected provenance without a tracked fallback.'
);
expectHeaderScope(
    str_contains($footer_source, 'githubRepositoryUrl()')
        && str_contains($footer_source, 'target="_blank"')
        && str_contains($footer_source, 'rel="noopener noreferrer"'),
    'The footer project name and version should safely open the GitHub project page in a new tab.'
);
expectHeaderScope(
    preg_match('/\.footer-link\s*\{[^}]*text-decoration:\s*none;/s', $modern_styles) === 1,
    'Footer links should not be underlined.'
);
$originalScript = $_SERVER['SCRIPT_NAME'];
foreach (['/dashboard.php', '/a/example/dashboard.php', '/contacts.php', '/a/example/audience.php', '/help.php'] as $script) {
    $_SERVER['SCRIPT_NAME'] = $script;
    ob_start();
    include __DIR__ . '/../src/templates/app-footer.php';
    $footer = ob_get_clean();
    $dashboard = basename($script) === 'dashboard.php';
    expectHeaderScope(
        str_contains(strip_tags($footer), '&copy; ' . date('Y') . ' · ' . githubRepositoryParts()[1] . ' ')
            && str_contains($footer, 'class="footer-link" href="' . githubRepositoryUrl() . '"'),
        "Show the copyright year and linked project without the repository owner on $script."
    );
    foreach (['class="footer-ascii-cat"', 'aria-label="ASCII Art Cat"', '(_Y_.)', 'Genesis 49:9,10 ... Revelation 5:5', 'Do you see Him?'] as $marker) {
        expectHeaderScope(substr_count($footer, $marker) === (int) $dashboard, "Only the MOED dashboard displays artwork and its caption ($script).");
    }
    if ($dashboard) {
        expectHeaderScope(str_contains($footer, "  (il),-''  (li),'  ((!.-'\n\nGenesis 49:9,10 ... Revelation 5:5"), 'Keep the blank line before the caption.');
    }
}
$_SERVER['SCRIPT_NAME'] = $originalScript;
$dashboard_styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/dashboard.css');
expectHeaderScope(
    preg_match('/\.app-footer \.footer-ascii-cat\s*\{[^}]*margin:\s*2lh 0 0;/s', $dashboard_styles) === 1
        && preg_match('/\.app-footer \.footer-ascii-cat\s*\{[^}]*font-family:\s*ui-monospace/s', $dashboard_styles) === 1
        && preg_match('/\.app-footer \.footer-ascii-cat\s*\{[^}]*font-size:\s*clamp\(0\.45rem, 1\.935vw, 0\.522rem\);/s', $dashboard_styles) === 1
        && preg_match('/\.app-footer \.footer-ascii-cat\s*\{[^}]*opacity:\s*0\.35;/s', $dashboard_styles) === 1
        && preg_match('/\.app-footer \.footer-ascii-cat\s*\{[^}]*white-space:\s*pre;/s', $dashboard_styles) === 1,
    'The ASCII cat should sit two lines below the copyright notice in a small, 35%-opacity, space-preserving monospace font.'
);
expectHeaderScope(
    preg_match('/@media \(max-width: 860px\).*?\.mobile-app-bar\s*\{(?=[^}]*display:\s*flex\s*!important)(?=[^}]*background:\s*var\(--surface\)\s*!important)(?![^}]*backdrop-filter)[^}]*\}/s', $modern_styles) === 1,
    'The responsive mobile application bar should override the desktop hidden state with a solid theme surface.'
);
expectHeaderScope(
    !str_contains($modern_styles, 'html.dark-mode body div:not(')
        && preg_match('/\.qr-code-preview-frame\s*\{[^}]*background:\s*#ffffff\s*!important;/s', $modern_styles) === 1,
    'Dark mode should preserve surfaced components while retaining the white QR scan surface.'
);
expectHeaderScope(
    preg_match('/\.app-brand-logo\s*\{[^}]*width:\s*100%;[^}]*max-width:\s*100%;[^}]*height:\s*auto;/s', $modern_styles) === 1
        && preg_match('/\.auth-brand-logo\s*\{[^}]*width:\s*100%;[^}]*max-width:\s*320px;[^}]*height:\s*auto;/s', $modern_styles) === 1
        && preg_match('/\.mobile-brand-logo\s*\{[^}]*width:\s*min\(100%, 160px\);[^}]*height:\s*auto;[^}]*max-height:\s*38px;/s', $modern_styles) === 1
        && preg_match('/html\.dark-mode \.app-sidebar nav\s*\{[^}]*background:\s*transparent\s*!important;/s', $modern_styles) === 1
        && preg_match('/\.auth-brand-copy strong\s*\{[^}]*font-size:\s*2\.53125rem;/s', $modern_styles) === 1,
    'The desktop, mobile, and authentication logos should scale cleanly and adapt to dark mode.'
);
expectHeaderScope(
    str_contains($modern_styles, '--admin-nav: #9a3f00;')
        && str_contains($modern_styles, '--admin-nav: #f4a261;')
        && preg_match('/\.nav-link\.admin-nav-link\s*\{[^}]*color:\s*var\(--admin-nav\)\s*!important;/s', $modern_styles) === 1
        && str_contains($modern_styles, 'html.dark-mode .app-sidebar .nav-link.admin-nav-link.active'),
    'Admin navigation should use accessible burnt-orange colors in light and dark themes.'
);
expectHeaderScope(
    !str_contains($admin_preview_markup, 'role-preview-disclosure')
        && str_contains($admin_preview_markup, 'data-preview-trigger')
        && !str_contains($header_markup, 'data-preview-trigger')
        && preg_match('~</header>\s*<dialog [^>]*id="role-preview-dialog".*<form method="post" action="role_preview.php".*name="return_to".*id="role-preview-role".*data-cancel-preview.*>Apply</button>.*</dialog>~s', $admin_preview_markup) === 1,
    'Only a SuperAdmin with Administration navigation gets the preview shortcut and a dialog outside the sidebar.'
);
expectHeaderScope(
    str_contains($theme_source, "document.querySelectorAll('[data-theme-logo]')")
        && str_contains($theme_source, 'isDark ? logo.dataset.darkSrc : logo.dataset.lightSrc'),
    'Theme changes should swap the single brand image between its light and dark sources.'
);
expectHeaderScope(
    str_contains($modern_styles, 'url("../fonts/rubik-latin-700.woff2")')
        && str_contains($modern_styles, 'url("../fonts/rubik-hebrew-700.woff2")')
        && preg_match('/\.auth-brand-copy strong\s*\{[^}]*font-family:\s*"Rubik"[^;}]*;[^}]*font-weight:\s*700;/s', $modern_styles) === 1,
    'Authentication text branding should use the self-hosted Rubik font at weight 700.'
);

echo "Header scope tests passed.\n";

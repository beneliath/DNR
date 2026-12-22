<?php

require_once __DIR__ . '/support/source_modules.php';


function expectHoverStyle($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$stylesheet = file_get_contents(__DIR__ . '/../src/assets/css/style.css');
$modern_stylesheet = file_get_contents(__DIR__ . '/../src/assets/css/modern.css');
$audit_log_page = file_get_contents(__DIR__ . '/../src/audit_log.php');
$audit_log_styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/audit_log.css');
$calendar_subscription_page = file_get_contents(__DIR__ . '/../src/view_calendar.php');
$calendar_subscription_script = file_get_contents(__DIR__ . '/../src/assets/js/calendar-subscription.js');
$calendar_subscription_styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/calendar_subscription.css');
$footer_template = file_get_contents(__DIR__ . '/../src/templates/footer.php');
$theme_script = file_get_contents(__DIR__ . '/../src/assets/js/theme.js');
$header_template = file_get_contents(__DIR__ . '/../src/templates/header.php');

expectHoverStyle(
    strpos($stylesheet, '--button-hover-color') === false
        && strpos(strtolower($stylesheet), '#f77f00') === false,
    'The legacy orange hover token should be removed from the base stylesheet.'
);
expectHoverStyle(
    strpos($stylesheet, '.filter-button,') !== false,
    'Audit filters and pagination controls should use the shared button styles.'
);
$shared_button_start = strpos($stylesheet, "/* Buttons */\n:where(");
$shared_button_end = $shared_button_start === false
    ? false
    : strpos($stylesheet, "\n}\n\n.login-button", $shared_button_start);
$shared_button_styles = $shared_button_start === false || $shared_button_end === false
    ? ''
    : substr($stylesheet, $shared_button_start, $shared_button_end - $shared_button_start);
expectHoverStyle(
    str_contains($shared_button_styles, '.button-secondary')
        && str_contains($shared_button_styles, 'text-decoration: none;'),
    'Secondary links styled as buttons should never retain browser link underlines.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '--control-hover-bg: #dbeafe;') !== false
        && strpos($modern_stylesheet, '--control-hover-bg: #243f73;') !== false,
    'List controls should define distinct, visible hover surfaces for both themes.'
);
expectHoverStyle(
    strpos($audit_log_styles, "background-color: var(--button-edit-color) !important;") !== false,
    'The Audit Log should apply its active selector color without relying on a cached stylesheet.'
);
expectHoverStyle(
    strpos($stylesheet, 'Consistent button hover feedback') === false,
    'The legacy catch-all hover rule should be removed.'
);

$legacy_hover_markers = ['button-hover-color', '#f77f00', '#ff8c00', '#ffa500', 'darkorange'];
// The email text palette deliberately offers orange. Exclude only its exact
// swatch array, including the bundled copy, rather than ignoring designer code.
$palette = file_get_contents(__DIR__ . '/../src/assets/js/audience-richtext-colors.mjs');
preg_match('/export const textColors = \[([^]]+)\]/', $palette, $palette_match);
preg_match_all('/#[a-f0-9]{6}/i', $palette_match[1] ?? '', $palette_colors);
$palette_pattern = '~\[\s*' . implode('\s*,\s*', array_map(
    static fn($color) => '[\'\"]' . preg_quote($color, '~') . '[\'\"]',
    $palette_colors[0]
)) . '\s*,?\s*\]~i';
$source_paths = [];
$source_iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS)
);
foreach ($source_iterator as $source_file) {
    // Generated map/chart bundles contain upstream named CSS color palettes.
    // These are not application hover styles. Scan their application sources
    // here; generated-asset checks verify that the bundles match those sources.
    if (in_array($source_file->getFilename(), ['map.min.js', 'map-pin.min.js', 'maplibre-worker.min.js', 'short-link-stats.min.js'], true)
        || preg_match('/^map-shared-[A-Z0-9]+\.min\.js$/', $source_file->getFilename()) === 1) {
        continue;
    }
    if (in_array(strtolower($source_file->getExtension()), ['php', 'css', 'js', 'mjs'], true)) {
        $source_paths[] = $source_file->getPathname();
    }
}
foreach ($source_paths as $source_path) {
    $source = strtolower(file_get_contents($source_path));
    if (in_array(basename($source_path), ['audience-richtext-colors.mjs', 'audience-designer.min.js'], true)) {
        $source = preg_replace($palette_pattern, '[]', $source);
    }
    foreach ($legacy_hover_markers as $marker) {
        expectHoverStyle(
            strpos($source, $marker) === false,
            basename($source_path) . ' should not contain the legacy orange hover marker ' . $marker . '.'
        );
    }
}
expectHoverStyle(
    strpos($modern_stylesheet, '/* Primary actions share one filled treatment across pages and dialogs. */') !== false
        && strpos($modern_stylesheet, 'border: 1px solid var(--border-strong) !important;') !== false
        && strpos($modern_stylesheet, 'background: var(--surface) !important;') !== false
        && strpos($modern_stylesheet, 'color: var(--primary-button-fg) !important;') !== false
        && strpos($modern_stylesheet, 'background: var(--primary) !important;') !== false,
    'Primary actions should use the shared filled treatment while secondary actions remain outlined.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '.button-primary, .action-primary, .button-add, .save-button, .save-event-button, .button-save, .register-button, .login-button, .add-org-button, button.security-button') !== false,
    'Creation, authentication, and security controls should use the same safe-action treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'background: var(--control-hover-bg) !important;') !== false
        && strpos($modern_stylesheet, 'border-color: var(--control-hover-border) !important;') !== false
        && strpos($modern_stylesheet, 'color: var(--control-hover-fg) !important;') !== false,
    'Secondary-action hover and keyboard-focus states should use the pale blue control treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body :is(.sort-button, .filter-button):hover') !== false,
    'Search-row and pagination controls should use the modern themed hover rule.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body :is(.cancel-button, .button-cancel, .back-button):hover') !== false
        && strpos($modern_stylesheet, 'background: var(--control-hover-bg) !important;') !== false,
    'Cancel and Back controls should use the modern theme-aware hover treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '.button-secondary, .cancel-button, .button-cancel, .back-button, .add-contact-btn, .add-presentation-btn, .archive-button, .restore-button):hover') !== false
        && strpos($footer_template, 'class="button-secondary"') !== false
        && strpos($footer_template, 'class="archive-button"') !== false,
    'Dialog and archive/restore workflow controls should use the same pale blue interaction treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body .export-button:hover') !== false
        && strpos($modern_stylesheet, 'background: var(--accent) !important;') !== false,
    'Copy and Download controls should use the modern theme-aware export treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body .reset-password-button:hover') !== false
        && strpos($modern_stylesheet, 'background: var(--action-archive) !important;') !== false,
    'Reset Password should use the modern theme-aware purple hover treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body .reset-two-factor-button:hover') !== false
        && strpos($modern_stylesheet, 'background: var(--action-reset-2fa) !important;') !== false,
    'Reset 2FA should use the modern theme-aware teal hover treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '.mobile-theme-button:hover') !== false
        && strpos($modern_stylesheet, '.theme-toggle-button:hover') !== false,
    'Desktop and mobile theme controls should use modern themed hover rules.'
);
expectHoverStyle(
    strpos($theme_script, "button.addEventListener('click', window.toggleTheme)") !== false,
    'Theme controls should register CSP-compatible click listeners.'
);
expectHoverStyle(
    strpos($header_template, "renderScript('assets/js/theme.min.js'") !== false
        && strpos($header_template, "renderScript('assets/js/app-shell.min.js'") !== false,
    'Changed shell scripts should use the centralized versioned asset renderer.'
);
foreach (['login.php', 'recover_password.php', 'setup_2fa.php', 'verify_2fa.php'] as $theme_page) {
    expectHoverStyle(
        strpos(
            file_get_contents(__DIR__ . '/../src/' . $theme_page),
            "renderScript('assets/js/theme.min.js'"
        ) !== false,
        $theme_page . ' should load the listener-enabled theme script through the versioned asset renderer.'
    );
}
expectHoverStyle(
    strpos($modern_stylesheet, ':is(#copy-calendar-url, #open-calendar-app):hover') !== false
        && strpos($modern_stylesheet, 'background: var(--control-hover-bg) !important;') !== false,
    'Calendar actions should share the modern theme-aware hover treatment.'
);
expectHoverStyle(
    strpos($modern_stylesheet, 'html body #open-calendar-app:hover') === false,
    'Open in Calendar App should not override the shared pale blue hover with a solid fill.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '#copy-calendar-url.is-copied') !== false
        && str_contains($calendar_subscription_page, 'class="action-icon calendar-copied-icon"')
        && str_contains($calendar_subscription_styles, "#copy-calendar-url.is-copied .calendar-copied-icon {\n    display: block;")
        && str_contains($calendar_subscription_script, "copyButton.classList.add('is-copied');")
        && str_contains($calendar_subscription_script, "copyButton.setAttribute('aria-label', 'Calendar URL Copied');")
        && !str_contains($calendar_subscription_script, 'copyButton.textContent'),
    'Copy URL should preserve its icons and show an accessible in-button success confirmation.'
);
expectHoverStyle(
    strpos($modern_stylesheet, '#open-calendar-app.is-opening') !== false
        && strpos($calendar_subscription_script, "openLink.textContent = 'Opening…';") !== false,
    'Open in calendar app should show an in-button activation confirmation.'
);
expectHoverStyle(
    strpos($calendar_subscription_page, '>Open in Calendar App</a>') !== false
        && strpos($calendar_subscription_script, "openLink.textContent = 'Open in Calendar App';") !== false,
    'Open in Calendar App should use title case in its initial and restored labels.'
);

expectHoverStyle(
    str_contains(readModuleSource(__DIR__ . '/../src/functions.php'), "assetUrl((string) \$style)")
        && str_contains(readModuleSource(__DIR__ . '/../src/functions.php'), 'assets/css/style.min.css')
        && str_contains(readModuleSource(__DIR__ . '/../src/functions.php'), "hash_file('sha256', \$local_path)")
        && str_contains(readModuleSource(__DIR__ . '/../src/functions.php'), "\$identity = 'h='"),
    'stylesheets should use content-fingerprint cache keys with a version fallback.'
);

expectHoverStyle(
    strpos($audit_log_page, 'class="button-add">Back to Users</a>') !== false
        && strpos(file_get_contents(__DIR__ . '/../src/users.php'), 'background-color: #001489 !important;') === false,
    'Audit Log navigation controls should inherit the shared surface button style.'
);

expectHoverStyle(
    str_contains(readModuleSource(__DIR__ . '/../src/functions.php'), 'assets/css/modern.min.css'),
    'the shared page head should load the modern control system.'
);

$interactive_markup_pattern = '/<(?:button\b|input\b[^>]*type=["\'](?:button|submit|reset)["\']|a\b[^>]*class=["\'][^"\']*(?:button|btn))/i';
foreach (glob(__DIR__ . '/../src/*.php') as $page_path) {
    $page_source = file_get_contents($page_path);
    if (stripos($page_source, '<!DOCTYPE html>') === false
        || preg_match($interactive_markup_pattern, $page_source) !== 1) {
        continue;
    }

    // The offline responder must carry its controls without the application head.
    if (basename($page_path) === 'maintenance.php') {
        $offline_styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/maintenance.min.css');
        expectHoverStyle(
            str_contains($page_source, "readfile(\$assets . '/css/pages/maintenance.min.css')")
                && str_contains($offline_styles, '.auth-theme-toggle:hover')
                && str_contains($offline_styles, '#landscape-motion:is(:hover,:focus-visible)')
                && str_contains($offline_styles, 'button:focus-visible'),
            'Maintenance theme and motion controls must include hover and keyboard focus styles offline.'
        );
        continue;
    }

    // This renderer produces branded, script-free public forms and iframe
    // previews, not a MOED shell page. Its rendered control contract is also
    // exercised by audience_collection_customization_test.php.
    if (basename($page_path) === 'audience_collection_render.php') {
        $public_styles = file_get_contents(__DIR__ . '/../src/assets/css/pages/audience-collection-public.min.css');
        expectHoverStyle(
            str_contains($page_source, "file_get_contents(__DIR__.'/assets/css/pages/audience-collection-public.min.css')")
                && str_contains($public_styles, 'button:hover,.button:hover')
                && str_contains($public_styles, 'button:focus-visible,a:focus-visible')
                && str_contains($page_source, '<style nonce='),
            'Public collection controls must keep branded hover, keyboard focus and nonce-scoped styles.'
        );
        continue;
    }

    expectHoverStyle(
        strpos($page_source, "templates/header.php") !== false
            || strpos($page_source, 'renderPageHead(') !== false,
        basename($page_path) . ' has interactive controls but does not load the modern button system.'
    );
}

echo "Button hover style tests passed.\n";

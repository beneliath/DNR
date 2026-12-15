<?php

require_once __DIR__ . '/support/source_modules.php';


function expectMinifiedAsset($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "Minified asset test failed: {$message}\n");
        exit(1);
    }
}

$asset_pairs = [
    'assets/css/style.css' => 'assets/css/style.min.css',
    'assets/css/modern.css' => 'assets/css/modern.min.css',
    'assets/js/main.js' => 'assets/js/main.min.js',
    'assets/js/theme.js' => 'assets/js/theme.min.js',
    'assets/js/app-shell.js' => 'assets/js/app-shell.min.js',
    'assets/js/admin-unlock.js' => 'assets/js/admin-unlock.min.js',
    'assets/js/footer.js' => 'assets/js/footer.min.js',
    'assets/js/network-performance.js' => 'assets/js/network-performance.min.js',
    'assets/js/phone-input.js' => 'assets/js/phone-input.min.js',
    'assets/js/profile.js' => 'assets/js/profile.min.js',
    'assets/js/contact-photo.js' => 'assets/js/contact-photo.min.js',
    'assets/js/calendar-subscription.js' => 'assets/js/calendar-subscription.min.js',
    'assets/js/database-backup.js' => 'assets/js/database-backup.min.js',
    'assets/js/network-diagnostics.js' => 'assets/js/network-diagnostics.min.js',
    'assets/js/task-form.js' => 'assets/js/task-form.min.js',
    'assets/js/form-reminders.js' => 'assets/js/form-reminders.min.js',
    'assets/css/form-reminders.css' => 'assets/css/form-reminders.min.css',
    'assets/js/presentation-form.js' => 'assets/js/presentation-form.min.js',
    'assets/js/engagement-contacts.js' => 'assets/js/engagement-contacts.min.js',
    'assets/js/engagement-lifecycle.js' => 'assets/js/engagement-lifecycle.min.js',
    'assets/js/inbound-mail.js' => 'assets/js/inbound-mail.min.js',
    'assets/js/user-manual.js' => 'assets/js/user-manual.min.js',
    'assets/js/ai-coach.js' => 'assets/js/ai-coach.min.js',
    'assets/css/pages/ai_coach_requests.css' => 'assets/css/pages/ai_coach_requests.min.css',
    'assets/css/pages/ai-coach.css' => 'assets/css/pages/ai-coach.min.css',
];
$bundled_assets = [
    'assets/css/map.min.css',
    'assets/js/map.min.js',
];

foreach ($asset_pairs as $source_asset => $minified_asset) {
    $source_path = __DIR__ . '/../src/' . $source_asset;
    $minified_path = __DIR__ . '/../src/' . $minified_asset;
    expectMinifiedAsset(is_file($minified_path), $minified_asset . ' should exist.');
    expectMinifiedAsset(
        filesize($minified_path) < filesize($source_path),
        $minified_asset . ' should be smaller than its readable source.'
    );
}

foreach ($bundled_assets as $bundled_asset) {
    $bundled_path = __DIR__ . '/../src/' . $bundled_asset;
    expectMinifiedAsset(is_file($bundled_path), $bundled_asset . ' should exist.');
    expectMinifiedAsset(filesize($bundled_path) > 0, $bundled_asset . ' should not be empty.');
}

$runtime_references = array_fill_keys(array_merge(array_values($asset_pairs), $bundled_assets), false);
$source_directory = new RecursiveDirectoryIterator(
    __DIR__ . '/../src',
    FilesystemIterator::SKIP_DOTS
);
$source_files = new RecursiveIteratorIterator($source_directory);

foreach ($source_files as $source_file) {
    if (!$source_file->isFile()
        || $source_file->getExtension() !== 'php'
        || $source_file->getFilename() === 'asset-manifest.php'
    ) {
        continue;
    }

    $page_path = $source_file->getPathname();
    $page_source = file_get_contents($page_path);
    foreach ($asset_pairs as $source_asset => $minified_asset) {
        expectMinifiedAsset(
            !str_contains($page_source, $source_asset),
            basename($page_path) . ' should not load the readable ' . $source_asset . ' asset.'
        );
        if (str_contains($page_source, $minified_asset)) {
            $runtime_references[$minified_asset] = true;
        }
    }
    foreach ($bundled_assets as $bundled_asset) {
        if (str_contains($page_source, $bundled_asset)) {
            $runtime_references[$bundled_asset] = true;
        }
    }
}

foreach ($runtime_references as $minified_asset => $is_referenced) {
    expectMinifiedAsset($is_referenced, $minified_asset . ' should be loaded by the application.');
}

$manifest_path = __DIR__ . '/../src/assets/asset-manifest.php';
$manifest = is_file($manifest_path) ? require $manifest_path : null;
expectMinifiedAsset(is_array($manifest), 'the generated asset fingerprint manifest should exist.');
foreach ($manifest as $asset => $fingerprint) {
    $asset_path = __DIR__ . '/../src/' . $asset;
    expectMinifiedAsset(
        is_file($asset_path)
            && preg_match('/\A[0-9a-f]{12}\z/', (string) $fingerprint) === 1
            && substr((string) hash_file('sha256', $asset_path), 0, 12) === $fingerprint,
        $asset . ' should match its generated fingerprint.'
    );
}
foreach (array_merge(array_values($asset_pairs), $bundled_assets, ['assets/favicon.svg']) as $runtime_asset) {
    expectMinifiedAsset(
        isset($manifest[$runtime_asset]),
        $runtime_asset . ' should have a build-time fingerprint.'
    );
}
$workspace = file_get_contents(__DIR__ . '/../src/assets/css/pages/workspace.min.css');
foreach (['inter-variable-4.1.woff2', 'inter-variable-italic-4.1.woff2'] as $font) {
    expectMinifiedAsset(
        isset($manifest['assets/fonts/' . $font])
            && str_contains($workspace, '../../fonts/' . $font)
            && file_get_contents(__DIR__ . '/../src/assets/fonts/' . $font, false, null, 0, 4) === 'wOF2',
        'The workspace should load the local variable face ' . $font . '.'
    );
}
$functions = readModuleSource(__DIR__ . '/../src/functions.php');
expectMinifiedAsset(
    is_string($functions)
        && str_contains($functions, "require \$manifest_path")
        && str_contains($functions, 'hash_file')
        && strpos($functions, "require \$manifest_path") < strpos($functions, 'hash_file'),
    'asset URLs should prefer the manifest while retaining a development fallback.'
);

echo "Minified asset tests passed.\n";

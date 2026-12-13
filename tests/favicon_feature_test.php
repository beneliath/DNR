<?php

declare(strict_types=1);

function expectFavicon(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Favicon feature test failed: {$message}\n");
        exit(1);
    }
}

require_once __DIR__ . '/../src/functions.php';

$favicon_path = __DIR__ . '/../src/assets/favicon.svg';
$favicon = file_get_contents($favicon_path);

expectFavicon(is_string($favicon), 'the favicon SVG should exist.');
expectFavicon(
    str_contains($favicon, 'viewBox="0 -11 120 120"')
        && str_contains($favicon, 'prefers-color-scheme: dark')
        && !str_contains($favicon, '<rect'),
    'the MOED icon should have a square transparent canvas and adapt to the browser theme.'
);

$assets = __DIR__ . '/../src/assets/';
$logo = file_get_contents($assets . 'dnr-logo.svg');
expectFavicon(
    file_get_contents($assets . 'dnr-logo-email.svg') === $logo,
    'the email masthead should use the same artwork as the light theme.'
);

function logoPaths(string $svg): array
{
    $document = new DOMDocument();
    expectFavicon($document->loadXML($svg), 'the artwork should be valid SVG.');
    $paths = [];
    foreach ($document->getElementsByTagName('path') as $path) {
        $paths[] = [$path->getAttribute('class'), $path->getAttribute('d'), $path->getAttribute('fill')];
    }
    return $paths;
}

$icon = logoPaths($favicon);
$light = logoPaths($logo);
$dark = logoPaths(file_get_contents($assets . 'dnr-logo-dark.svg'));
$sidebar = logoPaths(file_get_contents($assets . 'dnr-logo-sidebar.svg'));
expectFavicon($dark[0][2] === '#ffffff' && $sidebar[0][2] === '#ffca6b', 'the sidebar should switch from an orange sun to a white moon.');
expectFavicon($light[3][2] === $light[0][2] && $sidebar[3][2] === $sidebar[0][2],
    'the light theme horizon should match the sun on both backgrounds.');
expectFavicon($dark[3][2] === '#f3f3ff', 'the dark theme should retain its pale horizon.');
expectFavicon(array_column($sidebar, 1) === array_column($dark, 1)
    && array_slice($sidebar, 1, 2) === array_slice($dark, 1, 2)
    && array_slice($sidebar, 4) === array_slice($dark, 4),
    'only the sun and horizon colors should change on the sidebar.');
expectFavicon(count($icon) === 4, 'the icon should contain the sun, both ridges, and the horizon.');
expectFavicon($icon === array_slice($light, 0, 4), 'the icon should match the light logo.');
expectFavicon(count($light) === count($icon) + 3, 'the mountain should be the M, followed by only O, E, and D.');
expectFavicon(array_column($light, 1) === array_column($dark, 1), 'switching themes should preserve all logo paths.');
foreach ([$light, $dark] as $wordmark) {
    $letters = array_unique(array_column(array_slice($wordmark, count($icon)), 2));
    expectFavicon(count($letters) === 1 && $letters[0] !== $wordmark[3][2],
        'OED should share a muted color separate from the horizon of the mountain M.');
}
foreach ($icon as $index => [$name]) {
    expectFavicon(
        preg_match('/\.' . $name . '\s*\{\s*fill:\s*(#[a-f0-9]+)/', $favicon, $match) === 1
            && $dark[$index][2] === $match[1],
        "the icon should match the {$name} path on the dark logo."
    );
}

ob_start();
renderPageHead('Dashboard - MOED', ['styles' => []]);
$head = (string) ob_get_clean();

expectFavicon(
    preg_match(
        '/<title>Dashboard - MOED<\/title>\s*<link rel="icon" type="image\/svg\+xml" href="assets\/favicon\.svg\?h=[0-9a-f]{12}">/',
        $head
    ) === 1,
    'the shared page head should publish the fingerprinted SVG favicon on every rendered page.'
);
expectFavicon(
    preg_match('/<script src="assets\/js\/theme-init\.min\.js\?h=[0-9a-f]{12}"><\/script>/', $head) === 1,
    'the shared page head should initialize the theme before the page body renders.'
);

ob_start();
renderPageHead('Sign In', ['styles' => ['assets/css/modern.min.css'], 'scripts' => [['path' => 'assets/js/theme-init.min.js', 'defer' => false]]]);
$login_head = (string) ob_get_clean();
expectFavicon(
    substr_count($login_head, 'theme-init.min.js') === 1
        && strpos($login_head, 'theme-init.min.js') < strpos($login_head, 'modern.min.css'),
    'theme initialization should run once before the theme stylesheet, including on pages that request it explicitly.'
);

echo "Favicon feature tests passed.\n";

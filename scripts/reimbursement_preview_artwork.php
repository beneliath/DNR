<?php

declare(strict_types=1);

/** Embed the same assets as the in-app preview so the saved file works offline. */
function reimbursementPreviewArtwork(string $html): string
{
    $assets = [
        applicationBrandEmailLogo() => emailBrandLogoQuery(),
        'assets/daily-email-landscape-light.png' => ['v' => applicationVersion()],
    ];
    foreach ($assets as $path => $query) {
        $file = dirname(__DIR__) . '/src/' . $path;
        $data = 'data:' . mime_content_type($file) . ';base64,' . base64_encode(file_get_contents($file));
        $html = str_replace(htmlspecialchars(applicationPublicUrl($path, $query), ENT_QUOTES, 'UTF-8'), $data, $html, $replaced);
        if (!$replaced) throw new RuntimeException('Missing preview artwork ' . $path);
    }
    return $html;
}

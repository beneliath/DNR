<?php
declare(strict_types=1);

/** Show a browser capture. The print editions use their native-resolution figures. */
function renderManualExample(string $figure, string $caption, bool $inlineDialog = false): void
{
    $path = 'assets/docs/examples/' . $figure . '.png';
    $url = htmlspecialchars(assetUrl($path), ENT_QUOTES, 'UTF-8');
    // Reserve the capture's aspect ratio before lazy loading, including on deep links.
    [$width, $height] = getimagesize(dirname(__DIR__) . '/' . $path);
    $label = htmlspecialchars($caption, ENT_QUOTES, 'UTF-8');
    ?>
    <figure class="manual-screenshot">
        <?php if ($inlineDialog): ?>
            <?php $darkUrl = htmlspecialchars(assetUrl('assets/docs/examples/' . $figure . '-dark.png'), ENT_QUOTES, 'UTF-8'); ?>
            <img class="manual-dialog-dark" src="<?= $darkUrl ?>" width="<?= $width ?>" height="<?= $height ?>" alt="" loading="lazy" decoding="async">
            <img class="manual-dialog-light" src="<?= $url ?>" width="<?= $width ?>" height="<?= $height ?>" alt="" loading="lazy" decoding="async">
        <?php else: ?>
            <a href="<?= $url ?>" target="_blank" rel="noopener" aria-label="Enlarge <?= $label ?> (New Tab)">
                <img src="<?= $url ?>" width="<?= $width ?>" height="<?= $height ?>" alt="<?= $label ?>" loading="lazy" decoding="async">
            </a>
        <?php endif; ?>
        <figcaption><?= $label ?><?php if (!$inlineDialog): ?> <span aria-hidden="true">↗</span><?php endif; ?></figcaption>
    </figure>
    <?php
}

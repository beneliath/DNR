<?php
declare(strict_types=1);

/** Show a lightweight browser capture. The print editions use their native-resolution figures. */
function renderManualExample(string $figure, string $caption): void
{
    $url = htmlspecialchars(assetUrl('assets/docs/examples/' . $figure . '.png'), ENT_QUOTES, 'UTF-8');
    ?>
    <figure class="manual-screenshot">
        <a href="<?= $url ?>" target="_blank" rel="noopener" aria-label="<?= htmlspecialchars('Enlarge ' . $caption . ' (New Tab)', ENT_QUOTES, 'UTF-8') ?>">
            <img src="<?= $url ?>" alt="<?= htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') ?>" loading="lazy" decoding="async">
        </a>
        <figcaption><?= htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') ?> <span aria-hidden="true">↗</span></figcaption>
    </figure>
    <?php
}

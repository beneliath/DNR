<?php
// Both the dashboard sidebar and MessageMonkey toolbar stay dark in light mode.
$navigationLogoDark = applicationBrandLogo('dark');
$navigationLogoDay = $navigationLogoDark === 'assets/dnr-logo-dark.svg' ? 'assets/dnr-logo-sidebar.svg' : $navigationLogoDark;
$navigationLogoDayUrl = htmlspecialchars(assetUrl($navigationLogoDay), ENT_QUOTES, 'UTF-8');
$navigationLogoAlt = htmlspecialchars(applicationBrandName(), ENT_QUOTES, 'UTF-8');
?>
<img class="app-brand-logo" data-theme-logo
     data-light-src="<?= $navigationLogoDayUrl ?>" data-dark-src="<?= htmlspecialchars(assetUrl($navigationLogoDark), ENT_QUOTES, 'UTF-8') ?>"
     alt="<?= $navigationLogoAlt ?>" width="168" height="39">
<noscript><img src="<?= $navigationLogoDayUrl ?>" alt="<?= $navigationLogoAlt ?>" width="168" height="39"></noscript>

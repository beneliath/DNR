<?php
// Keep the text readable against a matching solid color when images are blocked.
$daylight = !empty($header['daylight']);
$landscapeUrl = applicationPublicUrl(
    $daylight ? 'assets/daily-email-landscape-light.png' : 'assets/daily-email-landscape.png',
    ['v' => applicationVersion()]
);
$bannerColor = $daylight ? '#eeedff' : '#222443';
$titleColor = $daylight ? '#1c203b' : '#ffffff';
[$logoWidth, $logoHeight] = isset($header['url']) ? [178, 41] : [227, 53];
?>
<!doctype html>
<html lang="en" style="color-scheme: light only; supported-color-schemes: light;">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light only">
    <meta name="supported-color-schemes" content="light">
    <title><?= $h($header['title']) ?></title>
    <style>
        :root { color-scheme: light only; supported-color-schemes: light; }
        body { -webkit-text-size-adjust:100%; }
        body, table, td, a { font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif; }
        table { border-collapse:separate; border-spacing:0; mso-table-lspace:0; mso-table-rspace:0; }
        td { padding:0; }
        a { text-decoration:none; }
        img { display:block; border:0; }
        a, td, h1, h2, h3 { word-wrap:break-word; overflow-wrap:anywhere; }
        .email-canvas { background-color:#f5f6fb!important; color:#1c203b!important; }
        .email-surface { background-color:#ffffff!important; color:#1c203b!important; }
        .report-banner { background-color:<?= $bannerColor ?>!important; color:<?= $titleColor ?>!important; }
        .task-row-overdue, .task-row-overdue .task-content-cell { background-color:#ffe8ee!important; }
        .task-row-today, .task-row-today .task-content-cell { background-color:#e4f2ff!important; }
        .task-edge-overdue { background-color:#d92d20!important; }
        .task-edge-today { background-color:#2563eb!important; }
        @media only screen and (max-width:620px) {
            .email-gutter { padding:14px 10px 24px!important; }
            .brand-row { padding:16px 14px!important; }
            .masthead-logo { width:138px!important; height:auto!important; }
            .masthead-action { font-size:12px!important; }
            .report-banner { padding:22px 18px 108px!important; background-size:auto 108px!important; background-position:right bottom!important; }
            .report-banner h1 { font-size:25px!important; }
            .report-copy { max-width:100%!important; }
            .summary-cell { padding:0 4px!important; font-size:12px!important; text-wrap:balance; }
            .summary-cell strong { font-size:24px!important; }
            .content-padding { padding-left:15px!important; padding-right:15px!important; }
            .mobile-column, .record-meta { display:block!important; width:100%!important; box-sizing:border-box!important; }
            .mobile-column { padding:0!important; }
            .mobile-column + .mobile-column { padding-top:14px!important; }
            .record-meta { padding:8px 0 0!important; text-align:left!important; }
            .record-meta span { margin:0 4px 2px 0!important; }
            .hide-mobile { display:none!important; }
            <?php if (isset($header['reference'])): ?>
            .reimbursement-email-expenses thead { display:none!important; }
            .reimbursement-email-expenses tbody,
            .reimbursement-email-expenses tr,
            .reimbursement-email-expenses td { display:block!important; width:auto!important; }
            .reimbursement-email-expenses tr { padding:10px 15px; border-top:1px solid #e1e4f0; }
            .reimbursement-email-expenses td { padding:5px 0!important; border:0!important; text-align:left!important; font-size:15px!important; }
            .reimbursement-email-label { display:block!important; margin-bottom:2px; }
            <?php endif; ?>
        }
        @media only screen and (max-width:380px) {
            .masthead-logo { width:115px!important; }
            .masthead-action { font-size:11px!important; }
            .summary-cell { font-size:11px!important; }
            .digest-shortcut strong { display:table!important; margin:5px auto 0!important; }
        }
    </style>
</head>
<body class="email-canvas" bgcolor="#f5f6fb" style="margin:0;padding:0;background:#f5f6fb;color:#1c203b">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;mso-hide:all"><?= $h($header['preheader']) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="email-canvas" bgcolor="#f5f6fb" style="width:100%;background:#f5f6fb">
<tr><td align="center" class="email-gutter" style="padding:28px 18px 36px">
    <!--[if mso]><table role="presentation" width="720" align="center"><tr><td><![endif]-->
    <table role="presentation" width="100%" align="center" cellpadding="0" cellspacing="0" style="width:100%;max-width:720px;table-layout:fixed;text-align:left">
        <tr><td>
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="width:100%;table-layout:fixed;border-radius:18px;background:#fff;border:1px solid #e1e4f0">
                <tr><td class="brand-row" style="padding:18px 26px">
                    <table role="presentation" width="100%" style="width:100%"><tr>
                        <td valign="middle">
                            <?php if (isset($header['url'])): ?><a href="<?= $h($header['url']) ?>" style="display:inline-block;vertical-align:middle"><?php endif; ?>
                            <img class="masthead-logo" src="<?= $h($header['logo']) ?>" alt="<?= $h($header['brand']) ?>" width="<?= $logoWidth ?>" height="<?= $logoHeight ?>" style="display:block;width:<?= $logoWidth ?>px;max-width:100%;height:auto;border:0">
                            <?php if (isset($header['url'])): ?></a><?php endif; ?>
                        </td>
                        <td align="right" valign="middle" style="padding-left:8px">
                            <?php if (isset($header['url'])): ?>
                                <a class="masthead-action" href="<?= $h($header['url']) ?>" style="color:#5146ce;font-size:13px;line-height:1.4;font-weight:700;text-decoration:none"><?= $h($header['action']) ?>&nbsp;→</a>
                            <?php else: ?>
                                <span style="font-size:11px;line-height:1.5;color:#606984">Request ID</span><br>
                                <strong class="masthead-action" style="font-size:13px;line-height:1.4;color:#404865"><?= $h($header['reference']) ?></strong>
                            <?php endif; ?>
                        </td>
                    </tr></table>
                </td></tr>
                <tr><td class="report-banner" background="<?= $h($landscapeUrl) ?>" bgcolor="<?= $bannerColor ?>" style="background-color:<?= $bannerColor ?>;background-image:url('<?= $h($landscapeUrl) ?>');background-position:right bottom;background-size:100% auto;background-repeat:no-repeat;color:<?= $titleColor ?>;padding:35px 28px">
                    <div class="report-copy" style="max-width:<?= isset($header['subtitle']) ? 59 : 50 ?>%;overflow-wrap:anywhere">
                        <div style="font-size:11px;line-height:16px;letter-spacing:1.6px;font-weight:700;text-transform:uppercase;color:<?= $daylight ? '#5146ce' : '#d5d1ff' ?>"><?= $h($header['kicker']) ?></div>
                        <h1 style="margin:11px 0 8px;color:<?= $titleColor ?>;font-size:31px;line-height:1.15;letter-spacing:-.035em;font-weight:750;text-wrap:balance"><?= $h($header['heading']) ?></h1>
                        <?php if (isset($header['subtitle'])): ?>
                        <p style="margin:0;color:<?= $daylight ? '#404865' : '#e1e4fa' ?>;font-size:15px;line-height:1.5"><?= $h($header['subtitle']) ?></p>
                        <?php endif; ?>
                    </div>
                </td></tr>
                <?php if (!empty($metrics)): ?>
                <tr><td style="padding:21px 0">
                    <table role="presentation" width="100%" style="table-layout:fixed;width:100%"><tr>
                    <?php foreach ($metrics as $index => $metric): ?>
                        <td align="center" valign="top" class="summary-cell" style="padding:0 8px;font-size:13px;line-height:1.35;color:#555e7b;font-weight:600;<?= $index ? 'border-left:1px solid #e1e4f0' : '' ?>">
                            <?php if (isset($metric['escapedUrl'])): ?><a href="<?= $metric['escapedUrl'] ?>" style="display:block;color:#555e7b;text-decoration:none"><?php endif; ?>
                            <strong style="display:block;font-size:29px;letter-spacing:-.03em;line-height:1.1;margin-bottom:6px;color:<?= $metric['color'] ?>"><?= number_format($metric['count']) ?></strong>
                            <?= $h($metric['label']) ?>
                            <?php if (isset($metric['escapedUrl'])): ?></a><?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    </tr></table>
                </td></tr>
                <?php endif; ?>

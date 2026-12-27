<?php
$header = [
    'title' => 'MessageMonkey Daily Audience Summary',
    'preheader' => $summary,
    'kicker' => 'MessageMonkey',
    'heading' => 'Daily Audience Summary',
    'subtitle' => $audienceName,
    'url' => $analyticsUrl,
    'action' => 'Audience Analytics',
    'logo' => $brandLogoUrl,
    'brand' => audienceSummaryLabel(applicationBrandLabel()) ?: 'MOED',
];
$metrics = [];
foreach ($sections as $kind => $section) {
    $metrics[] = ['label' => $section['title'], 'count' => count($groups[$kind]), 'color' => $section['color']];
}
$composition = ['Subscribed' => '#13815f', 'Unsubscribed' => '#d45158', 'Non-Subscribed' => '#878fba'];
require dirname(__DIR__) . '/report-email-header.php';
?>
                <tr><td align="center" bgcolor="#f8f9fd" style="border-top:1px solid #e1e4f0;border-radius:0 0 17px 17px;padding:13px 15px;color:#555e7b;font-size:12px;line-height:1.6">
                    <strong style="color:#404865">Reporting window (Chicago time)</strong><br><?= $h($window) ?>
                </td></tr>
            </table>
        </td></tr>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" bgcolor="#ffffff" class="email-surface" style="width:100%;background:#fff;border:1px solid #e1e4f0;border-radius:16px">
                <tr><td class="content-padding" style="padding:20px 22px">
                    <h2 style="margin:0 0 15px;font-size:19px;line-height:1.3;letter-spacing:-.025em;color:#1c203b">Current Audience</h2>
                    <table role="presentation" width="100%" style="width:100%"><tr>
                        <td style="color:#404865;font-size:14px;font-weight:600">Total Connections</td>
                        <td align="right" style="font-size:26px;letter-spacing:-.025em;color:#1c203b;font-weight:750"><?= number_format($audienceTotals['Total Connections']) ?></td>
                    </tr></table>
                    <?php if ($audienceTotals['Total Connections'] > 0): ?>
                    <table role="presentation" aria-hidden="true" width="100%" style="width:100%;table-layout:fixed;border-radius:5px;overflow:hidden;margin-top:10px"><tr>
                        <?php foreach ($composition as $label => $color):
                            if (!$audienceTotals[$label]) continue;
                            $percent = number_format($audienceTotals[$label] * 100 / $audienceTotals['Total Connections'], 3, '.', '');
                        ?>
                            <td bgcolor="<?= $color ?>" width="<?= $percent ?>%" height="8" style="height:8px;font-size:0;line-height:0">&nbsp;</td>
                        <?php endforeach; ?>
                    </tr></table>
                    <?php endif; ?>
                    <table role="presentation" width="100%" style="width:100%;table-layout:fixed;margin-top:16px">
                        <?php foreach ($composition as $label => $color): ?>
                        <tr>
                            <td width="17" style="width:17px;color:<?= $color ?>;font-size:14px;line-height:25px">●</td>
                            <td style="font-size:13px;line-height:25px;color:#555e7b"><?= $h($label) ?></td>
                            <td width="34%" align="right" style="color:#1c203b;font-size:14px;font-weight:600;font-variant-numeric:tabular-nums"><?= number_format($audienceTotals[$label]) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </table>
                </td></tr>
                <tr><td class="content-padding" bgcolor="#f8f9fd" style="padding:15px 22px;border-top:1px solid #e1e4f0;border-radius:0 0 15px 15px">
                    <table role="presentation" width="100%" style="width:100%;table-layout:fixed"><tr>
                        <?php foreach (['Total Cleaned','No Email Address','Total Archived'] as $label): ?>
                            <td class="mobile-column" style="<?= $label === 'Total Archived' ? '' : 'padding-right:18px' ?>">
                                <table role="presentation" width="100%" style="width:100%"><tr>
                                    <td style="color:#555e7b;font-size:13px;line-height:1.6"><?= $h($label) ?></td>
                                    <td align="right" style="color:#1c203b;font-size:15px;font-weight:700"><?= number_format($audienceTotals[$label]) ?></td>
                                </tr></table>
                            </td>
                        <?php endforeach; ?>
                    </tr></table>
                </td></tr>
            </table>
        </td></tr>
        <?php foreach ($sections as $kind => $section): ?>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="width:100%;table-layout:fixed;background:#fff;border:1px solid #e1e4f0;border-radius:16px">
                <tr><td class="content-padding" style="padding:16px 22px">
                    <h2 style="margin:0;color:#1c203b;font-size:17px;letter-spacing:-.015em;line-height:1.4">
                        <?= $section['title'] ?>
                        <span style="display:inline-block;margin-left:5px;vertical-align:middle;padding:3px 8px;border-radius:7px;font-size:13px;background:<?= $section['tint'] ?>;color:<?= $section['color'] ?>"><?= number_format(count($groups[$kind])) ?></span>
                    </h2>
                    <?php if (!$groups[$kind]): ?>
                        <p style="margin:6px 0 0;color:#606984;font-size:13px;line-height:1.5"><?= $section['empty'] ?></p>
                    <?php endif; ?>
                </td></tr>
                <?php foreach ($groups[$kind] as $row): ?>
                <tr><td style="border-top:1px solid #e1e4f0">
                    <a class="content-padding" href="<?= $h($row['url']) ?>" style="display:block;padding:16px 22px;color:#1c203b;text-decoration:none;overflow-wrap:anywhere">
                        <strong style="color:#5146ce;font-size:16px;line-height:1.5"><?= $h($row['name']) ?></strong>
                        <?php if ($row['address'] !== ''): ?>
                            <span style="color:#555e7b;font-size:13px"> · <?= $h($row['address']) ?></span>
                        <?php endif; ?>
                        <span style="display:block;margin:7px 0 4px;color:#606984;font-size:12px;line-height:1.8">
                            <span style="margin-right:5px">Tags</span>
                            <?php if (!$row['tags']): ?><span>None</span><?php endif; ?>
                            <?php foreach ($row['tags'] as $tag): ?>
                                <span style="display:inline-block;box-sizing:border-box;max-width:100%;padding:3px 9px;margin:0 3px 4px 0;background:#eeedff;color:#433a9f;border-radius:7px;font-size:12px;line-height:1.4;vertical-align:middle;word-wrap:break-word;overflow-wrap:anywhere"><?= $h($tag) ?></span>
                            <?php endforeach; ?>
                        </span>
                        <span style="display:block;font-size:13px;line-height:1.55;color:#404865">Lifetime Giving · <strong style="color:#1c203b"><?= $h($row['lifetime_giving']) ?></strong></span>
                        <span style="display:block;font-size:13px;line-height:1.55;color:#404865"><?= $section['place'] ?> · <?= $h($row['location']) ?></span>
                        <?php if (!empty($row['current_estimate'])): ?>
                            <span style="display:block;font-size:13px;line-height:1.55;color:#404865">Current IP Estimate · <?= $h($row['current_estimate']) ?></span>
                        <?php endif; ?>
                        <span style="display:block;margin-top:2px;color:#606984;font-size:12px;line-height:1.55"><?= $section['action'] ?> · <?= $h($row['time']) ?></span>
                    </a>
                </td></tr>
                <?php endforeach; ?>
            </table>
        </td></tr>
        <?php endforeach; ?>
<?php
$footerAction = 'Open Audience Analytics';
require dirname(__DIR__) . '/report-email-footer.php';

<?php
$header = [
    'title' => $subject,
    'preheader' => $voided ? $instruction : $name . ' · ' . $total . ' · ' . $range,
    'daylight' => true,
    'kicker' => $voided ? 'Payment Update' : 'Expense Report',
    'heading' => $voided ? 'Reimbursement Request Voided' : 'Reimbursement Request',
    'subtitle' => $context['setup']['account_name'],
    'reference' => $request['request_hash'],
    'logo' => $forDelivery ? emailBrandLogoUrl() : applicationPublicUrl(applicationBrandEmailLogo(), emailBrandLogoQuery()),
    'brand' => applicationBrandLabel(),
];
$panel = 'width:100%;table-layout:fixed;border:1px solid #e1e4f0;border-radius:16px;background:#fff';
$copy = 'padding:20px 22px;font-size:15px;line-height:1.6;color:#404865';
$sectionHeading = 'margin:0;font-size:18px;line-height:1.4;letter-spacing:-.025em;color:#1c203b';
require __DIR__ . '/report-email-header.php';
?>
                <?php if ($voided): ?>
                <tr><td class="content-padding" bgcolor="#fff0ee" style="padding:16px 22px;color:#912018;font-size:15px;line-height:1.55">
                    <strong style="display:block;font-size:12px;letter-spacing:1.4px;margin-bottom:4px">VOIDED</strong>
                    <strong><?= $h($instruction) ?></strong>
                </td></tr>
                <?php endif; ?>
                <tr><td class="content-padding" style="padding:20px 22px">
                    <table role="presentation" width="100%" style="width:100%">
                        <tr>
                            <td style="font-size:14px;line-height:1.5;color:#404865;font-weight:600"><?= $voided ? 'Original Request Total' : 'Total Amount Due' ?></td>
                            <td align="right" style="font-size:26px;line-height:1.25;font-weight:750;letter-spacing:-.025em;color:<?= $voided ? '#912018;text-decoration:line-through' : '#5146ce' ?>"><?= $h($total) ?></td>
                        </tr>
                    </table>
                    <p style="margin:10px 0 0;font-size:14px;line-height:1.6;color:#404865">
                        <strong>Expenses</strong> &nbsp;<?= count($context['items']) ?>
                        <?php if (!$voided): ?>&nbsp; · &nbsp;<strong>Receipts</strong> &nbsp;<?= count($context['receipts']) ?><?php endif; ?>
                    </p>
                </td></tr>
                <tr><td align="center" bgcolor="#f8f9fd" style="padding:13px 12px;border-top:1px solid #e1e4f0;border-radius:0 0 17px 17px;color:#555e7b;font-size:13px;line-height:1.6">
                    <?php if ($request['start_date'] === $request['end_date']): ?>
                        <strong style="color:#404865">Expense Date</strong> &nbsp;<?= $h($request['start_date']) ?>
                    <?php else: ?>
                        <strong style="color:#404865">Expense Dates</strong> &nbsp;<?= $h($range) ?>
                    <?php endif; ?>
                </td></tr>
            </table>
        </td></tr>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $panel ?>">
                <tr><td class="content-padding" style="<?= $copy ?>">
                    <?php if ($voided): ?>
                        <p style="margin:0 0 16px">This reimbursement request from <strong><?= $h($name) ?></strong> has been voided.</p>
                        <h2 style="<?= $sectionHeading ?>">Reason for Voiding</h2>
                        <p style="margin:6px 0 16px;white-space:pre-wrap;overflow-wrap:anywhere"><?= $h($reason) ?></p>
                        <p style="margin:0;padding-top:16px;border-top:1px solid #e1e4f0;font-size:14px;line-height:1.7">
                            <strong>Voided By</strong> &nbsp;<?= $h($actor) ?><br>
                            <strong>Voided At</strong> &nbsp;<?= $h($when) ?>
                        </p>
                        <p style="margin:16px 0"><?= $h($next) ?></p>
                        <p style="margin:0;color:#606984;font-size:13px"><?= $h($distribution) ?></p>
                    <?php else: ?>
                        <p style="margin:0 0 8px">Hello <?= $h($greeting) ?>,</p>
                        <p style="margin:0">Please process the following reimbursement request from <strong><?= $h($name) ?></strong>.</p>
                        <div data-reimbursement-note-preview>
                        <?php if ($note !== ''): ?>
                            <div style="margin:16px 0 0;background:#f5f5ff;border-radius:10px;padding:14px 16px">
                                <strong style="color:#433a9f;font-size:14px">Note from <?= $h($name) ?></strong>
                                <p style="margin:4px 0 0;white-space:pre-wrap;overflow-wrap:anywhere"><?= $h($note) ?></p>
                            </div>
                        <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </td></tr>
            </table>
        </td></tr>
        <?php if (!$voided):
            $cell = 'padding:14px 10px;border-top:1px solid #e1e4f0;vertical-align:top;word-wrap:break-word;overflow-wrap:anywhere';
            $label = 'display:none;mso-hide:all;color:#606984;font-size:12px;font-weight:600';
        ?>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $panel ?>">
                <tr><td class="content-padding" style="padding:16px 22px">
                    <h2 style="<?= $sectionHeading ?>">Expense Details</h2>
                </td></tr>
                <tr><td>
                    <table class="reimbursement-email-expenses" width="100%" style="width:100%;table-layout:fixed;font-size:14px;line-height:1.5;color:#404865">
                        <thead><tr bgcolor="#f8f9fd" style="background:#f8f9fd;font-size:13px">
                            <th scope="col" width="18%" align="left" style="<?= $cell ?>;padding-left:22px">Date</th>
                            <th scope="col" width="36%" align="left" style="<?= $cell ?>">Merchant / Payee</th>
                            <th scope="col" width="29%" align="left" style="<?= $cell ?>">Account</th>
                            <th scope="col" width="17%" align="right" style="<?= $cell ?>;padding-right:22px">Amount</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td style="<?= $cell ?>;padding-left:22px">
                                    <span class="reimbursement-email-label" style="<?= $label ?>">Date</span>
                                    <?= $h($row['date']) ?>
                                </td>
                                <td style="<?= $cell ?>">
                                    <span class="reimbursement-email-label" style="<?= $label ?>">Merchant / Payee</span>
                                    <strong style="color:#1c203b"><?= $h($row['merchant']) ?></strong>
                                    <?php if ($row['description'] !== ''): ?>
                                        <div style="margin-top:3px"><?= nl2br($h($row['description'])) ?></div>
                                    <?php endif; ?>
                                    <div style="margin-top:7px;font-size:12px;color:#606984;word-break:break-word">
                                        <strong>Receipt Files</strong><br><?= implode('<br>', array_map($h, $row['receipts'])) ?>
                                    </div>
                                </td>
                                <td style="<?= $cell ?>">
                                    <span class="reimbursement-email-label" style="<?= $label ?>">Account</span>
                                    <?= $h($row['account']) ?>
                                </td>
                                <td align="right" style="<?= $cell ?>;padding-right:22px;font-weight:700;color:#1c203b;font-variant-numeric:tabular-nums">
                                    <span class="reimbursement-email-label" style="<?= $label ?>">Amount</span>
                                    <?= $h($row['amount']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </td></tr>
            </table>
        </td></tr>
        <tr><td style="padding-top:16px">
            <table role="presentation" width="100%" class="email-surface" bgcolor="#ffffff" style="<?= $panel ?>">
                <tr><td class="content-padding" style="<?= $copy ?>">
                    <h2 style="<?= $sectionHeading ?>">Attachments</h2>
                    <p style="margin:10px 0 4px;overflow-wrap:anywhere;color:#433a9f;font-weight:600"><?= $h($filename) ?></p>
                    <p style="margin:0;font-size:14px">The ZIP contains the expense report PDF, CSV, and <?= $h($receiptDescription) ?>. The CSV has one row per expense. Its receipt filenames match the files in the ZIP receipts/ folder.</p>
                    <p style="margin:16px 0 0">Thank you,<br><?= $h($name) ?></p>
                </td></tr>
            </table>
        </td></tr>
        <?php endif; ?>
<?php
$footerNote = 'Sent through ' . applicationBrandName();
require __DIR__ . '/report-email-footer.php';

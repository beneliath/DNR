<?php

declare(strict_types=1);

require_once __DIR__ . '/email_helpers.php';
require_once __DIR__ . '/email_ascii_footer.php';

/** A void notice contains no payment package and never exposes the Bcc distribution. */
function reimbursementVoidMessage(array $context, string $reason, string $actor, string $when, bool $forDelivery = true): array
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $request = $context['request'];
    $name = $context['owner']['display_name'];
    $total = reimbursementMoney(array_sum(array_column($context['items'], 'amount_cents')));
    $range = $request['start_date'] . ' to ' . $request['end_date'];
    $count = count($context['items']);
    $subject = 'VOIDED — Reimbursement request ' . $request['request_hash'] . ' — ' . $name;
    $instruction = 'Please disregard the original request and do not process it for payment.';
    $next = 'The expenses are available for correction and inclusion in a future request. Any replacement request will be submitted separately.';
    $distribution = 'This notice has been sent to the original email distribution, including the request owner.';
    $body = "Hello,\n\nThe following reimbursement request has been voided. {$instruction}\n\nRequest: {$request['request_hash']}\nRequest Owner: {$name}\nExpense Dates: {$range}\nExpenses: {$count}\nOriginal Request Total: {$total}\n\nReason for Voiding:\n{$reason}\n\nVoided By: {$actor}\nVoided At: {$when}\n\n{$next}\n\n{$distribution}\n\nSent through " . applicationBrandName() . "\n\n" . emailAsciiFooterText();
    $logo = $h($forDelivery ? emailBrandLogoUrl() : applicationPublicUrl(applicationBrandEmailLogo()));
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $h($subject) . '</title></head>'
        . '<body style="margin:0;background:#f6f7fb;color:#172033;font:15px/1.6 Arial,sans-serif"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f7fb"><tr><td align="center" style="padding:24px 12px"><table role="presentation" width="720" cellpadding="0" cellspacing="0" style="width:100%;max-width:720px">'
        . '<tr><td style="padding:20px 24px;background:#fff;border:1px solid #dfe4ec;border-radius:14px"><img src="' . $logo . '" alt="' . $h(applicationBrandLabel()) . '" width="227" height="39" style="display:block;width:227px;max-width:100%;height:auto;border:0"><h1 style="font-size:24px;margin:16px 0 0">Reimbursement Request Voided</h1><p style="color:#667085;margin:4px 0">' . $h($context['setup']['account_name']) . '</p></td></tr>'
        . '<tr><td style="height:16px"></td></tr><tr><td style="padding:24px;background:#fff;border:1px solid #dfe4ec;border-radius:14px">'
        . '<span style="display:inline-block;padding:4px 12px;border-radius:6px;background:#fee2e2;color:#991b1b;font-size:12px;font-weight:bold;letter-spacing:.5px">VOIDED</span>'
        . '<p>Hello,</p><p>This reimbursement request from <strong>' . $h($name) . '</strong> has been voided.</p><p><strong>' . $h($instruction) . '</strong></p>'
        . '<p><strong>Request:</strong> ' . $h($request['request_hash']) . '<br><strong>Expense Dates:</strong> ' . $h($range) . '<br><strong>Expenses:</strong> ' . $count . '<br><strong>Original Request Total:</strong> ' . $h($total) . '</p>'
        . '<div style="margin:20px 0;padding:16px 18px;background:#f8fafc;border-left:4px solid #b91c1c;border-radius:0 8px 8px 0"><strong>Reason for Voiding</strong><p style="margin:6px 0 0;white-space:pre-wrap;overflow-wrap:anywhere">' . $h($reason) . '</p></div>'
        . '<p><strong>Voided By:</strong> ' . $h($actor) . '<br><strong>Voided At:</strong> ' . $h($when) . '</p><p>' . $h($next) . '</p><p style="color:#667085;font-size:13px;margin-bottom:0">' . $h($distribution) . '</p></td></tr>'
        . '<tr><td style="padding:16px;text-align:center;color:#667085;font-size:12px">Sent through ' . $h(applicationBrandName()) . '</td></tr><tr><td align="center" style="padding:18px 8px 2px">' . renderEmailAsciiFooter() . '</td></tr></table></td></tr></table></body></html>';
    return ['subject' => $subject, 'body' => $body, 'html_body' => $html, 'inline_images' => []];
}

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
    $voided = true;
    ob_start();
    require __DIR__ . '/templates/reimbursement-email.php';
    $html = trim((string) ob_get_clean());
    return ['subject' => $subject, 'body' => $body, 'html_body' => $html, 'inline_images' => []];
}

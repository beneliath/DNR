<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('CLI only.');
$root = dirname(__DIR__);
putenv('DNR_CONFIG_FILE=' . $root . '/deployments/moed/application.yaml');
putenv('DNR_PUBLIC_BASE_URL=http://localhost:8080');
require_once $root . '/vendor/autoload.php';
require_once $root . '/src/reimbursement_helpers.php';
require_once $root . '/src/reimbursement_submission_helpers.php';

// Fictional examples exercise long payees, account names, and receipt filenames without sending mail.
$examples = [
    ['Transportation Services', 'Travel to a community meeting', '5479', 'Taxi/Train/Uber', 10120, 'Untitled_Extract_Pages.pdf'],
    ['Parcel Service', 'Shipping printed materials for an event', '5287', 'Postage & Shipping', 4872, 'shipping-receipt.pdf'],
    ['Book Supplier', 'Reference books and supplies', '5451', 'Reference Materials & Supplies', 12552, 'reference-materials-and-supplies-receipt.pdf'],
    ['Community Print Shop', '250 copies of the event booklet', '5285', 'Printing/Duplication', 100000, 'event-booklet-printing-receipt.pdf'],
];
$context = [
    'request' => ['request_hash' => 'SAMPLE-REQUEST', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'bookkeeper_note' => 'Sample request for previewing the email layout.'],
    'owner' => ['display_name' => 'Alex Comstock'],
    'setup' => ['account_name' => 'Shalom in Messiah Ministries', 'bookkeeper_first_name' => 'Jordan', 'bookkeeper_last_name' => ''],
    'items' => [],
    'receipts' => [],
];
foreach ($examples as $index => [$merchant, $description, $number, $account, $amount, $filename]) {
    $id = $index + 1;
    $context['items'][] = ['expense_id' => $id, 'expense_date' => '2026-12-01', 'merchant' => $merchant,
        'description' => $description, 'coa_number' => $number, 'coa_description' => $account, 'amount_cents' => $amount];
    $context['receipts'][] = ['expense_id' => $id, 'id' => $id, 'filename' => $filename, 'content_type' => 'application/pdf'];
}
$message = reimbursementSubmissionMessage($context);
$logo = $root . '/src/' . ltrim(applicationBrandEmailLogo(), '/');
$html = str_replace(applicationPublicUrl(applicationBrandEmailLogo()),
    'data:' . mime_content_type($logo) . ';base64,' . base64_encode(file_get_contents($logo)), $message['html_body']);
$destination = $argv[1] ?? $root . '/output/reimbursement-submission/sample-email.html';
if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0755, true);
file_put_contents($destination, $html);
echo $destination . PHP_EOL;

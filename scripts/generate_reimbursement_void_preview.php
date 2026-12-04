<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('CLI only.');
$root = dirname(__DIR__);
putenv('DNR_CONFIG_FILE=' . $root . '/deployments/moed/application.yaml');
putenv('DNR_PUBLIC_BASE_URL=http://localhost:8080');
require_once $root . '/src/reimbursement_helpers.php';
require_once $root . '/src/reimbursement_void_message.php';
$context = [
    'request' => ['request_hash' => '15d310bf12c0737f', 'start_date' => '2026-01-01', 'end_date' => '2026-09-29'],
    'owner' => ['display_name' => 'Alex Comstock'],
    'setup' => ['account_name' => 'Shalom in Messiah Ministries'],
    'items' => [['amount_cents' => 2150], ['amount_cents' => 4375]],
];
$message = reimbursementVoidMessage($context,
    'One expense was entered incorrectly and needs to be corrected before resubmission.',
    'Alex Comstock', 'December 1, 2026 at 2:30 PM CST', false);
$logo = $root . '/src/' . ltrim(applicationBrandEmailLogo(), '/');
$html = str_replace(applicationPublicUrl(applicationBrandEmailLogo()), 'data:' . mime_content_type($logo) . ';base64,' . base64_encode(file_get_contents($logo)), $message['html_body']);
$destination = $argv[1] ?? $root . '/output/reimbursement-void/sample-email.html';
if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0755, true);
file_put_contents($destination, $html);
echo $destination . PHP_EOL;

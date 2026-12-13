<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

startSecureSession();
header('Cache-Control: no-store');
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!isLoggedIn()) {
    http_response_code(401);
    exit;
}
requireValidCsrfToken();
requireLogin();
if (($_POST['activity'] ?? '') === '1') {
    $_SESSION['_session_last_seen_at'] = time();
}
echo json_encode(applicationSessionRemaining(), JSON_THROW_ON_ERROR);

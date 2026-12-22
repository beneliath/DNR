<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2) . '/src/passkey_helpers.php';
[$action, $value, $state] = json_decode(stream_get_contents(STDIN), true, 12, JSON_THROW_ON_ERROR);
$_SESSION = $state === null ? [] : ['_passkey' => json_decode(base64_decode($state), true)];
foreach ($_SESSION['_passkey'] ?? [] as $type => $item) {
    $_SESSION['_passkey'][$type]['challenge'] = base64_decode($item['challenge']);
}
$user = ['id'=>1,'role'=>'admin','account_status'=>'active','two_factor_enabled'=>1,
    'username'=>'fixture','auth_version'=>4,'password'=>'fixture-hash'];
if ($action === 'revoke') { $user['auth_version']++; $action = 'get'; }
if ($action === 'editor') { $user['role'] = 'editor'; $action = 'create'; }
$result = $value === null ? passkeyOptions($user, $action) : finishPasskey($user, $action, $value);
foreach ($_SESSION['_passkey'] ?? [] as $type => $item) {
    $_SESSION['_passkey'][$type]['challenge'] = base64_encode($item['challenge']);
}
echo json_encode([$result, base64_encode(json_encode($_SESSION['_passkey'] ?? [], JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);

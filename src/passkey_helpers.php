<?php
declare(strict_types=1);

use lbuchs\WebAuthn\WebAuthn;

require_once __DIR__ . '/account_helpers.php';

// Only the web service mounts this per-account volume. Recovery uses the existing
// authenticator or recovery codes. A restore invalidates all older key bindings.
function passkeyContext(array $user): ?array
{
    if (!class_exists(WebAuthn::class) || ($user['role'] ?? '') !== 'admin'
        || ($user['account_status'] ?? '') !== 'active' || empty($user['two_factor_enabled'])
        || !empty($user['must_change_password']) || !empty($_SESSION['_role_preview'])
        || !empty($_SESSION['_platform_identity']) || (accountsEnabled() && !accountIsPrimary())) return null;
    $url = parse_url((string) getenv('DNR_PUBLIC_BASE_URL'));
    $host = strtolower($url['host'] ?? '');
    $scheme = $url['scheme'] ?? '';
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || ($scheme !== 'https' && !($scheme === 'http' && $host === 'localhost'))) return null;
    $origin = $scheme . '://' . $host;
    if (isset($url['port']) && $url['port'] !== ($scheme === 'https' ? 443 : 80)) $origin .= ':' . $url['port'];
    $root = getenv('DNR_PASSKEY_DIRECTORY') ?: '/var/lib/dnr/passkeys';
    if (!is_dir($root) || is_link($root) || !is_writable($root)) return null;
    $identity = [currentAccountKey(), (int) $user['id']];
    $path = $root . '/' . hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    $binding = hash('sha256', json_encode([$identity, $origin, (int) $user['auth_version'],
        $user['password'], accountRestoreGeneration()], JSON_THROW_ON_ERROR));
    return compact('host', 'origin', 'path', 'binding');
}

function passkeyRecord(array $context): ?array
{
    $path = $context['path'];
    if (!is_file($path)) return null;
    if (is_link($path)) throw new RuntimeException('Invalid passkey storage.');
    $record = json_decode((string) file_get_contents($path, false, null, 0, 16384), true, 8, JSON_THROW_ON_ERROR);
    return ($record['binding'] ?? '') === $context['binding'] ? $record : null;
}

function passkeyOptions(array $user, string $operation): ?array
{
    try {
        $context = passkeyContext($user);
        if (!$context) return null;
        $record = passkeyRecord($context);
        if ($operation === 'get' && !$record) return null;
        $webauthn = new WebAuthn('MOED', $context['host'], ['none'], true);
        $handle = $record['handle'] ?? base64_encode(random_bytes(32));
        $ids = $record ? [base64_decode($record['id'], true)] : [];
        $args = $operation === 'create'
            ? $webauthn->getCreateArgs(base64_decode($handle, true), $user['username'], $user['username'],
                120, 'preferred', true, null, $ids)
            : $webauthn->getGetArgs($ids, 120, true, true, true, true, true, true);
        $_SESSION['_passkey'][$operation] = ['binding' => $context['binding'], 'expires' => time() + 180,
            'challenge' => $webauthn->getChallenge()->getBinaryString(), 'handle' => $handle,
            'id' => $record['id'] ?? null];
        return ['options' => json_encode($args->publicKey, JSON_THROW_ON_ERROR), 'registered' => (bool) $record];
    } catch (Throwable) {
        applicationLog('warning', 'Passkey options unavailable');
        return null;
    }
}

function passkeyBytes(array $response, string $field): string
{
    $text = $response[$field] ?? null;
    if (!is_string($text) || $text === '' || strlen($text) > 32768
        || ($value = base64_decode($text, true)) === false) throw new InvalidArgumentException('Invalid passkey response.');
    return $value;
}

/** Called only after password and fresh TOTP for changes, or within a pending login for assertions. */
function finishPasskey(array $user, string $operation, mixed $response): bool
{
    $request = $_SESSION['_passkey'][$operation] ?? [];
    unset($_SESSION['_passkey'][$operation]);
    $context = passkeyContext($user);
    if (!$context || !in_array($operation, ['create', 'remove', 'get'], true)) return false;
    $path = $context['path'];
    $lock = fopen($path . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return false;
    try {
        $record = passkeyRecord($context);
        if ($operation === 'remove') return $record && unlink($path);
        if (($request['expires'] ?? 0) <= time() || $request['binding'] !== $context['binding']
            || $request['id'] !== ($record['id'] ?? null) || !is_string($response) || strlen($response) > 65536) return false;
        $data = json_decode($response, true, 6, JSON_THROW_ON_ERROR);
        $raw = passkeyBytes($data, 'clientDataJSON');
        $client = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (($client['origin'] ?? null) !== $context['origin'] || ($client['crossOrigin'] ?? false) !== false
            || isset($client['topOrigin'])) return false;
        $webauthn = new WebAuthn('MOED', $context['host'], ['none'], true);
        $id = passkeyBytes($data, 'rawId');
        if ($operation === 'create') {
            $credential = $webauthn->processCreate($raw, passkeyBytes($data, 'attestationObject'), $request['challenge'], true, true);
            if (!hash_equals($credential->credentialId, $id)) return false;
            $record = ['binding' => $context['binding'], 'id' => base64_encode($id), 'handle' => $request['handle'],
                'publicKey' => $credential->credentialPublicKey];
        } else {
            if (!$record || $record['id'] !== base64_encode($id)
                || (isset($data['userHandle']) && $data['userHandle'] !== $record['handle'])) return false;
            if (!$webauthn->processGet($raw, passkeyBytes($data, 'authenticatorData'), passkeyBytes($data, 'signature'),
                $record['publicKey'], $request['challenge'], $record['counter'], true, true)) return false;
        }
        $record['counter'] = (int) $webauthn->getSignatureCounter();
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        $temp = tempnam(dirname($path), '.key-');
        if (!$temp || file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
            throw new RuntimeException('Passkey storage failed.');
        }
        return true;
    } catch (Throwable) {
        return false;
    } finally {
        if (!empty($temp) && is_file($temp)) unlink($temp);
        fclose($lock);
    }
}

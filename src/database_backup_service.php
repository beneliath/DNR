<?php

declare(strict_types=1);

require_once __DIR__ . '/two_factor_helpers.php';
require_once __DIR__ . '/database_backup_helpers.php';

/** Fresh password and second factor are checked before a job is accepted. */
function authenticateDatabaseBackup(mysqli $conn, array $request): array {
    if (accountsEnabled() && ($request['account_key'] ?? null) !== currentAccountKey()) {
        throw new RuntimeException('The backup exporter does not match the current Account.', 403);
    }
    foreach (['admin_password', 'admin_code', 'backup_password'] as $field) {
        if (!is_string($request[$field] ?? null)) throw new InvalidArgumentException('Invalid backup request.');
    }
    $password = $request['backup_password'];
    if (strlen($password) < DNR_DATABASE_BACKUP_MINIMUM_PASSWORD_BYTES || strlen($password) > 1024
        || preg_match('/[\x00-\x1F\x7F]/', $password)) {
        throw new InvalidArgumentException('The backup encryption password must contain 16–1024 characters without control characters.');
    }
    $actor = fetchAuthenticationUserById($conn, (int) ($request['user_id'] ?? 0));
    if (!$actor || (accountIsPrimary() && empty($actor['is_superadmin'])) || $actor['account_status'] !== 'active' || $actor['role'] !== 'admin'
        || (int) $actor['auth_version'] !== (int) ($request['auth_version'] ?? 0)
        || (empty($actor['two_factor_enabled']) && !demoPasswordOnlyAuthenticationAllowed($actor)) || !empty($actor['login_is_locked'])
        || !empty($actor['two_factor_is_locked']) || !empty($actor['must_change_password'])) {
        throw new RuntimeException('Your administrator password or authentication code was not accepted.', 403);
    }
    $id = (int) $actor['id'];
    setDatabaseAuditContext($conn, $id, (string) $actor['username']);
    if (!empty($actor['platform_identity_id'])) {
        $identity = $request['platform_identity'] ?? [];
        if (!is_array($identity) || (int) ($identity['id'] ?? 0) !== (int) $actor['platform_identity_id']
            || empty(platformCall('elevate', $identity + ['password' => $request['admin_password'], 'code' => $request['admin_code']])['ok'])) {
            throw new RuntimeException('Your administrator password or authentication code was not accepted.', 403);
        }
    } else {
        if (!\Dnr\Security\PasswordPolicy::verify($request['admin_password'], $actor['password'])) {
            recordAuthenticationFailure($conn, $id, 'password');
            logSecurityEvent($conn, 'database_backup_auth_failed', $id, $id);
            throw new RuntimeException('Your administrator password or authentication code was not accepted.', 403);
        }
        $code = trim($request['admin_code']);
        $verified = demoPasswordOnlyAuthenticationAllowed($actor) || (preg_match('/^[0-9]{6}$/', $code)
            ? verifyAndConsumeTotp($conn, $actor, $code)
            : consumeRecoveryCode($conn, $id, $code));
        if (!$verified) {
            recordAuthenticationFailure($conn, $id, 'two_factor');
            logSecurityEvent($conn, 'database_backup_auth_failed', $id, $id);
            throw new RuntimeException('Your administrator password or authentication code was not accepted.', 403);
        }
    }
    resetAuthenticationFailures($conn, $id, 'password');
    resetAuthenticationFailures($conn, $id, 'two_factor');
    return $actor;
}

<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/two_factor_helpers.php';
require_once __DIR__ . '/passkey_helpers.php';
startSecureSession();
requireAccountSecurityAccess();
requireLogin();
requireTwoFactorSchema($conn);

$user_id = (int) $_SESSION['user_id'];
$user = fetchAuthenticationUserById($conn, $user_id);
if (!$user) {
    session_unset();
    header('Location: login.php');
    exit();
}
$must_change_password = !empty($user['must_change_password']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $current_code = is_string($_POST['current_code'] ?? null)
        ? trim($_POST['current_code'])
        : '';

    if ($must_change_password && $action !== 'change_password') {
        $error = 'You must replace the temporary password before making other security changes.';
    } elseif ($action === 'change_password') {
        $new_password = is_string($_POST['new_password'] ?? null)
            ? $_POST['new_password']
            : '';
        $new_password_confirmation = is_string($_POST['new_password_confirmation'] ?? null)
            ? $_POST['new_password_confirmation']
            : '';

        $password_error = \Dnr\Security\PasswordPolicy::validationError(
            $new_password,
            'The new password'
        );
        if (!\Dnr\Security\PasswordPolicy::verify($password, $user['password'])) {
            $error = 'The current password was not accepted.';
        } elseif (!empty($user['two_factor_enabled']) && !hasRecentTwoFactorVerification()) {
            $error = 'Sign in with two-factor authentication again before changing the password.';
        } elseif ($password_error !== null) {
            $error = $password_error;
        } elseif (!hash_equals($new_password, $new_password_confirmation)) {
            $error = 'The new passwords do not match.';
        } elseif (hash_equals($password, $new_password)) {
            $error = 'The new password must be different from the current password.';
        } else {
            $password_hash = \Dnr\Security\PasswordPolicy::hash($new_password);
            $stmt = $conn->prepare(
                'UPDATE users
                 SET password = ?, auth_version = auth_version + 1, must_change_password = 0
                 WHERE id = ?'
            );
            $stmt->bind_param('si', $password_hash, $user_id);
            $stmt->execute();
            $user = fetchAuthenticationUserById($conn, $user_id);
            $_SESSION['auth_version'] = (int) $user['auth_version'];
            $_SESSION['must_change_password'] = false;
            logSecurityEvent($conn, 'password_changed', $user_id, $user_id);
            header('Location: two_factor_settings.php?password_changed=1');
            exit();
        }
    } elseif (empty($user['two_factor_enabled'])) {
        $error = 'Two-factor authentication is not enabled.';
    } elseif (!\Dnr\Security\PasswordPolicy::verify($password, $user['password'])) {
        $error = 'The password or authentication code was not accepted.';
    } elseif (!empty($user['two_factor_is_locked'])) {
        $error = 'Two-factor verification is temporarily locked. Try again later.';
    } else {
        try {
            if (!verifyAndConsumeTotp($conn, $user, $current_code)) {
                recordAuthenticationFailure($conn, $user_id, 'two_factor');
                $error = 'The password or authentication code was not accepted.';
            } elseif (in_array($action, ['save_passkey', 'remove_passkey'], true)) {
                $remove = $action === 'remove_passkey';
                if (finishPasskey($user, $remove ? 'remove' : 'create', $_POST['passkey'] ?? null)) {
                    logSecurityEvent($conn, $remove ? 'passkey_removed' : 'passkey_registered', $user_id, $user_id);
                    unset($_SESSION['_passkey']);
                    header('Location: two_factor_settings.php');
                    exit;
                }
                $error = 'Passkey change failed. Try again with a fresh authenticator code.';
            } elseif ($action === 'regenerate_codes') {
                $codes = generateRecoveryCodes();
                $conn->begin_transaction();
                try {
                    replaceRecoveryCodes($conn, $user_id, $codes);
                    $conn->commit();
                } catch (Throwable $exception) {
                    $conn->rollback();
                    throw $exception;
                }
                logSecurityEvent($conn, 'recovery_codes_regenerated', $user_id, $user_id);
                $_SESSION['_new_recovery_codes'] = $codes;
                $_SESSION['two_factor_verified_at'] = time();
                header('Location: two_factor_recovery_codes.php');
                exit();
            } else {
                $error = 'That security action is not permitted.';
            }
        } catch (Throwable $exception) {
            applicationLog('error', 'Two-factor settings failed unexpectedly', ['error' => $exception->getMessage()]);
            $error = 'The security change could not be completed.';
        }
    }
}

$user = fetchAuthenticationUserById($conn, $user_id);
$must_change_password = !empty($user['must_change_password']);
$remaining_codes = !empty($user['two_factor_enabled'])
    ? countUnusedRecoveryCodes($conn, $user_id)
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Account Security'), array (
  'scripts' => [['path' => 'assets/js/passkey.min.js']],
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/two_factor_settings.min.css',
  ),
)); ?>
<body class="two-factor-settings-page">
<?php include 'templates/header.php'; ?>
<main class="container security-container">
    <div class="page-heading two-factor-settings-heading"><div><h1>Account Security</h1><p class="page-intro">Manage your password, authenticator, and recovery options.</p></div></div>

    <?php if (isset($error)): ?>
        <?php echo formErrorSummary($error); ?>
    <?php elseif ($must_change_password): ?>
        <p class="error">An administrator issued a temporary password for this account. Replace it before continuing.</p>
    <?php elseif (isset($_GET['password_recovered'])): ?>
        <p class="success">Your password was reset, other sessions were signed out, and you are now signed in.</p>
    <?php elseif (isset($_GET['password_changed'])): ?>
        <p class="success">Your password was changed and your other sessions were signed out.</p>
    <?php endif; ?>

    <div class="account-security-grid">
    <?php if (!$must_change_password): ?>
    <section class="security-card">
        <h2>Two-Factor Authentication</h2>
        <?php if (empty($user['two_factor_enabled'])): ?>
            <p><strong>Status:</strong> Not enabled</p>
            <?php if (twoFactorRequiredForRole($user['role'])): ?>
                <p>Two-factor authentication is required for every account.</p>
            <?php endif; ?>
            <p><a href="setup_2fa.php" class="security-button">Set Up 2FA</a></p>
        <?php else: ?>
            <p><strong>Status:</strong> Enabled</p>
            <p><strong>Enrolled:</strong> <?php echo htmlspecialchars(!empty($user['totp_confirmed_at']) ? formatUserTimestamp($user['totp_confirmed_at'], 'Y-m-d H:i:s T') : 'Unknown'); ?></p>
            <p><strong>Unused recovery codes:</strong> <?php echo $remaining_codes; ?></p>
            <p><a href="setup_2fa.php" class="security-button button-primary">Replace Authenticator</a></p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="security-card">
        <h2>Change Password</h2>
        <p>Changing your password signs this account out on every other device.</p>
        <form method="post" action="two_factor_settings.php" class="security-form">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="change_password">
            <label for="password_change_current">Current Password</label>
            <input type="password" name="password" id="password_change_current" autocomplete="current-password" maxlength="72" required>
            <label for="password_change_new">New Password</label>
            <input type="password" name="new_password" id="password_change_new" autocomplete="new-password" minlength="12" maxlength="72" required>
            <label for="password_change_confirmation">Confirm New Password</label>
            <input type="password" name="new_password_confirmation" id="password_change_confirmation" autocomplete="new-password" minlength="12" maxlength="72" required>
            <button type="submit" class="security-button">Change Password</button>
        </form>
    </section>

    <?php if (!$must_change_password && !empty($user['two_factor_enabled'])): ?>
        <?php if ($key = passkeyOptions($user, 'create')): ?>
        <section class="security-card">
            <h2>Passkey or Security Key</h2>
            <p><?= $key['registered'] ? 'One key is registered. Saving a new key replaces it.' : 'No key is registered.' ?>
                Use your key after entering your password. Keep your authenticator and recovery codes for lost devices.</p>
            <form method="post" class="security-form" data-passkey="<?= htmlspecialchars($key['options'], ENT_QUOTES, 'UTF-8') ?>">
                <?= csrfInput() ?>
                <input type="hidden" name="passkey">
                <label for="key-password">Current Password</label>
                <input type="password" id="key-password" name="password" autocomplete="current-password" required>
                <label for="key-code">Current Authenticator Code</label>
                <input id="key-code" name="current_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" required>
                <button class="security-button" type="submit" name="action" value="save_passkey" data-passkey-start hidden>Register Key</button>
                <?php if ($key['registered']): ?>
                    <button data-button="destructive" class="security-button" type="submit" name="action" value="remove_passkey">Remove Key</button>
                <?php endif; ?>
                <p role="status"></p>
            </form>
        </section>
        <?php endif; ?>
        <section class="security-card">
            <h2>Generate New Recovery Codes</h2>
            <p>This invalidates every existing recovery code.</p>
            <form method="post" action="two_factor_settings.php" class="security-form">
                <?php echo csrfInput(); ?>
                <input type="hidden" name="action" value="regenerate_codes">
                <label for="recovery_password">Current Password</label>
                <input type="password" name="password" id="recovery_password" autocomplete="current-password" maxlength="72" required>
                <label for="recovery_current_code">Current Authenticator Code</label>
                <input type="text" name="current_code" id="recovery_current_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
                <button type="submit" class="security-button">Generate New Codes</button>
            </form>
        </section>


    <?php endif; ?>
    </div>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>

<?php
// Include required files
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/two_factor_helpers.php';
startSecureSession();
requireTwoFactorSchema($conn);
requireLoginRateLimitSchema($conn);

if (accountsEnabled() && !accountIsPrimary()) {
    header('Location: ' . accountSignInUrl(), true, 303);
    exit();
}

if (isLoggedIn()) {
    header('Location: ' . (accountGatewayEnabled() ? accountPublicPath() . '/' : '') . 'dashboard.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
        header('Location: login.php?expired=1', true, 303);
        exit();
    }

    $username = is_string($_POST['username'] ?? null)
        ? trim($_POST['username'])
        : '';
    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    if (loginRateLimitIsBlocked($conn)) {
        http_response_code(429);
        header('Retry-After: 300');
        $error = 'Invalid username or password, or the account is temporarily unavailable.';
    } else {
        $user = fetchAuthenticationUserByUsername($conn, $username);
        if (!$user) {
            $accountSignIn = platformPasswordSignIn($conn, $username, $password);
            if ($accountSignIn !== null) {
                clearLoginRateLimitForCurrentIp($conn, $username);
                header('Location: ' . $accountSignIn);
                exit();
            }
        }
        $dummy_password_hash = '$2y$12$wTYbXn3kB2NAKPhZdVBniuzRdPySg8k3v67l4dxLCh7t3kGpifYI.';
        $password_valid = \Dnr\Security\PasswordPolicy::verify(
            $password,
            $user['password'] ?? $dummy_password_hash
        );

        if (passwordAuthenticationIsAccepted($user, $password_valid)) {
            setDatabaseAuditContext($conn, (int) $user['id'], (string) $user['username']);
            resetAuthenticationFailures($conn, (int) $user['id'], 'password');
            clearLoginRateLimitForCurrentIp($conn, $username);
            beginPendingAuthentication($user);

            if (demoPasswordOnlyAuthenticationAllowed($user)) {
                completeAuthentication($conn, $user);
                header('Location: ' . accountPublicPath() . '/' . authenticationDestination($user));
                exit();
            }

            if (!empty($user['two_factor_enabled'])) {
                header('Location: ' . (accountGatewayEnabled() ? accountPublicPath() . '/' : '') . 'verify_2fa.php');
                exit();
            }

            header('Location: ' . (accountGatewayEnabled() ? accountPublicPath() . '/' : '') . 'setup_2fa.php');
            exit();
        }

        if ($user && $user['account_status'] === 'active' && empty($user['login_is_locked'])) {
            recordAuthenticationFailure($conn, (int) $user['id'], 'password');
        }

        if (!$user) {
            $failure_details = 'Unknown username';
        } elseif ($user['account_status'] !== 'active') {
            $failure_details = 'Account inactive';
        } elseif (!empty($user['login_is_locked'])) {
            $failure_details = 'Password authentication temporarily locked';
        } else {
            $failure_details = 'Incorrect password';
        }
        $rate_limit = recordLoginRateLimitFailure($conn, $username);
        if ($rate_limit['should_audit']) {
            recordFailedLoginAttempt($conn, $username, $failure_details, $user);
        }
        if ($rate_limit['blocked']) {
            http_response_code(429);
            header('Retry-After: 300');
        }

        $error = 'Invalid username or password, or the account is temporarily unavailable.';
    }
}
if (isset($_GET['expired'])) {
    $error = 'This sign-in form expired. Please enter your credentials again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Sign In'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css?rev=login-logo-1',
  ),
  'scripts' =>
  array (
    0 =>
    array (
      'path' => 'assets/js/theme-init.min.js',
      'defer' => false,
    ),
  ),
)); ?>
<body class="fullscreen-center">
  <button type="button" class="mobile-theme-button auth-theme-toggle" data-theme-toggle aria-label="Switch to Dark Theme">
    <svg class="theme-icon-light" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.66 6.34l1.41-1.41"/></svg>
    <svg class="theme-icon-dark" aria-hidden="true" viewBox="0 0 24 24"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/></svg>
  </button>
  <div class="sign-in-art" aria-hidden="true"><?php include 'templates/landscape.php'; ?></div>
  <div class="login-container" role="main">
    <div class="auth-brand">
      <img class="auth-brand-logo" src="<?php echo htmlspecialchars(assetUrl(applicationBrandLogo('light') . '?rev=sidebar-crop-1'), ENT_QUOTES, 'UTF-8'); ?>" data-theme-logo data-light-src="<?php echo htmlspecialchars(assetUrl(applicationBrandLogo('light') . '?rev=sidebar-crop-1'), ENT_QUOTES, 'UTF-8'); ?>" data-dark-src="<?php echo htmlspecialchars(assetUrl(applicationBrandLogo('dark') . '?rev=sidebar-dark-1'), ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars(applicationBrandLabel(), ENT_QUOTES, 'UTF-8'); ?>" width="320" height="55">
    </div>
    <h1>Welcome Back</h1>
    <p class="auth-intro">Sign in to your workspace</p>
    <?php if (isset($_GET['database_restored'])): ?>
      <p class="success">The database was restored successfully. All sessions were signed out.</p>
    <?php elseif (isset($_GET['password_recovered'])): ?>
      <p class="success">Your password was reset. Sign in with the new password.</p>
    <?php endif; ?>
    <?php if (isset($error)) echo formErrorSummary($error); ?>
    <form method="post" action="login.php">
      <?php echo csrfInput(); ?>
      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" name="username" id="username" autocomplete="username" value="<?php echo htmlspecialchars(is_string($_POST['username'] ?? null) ? $_POST['username'] : '', ENT_QUOTES, 'UTF-8'); ?>" required<?php if (!isset($error)) echo ' autofocus'; ?>>
      </div>

      <div class="form-group">
        <label for="password">Password</label>
        <div class="sign-in-password">
          <input type="password" name="password" id="password" autocomplete="current-password" maxlength="72" required>
          <button type="button" data-show-password aria-label="Show Password" aria-pressed="false" hidden>
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 12Q12-4 22 12 12 28 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="eye-slash" d="M3 3l18 18"/></svg>
          </button>
        </div>
      </div>

      <button type="submit" class="login-button">Sign In</button>
    </form>
    <p class="login-secondary-link"><a href="recover_password.php">Forgot Your Password?</a></p>
    <p class="auth-assurance">
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>
      Protected with two-factor authentication
    </p>
  </div>
  <?php renderScript('assets/js/theme.min.js', false); ?>
</body>
</html>

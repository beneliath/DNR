<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/bulk_delete_helpers.php';
include 'profile_helpers.php';
include 'two_factor_helpers.php';
include 'user_lifecycle_helpers.php';
startSecureSession();
requireAdmin();
requireTwoFactorSchema($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    if (($_POST['action'] ?? '') !== 'elevate') {
        http_response_code(400);
        exit('Invalid administrator action.');
    }
    $password = is_string($_POST['admin_password'] ?? null) ? $_POST['admin_password'] : '';
    $code = is_string($_POST['admin_code'] ?? null) ? $_POST['admin_code'] : '';
    if (attemptAdminElevation($conn, $password, $code)) {
        $_SESSION['_admin_elevation_message'] = 'Sensitive administrator actions are unlocked for five minutes.';
    } else {
        $_SESSION['_admin_elevation_error'] = 'The administrator password or fresh authentication code was not accepted.';
    }
    header('Location: users.php');
    exit();
}

$elevation_message = $_SESSION['_admin_elevation_message'] ?? '';
$elevation_error = $_SESSION['_admin_elevation_error'] ?? '';
$lifecycle_message = $_SESSION['_user_lifecycle_message'] ?? '';
$lifecycle_error = $_SESSION['_user_lifecycle_error'] ?? '';
unset($_SESSION['_admin_elevation_message'], $_SESSION['_admin_elevation_error']);
unset($_SESSION['_user_lifecycle_message'], $_SESSION['_user_lifecycle_error']);
$admin_actions_unlocked = hasRecentAdminElevation();
$current_user_id = (int) $_SESSION['user_id'];
$demo_self_only = isRestrictedDemoSession();
generateCsrfToken();
releaseApplicationSessionLock();

$page_size = paginationPageSizePreference('users', $_GET['per_page'] ?? null);
$cursor = decodePaginationCursor(
    \Dnr\Http\RequestInput::string($_GET, 'cursor'),
    ['username', 'id']
);
$cursor_filter = '';
$cursor_values = [];
$cursor_types = '';
if (is_array($cursor)
    && is_string($cursor['username'])
    && filter_var($cursor['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
) {
    $cursor_filter = ' AND (username, id) > (?, ?)';
    $cursor_values = [(string) $cursor['username'], (int) $cursor['id']];
    $cursor_types = 'si';
} else {
    $cursor = null;
}
$user_filter = $demo_self_only ? 'WHERE id = ?' : 'WHERE 1 = 1';
$pagination = queryPagination($conn, 'FROM users ' . $user_filter, $demo_self_only ? 'i' : '', $demo_self_only ? [$current_user_id] : [], $page_size, $_GET['page'] ?? null, $cursor_filter, $cursor_types, $cursor_values);
$current_page = $pagination['page'];
$page_offset = $pagination['offset'];
$accountColumns = accountsEnabled() ? ', is_superadmin, platform_identity_id' : '';
$users_stmt = $conn->prepare(
    "SELECT id, username, first_name, last_name, phone, email,
            profile_picture_mime, profile_picture_updated_at,
            role{$accountColumns}, account_status, activated_at, deactivated_at,
            email_verified_at, two_factor_enabled,
            task_digest_enabled, task_digest_days,
            created_at, last_updated_at, last_login_at, must_change_password
     FROM users {$user_filter}
     ORDER BY username, id
     LIMIT ? OFFSET ?"
);
if (!$users_stmt) {
    abortApplication(503, 'The user list is temporarily unavailable.', ['error' => $conn->error]);
}
if ($demo_self_only) $users_stmt->bind_param('iii', $current_user_id, $page_size, $page_offset);
else $users_stmt->bind_param('ii', $page_size, $page_offset);
$users_stmt->execute();
$users = $users_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$users_stmt->close();
$task_digest_day_options = [
    1 => ['short' => 'M', 'label' => 'Monday'],
    2 => ['short' => 'T', 'label' => 'Tuesday'],
    4 => ['short' => 'W', 'label' => 'Wednesday'],
    8 => ['short' => 'Th', 'label' => 'Thursday'],
    16 => ['short' => 'F', 'label' => 'Friday'],
    32 => ['short' => 'Sa', 'label' => 'Saturday'],
    64 => ['short' => 'Su', 'label' => 'Sunday'],
];
?>

<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Users'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/users.min.css',
  ),
)); ?>
<body class="users-body">
<?php include 'templates/header.php'; ?>
<main class="container users-page">
    <div class="page-heading users-heading">
        <div><h1>Users</h1><p class="page-intro">Manage invitations, account access, verified recovery email, roles, passwords, and two-factor authentication.</p></div>
    </div>

    <?php if (isset($_GET['two_factor_reset'])): ?>
        <p class="success">The user's two-factor authentication was reset.</p>
    <?php elseif (isset($_GET['password_reset'])): ?>
        <p class="success">The user's temporary password was set. Their existing sessions were invalidated.</p>
    <?php endif; ?>

    <?php if ($elevation_message !== ''): ?>
        <p class="success"><?php echo htmlspecialchars($elevation_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($elevation_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($elevation_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($lifecycle_message !== ''): ?>
        <p class="success"><?php echo htmlspecialchars($lifecycle_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($lifecycle_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($lifecycle_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <div class="users-admin-grid">
        <section class="security-card admin-elevation-card" aria-labelledby="admin-elevation-title">
            <h2 id="admin-elevation-title">Sensitive Administrator Actions</h2>
            <p class="success" data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>Unlocked with a fresh authentication factor. This elevation expires automatically.</p>
            <div data-admin-locked-only<?php echo $admin_actions_unlocked ? ' hidden' : ''; ?>>
                <p>Confirm your password and a fresh authenticator or recovery code to manage sensitive user actions.</p>
                <a href="admin_elevation.php?return=users.php" class="button-secondary" data-admin-unlock-link>Unlock for Five Minutes</a>
            </div>
        </section>
        <div class="users-admin-actions" aria-label="User Administration Actions">
            <a href="audit_log.php" data-button="secondary" class="button-add audit-log-link">Audit Log</a>
            <?php if (!$demo_self_only): ?><a href="register.php" class="button-add"<?php echo !$admin_actions_unlocked ? ' title="Preview the invitation form; administrator confirmation is required before sending"' : ''; ?>>+ Invite User</a><?php endif; ?>
        </div>
    </div>

    <?php if (!$demo_self_only) renderBulkDeleteToolbar('user', paginationUrl('users.php', $current_page, $page_size)); ?>
    <?php renderPagination($pagination['total'], $current_page, $page_size, 'users.php', 'users', 'User pages'); ?>
    <div class="users-list">
        <?php foreach ($users as $user) { ?>
            <?php
            $protected_identity = accountsEnabled() && isPlatformAccountUser($user);
            $own_primary_profile = $protected_identity && isOwnPrimarySuperAdminProfile((int) $user['id']);
            $display_name = profileDisplayName($user);
            $has_personal_name = trim((string) ($user['first_name'] ?? '')) !== ''
                || trim((string) ($user['last_name'] ?? '')) !== '';
            $display_phone = formatPhoneNumberForDisplay($user['phone'] ?? '');
            $display_email = trim((string) ($user['email'] ?? ''));
            $digest_status = '';
            if (empty($user['task_digest_enabled'])) {
                $digest_status = 'Off';
            } elseif ($user['account_status'] !== 'active') {
                $digest_status = 'Paused · Account Not Active';
            } elseif ($display_email === '' || empty($user['email_verified_at'])) {
                $digest_status = 'Paused · Verified Email Required';
            }
            $digest_delivery_days = $digest_status === '' ? (int) $user['task_digest_days'] : 0;
            $picture_version = strtotime((string) ($user['profile_picture_updated_at'] ?? '')) ?: 0;
            $profile_thumbnail_url = 'profile_picture.php?id=' . (int) $user['id']
                . '&v=' . $picture_version;
            ?>
            <div class="user-details">
                <div class="user-main">
                    <div class="user-profile-summary">
                        <?php if (!$protected_identity && $user['account_status'] !== 'active' && (int) $user['id'] !== $current_user_id): ?>
                            <?php renderBulkDeleteCheckbox((int) $user['id'], $user['username']); ?>
                        <?php endif; ?>
                        <img class="user-list-avatar" src="<?php echo htmlspecialchars(
                            $profile_thumbnail_url,
                            ENT_QUOTES,
                            'UTF-8'
                        ); ?>" alt="">
                        <div class="user-identity-copy">
                            <div class="user-account-heading">
                                <strong class="user-display-name"><?php echo htmlspecialchars($display_name, ENT_QUOTES, 'UTF-8'); ?></strong>
                                <?php if ($has_personal_name): ?><span class="user-username">@<?php echo htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                                <span>(<?php echo htmlspecialchars(accountsEnabled() ? accountRoleLabel($user) : \Dnr\Domain\ReferenceData::label($user['role']), ENT_QUOTES, 'UTF-8'); ?>)</span>
                                &mdash;
                                <span class="account-status account-status-<?php echo htmlspecialchars($user['account_status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(userAccountStatusLabel($user['account_status']), ENT_QUOTES, 'UTF-8'); ?></span>
                                &mdash;
                                <?php if (!empty($user['two_factor_enabled'])): ?>
                                    <span class="two-factor-status-enabled">2FA Enabled</span>
                                <?php else: ?>
                                    <span class="two-factor-status-disabled">2FA Not Enabled</span>
                                <?php endif; ?>
                                <?php if (!empty($user['must_change_password'])): ?>
                                    &mdash; <span class="password-change-required">Password Change Required</span>
                                <?php endif; ?>
                            </div>
                            <div class="user-contact-details">
                                <span class="<?php echo $display_email === '' ? 'is-empty' : ''; ?>">Email: <?php echo $display_email !== '' ? htmlspecialchars($display_email, ENT_QUOTES, 'UTF-8') : 'Not provided'; ?><?php if ($display_email !== ''): ?> · <?php echo !empty($user['email_verified_at']) ? 'Verified' : 'Unverified'; ?><?php endif; ?></span>
                                <span class="<?php echo $display_phone === '' ? 'is-empty' : ''; ?>">Phone: <?php echo $display_phone !== '' ? htmlspecialchars($display_phone, ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="user-digest-summary">
                    <span class="user-digest-label">Daily Digest</span>
                    <ul class="user-digest-days" aria-label="Daily Digest Delivery Days">
                        <?php foreach ($task_digest_day_options as $day_value => $day_option): ?>
                            <?php
                            $digest_day_selected = ($digest_delivery_days & $day_value) !== 0;
                            $digest_day_label = $day_option['label'] . ': ' . ($digest_day_selected ? 'Scheduled' : 'No delivery');
                            ?>
                            <li class="user-digest-day<?php echo $digest_day_selected ? ' is-selected' : ''; ?>" title="<?php echo htmlspecialchars($digest_day_label, ENT_QUOTES, 'UTF-8'); ?>">
                                <span aria-hidden="true"><?php echo htmlspecialchars($day_option['short'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="visually-hidden"><?php echo htmlspecialchars($digest_day_label, ENT_QUOTES, 'UTF-8'); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($digest_status !== ''): ?>
                        <span class="user-digest-status"><?php echo htmlspecialchars($digest_status, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="user-timestamps">
                    <span class="timestamp">
                        Created: <?php echo !empty($user['created_at']) ? formatUserTimestamp($user['created_at']) : 'N/A'; ?>
                    </span>
                    <span class="timestamp">
                        Last Modified: <?php echo !empty($user['last_updated_at']) ? formatUserTimestamp($user['last_updated_at']) : 'N/A'; ?>
                    </span>
                    <span class="timestamp">
                        Last Logged In: <?php echo !empty($user['last_login_at']) ? formatUserTimestamp($user['last_login_at']) : 'Never'; ?>
                    </span>
                    <span class="timestamp">
                        <?php echo $user['account_status'] === 'inactive' ? 'Deactivated' : 'Activated'; ?>: <?php $lifecycle_at = $user['account_status'] === 'inactive' ? $user['deactivated_at'] : $user['activated_at']; echo !empty($lifecycle_at) ? formatUserTimestamp($lifecycle_at) : 'N/A'; ?>
                    </span>
                </div>
                <div class="user-actions" aria-label="Actions for <?php echo htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="user-actions-primary">
                        <?php if ($own_primary_profile): ?>
                            <a href="profile.php" class="action-button edit-button">Edit My Profile</a>
                        <?php elseif (!$protected_identity): ?>
                            <a href="edit_user.php?id=<?php echo (int) $user['id']; ?>" class="action-button edit-button" data-admin-unlock-required data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>Edit User</a>
                        <?php else: ?>
                            <span>This SuperAdmin manages their profile in the primary account.</span>
                        <?php endif; ?>

                        <?php if (!$protected_identity && (int) $user['id'] !== (int) $_SESSION['user_id'] && $user['account_status'] === 'active'): ?>
                            <a href="reset_user_password.php?id=<?php echo (int) $user['id']; ?>" class="action-button reset-password-button" data-admin-unlock-required data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>Reset Password</a>
                        <?php endif; ?>
                        <?php if (!$protected_identity && (int) $user['id'] !== (int) $_SESSION['user_id'] && $user['account_status'] === 'active' && !empty($user['two_factor_enabled'])): ?>
                            <form method="post" action="reset_user_2fa.php" data-sensitive-action="reset-2fa" data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $user['id']; ?>">
                                <input type="hidden" name="reset_confirmation" value="">
                                <button type="submit" class="action-button reset-two-factor-button">Reset 2FA</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div class="user-actions-lifecycle">
                        <?php if (!$protected_identity): ?>
                        <?php if ($user['account_status'] === 'invited'): ?>
                            <form method="post" action="user_lifecycle.php" data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?> data-invitation-form data-admin-unlock-required>
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $user['id']; ?>">
                                <input type="hidden" name="action" value="resend_invitation">
                                <button type="submit" class="action-button reset-password-button" data-invitation-submit data-submitting-label="Resending Invitation&hellip;">Resend Invitation</button>
                                <span class="invitation-submit-status invitation-submit-status-compact" role="status" aria-live="polite" data-invitation-submit-status hidden>
                                    <span class="invitation-submit-spinner" aria-hidden="true"></span>
                                    Emailing a New Activation Link&hellip;
                                </span>
                            </form>
                        <?php elseif ($user['account_status'] === 'active' && (int) $user['id'] !== (int) $_SESSION['user_id']): ?>
                            <form method="post" action="user_lifecycle.php" data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $user['id']; ?>">
                                <input type="hidden" name="action" value="deactivate">
                                <button type="submit" class="action-button deactivate-button" data-admin-unlock-required data-confirm-title="Deactivate User?" data-confirm="Deactivate this account? Sessions and calendar links will be revoked, and tasks will be unassigned.">Deactivate</button>
                            </form>
                        <?php elseif ($user['account_status'] === 'inactive'): ?>
                            <form method="post" action="user_lifecycle.php" data-admin-unlocked-only<?php echo !$admin_actions_unlocked ? ' hidden' : ''; ?>>
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $user['id']; ?>">
                                <input type="hidden" name="action" value="activate">
                                <button type="submit" class="action-button reset-two-factor-button" data-admin-unlock-required>Activate</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($user['account_status'] !== 'active' && (int) $user['id'] !== (int) $_SESSION['user_id']): ?>
                            <form method="post" action="delete_user.php" data-sensitive-action="delete-user">
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="id" value="<?php echo (int) $user['id']; ?>">
                                <input type="hidden" name="delete_confirmation" value="">
                                <button type="submit" class="action-button delete-button">Delete User</button>
                            </form>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>
    <?php renderPagination($pagination['total'], $current_page, $page_size, 'users.php', 'users', 'User pages'); ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>

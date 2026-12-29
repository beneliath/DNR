<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/profile_helpers.php';
require_once __DIR__ . '/email_helpers.php';
require_once __DIR__ . '/notification_helpers.php';
require_once __DIR__ . '/two_factor_helpers.php';
require_once __DIR__ . '/account_email_change_helpers.php';
startSecureSession();
requireLogin();
$account_security_access = accountSecurityAccessAllowed();
$account_mattermost_access = accountMattermostAccessAllowed();

$user_id = (int) $_SESSION['user_id'];

function fetchCurrentUserProfile(mysqli $conn, $user_id) {
    $stmt = $conn->prepare(
        'SELECT id, username, role, first_name, last_name, phone, email, reimbursement_reviewer_email, pending_email, email_verified_at, auth_version, two_factor_enabled,
                task_digest_enabled, task_digest_time, task_digest_days, display_timezone,
                profile_picture_mime, profile_picture_sha256, profile_picture_updated_at
         FROM users
         WHERE id = ?'
    );
    if (!$stmt) {
        applicationLog('error', 'User profile schema is unavailable', ['error' => $conn->error]);
        http_response_code(503);
        exit(applicationBrandName() . ' is being upgraded. The user profile database migration is required.');
    }
    $stmt->bind_param('i', $user_id);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load the user profile.');
    }
    $profile = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $profile ?: null;
}

$user = fetchCurrentUserProfile($conn, $user_id);
if (!$user) {
    session_unset();
    header('Location: login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $profile_action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'save';
    if (!$account_security_access && $profile_action !== 'save') requireAccountSecurityAccess();
    $profile_json_request = $profile_action === 'resend_verification'
        && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

    if ($profile_action === 'change_email') {
        try {
            $issued = requestAccountEmailChange(
                $conn, $user_id, (int) $_SESSION['auth_version'],
                \Dnr\Http\RequestInput::string($_POST, 'email'),
                \Dnr\Http\RequestInput::string($_POST, 'password'),
                \Dnr\Http\RequestInput::string($_POST, 'authentication_code')
            );
            header('Location: profile.php?' . (!empty($issued['queued']) ? 'verification_queued=1' : 'verification_test_only=1'));
            exit();
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            applicationLog('error', 'Unable to request account email change', ['error' => $exception->getMessage()]);
            $error = 'The email change could not be requested. Try again.';
        }
    } elseif ($profile_action === 'cancel_email_change') {
        $conn->begin_transaction();
        $cancel = $conn->prepare('UPDATE users SET pending_email = NULL WHERE id = ? AND auth_version = ?');
        $auth_version = (int) $_SESSION['auth_version'];
        $cancel->bind_param('ii', $user_id, $auth_version);
        $cancel->execute();
        $cancelled = $cancel->affected_rows === 1;
        $cancel->close();
        if ($cancelled) {
        $invalidate = $conn->prepare("UPDATE user_email_tokens SET consumed_at = UTC_TIMESTAMP()
            WHERE user_id = ? AND purpose = 'verification' AND consumed_at IS NULL");
        $invalidate->bind_param('i', $user_id);
        $invalidate->execute();
        $invalidate->close();
        }
        $conn->commit();
        header('Location: profile.php');
        exit();
    } elseif ($profile_action === 'resend_verification') {
        try {
            $email = normalizeAccountEmail($user['pending_email'] ?: ($user['email'] ?? ''));
            if (empty($user['pending_email']) && !empty($user['email_verified_at'])) {
                throw new InvalidArgumentException('Your current email address is already verified.');
            }
            $issued = issueUserEmailToken($conn, $user_id, 'verification', $email, $user_id);
            logSecurityEvent($conn, 'email_verification_queued', $user_id, $user_id);
            if ($profile_json_request) {
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: no-store');
                echo json_encode([
                    'ok' => !empty($issued['queued']),
                    'message' => !empty($issued['queued'])
                        ? 'A verification link was queued for delivery. Your unsaved profile changes are still here.'
                        : 'No external email was sent because the development test transport is active. Your unsaved profile changes are still here.',
                ]);
                exit();
            }
            header(
                'Location: profile.php?'
                . (!empty($issued['queued'])
                    ? 'verification_queued=1'
                    : 'verification_test_only=1')
            );
            exit();
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            applicationLog('error', 'Unable to resend email verification', ['error' => $exception->getMessage()]);
            $error = 'The verification message could not be queued. Check the address or contact an administrator.';
        }
        if ($profile_json_request) {
            http_response_code(422);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            echo json_encode(['ok' => false, 'message' => $error]);
            exit();
        }
    } else {
    $first_name = trim((string) ($_POST['first_name'] ?? ''));
    $last_name = trim((string) ($_POST['last_name'] ?? ''));
    $reimbursement_reviewer_email = trim(\Dnr\Http\RequestInput::string($_POST, 'reimbursement_reviewer_email', (string) ($user['reimbursement_reviewer_email'] ?? '')));
    // Recovery destinations are changed only by the reauthenticated action above.
    $phone_country_code = trim((string) ($_POST['phone_country_code'] ?? applicationDefaultPhoneCountryCode()));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $task_digest_enabled_requested = ($_POST['task_digest_enabled'] ?? '') === '1';
    $task_digest_time = taskDigestDeliveryTimeFromInput(
        taskDigestDeliveryTimeInputValue($user['task_digest_time'] ?? null)
    );
    $task_digest_days = (int) ($user['task_digest_days'] ?? TASK_DIGEST_WEEKDAYS);
    if ($task_digest_days < 1 || $task_digest_days > TASK_DIGEST_EVERY_DAY) {
        $task_digest_days = TASK_DIGEST_WEEKDAYS;
    }
    $remove_profile_picture = isset($_POST['remove_profile_picture']);
    $picture = null;
    $display_timezone = $user['display_timezone']??null;

    try {
        $display_timezone=validateUserTimezone($_POST['display_timezone']??$display_timezone);
        if ($reimbursement_reviewer_email !== '') $reimbursement_reviewer_email = normalizeAccountEmail($reimbursement_reviewer_email);
        if (mb_strlen($first_name, 'UTF-8') > 100 || mb_strlen($last_name, 'UTF-8') > 100) {
            throw new InvalidArgumentException('First and last names must be 100 characters or fewer.');
        }
        if ($task_digest_enabled_requested && empty($user['email_verified_at'])) {
            throw new InvalidArgumentException('Verify your email address before enabling the daily work digest.');
        }
        $task_digest_enabled = $task_digest_enabled_requested ? 1 : 0;
        if ($task_digest_enabled_requested && isset($_POST['task_digest_schedule_present'])) {
            $task_digest_time = taskDigestDeliveryTimeFromInput(
                $_POST['task_digest_time'] ?? null
            );
            $task_digest_days = taskDigestDaysFromInput(
                $_POST['task_digest_days'] ?? null
            );
        }

        $phone = normalizePhoneNumber($phone_country_code, $phone, 'Phone Number');
        $picture = profilePictureFromUpload($_FILES['profile_picture'] ?? []);
        if ($picture !== null && $remove_profile_picture) {
            throw new InvalidArgumentException('Choose either a new profile picture or remove the current picture.');
        }

        $profile_auth_version = (int) $_SESSION['auth_version'];
        if ($picture !== null) {
            $stmt = $conn->prepare(
                'UPDATE users
                 SET first_name = ?, last_name = ?, phone = ?, reimbursement_reviewer_email = ?,
                     task_digest_enabled = ?,
                     task_digest_time = ?, task_digest_days = ?,
                     profile_picture = NULL, profile_picture_thumbnail = NULL,
                     profile_picture_key = ?, profile_picture_thumbnail_key = ?,
                     profile_picture_thumbnail_mime = ?, profile_picture_mime = ?,
                     profile_picture_sha256 = ?,
                     profile_picture_updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND auth_version = ? AND account_status = \'active\''
            );
            if (!$stmt) {
                throw new RuntimeException('Unable to prepare the profile update.');
            }
            $picture = storePersistentPortrait($conn, $picture, 'profile');
            $picture_data = $picture['storage_key'];
            $picture_thumbnail = $picture['thumbnail_key'];
            $picture_thumbnail_mime = $picture['thumbnail_mime_type'];
            $picture_mime = $picture['mime_type'];
            $picture_sha256 = $picture['sha256'];
            $stmt->bind_param(
                'ssssisisssssii',
                $first_name,
                $last_name,
                $phone,
                $reimbursement_reviewer_email,
                $task_digest_enabled,
                $task_digest_time,
                $task_digest_days,
                $picture_data,
                $picture_thumbnail,
                $picture_thumbnail_mime,
                $picture_mime,
                $picture_sha256,
                $user_id,
                $profile_auth_version
            );
        } elseif ($remove_profile_picture) {
            $stmt = $conn->prepare(
                'UPDATE users
                 SET first_name = ?, last_name = ?, phone = ?, reimbursement_reviewer_email = ?,
                     task_digest_enabled = ?,
                     task_digest_time = ?, task_digest_days = ?,
                     profile_picture = NULL, profile_picture_thumbnail = NULL, profile_picture_key = NULL, profile_picture_thumbnail_key = NULL,
                     profile_picture_thumbnail_mime = NULL, profile_picture_mime = NULL,
                     profile_picture_sha256 = NULL,
                     profile_picture_updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND auth_version = ? AND account_status = \'active\''
            );
            if (!$stmt) {
                throw new RuntimeException('Unable to prepare the profile update.');
            }
            $stmt->bind_param(
                'ssssisiii',
                $first_name,
                $last_name,
                $phone,
                $reimbursement_reviewer_email,
                $task_digest_enabled,
                $task_digest_time,
                $task_digest_days,
                $user_id,
                $profile_auth_version
            );
        } else {
            $stmt = $conn->prepare(
                'UPDATE users
                 SET first_name = ?, last_name = ?, phone = ?, reimbursement_reviewer_email = ?,
                     task_digest_enabled = ?,
                     task_digest_time = ?, task_digest_days = ?,
                     last_updated_at = last_updated_at
                 WHERE id = ? AND auth_version = ? AND account_status = \'active\''
            );
            if (!$stmt) {
                throw new RuntimeException('Unable to prepare the profile update.');
            }
            $stmt->bind_param(
                'ssssisiii',
                $first_name,
                $last_name,
                $phone,
                $reimbursement_reviewer_email,
                $task_digest_enabled,
                $task_digest_time,
                $task_digest_days,
                $user_id,
                $profile_auth_version
            );
        }

        $conn->begin_transaction();
        if (!$stmt->execute()) {
            throw new RuntimeException('Unable to update the user profile.');
        }
        $changed = $stmt->affected_rows;
        $stmt->close();
        if ($changed === 0) {
            $current = fetchAuthenticationUserById($conn, $user_id);
            if (!$current || (int) $current['auth_version'] !== $profile_auth_version || $current['account_status'] !== 'active') {
                throw new InvalidArgumentException('Your sign-in changed. Sign in again before saving your profile.');
            }
        }

        $timezone_update=$conn->prepare("UPDATE users SET display_timezone=? WHERE id=? AND auth_version=? AND account_status='active'");
        $timezone_update->bind_param('sii',$display_timezone,$user_id,$profile_auth_version);
        $timezone_update->execute();$timezone_update->close();
        if ($reimbursement_reviewer_email !== (string)($user['reimbursement_reviewer_email'] ?? '')) {
            require_once __DIR__ . '/reimbursement_workflow_helpers.php';
            reimbursementEvent($conn,'profile',$user_id,'reviewer_email_updated','Reimbursement reviewer email changed.',$user_id);
        }
        $conn->commit();
        $_SESSION['profile_display_name'] = profileDisplayName([
            'first_name' => $first_name,
            'last_name' => $last_name,
            'username' => $user['username'],
        ]);
        $_SESSION['profile_first_name'] = $first_name;
        $_SESSION['display_timezone'] = $display_timezone;
        if ($picture !== null || $remove_profile_picture) {
            $_SESSION['profile_picture_version'] = time();
        }

        header('Location: profile.php?updated=1');
        exit();
    } catch (InvalidArgumentException $exception) {
        $conn->rollback();
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        $conn->rollback();
        applicationLog('error', 'Unable to update user profile', ['error' => $exception->getMessage()]);
        $error = 'Your profile could not be updated. Try again.';
    }

    $user['first_name'] = $first_name;
    $user['last_name'] = $last_name;
    $user['phone'] = $phone;
    $user['reimbursement_reviewer_email'] = $reimbursement_reviewer_email;
    $user['task_digest_enabled'] = $task_digest_enabled_requested ? 1 : 0;
    $user['task_digest_time'] = $task_digest_time;
    $user['task_digest_days'] = $task_digest_days;
    $user['display_timezone'] = $display_timezone;
    }
}

[$phone_country_code_value, $phone_local_value] = phoneNumberInputParts(
    $user['phone'] ?? '',
    $_POST['phone_country_code'] ?? applicationDefaultPhoneCountryCode()
);
$stored_picture_version = strtotime((string) ($user['profile_picture_updated_at'] ?? '')) ?: 0;
$profile_picture_version = (string) ($_SESSION['profile_picture_version'] ?? $stored_picture_version);
$task_digest_time_value = taskDigestDeliveryTimeInputValue($user['task_digest_time'] ?? null);
$task_digest_days_value = (int) ($user['task_digest_days'] ?? TASK_DIGEST_WEEKDAYS);
if ($task_digest_days_value < 1 || $task_digest_days_value > TASK_DIGEST_EVERY_DAY) {
    $task_digest_days_value = TASK_DIGEST_WEEKDAYS;
}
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
<?php renderPageHead(applicationPageTitle('My Profile'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/profile.min.css',
  ),
  'scripts' =>
  array (
    0 =>
    array (
      'path' => 'assets/js/profile.min.js',
    ),
  ),
)); ?>
<body class="profile-page">
<?php include 'templates/header.php'; ?>
<main class="container profile-container">
    <div class="page-heading profile-heading">
        <div>
            <h1>My Profile</h1>
            <p class="page-intro">Manage your personal details and profile picture.</p>
        </div>
        <div class="page-heading-actions">
            <?php if ($account_security_access): ?>
                <a href="two_factor_settings.php" class="button-secondary">Account Security</a>
            <?php endif; ?>
            <?php if ($account_mattermost_access): ?>
                <a href="mattermost.php" class="button-secondary">Mattermost</a>
            <?php endif; ?>
            <a href="view_calendar.php#calendar-subscriptions-title" class="button-secondary">Calendar Subscriptions</a>
        </div>
    </div>

    <?php if (isset($error)): ?>
        <?php echo formErrorSummary($error); ?>
    <?php elseif (isset($_GET['updated'])): ?>
        <p class="success">Your profile was updated.</p>
    <?php endif; ?>
    <?php if (isset($_GET['verification_queued']) || isset($_GET['verification_sent'])): ?>
        <p class="success">A single-use verification link was queued for delivery to your email address.</p>
    <?php elseif (isset($_GET['verification_test_only'])): ?>
        <p class="error">No external email was sent because the development test transport is active. Enable the SMTP delivery worker and retry.</p>
    <?php elseif (isset($_GET['verification_failed'])): ?>
        <p class="error">Your email change was saved, but the verification message could not be delivered. Retry below or contact an administrator.</p>
    <?php endif; ?>
    <?php if (isset($_GET['digest_paused'])): ?>
        <p class="success">Your daily work digest was paused until the new email address is verified.</p>
    <?php endif; ?>

    <form method="post" action="profile.php" enctype="multipart/form-data" class="profile-form" data-profile-unsaved="<?= !empty($error)&&($_POST['action']??'save')==='save'?'1':'0' ?>">
        <?php echo csrfInput(); ?>
        <input type="hidden" name="action" value="save">
        <section class="profile-card profile-picture-card" aria-labelledby="profile-picture-heading" data-profile-picture-field>
            <div class="profile-picture-preview">
                <img src="profile_picture.php?size=full&amp;v=<?php echo rawurlencode($profile_picture_version); ?>" alt="Current Profile Picture" data-profile-picture-preview>
            </div>
            <div class="profile-picture-controls">
                <h2 id="profile-picture-heading">Profile Picture</h2>
                <label for="profile_picture">Choose a New Picture</label>
                <input type="hidden" name="MAX_FILE_SIZE" value="<?php echo PROFILE_PICTURE_MAX_BYTES; ?>">
                <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp" data-max-bytes="<?php echo PROFILE_PICTURE_MAX_BYTES; ?>" data-profile-picture-input>
                <p class="field-help">JPEG, PNG, or WebP. Maximum file size: 5 MB.</p>
                <div class="profile-picture-paste-controls">
                    <button type="button" class="button-secondary" data-profile-picture-paste aria-controls="profile-picture-paste-box" aria-expanded="false">Paste Image</button>
                    <div class="profile-picture-paste-box" id="profile-picture-paste-box" data-profile-picture-paste-box hidden>
                        <label for="profile-picture-paste-target">Paste a Picture</label>
                        <textarea id="profile-picture-paste-target" data-profile-picture-paste-target rows="2" placeholder="Command+V or Ctrl+V" aria-describedby="profile-picture-paste-help"></textarea>
                        <p class="field-help" id="profile-picture-paste-help">Copy the image itself, then paste here. Save changes to apply the picture.</p>
                    </div>
                </div>
                <p class="profile-picture-preview-status" hidden aria-live="polite" data-profile-picture-preview-status></p>
                <?php if (!empty($user['profile_picture_mime'])): ?>
                    <label class="profile-picture-remove"><input type="checkbox" name="remove_profile_picture" value="1" data-remove-profile-picture> Remove Current Picture</label>
                <?php endif; ?>
            </div>
        </section>

        <section class="profile-card" aria-labelledby="personal-details-heading">
            <h2 id="personal-details-heading">Personal Details</h2>
            <div class="profile-field-grid">
                <div class="form-group">
                    <label for="first_name">First Name</label>
                    <input type="text" id="first_name" name="first_name" maxlength="100" autocomplete="given-name" value="<?php echo htmlspecialchars((string) ($user['first_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="form-group">
                    <label for="last_name">Last Name</label>
                    <input type="text" id="last_name" name="last_name" maxlength="100" autocomplete="family-name" value="<?php echo htmlspecialchars((string) ($user['last_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="form-group profile-email-field">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" readonly maxlength="254" autocomplete="email" value="<?php echo htmlspecialchars((string) ($user['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if (!empty($user['email'])): ?><p class="field-help"><?php echo !empty($user['email_verified_at']) ? 'Verified for password recovery.' : 'Unverified. Password recovery remains unavailable until verification.'; ?></p><?php endif; ?>
                </div>
                <div class="form-group profile-phone-field">
                    <label for="phone">Phone Number</label>
                    <div class="phone-input-group" data-phone-input-group>
                        <?php echo phoneCountryPicker('phone_country_code', $phone_country_code_value, 'Phone Country Code'); ?>
                        <input type="tel" id="phone" name="phone" value="<?php echo htmlspecialchars($phone_local_value, ENT_QUOTES, 'UTF-8'); ?>" autocomplete="tel-national" inputmode="tel" placeholder="(555) 555-0123" data-phone-number>
                    </div>
                </div>
            </div>
            <div class="form-group profile-timezone-field">
                <label for="display_timezone">Display Timezone</label>
                <select id="display_timezone" name="display_timezone" aria-describedby="display-timezone-help">
                    <option value="">Not Selected — UTC</option>
                    <?php foreach(userTimezoneOptions()as$timezone=>$label): ?>
                    <option value="<?= htmlspecialchars($timezone,ENT_QUOTES,'UTF-8') ?>"<?= ($user['display_timezone']??'')===$timezone?' selected':'' ?>><?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="field-help" id="display-timezone-help">Display timestamps throughout MOED and MessageMonkey in this timezone. Without a selection, timestamps are shown in UTC.</p>
            </div>
            <div class="profile-account-meta">
                <span><strong>Username</strong><?php echo htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                <span><strong>Role</strong><?php echo htmlspecialchars(accountsEnabled() ? accountRoleLabel(['role' => $user['role'], 'is_superadmin' => authenticatedSuperAdmin()]) : ucfirst((string) $user['role']), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <hr class="profile-reviewer-divider">
            <div class="form-group profile-reviewer-email">
                <label for="reimbursement-reviewer-email">Reimbursement Reviewer Email</label>
                <input type="email" id="reimbursement-reviewer-email" name="reimbursement_reviewer_email" maxlength="254" value="<?php echo htmlspecialchars((string) ($user['reimbursement_reviewer_email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                <p class="field-help">Receives a Cc copy when you submit a reimbursement request.</p>
            </div>
        </section>

        <section class="profile-card" aria-labelledby="notification-preferences-heading">
            <h2 id="notification-preferences-heading">Notifications</h2>
            <label class="profile-notification-option">
                <input type="checkbox" name="task_digest_enabled" value="1" data-task-digest-enabled
                    <?php echo !empty($user['task_digest_enabled']) ? 'checked' : ''; ?>
                    <?php echo empty($user['email_verified_at']) ? 'disabled' : ''; ?>>
                <span>
                    <strong>Daily Work Digest</strong>
                    <small>Email me on the selected days with a Dashboard-style snapshot of upcoming engagements, My Work, event readiness, and financial closeouts<?php echo in_array((string) $user['role'], ['admin', 'editor'], true) ? ', plus inbound mail awaiting review' : ''; ?>. Overdue and due-today tasks are highlighted</small>
                </span>
            </label>
            <div class="profile-notification-schedule" data-task-digest-schedule<?php echo !empty($user['task_digest_enabled']) && !empty($user['email_verified_at']) ? '' : ' hidden'; ?>>
                <?php if (!empty($user['email_verified_at'])): ?>
                    <input type="hidden" name="task_digest_schedule_present" value="1">
                <?php endif; ?>
                <div class="profile-notification-time">
                    <label for="task_digest_time">Delivery Time</label>
                    <input type="time" id="task_digest_time" name="task_digest_time"
                        value="<?php echo htmlspecialchars($task_digest_time_value, ENT_QUOTES, 'UTF-8'); ?>"
                        step="60" required
                        <?php echo empty($user['email_verified_at']) ? 'disabled' : ''; ?>>
                    <small>Uses <?php echo htmlspecialchars(applicationTimezoneName(), ENT_QUOTES, 'UTF-8'); ?> time.</small>
                </div>
                <fieldset class="profile-notification-days" <?php echo empty($user['email_verified_at']) ? 'disabled' : ''; ?>>
                    <legend>Delivery Days</legend>
                    <div class="profile-notification-presets" aria-label="Delivery Day Presets">
                        <button type="button" class="button-secondary" data-task-digest-days="31">Weekdays</button>
                        <button type="button" class="button-secondary" data-task-digest-days="96">Weekends</button>
                        <button type="button" class="button-secondary" data-task-digest-days="127">Every Day</button>
                    </div>
                    <div class="profile-notification-day-options">
                        <?php foreach ($task_digest_day_options as $day_value => $day_option): ?>
                            <label title="<?php echo htmlspecialchars($day_option['label'], ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="checkbox" name="task_digest_days[]"
                                    value="<?php echo $day_value; ?>"
                                    <?php echo ($task_digest_days_value & $day_value) !== 0 ? 'checked' : ''; ?>>
                                <span><?php echo htmlspecialchars($day_option['short'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
            <p class="field-help" data-task-digest-paused<?php echo !empty($user['task_digest_enabled']) && !empty($user['email_verified_at']) ? ' hidden' : ''; ?>>Digest delivery is off. Your previous schedule is kept for when you turn it on.</p>
            <?php if (empty($user['email_verified_at'])): ?>
                <p class="field-help">Verify your email address to enable daily digests.</p>
            <?php else: ?>
                <p class="field-help">Delivery begins at the selected time. The mail worker may send a few minutes later.</p>
            <?php endif; ?>
        </section>

        <div class="action-buttons profile-actions">
            <div class="profile-save-actions">
                <a href="engagements.php" class="cancel-button">Cancel</a>
                <button type="submit" class="save-button" data-profile-save data-pending-reminder="user-profile" aria-describedby="profile-unsaved-status">Save Changes</button>
                <span class="sr-only" id="profile-unsaved-status" data-profile-unsaved-status aria-live="polite"></span>
            </div>
            <?php if ($account_security_access && (!empty($user['pending_email']) || (!empty($user['email']) && empty($user['email_verified_at'])))): ?>
                <button type="submit" form="profile-resend-verification-form" class="button-secondary profile-verification-button" data-resend-verification>Resend Email Verification</button>
            <?php endif; ?>
        </div>
        <p class="profile-verification-status" data-verification-status role="status" aria-live="polite" hidden></p>
    </form>
    <?php if ($account_security_access && (!empty($user['pending_email']) || (!empty($user['email']) && empty($user['email_verified_at'])))): ?>
        <form id="profile-resend-verification-form" method="post" action="profile.php" hidden>
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="resend_verification">
        </form>
    <?php endif; ?>
    <?php if ($account_security_access): ?>
    <details class="profile-card profile-recovery-email" aria-labelledby="recovery-email-heading">
        <summary><h2 id="recovery-email-heading">Change Recovery Email</h2></summary>
        <p>Your current address stays in use until the new address is verified. Verification signs out all existing sessions and pauses the daily digest.</p>
        <?php if (!empty($user['pending_email'])): ?>
            <p>Awaiting verification: <strong><?php echo htmlspecialchars($user['pending_email'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
            <form method="post" action="profile.php">
                <?php echo csrfInput(); ?>
                <input type="hidden" name="action" value="cancel_email_change">
                <button data-button="destructive" type="submit" class="button-secondary">Cancel Pending Email Change</button>
            </form>
        <?php endif; ?>
        <form method="post" action="profile.php">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="change_email">
            <div class="profile-field-grid">
                <div class="form-group profile-recovery-email-field"><label for="new-email">New Email Address</label><input type="email" id="new-email" name="email" maxlength="254" autocomplete="email" required></div>
                <div class="form-group profile-recovery-password-field"><label for="email-password">Current Password</label><input type="password" id="email-password" name="password" autocomplete="current-password" maxlength="72" required></div>
                <?php if (!empty($user['two_factor_enabled'])): ?>
                    <div class="form-group"><label for="email-authentication-code">Fresh Authenticator Code</label><input type="text" id="email-authentication-code" name="authentication_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div>
                <?php endif; ?>
            </div>
            <button type="submit" class="save-button">Verify New Email Address</button>
        </form>
    </details>
    <?php endif; ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>

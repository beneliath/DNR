<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/record_workspace_helpers.php';
require_once __DIR__ . '/contact_organization_helpers.php';
require_once __DIR__ . '/two_factor_helpers.php';
include 'contact_photo_helpers.php';
include 'chron_log_helpers.php';
startSecureSession();
requireLogin();

$user_role = $_SESSION['role'] ?? '';
if ($user_role !== 'admin' && $user_role !== 'editor') {
    header('Location: contacts.php');
    exit();
}

$contact_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$record_edit_return = safeRecordReturnUrl($_POST['return_to'] ?? $_GET['return_to'] ?? null, 'contacts.php');
if (!$contact_id) {
    header('Location: contacts.php');
    exit();
}
$draftKey = 'edit_contact.php:' . $contact_id;

$contact_stmt = $conn->prepare(
    "SELECT c.id, c.organization_id, c.contact_first_name, c.contact_last_name,
            c.contact_role, c.contact_role_other, c.contact_email, c.contact_phone,
            c.contact_birthday, c.contact_notes, c.contact_photo_mime, c.contact_photo_sha256,
            LOWER(HEX(c.contact_photo_sha256)) AS contact_photo_version,
            c.contact_photo_updated_at, c.created_at, c.updated_at, c.is_deleted
     FROM contacts c
     LEFT JOIN organizations o ON o.id = c.organization_id
     WHERE c.id = ? AND c.is_deleted = 0
       AND (o.id IS NULL OR o.is_deleted = 0)"
);
if (!$contact_stmt) {
    abortApplication(503, 'The contact is temporarily unavailable.', ['error' => $conn->error]);
}

$contact_stmt->bind_param('i', $contact_id);
$contact_stmt->execute();
$contact_result = $contact_stmt->get_result();
if ($contact_result->num_rows === 0) {
    $contact_stmt->close();
    header('Location: contacts.php');
    exit();
}

$contact = $contact_result->fetch_assoc();
$contact_stmt->close();
try {
    $contact_organizations = fetchContactOrganizations($conn, (int) $contact_id);
} catch (Throwable $exception) {
    abortApplication(503, 'The contact organizations are temporarily unavailable.', [
        'contact_id' => $contact_id,
        'error' => $exception->getMessage(),
    ]);
}
$additional_organization_rows = array_values(array_filter(
    $contact_organizations,
    static fn(array $affiliation): bool => empty($affiliation['is_primary'])
));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['chron_action'])) {
    requireValidCsrfToken();
    $chron_entry_id = \Dnr\Http\RequestInput::positiveInt($_POST, 'chron_entry_id');
    $chron_action = \Dnr\Http\RequestInput::enum(
        $_POST,
        'chron_action',
        ['archive', 'delete']
    );
    try {
        if (!$chron_entry_id) {
            throw new InvalidArgumentException('Select a valid Chron entry.');
        }
        if ($chron_action === 'archive') {
            archiveEntityChronLogEntry(
                $conn,
                'contact',
                $contact_id,
                $chron_entry_id,
                (int) $_SESSION['user_id']
            );
            $_SESSION['chron_action_message'] = 'Chron entry archived.';
        } elseif ($chron_action === 'delete') {
            if ($user_role !== 'admin') {
                http_response_code(403);
                exit('Forbidden.');
            }
            requireRecentAdminElevation('edit_contact.php?id=' . $contact_id . '#chron-log');
            deleteEntityChronLogEntry($conn, 'contact', $contact_id, $chron_entry_id);
            $_SESSION['chron_action_message'] = 'Chron entry permanently deleted.';
        } else {
            throw new InvalidArgumentException('Invalid Chron action.');
        }
    } catch (Throwable $exception) {
        if (!$exception instanceof InvalidArgumentException) {
            applicationLog('error', 'Contact Chron action failed', [
                'contact_id' => $contact_id,
                'chron_entry_id' => $chron_entry_id,
                'chron_action' => $chron_action,
                'error' => $exception->getMessage(),
            ]);
        }
        $_SESSION['chron_action_error'] = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Unable to update the Chron log. Please try again.';
    }
    header('Location: ' . recordUrlWithQuery('edit_contact.php?id=' . $contact_id, ['return_to' => $record_edit_return]) . '#chron-log');
    exit();
}

$error_messages = [];
$error_field_ids = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['save_contact']) || isset($_POST['save_and_add_chron']))) {
    requireValidCsrfToken();

    $normalized_contact = \Dnr\Domain\ContactInput::normalize($_POST);
    $organization_id = $normalized_contact['data']['organization_id'];
    $contact_first_name = (string) $normalized_contact['data']['contact_first_name'];
    $contact_last_name = (string) $normalized_contact['data']['contact_last_name'];
    $contact_role = (string) $normalized_contact['data']['contact_role'];
    $contact_role_other = (string) $normalized_contact['data']['contact_role_other'];
    $contact_email = (string) $normalized_contact['data']['contact_email'];
    $contact_email_confirm = (string) $normalized_contact['data']['contact_email_confirm'];
    $contact_phone = (string) $normalized_contact['data']['contact_phone'];
    $contact_birthday = $normalized_contact['data']['contact_birthday'];
    $contact_notes = (string) $normalized_contact['data']['contact_notes'];
    $contact_phone_country_code = (string) $normalized_contact['data']['contact_phone_country_code'];
    $error_messages = $normalized_contact['errors'];
    foreach ($normalized_contact['error_fields'] as $index => $field_id) {
        if ($field_id !== null) $error_field_ids[$index] = $field_id;
    }
    $additional_organization_rows = $_POST['additional_organizations'] ?? [];
    $additional_organizations = [];
    try {
        $additional_organizations = normalizeContactOrganizationAffiliations(
            $additional_organization_rows,
            $organization_id
        );
    } catch (InvalidArgumentException $exception) {
        $error_messages[] = $exception->getMessage();
    }
    $submitted_chron_entries = [];
    $submitted_chron_versions = [];
    $new_chron_entry = '';
    try {
        $submitted_chron_entries = normalizeSubmittedChronLogEntries(
            $_POST['chron_entries'] ?? null
        );
        $submitted_chron_versions = normalizeSubmittedChronLogVersions(
            $_POST['chron_entry_versions'] ?? null
        );
        if (!is_scalar($_POST['new_chron_entry'] ?? '')) {
            throw new InvalidArgumentException('Enter a valid Chron entry.');
        }
        $new_chron_entry = trim((string) ($_POST['new_chron_entry'] ?? ''));
        if (isset($_POST['save_and_add_chron']) && $new_chron_entry === '') {
            throw new InvalidArgumentException('Enter a Chron entry before adding it.');
        }
        if ($new_chron_entry !== '') {
            $new_chron_entry = normalizeChronLogEntryText($new_chron_entry);
        }
    } catch (InvalidArgumentException $exception) {
        $error_messages[] = $exception->getMessage();
    }
    $remove_contact_photo = isset($_POST['remove_contact_photo']);
    $contact_photo = null;
    try {
        $contact_photo = contactPhotoFromUpload($_FILES['contact_photo'] ?? []);
        if ($contact_photo !== null && $remove_contact_photo) {
            throw new InvalidArgumentException('Choose either a new contact photo or remove the current photo.');
        }
    } catch (InvalidArgumentException $exception) {
        $error_field_ids[count($error_messages)] = 'contact_photo';
        $error_messages[] = $exception->getMessage();
    } catch (Throwable $exception) {
        applicationLog('error', 'Unable to read contact photo upload', ['error' => $exception->getMessage()]);
        $error_field_ids[count($error_messages)] = 'contact_photo';
        $error_messages[] = 'The contact photo could not be uploaded. Try again.';
    }

    if (!$error_messages) {
        $conn->begin_transaction();
        try {
            $submitted_version = is_scalar($_POST['contact_version'] ?? null)
                ? trim((string) $_POST['contact_version'])
                : '';
            $lock_stmt = $conn->prepare(
                'SELECT organization_id, updated_at
                 FROM contacts
                 WHERE id = ? AND is_deleted = 0
                 FOR UPDATE'
            );
            if (!$lock_stmt) {
                throw new RuntimeException('Unable to lock the contact.');
            }
            $lock_stmt->bind_param('i', $contact_id);
            $lock_stmt->execute();
            $locked_contact = $lock_stmt->get_result()->fetch_assoc();
            $lock_stmt->close();
            if (!$locked_contact) {
                throw new InvalidArgumentException('That contact is no longer active.');
            }
            if ($submitted_version === ''
                || !hash_equals((string) $locked_contact['updated_at'], $submitted_version)
            ) {
                throw new InvalidArgumentException(
                    'This contact changed after you opened it. Reload the page before saving so newer changes are not overwritten.'
                );
            }
            if ($organization_id !== null) {
                requireActiveOrganization($conn, $organization_id, true);
            }
            if ($contact_photo !== null) {
                $update_stmt = $conn->prepare(
                    "UPDATE contacts SET
                        organization_id = ?,
                        contact_first_name = ?,
                        contact_last_name = ?,
                        contact_role = ?,
                        contact_role_other = ?,
                        contact_email = ?,
                        contact_phone = ?,
                        contact_birthday = ?,
                        contact_notes = ?,
                        contact_photo = NULL, contact_photo_thumbnail = NULL,
                        contact_photo_key = ?, contact_photo_thumbnail_key = ?,
                        contact_photo_thumbnail_mime = ?,
                        contact_photo_mime = ?,
                        contact_photo_sha256 = ?,
                        contact_photo_updated_at = UTC_TIMESTAMP()
                     WHERE id = ? AND is_deleted = 0"
                );
            } elseif ($remove_contact_photo) {
                $update_stmt = $conn->prepare(
                    "UPDATE contacts SET
                        organization_id = ?,
                        contact_first_name = ?,
                        contact_last_name = ?,
                        contact_role = ?,
                        contact_role_other = ?,
                        contact_email = ?,
                        contact_phone = ?,
                        contact_birthday = ?,
                        contact_notes = ?,
                        contact_photo = NULL,
                        contact_photo_thumbnail = NULL, contact_photo_key = NULL, contact_photo_thumbnail_key = NULL,
                        contact_photo_thumbnail_mime = NULL,
                        contact_photo_mime = NULL,
                        contact_photo_sha256 = NULL,
                        contact_photo_updated_at = UTC_TIMESTAMP()
                     WHERE id = ? AND is_deleted = 0"
                );
            } else {
                $update_stmt = $conn->prepare(
                    "UPDATE contacts SET
                        organization_id = ?,
                        contact_first_name = ?,
                        contact_last_name = ?,
                        contact_role = ?,
                        contact_role_other = ?,
                        contact_email = ?,
                        contact_phone = ?,
                        contact_birthday = ?,
                        contact_notes = ?
                     WHERE id = ? AND is_deleted = 0"
                );
            }
            if (!$update_stmt) {
                throw new RuntimeException('Unable to prepare the contact update.');
            }
            if ($contact_photo !== null) {
                $contact_photo = storePersistentPortrait($conn, $contact_photo, 'contact');
                $contact_photo_data = $contact_photo['storage_key'];
                $contact_photo_thumbnail = $contact_photo['thumbnail_key'];
                $contact_photo_thumbnail_mime = $contact_photo['thumbnail_mime_type'];
                $contact_photo_mime = $contact_photo['mime_type'];
                $contact_photo_sha256 = $contact_photo['sha256'];
                $update_stmt->bind_param(
                    'isssssssssssssi',
                    $organization_id,
                    $contact_first_name,
                    $contact_last_name,
                    $contact_role,
                    $contact_role_other,
                    $contact_email,
                    $contact_phone,
                    $contact_birthday,
                    $contact_notes,
                    $contact_photo_data,
                    $contact_photo_thumbnail,
                    $contact_photo_thumbnail_mime,
                    $contact_photo_mime,
                    $contact_photo_sha256,
                    $contact_id
                );
            } else {
                $update_stmt->bind_param(
                    'issssssssi',
                    $organization_id,
                    $contact_first_name,
                    $contact_last_name,
                    $contact_role,
                    $contact_role_other,
                    $contact_email,
                    $contact_phone,
                    $contact_birthday,
                    $contact_notes,
                    $contact_id
                );
            }
            if (!$update_stmt->execute() || $update_stmt->affected_rows > 1) {
                throw new RuntimeException('Unable to update the contact.');
            }
            $update_stmt->close();
            syncContactOrganizations(
                $conn,
                (int) $contact_id,
                $organization_id,
                $contact_role === 'other' ? $contact_role_other : ucfirst($contact_role),
                $additional_organizations
            );
            $current_user_id = (int) $_SESSION['user_id'];
            updateEntityChronLogEntries(
                $conn,
                'contact',
                $contact_id,
                $submitted_chron_entries,
                $submitted_chron_versions,
                $current_user_id
            );
            if ($new_chron_entry !== '') {
                insertEntityChronLogEntry(
                    $conn,
                    'contact',
                    $contact_id,
                    $new_chron_entry,
                    $current_user_id,
                    (string) ($_SESSION['username'] ?? '')
                );
            }
            $conn->commit();
            $_SESSION['clear_form_drafts'][] = $draftKey;
            $_SESSION['success_message'] = 'Contact updated successfully.';
            header('Location: ' . $record_edit_return);
            exit();
        } catch (Throwable $exception) {
            $conn->rollback();
            if (!$exception instanceof InvalidArgumentException) {
                applicationLog('error', 'Contact update failed', [
                    'contact_id' => $contact_id,
                    'error' => $exception->getMessage(),
                ]);
            }
            $error_messages[] = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Unable to update the contact.';
        }
    }

    $contact['organization_id'] = $organization_id;
    $contact['contact_first_name'] = $contact_first_name;
    $contact['contact_last_name'] = $contact_last_name;
    $contact['contact_role'] = $contact_role;
    $contact['contact_role_other'] = $contact_role_other;
    $contact['contact_email'] = $contact_email;
    $contact['contact_phone'] = $contact_phone;
    $contact['contact_birthday'] = $contact_birthday;
    $contact['contact_notes'] = $contact_notes;
    if (isset($submitted_version)) {
        $contact['updated_at'] = $submitted_version;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $contact_phone_country_code_value = trim($_POST['contact_phone_country_code'] ?? applicationDefaultPhoneCountryCode());
    [, $contact_phone_local_value] = phoneNumberInputParts(
        $_POST['contact_phone'] ?? '',
        $contact_phone_country_code_value
    );
} else {
    [$contact_phone_country_code_value, $contact_phone_local_value] = phoneNumberInputParts(
        $contact['contact_phone'] ?? ''
    );
}
$contact_birthday_input = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_scalar($_POST['contact_birthday'] ?? null)) {
    $contact_birthday_input = trim((string) $_POST['contact_birthday']);
} elseif (!empty($contact['contact_birthday'])) {
    $contact_birthday_input = (string) $contact['contact_birthday'];
}

require_once __DIR__ . '/organization_options_helpers.php';
$selected_options = [$contact['organization_id']];
foreach ($contact_organizations as $affiliation) $selected_options[] = $affiliation['organization_id'];
foreach (array_slice(is_array($_POST['additional_organizations'] ?? null) ? $_POST['additional_organizations'] : [], 0, 100) as $row) {
    if (is_array($row)) $selected_options[] = $row['organization_id'] ?? null;
}
$organization_search = \Dnr\Http\RequestInput::string($_GET, 'organization_search');
$contact_organization_options = boundedOrganizationOptions($conn, $selected_options, $organization_search);
$known_organization_ids = array_column($contact_organization_options, 'id');
foreach ($contact_organizations as $affiliation) {
    if (!in_array($affiliation['organization_id'], $known_organization_ids, false)) {
        $contact_organization_options[] = [
            'id' => $affiliation['organization_id'],
            'organization_name' => $affiliation['organization_name'],
            'is_deleted' => $affiliation['organization_is_deleted'],
        ];
    }
}

$cancel_url = safeRecordReturnUrl($_POST['return_to'] ?? $_GET['return_to'] ?? null, ($_GET['from'] ?? '') === 'view' ? 'view_contact.php?id=' . $contact_id : 'contacts.php');
$contact_photo_version = (string) ($contact['contact_photo_version'] ?? '');
$chron_action_message = (string) ($_SESSION['chron_action_message'] ?? '');
$chron_action_error = (string) ($_SESSION['chron_action_error'] ?? '');
unset($_SESSION['chron_action_message'], $_SESSION['chron_action_error']);

try {
    $chron_page_size = paginationPageSizePreference('edit_contact_chron', $_GET['chron_per_page'] ?? null, 20);
    $chron_entry_count = countEntityChronLogEntries($conn, 'contact', $contact_id);
    $chron_total_pages = max(1, (int) ceil($chron_entry_count / $chron_page_size));
    $chron_page = min(
        (\Dnr\Http\RequestInput::positiveInt($_GET, 'chron_page') ?? 1),
        $chron_total_pages
    );
    $chron_entries = fetchEntityChronLogEntries(
        $conn,
        'contact',
        $contact_id,
        false,
        $chron_page_size,
        ($chron_page - 1) * $chron_page_size
    );
    $archived_chron_count = countEntityChronLogEntries($conn, 'contact', $contact_id, 1);
} catch (Throwable $exception) {
    abortApplication(503, 'The contact Chron log is temporarily unavailable.', [
        'contact_id' => $contact_id,
        'error' => $exception->getMessage(),
    ]);
}
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Edit Contact'), array (
  'styles' =>
  array (
    'assets/css/style.min.css',
    'assets/css/modern.min.css',
    'assets/css/pages/record_workspace.min.css',
    'assets/css/pages/edit_contact.min.css',
    'assets/css/pages/contact_form.min.css',
  ),
  'scripts' =>
  array (
    0 =>
    array (
      'path' => 'assets/js/contact-photo.min.js',
    ),
    array (
      'path' => 'assets/js/relationship-search.min.js',
    ),
  ),
)); ?>
<body class="edit-contact-body">
<?php include 'templates/header.php'; ?>
<div class="container edit-contact-page" role="main">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="contacts.php">Contacts</a><span aria-hidden="true">/</span><span>Edit Contact</span></nav>
    <div class="page-heading form-page-heading edit-contact-heading">
        <div class="form-heading-content">
            <h1>Edit Contact</h1>
            <?php renderFormHeadingSummary('Update contact information and roles at each organization.', false); ?>
        </div>
    </div>

    <?php if ($error_messages): ?>
        <?php echo formErrorSummary($error_messages, $error_field_ids); ?>
    <?php endif; ?>
    <?php if ($chron_action_message !== ''): ?>
        <p class="success"><?php echo htmlspecialchars($chron_action_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($chron_action_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($chron_action_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <?php include __DIR__ . '/templates/organization_search_fallback.php'; ?>
    <form id="contact-edit-form" class="directory-form" method="post" enctype="multipart/form-data" action="edit_contact.php?id=<?php echo $contact_id; ?><?php echo ($_GET['from'] ?? '') === 'view' ? '&amp;from=view' : ''; ?>" data-chron-form data-draft-relationships data-recoverable-draft="<?php echo htmlspecialchars($draftKey, ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo csrfInput(); ?>
        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($record_edit_return, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="contact_version" value="<?php echo htmlspecialchars((string) $contact['updated_at'], ENT_QUOTES, 'UTF-8'); ?>">
        <?php renderFormDraftPanel(); ?>
        <?php renderRequiredFieldsNote(); ?>
        <!-- Enter in a contact field saves the contact, not the later Chron action. -->
        <button data-button="primary" type="submit" name="save_contact" value="1" hidden>Save Changes</button>

        <div class="form-section directory-form-fields contact-layout-form">
        <div class="contact-form-overview">
            <section class="contact-form-photo" aria-label="Contact Photo">
                <div class="form-group contact-photo-field">
                    <div class="contact-photo-upload">
                        <div class="contact-photo-preview">
                            <img src="contact_photo.php?id=<?php echo $contact_id; ?>&amp;size=full&amp;v=<?php echo $contact_photo_version; ?>" width="96" height="96" alt="Current contact photo for <?php echo htmlspecialchars($contact['contact_first_name'] . ' ' . $contact['contact_last_name'], ENT_QUOTES, 'UTF-8'); ?>" data-contact-photo-preview>
                        </div>
                        <div>
                            <label for="contact_photo">Choose a New Picture</label>
                            <input type="hidden" name="MAX_FILE_SIZE" value="<?php echo CONTACT_PHOTO_MAX_BYTES; ?>">
                            <input type="file" id="contact_photo" name="contact_photo" accept="image/jpeg,image/png,image/webp" data-max-bytes="<?php echo CONTACT_PHOTO_MAX_BYTES; ?>" data-contact-photo-input>
                            <p class="field-help">JPEG, PNG, or WebP; maximum 5 MB.</p>
                        </div>
                    </div>
                    <?php include __DIR__ . '/templates/contact_photo_paste.php'; ?>
                    <div class="contact-photo-feedback">
                        <p class="contact-photo-preview-status" hidden aria-live="polite" data-contact-photo-preview-status></p>
                        <?php if (!empty($contact['contact_photo_mime'])): ?>
                            <label class="contact-photo-remove"><input type="checkbox" name="remove_contact_photo" value="1" <?php echo isset($_POST['remove_contact_photo']) ? 'checked' : ''; ?> data-remove-contact-photo> Remove Current Photo</label>
                        <?php endif; ?>
                    </div>
                </div>
            </section>
            <section class="contact-form-details" aria-label="Contact Details">
                <div class="form-row">
                    <div class="form-group">
                        <label for="contact_first_name" class="required">First Name</label>
                        <input type="text" name="contact_first_name" id="contact_first_name" required autocomplete="given-name" value="<?php echo htmlspecialchars($contact['contact_first_name'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="contact_last_name" class="required">Last Name</label>
                        <input type="text" name="contact_last_name" id="contact_last_name" required autocomplete="family-name" value="<?php echo htmlspecialchars($contact['contact_last_name'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-group contact-form-email">
                    <label for="contact_email" class="required">Email</label>
                    <input type="email" name="contact_email" id="contact_email" required value="<?php echo htmlspecialchars($contact['contact_email'], ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div class="contact-phone-birthday-row">
                    <div class="form-group contact-phone-field">
                        <div class="contact-control-pair">
                            <label for="contact_phone">Phone Number</label>
                            <div class="phone-input-group" data-phone-input-group>
                                <?php echo phoneCountryPicker('contact_phone_country_code', $contact_phone_country_code_value); ?>
                                <input type="tel" name="contact_phone" id="contact_phone" value="<?php echo htmlspecialchars($contact_phone_local_value, ENT_QUOTES, 'UTF-8'); ?>" placeholder="(111) 111-1111" autocomplete="tel-national" inputmode="tel" data-phone-number>
                            </div>
                        </div>
                    </div>

                    <div class="form-group contact-birthday-field">
                        <div class="contact-control-pair">
                            <label for="contact_birthday">Birthday</label>
                            <input type="text" name="contact_birthday" id="contact_birthday" value="<?php echo htmlspecialchars($contact_birthday_input, ENT_QUOTES, 'UTF-8'); ?>" data-date-picker="birthday" placeholder="MM/DD" autocomplete="off" maxlength="5" pattern="[0-9]{2}/[0-9]{2}" aria-describedby="contact-birthday-help">
                        </div>
                        <p class="field-help" id="contact-birthday-help">Optional; repeats annually.</p>
                    </div>
                </div>
            </section>
            <section class="contact-form-organization" aria-label="Organization and Role">
                <div class="contact-form-organization-selector">
                    <div class="form-group">
                        <label for="primary-organization-search">Find an Organization</label>
                        <input type="search" id="primary-organization-search" placeholder="Find an Organization" aria-label="Find an Organization for Primary Organization" data-relationship-search-input>
                    </div>
                    <div class="form-group contact-form-primary-organization">
                        <label for="organization_id">Primary Organization</label>
                        <select name="organization_id" id="organization_id" data-organization-search data-relationship-search-input-id="primary-organization-search">
                            <option value="" <?php echo $contact['organization_id'] === null ? 'selected' : ''; ?>>No Organization</option>
                            <?php foreach ($contact_organization_options as $organization): ?>
                                <?php if (!empty($organization['is_deleted'])) continue; ?>
                                <option value="<?php echo (int) $organization['id']; ?>" <?php echo (int) $contact['organization_id'] === (int) $organization['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($organization['organization_name'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="field-help" role="status" data-relationship-search-status></p>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <div class="contact-control-pair">
                            <label for="contact_role" class="required">Primary Role</label>
                            <select name="contact_role" id="contact_role" required>
                                <?php foreach (\Dnr\Domain\ReferenceData::contactRoles() as $role): ?>
                                    <option value="<?php echo htmlspecialchars($role, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $contact['contact_role'] === $role ? 'selected' : ''; ?>><?php echo htmlspecialchars(\Dnr\Domain\ReferenceData::label($role), ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group" id="other_role_group"<?php echo ($contact['contact_role'] ?? '') === 'other' ? '' : ' hidden'; ?>>
                        <div class="contact-control-pair">
                            <label for="contact_role_other">Other Role Description</label>
                            <input type="text" name="contact_role_other" id="contact_role_other" value="<?php echo htmlspecialchars($contact['contact_role_other'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <?php include __DIR__ . '/templates/contact_organization_affiliations.php'; ?>

        <div class="form-group">
            <label for="contact_notes">Notes</label>
            <textarea name="contact_notes" id="contact_notes" rows="6" placeholder="Add incidental notes about this person."><?php echo htmlspecialchars($contact['contact_notes'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
        </div>

        </div>
    </form>

    <?php
    $chron_entity_label = 'contact';
    $chron_edit_form_id = 'contact-edit-form';
    $chron_edit_url = recordUrlWithQuery('edit_contact.php?id=' . $contact_id, ['return_to' => $record_edit_return]);
    $chron_restore_url = 'restore_entity_chron_entries.php?entity_type=contact&entity_id=' . $contact_id;
    include 'templates/entity_chron_log_edit_section.php';
    ?>

    <div class="action-buttons">
        <a href="<?php echo htmlspecialchars($cancel_url, ENT_QUOTES, 'UTF-8'); ?>" class="action-button cancel-button">Cancel</a>
        <button type="submit" name="save_contact" value="1" class="action-button save-button" form="contact-edit-form" data-pending-reminder="contact">Save Changes</button>
    </div>
</div>

<?php renderScript('assets/js/record-workspace.min.js'); ?>
<?php include 'templates/footer.php'; ?>
</body>
</html>

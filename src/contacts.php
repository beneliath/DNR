<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/bulk_delete_helpers.php';
require_once __DIR__ . '/record_workspace_helpers.php';
require_once __DIR__ . '/contact_organization_helpers.php';
$conn = applicationDatabaseConnection();
include 'contact_photo_helpers.php';
include 'two_factor_helpers.php';
startSecureSession();
requireLogin();

$user_role = $_SESSION['role'] ?? '';
$allowed_page_sizes = [20, 50, 100];

$list_status = \Dnr\Http\RequestInput::string(
    $_POST,
    'list_status',
    \Dnr\Http\RequestInput::string($_GET, 'status')
) === 'archived'
    ? 'archived'
    : 'active';
$show_archived = $list_status === 'archived';

// Handle archive, restore, and permanent deletion through authenticated POST requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $contact_id = filter_input(INPUT_POST, 'contact_id', FILTER_VALIDATE_INT);
    $action = \Dnr\Http\RequestInput::string($_POST, 'action');
    $action_succeeded = false;
    $action_error = '';

    if (in_array($action, ['archive', 'restore'], true) && !canArchiveEntries($user_role)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if ($action === 'delete' && !canDeleteEntries($user_role)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if ($action === 'delete') {
        requireRecentAdminElevation('contacts.php?' . http_build_query(['status' => $list_status]));
    }

    if ($contact_id && $action === 'archive') {
        $active_inquiry_count = contactActiveInquiryCount($conn, $contact_id);
        if ($active_inquiry_count === null) {
            $action_error = 'Unable to verify the Contact dependencies. Please try again.';
        } elseif ($active_inquiry_count > 0) {
            $action_error = 'This Contact cannot be archived while linked to '
                . $active_inquiry_count . ' active '
                . ($active_inquiry_count === 1 ? 'Inquiry' : 'Inquiries')
                . '. Reassign or resolve the related work first.';
        } else {
            $action_succeeded = archiveEntity($conn, 'contact', $contact_id);
        }
        $action_message = 'Contact archived.';
    } elseif ($contact_id && $action === 'restore') {
        $action_succeeded = restoreEntity($conn, 'contact', $contact_id);
        $action_message = 'Contact restored.';
    } elseif ($contact_id && $action === 'delete') {
        $action_succeeded = permanentlyDeleteEntity($conn, 'contact', $contact_id);
        $action_message = 'Contact permanently deleted.';
    } else {
        http_response_code(400);
        exit('Invalid contact action.');
    }

    if ($action_succeeded) {
        $_SESSION['contact_action_message'] = $action_message;
    } else {
        $_SESSION['contact_action_error'] = $action_error !== ''
            ? $action_error
            : 'Unable to update the Contact. Please try again.';
    }

    header('Location: ' . safeRecordReturnUrl($_POST['return_to'] ?? null, 'contacts.php?' . http_build_query(['status' => $list_status])));
    exit();
}

$action_message = $_SESSION['contact_action_message'] ?? '';
$action_error = $_SESSION['contact_action_error'] ?? '';
unset($_SESSION['contact_action_message'], $_SESSION['contact_action_error']);
generateCsrfToken();
releaseApplicationSessionLock();

$page_size = paginationPageSizePreference('contacts', $_GET['per_page'] ?? null, 20, $allowed_page_sizes);

$sort_input = $_GET;
if (!array_key_exists('last_name_sort', $sort_input) && array_key_exists('sort', $sort_input)) {
    $sort_input['last_name_sort'] = $sort_input['sort'];
}
$selected_sort = listSortSelection($sort_input, [
    'last_name' => ['last_name_sort', 'asc'],
    'organization' => ['organization_sort', 'asc'],
], 'last_name');
$sort_column = $selected_sort['column'];
$last_name_sort = $sort_column === 'last_name' ? $selected_sort['direction'] : 'asc';
$organization_sort = $sort_column === 'organization' ? $selected_sort['direction'] : 'asc';
$search = \Dnr\Http\RequestInput::string($_GET, 'q', '', 256);
$fulltext_query = fulltextSearchQuery($search);
if ($fulltext_query === '') {
    $search = '';
}

if ($sort_column === 'organization') {
    $order_direction = $organization_sort === 'desc' ? 'DESC' : 'ASC';
    $order_clause = "COALESCE(o.organization_name, '') {$order_direction},
                     c.contact_last_name {$order_direction},
                     c.contact_first_name {$order_direction},
                     c.id {$order_direction}";
} else {
    $order_direction = $last_name_sort === 'desc' ? 'DESC' : 'ASC';
    $order_clause = "c.contact_last_name {$order_direction},
                     c.contact_first_name {$order_direction},
                     c.id {$order_direction}";
}

$cursor_keys = $sort_column === 'organization'
    ? ['organization', 'last_name', 'first_name', 'id']
    : ['last_name', 'first_name', 'id'];
$cursor = decodePaginationCursor(
    \Dnr\Http\RequestInput::string($_GET, 'cursor'),
    $cursor_keys
);

$archive_value = $show_archived ? 1 : 0;
$active_organization_filter = '';
$search_filter = $fulltext_query === ''
    ? ''
    : " AND (
        MATCH(
            c.contact_first_name, c.contact_last_name, c.contact_email,
            c.contact_phone, c.contact_role_other, c.contact_notes
        ) AGAINST (? IN BOOLEAN MODE)
        OR MATCH(
            o.organization_name, o.notes, o.affiliation, o.distinctives,
            o.email, o.phone, o.physical_city, o.physical_state,
            o.mailing_city, o.mailing_state
        ) AGAINST (? IN BOOLEAN MODE)
        OR EXISTS (
            SELECT 1 FROM contact_organizations affiliation
            INNER JOIN organizations affiliated_org ON affiliated_org.id = affiliation.organization_id
            WHERE affiliation.contact_id = c.id
              AND MATCH(
                  affiliated_org.organization_name, affiliated_org.notes, affiliated_org.affiliation, affiliated_org.distinctives,
                  affiliated_org.email, affiliated_org.phone, affiliated_org.physical_city, affiliated_org.physical_state,
                  affiliated_org.mailing_city, affiliated_org.mailing_state
              ) AGAINST (? IN BOOLEAN MODE)
        )
    )";
$cursor_filter = '';
$cursor_types = '';
$cursor_values = [];
if ($cursor !== null && ctype_digit((string) $cursor['id'])) {
    $comparison = $order_direction === 'ASC' ? '>' : '<';
    $columns = $sort_column === 'organization'
        ? ["COALESCE(o.organization_name, '')", 'c.contact_last_name', 'c.contact_first_name', 'c.id']
        : ['c.contact_last_name', 'c.contact_first_name', 'c.id'];
    $values = $sort_column === 'organization'
        ? [(string) $cursor['organization'], (string) $cursor['last_name'], (string) $cursor['first_name'], (int) $cursor['id']]
        : [(string) $cursor['last_name'], (string) $cursor['first_name'], (int) $cursor['id']];
    $terms = [];
    foreach ($columns as $index => $column) {
        $term = [];
        for ($previous = 0; $previous < $index; $previous++) {
            $term[] = $columns[$previous] . ' = ?';
            $cursor_values[] = $values[$previous];
            $cursor_types .= 's';
        }
        $term[] = $column . " {$comparison} ?";
        $cursor_values[] = $values[$index];
        $cursor_types .= $index === count($columns) - 1 ? 'i' : 's';
        $terms[] = '(' . implode(' AND ', $term) . ')';
    }
    $cursor_filter = ' AND (' . implode(' OR ', $terms) . ')';
} else {
    $cursor = null;
}
$query_limit = $page_size;

$contact_from = "FROM contacts c
                 LEFT JOIN organizations o ON c.organization_id = o.id
                 WHERE c.is_deleted = {$archive_value}{$active_organization_filter}{$search_filter}";
$search_values = $fulltext_query !== '' ? [$fulltext_query, $fulltext_query, $fulltext_query] : [];
$listCounts = listStatusCounts($conn, "FROM contacts c LEFT JOIN organizations o ON c.organization_id=o.id WHERE 1=1{$active_organization_filter}{$search_filter}", $search_values, ['active'=>'c.is_deleted=0','archived'=>'c.is_deleted=1']);
$total_contacts = $listCounts[$list_status];
$total_pages = max(1, (int) ceil($total_contacts / $page_size));
$requested_page = \Dnr\Http\RequestInput::positiveInt($_GET, 'page');

// Existing cursor links still open the corresponding numbered page.
if ($requested_page === null && $cursor !== null) {
    $remaining_stmt = $conn->prepare("SELECT COUNT(*) {$contact_from}{$cursor_filter}");
    $remaining_values = array_merge($search_values, $cursor_values);
    $remaining_types = ($search_values !== [] ? 'sss' : '') . $cursor_types;
    $remaining_stmt->bind_param($remaining_types, ...$remaining_values);
    $remaining_stmt->execute();
    $remaining_contacts = (int) $remaining_stmt->get_result()->fetch_row()[0];
    $remaining_stmt->close();
    $requested_page = intdiv($total_contacts - $remaining_contacts, $page_size) + 1;
}
$current_page = min($requested_page ?? 1, $total_pages);
$page_offset = ($current_page - 1) * $page_size;

$contact_query = "SELECT
                    c.id,
                    c.organization_id,
                    c.contact_first_name,
                    c.contact_last_name,
                    c.contact_phone,
                    c.contact_email,
                    c.contact_photo_mime,
                    LOWER(HEX(c.contact_photo_sha256)) AS contact_photo_version,
                    o.organization_name,
                    o.is_deleted AS organization_is_archived
                  {$contact_from}
                  ORDER BY {$order_clause}
                  LIMIT ? OFFSET ?";
$contact_stmt = $conn->prepare($contact_query);
if (!$contact_stmt) {
    abortApplication(503, 'Contacts are temporarily unavailable.', ['error' => $conn->error]);
}

$contact_types = ($fulltext_query !== '' ? 'sss' : '') . 'ii';
$contact_values = array_merge($search_values, [$query_limit, $page_offset]);
$contact_bind = [$contact_types];
foreach ($contact_values as &$contact_value) $contact_bind[] = &$contact_value;
unset($contact_value);
$contact_stmt->bind_param(...$contact_bind);
if (!$contact_stmt->execute()) {
    abortApplication(503, 'Contacts are temporarily unavailable.', ['error' => $conn->error]);
}
$contacts = $contact_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
try {
    $contact_organizations_by_id = fetchContactOrganizationsForContacts(
        $conn,
        array_map('intval', array_column($contacts, 'id'))
    );
} catch (Throwable $exception) {
    abortApplication(503, 'Contact organizations are temporarily unavailable.', [
        'error' => $exception->getMessage(),
    ]);
}
function contactsPageUrl(
    $page,
    $page_size,
    $sort_column,
    $last_name_sort,
    $organization_sort,
    $list_status,
    $search = ''
) {
    $parameters = [
        'page' => max(1, (int) $page),
        'per_page' => $page_size,
        'sort_by' => $sort_column,
        'last_name_sort' => $last_name_sort,
        'organization_sort' => $organization_sort,
        'status' => $list_status,
    ];
    if ($search !== '') {
        $parameters['q'] = $search;
    }
    return 'contacts.php?' . http_build_query($parameters);
}
$list_current_url = contactsPageUrl($current_page, $page_size, $sort_column, $last_name_sort, $organization_sort, $list_status, $search);
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Contacts'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/contacts.min.css',
    3 => 'assets/css/pages/record_workspace.min.css',
  ),
)); ?>
<body class="contacts-body">
<?php include 'templates/header.php'; ?>
<main class="container contacts-page">
    <div class="page-heading contacts-heading">
        <div><h1 data-width-label="Archived Contacts"><span><?php echo $show_archived ? 'Archived Contacts' : 'Contacts'; ?></span></h1><p class="page-intro">Find the people connected to every organization and engagement.</p></div>
        <?php if ($user_role === 'admin' || $user_role === 'editor'): ?>
            <a href="add_contact.php" class="button-add"<?php if ($show_archived): ?> data-visibility-placeholder aria-hidden="true" tabindex="-1"<?php endif; ?>>+ New Contact</a>
        <?php endif; ?>
    </div>

    <?php if ($action_message !== ''): ?>
        <p class="success"><?php echo htmlspecialchars($action_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($action_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($action_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <div class="list-controls directory-list-controls">
        <div class="directory-filter-row">
            <?php renderListContextTabs([
                'active' => ['Active', contactsPageUrl(null, $page_size, $sort_column, $last_name_sort, $organization_sort, 'active', $search)],
                'archived' => ['Archived', contactsPageUrl(null, $page_size, $sort_column, $last_name_sort, $organization_sort, 'archived', $search)],
            ], $list_status, 'Contact Status', $listCounts); ?>
            <form method="get" action="contacts.php" class="list-search-form unified-list-filter" role="search">
                <input type="hidden" name="status" value="<?php echo htmlspecialchars($list_status, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="per_page" value="<?php echo $page_size; ?>">
                <input type="hidden" name="sort_by" value="<?php echo htmlspecialchars($sort_column, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="last_name_sort" value="<?php echo htmlspecialchars($last_name_sort, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="organization_sort" value="<?php echo htmlspecialchars($organization_sort, ENT_QUOTES, 'UTF-8'); ?>">
                <label class="visually-hidden" for="contact-search">Search Contacts</label>
                <span class="search-icon" aria-hidden="true">⌕</span>
                <input type="search" id="contact-search" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search Contacts">
                <?php if ($search !== ''): ?><a href="<?php echo htmlspecialchars(contactsPageUrl(null, $page_size, $sort_column, $last_name_sort, $organization_sort, $list_status), ENT_QUOTES, 'UTF-8'); ?>" class="clear-search">Clear</a><?php endif; ?>
                <button type="submit" class="button-secondary" data-pending-reminder="list-search">Search</button>
                <a data-button="tertiary" href="contacts.php" class="button-secondary directory-clear-filters">Clear Filters</a>
            </form>
        </div>
    </div>

    <?php if ($search !== ''): ?>
        <p class="result-context">Showing contacts matching “<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>”.</p>
    <?php endif; ?>

    <?php renderPagination($total_contacts, $current_page, $page_size, $list_current_url, 'contacts', 'Contact pages'); ?>
    <div class="record-table-pane contact-table-pane">
        <?php renderBulkDeleteToolbar('contact', $list_current_url, true); ?>
        <div class="contact-table-wrapper data-table-scroll">
        <table class="contact-table data-table mobile-record-table sortable-table">
            <thead>
                <tr>
                    <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'last_name', $last_name_sort); ?>"><a class="table-sort-link" aria-label="Sort Contacts by Last Name" href="<?php echo htmlspecialchars(contactsPageUrl(null, $page_size, 'last_name', $sort_column === 'last_name' && $last_name_sort === 'asc' ? 'desc' : 'asc', $organization_sort, $list_status, $search), ENT_QUOTES, 'UTF-8'); ?>">Contact <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'last_name', $last_name_sort); ?></span></a></th>
                    <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'organization', $organization_sort); ?>"><a class="table-sort-link" aria-label="Sort Contacts by Primary Organization" href="<?php echo htmlspecialchars(contactsPageUrl(null, $page_size, 'organization', $last_name_sort, $sort_column === 'organization' && $organization_sort === 'asc' ? 'desc' : 'asc', $list_status, $search), ENT_QUOTES, 'UTF-8'); ?>">Organizations <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'organization', $organization_sort); ?></span></a></th>
                    <th scope="col">Phone Number</th>
                    <th scope="col">Email Address</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($contacts === []): ?>
                    <tr>
                        <td colspan="5" class="empty-state">No contacts match the current view.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($contacts as $rowIndex => $contact): ?>
                        <tr>
                            <td data-field="Contact">
                                <span class="contact-name-cell">
                                    <?php renderBulkDeleteCheckbox((int) $contact['id'], $contact['contact_first_name'] . ' ' . $contact['contact_last_name']); ?>
                                    <?php if (!empty($contact['contact_photo_mime'])): ?>
                                        <img class="contact-list-avatar" src="<?php echo htmlspecialchars(
                                            'contact_photo.php?id=' . (int) $contact['id']
                                                . '&v=' . (string) ($contact['contact_photo_version'] ?? ''),
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ); ?>" alt="" width="42" height="42" decoding="async"<?= $rowIndex >= 5 ? ' loading="lazy"' : '' ?>>
                                    <?php else: ?>
                                        <span class="contact-list-avatar" aria-hidden="true"><?php echo htmlspecialchars(contactInitials($contact), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <a class="record-link" href="view_contact.php?id=<?php echo (int) $contact['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>"><?php echo htmlspecialchars(
                                        $contact['contact_last_name'] . ', ' . $contact['contact_first_name'],
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ); ?></a>
                                </span>
                            </td>
                            <td data-field="Organizations">
                                <?php $listed_affiliations = $contact_organizations_by_id[(int) $contact['id']] ?? []; ?>
                                <?php if ($listed_affiliations !== []): ?>
                                    <ul class="contact-affiliation-list">
                                        <?php foreach ($listed_affiliations as $affiliation): ?>
                                            <li>
                                                <a href="view_organization.php?id=<?php echo (int) $affiliation['organization_id']; ?>"><?php echo htmlspecialchars($affiliation['organization_name'], ENT_QUOTES, 'UTF-8'); ?></a>
                                                <span class="contact-affiliation-kind"><?php echo !empty($affiliation['is_primary']) ? 'Primary' : 'Additional'; ?></span>
                                                <?php if (!empty($affiliation['organization_is_deleted'])): ?><span class="archive-status">Archived</span><?php endif; ?>
                                                <?php if ($affiliation['role_title'] !== ''): ?><small><?php echo htmlspecialchars($affiliation['role_title'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    No organizations linked
                                <?php endif; ?>
                            </td>
                            <td data-field="Phone Number">
                                <?php if (!empty($contact['contact_phone'])): ?>
                                    <a class="contact-phone-link" href="tel:<?php echo htmlspecialchars($contact['contact_phone'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars(formatPhoneNumberForDisplay($contact['contact_phone']), ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td data-field="Email Address">
                                <?php if (!empty($contact['contact_email'])): ?>
                                    <a href="mailto:<?php echo htmlspecialchars($contact['contact_email'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($contact['contact_email'], ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td data-field="Actions">
                                <div class="action-buttons">
                                    <a href="view_contact.php?id=<?php echo (int) $contact['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button view-button" aria-label="View Contact" title="View" data-tooltip="View"><?php echo actionIconSvg('view'); ?></a>
                                    <?php if (!$show_archived && empty($contact['organization_is_archived']) && ($user_role === 'admin' || $user_role === 'editor')): ?>
                                        <a href="edit_contact.php?id=<?php echo (int) $contact['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button edit-button" aria-label="Edit Contact" title="Edit" data-tooltip="Edit"><?php echo actionIconSvg('edit'); ?></a>
                                    <?php endif; ?>
                                    <?php if (canArchiveEntries($user_role)): ?>
                                        <?php if ($show_archived): ?>
                                            <form method="post" action="contacts.php">
                                                <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="contact_id" value="<?php echo (int) $contact['id']; ?>">
                                                <input type="hidden" name="list_status" value="archived">
                                                <input type="hidden" name="action" value="restore">
                                                <button type="submit" class="action-button action-icon-button restore-button" aria-label="Restore Contact" title="Restore" data-tooltip="Restore"><?php echo actionIconSvg('restore'); ?></button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="contacts.php">
                                                <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="contact_id" value="<?php echo (int) $contact['id']; ?>">
                                                <input type="hidden" name="list_status" value="active">
                                                <input type="hidden" name="action" value="archive">
                                                <button type="submit" class="action-button action-icon-button archive-button" aria-label="Archive Contact" title="Archive" data-tooltip="Archive"><?php echo actionIconSvg('archive'); ?></button>
                                            </form>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (canDeleteEntries($user_role)): ?>
                                        <form method="post" action="contacts.php"
                                              data-delete-confirmation="Permanently delete this contact?"
                                              <?php if ($show_archived): ?>data-archive-button-label="Keep Archived"<?php else: ?>data-archive-action="archive"<?php endif; ?>>
                                            <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="contact_id" value="<?php echo (int) $contact['id']; ?>">
                                            <input type="hidden" name="list_status" value="<?php echo $list_status; ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <button type="submit" class="action-button action-icon-button delete-button" aria-label="Delete Contact" title="Delete" data-tooltip="Delete"><?php echo actionIconSvg('delete'); ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>

    <?php renderPagination($total_contacts, $current_page, $page_size, $list_current_url, 'contacts', 'Contact pages'); ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>
<?php $contact_stmt->close(); ?>

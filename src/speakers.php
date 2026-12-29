<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/bulk_delete_helpers.php';
require_once __DIR__ . '/speaker_helpers.php';
require_once __DIR__ . '/record_workspace_helpers.php';
$conn = applicationDatabaseConnection();
startSecureSession();
requireLogin();
$can_manage_speakers = hasRole(['admin', 'editor']);
$action_message = $_SESSION['speaker_action_message'] ?? '';
$action_error = $_SESSION['speaker_action_error'] ?? '';
unset($_SESSION['speaker_action_message'], $_SESSION['speaker_action_error']);
generateCsrfToken();
releaseApplicationSessionLock();
$page_size = paginationPageSizePreference('speakers', $_GET['per_page'] ?? null, 20, [20, 50, 100]);
$search = \Dnr\Http\RequestInput::string($_GET, 'q', '', 255);
$selected_sort = listSortSelection($_GET, ['name' => ['name_sort', 'asc']], 'name');
$name_sort = $selected_sort['direction'];
$direction = $name_sort === 'desc' ? 'DESC' : 'ASC';
$from = 'FROM speakers WHERE LOCATE(?, name) > 0 OR LOCATE(?, email) > 0 OR LOCATE(?, phone) > 0';
$pagination = queryPagination($conn, $from, 'sss', [$search, $search, $search], $page_size, $_GET['page'] ?? null);
$total_speakers = $pagination['total'];
$current_page = $pagination['page'];
$offset = $pagination['offset'];
$sortName = speakerSortNameSql();
$stmt = $conn->prepare("SELECT id, name, email, phone, photo_mime, version {$from} ORDER BY {$sortName} {$direction}, name {$direction}, id {$direction} LIMIT ? OFFSET ?");
$stmt->bind_param('sssii', $search, $search, $search, $page_size, $offset);
$stmt->execute();
$speakers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$list_current_url = 'speakers.php?' . http_build_query(['page' => $current_page, 'per_page' => $page_size,
    'name_sort' => $name_sort, 'q' => $search]);
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Speakers'), ['styles' => ['assets/css/style.min.css', 'assets/css/modern.min.css', 'assets/css/pages/contacts.min.css', 'assets/css/pages/record_workspace.min.css', 'assets/css/pages/speakers.min.css']]); ?>
<body class="contacts-body">
<?php include 'templates/header.php'; ?>
<main class="container contacts-page">
    <div class="page-heading contacts-heading">
        <div><h1>Speakers</h1><p class="page-intro">Find the speakers connected to your presentations.</p></div>
        <?php if ($can_manage_speakers): ?><a class="button-add" href="edit_speaker.php?return_to=<?php echo urlencode($list_current_url); ?>">+ New Speaker</a><?php endif; ?>
    </div>
    <?php if ($action_message !== ''): ?><p class="success"><?php echo htmlspecialchars($action_message, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <?php if ($action_error !== ''): ?><p class="error"><?php echo htmlspecialchars($action_error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
    <div class="list-controls directory-list-controls">
        <div class="directory-filter-row">
            <form method="get" action="speakers.php" class="list-search-form unified-list-filter" role="search">
                <input type="hidden" name="per_page" value="<?php echo $page_size; ?>">
                <input type="hidden" name="name_sort" value="<?php echo $name_sort; ?>">
                <label class="visually-hidden" for="speaker-search">Search Speakers</label>
                <span class="search-icon" aria-hidden="true">⌕</span>
                <input type="search" id="speaker-search" name="q" maxlength="255" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search Speakers">
                <?php if ($search !== ''): ?><a class="clear-search" href="<?php echo htmlspecialchars(recordUrlWithQuery($list_current_url, ['q' => null, 'page' => 1]), ENT_QUOTES, 'UTF-8'); ?>">Clear</a><?php endif; ?>
                <button type="submit" class="button-secondary" data-pending-reminder="list-search">Search</button>
                <a data-button="tertiary" href="speakers.php" class="button-secondary directory-clear-filters">Clear Filters</a>
            </form>
        </div>
    </div>
    <?php if ($search !== ''): ?><p class="result-context">Showing speakers matching “<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>”.</p><?php endif; ?>
    <?php renderPagination($total_speakers, $current_page, $page_size, $list_current_url, 'speakers', 'Speaker pages'); ?>
    <div class="record-table-pane speaker-table-pane">
        <?php renderBulkDeleteToolbar('speaker', $list_current_url, true); ?>
        <div class="contact-table-wrapper data-table-scroll">
        <table class="contact-table speaker-table data-table mobile-record-table sortable-table">
            <thead><tr>
                <th scope="col" aria-sort="<?php echo listSortState(true, $name_sort); ?>"><a class="table-sort-link" aria-label="Sort Speakers by Last Name" href="<?php echo htmlspecialchars(recordUrlWithQuery($list_current_url, ['page' => 1, 'name_sort' => $name_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Speaker <span aria-hidden="true"><?php echo listSortArrow(true, $name_sort); ?></span></a></th>
                <th scope="col">Phone Number</th><th scope="col">Email Address</th><th scope="col">Actions</th>
            </tr></thead>
            <tbody>
            <?php foreach ($speakers as $speaker): ?>
                <tr>
                    <td data-field="Speaker"><span class="contact-name-cell"><?php renderBulkDeleteCheckbox((int) $speaker['id'], $speaker['name']); ?>
                        <?php if (!empty($speaker['photo_mime'])): ?><img class="contact-list-avatar" src="speaker_photo.php?id=<?php echo (int) $speaker['id']; ?>&amp;v=<?php echo (int) $speaker['version']; ?>" alt="" loading="lazy" width="40" height="40">
                        <?php else: ?><span class="contact-list-avatar" aria-hidden="true"><?php echo htmlspecialchars(speakerInitials($speaker), ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                        <a class="record-link" href="view_speaker.php?id=<?php echo (int) $speaker['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>"><?php echo htmlspecialchars($speaker['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                    </span></td>
                    <td data-field="Phone Number"><a class="contact-phone-link" href="tel:<?php echo htmlspecialchars($speaker['phone'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(formatPhoneNumberForDisplay($speaker['phone']), ENT_QUOTES, 'UTF-8'); ?></a></td>
                    <td data-field="Email Address"><a href="mailto:<?php echo htmlspecialchars($speaker['email'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($speaker['email'], ENT_QUOTES, 'UTF-8'); ?></a></td>
                    <td data-field="Actions"><div class="action-buttons">
                        <a href="view_speaker.php?id=<?php echo (int) $speaker['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button view-button" aria-label="View Speaker" title="View" data-tooltip="View"><?php echo actionIconSvg('view'); ?></a>
                        <?php if ($can_manage_speakers): ?><a href="edit_speaker.php?id=<?php echo (int) $speaker['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button edit-button" aria-label="Edit Speaker" title="Edit" data-tooltip="Edit"><?php echo actionIconSvg('edit'); ?></a><?php endif; ?>
                        <?php if (canDeleteEntries($_SESSION['role'] ?? null)): ?>
                            <form method="post" action="bulk_delete.php" data-admin-unlock-required>
                                <?php echo csrfInput(); ?>
                                <input type="hidden" name="action" value="review">
                                <input type="hidden" name="entity" value="speaker">
                                <input type="hidden" name="selected_ids[]" value="<?php echo (int) $speaker['id']; ?>">
                                <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="action-button action-icon-button delete-button" aria-label="Delete Speaker" title="Delete" data-tooltip="Delete"><?php echo actionIconSvg('delete'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($speakers === []): ?><tr><td colspan="4" class="empty-state">No speakers match the current view.</td></tr><?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
    <?php renderPagination($total_speakers, $current_page, $page_size, $list_current_url, 'speakers', 'Speaker pages'); ?>
</main>
<?php include 'templates/footer.php'; ?>
</body>
</html>

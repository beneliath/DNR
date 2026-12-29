<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/bulk_delete_helpers.php';
require_once __DIR__ . '/record_workspace_helpers.php';
require_once __DIR__ . '/engagement_view_helpers.php';
$conn = applicationDatabaseConnection();
include 'engagement_search_helpers.php';
include 'two_factor_helpers.php';
require_once __DIR__ . '/engagement_lifecycle_helpers.php';
startSecureSession();
requireLogin();

// Get user role from session
$user_role = $_SESSION['role'] ?? '';
$can_cancel_engagements = in_array($user_role, ['admin', 'editor'], true);
$allowed_page_sizes = [20, 50, 100];

$list_status = \Dnr\Http\RequestInput::string(
    $_POST,
    'list_status',
    \Dnr\Http\RequestInput::string($_GET, 'status')
) === 'archived'
    ? 'archived'
    : 'active';
$show_archived = $list_status === 'archived';

// Handle cancellation, archive, restore, and deletion through authenticated POST requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $engagement_id = filter_input(INPUT_POST, 'engagement_id', FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? '';
    $action_succeeded = false;
    $action_message = '';
    $action_error = '';

    if ($action === 'cancel' && !$can_cancel_engagements) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if ($action === 'cancel' && ($_POST['cancel_confirmation'] ?? null) !== 'CANCEL') {
        http_response_code(400);
        exit('Type CANCEL exactly to confirm cancellation.');
    }

    if (in_array($action, ['archive', 'restore'], true) && !canArchiveEntries($user_role)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if ($action === 'delete' && !canDeleteEntries($user_role)) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if ($action === 'delete') {
        requireRecentAdminElevation('engagements.php?' . http_build_query(['status' => $list_status]));
    }

    if ($engagement_id && $action === 'cancel') {
        try {
            $archived_task_count = cancelEngagementAndArchiveTasks(
                $conn, $engagement_id, (int) $_SESSION['user_id'],
                \Dnr\Http\RequestInput::string($_POST, 'expected_version'),
                \Dnr\Http\RequestInput::string($_POST, 'cancellation_reason')
            );
            $action_succeeded = true;
            $action_message = 'Engagement canceled. ' . $archived_task_count . ' associated task'
                . ($archived_task_count === 1 ? ' was' : 's were') . ' archived.';
        } catch (InvalidArgumentException $error) {
            $action_error = $error->getMessage();
        } catch (Throwable $error) {
            applicationLog('error', 'Engagement cancellation failed', ['engagement_id' => $engagement_id, 'exception' => get_class($error)]);
        }
    } elseif ($engagement_id && $action === 'archive') {
        $action_succeeded = archiveEntity($conn, 'engagement', $engagement_id);
        $action_message = 'Event archived.';
    } elseif ($engagement_id && $action === 'restore') {
        $action_succeeded = restoreEntity($conn, 'engagement', $engagement_id);
        $action_message = 'Event restored.';
    } elseif ($engagement_id && $action === 'delete') {
        $action_succeeded = permanentlyDeleteEntity($conn, 'engagement', $engagement_id);
        $action_message = 'Event permanently deleted.';
    } else {
        http_response_code(400);
        exit('Invalid event action.');
    }

    if ($action_succeeded) {
        $_SESSION['engagement_action_message'] = $action_message;
    } else {
        $_SESSION['engagement_action_error'] = $action_error ?: 'Unable to update the event. Please try again.';
    }

    header('Location: ' . safeRecordReturnUrl($_POST['return_to'] ?? null, 'engagements.php?' . http_build_query(['status' => $list_status])));
    exit();
}

$action_message = $_SESSION['engagement_action_message'] ?? '';
$action_error = $_SESSION['engagement_action_error'] ?? '';
unset($_SESSION['engagement_action_message'], $_SESSION['engagement_action_error']);
generateCsrfToken();
releaseApplicationSessionLock();

// Retrieve engagements with organization name. Every value is allowlisted
// before it is used in SQL or reflected into a link.
$selected_sort = listSortSelection($_GET, [
    'date' => ['date_sort', 'asc'],
    'status' => ['status_sort', 'asc'],
    'lifecycle' => ['lifecycle_sort', 'asc'],
    'org' => ['org_sort', 'asc'],
    'title' => ['title_sort', 'asc'],
], 'date');
$sort_column = $selected_sort['column'];
$date_sort = $sort_column === 'date' ? $selected_sort['direction'] : 'asc';
$status_sort = $sort_column === 'status' ? $selected_sort['direction'] : 'asc';
$lifecycle_sort = $sort_column === 'lifecycle' ? $selected_sort['direction'] : 'asc';
$org_sort = $sort_column === 'org' ? $selected_sort['direction'] : 'asc';
$title_sort = $sort_column === 'title' ? $selected_sort['direction'] : 'asc';
$lifecycle_filter = engagementLifecycleFilter($_GET['lifecycle'] ?? null);

// Determine sort order based on column
if ($sort_column === 'date') {
    $sort_order = $date_sort;
} elseif ($sort_column === 'status') {
    $sort_order = $status_sort;
} elseif ($sort_column === 'lifecycle') {
    $sort_order = $lifecycle_sort;
} elseif ($sort_column === 'org') {
    $sort_order = $org_sort;
} elseif ($sort_column === 'title') {
    $sort_order = $title_sort;
} else {
    $sort_order = 'asc';
}

// Build the ORDER BY clause safely
if ($sort_column === 'date') {
    $order_by = 'e.event_start_date';
} elseif ($sort_column === 'status') {
    $order_by = 'e.confirmation_status';
} elseif ($sort_column === 'lifecycle') {
    $order_by = 'e.lifecycle_status';
} elseif ($sort_column === 'org') {
    $order_by = 'o.organization_name';
} elseif ($sort_column === 'title') {
    $order_by = "COALESCE(NULLIF(e.event_title, ''), o.organization_name)";
} else {
    $order_by = 'e.event_start_date';
}
$order_direction = ($sort_order === 'asc' ? 'ASC' : 'DESC');

$search = \Dnr\Http\RequestInput::string($_GET, 'q', '', 256);
$search_plan = buildEngagementSearchPlan($search);
$search = $search_plan['search'];
$has_search_terms = $search_plan['sql'] !== '';
if (!$has_search_terms) {
    $search = '';
}
$page_size = paginationUserPageSizePreference('engagements', (int) $_SESSION['user_id'], $_GET['per_page'] ?? null, 20, $allowed_page_sizes);
$date_from = \Dnr\Http\RequestInput::string($_GET, 'date_from');
$date_to = \Dnr\Http\RequestInput::string($_GET, 'date_to');
$date_error = '';
if (($date_from !== '' && !validIsoDate($date_from))
    || ($date_to !== '' && !validIsoDate($date_to))) {
    $date_error = 'Enter valid From and Through dates.';
} elseif ($date_from !== '' && $date_to !== '' && $date_to < $date_from) {
    $date_error = 'The Through date cannot precede the From date.';
}
$date_filter_active = $date_error === '' && ($date_from !== '' || $date_to !== '');
$cursor = decodePaginationCursor(
    \Dnr\Http\RequestInput::string($_GET, 'cursor'),
    ['value', 'id']
);
$list_url = static function (array $overrides = []) use (
    $list_status,
    $sort_column,
    $date_sort,
    $status_sort,
    $lifecycle_sort,
    $org_sort,
    $title_sort,
    $lifecycle_filter,
    $search,
    $page_size,
    $date_from,
    $date_to
) {
    return '?' . http_build_query(array_merge([
        'status' => $list_status,
        'sort_by' => $sort_column,
        'date_sort' => $date_sort,
        'status_sort' => $status_sort,
        'lifecycle_sort' => $lifecycle_sort,
        'org_sort' => $org_sort,
        'title_sort' => $title_sort,
        'lifecycle' => $lifecycle_filter,
        'q' => $search,
        'per_page' => $page_size,
        'date_from' => $date_from,
        'date_to' => $date_to,
    ], $overrides));
};

$summary = [
    'active' => 0,
    'postponed' => 0,
    'canceled' => 0,
    'completed' => 0,
    'archived' => 0,
];
$summary_result = $conn->query(
    "SELECT
        SUM(is_deleted = 0 AND lifecycle_status = 'active') AS active_count,
        SUM(is_deleted = 0 AND lifecycle_status = 'postponed') AS postponed_count,
        SUM(is_deleted = 0 AND lifecycle_status = 'canceled') AS canceled_count,
        SUM(is_deleted = 0 AND lifecycle_status = 'completed') AS completed_count,
        SUM(is_deleted = 1) AS archived_count
     FROM engagements"
);
if ($summary_result) {
    $summary_row = $summary_result->fetch_assoc();
    $summary = [
        'active' => (int) ($summary_row['active_count'] ?? 0),
        'postponed' => (int) ($summary_row['postponed_count'] ?? 0),
        'canceled' => (int) ($summary_row['canceled_count'] ?? 0),
        'completed' => (int) ($summary_row['completed_count'] ?? 0),
        'archived' => (int) ($summary_row['archived_count'] ?? 0),
    ];
}

// Prepare and execute the query
$archive_value = $show_archived ? 1 : 0;
$where = '1=1';
$query_values = [];
$bind_types = '';
if ($lifecycle_filter !== 'all') {
    $where .= ' AND e.lifecycle_status = ?';
    $query_values[] = $lifecycle_filter;
    $bind_types .= 's';
}
if ($has_search_terms) {
    $where .= ' AND (' . $search_plan['sql'] . ')';
    $query_values = array_merge($query_values, $search_plan['patterns']);
    $bind_types .= str_repeat('s', count($search_plan['patterns']));
}
if ($date_error !== '') {
    $where .= ' AND 1 = 0';
} else {
    if ($date_from !== '') {
        $where .= ' AND e.event_end_date >= ?';
        $query_values[] = $date_from;
        $bind_types .= 's';
    }
    if ($date_to !== '') {
        $where .= ' AND e.event_start_date <= ?';
        $query_values[] = $date_to;
        $bind_types .= 's';
    }
}
$listCounts = listStatusCounts($conn, "FROM engagements e LEFT JOIN organizations o ON e.organization_id=o.id WHERE $where", $query_values, ['active'=>'e.is_deleted=0','archived'=>'e.is_deleted=1']);
$where = "e.is_deleted = {$archive_value} AND " . $where;
$pagination_where = $where;
$pagination_types = $bind_types;
$pagination_values = $query_values;
if ($cursor !== null && ctype_digit((string) $cursor['id'])) {
    $comparison = $order_direction === 'ASC' ? '>' : '<';
    $where .= " AND ({$order_by} {$comparison} ?
        OR ({$order_by} = ? AND e.id {$comparison} ?))";
    $query_values[] = (string) $cursor['value'];
    $query_values[] = (string) $cursor['value'];
    $query_values[] = (int) $cursor['id'];
    $bind_types .= 'ssi';
} else {
    $cursor = null;
}
$query_limit = $page_size;
$pagination_from = "FROM engagements e LEFT JOIN organizations o ON e.organization_id = o.id WHERE {$pagination_where}";
$pagination = queryPagination($conn, $pagination_from, $pagination_types, $pagination_values, $page_size, $_GET['page'] ?? null, substr($where, strlen($pagination_where)), substr($bind_types, strlen($pagination_types)), array_slice($query_values, count($pagination_values)), $listCounts[$list_status]);
$current_page = $pagination['page'];
$page_offset = $pagination['offset'];
$where = $pagination_where;
$bind_types = $pagination_types;
$query_values = $pagination_values;

$query = "SELECT e.id, e.event_title, e.event_start_date, e.event_end_date,
                 e.event_type, e.event_type_other, e.confirmation_status,
                 e.lifecycle_status, e.updated_at,
                 o.organization_name,
                 financial_report.engagement_id IS NOT NULL AS financially_closed
          FROM engagements e
          LEFT JOIN organizations o ON e.organization_id = o.id
          LEFT JOIN engagement_financial_reports financial_report
              ON financial_report.engagement_id = e.id
          WHERE {$where}";
$query .= "
          ORDER BY {$order_by} {$order_direction}, e.id {$order_direction}
          LIMIT ? OFFSET ?";

$query_stmt = $conn->prepare($query);
if (!$query_stmt) {
    applicationLog('error', 'Unable to prepare the engagement list', ['error' => $conn->error]);
    http_response_code(503);
    exit('Engagements are temporarily unavailable.');
}
$query_values[] = $query_limit;
$query_values[] = $page_offset;
$bind_types .= 'ii';
$bind_params = [$bind_types];
foreach ($query_values as &$query_value) $bind_params[] = &$query_value;
unset($query_value);
$query_stmt->bind_param(...$bind_params);
if (!$query_stmt->execute()) {
    applicationLog('error', 'Unable to run the engagement list', ['error' => $query_stmt->error]);
    http_response_code(500);
    exit('Unable to retrieve engagements.');
}
$engagement_rows = $query_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$format_date_range = static fn($start, $end) => engagementViewDateRange($start, $end);
$list_current_url = paginationUrl('engagements.php' . $list_url(), $current_page, $page_size);
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle('Engagements'), array (
  'styles' =>
  array (
    0 => 'assets/css/style.min.css',
    1 => 'assets/css/modern.min.css',
    2 => 'assets/css/pages/engagements.min.css',
    3 => 'assets/css/pages/engagement_lifecycle.min.css',
  ),
  'scripts' => ['assets/js/engagement-date-reminder.min.js', 'assets/js/engagement-cancel.min.js'],
)); ?>
<body class="engagements-body">
<?php include 'templates/header.php'; ?>
<main class="container engagements-page">
    <div class="page-heading engagements-heading">
        <div>
            <h1 data-width-label="Archived Engagements"><span><?php echo $show_archived ? 'Archived Engagements' : 'Engagements'; ?></span></h1>
            <p class="page-intro">Manage event lifecycle, confirmation, schedules, and speaking commitments.</p>
        </div>
        <?php if ($user_role === 'admin' || $user_role === 'editor'): ?>
            <a href="index.php" class="button-add"<?php if ($show_archived): ?> data-visibility-placeholder aria-hidden="true" tabindex="-1"<?php endif; ?>>+ New Engagement</a>
        <?php endif; ?>
    </div>

    <?php if ($action_message !== ''): ?>
        <p class="success"><?php echo htmlspecialchars($action_message, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <?php if ($action_error !== ''): ?>
        <p class="error"><?php echo htmlspecialchars($action_error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <section class="dashboard-heading" aria-label="Engagement Summary">
        <?php include __DIR__ . '/templates/landscape.php'; ?>
        <div class="summary-grid">
            <a href="<?php echo htmlspecialchars($list_url(['lifecycle' => 'active', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>"
               class="summary-card<?php echo $lifecycle_filter === 'active' ? ' is-selected' : ''; ?>"
               <?php echo $lifecycle_filter === 'active' ? 'aria-current="true"' : ''; ?>>
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4"/></svg></span>
                <span><small>Scheduled</small><strong><?php echo $summary['active']; ?></strong></span>
            </a>
            <a href="<?php echo htmlspecialchars($list_url(['lifecycle' => 'postponed', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>"
               class="summary-card<?php echo $lifecycle_filter === 'postponed' ? ' is-selected' : ''; ?>"
               <?php echo $lifecycle_filter === 'postponed' ? 'aria-current="true"' : ''; ?>>
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                <span><small>Postponed</small><strong><?php echo $summary['postponed']; ?></strong></span>
            </a>
            <a href="<?php echo htmlspecialchars($list_url(['lifecycle' => 'canceled', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>"
               class="summary-card<?php echo $lifecycle_filter === 'canceled' ? ' is-selected' : ''; ?>"
               <?php echo $lifecycle_filter === 'canceled' ? 'aria-current="true"' : ''; ?>>
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9 9l6 6m0-6-6 6"/></svg></span>
                <span><small>Canceled</small><strong><?php echo $summary['canceled']; ?></strong></span>
            </a>
            <a href="<?php echo htmlspecialchars($list_url(['lifecycle' => 'completed', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>"
               class="summary-card<?php echo $lifecycle_filter === 'completed' ? ' is-selected' : ''; ?>"
               <?php echo $lifecycle_filter === 'completed' ? 'aria-current="true"' : ''; ?>>
                <span class="summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg></span>
                <span><small>Completed</small><strong><?php echo $summary['completed']; ?></strong></span>
            </a>
        </div>
    </section>

    <div class="list-controls engagement-controls directory-list-controls">
        <form method="get" action="engagements.php" class="list-search-form unified-list-filter" role="search">
            <input type="hidden" name="status" value="<?php echo htmlspecialchars($list_status, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="sort_by" value="<?php echo htmlspecialchars($sort_column, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="date_sort" value="<?php echo htmlspecialchars($date_sort, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="status_sort" value="<?php echo htmlspecialchars($status_sort, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="lifecycle_sort" value="<?php echo htmlspecialchars($lifecycle_sort, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="org_sort" value="<?php echo htmlspecialchars($org_sort, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="title_sort" value="<?php echo htmlspecialchars($title_sort, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="lifecycle" value="<?php echo htmlspecialchars($lifecycle_filter, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="per_page" value="<?php echo $page_size; ?>">
            <div class="directory-filter-row">
                <?php renderListContextTabs([
                    'active' => ['Active', $list_url(['status' => 'active'])],
                    'archived' => ['Archived', $list_url(['status' => 'archived'])],
                ], $list_status, 'Engagement Status', $listCounts); ?>
                <div class="control-group engagement-filter-group" aria-label="Engagement Lifecycle Filter">
                    <span class="control-label">Lifecycle:</span>
                    <div class="engagement-filter-options">
                        <?php foreach (['all' => 'All'] + engagementLifecycleStatuses() as $lifecycle_value => $lifecycle_label): ?>
                            <a href="<?php echo htmlspecialchars($list_url(['lifecycle' => $lifecycle_value, 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>"
                               class="sort-button<?php echo $lifecycle_filter === $lifecycle_value ? ' active' : ''; ?>"
                               <?php echo $lifecycle_filter === $lifecycle_value ? 'aria-current="true"' : ''; ?>><?php echo htmlspecialchars($lifecycle_label, ENT_QUOTES, 'UTF-8'); ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="directory-search-control">
                    <label class="visually-hidden" for="engagement-search">Search Engagements</label>
                    <span class="search-icon" aria-hidden="true">⌕</span>
                    <input type="search" id="engagement-search" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search Engagements" title="Title, Organization, Contact, Chron Log Text, &quot;and&quot;/or User">
                    <?php if ($search !== ''): ?><a href="<?php echo htmlspecialchars($list_url(['q' => '', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>" class="clear-search">Clear</a><?php endif; ?>
                    <button type="submit" class="button-secondary" data-pending-reminder="list-search">Search</button>
                </div>
            </div>
            <div class="engagement-date-filter-row">
            <fieldset class="engagement-date-window<?php echo $date_filter_active ? ' has-active-date-filter' : ''; ?>" aria-label="Engagement Dates" data-engagement-date-window>
                <label for="engagement-date-from">From
                    <input type="text" data-date-picker="date" placeholder="YYYY-MM-DD" name="date_from" id="engagement-date-from" value="<?php echo htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8'); ?>">
                </label>
                <label for="engagement-date-to">Through
                    <input type="text" data-date-picker="date" placeholder="YYYY-MM-DD" name="date_to" id="engagement-date-to" value="<?php echo htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8'); ?>">
                </label>
                <button type="submit" data-pending-reminder="list-search" class="button-secondary" data-engagement-date-apply>Apply</button>
                <a data-button="tertiary" href="<?php echo htmlspecialchars($list_url(['date_from' => '', 'date_to' => '', 'cursor' => null]), ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary">Reset Dates</a>
            </fieldset>
            <a data-button="tertiary" href="engagements.php" class="button-secondary">Clear Filters</a>
            </div>
            <?php if ($date_error !== ''): ?><p class="error" role="alert"><?php echo htmlspecialchars($date_error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
        </form>
    </div>
    <?php if ($search !== ''): ?>
        <p class="result-context">Showing engagements matching “<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>”.</p>
    <?php endif; ?>
    <?php renderPagination($pagination['total'], $current_page, $page_size, $list_current_url, 'engagements', 'Engagement pages'); ?>
    <div class="record-table-pane engagement-table-pane">
    <?php renderBulkDeleteToolbar('engagement', $list_current_url, true); ?>
    <div class="data-table-scroll">
    <table class="engagement-table data-table mobile-record-table sortable-table">
        <thead>
            <tr>
                <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'title', $title_sort); ?>"><a class="table-sort-link" href="<?php echo htmlspecialchars($list_url(['sort_by' => 'title', 'title_sort' => $sort_column === 'title' && $title_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Event Title <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'title', $title_sort); ?></span></a></th>
                <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'org', $org_sort); ?>"><a class="table-sort-link" href="<?php echo htmlspecialchars($list_url(['sort_by' => 'org', 'org_sort' => $sort_column === 'org' && $org_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Organization <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'org', $org_sort); ?></span></a></th>
                <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'date', $date_sort); ?>"><a class="table-sort-link" href="<?php echo htmlspecialchars($list_url(['sort_by' => 'date', 'date_sort' => $sort_column === 'date' && $date_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Event Date(s) <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'date', $date_sort); ?></span></a></th>
                <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'lifecycle', $lifecycle_sort); ?>"><a class="table-sort-link" href="<?php echo htmlspecialchars($list_url(['sort_by' => 'lifecycle', 'lifecycle_sort' => $sort_column === 'lifecycle' && $lifecycle_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Lifecycle <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'lifecycle', $lifecycle_sort); ?></span></a></th>
                <th scope="col" aria-sort="<?php echo listSortState($sort_column === 'status', $status_sort); ?>"><a class="table-sort-link" href="<?php echo htmlspecialchars($list_url(['sort_by' => 'status', 'status_sort' => $sort_column === 'status' && $status_sort === 'asc' ? 'desc' : 'asc']), ENT_QUOTES, 'UTF-8'); ?>">Confirmation <span aria-hidden="true"><?php echo listSortArrow($sort_column === 'status', $status_sort); ?></span></a></th>
                <th scope="col">Closeout</th>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($engagement_rows === []): ?>
                <tr><td colspan="7" class="empty-state">No engagements match the current view.</td></tr>
            <?php endif; ?>
            <?php foreach ($engagement_rows as $row): ?>
                <tr>
                    <td data-field="Event Title" class="engagement-title"><span class="bulk-delete-record"><?php renderBulkDeleteCheckbox((int) $row['id'], $row['event_title'] ?: $row['organization_name']); ?><a class="record-link" href="view_engagement.php?id=<?php echo (int) $row['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>"><?php echo htmlspecialchars($row['event_title'] ?: $row['organization_name']); ?></a></span></td>
                    <td data-field="Organization" class="engagement-organization"><?php echo htmlspecialchars((string) $row['organization_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td data-field="Event Date(s)" class="engagement-dates"><?php echo htmlspecialchars($format_date_range($row['event_start_date'], $row['event_end_date'])); ?></td>
                    <td data-field="Lifecycle" class="engagement-lifecycle"><span class="lifecycle-badge lifecycle-<?php echo htmlspecialchars((string) $row['lifecycle_status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(engagementLifecycleLabel($row['lifecycle_status']), ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td data-field="Confirmation" class="engagement-status"><?php
                        $status = $row['confirmation_status'];
                        $status_class = 'status-' . str_replace('_', '-', $status);
                        $display_status = \Dnr\Domain\ReferenceData::label($status);
                        echo "<span class='{$status_class}'>" . htmlspecialchars($display_status) . "</span>";
                    ?></td>
                    <?php $is_financially_closed = !empty($row['financially_closed']); ?>
                    <?php $closeout_applicable = !in_array((string) $row['lifecycle_status'], ['postponed', 'canceled'], true); ?>
                    <td data-field="Closeout" class="engagement-closeout">
                        <span class="event-closeout-badge <?php echo $is_financially_closed ? 'is-closed' : ($closeout_applicable ? 'is-open' : 'is-not-applicable'); ?>"
                              aria-label="Financial Closeout: <?php echo $is_financially_closed ? 'Closed' : ($closeout_applicable ? 'Open' : 'Not Applicable'); ?>">
                            <?php echo $is_financially_closed ? 'Closed' : ($closeout_applicable ? 'Open' : 'N/A'); ?>
                        </span>
                    </td>
                    <td data-field="Actions">
                        <div class="action-buttons">
                            <a href="view_engagement.php?id=<?php echo $row['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button view-button" aria-label="View Event" title="View" data-tooltip="View"><?php echo actionIconSvg('view'); ?></a>
                            <?php if (!$show_archived && ($user_role === 'admin' || $user_role === 'editor')): ?>
                                <a href="edit_engagement.php?id=<?php echo $row['id']; ?>&amp;return_to=<?php echo urlencode($list_current_url); ?>" class="action-button action-icon-button edit-button" aria-label="Edit Event" title="Edit" data-tooltip="Edit"><?php echo actionIconSvg('edit'); ?></a>
                            <?php endif; ?>
                            <?php if ($can_cancel_engagements && !$show_archived && $row['lifecycle_status'] !== 'canceled' && !$is_financially_closed): ?>
                                <button type="button" class="action-button action-icon-button cancel-engagement-button"
                                        data-cancel-engagement="<?php echo (int) $row['id']; ?>"
                                        data-engagement-version="<?php echo htmlspecialchars($row['updated_at'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-engagement-label="<?php echo htmlspecialchars($row['event_title'] ?: $row['organization_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                        aria-label="Cancel Engagement" title="Cancel Engagement" data-tooltip="Cancel Engagement"><?php echo actionIconSvg('cancel'); ?></button>
                            <?php endif; ?>
                            <?php if (canArchiveEntries($user_role)): ?>
                                <?php if ($show_archived): ?>
                                    <form method="post" action="engagements.php">
                                        <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="engagement_id" value="<?php echo (int) $row['id']; ?>">
                                        <input type="hidden" name="list_status" value="archived">
                                        <input type="hidden" name="action" value="restore">
                                        <button type="submit" class="action-button action-icon-button restore-button" aria-label="Restore Event" title="Restore" data-tooltip="Restore"><?php echo actionIconSvg('restore'); ?></button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="engagements.php">
                                        <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="engagement_id" value="<?php echo (int) $row['id']; ?>">
                                        <input type="hidden" name="list_status" value="active">
                                        <input type="hidden" name="action" value="archive">
                                        <button type="submit" class="action-button action-icon-button archive-button" aria-label="Archive Event" title="Archive" data-tooltip="Archive"><?php echo actionIconSvg('archive'); ?></button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (canDeleteEntries($user_role)): ?>
                                <form method="post" action="engagements.php"
                                      data-delete-confirmation="Permanently delete this event, its presentations, and its Chron entries?"
                                      <?php if ($show_archived): ?>data-archive-button-label="Keep Archived"<?php else: ?>data-archive-action="archive"<?php endif; ?>>
                                    <?php echo csrfInput(); ?>
                                        <input type="hidden" name="return_to" value="<?php echo htmlspecialchars($list_current_url, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="engagement_id" value="<?php echo (int) $row['id']; ?>">
                                    <input type="hidden" name="list_status" value="<?php echo $list_status; ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <button type="submit" class="action-button action-icon-button delete-button" aria-label="Delete Event" title="Delete" data-tooltip="Delete"><?php echo actionIconSvg('delete'); ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    </div>
    <?php renderPagination($pagination['total'], $current_page, $page_size, $list_current_url, 'engagements', 'Engagement pages'); ?>
</main>
<?php if ($can_cancel_engagements): include __DIR__ . '/templates/engagement_cancel_dialog.php'; endif; ?>
<?php include 'templates/footer.php'; ?>
</body>
</html>
<?php if ($query_stmt) $query_stmt->close(); ?>

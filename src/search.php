<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/global_search_helpers.php';
startSecureSession();
requireLogin();
$conn = applicationDatabaseConnection();
header('Cache-Control: no-store');
$canManage = hasRole(['admin','editor']);
if (isset($_GET['records'])) {
    releaseApplicationSessionLock();
    header('Content-Type: application/json; charset=UTF-8');
    if (($_GET['user'] ?? null) !== currentAccountKey() . ':' . (int) $_SESSION['user_id']) {
        http_response_code(403);
        exit;
    }
    $refs = \Dnr\Http\RequestInput::string($_GET, 'records', '', 1200);
    echo json_encode(globalRecordShortcuts($conn, $refs, $canManage), JSON_THROW_ON_ERROR);
    exit;
}
$types = array_map(static fn(array $def): string => $def['label'], globalSearchDefinitions());
$audienceTypes = ['connections' => 'Connections', 'notes' => 'Connection Notes'];
if ($canManage) $audienceTypes['correspondence'] = 'MessageMonkey Correspondence';
$types += $audienceTypes;
$query = trim(\Dnr\Http\RequestInput::string($_GET, 'q', '', 100));
$type = \Dnr\Http\RequestInput::enum($_GET, 'type', array_keys($types), '');
$page = max(1, min(1000, (int) (filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1)));
$groups = [];
$error = '';
try {
    if (!isset($audienceTypes[$type])) {
        $groups = fetchGlobalSearchResults($conn, $query, $type, $page, $canManage);
    }
    if (mb_strlen($query) >= 2 && ($type === '' || isset($audienceTypes[$type]))) {
        require_once __DIR__ . '/audience_store.php';
        $store = new AudienceStore($conn, 1, (int) $_SESSION['user_id'], (string) $_SESSION['username']);
        $limit = $type === '' ? 5 : 20;
        $offset = $type === '' ? 0 : ($page - 1) * $limit;
        foreach (audienceSearchRecords($store, $query, $type, $canManage, $limit + 1, $offset) as $group) {
            $key = $group['key'];
            $groups[$key] = ['label' => $types[$key], 'more' => count($group['items']) > $limit,
                'rows' => array_slice($group['items'], 0, $limit)];
        }
    }
}
catch (Throwable $exception) {
    applicationLog('error', 'Global search failed', ['error' => $exception->getMessage()]);
    $error = 'Search is temporarily unavailable. Please try again.';
}
function searchH(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
$searchUrl = static fn(array $changes): string => 'search.php?' . http_build_query(array_merge(['q' => $query, 'type' => $type], $changes));
?>
<!DOCTYPE html><html lang="en">
<?php renderPageHead(applicationPageTitle('Search'), ['styles' => ['assets/css/style.min.css', 'assets/css/modern.min.css']]); ?>
<body><?php include 'templates/header.php'; ?>
<main class="container global-search-page">
    <div class="page-heading"><div><h1>Search All Records</h1><p class="page-intro">Search MOED and MessageMonkey together.</p></div></div>
    <form method="get" action="search.php" class="global-search-form" role="search">
        <label for="global-query">Search Records<input type="search" id="global-query" name="q" value="<?= searchH($query) ?>" placeholder="Name, email, subject, or task" minlength="2" maxlength="100" required></label>
        <label for="search-type">Record Type<select id="search-type" name="type"><option value="">All Records</option><?php foreach ($types as $key => $label): ?><option value="<?= searchH($key) ?>" <?= $type === $key ? 'selected' : '' ?>><?= searchH($label) ?></option><?php endforeach; ?></select></label>
        <button data-button="secondary" type="submit" class="button-add" data-pending-reminder="global-search">Search</button>
        <?php if ($query !== '' || $type !== ''): ?><a data-button="tertiary" href="search.php" class="button-secondary">Clear Filters</a><?php endif; ?>
    </form>
    <p class="field-help">MOED results exclude archived records. MessageMonkey labels archived connections.</p>
    <?php if ($error === '' && mb_strlen($query) < 2): ?><p>Enter at least two characters to find a record.</p><?php endif; ?>
    <?php include __DIR__ . '/templates/record_shortcuts.php'; ?>
    <?php if ($error !== ''): ?><p class="error" role="alert"><?= searchH($error) ?></p>
    <?php elseif (mb_strlen($query) >= 2): ?>
    <?php if ($type === '') $groups = array_filter($groups, static fn(array $group): bool => !empty($group['rows'])); ?>
    <?php if (!$groups): ?><p role="status">No records found for “<?= searchH($query) ?>”</p><?php else: ?>
    <p role="status">Results for “<?= searchH($query) ?>”<?= $type !== '' ? ' · Page ' . $page : '' ?></p>
    <div class="global-search-results">
    <?php foreach ($groups as $key => $group): ?>
        <section class="search-result-group" aria-labelledby="results-<?= searchH($key) ?>">
            <h2 id="results-<?= searchH($key) ?>"><?= searchH($group['label']) ?></h2>
            <?php if (!$group['rows']): ?><p class="field-help">No matches in this section</p><?php else: ?><ul>
            <?php foreach ($group['rows'] as $row):
                $url = $row['href'] ?? globalRecordUrl($group['route'], $row);
                $detail = $row['description'] ?? str_replace('_', ' ', $row['detail'] ?? ''); ?>
                <li><a href="<?= searchH($url) ?>"><?= searchH($row['title']) ?></a>
                    <?php if (!empty($row['archived'])): ?><strong>Archived Connection</strong><?php endif; ?>
                    <span><?= searchH($detail) ?></span></li>
            <?php endforeach; ?></ul><?php endif; ?>
            <?php if ($group['more'] && $type === ''): ?><a href="<?= searchH($searchUrl(['type' => $key, 'page' => 1])) ?>">More <?= searchH(strtolower($group['label'])) ?></a><?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($type !== ''): ?><nav class="search-pagination" aria-label="Search Result Pages">
        <?php if ($page > 1): ?><a class="button-secondary" href="<?= searchH($searchUrl(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
        <a href="<?= searchH($searchUrl(['type' => '', 'page' => 1])) ?>">All Record Types</a>
        <?php if (!empty($groups[$type]['more'])): ?><a class="button-secondary" href="<?= searchH($searchUrl(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
    </nav><?php endif; ?>
    <?php endif; ?>
</main><?php include 'templates/footer.php'; ?></body></html>

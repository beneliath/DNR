<?php

declare(strict_types=1);

use Dnr\Http\RequestInput;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/media_helpers.php';
require_once __DIR__ . '/two_factor_helpers.php';

startSecureSession();
requireLogin();
$canEdit = hasRole(['admin', 'editor']);
$canDelete = canDeleteEntries($_SESSION['role'] ?? null);
if (!$canEdit && !hasRole(['reviewer'])) { http_response_code(403); exit; }
$conn = applicationDatabaseConnection();
$id = RequestInput::positiveInt($_GET, 'id');
$action = RequestInput::string($_GET, 'action', $id ? 'view' : 'list');
$editing = in_array($action, ['new', 'edit'], true);
if (($editing || $_SERVER['REQUEST_METHOD'] === 'POST') && !$canEdit) { http_response_code(403); exit; }
if ((isset($_GET['id']) && !$id) || !in_array($action, $id ? ['view', 'edit'] : ['list', 'new'], true)) {
    http_response_code(400);
    exit('Invalid media post.');
}
$post = $id ? mediaPost($conn, $id) : null;
if ($id && !$post) { http_response_code(404); exit('Media post not found.'); }
$error = '';
$message = (string) ($_SESSION['media_message'] ?? '');
unset($_SESSION['media_message']);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) requireValidCsrfToken();
if ($isPost && $action === 'view') { http_response_code(405); exit; }
if ($action === 'list') {
    $pageSize = paginationUserPageSizePreference('media', (int) $_SESSION['user_id'], $_GET['per_page'] ?? null);
    $filters = mediaListFilters($_GET, $pageSize);
    $status = $filters['status'];
    $title = $status === 'archived' ? 'Archived Media' : 'Media';
    $listUrl = static fn(array $query = []): string => 'media.php?' . http_build_query($query + $filters);
    $page = RequestInput::positiveInt($_GET, 'page') ?? 1;
}
if ($isPost && $action === 'list') {
    $operation = RequestInput::string($_POST, 'operation');
    $postId = RequestInput::positiveInt($_POST, 'post_id');
    $version = RequestInput::positiveInt($_POST, 'version');
    if (!$postId || !$version || !in_array($operation, ['archive', 'restore', 'delete'], true)) {
        http_response_code(400);
        exit('Invalid media action.');
    }
    if ($operation === 'delete') {
        if (!$canDelete || $status !== 'archived') { http_response_code(403); exit('Forbidden.'); }
        requireRecentAdminElevation($listUrl(['page' => $page]));
        $changed = deleteArchivedMediaPost($conn, $postId, $version, (int) $_SESSION['user_id']);
    } else {
        $archive = $operation === 'archive';
        $conn->execute_query('UPDATE media_posts SET is_archived=?, version=version+1 WHERE id=? AND version=? AND is_archived=?',
            [(int) $archive, $postId, $version, (int) !$archive]);
        $changed = $conn->affected_rows === 1;
    }
    if ($changed) {
        $_SESSION['media_message'] = match ($operation) {
            'archive' => 'Post archived. Links and statistics are preserved.',
            'restore' => 'Post restored.',
            'delete' => 'Media post and its tracking data permanently deleted.',
        };
        header('Location: ' . $listUrl(['page' => $page]));
        exit;
    }
    http_response_code(409);
    $error = 'This post changed. Check the list before trying again.';
}
if ($isPost && $editing) {
    try {
        $savedId = saveMediaPost($conn, $_POST, $post);
        $_SESSION['media_message'] = $post ? 'Post updated. Existing links and QR codes are unchanged.' : 'Media post created. Your links and QR codes are ready.';
        header('Location: media.php?id=' . $savedId);
        exit;
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        applicationLog('error', 'Media post save failed', ['id' => $id, 'error' => $exception->getMessage()]);
        $error = 'Unable to save this post. Please try again.';
    }
}
generateCsrfToken();
releaseApplicationSessionLock();
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$speakers = fetchSpeakerOptions($conn);
$selectedSpeaker = RequestInput::positiveInt($_GET, 'speaker_id');
if ($editing) {
    $title = $post ? 'Edit Media Post' : 'New Media Post';
    $values = $post ?? ['speaker_id' => $selectedSpeaker ?? ($speakers ? defaultSpeakerId($speakers) : null)];
    if (!empty($values['published_at'])) $values['published_at'] = str_replace(' ', 'T', substr($values['published_at'], 0, 16));
    if ($error !== '') {
        foreach (['speaker_id', 'platform', 'title', 'post_url', 'published_at', 'version', 'is_archived'] as $key) {
            $values[$key] = RequestInput::string($_POST, $key);
        }
    }
} elseif ($post) {
    $title = $post['title'];
    $short_links = mediaPostLinks($conn, $id);
} else {
    $list = mediaPostList($conn, $filters, $page);
    $platforms = $conn->query('SELECT DISTINCT platform FROM media_posts ORDER BY platform')->fetch_all(MYSQLI_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<?php renderPageHead(applicationPageTitle($title), [
    'styles' => ['assets/css/style.min.css', 'assets/css/modern.min.css', 'assets/css/pages/media.min.css'],
]); ?>
<body>
<?php include __DIR__ . '/templates/header.php'; ?>
<main class="container media-page">
    <?php if ($editing || $post): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="media.php<?php echo !empty($post['is_archived']) ? '?status=archived' : ''; ?>">Media</a>
            <span aria-hidden="true">/</span>
            <?php if ($editing && $post): ?>
                <a href="media.php?id=<?php echo $id; ?>"><?php echo $h($post['title']); ?></a>
                <span aria-hidden="true">/</span>
            <?php endif; ?>
            <span aria-current="page"><?php echo $h($editing ? $title : $post['platform']); ?></span>
        </nav>
    <?php endif; ?>
    <?php if ($error): ?><p class="error" role="alert"><?= $h($error) ?></p><?php endif; ?>
    <?php if ($message): ?><p class="success" role="status"><?= $h($message) ?></p><?php endif; ?>
    <?php if ($editing): ?>
        <div class="page-heading"><div><h1><?= $title ?></h1>
            <p class="page-intro">Each post gets a unique link and QR code for every URL on the speaker’s profile, including custom links.</p>
        </div></div>
        <?php if (!$speakers): ?>
            <p><a href="edit_speaker.php">Add a speaker</a> with at least one URL to get started.</p>
        <?php else: ?>
        <form method="post" class="media-form">
            <?= csrfInput() ?>
            <?php if ($post): ?><input type="hidden" name="version" value="<?= $h($values['version']) ?>"><?php endif; ?>
            <div class="media-wide">
                <label for="media-title">Post Title</label>
                <input type="text" name="title" id="media-title" value="<?= $h($values['title'] ?? '') ?>" required maxlength="255" placeholder="Video, episode or post title">
            </div>
            <div>
                <label for="media-speaker">Speaker</label>
                <?php if ($post): ?>
                    <input type="text" id="media-speaker" readonly value="<?= $h($post['speaker_name']) ?>">
                    <p class="field-help">The speaker stays with the original links and visits.</p>
                <?php else: ?>
                    <select id="media-speaker" name="speaker_id" required>
                        <?php foreach ($speakers as $speaker): ?>
                            <option value="<?= (int) $speaker['id'] ?>" <?= (int) $values['speaker_id'] === (int) $speaker['id'] ? 'selected' : '' ?>><?= $h($speaker['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
            <div>
                <label for="media-platform">Platform</label>
                <input type="text" list="media-platforms" id="media-platform" name="platform" maxlength="80" value="<?= $h($values['platform'] ?? '') ?>" required placeholder="Choose or type a platform">
                <datalist id="media-platforms"><?php foreach (MEDIA_PLATFORMS as $platform): ?><option value="<?= $h($platform) ?>"></option><?php endforeach; ?></datalist>
            </div>
            <div>
                <label for="post-url">Post URL (Optional)</label>
                <input type="url" name="post_url" id="post-url" value="<?= $h($values['post_url'] ?? '') ?>" maxlength="2048" placeholder="https://">
                <p class="field-help">You can add the public post address after it goes live.</p>
            </div>
            <div>
                <label for="published-at">Publication Time (<?= $h(applicationTimezoneName()) ?>, Optional)</label>
                <input type="datetime-local" name="published_at" id="published-at" value="<?= $h($values['published_at'] ?? '') ?>">
                <p class="field-help">Sets the start of the Donate giving window. Visits count immediately.</p>
            </div>
            <?php if ($post): ?>
                <div class="media-wide">
                    <label><input type="checkbox" name="is_archived" value="1" <?= !empty($values['is_archived']) ? 'checked' : '' ?>> Archive Post</label>
                    <p class="field-help">Archived posts keep working links and remain in speaker statistics. Saving adds missing profile links and preserves existing destinations.</p>
                </div>
            <?php endif; ?>
            <div class="media-wide media-actions">
                <a data-button="tertiary" class="button-secondary" href="media.php<?= $id ? '?id=' . $id : '' ?>">Cancel</a>
                <button class="button-primary" type="submit" data-pending-reminder="media-save"><?= $post ? 'Save Post' : 'Create Post and Generate Links' ?></button>
            </div>
        </form>
        <?php endif; ?>
    <?php elseif ($post): ?>
        <div class="page-heading">
            <div>
                <h1><?= $h($title) ?></h1>
                <p class="page-intro"><?= $h($post['platform']) ?> · <a href="view_speaker.php?id=<?= (int) $post['speaker_id'] ?>"><?= $h($post['speaker_name']) ?></a>
                <?php if ($post['published_at']): ?> · <?= $h((new DateTimeImmutable($post['published_at'], applicationTimezone()))->format('M j, Y · g:i A T')) ?><?php endif; ?>
                <?= $post['is_archived'] ? ' · Archived' : '' ?>
                <?php if ($post['post_url']): ?> · <a href="<?= $h($post['post_url']) ?>" target="_blank" rel="noopener noreferrer">Open Post</a><?php endif; ?></p>
            </div>
            <div class="media-actions">
                <?php if ($canEdit): ?><a class="button-secondary" href="media.php?id=<?= $id ?>&amp;action=edit">Edit Post</a><?php endif; ?>
                <a class="button-primary" href="short_links.php?media_post_id=<?= $id ?>">View Statistics</a>
            </div>
        </div>
        <div class="media-summary">
            <strong><?= number_format(array_sum(array_column($short_links, 'tracked_visits'))) ?> tracked visits</strong>
            <span><?= count($short_links) ?> links · All time</span>
            <a href="short_links.php?speaker_id=<?= (int) $post['speaker_id'] ?>&amp;source=media">Speaker Statistics</a>
        </div>
        <h2>Links and QR Codes</h2>
        <p>Copy a link into the post or add its QR code to the video or image. Both count toward the same destination for this post.</p>
        <div class="presentation-generated-links">
            <?php require __DIR__ . '/templates/short_link_cards.php'; ?>
        </div>
        <?php if ($canEdit): ?>
        <p class="field-help">Use Statistics to change a destination or disable a link. To add newly listed speaker URLs, edit and save the post.</p>
        <?php endif; ?>
    <?php else: ?>
        <?php require __DIR__ . '/templates/media_list.php'; ?>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/templates/footer.php'; ?>
</body>
</html>

<div class="page-heading">
    <div><h1 data-width-label="Archived Media"><span><?= $h($title) ?></span></h1><p class="page-intro">Create speaker links for each post and see which resources people visit.</p></div>
    <?php if ($canEdit): ?><a class="button-add" href="media.php?action=new<?= $selectedSpeaker ? '&amp;speaker_id=' . $selectedSpeaker : '' ?>">+ New Media Post</a><?php endif; ?>
</div>
<?php renderListContextTabs([
    'active' => ['Active', $listUrl(['status' => 'active'])],
    'archived' => ['Archived', $listUrl(['status' => 'archived'])],
], $status, 'Media Status', $list['counts']); ?>
<form method="get" class="media-filters" role="search">
    <?php foreach (['status', 'sort_by', 'direction', 'per_page'] as $key): ?>
        <input type="hidden" name="<?= $key ?>" value="<?= $h($filters[$key]) ?>">
    <?php endforeach; ?>
    <div>
        <label for="media-search">Search Posts</label>
        <input type="search" id="media-search" name="q" value="<?= $h($filters['q']) ?>" maxlength="255" placeholder="Title, post URL or speaker">
    </div>
    <div><label for="media-speaker">Speaker</label>
        <select name="speaker_id" id="media-speaker">
            <option value="">All Speakers</option>
            <?php foreach ($speakers as $speaker): ?>
            <option value="<?= (int) $speaker['id'] ?>" <?= $selectedSpeaker === (int) $speaker['id'] ? 'selected' : '' ?>><?= $h($speaker['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div><label for="media-platform">Platform</label>
        <select name="platform" id="media-platform">
            <option value="">All Platforms</option>
            <?php foreach ($platforms as $platform): ?>
            <option <?= $filters['platform'] === $platform['platform'] ? 'selected' : '' ?>><?= $h($platform['platform']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="media-actions"><button data-button="secondary" data-pending-reminder="media_list-filter" type="submit" class="button-primary">Filter</button><a data-button="tertiary" class="button-secondary" href="media.php?status=<?= $status ?>">Clear</a></div>
</form>
<?php if (!$list['posts']): ?>
<section class="media-empty">
    <?php if ($filters['q'] !== '' || $selectedSpeaker || $filters['platform'] !== ''): ?>
        <h2>No Matching Posts</h2><p>Try another search or <a href="media.php?status=<?= $status ?>">clear the filters</a>.</p>
    <?php elseif ($status === 'archived'): ?>
        <h2>No Archived Posts</h2><p>Archived posts keep their links and statistics.</p>
    <?php else: ?>
        <h2>No Media Posts Yet</h2>
        <p>Use a separate post for each platform, even when you share the same video. Each post tracks visits independently.</p>
        <?php if ($canEdit): ?><p>Choose <strong>New Media Post</strong> to start with a speaker, a title and a platform. You can add the post URL later.</p><?php endif; ?>
    <?php endif; ?>
</section>
<?php else: ?>
<?php
$pagination = $list['pagination'];
$archiveAction = $status === 'archived' ? 'restore' : 'archive';
$archiveLabel = ucfirst($archiveAction) . ' Post';
renderPagination($pagination['total'], $pagination['page'], $pageSize, $listUrl(), 'posts', 'Media pages');
?>
<div class="record-table-pane">
<div class="data-table-scroll">
<table class="media-table engagement-table data-table mobile-record-table sortable-table">
    <caption class="visually-hidden"><?= $h($title) ?> posts with all-time link and visit counts</caption>
    <thead>
        <tr>
            <?php foreach (MEDIA_COLUMNS as $key => [$label, , $defaultDirection]):
                $selected = $filters['sort_by'] === $key;
                $direction = $filters['direction'];
                $next = $selected ? ($direction === 'asc' ? 'desc' : 'asc') : $defaultDirection;
            ?>
            <th scope="col" aria-sort="<?= listSortState($selected, $direction) ?>"<?= in_array($key, ['links', 'visits'], true) ? ' class="media-count"' : '' ?>>
                <a class="table-sort-link" href="<?= $h($listUrl(['sort_by' => $key, 'direction' => $next])) ?>"><?= $label ?> <span aria-hidden="true"><?= listSortArrow($selected, $direction) ?></span></a>
            </th>
            <?php endforeach; ?>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($list['posts'] as $item):
            $postId = (int) $item['id'];
            $published = $item['published_at'] ? new DateTimeImmutable($item['published_at'], applicationTimezone()) : null;
        ?>
        <tr>
            <td data-field="Post Title">
                <a class="record-link" href="media.php?id=<?= $postId ?>"><?= $h($item['title']) ?></a>
                <span class="media-meta">Post #<?= $postId ?><?php if ($item['post_url']): ?>
                    · <a target="_blank" rel="noopener noreferrer" href="<?= $h($item['post_url']) ?>">Open Post</a>
                <?php endif; ?></span>
            </td>
            <td data-field="Platform"><?= $h($item['platform']) ?></td>
            <td data-field="Speaker"><?= $h($item['speaker_name']) ?></td>
            <td data-field="Published">
                <?php if ($published): ?>
                    <time datetime="<?= $h($published->format(DATE_ATOM)) ?>"><?= $h($published->format('M j, Y')) ?><span class="media-meta"><?= $h($published->format('g:i A T')) ?></span></time>
                <?php else: ?><span class="media-meta">Not set</span><?php endif; ?>
            </td>
            <td data-field="Links" class="media-count"><?= number_format((int) $item['link_count']) ?></td>
            <td data-field="Visits" class="media-count"><strong><?= number_format((int) $item['visits']) ?></strong></td>
            <td data-field="Actions">
                <div class="action-buttons">
                    <a class="action-button action-icon-button complete-button" href="short_links.php?media_post_id=<?= $postId ?>" aria-label="Statistics for <?= $h($item['title']) ?>" title="Statistics" data-tooltip="Statistics"><?= actionIconSvg('results') ?></a>
                    <a class="action-button action-icon-button view-button" href="media.php?id=<?= $postId ?>" aria-label="Links and QR Codes for <?= $h($item['title']) ?>" title="Links and QR Codes" data-tooltip="Links and QR Codes"><?= actionIconSvg('view') ?></a>
                    <?php if ($canEdit): ?>
                    <a class="action-button action-icon-button edit-button" href="media.php?id=<?= $postId ?>&amp;action=edit" aria-label="Edit <?= $h($item['title']) ?>" title="Edit Post" data-tooltip="Edit Post"><?= actionIconSvg('edit') ?></a>
                    <form method="post" action="<?= $h($listUrl(['page' => $pagination['page']])) ?>">
                        <?= csrfInput() ?>
                        <input type="hidden" name="post_id" value="<?= $postId ?>">
                        <input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
                        <button type="submit" name="operation" value="<?= $archiveAction ?>" class="action-button action-icon-button <?= $archiveAction ?>-button" aria-label="<?= $archiveLabel ?> <?= $h($item['title']) ?>" title="<?= $archiveLabel ?>" data-tooltip="<?= $archiveLabel ?>"><?= actionIconSvg($archiveAction) ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if ($canDelete && $status === 'archived'): ?>
                    <form method="post" action="<?= $h($listUrl(['page' => $pagination['page']])) ?>"
                          data-delete-confirmation="Permanently delete “<?= $h($item['title']) ?>” from MOED? Shared links and QR codes will stop working and visit history will be erased. The original post on <?= $h($item['platform']) ?> will remain."
                          data-archive-button-label="Keep Archived">
                        <?= csrfInput() ?>
                        <input type="hidden" name="post_id" value="<?= $postId ?>">
                        <input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
                        <input type="hidden" name="operation" value="delete">
                        <button type="submit" data-admin-unlock-required class="action-button action-icon-button delete-button" aria-label="Delete <?= $h($item['title']) ?>" title="Delete Post" data-tooltip="Delete Post"><?= actionIconSvg('delete') ?></button>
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
<?php renderPagination($pagination['total'], $pagination['page'], $pageSize, $listUrl(), 'posts', 'Media pages'); ?>
<?php endif; ?>

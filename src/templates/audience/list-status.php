<?php
// Keep the current search, sort and page size when switching lists. Start on page one.
if ($isCollectionView) {
    $statusLabel = $view === 'preferences' ? 'Preference Center Views' : 'Form Views';
    $statusCounts = $collectionStatusCounts;
    $currentStatus = $trash ? 'archived' : 'active';
} else {
    $statusLabel = $view === 'segments' ? 'Segment Status' : ucfirst($view) . ' Status';
    $statusCounts = $definitionStatusCounts;
    $currentStatus = $definitionStatus;
    $statusKeys = $view === 'segments' ? ['list_search','segment_size','segment_order'] : ['list_search','list_size','tag_sort'];
    $statusQuery = array_intersect_key($_GET, array_flip($statusKeys));
}
?>
<nav class="<?= $isCollectionView ? 'audience-lifecycle-tabs' : 'audience-tabs audience-definition-tabs' ?>" aria-label="<?= $h($statusLabel) ?>">
    <?php foreach (['active' => 'Active', 'archived' => $isCollectionView && !$titleStatus ? 'Archive' : 'Archived'] as $status => $statusText):
        $statusParams = $isCollectionView
            ? array_replace($listQuery, ['trash' => $status === 'archived' ? '1' : '0', 'page' => 1])
            : ['view' => $view, 'definition_status' => $status] + $statusQuery;
    ?>
    <a href="<?= $h($url($statusParams)) ?>"<?= $currentStatus === $status ? ' aria-current="page"' : '' ?>><?= $statusText ?> <?= listCountBadge($statusCounts[$status]) ?></a>
    <?php endforeach; ?>
</nav>

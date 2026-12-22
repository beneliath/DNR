<?php
// Prepare the visible list and its two title counts together. Segments use segments-data.php.
$definitionStatus = ($_GET['definition_status'] ?? '') === 'archived' ? 'archived' : 'active';
$listSearch = audienceText($_GET, 'list_search');
$definitionStatusCounts = ['active' => 0, 'archived' => 0];
$items = [];
foreach ($view === 'tags' ? $tags : $groups as $definition) {
    if ($view === 'tags' && $listSearch !== '' && mb_stripos($definition['name'], $listSearch) === false) continue;
    $itemStatus = empty($definition['archived_at']) ? 'active' : 'archived';
    ++$definitionStatusCounts[$itemStatus];
    if ($itemStatus === $definitionStatus) $items[] = $definition;
}

<dialog id="audience-search" class="audience-search-dialog" aria-label="Search MessageMonkey">
    <div class="audience-search-header">
        <div class="audience-search-top">
            <form role="search" data-workspace-search>
                <label for="workspace-search-input" class="sr-only">Search MessageMonkey</label>
                <input type="search" id="workspace-search-input" name="q" placeholder="Search MessageMonkey and MOED" maxlength="200" autocomplete="off" autofocus>
                <button type="submit" class="primary" aria-label="Search"><?php audienceNavIcon('search'); ?></button>
            </form>
            <button type="button" class="audience-search-close" data-close-dialog aria-label="Close Search">×</button>
        </div>
        <p class="audience-search-filter-label">Filter by · <a href="search.php">Favorites and Recently Viewed</a></p>
        <div class="audience-search-filters" role="group" aria-label="Filter Search Results">
            <?php foreach(audienceSearchCategories($canManage) as $key=>$label): ?><button data-button="toggle" type="button" data-search-category="<?= $key ?>" aria-pressed="false"><?= $label ?></button><?php endforeach; ?>
        </div>
    </div>
    <p class="sr-only" data-workspace-search-status role="status" aria-live="polite"></p>
    <div class="audience-search-results" data-workspace-search-results></div>
</dialog>

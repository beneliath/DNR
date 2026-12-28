<details class="record-shortcuts" data-record-user="<?= htmlspecialchars(currentAccountKey() . ':' . (int) $_SESSION['user_id']) ?>"<?= ($query ?? null) === '' ? ' open' : '' ?>>
    <summary>Favorites and Recently Viewed</summary>
    <p class="field-help" role="status">Saved in this browser for your account</p>
    <div class="global-search-results">
        <section class="search-result-group">
            <h2>Favorites</h2><ul data-record-list="favorites"></ul>
        </section>
        <section class="search-result-group">
            <h2>Recently Viewed</h2><ul data-record-list="recent"></ul>
            <button type="button" class="button-secondary" data-clear-recent hidden>Clear Recent Records</button>
        </section>
    </div>
</details>
<?php renderScript('assets/js/record-shortcuts.min.js'); ?>

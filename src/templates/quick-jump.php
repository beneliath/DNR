<button class="quick-jump" type="button" data-jump-open aria-label="Quick Jump" aria-haspopup="dialog" hidden
    data-tooltip="Find a page by name and open it from the keyboard."
    <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'editor'], true)): ?>data-can-manage-audience<?php endif; ?>>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9H6a3 3 0 1 1 3-3v12a3 3 0 1 1-3-3h12a3 3 0 1 1-3 3V6a3 3 0 1 1 3 3Z"/></svg>
    <span>Quick Jump</span> <kbd>Ctrl K</kbd>
</button>

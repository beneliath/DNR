<div data-bulk-tag>
    <div class="bulk-tag-heading">
        <label for="<?= $tagPickerId ?>">Tag</label>
        <button data-button="secondary" type="button" data-switch-tag hidden aria-controls="<?= $tagPickerId ?> <?= $tagPickerId ?>-new">
            <span aria-hidden="true">+</span><span>New Tag</span>
        </button>
    </div>
    <select name="tag_id" id="<?= $tagPickerId ?>" required>
        <option value="">Choose a Tag</option>
        <?php foreach($tags as $tag): ?>
            <option value="<?= (int)$tag['id'] ?>"<?= !empty($tag['archived_at'])?' data-archived':'' ?>><?= $h($tag['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <input name="new_tag_name" id="<?= $tagPickerId ?>-new" type="text" maxlength="100" pattern=".*\S.*"
        placeholder="Enter a tag name" autocomplete="off" aria-describedby="<?= $tagPickerId ?>-help" disabled hidden>
    <p class="audience-help" id="<?= $tagPickerId ?>-help" data-new-tag-help aria-live="polite" hidden></p>
</div>

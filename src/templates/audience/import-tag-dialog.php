<dialog id="import-create-tag" aria-labelledby="import-create-tag-heading">
    <form method="post" data-import-create-tag-form>
        <div class="dialog-heading"><h2 id="import-create-tag-heading">Create Tag</h2><button type="button" data-import-create-tag-cancel aria-label="Close">×</button></div>
        <label for="import-new-tag-name">Tag Name</label>
        <input id="import-new-tag-name" name="name" maxlength="100" autocomplete="off" required autofocus>
        <p class="audience-help">The tag will be selected for this import. You can create more tags afterward.</p>
        <p class="audience-notice error" data-import-create-tag-error role="alert" hidden></p>
        <div class="form-actions"><button data-button="tertiary" type="button" data-import-create-tag-cancel>Cancel</button><button type="submit" class="primary">Create Tag</button></div>
    </form>
</dialog>

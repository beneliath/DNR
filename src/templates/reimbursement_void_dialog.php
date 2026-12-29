<dialog id="reimbursement-void-dialog" class="reimbursement-void-dialog" aria-labelledby="reimbursement-void-title"<?= $error !== '' && ($_POST['action'] ?? '') === 'void' ? ' data-open-on-load' : '' ?>>
<form method="post">
    <?= csrfInput() ?><input type="hidden" name="action" value="void">
    <h2 id="reimbursement-void-title">Void Reimbursement Request?</h2>
    <p>The original request and package will remain in history. Its expenses will become available for correction and inclusion in a future request.</p>
    <p>Everyone on the original email distribution, including the request owner, will be notified. The reason below will be included in every notice.</p>
    <label for="reimbursement-void-reason">Reason for Voiding</label>
    <textarea id="reimbursement-void-reason" name="reason" rows="4" maxlength="1000" required><?= reimbursementRequestH(($_POST['action'] ?? '') === 'void' && is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '') ?></textarea>
    <label class="reimbursement-void-confirm"><input type="checkbox" name="confirm_void" value="1" required> I Confirm This Request Should Be Voided and Its Expenses Made Available for a Future Request</label>
    <div class="reimbursement-actions"><button data-button="tertiary" type="button" class="button-secondary" data-reimbursement-void-close>Cancel</button><button type="submit" class="delete-button">VOID REQUEST</button></div>
</form>
</dialog>

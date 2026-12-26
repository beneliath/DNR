<?php
$emails = $g['thankYouEmails'];
$readerUrl = $url(['view'=>'analytics','section'=>'giving','api'=>'thank_you_email','range'=>'custom',
    'start'=>$givingParams['start'],'end'=>$givingParams['end']]);
?>
<div class="audience-table-scroll">
    <table class="data-table audience-table giving-emails" data-mm-paginated-table aria-label="Thank You Emails">
        <thead><tr><th scope="col">Recipient</th><th scope="col">Subject</th><th scope="col" aria-sort="descending">Sent</th></tr></thead>
        <tbody>
        <?php foreach ($emails['rows'] as $letter): ?>
            <tr data-thank-you-email="<?= (int)$letter['id'] ?>">
                <td><button type="button" aria-haspopup="dialog" aria-controls="giving-email-reader"><?= $h($letter['recipient']) ?></button></td>
                <td><?= $h(emailSubjectPreview($letter['subject'])) ?></td>
                <td><?= $h(audienceProfileDate($letter['occurred_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$emails['total']): ?>
            <tr><td colspan="3" class="audience-empty">No thank-you emails were sent during this period.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?php audiencePagination($emails + ['page_key'=>'thank_you_page','size_key'=>'thank_you_size','label'=>'Thank You Email Pages',
    'params'=>$givingParams,'url'=>$url,'anchor'=>'giving-donor-list']); ?>
<dialog id="giving-email-reader" class="audience-wide-dialog" aria-labelledby="giving-email-subject" data-email-url="<?= $h($readerUrl) ?>">
    <form method="dialog" class="dialog-heading">
        <h2 id="giving-email-subject">Thank You Email</h2>
        <button type="submit" aria-label="Close" autofocus>×</button>
    </form>
    <p role="status"></p>
    <article hidden>
        <dl>
            <dt>From</dt><dd data-email-field="sender"></dd>
            <dt>To</dt><dd data-email-field="recipient"></dd>
            <dt>Sent</dt><dd data-email-field="sent"></dd>
        </dl>
        <div class="preserve-lines" data-email-field="body_text"></div>
    </article>
</dialog>

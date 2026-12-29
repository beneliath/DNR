<section class="cleaned-address-review" id="cleaned-address-review" aria-labelledby="cleaned-review-heading">
    <div class="cleaned-review-heading">
        <h2 id="cleaned-review-heading">Review Cleaned Address</h2>
        <span class="audience-status cleaned">Excluded from sends</span>
    </div>
    <p><?= $h($contact['email']) ?> had a successful delivery in the <?= AudienceStore::CLEANED_REVIEW_DAYS ?> days before a hard bounce.</p>
    <dl>
        <div>
            <dt>Last Successful Delivery</dt>
            <dd><?= $h($cleanedReview['delivered_title']) ?><small><?= $h(audienceProfileDate($cleanedReview['delivered_at'])) ?></small></dd>
        </div>
        <div>
            <dt>Hard Bounce<?= !empty($cleanedReview['smtp_status'])?' · '.$h($cleanedReview['smtp_status']):'' ?></dt>
            <dd><?= $h($cleanedReview['bounced_title']) ?><small><?= $h(audienceProfileDate($cleanedReview['bounced_at'])) ?></small></dd>
        </div>
    </dl>
    <?php if(!empty($cleanedReview['diagnostic'])): ?>
        <details><summary>Mail Server Response</summary><p class="preserve-lines"><?= $h($cleanedReview['diagnostic']) ?></p></details>
    <?php endif; ?>
    <p>Keep the address cleaned unless you have verified it directly with the recipient and confirmed permission to email them.</p>
    <div class="cleaned-review-actions">
        <form method="post">
            <?= $csrf ?>
            <?php audienceInputs($baseForm+['action'=>'keep_address_cleaned','id'=>$id,'version'=>$contact['version'],'cleaning_id'=>$cleanedReview['cleaning_id']]); ?>
            <button class="primary" type="submit">Keep Cleaned</button>
        </form>
        <button data-button="secondary" type="button" data-open-dialog="edit-marketing">Review Subscription</button>
    </div>
</section>

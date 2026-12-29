<?php
$preview=$donorLinks['preview']??null;
$profileLink=static function(int $id, array $person) use ($h,$url): void {
    $name=trim($person['first_name'].' '.$person['last_name']) ?: 'Connection #'.$id;
    ?><a href="<?= $h($url(['view'=>'contact','id'=>$id])) ?>" target="_blank" rel="noopener"
        aria-description="Connection profile #<?= $id ?>, opens in a new tab"><?= $h($name) ?> <span aria-hidden="true">↗</span></a><?php
};
$date=static fn(?string $at): string => $at ? audienceProfileDate($at) : 'None';
$evidenceText=static function(array $e): string {
    $reasons=[];
    foreach (['name'=>'Name','address'=>'Mailing address','phone'=>'Phone'] as $key=>$label) {
        if (in_array($key,$e['fields'],true)) $reasons[]=$label;
    }
    if ($e['matches']) $reasons[]=number_format($e['matches']).($e['matches']===1?' historical gift':' historical gifts').' with identical timestamps and net amounts';
    return $reasons ? implode(' · ',$reasons) : 'The original evidence has changed.';
};
?>
<div class="analytics-workspace giving-review donor-links">
<section class="analytics-card">
    <header>
        <h2><?= $preview ? ($preview['linked']?'Review Approved Link':'Compare Connections') : 'Thank-You Matching' ?></h2>
        <a class="audience-button" href="<?= $h($url($preview || !$donorLinks ? $linkParams : $back)) ?>"><?= $preview || !$donorLinks ? 'Back to Review' : 'Back to Giving Dashboard' ?></a>
    </header>
    <p>A link lets a sent thank-you on either connection cover all earlier gifts on both, including future gifts followed by a new thank-you. Each email still counts once.</p>
    <p class="audience-help">Review includes all dates. Gifts, correspondence, Subsplash records and subscription settings stay separate. No email is sent.</p>
<?php if ($preview):
    $remove=$preview['linked'];
    $page=donorLinkPage($preview['changes'],$_GET,'affected');
    $changed=$page['total'];
    $action=$remove?'revoke_donor_link':'approve_donor_link';
?>
    <div class="donor-link-comparison">
    <?php foreach ($preview['people'] as $personId=>$p):
        $profile=['view'=>'contact','id'=>$personId]; ?>
        <section>
            <h3><?php $profileLink($personId,$p); ?></h3>
            <p><?= $h($p['email']??'No Email Address') ?></p>
            <p class="audience-help">#<?= $personId ?> · <?= $h(audienceStatusLabel($p['email_status'])) ?><?= $p['is_archived']?' · Archived':'' ?></p>
            <dl>
                <dt>Created</dt><dd><?= $h($date($p['created_at'])) ?></dd>
                <dt>Subsplash Profiles</dt><dd><?= (int)$p['profiles'] ?></dd>
                <dt>Posted Gifts</dt><dd><?= number_format((int)$p['gifts']) ?> · <?= givingUsd((int)$p['net']) ?> net</dd>
                <dt>Thank-Yous Sent</dt><dd><?= number_format((int)$p['letters']) ?></dd>
                <dt>Last Thank-You</dt><dd><?= $h($date($p['sent_at'])) ?></dd>
            </dl>
            <div class="audience-actions">
                <a href="<?= $h($url($profile+['tab'=>'giving'])) ?>" target="_blank" rel="noopener">Giving ↗</a>
                <a href="<?= $h($url($profile+['tab'=>'correspondence'])) ?>" target="_blank" rel="noopener">Correspondence ↗</a>
            </div>
        </section>
    <?php endforeach; ?>
    </div>
    <h3>Matching Evidence</h3>
    <p><?= $h($evidenceText($preview['evidence'])) ?></p>
    <?php if (!$remove): ?>
        <p class="audience-help">Verify that both records represent the same donor. Households can share contact details. Separate Subsplash profiles can belong to different people.</p>
    <?php endif; ?>
</section>
<section class="analytics-card" id="donor-affected">
    <h2><?= number_format($changed) ?> <?= $changed===1?'gift':'gifts' ?> would <?= $remove?'need a thank-you again':'be marked thanked' ?></h2>
    <?php if ($changed): ?>
    <div class="donor-link-gifts" tabindex="0" role="region" aria-label="Affected Gifts">
        <table class="data-table audience-table" data-mm-paginated-table>
            <thead><tr><th>Gift Date and Time</th><th>Connection</th><th>Net</th><th>Change</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($preview['changes'],$page['offset'],$page['size']) as $gift): ?>
                <tr>
                    <td><?= $h($date($gift['donated_at'])) ?></td>
                    <td><?php $profileLink((int)$gift['contact_id'],$preview['people'][$gift['contact_id']]); ?> #<?= (int)$gift['contact_id'] ?></td>
                    <td><?= givingUsd((int)$gift['cents']) ?></td>
                    <td><?= $remove?'Thanked → Needs thank-you':'Needs thank-you → Thanked' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php audiencePagination($page+['url'=>$url,'params'=>$linkParams+['left'=>$left,'right'=>$right],'label'=>'Affected Gifts Pages']); ?>
    <?php else: ?>
    <p>No current gift would change. <?= $remove?'Future thank-yous would apply separately.':'Future thank-yous could cover gifts on either connection.' ?></p>
    <?php endif; ?>
    <form method="post" class="donor-link-decision" action="<?= $h($url($linkParams+['left'=>$left,'right'=>$right])) ?>">
        <?= $csrf ?>
        <?php audienceInputs(['action'=>$action,'preview'=>$preview['stamp']]); ?>
        <label>Reason for <?= $remove?'removal':'approval' ?>
            <input type="text" name="reason" maxlength="250" required autocomplete="off" placeholder="Briefly explain your decision without entering personal details">
        </label>
        <label class="donor-link-confirm"><input type="checkbox" name="confirmed" value="1" required>
            <?= $remove?'I understand that each profile will use only its own thank-yous':'I verified that both connections represent the same donor' ?>
        </label>
        <div class="audience-actions">
            <a data-button="tertiary" href="<?= $h($url($linkParams)) ?>">Cancel</a>
            <button type="submit" class="<?= $remove?'danger':'primary' ?>"><?= $remove?'Remove Donor Link':'Approve Donor Link' ?></button>
        </div>
    </form>
<?php elseif ($donorLinks): ?>
</section>
<?php foreach (['suggested'=>'Possible Duplicates','linked'=>'Approved Donor Links'] as $key=>$title):
    $page=donorLinkPage($donorLinks[$key],$_GET,$key); ?>
<section class="analytics-card" id="<?= $page['anchor'] ?>">
    <h2><?= $title ?> · <?= number_format($page['total']) ?></h2>
    <?php if ($key==='suggested'): ?>
        <p class="audience-help">Suggestions need supporting evidence beyond a shared name. Nothing is linked automatically. Each connection can have one approved link.</p>
    <?php endif; ?>
    <?php if (!$donorLinks[$key]): ?><p class="analytics-empty"><?= $key==='linked'?'No approved links.':'No qualifying pairs found.' ?></p><?php endif; ?>
    <?php foreach (array_slice($donorLinks[$key],$page['offset'],$page['size']) as $pair): ?>
        <div class="donor-link-row">
            <?php foreach ([$pair[0],$pair[1]] as $personId):
                $p=$donorLinks['people'][$personId]; ?>
                <div><strong><?php $profileLink($personId,$p); ?></strong>
                    <span><?= $h($p['email']??'No Email Address') ?></span>
                    <span class="audience-help">#<?= $personId ?> · <?= (int)$p['gifts'] ?> gifts · <?= (int)$p['letters'] ?> thank-yous<?= $p['is_archived']?' · Archived':'' ?></span>
                </div>
            <?php endforeach; ?>
            <a class="audience-button" href="<?= $h($url($linkParams+['left'=>$pair[0],'right'=>$pair[1]])) ?>"><?= $key==='linked'?'Review Link':'Compare' ?></a>
            <?php if (isset($pair[2])): ?><span class="audience-help"><?= $h($evidenceText($pair[2])) ?></span><?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($page['total']) audiencePagination($page+['url'=>$url,'params'=>$linkParams,'label'=>$title.' Pages']); ?>
</section>
<?php endforeach; ?>
<section class="analytics-card" id="donor-decision">
    <h2>Recent Decisions</h2>
    <?php if (!$donorLinks['log']): ?><p class="analytics-empty">No decisions recorded.</p><?php endif; ?>
    <?php $page=donorLinkPage($donorLinks['log'],$_GET,'decision');
    foreach (array_slice($donorLinks['log'],$page['offset'],$page['size']) as $entry):
        $detail=audienceJson($entry['details_json']); ?>
        <div class="donor-link-log">
            <strong><?= $entry['event_type']==='donor_link_approved'?'Approved':'Removed' ?> ·
                <?php $profileLink((int)$entry['contact_id'],$entry); ?> #<?= (int)$entry['contact_id'] ?> and
                <?php $profileLink((int)$detail['peer_id'],['first_name'=>$entry['peer_first'],'last_name'=>$entry['peer_last']]); ?> #<?= (int)$detail['peer_id'] ?></strong>
            <span class="audience-help"><?= $h($entry['actor_label']) ?> · <?= $h($date($entry['created_at'])) ?> · <?= (int)$detail['changed_gifts'] ?> gifts changed</span>
            <span><?= $h($detail['reason']) ?></span>
        </div>
    <?php endforeach; ?>
    <?php if ($page['total']) audiencePagination($page+['url'=>$url,'params'=>$linkParams,'label'=>'Recent Decisions Pages']); ?>
<?php endif; ?>
</section>
</div>

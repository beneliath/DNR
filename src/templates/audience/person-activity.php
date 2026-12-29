<?php
$activityTypes=[];
foreach($catalog as $key=>$definition){
    if(str_starts_with($key,'event:')) $activityTypes[substr($key,6)]=$definition['label'];
}
$activityTypes+=[
    'note_updated'=>'Note Updated', 'note_deleted'=>'Note Deleted',
    'donation_added'=>'Donation Added', 'donation_updated'=>'Donation Updated', 'donation_deleted'=>'Donation Deleted',
    'gift_recurring'=>'Recurring Gift Started', 'gift_canceled'=>'Recurring Gift Canceled',
    'flow_started'=>'Flow Started', 'flow_completed'=>'Flow Completed', 'flow_exited'=>'Flow Exited',
    'status'=>'Email Status Changed', 'preferences'=>'Preferences Updated',
    'cleaned_review'=>'Cleaned Address Reviewed',
    'signup-permission'=>'Signup Permission', 'subscription-confirmed'=>'Subscription Confirmed',
    'collection-confirmation'=>'Collection Confirmation', 'collection-converted'=>'Collection Converted',
    'survey-response'=>'Survey Response', 'survey-response-tag'=>'Survey Response Tag', 'survey-answer-tag'=>'Survey Answer Tag',
    'email_accepted'=>'Email Accepted', 'email_delivered'=>'Email Delivered', 'email_open'=>'Email Opened',
    'email_click'=>'Email Clicked', 'email_hard-bounce'=>'Hard Bounce', 'email_soft-bounce'=>'Soft Bounce',
    'email_complaint'=>'Complaint', 'email_delay'=>'Email Delayed', 'email_rejected'=>'Email Rejected',
];
if($canManage) $activityTypes+=[
    'thank_you_sent'=>'Thank You Email Sent',
    'inbox_inbound'=>'Inbox Received', 'inbox_outbound'=>'Inbox Outbound',
    'inbox_comment'=>'Inbox Comment', 'inbox_forward'=>'Email Forwards',
];
foreach($profileActivity['types']??[] as $type){
    $activityTypes[$type]??=ucwords(str_replace(['_','-'],' ',$type));
}
natcasesort($activityTypes);
if($eventFilter && !array_diff(array_keys($activityTypes),$eventFilter)) $eventFilter=[];
$filterSummary=match(count($eventFilter)){
    0=>'All Activity',
    1=>$activityTypes[$eventFilter[0]]??'1 selected',
    default=>count($eventFilter).' selected',
};
$rangeOptions=[30=>'Last 30 Days',90=>'Last 90 Days'];
foreach($activityYears as $year) $rangeOptions['year:'.$year]=(string)$year;
$rangeOptions[0]='All Time';
$selectedRange=$activityYear?'year:'.$activityYear:$days;
// Older bookmarked ranges can be outside the standard choices.
if(!isset($rangeOptions[$selectedRange])) $rangeOptions[$selectedRange]=$activityYear?(string)$activityYear:"Last $days Days";
?>
<div class="profile-activity">
    <form method="get" class="section-title activity-filters">
        <?php audienceInputs($baseForm+['view'=>'contact','id'=>$id]); ?>
        <div class="activity-heading">
            <h2>Activity</h2>
            <span><?= number_format($eventTotal) ?> <?= $eventTotal===1?'event':'events' ?></span>
        </div>
        <div class="activity-order" role="radiogroup" aria-label="Activity Order">
            <label><input type="radio" class="sr-only" id="activity-asc" name="activity_direction" value="asc"<?= $activityDirection==='asc'?' checked':'' ?> data-auto-submit>Chronological</label>
            <label class="activity-order-switch" for="<?= $activityDirection==='asc'?'activity-desc':'activity-asc' ?>" aria-hidden="true"></label>
            <label><input type="radio" class="sr-only" id="activity-desc" name="activity_direction" value="desc"<?= $activityDirection==='desc'?' checked':'' ?> data-auto-submit>Reverse Chronological</label>
        </div>
        <div class="activity-pickers">
            <div class="activity-picker">
                <label for="activity-trigger">Filtered By</label>
                <button type="button" id="activity-trigger" class="audience-filter-trigger" popovertarget="activity-types" aria-haspopup="dialog" aria-expanded="false">
                    <span><?= $h($filterSummary) ?></span><?php audienceNavIcon('chevron'); ?>
                </button>
                <div id="activity-types" class="audience-filter-panel" popover="auto" role="dialog" aria-label="Filter Activity" data-filter-panel>
                    <label class="filter-search"><?php audienceNavIcon('search'); ?><input type="search" autocomplete="off" placeholder="Search activity" aria-label="Search Activity Types" data-filter-search></label>
                    <div class="filter-choice-scroll">
                        <?php foreach($activityTypes as $key=>$label): ?>
                            <label class="filter-option" data-filter-choice>
                                <input type="checkbox" name="activity_type[]" value="<?= $h($key) ?>"<?= !$eventFilter||in_array((string)$key,$eventFilter,true)?' checked':'' ?>>
                                <?= $h($label) ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="filter-empty" data-filter-empty hidden>No matching activity types</p>
                    </div>
                    <div class="activity-filter-actions">
                        <button type="button" class="text-button" data-activity-select-all>Select All</button>
                        <button data-button="tertiary" type="button" class="text-button" data-activity-clear-all>Clear All</button>
                        <button data-button="secondary" type="submit" class="primary" data-pending-reminder="person-activity-apply">Apply</button>
                    </div>
                </div>
            </div>
            <div class="activity-picker">
                <label for="activity-range-trigger">Range</label>
                <button type="button" id="activity-range-trigger" class="audience-filter-trigger" popovertarget="activity-range" aria-haspopup="dialog" aria-expanded="false">
                    <span><?= $h($rangeOptions[$selectedRange]) ?></span><?php audienceNavIcon('chevron'); ?>
                </button>
                <div id="activity-range" class="audience-filter-panel" popover="auto" role="dialog" aria-label="Activity Range" data-filter-panel>
                    <div class="filter-choice-scroll" role="radiogroup" aria-label="Range">
                        <?php foreach($rangeOptions as $value=>$label): ?>
                            <label class="filter-option">
                                <input type="radio" name="activity_range" value="<?= $h($value) ?>"<?= $selectedRange===$value?' checked':'' ?> data-auto-submit>
                                <?= $h($label) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </form>
    <div class="audience-timeline" data-direction="<?= $h($activityDirection) ?>">
        <?php foreach($events as $event):
            $detail=audienceJson($event['details_json']);
            $eventTitle=ucfirst(str_replace(['contact','_','-'],['person',' ',' '],$event['event_type']));
            $activityIcon=match($event['event_type']){
                'email_delivered'=>'mail-check',
                'email_accepted','inbox_outbound','inbox_forward'=>'send',
                'email_open','inbox_inbound','subscription_changed'=>'mail',
                'email_click'=>'external',
                'email_hard-bounce','email_soft-bounce','email_complaint'=>'alert',
                'tags_changed'=>'tag',
                'groups_changed'=>'audience',
                'note_added','inbox_comment'=>'text',
                'contact_added'=>'plus-circle',
                'contact_updated'=>'rename',
                'imported'=>'import',
                'donation_added','donation_updated','donation_deleted'=>'dollar',
                'thank_you_sent'=>'heart',
                default=>'list',
            };
            $activityUrl=null;
            $activitySubtitle=$event['actor_label']?:'Account user';
            if($event['event_type']==='cleaned_review'){
                $eventTitle=($detail['outcome']??'')==='resubscribed'?'Address verified and resubscribed':'Reviewed and kept cleaned';
            }elseif($event['event_type']==='donation_added'){
                $donationId=(int)($detail['donation_id']??0);
                $giftAmount=(float)$detail['amount'];
                $eventTitle.=': $'.number_format($giftAmount,$giftAmount===floor($giftAmount)?0:2).' USD';
                $activityUrl=$url(['view'=>'contact','id'=>$id,'tab'=>'giving','donation'=>$donationId?:null]);
            }elseif($canManage && $event['event_type']==='thank_you_sent'){
                $activityUrl=$url(['view'=>'contact','id'=>$id,'tab'=>'correspondence','letter'=>(int)$detail['letter_id']]);
                $eventTitle='Thank-you email sent';
                $activitySubtitle=emailSubjectPreview($detail['subject'] ?: '(No subject)');
            }
            $forwardGroups=[];
            if($canManage && $event['event_type']==='inbox_forward'){
                foreach($detail['recipients'] as $recipient){
                    $label=match($recipient['state']){
                        'accepted'=>'Forwarded To', 'queued','processing'=>'Queued For', 'failed'=>'Failed to Forward To',
                        'uncertain'=>'Acceptance Unconfirmed For', 'cancelled'=>'Forward Cancelled For', default=>'Development Copy For'
                    };
                    $forwardGroups[$label][]=$recipient['email'];
                }
                $eventTitle=count($forwardGroups)===1 && isset($forwardGroups['Forwarded To'])?'Email Forwarded':'Email Forward';
            }
        ?>
            <article>
                <svg class="activity-across" aria-hidden="true" viewBox="0 0 20 12"><path d="M7 2L3 6 7 10M20 6H3"/></svg>
                <svg class="activity-turn" aria-hidden="true">
                    <path d="M-4 24V16Q-4 12 0 12"/>
                    <line x1="0" y1="12" x2="100%" y2="12"/>
                    <path d="M0.5 6.5L4 3 7.5 6.5M0 12Q4 12 4 8V3"/>
                </svg>
                <time><?= $h(formatUserTimestamp($event['created_at'],'M j, Y · g:i A')) ?></time>
                <div class="activity-entry">
                    <span class="activity-symbol" data-icon="<?= $activityIcon ?>" aria-hidden="true"><?php if($activityIcon==='dollar') echo '$'; else audienceNavIcon($activityIcon); ?></span>
                    <div>
                        <h3><?php if($activityUrl): ?>
                            <a class="activity-link" href="<?= $h($activityUrl) ?>" aria-label="<?= $h($eventTitle.' — '.($event['event_type']==='donation_added'?'View Giving':$activitySubtitle)) ?>"><?= $h($eventTitle) ?></a>
                        <?php else: ?><?= $h($eventTitle) ?><?php endif; ?></h3>
                        <p class="audience-help"><?= $h($activitySubtitle) ?></p>
                    </div>
                </div>
                <?php if(!empty($detail['campaign_id'])): ?><p><a href="<?= $h($url(['view'=>'campaign-delivery','id'=>$detail['campaign_id']])) ?>"><?= $h($detail['campaign']) ?></a><?= !empty($detail['bot'])?' · Known bot activity':'' ?></p><?php endif; ?>
                <?php if($canManage&&!empty($detail['thread_id'])): ?><p><a href="<?= $h($url(['view'=>'inbox','thread'=>$detail['thread_id']])) ?>"><?= $h(emailSubjectPreview((string)$detail['subject'])) ?></a></p><?php endif; ?>
                <?php foreach($forwardGroups as $label=>$addresses): sort($addresses,SORT_STRING); ?><p><strong><?= $h($label) ?>:</strong> <?= $h(implode(', ',$addresses)) ?></p><?php endforeach; ?>
                <?php if(!empty($detail['consent_note'])): ?><p><strong>Permission:</strong> <?= $h($detail['consent_note']) ?></p><?php endif; ?>
                <?php if(isset($detail['from'],$detail['to'])): ?><p><?= $h($detail['from']) ?> → <?= $h($detail['to']) ?></p><?php endif; ?>
                <?php if(isset($event['hard_bounce_number'])): ?><p class="audience-help">Hard bounce <?= (int)$event['hard_bounce_number'] ?> in this streak</p><?php endif; ?>
                <?php include __DIR__.'/person-bounce-reason.php'; ?>
                <?php if(is_array($detail['interaction_location']??null)): $observed=$detail['interaction_location']; ?>
                    <?php include __DIR__.'/person-interaction-location.php'; ?>
                    <?php if($observed&&in_array($event['event_type'],['email_open','email_click'],true)): ?><p class="audience-help">Tracked email activity may reflect a mail service or scanner's location.</p><?php endif; ?>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if(!$events): ?>
            <div class="audience-empty"><h3>No Activity in This Period</h3><p>Change the filters to see more history.</p></div>
        <?php endif; ?>
    </div>
</div>

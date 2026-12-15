<?php
declare(strict_types=1);

require_once __DIR__.'/audience_giving.php';

const AUDIENCE_GIVING_TRIGGERS = [
    'gift_received'=>'Donation Received',
    'gift_first'=>'First Donation Received',
    'gift_large'=>'Donation Above an Amount',
    'gift_milestone'=>'Lifetime Giving Milestone Reached',
    'gift_fund'=>'Donation to a Fund',
    'gift_resumed'=>'Giving Resumes After a Gap',
    'gift_lapsed'=>'Days Since Last Donation',
    'gift_anniversary'=>'First Gift Anniversary',
    'gift_recurring'=>'Recurring Giving Starts',
    'gift_canceled'=>'Recurring Giving Canceled',
];

function audienceGivingTriggerError(AudienceStore $store, array $trigger): ?string
{
    $type=$trigger['type'];
    $value=$trigger['value'] ?? '';
    if (in_array($type,['gift_large','gift_milestone'],true)) {
        try { audienceDonationAmount($value); }
        catch (InvalidArgumentException $e) { return $e->getMessage(); }
    }
    if (in_array($type,['gift_resumed','gift_lapsed'],true)
        && (!ctype_digit($value) || (int)$value<1 || (int)$value>3650)) return 'Choose a gap of 1 to 3,650 days.';
    if ($type==='gift_fund' && !$store->one('SELECT remote_id FROM marketing_giving_funds WHERE audience_id=? AND published=1 AND remote_id=?',[$store->audienceId,$value])) {
        return 'Choose a published Subsplash fund or sub-fund.';
    }
    return null;
}

/** Identify the actual gift, even when several triggers match or a snapshot is republished. */
function audienceFlowGivingKey(AudienceStore $store,array $triggers,array $event,array $cutoff,int $now): ?string
{
    if ($event['source']!=='contact' || $event['id']<=$cutoff['contact']) return null;
    $details=$event['details'];
    $person=$event['contact'];
    if (in_array($event['type'],['gift_recurring','gift_canceled'],true)) {
        if (!in_array($event['type'],array_column($triggers,'type'),true) || ($details['at']??'')<=$cutoff['at']) return null;
        $status=$event['type']==='gift_recurring'?'active':'canceled';
        $remote=$details['schedule']??'';
        if (!$store->one('SELECT 1 FROM marketing_giving_schedules WHERE audience_id=? AND contact_id=? AND remote_id=? AND published=1 AND fresh=1 AND status=?',
            [$store->audienceId,$person,$remote,$status])) return null;
        return $event['type'].':'.$remote;
    }
    if ($event['type']!=='donation_added') return null;
    $gift=$store->one("SELECT d.id,d.subsplash_id,d.designations,d.donated_at,d.amount*100 cents
        FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
        WHERE c.audience_id=? AND d.contact_id=? AND d.id=? AND d.source IN ('Subsplash','Manual Entry')
        AND d.version=1 AND d.donated_at>? AND d.donated_at<=?",
        [$store->audienceId,$person,(int)($details['donation_id']??0),$cutoff['at'],gmdate('Y-m-d H:i:s',$now).'.999999']);
    if (!$gift) return null;
    $prior=$store->one('SELECT COALESCE(SUM(amount),0)*100 cents,MAX(donated_at) last_at
        FROM marketing_donations WHERE contact_id=? AND (donated_at<? OR (donated_at=? AND id<?))',
        [$person,$gift['donated_at'],$gift['donated_at'],$gift['id']]);
    $amount=(int)$gift['cents'];
    $before=(int)$prior['cents'];
    foreach ($triggers as $trigger) {
        $type=$trigger['type'];
        $value=$trigger['value']??'';
        if ($type==='gift_large'||$type==='gift_milestone') $threshold=(int)str_replace('.','',audienceDonationAmount($value));
        $match=match($type) {
            'gift_received'=>true,
            'gift_first'=>$prior['last_at']===null,
            'gift_large'=>$amount>$threshold,
            'gift_milestone'=>$before<$threshold && $before+$amount>=$threshold,
            'gift_fund'=>(audienceJson($gift['designations']??'{}')[$value]??0)>0,
            'gift_resumed'=>$prior['last_at']!==null && strtotime($gift['donated_at'].' UTC')-strtotime($prior['last_at'].' UTC')>=(int)$value*86400,
            default=>false,
        };
        if ($match) return 'gift:'.($gift['subsplash_id']??$gift['id']);
    }
    return null;
}

/** Only a future anniversary or lapse boundary can enter. Never catch up a historical import. */
function audienceGivingFlowDay(array $person,array $trigger,DateTimeZone $zone,string $activated,int $after,int $through): ?string
{
    if (!$person['gift_at']) return null;
    $gift=(new DateTimeImmutable($person['gift_at'],new DateTimeZone('UTC')))->setTimezone($zone);
    $anniversary=$trigger['type']==='gift_anniversary';
    $date=$anniversary ? $gift->format('Y-m-d') : $gift->modify('+'.(int)$trigger['value'].' days')->format('Y-m-d');
    $day=audienceFlowDueDate($date,['type'=>$anniversary?'anniversary':'date','time'=>$trigger['time'],'offset'=>0],$zone,$after,$through);
    if (!$day || ($anniversary && $day<=$date)) return null;
    $due=(new DateTimeImmutable($day.' '.$trigger['time'],$zone))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    return $due>max($activated,$person['gift_recorded']) ? $day : null;
}

/** This runs inside the locked step transaction. The revision, not client input, identifies the creator. */
function audienceFlowCreateTask(AudienceStore $store,array $d,array $node,int $person,int $now): int
{
    require_once __DIR__.'/follow_up_task_helpers.php';
    $creator=(int)($d['task_creator']??0);
    // Hold the eligibility check through task creation. The worker only reads users.
    $owners=$store->all("SELECT id,role FROM users WHERE id IN (?,?) AND account_status='active' ORDER BY id FOR SHARE",
        [$creator,$node['assignee']]);
    $roles=array_column($owners,'role','id');
    if (!canManageFollowUpTasks($roles[$creator]??null)) throw new RuntimeException('The activating user can no longer create tasks.');
    if (!canManageFollowUpTasks($roles[$node['assignee']]??null)) throw new RuntimeException('Select an active editor or administrator as the task owner.');
    $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($d['settings']['timezone']));
    $task=normalizeFollowUpTaskInput($store->db,[
        'title'=>$node['label'],'assigned_to'=>$node['assignee'],'due_date'=>$local->modify('+'.$node['due_days'].' days')->format('Y-m-d'),
        'details'=>trim($node['value']."\n\nMessageMonkey connection #".$person."\n".rtrim(currentAccountPublicUrl(),'/').'/audience.php?view=contact&id='.$person),
    ]);
    return insertFollowUpTask($store->db,$task,$creator);
}

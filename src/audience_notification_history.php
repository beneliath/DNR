<?php
declare(strict_types=1);

function audienceNotificationHistoryAvailable(AudienceStore $store):bool
{
    static $available=[];
    $id=spl_object_id($store->db);
    return $available[$id]??=(int)$store->one("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('marketing_notification_history','marketing_notification_history_state')")['n']===2;
}

/** Serialize capture and clearing for this user's audience, including first use. */
function audienceLockNotificationHistory(AudienceStore $store):array
{
    // Acquire an exclusive lock immediately. INSERT IGNORE lets concurrent polls
    // hold shared duplicate-key locks that deadlock when FOR UPDATE upgrades them.
    $store->write('INSERT INTO marketing_notification_history_state(audience_id,user_id) VALUES (?,?) ON DUPLICATE KEY UPDATE user_id=user_id',[$store->audienceId,$store->actorId]);
    return $store->one('SELECT * FROM marketing_notification_history_state WHERE audience_id=? AND user_id=? FOR UPDATE',[$store->audienceId,$store->actorId]);
}

/** Called with the history state locked so old polls cannot recreate cleared entries. */
function audienceStoreNotificationHistory(AudienceStore $store,array $items,?string $cutoff):array
{
    $items=array_values(array_filter($items,static fn(array $item):bool=>$cutoff===null||$item['occurred_at']>=$cutoff));
    foreach(array_chunk($items,250) as $batch){
        $values=[];
        foreach($batch as $item)array_push($values,$store->audienceId,$store->actorId,$item['key'],$item['occurred_at'],$item['label'],$item['description'],$item['href']);
        $store->write('INSERT IGNORE INTO marketing_notification_history(audience_id,user_id,notification_key,occurred_at,label,description,target_url) VALUES '
            .implode(',',array_fill(0,count($batch),'(?,?,?,?,?,?,?)')),$values);
    }
    return $items;
}

function audienceCaptureNotificationHistory(AudienceStore $store,array $items):array
{
    if(!$items||!audienceNotificationHistoryAvailable($store))return $items;
    return $store->transaction(function()use($store,$items):array{
        $state=audienceLockNotificationHistory($store);
        return audienceStoreNotificationHistory($store,$items,$state['cleared_before']);
    });
}

/** Import retained source records in bounded batches, including read Inbox alerts. */
function audienceBackfillNotificationHistory(AudienceStore $store):void
{
    $store->transaction(function()use($store):void{
        $state=audienceLockNotificationHistory($store);
        $settings=audienceJson($store->one('SELECT settings_json FROM marketing_audiences WHERE id=?',[$store->audienceId])['settings_json']);
        $preferences=$settings['subscriber_notifications']??[];
        $sources=[
            'job'=>["SELECT j.id,j.job_type,j.name,j.state,j.errors,j.updated_at FROM marketing_jobs j WHERE j.audience_id=? AND j.actor_user_id=? AND j.id>?
                AND j.updated_at>=? AND j.state IN ('queued','processing','complete','failed') AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.params_json,'$.history_deleted')),'0') NOT IN ('1','true')
                AND NOT EXISTS(SELECT 1 FROM marketing_notification_history h WHERE h.audience_id=j.audience_id AND h.user_id=j.actor_user_id
                    AND h.notification_key=SHA2(CONCAT('job:',j.id,':',j.state,':',j.updated_at),256)) ORDER BY j.id LIMIT 250",[$store->audienceId,$store->actorId],0],
        ];
        if($store->inboxAvailable())$sources['inbox']=["SELECT n.id,n.thread_id,n.kind,n.created_at FROM marketing_inbox_notifications n WHERE n.audience_id=? AND n.user_id=? AND n.id>? AND n.created_at>=?
            AND NOT EXISTS(SELECT 1 FROM marketing_notification_history h WHERE h.audience_id=n.audience_id AND h.user_id=n.user_id
                AND h.notification_key=SHA2(CONCAT('inbox:',n.id),256)) ORDER BY n.id LIMIT 250",[$store->audienceId,$store->actorId],0];
        if(!empty($preferences['generation']))$sources['subscriber']=["SELECT e.id,e.contact_id,e.event_type,e.details_json,e.created_at FROM marketing_contact_events e
            JOIN marketing_contacts c ON c.id=e.contact_id WHERE c.audience_id=? AND c.deleted_at IS NULL AND e.id>? AND e.created_at>=?
            AND e.event_type IN ('contact_added','subscription_changed','subscription-confirmed','status') ORDER BY e.id LIMIT 250",[$store->audienceId],(int)$preferences['start_event']];
        foreach($sources as $type=>[$sql,$params,$after]){
            do{
                $rows=$store->all($sql,[...$params,$after,$state['cleared_before']??'1000-01-01 00:00:00']);
                $items=[];
                foreach($rows as $row){
                    $after=(int)$row['id'];
                    if($type==='subscriber'){
                        $kind=audienceSubscriptionChange($row['event_type'],audienceJson($row['details_json']));
                        if($kind===null||empty($preferences['in_app_'.$kind]))continue;
                        $row['kind']=$kind;
                    }
                    $items[]=audienceNotificationItem($type,$row);
                }
                audienceStoreNotificationHistory($store,$items,$state['cleared_before']);
            }while(count($rows)===250);
        }
    });
}

/** Resolve only the account-local destinations created by notification capture. */
function audienceNotificationHistoryTarget(string $url):array
{
    $parts=parse_url($url);
    if(!$parts||isset($parts['scheme'])||isset($parts['host'])||($parts['path']??'')!=='audience.php')return ['type'=>'','id'=>0];
    parse_str($parts['query']??'',$params);
    $type=match($params['view']??null){'job'=>'job','inbox'=>'inbox','contact'=>'contact','analytics'=>'summary',default=>''};
    $id=filter_var($params[$type==='inbox'?'thread':'id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
    return ['type'=>$type,'id'=>$id];
}

/** Enrich one page with retained source details, without changing historical outcomes. */
function audienceNotificationHistoryDetails(AudienceStore $store,array $items,array $bellItems):array
{
    $ids=['job'=>[],'inbox'=>[],'contact'=>[]];$targets=[];$records=[];
    foreach($items as $item){
        $target=audienceNotificationHistoryTarget($item['target_url']);$targets[]=$target;
        if(isset($ids[$target['type']])&&$target['id']>0)$ids[$target['type']][$target['id']]=$target['id'];
    }
    foreach($ids as $type=>$values){
        if(!$values)continue;
        [$sql,$params]=match($type){
            'job'=>["SELECT id,job_type,name,state,total,processed,added,updated,skipped,errors,error_message,updated_at FROM marketing_jobs
                WHERE audience_id=? AND actor_user_id=? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.history_deleted')),'0') NOT IN ('1','true') AND id IN ",[$store->audienceId,$store->actorId]],
            'inbox'=>['SELECT id,subject,sender_name,sender_email,status FROM marketing_inbox_threads WHERE audience_id=? AND id IN ',[$store->audienceId]],
            'contact'=>['SELECT id,first_name,last_name,email FROM marketing_contacts WHERE audience_id=? AND deleted_at IS NULL AND id IN ',[$store->audienceId]],
        };
        foreach($store->all($sql.'('.implode(',',array_fill(0,count($values),'?')).')',[...$params,...array_values($values)])as$row)$records[$type][(int)$row['id']]=$row;
    }
    $bellKeys=array_fill_keys(array_column($bellItems,'key'),true);
    foreach($items as $index=>&$item){
        $target=$targets[$index];
        $item+=audienceNotificationHistoryPresentation($item,$target['type'],$records[$target['type']][$target['id']]??null);
        $item['bell_status']=!empty($item['dismissed_at'])?'Dismissed':(isset($bellKeys[$item['notification_key']])?'In Bell':'History Only');
    }
    unset($item);
    return $items;
}

function audienceNotificationHistoryPresentation(array $item,string $type,?array $record):array
{
    $related=$item['description'];$detail='';$result=$item['label'];$resultDetail='';
    if($type==='job'){
        $result=match(true){
            str_ends_with($item['label'],' complete')=>'Complete',str_ends_with($item['label'],' needs attention')=>'Needs Attention',
            str_ends_with($item['label'],' in progress')=>'In Progress',str_ends_with($item['label'],' queued')=>'Queued',default=>$item['label'],
        };
        // Counts describe this saved notification only while its job version matches.
        if($record&&hash_equals($item['notification_key'],audienceNotificationItem('job',$record)['key'])){
            $result=number_format((int)$record['processed']).' of '.number_format((int)$record['total']).' processed';
            $counts=[];
            foreach(['added'=>'added','updated'=>'updated','skipped'=>'skipped','errors'=>'row errors']as$key=>$label){
                if((int)$record[$key]>0&&($key!=='updated'||$record['job_type']!=='export'))$counts[]=number_format((int)$record[$key]).' '.$label;
            }
            $resultDetail=implode(' · ',$counts);
            if($record['error_message']!=='')$resultDetail.=($resultDetail!==''?' · ':'').mb_substr($record['error_message'],0,240);
        }else $resultDetail=$record?'Detailed counts are unavailable for this earlier update.':'The original job is no longer available.';
    }elseif($type==='inbox'){
        $related=$record?($record['subject']!==''?emailSubjectPreview($record['subject']):'Conversation Without a Subject'):'Conversation No Longer Available';
        if($record)$detail=trim($record['sender_name'])!==''?$record['sender_name'].' <'.$record['sender_email'].'>':$record['sender_email'];
        $result=$item['label']==='New internal Inbox comment'?'Comment Added':'Message Received';
    }elseif($type==='contact'){
        $name=$record?trim($record['first_name'].' '.$record['last_name']):'';
        $related=$record?($name!==''?$name:$record['email']):'Connection No Longer Available';
        $detail=$record&&$name!==''?$record['email']:'';
        $result=$item['label']==='New audience subscription'?'Subscribed':'Unsubscribed';
    }elseif($type==='summary'){
        $related='Audience Activity';$result=$item['description'];
    }
    return ['related_item'=>$related,'related_detail'=>$detail,'result'=>$result,'result_detail'=>$resultDetail];
}

function audienceNotificationRetentionDays(mixed $value):?int
{
    if(!is_scalar($value)||preg_match('/\A[1-9][0-9]{0,4}\z/D',trim((string)$value))!==1)return null;
    $days=(int)$value;
    return $days<=36500?$days:null;
}

function audienceNotificationRetentionCutoff(int $days,?DateTimeImmutable $today=null):string
{
    if(audienceNotificationRetentionDays($days)===null)throw new InvalidArgumentException('Choose from 1 through 36500 days to keep.');
    $today??=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    return $today->setTimezone(new DateTimeZone('UTC'))->setTime(0,0)->sub(new DateInterval('P'.$days.'D'))->format('Y-m-d H:i:s.u');
}

function audienceClearNotificationHistory(AudienceStore $store,string $cutoff,int $days):int
{
    return $store->transaction(function()use($store,$cutoff,$days):int{
        $state=audienceLockNotificationHistory($store);
        $cutoff=max($cutoff,$state['cleared_before']??$cutoff);
        $store->write('UPDATE marketing_notification_history_state SET cleared_before=?,retention_days=? WHERE audience_id=? AND user_id=?',[$cutoff,$days,$store->audienceId,$store->actorId]);
        $store->write('DELETE d FROM marketing_notification_dismissals d JOIN marketing_notification_history h
            ON h.audience_id=d.audience_id AND h.user_id=d.user_id AND h.notification_key=d.notification_key
            WHERE h.audience_id=? AND h.user_id=? AND h.occurred_at<?',[$store->audienceId,$store->actorId,$cutoff]);
        $store->write('DELETE FROM marketing_notification_history WHERE audience_id=? AND user_id=? AND occurred_at<?',[$store->audienceId,$store->actorId,$cutoff]);
        return $store->db->affected_rows;
    });
}

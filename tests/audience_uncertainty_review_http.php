<?php
// Exercise the real Admin form and signed SES reconciliation, using only the
// disposable suite's fictional recipients and injected certificate verifier.
(static function()use($source,$conn,$campaignStore,$otherStore,$makeRuntime,$confirmRuntime,$admin,$editor,$reviewer,$clientUserIds,$sesEvent,$signSes,$fetch,&$checks):void{
    require_once $source.'/queue_health_helpers.php';
    $start=$checks;
    $campaign=$makeRuntime();$delivery=$confirmRuntime($campaign);
    $campaignStore->write("UPDATE marketing_campaigns SET status='sent' WHERE id=?",[$campaign]);
    $campaignStore->write("UPDATE marketing_campaign_deliveries SET state='completed' WHERE id=?",[$delivery]);
    $campaignStore->write("UPDATE marketing_campaign_recipients SET state='accepted',attempts=1,delivery_started_at=UTC_TIMESTAMP(),accepted_at=UTC_TIMESTAMP() WHERE delivery_id=?",[$delivery]);
    $rows=$campaignStore->all('SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY id',[$delivery]);
    audienceHttpExpect(count($rows)>=4,'Review fixture has enough independent recipients');
    $ids=array_map('intval',array_column(array_slice($rows,0,3),'id'));
    foreach($ids as$recipient)$campaignStore->write("UPDATE marketing_campaign_recipients SET state='uncertain',accepted_at=NULL,error_message='SES response lost after transmission' WHERE id=?",[$recipient]);
    $path='audience.php?view=campaign-delivery&id='.$campaign;
    $screen=$admin($path);
    audienceHttpExpect($screen['status']===200&&str_contains($screen['body'],'data-open-dialog="campaign-uncertainty-review"'),'Admin sees the uncertainty review action on a completed delivery');
    foreach([$editor,$reviewer]as$client)audienceHttpExpect(!str_contains($client($path)['body'],'data-open-dialog="campaign-uncertainty-review"'),'Non-admin cannot see the review action');
    preg_match('/name="recipient_ids"[^>]*value="([^"]+)"/',$screen['body'],$match);
    $snapshot=html_entity_decode($match[1]??'',ENT_QUOTES);
    audienceHttpExpect(json_decode($snapshot,true)===$ids,'Confirmation captures the exact displayed recipient IDs');
    $post=['csrf_token'=>audienceHttpCsrf($screen),'action'=>'campaign_review_uncertain','id'=>$campaign,'delivery_id'=>$delivery,'recipient_ids'=>$snapshot,'confirmed'=>'1'];
    foreach([$editor,$reviewer]as$client)audienceHttpExpect($client($path,array_replace($post,['csrf_token'=>audienceHttpCsrf($client('audience.php'))]))['status']===403,'Review POST enforces Admin authorization');
    audienceHttpExpect($admin($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400,'Review POST requires a valid CSRF token');
    audienceHttpExpect(str_contains($admin($path,array_replace($post,['confirmed'=>'0']))['body'],'Confirm that these delivery outcomes remain unknown'),'Review requires explicit confirmation');
    $actorStore=new AudienceStore($conn,1,$clientUserIds['admin'],'Review administrator');
    $editorStore=new AudienceStore($conn,1,$clientUserIds['editor'],'Review editor');
    $denied=false;try{$editorStore->reviewCampaignUncertain($campaign,$delivery,$ids);}catch(InvalidArgumentException){$denied=true;}
    audienceHttpExpect($denied,'Store enforces the active Admin role independently of the page');
    $foreignId=(int)$campaignStore->one('SELECT id FROM marketing_campaign_recipients WHERE delivery_id<>? LIMIT 1',[$delivery])['id'];
    $invalid=$admin($path,array_replace($post,['recipient_ids'=>json_encode([$ids[0],$foreignId])]));
    audienceHttpExpect(str_contains($invalid['body'],'do not belong')&&$campaignStore->one('SELECT uncertainty_reviewed_at FROM marketing_campaign_recipients WHERE id=?',[$ids[0]])['uncertainty_reviewed_at']===null,'A mixed delivery request rejects the entire review');
    $denied=false;try{$actorStore->reviewCampaignUncertain($campaign+100000,$delivery,$ids);}catch(InvalidArgumentException){$denied=true;}
    audienceHttpExpect($denied,'Review must match the campaign as well as the delivery');
    $foreignStore=new AudienceStore($conn,$otherStore->audienceId,$clientUserIds['admin'],'Review administrator');
    $denied=false;try{$foreignStore->reviewCampaignUncertain($campaign,$delivery,$ids);}catch(InvalidArgumentException){$denied=true;}
    audienceHttpExpect($denied,'Review remains scoped to the current audience');
    // A receipt and a new uncertain attempt can appear while the dialog is open.
    $earlyEvent=$sesEvent($rows[2],'Delivery');
    audienceSnsReceive($campaignStore,$signSes($earlyEvent,'review-early-receipt'),$fetch);
    $campaignStore->write("UPDATE marketing_campaign_recipients SET state='uncertain',accepted_at=NULL WHERE id=?",[$rows[3]['id']]);
    $lateEvent=$sesEvent($rows[0],'Delivery');
    $before=$campaignStore->all('SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY id',[$delivery]);
    $queueBefore=array_column(applicationQueueHealth($conn)['queues'],null,'key')['campaigns']['uncertain'];
    audienceHttpExpect($admin($path,$post)['status']===302,'Admin can acknowledge the displayed uncertain attempts');
    $after=$campaignStore->all('SELECT * FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY id',[$delivery]);
    $reviewFields=['uncertainty_reviewed_at','uncertainty_reviewed_by','uncertainty_reviewed_by_label'];
    foreach($after as$i=>$row){
        audienceHttpExpect(array_diff_key($row,array_flip($reviewFields))===array_diff_key($before[$i],array_flip($reviewFields)),'Review preserves state, errors, attempts, receipt identifiers and all delivery metadata');
        audienceHttpExpect(($row['uncertainty_reviewed_at']!==null)===($i<2),'Only still-uncertain IDs from the displayed snapshot are reviewed');
        if($i<2)audienceHttpExpect((int)$row['uncertainty_reviewed_by']===$clientUserIds['admin']&&$row['uncertainty_reviewed_by_label']!=='','Review retains the Admin attribution');
    }
    $queueAfter=array_column(applicationQueueHealth($conn)['queues'],null,'key')['campaigns']['uncertain'];
    audienceHttpExpect($queueAfter===$queueBefore-2,'Queue health excludes reviewed uncertainty while retaining every other unresolved attempt');
    $audits=$campaignStore->all("SELECT entity_id,actor_user_id,details FROM security_audit_log WHERE event_type='campaign_uncertainty_reviewed' AND entity_id IN (?,?)",[$ids[0],$ids[1]]);
    audienceHttpExpect(count($audits)===2&&(int)$audits[0]['actor_user_id']===$clientUserIds['admin']&&str_contains($audits[0]['details'],'No resend or cancellation'),'Each review has a durable audit entry');
    audienceHttpExpect($admin($path,$post)['status']===302&&$actorStore->reviewCampaignUncertain($campaign,$delivery,$ids)===0,'Repeated confirmation is idempotent');
    audienceHttpExpect(count($campaignStore->all("SELECT id FROM security_audit_log WHERE event_type='campaign_uncertainty_reviewed' AND entity_id IN (?,?)",[$ids[0],$ids[1]]))===2,'Repeated review does not duplicate audit entries');
    $screen=$admin($path);
    audienceHttpExpect(str_contains($screen['body'],'Reviewed — Outcome Unknown')&&str_contains($screen['body'],'Reviewed with outcome unknown by')&&str_contains($screen['body'],'SES response lost after transmission'),'Delivery page shows the review and original diagnostic');
    $counts=$campaignStore->campaignDeliveryCounts($delivery);
    audienceHttpExpect(($counts['uncertain']??0)===3&&empty($counts['cancelled'])&&empty($counts['queued']),'Reviewed attempts remain uncertain and are never cancelled or requeued');
    audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($lateEvent,'review-late-receipt'),$fetch)==='accepted','A signed late receipt still reconciles a reviewed attempt');
    $resolved=$campaignStore->one('SELECT * FROM marketing_campaign_recipients WHERE id=?',[$ids[0]]);
    audienceHttpExpect($resolved['state']==='accepted'&&$resolved['uncertainty_reviewed_at']===$after[0]['uncertainty_reviewed_at']&&$resolved['attempts']===$after[0]['attempts'],'Late receipt preserves the review history without another attempt');
    $actorStore->reviewCampaignUncertain($campaign,$delivery,[(int)$rows[3]['id']]);
    audienceHttpExpect(!str_contains($admin($path)['body'],'data-open-dialog="campaign-uncertainty-review"'),'Action disappears when every remaining unknown outcome has been reviewed');
    echo 'Campaign uncertainty review: '.($checks-$start)." checks passed; no messages sent.\n";
})();

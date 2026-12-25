<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable suite required.\n");
// Exercise large scheduled campaigns through the real HTTP endpoint and a fake transport.
$scaleStart=$checks;$scaleCount=max(7233,min(100000,(int)(getenv('DNR_CAMPAIGN_SCALE_COUNT')?:7233)));
$scaleFieldBytes=max(0,min(8192,(int)getenv('DNR_CAMPAIGN_SCALE_FIELD_BYTES')));
if($scaleFieldBytes)ini_set('memory_limit','192M');
$conn->query("INSERT INTO marketing_tags(audience_id,name) VALUES (1,'Confirmation scale fixture')");
$scaleTag=(int)$conn->insert_id;$scaleId=0;
$scalePrefix='confirm-scale-'.bin2hex(random_bytes(4)).'-';
try{
    $conn->begin_transaction();
    for($offset=0;$offset<$scaleCount;$offset+=100){
        $params=[];$values=[];
        for($i=$offset;$i<min($offset+100,$scaleCount);$i++){
            $values[]="(1,?,?,'subscribed','','scale-fixture')";
            array_push($params,$scalePrefix.$i.'@example.invalid','Reader '.$i);
        }
        $conn->execute_query('INSERT INTO marketing_contacts(audience_id,email,first_name,email_status,notes,source) VALUES '.implode(',',$values),$params);
    }
    $conn->execute_query('INSERT INTO marketing_contact_tags(contact_id,tag_id) SELECT id,? FROM marketing_contacts WHERE audience_id=1 AND email LIKE ?',[$scaleTag,$scalePrefix.'%']);
    $conn->commit();
    $scalePeople=array_map('intval',array_column($campaignStore->all('SELECT contact_id FROM marketing_contact_tags WHERE tag_id=? ORDER BY contact_id',[$scaleTag]),'contact_id'));
    if($scaleFieldBytes)foreach(array_chunk($scalePeople,200)as$ids){
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $conn->execute_query("UPDATE marketing_contacts SET custom_json=JSON_OBJECT('capacity_fixture',?) WHERE id IN ($marks)",[str_repeat('c',$scaleFieldBytes),...$ids]);
    }
    audienceHttpExpect(count($scalePeople)===$scaleCount,'Scale fixture contains the requested fictional recipients');
    if($scaleFieldBytes)fwrite(STDERR,"Capacity fixture ready: $scaleCount synthetic contacts.\n");
    // Latest valid recipient events win; malformed/operator/unrelated events do not.
    foreach([[0,'recipient','signup-permission','html'],[0,'recipient','signup-permission','text'],[0,'recipient','signup-permission','invalid'],
             [1,'recipient','signup-permission','text'],[1,'recipient','signup-permission','html'],
             [2,'user','signup-permission','text'],[3,'recipient','other','text']]as[$index,$actor,$event,$format]){
        $conn->execute_query('INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_type,event_type,details_json) VALUES (?,NULL,?,?,?)',[$scalePeople[$index],$actor,$event,json_encode(['email_format'=>$format])]);
    }
    $scaleId=$makeDispatch('Large confirmation no-send fixture');
    $scaleRow=$campaignStore->campaign($scaleId);
    $campaignStore->saveCampaignSection($scaleId,(int)$scaleRow['version'],'to',['target'=>'tag:'.$scaleTag]);
    $scaleRow=$campaignStore->campaign($scaleId);$scaleDraft=$scaleRow['draft'];
    $scaleDraft['personalize_to']=true;$scaleDraft['to_merge']='FNAME';
    $scaleDraft['tracking']=['opens'=>true,'clicks'=>true,'plain_clicks'=>true];
    // A newsletter can carry images inside wrapped rich text as well as image blocks.
    // The embedded PNG has a valid text chunk and the same order of size as a photo.
    $scalePng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jF9sAAAAASUVORK5CYII=');
    $padding='tEXt'."Comment\0".str_repeat('x',295000);
    $chunk=pack('N',strlen($padding)-4).$padding.pack('N',crc32($padding));
    $scaleImage='data:image/png;base64,'.base64_encode(substr($scalePng,0,-12).$chunk.substr($scalePng,-12));
    $scaleFont='data:font/ttf;base64,'.base64_encode("\x00\x01\x00\x00".str_repeat("\0",415000));
    $scaleDraft['design']=audienceDesign(['schema'=>1,'styles'=>['webFont'=>$scaleFont],'rows'=>[
        ['columns'=>[[['type'=>'image','image'=>$scaleImage,'alt'=>'Fixture photo']]]],
        ['columns'=>[[['type'=>'heading','text'=>'Hello *|FNAME|*']]]],
        ['columns'=>[[['type'=>'text','html'=>'<p><img src="'.$scaleImage.'" width="180" align="left">Hello *|FNAME|*. '
            .str_repeat('Newsletter content with a <a href="https://example.test/article">reader link</a>. ',70)
            .'</p><p><a href="https://example.test/photo"><img src="'.$scaleImage.'" width="200" align="right"></a> Read more.</p>']]]],
        ['columns'=>[[['type'=>'share','sharePlatforms'=>['facebook','email']]]]]
    ]]);
    $conn->execute_query("UPDATE marketing_campaigns SET campaign_type='regular',draft_json=? WHERE id=?",[json_encode($scaleDraft),$scaleId]);
    $scaleSaved=$campaignStore->campaign($scaleId)['draft_json'];
    audienceHttpExpect(strlen($scaleSaved)>1600000,'Scale newsletter exercises production-sized embedded fonts and wrapped images');
    if($scaleFieldBytes){
        $nowDraft=$scaleDraft;$nowDraft['send_time']=['mode'=>'now','timezone'=>'UTC','delivery'=>'specific'];
        $conn->execute_query('UPDATE marketing_campaigns SET draft_json=? WHERE id=?',[json_encode($nowDraft),$scaleId]);
        $reviewStarted=microtime(true);$nowReview=$campaignStore->reviewCampaignDispatch($scaleId,$dispatchAudience,$dispatchBase);
        fwrite(STDERR,sprintf("Send Now review completed in %.2f seconds.\n",microtime(true)-$reviewStarted));
        audienceHttpExpect($nowReview['count']===$scaleCount&&count($nowReview['recipients'])===100,'Send Now fingerprints the full large audience with a bounded preview');
        unset($nowReview,$nowDraft);
        $conn->execute_query('UPDATE marketing_campaigns SET draft_json=? WHERE id=?',[$scaleSaved,$scaleId]);
    }
    $scalePath=$sendPath($scaleId);$scalePage=$editor($scalePath);
    $scaleConfirm=['csrf_token'=>$token,'action'=>'campaign_dispatch_confirm','id'=>$scaleId,'version'=>(int)$scaleRow['version'],'review_proof'=>$proofFrom($scalePage),'confirmed'=>'1'];
    $started=hrtime(true);$response=$editor($scalePath,$scaleConfirm);$seconds=(hrtime(true)-$started)/1e9;
    audienceHttpExpect($response['status']===302,'Large audience schedules over HTTP within the request timeout');
    $scaleDelivery=$campaignStore->campaignDelivery($scaleId);$scaleDeliveryId=(int)$scaleDelivery['id'];
    audienceHttpExpect(!$campaignStore->campaignDeliveryCounts($scaleDeliveryId),'Large schedule creates no recipient receipts before it is due');

    // A failure after many successful insert batches must roll back every batch.
    $lastScalePerson=$scalePeople[$scaleCount-1];
    $conn->execute_query("UPDATE marketing_contacts SET first_name=?,version=version+1 WHERE id=?",["Invalid\nHeader",$lastScalePerson]);
    $dueNow($scaleDeliveryId);
    $queryCounts=static function()use($conn):array{
        return array_column($conn->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Com_insert')")->fetch_all(MYSQLI_ASSOC),'Value','Variable_name');
    };
    $beforeCounts=$queryCounts();
    $processed=processAudienceCampaignDelivery($conn,1,static fn()=>throw new RuntimeException('Unexpected delivery during failed audience preparation'));
    $afterCounts=$queryCounts();
    $selects=(int)$afterCounts['Com_select']-(int)$beforeCounts['Com_select'];
    $inserts=(int)$afterCounts['Com_insert']-(int)$beforeCounts['Com_insert'];
    $paused=$campaignStore->campaignDelivery($scaleId);
    if($scaleFieldBytes)fwrite(STDERR,"Capacity rollback reached: $selects SELECTs / $inserts INSERTs.\n");
    audienceHttpExpect(!$processed&&$paused['state']==='paused'&&str_contains($paused['error_message'],'invalid characters')&&!$campaignStore->campaignDeliveryCounts($scaleDeliveryId),'Invalid last recipient pauses the scheduled delivery and rolls back all receipts');
    audienceHttpExpect($selects<7*(int)ceil($scaleCount/200)+100,'Send-time preparation uses bounded SELECTs: '.$selects);
    audienceHttpExpect($inserts>=(int)floor(($scaleCount-1)/100),'The invalid final recipient is reached after bounded INSERTs: '.$inserts);
    $conn->execute_query("UPDATE marketing_contacts SET first_name='Final reader',version=version+1 WHERE id=?",[$lastScalePerson]);
    $campaignStore->campaignDeliveryOperation($scaleId,(int)$paused['version'],'resume');
    audienceHttpExpect(processAudienceCampaignDelivery($conn,1,static fn()=>'accepted')===1,'Corrected schedule prepares every recipient before its first simulated send');
    $totals=$campaignStore->one("SELECT COUNT(*) n,COUNT(DISTINCT contact_id) contacts,COUNT(DISTINCT token_hash) tokens,COUNT(DISTINCT message_id) messages FROM marketing_campaign_recipients WHERE delivery_id=?",[$scaleDeliveryId]);
    audienceHttpExpect(count(array_filter($totals,static fn($n)=>(int)$n===$scaleCount))===4,'Every recipient has one unique receipt after retry');
    $frozenIds=array_map('intval',array_column($campaignStore->all('SELECT contact_id FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY contact_id',[$scaleDeliveryId]),'contact_id'));
    audienceHttpExpect($frozenIds===$scalePeople,'The complete recipient set exactly matches the reviewed audience');
    foreach($campaignStore->all('SELECT contact_id,context_ciphertext FROM marketing_campaign_recipients WHERE delivery_id=? ORDER BY contact_id LIMIT 4',[$scaleDeliveryId])as$recipient){
        $payload=json_decode(\Dnr\Security\ApplicationKey::open($recipient['context_ciphertext']),true);
        audienceHttpExpect($payload['context']['__email_format']===$campaignStore->collectionEmailFormat((int)$recipient['contact_id']),'Batched preferences match the established latest-valid-event policy');
    }
    if($scaleFieldBytes)audienceHttpExpect(memory_get_peak_usage(true)<192*1024*1024,'Large recipient preparation stays within the memory budget');
    $scaleSnapshot=json_decode(\Dnr\Security\ApplicationKey::open($scaleDelivery['snapshot_ciphertext']),true);
    audienceHttpExpect($campaignStore->campaign($scaleId)['draft_json']===$scaleSaved&&$scaleSnapshot['draft']['design']===json_decode($scaleSaved,true)['design'],'Large confirmation preserves the complete saved newsletter and frozen design');
    audienceHttpExpect($editor($scalePath,$scaleConfirm)['status']===302&&(int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_campaign_deliveries WHERE campaign_id=?',[$scaleId])['n']===1&&(int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE delivery_id=?',[$scaleDeliveryId])['n']===$scaleCount,'Retrying large confirmation cannot create duplicate deliveries or recipients');
    // Put nearly the whole campaign behind the cursor. The old ORDER BY id
    // walked all the preceding receipts again for every single claim.
    // Include the initial simulated acceptance when setting up the rolling window.
    $conn->execute_query("UPDATE marketing_campaign_recipients SET state='accepted',accepted_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE
        WHERE delivery_id=? AND state IN ('queued','accepted') ORDER BY id LIMIT ".($scaleCount-25),[$scaleDeliveryId]);
    $conn->execute_query("UPDATE marketing_campaign_recipients SET accepted_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND
        WHERE delivery_id=? AND state='accepted' ORDER BY id DESC LIMIT 798",[$scaleDeliveryId]);
    $scaleRate=$campaignStore->campaignDeliveryRate($scaleDeliveryId);
    audienceHttpExpect($scaleRate===13.3,"Expected 13.3 messages/sec from the 798 recent acceptances for this delivery, got $scaleRate");
    $plan=$conn->execute_query('EXPLAIN '.AUDIENCE_CAMPAIGN_CLAIM_SQL,[$scaleDeliveryId])->fetch_assoc();
    audienceHttpExpect($plan['key']==='audience_id'&&!str_contains($plan['Extra']??'','filesort'),'The claim uses the ordered audience/delivery/state/due-time index');
    $counters=static fn()=>array_column($conn->query("SHOW SESSION STATUS WHERE Variable_name IN ('Bytes_sent','Handler_read_next')")->fetch_all(MYSQLI_ASSOC),'Value','Variable_name');
    $conn->begin_transaction();
    $before=$counters();
    $conn->execute_query(AUDIENCE_CAMPAIGN_CLAIM_SQL,[$scaleDeliveryId])->fetch_assoc();
    $after=$counters();
    $conn->rollback();
    $claimScans=$after['Handler_read_next']-$before['Handler_read_next'];
    audienceHttpExpect($claimScans<10,"The late claim walked $claimScans additional rows");
    $before=$counters();
    $processed=processAudienceCampaignDelivery($conn,12,static fn()=>'accepted');
    $after=$counters();
    $bytes=$after['Bytes_sent']-$before['Bytes_sent'];
    $scanned=$after['Handler_read_next']-$before['Handler_read_next'];
    audienceHttpExpect($processed===12&&$bytes<strlen($scaleDelivery['snapshot_ciphertext'])*2,'A batch loads the large frozen snapshot only once');
    audienceHttpExpect($scanned<$scaleCount,"Batch read $scanned index entries across all tables");
    echo "Late campaign batch processed $processed recipients with $scanned index advances and $bytes database bytes.\n";
    $campaignStore->campaignDeliveryOperation($scaleId,(int)$campaignStore->campaignDelivery($scaleId)['version'],'cancel');
    echo sprintf("Large scheduled campaign: %d estimated recipients scheduled over HTTP in %.3f seconds; %d SELECTs / %d INSERTs before late-error rollback; peak PHP %d bytes; %d checks passed.\n",$scaleCount,$seconds,$selects,$inserts,memory_get_peak_usage(true),$checks-$scaleStart);
}catch(Throwable $error){
    fwrite(STDERR,'Campaign capacity fixture: '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine()."\n".$error->getTraceAsString()."\n");throw $error;
}finally{
    $conn->rollback();
    if($scaleId){
        $cleanupDelivery=$campaignStore->campaignDelivery($scaleId);
        if($cleanupDelivery&&in_array($cleanupDelivery['state'],['scheduled','sending','paused'],true))$campaignStore->campaignDeliveryOperation($scaleId,(int)$cleanupDelivery['version'],'cancel');
        $conn->execute_query('UPDATE marketing_campaigns SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$scaleId]);
    }
    // Delivery receipts and consent evidence are deliberately append-only for
    // the application user. Retire fixtures; the harness destroys the database.
    foreach(array_chunk($scalePeople??[],200)as$ids){
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $conn->execute_query("UPDATE marketing_contacts SET is_archived=1,deleted_at=UTC_TIMESTAMP() WHERE id IN ($marks)",$ids);
    }
}

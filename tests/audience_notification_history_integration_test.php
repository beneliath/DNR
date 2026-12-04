<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Notification history tests require a disposable database.\n");
$source=getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src';
require_once $source.'/bootstrap.php';
require_once $source.'/audience_store.php';
require_once $source.'/audience_notification_state.php';
$db=applicationDatabaseConnection();$users=[];$audiences=[];$checks=0;
$expect=static function(bool $condition,string $message)use(&$checks):void{if(!$condition)throw new RuntimeException($message);$checks++;};
try{
    foreach([1,2]as$number){
        $db->execute_query("INSERT INTO users(username,password,role) VALUES (?,?,'editor')",['notification-history-'.bin2hex(random_bytes(8)),password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        $users[]=(int)$db->insert_id;
        $db->execute_query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Notification history test',JSON_OBJECT())");
        $audiences[]=(int)$db->insert_id;
    }
    $store=new AudienceStore($db,$audiences[0],$users[0],'History test');
    $otherUser=new AudienceStore($db,$audiences[0],$users[1],'Other user');
    $otherAudience=new AudienceStore($db,$audiences[1],$users[0],'Other audience');
    $cutoff=audienceNotificationRetentionCutoff(30);
    $old=(new DateTimeImmutable($cutoff,new DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d H:i:s');
    $boundary=substr($cutoff,0,19);
    $recent=gmdate('Y-m-d H:i:s');
    foreach([$store,$otherUser,$otherAudience]as$current){
        foreach(range(1,$current===$store?32:1)as$number){
            $timestamp=$number<=12?$old:($number===13?$boundary:$recent);
            $current->write("INSERT INTO marketing_jobs(audience_id,actor_user_id,actor_label,job_type,name,state,params_json,updated_at)
                VALUES (?,?,'History test','export',?,'complete',JSON_OBJECT(),?)",[$current->audienceId,$current->actorId,'Notification '.$number,$timestamp]);
        }
        audienceBackfillNotificationHistory($current);
    }
    $total=static fn(AudienceStore $current):int=>(int)$current->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE audience_id=? AND user_id=?',[$current->audienceId,$current->actorId])['n'];
    $expect($total($store)===32,'Backfill includes retained jobs beyond the bell count and date limits');
    $expect($total($otherUser)===1&&$total($otherAudience)===1,'History is scoped to both audience and user');
    $bell=audienceBellItems($store);
    audienceDismissBellItems($store,[$bell[0]['key']]);
    $expect($total($store)===32,'Dismissing a bell item preserves its history');
    $expect(in_array($bell[0]['key'],audienceBellDismissals($store),true),'Normal dismissals still persist');
    $historyRows=$store->all('SELECT h.*,d.dismissed_at FROM marketing_notification_history h LEFT JOIN marketing_notification_dismissals d
        ON d.audience_id=h.audience_id AND d.user_id=h.user_id AND d.notification_key=h.notification_key WHERE h.audience_id=? AND h.user_id=?',[$store->audienceId,$store->actorId]);
    $details=audienceNotificationHistoryDetails($store,$historyRows,$bell);
    $statuses=array_column($details,'bell_status','notification_key');
    $expect($statuses[$bell[0]['key']]==='Dismissed','Bell Status identifies explicitly dismissed notifications');
    $expect(in_array('In Bell',$statuses,true)&&in_array('History Only',$statuses,true),'Bell Status distinguishes recent alerts from retained history');
    $expect(count(array_filter($details,static fn(array $row):bool=>$row['result']==='0 of 0 processed'))===32,'Retained jobs expose their matching result counts');
    $oldRow=$store->one('SELECT * FROM marketing_jobs WHERE audience_id=? AND actor_user_id=? ORDER BY id LIMIT 1',[$store->audienceId,$store->actorId]);
    $oldSnapshot=audienceNotificationItem('job',$oldRow);
    $expect(audienceClearNotificationHistory($store,$cutoff,30)===12,'Clearing removes exactly the rows older than the cutoff');
    $expect($total($store)===20,'The cutoff day and newer notifications are retained');
    $expect($total($otherUser)===1&&$total($otherAudience)===1,'Clearing leaves other users and audiences intact');
    $expect(audienceCaptureNotificationHistory($store,[$oldSnapshot])===[],'A stale page cannot recreate cleared history or bell items');
    audienceBackfillNotificationHistory($store);
    $expect($total($store)===20,'Backfilling retained sources cannot recreate cleared notifications');
    $expect(audienceClearNotificationHistory($store,$cutoff,30)===0,'Repeating the same clearing is idempotent');
    $store->write("UPDATE marketing_jobs SET state='failed',updated_at=? WHERE id=?",[$recent,$oldRow['id']]);
    audienceBackfillNotificationHistory($store);
    $expect($total($store)===21,'New activity on an older job becomes a new notification');
    $updated=$store->one('SELECT * FROM marketing_jobs WHERE id=?',[$oldRow['id']]);
    $updatedKey=audienceNotificationItem('job',$updated)['key'];
    $expect($store->one('SELECT notification_key FROM marketing_notification_history WHERE audience_id=? AND user_id=? AND notification_key=?',[$store->audienceId,$store->actorId,$updatedKey])!==null,'Historical and live job keys agree');

    // Exercise every bell source beyond its former item cap, including saves
    // spanning multiple API-sized batches. These fixtures cannot send email.
    $store->write("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Large notification fixture',JSON_OBJECT('subscriber_notifications',JSON_OBJECT('generation','fixture','start_event',0,'in_app_signup',true)))");
    $audiences[]=$largeAudience=(int)$db->insert_id;
    $large=new AudienceStore($db,$largeAudience,$users[0],'Large notification fixture');
    $large->transaction(function()use($large):void{
        for($i=1;$i<=501;$i++)$large->write("INSERT INTO marketing_jobs(audience_id,actor_user_id,actor_label,job_type,name,state,params_json) VALUES (?,?,'Fixture','export',?,'complete',JSON_OBJECT())",[$large->audienceId,$large->actorId,'Large notification '.$i]);
        for($i=1;$i<=114;$i++){
            $large->write("INSERT INTO marketing_contacts(audience_id,email,email_status,notes) VALUES (?,?,'non-subscribed','Fictional notification fixture')",[$large->audienceId,'notification-'.$i.'@example.invalid']);
            $contact=(int)$large->db->insert_id;
            $large->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,event_type,details_json) VALUES (?,?,'subscription_changed',JSON_OBJECT('from','cleaned','to','subscribed'))",[$contact,$large->actorId]);
        }
        // Later, non-notifying events must not hide the older subscriptions.
        for($i=0;$i<125;$i++)$large->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,event_type,details_json) VALUES (?,?,'status',JSON_OBJECT('from','pending','to','cleaned'))",[$contact,$large->actorId]);
        $large->write("INSERT INTO marketing_inbox_threads(audience_id,sender_email,subject,source) VALUES (?,'notification@example.invalid','Notification fixture','direct')",[$large->audienceId]);
        $thread=(int)$large->db->insert_id;
        for($i=1;$i<=60;$i++){
            $large->write("INSERT INTO marketing_inbox_messages(audience_id,thread_id,direction,source_key,references_json,body_text,body_html) VALUES (?,?,'comment',?,JSON_ARRAY(),'Fixture','')",[$large->audienceId,$thread,hash('sha256','large-notification-'.$i)]);
            $message=(int)$large->db->insert_id;
            $large->write("INSERT INTO marketing_inbox_notifications(audience_id,user_id,thread_id,message_id,kind,email_checked_at) VALUES (?,?,?,?,'comment',UTC_TIMESTAMP())",[$large->audienceId,$large->actorId,$thread,$message]);
        }
    });
    $expect(count($large->subscriberNotifications())===114,'All 114 subscription notifications survive later non-notifying events');
    $expect(count($large->userNotifications())===501,'Job notifications are not capped at ten');
    $inbox=$large->inboxNotifications();
    $expect(count($inbox)===60&&count($large->inboxNotifications((int)$inbox[29]['id']))===29,'Inbox notifications are uncapped and retain their after cursor');
    $largeBell=audienceBellItems($large);$largeKeys=array_column($largeBell,'key');
    $expect(count($largeKeys)===675&&$total($large)===675,'The bell and history contain every eligible source item');
    $otherLarge=new AudienceStore($db,$largeAudience,$users[1],'Other user');
    $otherLarge->write("INSERT INTO marketing_jobs(audience_id,actor_user_id,actor_label,job_type,name,state,params_json) VALUES (?,?,'Other user','export','Other user notification','complete',JSON_OBJECT())",[$largeAudience,$users[1]]);
    $foreignKey=audienceNotificationItem('job',$otherLarge->userNotifications()[0])['key'];
    audienceDismissBellItems($large,[$foreignKey,str_repeat('f',64)]);
    $expect(audienceBellDismissals($large)===[],'Unknown and other-user notifications cannot be dismissed');
    foreach(array_chunk($largeKeys,500)as$batch)audienceDismissBellItems($large,$batch);
    $largeState=audienceBellState($large);
    $expect(count($largeState['cleared'])===675&&$total($large)===675,'Bulk dismissal persists every item and preserves history');
    $expect(audienceBellDismissals($otherLarge)===[],'Bulk dismissal does not affect another user');

    $db->execute_query('DELETE FROM users WHERE id=?',[$users[0]]);
    $expect($total($store)===0&&$total($otherAudience)===0,'Deleting a user removes their notification history');
    $expect($store->one('SELECT user_id FROM marketing_notification_history_state WHERE user_id=?',[$users[0]])===null,'Deleting a user removes their retention state');
    echo json_encode(['notification_history_checks'=>$checks],JSON_THROW_ON_ERROR)."\n";
}finally{
    // The app role can hide export jobs but cannot delete jobs or audiences.
    // The integration runner discards this database, including the fixture audiences.
    foreach($audiences as$id){
        $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.history_deleted',true) WHERE audience_id=?",[$id]);
    }
    foreach($users as$id)$db->execute_query('DELETE FROM users WHERE id=?',[$id]);
}

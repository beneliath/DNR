<?php
// Authenticated profile edits against a contact cleaned by a signed SES bounce.
(static function()use($campaignStore,$runtimeRows,$sesEvent,$signSes,$fetch,$editor,$admin,$reviewer,$clientUserIds,$makeReceiptRecipient):void{
    $recipient=$runtimeRows[1];$id=(int)$recipient['contact_id'];
    $path='audience.php?view=contact&id='.$id;
    $person=$campaignStore->person($id);
    $page=$editor($path);$token=audienceHttpCsrf($page);
    audienceHttpExpect($person['email_status']==='cleaned'&&str_contains($page['body'],'Editors and Admins can resubscribe this cleaned address.'),'Cleaned profile explains the authorized restoration workflow');
    $reviewPage=$reviewer($path);
    audienceHttpExpect(!str_contains($reviewPage['body'],'id="edit-marketing"'),'Reviewer cannot open subscription editing controls');
    $post=['csrf_token'=>$token,'action'=>'save_profile_section','section'=>'marketing','id'=>$id,'version'=>$person['version'],
        'email'=>$person['email'],'email_consent'=>'1','consent_note'=>'Confirmed permission; reviewed the bounce before retrying.'];
    $eventsBefore=(int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=?',[$id])['n'];
    $denied=$reviewer($path,array_replace($post,['csrf_token'=>audienceHttpCsrf($reviewPage),'allow_cleaned_resubscribe'=>'1']));
    audienceHttpExpect($denied['status']===403,'Reviewer cannot forge cleaned-address restoration permission');
    audienceHttpExpect($editor($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400,'Cleaned restoration requires valid CSRF');
    foreach([''," \n\t ",str_repeat('x',1001),['invalid']]as$invalidNote){
        $invalid=$editor($path,array_replace($post,['consent_note'=>$invalidNote]));
        audienceHttpExpect($invalid['status']===200&&str_contains($invalid['body'],'data-reopen-dialog'),'Invalid restoration permission record is rejected in the dialog');
    }
    audienceHttpExpect($campaignStore->person($id)['version']===$person['version']
        &&(int)$campaignStore->one('SELECT COUNT(*) n FROM marketing_contact_events WHERE contact_id=?',[$id])['n']===$eventsBefore,
        'Rejected restoration leaves subscription, version and audit history unchanged');
    $unchecked=$editor($path,array_replace($post,['email_consent'=>'0','email_status'=>'subscribed','allow_cleaned_resubscribe'=>'1']));
    audienceHttpExpect($unchecked['status']===302&&$campaignStore->person($id)['email_status']==='cleaned','A permission note or forged status cannot replace the consent checkbox');
    $person=$campaignStore->person($id);$post['version']=$person['version'];
    $bulkBypass=$editor($path,array_replace($post,['action'=>'person_action','operation'=>'subscribe','allow_cleaned_resubscribe'=>'1']));
    audienceHttpExpect($bulkBypass['status']===200&&$campaignStore->person($id)['version']===$person['version'],'Generic and bulk subscription path cannot use the profile-only override');

    $beforeRecipient=$campaignStore->one('SELECT state,attempts,provider_message_id FROM marketing_campaign_recipients WHERE id=?',[$recipient['id']]);
    $bounce=$sesEvent($recipient,'Bounce');
    $bounce['bounce']=['bounceType'=>'Permanent','bounceSubType'=>'NoEmail','timestamp'=>gmdate('c'),
        'bouncedRecipients'=>[['emailAddress'=>$person['email'],'status'=>'5.1.1','diagnosticCode'=>'smtp; 550 mailbox unavailable']]];
    $signed=$signSes($bounce,'restore-before-first');
    audienceHttpExpect(audienceSnsReceive($campaignStore,$signed,$fetch)==='accepted','Signed fixture bounce establishes cleaning');
    foreach(['editor'=>$editor,'admin'=>$admin]as$role=>$client){
        $person=$campaignStore->person($id);
        $note='Permission reconfirmed with the connection; '.$role.' reviewed the bounce <before retrying>.';
        $restore=array_replace($post,['csrf_token'=>audienceHttpCsrf($client($path)),'version'=>$person['version'],'consent_note'=>$note]);
        audienceHttpExpect($client($path,$restore)['status']===302,ucfirst($role).' can restore the unchanged cleaned address');
        $restored=$campaignStore->person($id);
        audienceHttpExpect($restored['email_status']==='subscribed'&&$restored['email']===$person['email']
            &&(int)$restored['version']===(int)$person['version']+1,ucfirst($role).' restoration changes subscription exactly once');
        foreach(['first_name','last_name','tag_ids','group_ids','custom','is_archived']as$field){
            audienceHttpExpect($restored[$field]===$person[$field],'Restoration preserves '.$field);
        }
        $audit=$campaignStore->one("SELECT actor_user_id,actor_label,created_at,details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='subscription_changed' ORDER BY id DESC LIMIT 1",[$id]);
        $details=audienceJson($audit['details_json']);
        audienceHttpExpect((int)$audit['actor_user_id']===$clientUserIds[$role]&&$audit['actor_label']!==''&&$audit['created_at']!==''
            &&$details['from']==='cleaned'&&$details['to']==='subscribed'&&$details['restored_cleaned']===true
            &&$details['email']===$person['email']&&$details['consent_note']===$note,'Restoration retains actor, time, unchanged address and permission evidence');
        $history=$client($path)['body'];
        audienceHttpExpect(str_contains($history,htmlspecialchars($note,ENT_QUOTES,'UTF-8'))&&!str_contains($history,'<before retrying>'),'Restoration permission appears safely in profile activity');
        $draft=['recipients_saved'=>true,'recipient_rules'=>['match'=>'all','rules'=>[['field'=>'email','operator'=>'is','value'=>$person['email']]]]];
        audienceHttpExpect($campaignStore->dispatchCandidateCount($draft)===1,'Restored address is eligible for a future campaign');
        audienceHttpExpect($campaignStore->one('SELECT state,attempts,provider_message_id FROM marketing_campaign_recipients WHERE id=?',[$recipient['id']])===$beforeRecipient,'Restoration never requeues the completed campaign recipient');
        $stale=$client($path,$restore);
        audienceHttpExpect(str_contains($stale['body'],'Reload before saving')&&$campaignStore->person($id)['version']===$restored['version'],'Stale restoration cannot overwrite later subscription changes');
        audienceHttpExpect(audienceSnsReceive($campaignStore,$signed,$fetch)==='duplicate'&&$campaignStore->person($id)['email_status']==='subscribed','Duplicate delivery of the recorded bounce does not undo restoration');
        audienceHttpExpect(audienceSnsReceive($campaignStore,$signSes($bounce,'restore-late-'.$role),$fetch)==='accepted'
            &&$campaignStore->person($id)['email_status']==='subscribed','A second receipt for the original send cannot undo restoration');
        sleep(1); // The recorded send time has second precision.
        $newBounce=$sesEvent($makeReceiptRecipient($id,time()),'Bounce');
        $newBounce['bounce']=array_replace($bounce['bounce'],['timestamp'=>gmdate('c')]);
        $bounce=$newBounce;
        $signed=$signSes($bounce,'restore-after-'.$role);
        audienceHttpExpect(audienceSnsReceive($campaignStore,$signed,$fetch)==='accepted'
            &&$campaignStore->person($id)['email_status']==='cleaned'&&$campaignStore->dispatchCandidateCount($draft)===0,
            'A new authenticated hard bounce cleans the restored address again');
    }

    $protectedEmail='restore-protected-'.bin2hex(random_bytes(5)).'@example.test';
    $protected=$campaignStore->savePerson(['email'=>$protectedEmail,'email_status'=>'cleaned']);
    $campaignStore->write('INSERT INTO marketing_deleted_emails(audience_id,email_hash) VALUES (?,?)',[$campaignStore->audienceId,hash('sha256',$protectedEmail)]);
    $protectedPath='audience.php?view=contact&id='.$protected;
    $protectedResult=$editor($protectedPath,array_replace($post,['csrf_token'=>audienceHttpCsrf($editor($protectedPath)),'id'=>$protected,'version'=>1,'email'=>$protectedEmail]));
    audienceHttpExpect(str_contains($protectedResult['body'],'permanently deleted')&&$campaignStore->person($protected)['email_status']==='cleaned','Restoration preserves the separate permanently deleted address restriction');
})();

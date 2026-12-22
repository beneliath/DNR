<?php
// Authenticated, disposable-only qualification; never sends external messages.
require_once $source.'/audience_notification_runtime.php';
$noticeStart=$checks;
$noticeAudience=$campaignStore->one('SELECT * FROM marketing_audiences WHERE id=1');
$noticePriorState=$campaignStore->one('SELECT * FROM marketing_audience_notification_state WHERE audience_id=1');
$noticeStaff=$campaignStore->one('SELECT id,email,email_verified_at FROM users WHERE username=?',['audience-editor-'.$suffix]);
$noticeUser=(int)$noticeStaff['id'];$noticeEmail='notice-staff@example.test';
$conn->execute_query('UPDATE users SET email=?,email_verified_at=UTC_TIMESTAMP() WHERE id=?',[$noticeEmail,$noticeUser]);
$noticeDefaults=['csrf_token'=>audienceHttpCsrf($admin('audience.php?view=settings')),'action'=>'save_audience','name'=>$noticeAudience['name'],'from_name'=>'Community team','from_email'=>'sender@example.test','default_subject'=>'Community news *|FNAME|*','mailing_address'=>'Fixture address','permission_reminder'=>'You opted in.','notifications_present'=>'1','signup_emails'=>$noticeEmail,'unsubscribe_emails'=>$noticeEmail,'digest_emails'=>$noticeEmail,'in_app_signup'=>'1','in_app_unsubscribe'=>'1','in_app_digest'=>'1'];
$noticeDefaults['hard_bounce_threshold']='3';
$noticeDefaults['auto_archive_unsubscribed']='1';
$archiveCheckbox = 'name="auto_archive_unsubscribed" value="1" aria-describedby="auto-archive-unsubscribed-help"';
audienceHttpExpect(str_contains($admin('audience.php?view=settings')['body'], $archiveCheckbox.'>'),
    'Automatic archiving is off for accounts without a saved preference');
$existingOptOut = $campaignStore->savePerson(['email'=>'archive-existing-optout@example.test','email_status'=>'unsubscribed']);
$noticeVersion=static fn()=>(int)$campaignStore->one('SELECT version FROM marketing_audiences WHERE id=1')['version'];
audienceHttpExpect($reviewer('audience.php?view=settings',array_replace($noticeDefaults,['csrf_token'=>$reviewToken,'version'=>$noticeVersion()]))['status']===403,'Reviewers cannot change defaults or notification recipients');
$editorDenied=$editor('audience.php?view=settings',array_replace($noticeDefaults,['csrf_token'=>audienceHttpCsrf($editor('audience.php?view=settings')),'version'=>$noticeVersion()]));
audienceHttpExpect(in_array($editorDenied['status'],[200,403],true)&&$noticeVersion()===(int)$noticeAudience['version'],'Editor cannot change audience notification preferences');
audienceHttpExpect(!str_contains($editor('audience.php?view=settings')['body'],'name="hard_bounce_threshold"'),'Hard bounce threshold controls are administrator only');
audienceHttpExpect(!str_contains($editor('audience.php?view=settings')['body'],'name="auto_archive_unsubscribed"'),
    'The auto-archive setting is administrator only');
foreach(['0','6']as$invalidThreshold){
    $badThreshold=$admin('audience.php?view=settings',array_replace($noticeDefaults,['version'=>$noticeVersion(),'hard_bounce_threshold'=>$invalidThreshold]));
    audienceHttpExpect($badThreshold['status']===200&&str_contains($badThreshold['body'],'Choose a hard bounce threshold from 1 to 5.')
        &&$noticeVersion()===(int)$noticeAudience['version'],'Out of range thresholds do not change Audience Settings');
}
$badNotice=$admin('audience.php?view=settings',array_replace($noticeDefaults,['version'=>$noticeVersion(),'signup_emails'=>'outside@example.test']));
audienceHttpExpect($badNotice['status']===200&&str_contains($badNotice['body'],'verified email addresses'),'Unverified or foreign staff addresses are rejected');
$noticeBefore=$noticeVersion();
audienceHttpExpect($admin('audience.php?view=settings',$noticeDefaults+['version'=>$noticeBefore])['status']===302,'Administrator can save defaults and staff notification preferences');
audienceHttpExpect($admin('audience.php?view=settings',$noticeDefaults+['version'=>$noticeBefore])['status']===200,'Stale settings do not replace newer preferences');
$noticeSaved=audienceJson($campaignStore->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json']);$noticePrefs=$noticeSaved['subscriber_notifications'];
audienceHttpExpect($noticeSaved['hard_bounce_threshold']===3&&str_contains($admin('audience.php?view=settings')['body'],'<option value="3" selected>3</option>'),
    'An administrator can save and reload a custom hard bounce threshold');
audienceHttpExpect($noticeSaved['auto_archive_unsubscribed']===true
    && str_contains($admin('audience.php?view=settings')['body'], $archiveCheckbox.' checked>')
    && !(bool)$campaignStore->person($existingOptOut)['is_archived'],
    'Opting in saves the checkbox without archiving existing unsubscribed connections');
$campaignStore->saveAudienceDefaults($noticeDefaults,$noticeVersion());
$noticeUnchanged=audienceJson($campaignStore->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json'])['subscriber_notifications'];
audienceHttpExpect($noticeUnchanged['generation']===$noticePrefs['generation'],'Saving unchanged preferences preserves cursor generation despite JSON key ordering');
$noticeCampaign=$campaignStore->createCampaign(['name'=>'Defaults qualification','campaign_type'=>'regular']);$noticeDraft=$campaignStore->campaign($noticeCampaign)['draft'];
audienceHttpExpect($noticeDraft['subject']==='Community news *|FNAME|*'&&$noticeDraft['from_name']==='Community team'&&$noticeDraft['from_email']==='sender@example.test','New drafts inherit subject and sender defaults');
audienceHttpExpect($campaignStore->subscriberNotifications()===[],'Enabling alerts does not replay historical changes');
// Isolate the individual-alert assertions from a real 23:11 Chicago slot change.
$noticeClock=time();
$campaignStore->write('INSERT INTO marketing_audience_notification_state(audience_id,generation,event_cursor,digest_day) VALUES (1,?,?,?) ON DUPLICATE KEY UPDATE generation=VALUES(generation),event_cursor=VALUES(event_cursor),digest_day=VALUES(digest_day)',
    [$noticePrefs['generation'],$noticePrefs['start_event'],gmdate('Y-m-d',audienceDailySummaryDue($noticeClock))]);
$noticePerson=$campaignStore->savePerson(['email'=>'notice-person@example.test','email_status'=>'non-subscribed']);
$campaignStore->event($noticePerson,'subscription_changed',['from'=>'non-subscribed','to'=>'subscribed']);
$campaignStore->event($noticePerson,'subscription_changed',['from'=>'subscribed','to'=>'unsubscribed']);
$campaignStore->event($noticePerson,'contact_added',['status'=>'subscribed','origin'=>'Import']);
$noticeBell=$campaignStore->subscriberNotifications();
audienceHttpExpect(count($noticeBell)===2&&array_column($noticeBell,'kind')===['unsubscribe','signup'],'Bell shows real changes and excludes imported snapshots');
$noticeSes=$campaignStore->one('SELECT * FROM marketing_ses_settings WHERE audience_id=1');
$campaignStore->write('UPDATE marketing_ses_settings SET enabled=1 WHERE audience_id=1');
$noticeQueued=queueAudienceChangeAlerts($conn,500,$noticeClock);
audienceHttpExpect($noticeQueued===2&&queueAudienceChangeAlerts($conn,500,$noticeClock)===0,'Individual alerts queue once despite repeated worker passes');
$noticeJobs=$campaignStore->all("SELECT * FROM marketing_service_mail WHERE kind='audience-alert' AND actor_id=? ORDER BY id",[$noticeUser]);
$noticeMessage=audienceJson(\Dnr\Security\ApplicationKey::open($noticeJobs[0]['payload_ciphertext']))['message'];
audienceChangeAlertReady($conn,$noticeMessage);
audienceHttpExpect($noticeMessage['email']===$noticeEmail&&!str_contains($noticeMessage['text'],'notice-person@example.test'),'Staff alert contains a scoped profile link without copying contact details');
$campaignStore->write('UPDATE users SET email_verified_at=NULL WHERE id=?',[$noticeUser]);
$noticeRejected=false;try{audienceChangeAlertReady($conn,$noticeMessage);}catch(DomainException){$noticeRejected=true;}
audienceHttpExpect($noticeRejected,'Dispatch rechecks staff verification');
$campaignStore->write('UPDATE users SET email_verified_at=UTC_TIMESTAMP() WHERE id=?',[$noticeUser]);
$clockTomorrow=(new DateTimeImmutable('@'.audienceDailySummaryDue($noticeClock)))->setTimezone(new DateTimeZone('America/Chicago'))->modify('+1 day')->getTimestamp();
// Noon on the previous UTC day is inside both this counter's UTC-day window
// and the next 23:11 Chicago summary window, including DST days.
$campaignStore->write('UPDATE marketing_contact_events SET created_at=? WHERE contact_id=?',[gmdate('Y-m-d',$clockTomorrow-86400).' 12:00:00',$noticePerson]);
$digest=audienceNotificationDigest($conn,1,$noticePrefs,$clockTomorrow);
audienceHttpExpect($digest===['signup'=>1,'unsubscribe'=>1],'Daily digest counts observed changes once and ignores imports');
audienceHttpExpect(queueAudienceChangeAlerts($conn,500,$clockTomorrow)===1&&queueAudienceChangeAlerts($conn,500,$clockTomorrow)===0,'One daily summary per staff recipient at the Chicago send time');
$noticeChanged=$noticeDefaults;$noticeChanged['signup_emails']='';$campaignStore->saveAudienceDefaults($noticeChanged,$noticeVersion());
$noticeRejected=false;try{audienceChangeAlertReady($conn,$noticeMessage);}catch(DomainException){$noticeRejected=true;}
audienceHttpExpect($noticeRejected,'Changing notification preferences revokes queued alerts');
$gated=$noticeSes;$gated['production_access']=0;
audienceHttpExpect(in_array('Request SES production access in the selected AWS Region.',audienceSesReasons($gated,$gated['from_email']),true),'Notification transport retains the production-access gate');

$staffOptOut = $campaignStore->savePerson([
    'email'=>'archive-staff-optout@example.test','email_status'=>'subscribed','consent_note'=>'Fixture consent',
]);
$staffProfile = 'audience.php?view=contact&id='.$staffOptOut;
$staffUnsubscribe = $editor($staffProfile, [
    'csrf_token'=>audienceHttpCsrf($editor($staffProfile)), 'action'=>'save_profile_section', 'section'=>'marketing',
    'id'=>$staffOptOut, 'version'=>$campaignStore->person($staffOptOut)['version'], 'email'=>'archive-staff-optout@example.test',
]);
$archivedStaff = $campaignStore->person($staffOptOut);
audienceHttpExpect($staffUnsubscribe['status']===302 && $archivedStaff['email_status']==='unsubscribed' && (bool)$archivedStaff['is_archived'],
    'Recording an opt-out in the profile archives the unsubscribed connection');

$disableArchive = $admin('audience.php?view=settings', array_replace($noticeChanged, [
    'version'=>$noticeVersion(), 'auto_archive_unsubscribed'=>'0',
]));
$savedAfterDisable = audienceJson($campaignStore->one('SELECT settings_json FROM marketing_audiences WHERE id=1')['settings_json']);
audienceHttpExpect($disableArchive['status']===302 && $savedAfterDisable['auto_archive_unsubscribed']===false
    && str_contains($admin('audience.php?view=settings')['body'], $archiveCheckbox.'>')
    && (bool)$campaignStore->person($staffOptOut)['is_archived'],
    'Clearing the checkbox saves false and retains earlier archives');
// Restore only this fixture's settings; queued alerts remain explicitly cancelled.
$campaignStore->write("UPDATE marketing_service_mail SET state='cancelled' WHERE kind='audience-alert'");
$campaignStore->write('UPDATE marketing_ses_settings SET enabled=? WHERE audience_id=1',[$noticeSes['enabled']]);
$campaignStore->write('UPDATE marketing_audiences SET settings_json=?,version=version+1 WHERE id=1',[$noticeAudience['settings_json']]);
// The application role can update this checkpoint, but cannot delete it.
$noticeRestoreState=$noticePriorState??['generation'=>str_repeat('0',32),'event_cursor'=>0,'digest_day'=>gmdate('Y-m-d',audienceDailySummaryDue(time()))];
$campaignStore->write('UPDATE marketing_audience_notification_state SET generation=?,event_cursor=?,digest_day=? WHERE audience_id=1',[$noticeRestoreState['generation'],$noticeRestoreState['event_cursor'],$noticeRestoreState['digest_day']]);
$campaignStore->write('UPDATE users SET email=?,email_verified_at=? WHERE id=?',[$noticeStaff['email'],$noticeStaff['email_verified_at'],$noticeUser]);
echo 'Audience defaults and notifications: '.($checks-$noticeStart)." checks passed; no external mail.\n";

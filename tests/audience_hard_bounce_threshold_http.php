<?php
// Reuse the signed provider fixtures without sending mail or affecting later checks.
(static function()use($campaignStore,$ses,$signSes,$fetch,$sesEvent,$makeReceiptRecipient,$admin):void{
    $settingsPage=$admin('audience.php?view=settings')['body'];
    audienceHttpExpect(str_contains($settingsPage,'<option value="1" selected>1 (Default)</option>'),
        'Audience Settings defaults to one hard bounce when no threshold has been saved');
    preg_match('/<select id="setting-hard-bounce-threshold"[^>]*>(.*?)<\/select>/s',$settingsPage,$thresholdSelect);
    preg_match_all('/<option value="(\d+)"/',$thresholdSelect[1]??'',$thresholdOptions);
    audienceHttpExpect($thresholdOptions[1]===['1','2','3','4','5'],
        'Audience Settings offers exactly one through five hard bounces');
    $rollback=new RuntimeException('Roll back hard bounce threshold fixtures');
    try {
        $campaignStore->transaction(static function()use($campaignStore,$ses,$signSes,$fetch,$sesEvent,$makeReceiptRecipient,$rollback):void{
            $newContact=static fn(string $label):int=>$campaignStore->savePerson([
                'email'=>'hard-bounce-'.$label.'@example.test','email_status'=>'subscribed','consent_note'=>'Test permission',
            ]);
            $receive=static function(array $receipt)use($campaignStore,$signSes,$fetch):void{
                $envelope=$signSes($receipt,'hard-bounce-'.bin2hex(random_bytes(12)));
                audienceHttpExpect(audienceSnsReceive($campaignStore,$envelope,$fetch)==='accepted','Verified outcome is recorded');
            };
            $makeOutcome=static function(int $id,int $sentAt,string $outcome='hard-bounce',string $lane='campaign',?int $eventAt=null)
                use($campaignStore,$ses,$sesEvent,$makeReceiptRecipient):array{
                $type=$outcome==='delivered'?'Delivery':'Bounce';
                $sent=gmdate('Y-m-d H:i:s',$sentAt);
                if ($lane==='campaign') {
                    $receipt=$sesEvent($makeReceiptRecipient($id,$sentAt),$type);
                } else {
                    $key=bin2hex(random_bytes(32));
                    $email=$campaignStore->person($id)['email'];
                    $campaignStore->write("INSERT INTO marketing_service_mail
                        (audience_id,contact_id,kind,operation_key,payload_ciphertext,message_id,state,next_attempt_at,delivery_started_at,expires_at,
                        ses_correlation,provider_account_id,provider_region,recipient_hash,provider_message_id)
                        VALUES (1,?,?,?,'',?,'accepted',?,?,UTC_TIMESTAMP(),?,?,?,?,?)",
                        [$id,$lane,$key,'<'.$key.'@example.test>',$sent,$sent,$key,$ses['aws_account_id'],$ses['region'],audienceDispatchEmailHash($email),$key]);
                    $receipt=['eventType'=>$type,'mail'=>['sendingAccountId'=>$ses['aws_account_id'],'messageId'=>$key,
                        'destination'=>[$email],'tags'=>['moed-receipt'=>[$key],'moed-account'=>[hash('sha256',currentAccountKey())]]]];
                }
                $receipt['mail']['timestamp']=gmdate('c',$sentAt);
                $receipt[$type==='Bounce'?'bounce':'delivery']=['timestamp'=>gmdate('c',$eventAt??$sentAt+1)];
                if ($type==='Bounce') $receipt['bounce']['bounceType']=$outcome==='hard-bounce'?'Permanent':'Transient';
                return $receipt;
            };
            $status=static fn(int $id):string=>$campaignStore->person($id)['email_status'];
            $streakNumbers=static fn(int $id):array=>array_column(
                $campaignStore->personActivity($id,'email_hard-bounce',0,0,true)['rows'],'hard_bounce_number');

            $campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_REMOVE(settings_json,'$.hard_bounce_threshold') WHERE id=1");
            $id=$newContact('default');
            $base=time()-200;
            $receive($makeOutcome($id,$base));
            audienceHttpExpect($status($id)==='cleaned'&&$streakNumbers($id)===[1],
                'The default cleans a subscribed address on its first permanent bounce');
            $id=$newContact('previous-inbox');
            $receive($makeOutcome($id,$base,'delivered','inbox'));
            $receive($makeOutcome($id,$base+10));
            $review=$campaignStore->cleanedAddressReviews($id)[$id]??null;
            audienceHttpExpect($review && $review['delivered_title']==='Inbox message','An authenticated Inbox delivery counts toward review');
            $campaignStore->write("UPDATE marketing_contacts SET email='different-address@example.test' WHERE id=?",[$id]);
            audienceHttpExpect(!$campaignStore->cleanedAddressReviews($id),'Delivery evidence for a previous address cannot flag its replacement');

            $campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.hard_bounce_threshold',5) WHERE id=1");
            $id=$newContact('maximum');
            foreach (['campaign','inbox','campaign','subscription-notice','inbox'] as $i=>$lane) {
                $receipt=$makeOutcome($id,$base+$i*5,lane:$lane);
                $receive($receipt);
                if ($i===3) $receive($receipt); // A different SNS ID for the same send.
                audienceHttpExpect($status($id)===($i===4?'cleaned':'subscribed'),'The saved maximum requires five distinct hard bounces across outbound mail');
                audienceHttpExpect($streakNumbers($id)===range($i+1,1),
                    'Activity numbers each distinct campaign and service mail bounce in the same streak');
            }

            $campaignStore->write("UPDATE marketing_audiences SET settings_json=JSON_SET(settings_json,'$.hard_bounce_threshold',3) WHERE id=1");
            $id=$newContact('streak');
            $receive($makeOutcome($id,$base));
            $receive($makeOutcome($id,$base+5));
            $receive($makeOutcome($id,$base+15,'delivered','inbox'));
            $receive($makeOutcome($id,$base+10,eventAt:$base+20));
            audienceHttpExpect($status($id)==='subscribed','A late bounce for an older send cannot cross a later delivery');
            $receive($makeOutcome($id,$base+25));
            $receive($makeOutcome($id,$base+30));
            $receive($makeOutcome($id,$base+35,'soft-bounce'));
            $receive($makeOutcome($id,$base+40));
            $receive($makeOutcome($id,$base+45));
            audienceHttpExpect($status($id)==='subscribed','A temporary bounce also breaks the streak');
            $receive($makeOutcome($id,$base+50));
            audienceHttpExpect($status($id)==='cleaned'&&array_slice($streakNumbers($id),0,5)===[3,2,1,2,1],
                'Changing the threshold applies to a new streak and Activity retains older streak numbers');

            $id=$newContact('changed-address');
            $original=$campaignStore->person($id)['email'];
            $receive($makeOutcome($id,$base));
            $oldReceipt=$makeOutcome($id,$base+5);
            $receive($oldReceipt);
            foreach (['new-'.$original,$original] as $email) {
                $campaignStore->saveProfileSection($id,(int)$campaignStore->person($id)['version'],'marketing',[
                    'email'=>$email,'email_consent'=>'1','consent_note'=>'Confirmed address change',
                ]);
            }
            $receive($oldReceipt);
            $receive($makeOutcome($id,time()+1));
            audienceHttpExpect($status($id)==='subscribed'&&$streakNumbers($id)===[1,2,1],
                'Switching back to an address starts a new streak and ignores old receipts');
            throw $rollback;
        },true);
    } catch (RuntimeException $error) {
        if ($error!==$rollback) throw $error;
    }
})();

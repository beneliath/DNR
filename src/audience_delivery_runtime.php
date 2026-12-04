<?php
declare(strict_types=1);
require_once __DIR__.'/audience_mail_budget.php';
require_once __DIR__.'/audience_engagement.php';
require_once __DIR__.'/audience_campaign_advanced.php';

const AUDIENCE_DELIVERY_OUTCOMES = ['delivered','soft-bounce','hard-bounce','rejected','complaint'];

function audienceTestRecipients(string $input):array
{
    $emails=[];foreach(preg_split('/[,;\s]+/',trim($input))?:[]as$email){$email=strtolower(trim($email));if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254)throw new InvalidArgumentException('Enter valid test email addresses, separated by commas.');$emails[]=$email;}
    $emails=array_values(array_unique($emails));if(!$emails||count($emails)>10)throw new InvalidArgumentException('Send a test to between 1 and 10 addresses.');return $emails;
}
function audienceExperimentVariants(array $draft):array
{
    $base=['subject'=>$draft['subject'],'from_name'=>$draft['from_name'],'design'=>$draft['design']??null,'local'=>null,'content'=>0];
    if(empty($draft['experiment']))return [$base];
    $saved=$draft['experiment'];
    $experiment=audienceCampaignExperiment(['variables'=>$saved['variables']??[],'test_percent'=>$saved['percent']??100,'test_hours'=>$saved['hours']??4,'winner'=>$saved['winner']??'clicks'],$saved['kind']??'ab');
    $key=array_key_first($experiment['variables']);$variants=[];
    foreach($experiment['variables'][$key]as$i=>$value){$copy=$base;switch($key){case 'subject':$copy['subject']=$value;break;case 'from':$copy['from_name']=$value;break;case 'content':$copy['content']=$i;$copy['design']=$i?($draft['design_variants'][$i]??$draft['design']):$draft['design'];break;case 'time':$copy['local']=$value;break;}$variants[]=$copy;}
    return $variants;
}
function audienceLocalSendTime(string $local,string $zone):string
{
    return (new DateTimeImmutable($local,new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
/** UTC deadlines for the confirmed wall time, including zones with no current subscribers. */
function audienceTimewarpTimes(array $send):array
{
    $times=[];
    foreach(DateTimeZone::listIdentifiers()as$zone)$times[$zone]=audienceLocalSendTime($send['local'],$zone);
    return $times;
}
function audienceRecipientDue(array $send,string $zone,?int $now=null):string
{
    if(($send['mode']??'')!=='schedule'||($send['delivery']??'specific')!=='timewarp')return audienceDispatchDue($send,$now);
    $now??=time();if(strtotime(($send['utc']??'').' UTC')<$now+86400)throw new InvalidArgumentException('Schedule Timewarp at least 24 hours ahead.');
    // Per-recipient DST gaps move forward to the first valid local instant; repeated hours use PHP's first occurrence once.
    $due=audienceLocalSendTime($send['local'],in_array($zone,DateTimeZone::listIdentifiers(),true)?$zone:$send['timezone']);
    if(strtotime($due.' UTC')<$now+300)throw new InvalidArgumentException('A recipient’s local send time is too soon. Choose a later date.');
    return $due;
}
/** Personal instructions belong in both alternatives of a test email. */
function audienceTestEmailInstructions(array $message,string $instructions):array
{
    if(trim($instructions)==='')return $message;
    $message['text']=$instructions."\n\n".$message['text'];
    if($message['html']!==null){
        $note='<div style="max-width:600px;margin:16px auto;padding:16px;background:#fff7df;color:#21262a;font-family:Arial,sans-serif;font-size:16px;line-height:1.5;text-align:left"><strong>Test email message</strong><div>'.nl2br(htmlspecialchars($instructions,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</div></div>';
        $html=preg_replace_callback('/<body\b[^>]*>/i',static fn($match)=>$match[0].$note,$message['html'],1,$count);
        $message['html']=$count?$html:$note.$message['html'];
    }
    return $message;
}
function audienceClickTracker(array $snapshot, string $token): ?Closure
{
    if (empty($snapshot['tracking_key']) || !empty($snapshot['test'])) return null;
    $base = $snapshot['base'];
    $key = $snapshot['tracking_key'];
    return static function (string $url) use ($base, $key, $token): string {
        if (strlen($url) > 2048 || !preg_match('~^https?://~i', $url) || str_starts_with($url, $base.'/audience_')) return $url;
        $encoded = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        return $base.'/audience_track.php?'.http_build_query(['token'=>$token, 'url'=>$encoded, 'sig'=>hash_hmac('sha256', $encoded, $key)]);
    };
}

/** In authored text, angle brackets delimit an exact URL. Bare links can end a sentence. */
function audienceTrackPlainTextLinks(string $text, Closure $link): string
{
    return preg_replace_callback('~<(https?://[^\s<>]+)>|https?://[^\s<>"“”‘’]+~iu', static function (array $match) use ($link): string {
        if (isset($match[1])) return '<'.$link($match[1]).'>';
        $candidate = $match[0];
        $length = strlen($candidate);
        $pairs = [')'=>'(', ']'=>'[', '}'=>'{'];
        $unmatched = [];
        while ($length > 0) {
            $last = $candidate[$length - 1];
            if (!str_contains(".,;:!?'", $last)) {
                if (!isset($pairs[$last])) break;
                $unmatched[$last] ??= substr_count($candidate, $last) - substr_count($candidate, $pairs[$last]);
                if ($unmatched[$last] <= 0) break;
                --$unmatched[$last];
            }
            --$length;
        }
        return $link(substr($candidate, 0, $length)).substr($candidate, $length);
    }, $text) ?? $text;
}

function audienceTrackMessage(array $snapshot,string $html,string $text,string $token):array
{
    $link = audienceClickTracker($snapshot, $token);
    if ($link === null) return [$html, $text];
    $base=$snapshot['base'];$key=$snapshot['tracking_key'];$tracking=$snapshot['draft']['tracking']??[];
    if(!empty($tracking['clicks']))$html=preg_replace_callback('~href="(https?://[^"]+)"~i',static fn($m)=>'href="'.htmlspecialchars($link(html_entity_decode($m[1],ENT_QUOTES,'UTF-8')),ENT_QUOTES,'UTF-8').'"',$html);
    if(!empty($tracking['plain_clicks']))$text=audienceTrackPlainTextLinks($text, $link);
    if(!empty($tracking['opens'])){$pixel='<img src="'.htmlspecialchars($base.'/audience_track.php?'.http_build_query(['token'=>$token,'open'=>'1','sig'=>hash_hmac('sha256','open',$key)]),ENT_QUOTES,'UTF-8').'" width="1" height="1" alt="" style="display:block;border:0">';$html=str_contains($html,'</body>')?str_replace('</body>',$pixel.'</body>',$html):$html.$pixel;}
    return [$html,$text];
}
/** Delivery receipts describe the outcome; the queue state continues to control retries. */
function audienceServiceMailStatus(array $mail,array $events):array
{
    $labels=['send'=>'Accepted','delay'=>'Delayed','delivered'=>'Delivered','soft-bounce'=>'Bounced','hard-bounce'=>'Bounced','rejected'=>'Rejected','complaint'=>'Complaint'];
    $rank=['send'=>0,'delay'=>1,'delivered'=>2,'soft-bounce'=>3,'hard-bounce'=>4,'rejected'=>5,'complaint'=>6];
    $chosen=null;$order=null;
    foreach($events as$event){
        $type=$event['event_type'];if(!isset($labels[$type]))continue;
        // Late Send/Delay notifications cannot replace a final delivery outcome.
        // Provider time, rather than callback arrival order, decides between outcomes.
        $candidate=[$rank[$type]>=2?1:0,$event['event_at'],$rank[$type]];
        if($order===null||$candidate>$order){$chosen=$event;$order=$candidate;}
    }
    $detail=(string)($mail['error_message']??'');
    if(!$chosen){
        $detail=$detail?:match($mail['state']){
            'accepted'=>'The sending service accepted the email. No delivery confirmation is recorded.',
            'queued'=>'Next attempt: '.formatUserTimestamp($mail['next_attempt_at'],'Y-m-d H:i:s'),
            'processing'=>'The email is being submitted to the sending service.',
            'development'=>'Recorded in development mode; no email was sent.',
            'failed'=>'The email could not be sent.',
            'uncertain'=>'Acceptance is unconfirmed. This email will not be resent automatically.',
            'cancelled'=>'This email request was cancelled.',
            default=>'No delivery details are recorded.',
        };
        return ['label'=>\Dnr\Domain\ReferenceData::label($mail['state']),'event_at'=>null,'detail'=>$detail];
    }
    $detail=match($chosen['event_type']){
        'send'=>'SES accepted the email; delivery is not yet confirmed.',
        'delivered'=>'The recipient’s mail server accepted the email. Inbox placement is not confirmed.',
        'hard-bounce'=>'The recipient’s mail server permanently rejected the email.',
        'soft-bounce'=>'SES reported an unsuccessful delivery due to a temporary issue.',
        'delay'=>'Delivery is delayed; SES is still attempting delivery.',
        'rejected'=>'SES rejected the email before delivery.',
        'complaint'=>'The recipient reported the email as spam.',
        default=>'',
    };
    return ['label'=>$labels[$chosen['event_type']],'event_at'=>$chosen['event_at'],'detail'=>$detail];
}
trait AudienceDeliveryRuntime
{
    public function serviceMailActivity(int $size=25,int $offset=0):array
    {
        $size=audiencePageSize(['per_page'=>$size]);$offset=max(0,$offset);
        $rows=$this->all('SELECT id,kind,actor_label,state,attempts,next_attempt_at,error_message,created_at FROM marketing_service_mail WHERE audience_id=? ORDER BY id DESC LIMIT ? OFFSET ?',[$this->audienceId,$size,$offset]);
        $events=[];
        if($rows&&$this->inboxAvailable())foreach($this->all('SELECT service_mail_id,event_type,event_at FROM marketing_inbox_delivery_events WHERE audience_id=? AND service_mail_id IN ('.implode(',',array_fill(0,count($rows),'?')).') ORDER BY event_at,id',[$this->audienceId,...array_column($rows,'id')])as$event)$events[$event['service_mail_id']][]=$event;
        foreach($rows as&$row){
            $row['recipient']='';
            // Read one frozen email at a time so large designs never all live in memory.
            $sealed=$this->one('SELECT payload_ciphertext FROM marketing_service_mail WHERE audience_id=? AND id=?',[$this->audienceId,$row['id']])['payload_ciphertext']??'';
            if($sealed!=='')try{
                $payload=json_decode(\Dnr\Security\ApplicationKey::open($sealed),true,64,JSON_THROW_ON_ERROR);
                $row['recipient']=(string)($payload['message']['email']??'');
            }catch(Throwable){/* Older or retired payloads must not hide the retained receipt. */}
            unset($sealed,$payload);
            $row['delivery_events']=$events[$row['id']]??[];
            $row['delivery_status']=audienceServiceMailStatus($row,$row['delivery_events']);
        }unset($row);
        return $rows;
    }
    public function deliveryRuntimeAvailable():bool{return audienceMailPolicyAvailable($this->db);}
    public function deliveryPolicy():array{return $this->one('SELECT * FROM marketing_delivery_policy WHERE audience_id=?',[$this->audienceId])??[];}
    public function saveDeliveryPolicy(int $version,array $input):void
    {
        $p=audienceMailPolicyInput($input);$this->write('UPDATE marketing_delivery_policy SET bulk_approved=?,hourly_budget=?,daily_budget=?,hourly_reserve=?,daily_reserve=?,interval_seconds=?,version=version+1 WHERE audience_id=? AND version=?',[$p['bulk_approved'],$p['hourly_budget'],$p['daily_budget'],$p['hourly_reserve'],$p['daily_reserve'],$p['interval_seconds'],$this->audienceId,$version]);if($this->db->affected_rows!==1)throw new InvalidArgumentException('Delivery settings changed. Reload before saving.');
    }
    public function rotateDeliveryEventKey(int $version):void
    {
        $this->write('UPDATE marketing_delivery_policy SET event_key_ciphertext=?,version=version+1 WHERE audience_id=? AND version=?',[\Dnr\Security\ApplicationKey::seal(bin2hex(random_bytes(32))),$this->audienceId,$version]);if($this->db->affected_rows!==1)throw new InvalidArgumentException('Delivery settings changed. Reload before replacing the event key.');
    }
    public function queueCampaignTest(int $id,int $version,array $input,array $audience,string $base,string $kind='campaign',int $variant=0):int
    {
        $emails=audienceTestRecipients(audienceText($input,'test_recipients',3000));$key=audienceText($input,'request_key',64);if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new InvalidArgumentException('Reload the test-email dialog.');
        return $this->transaction(function()use($id,$version,$input,$audience,$base,$emails,$key,$kind,$variant){
            $row=$kind==='template'?$this->emailTemplate($id):$this->campaign($id,true);if($kind!=='template'&&(!empty($row['draft']['experiment'])||!empty($row['draft']['design_variants'])))throw new InvalidArgumentException('A/B testing is not available in MessageMonkey.');if((int)$row['version']!==$version)throw new InvalidArgumentException('This email changed. Reload before sending a test.');
            if(!$this->sesAvailable())throw new InvalidArgumentException('Configure SES in Email delivery first.');
            if($kind==='template'){$draft=['design'=>$row['design'],'subject'=>audienceText($input,'test_subject',200)?:$row['name'],'from_email'=>audienceText($input,'test_from',254),'from_name'=>'MOED MessageMonkey'];$row['campaign_type']='regular';}else{$draft=$row['draft'];if($variant>0)$draft['design']=$this->campaignDesign($row,$variant);}$ready=$this->sendingReadiness($draft['from_email']??'',audienceJson($audience['settings_json']),true);if(!$ready['ready'])throw new InvalidArgumentException(implode(' ',$ready['reasons']));
            if(trim((string)($draft['subject']??''))==='')throw new InvalidArgumentException('Add a subject line before sending a test.');
            if($row['campaign_type']==='plain-text'?empty($draft['text']):empty($draft['design']))throw new InvalidArgumentException('Add email content before sending a test.');
            $recent=(int)$this->one("SELECT COUNT(*) n FROM marketing_service_mail WHERE audience_id=? AND actor_id=? AND kind='test' AND created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)",[$this->audienceId,$this->actorId])['n'];
            $operations=[];foreach($emails as$email)$operations[$email]=hash('sha256',$this->actorId.':'.$kind.':'.$id.':'.$version.':'.$key.':'.$email);$existing=(int)$this->one('SELECT COUNT(*) n FROM marketing_service_mail WHERE audience_id=? AND operation_key IN ('.implode(',',array_fill(0,count($operations),'?')).')',[$this->audienceId,...array_values($operations)])['n'];
            if($recent+count($emails)-$existing>50)throw new InvalidArgumentException('Wait before sending more tests. Each editor can queue 50 test recipients per hour.');
            foreach($emails as$email){$operation=$operations[$email];$snapshot=['ses'=>audienceSesBinding($this->sesSettings()),'draft'=>$draft,'type'=>$row['campaign_type'],'base'=>audienceDispatchBase($base),'identity'=>$this->designRecipientContext(0,$audience),'asset_key'=>$operation,'test'=>true];$context=['EMAIL'=>$email,'FNAME'=>'Test','LNAME'=>'Recipient'];foreach($this->fields()as$f)$context[$f['merge_tag']]=$f['default_value'];$message=audienceDispatchMessage($snapshot,$context,str_repeat('0',64),'<test-'.substr($operation,0,40).'@message-monkey.invalid>');$message['subject']='[Test] '.$message['subject'];$message=audienceTestEmailInstructions($message,audienceText($input,'test_instructions',1000));$payload=['snapshot'=>$snapshot,'message'=>$message];
                $this->write("INSERT IGNORE INTO marketing_service_mail(audience_id,kind,actor_id,actor_label,operation_key,payload_ciphertext,message_id,next_attempt_at,expires_at) VALUES (?,'test',?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR))",[$this->audienceId,$this->actorId,$this->actorLabel,$operation,\Dnr\Security\ApplicationKey::seal(json_encode($payload,JSON_THROW_ON_ERROR)),$message['message_id']]);
            }return count($emails);
        });
    }

    public function campaignRuntimeOperation(int $id,int $version,string $operation,string $winner=''):void
    {
        if($operation==='winner')throw new InvalidArgumentException('A/B testing is not available in MessageMonkey.');
        require_once __DIR__.'/audience_delivery_lifecycle.php';
        $lock=audienceDispatchLock($this->db,$this->audienceId,$id);
        try{
            $this->campaign($id);$job=$this->campaignDelivery($id);
            if(!$job||(int)$job['version']!==$version)throw new InvalidArgumentException('Delivery changed. Reload before continuing.');
            if($operation==='winner'){
                if(!in_array($job['state'],['scheduled','sending','completed'],true)||!$job['experiment_due_at']||$job['winner_key']!==null)throw new InvalidArgumentException('This test cannot select a winner now.');
                if((int)$this->one("SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE delivery_id=? AND phase='test' AND state IN ('queued','processing')",[$job['id']])['n'])throw new InvalidArgumentException('Wait until every test message has finished processing.');
                audienceChooseWinner($this->db,(int)$job['id'],$winner);
            }elseif($operation==='cancel-resend'){
                if(!$job['resend_due_at']||$job['resend_created_at'])throw new InvalidArgumentException('The automatic resend has already started or was cancelled.');
                $this->write('UPDATE marketing_campaign_deliveries SET resend_created_at=UTC_TIMESTAMP(),version=version+1 WHERE audience_id=? AND id=?',[$this->audienceId,$job['id']]);
            }else throw new InvalidArgumentException('Unknown delivery operation.');
        }finally{$this->db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
    public function deliveryReport(int $delivery,bool $testOnly=false):array
    {
        $phase=$testOnly?" AND r.phase='test'":"";
        $columns=audienceEngagementColumns();
        $metrics=['opens','clicks','total_opens','total_clicks','delivered','bounced','failed','complaints','receipt','detected_bot','unsubscribed','delayed','rejected'];
        $sums=implode(',',array_map(static fn($key)=>"SUM(IF(state='accepted',`$key`,0)) `$key`",$metrics));
        return $this->all("SELECT variant_key,COUNT(*) messages,SUM(state='accepted') accepted,$sums FROM (
            SELECT r.id,r.variant_key,r.state,$columns,
            COALESCE(MAX(e.event_type='delay' AND e.source='provider'),0) AS `delayed`,
            EXISTS(SELECT 1 FROM marketing_contact_events ce WHERE ce.contact_id=r.contact_id AND ce.event_type='status' AND JSON_UNQUOTE(JSON_EXTRACT(ce.details_json,'$.to'))='unsubscribed' AND JSON_UNQUOTE(JSON_EXTRACT(ce.details_json,'$.recipient_id'))=CAST(r.id AS CHAR)) unsubscribed
            FROM marketing_campaign_recipients r LEFT JOIN marketing_message_events e ON e.recipient_id=r.id AND e.audience_id=r.audience_id AND e.event_at<=UTC_TIMESTAMP()
            WHERE r.audience_id=? AND r.delivery_id=? $phase GROUP BY r.id
        ) observations GROUP BY variant_key ORDER BY variant_key",[$this->audienceId,$delivery]);
    }
    /** The recipient is resolved by the public route's validated token. */
    public function unsubscribeCampaignRecipient(array $recipient, array $interactionLocation = []): void
    {
        $this->transaction(function () use ($recipient, $interactionLocation): void {
            // Lock the contact before touching the opt-out, as consent confirmation does.
            $person = $this->one('SELECT id,email,email_status FROM marketing_contacts
                WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE', [$this->audienceId, $recipient['contact_id']]);
            $this->write('INSERT IGNORE INTO marketing_email_optouts (audience_id,email_hash) VALUES (?,?)',
                [$this->audienceId, $recipient['email_hash']]);
            if (!$person || !hash_equals($recipient['email_hash'], audienceDispatchEmailHash($person['email']))
                || !in_array($person['email_status'], ['subscribed','pending','non-subscribed'], true)) return;

            $id = (int)$person['id'];
            $this->write("UPDATE marketing_contacts SET email_status='unsubscribed',version=version+1 WHERE audience_id=? AND id=?",
                [$this->audienceId, $id]);
            $details = ['from'=>$person['email_status'], 'to'=>'unsubscribed', 'source'=>'Campaign unsubscribe',
                'recipient_id'=>(int)$recipient['id'], 'delivery_id'=>(int)$recipient['delivery_id']];
            if ($interactionLocation) $details['interaction_location'] = $interactionLocation;
            $this->write("INSERT INTO marketing_contact_events (contact_id,actor_user_id,actor_label,actor_type,event_type,details_json)
                VALUES (?,NULL,'Email recipient','recipient','status',?)", [$id, json_encode($details, JSON_THROW_ON_ERROR)]);
            $this->archiveOnUnsubscribe($id, $person['email_status'], 'unsubscribed');
        });
    }

    public function requestSubscriptionConfirmation(int $personId,string $base,array $collection=[]):void
    {
        // The contact row serializes its confirmations. READ COMMITTED lets other contacts
        // insert challenges while this transaction retires the previous token for this contact.
        $this->transaction(function()use($personId,$base,$collection){
            $ses=$this->sesSettings();if(audienceSesReasons($ses,$ses['from_email']??''))throw new InvalidArgumentException('Configure SES in Email delivery before requesting a confirmation.');
            $person=$this->person($personId,true);$context=$collection?$this->collectionConversionContext($collection):[];if(($person['is_archived']&&!$context)||$person['email_status']==='cleaned')throw new InvalidArgumentException('This address is not eligible for a subscription confirmation.');
            $recent=(int)$this->one('SELECT COUNT(*) n FROM marketing_consent_challenges WHERE audience_id=? AND contact_id=? AND created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)',[$this->audienceId,$personId])['n'];if($recent>=3)throw new AudienceRateLimitException('confirmation_limit','A confirmation has already been requested. Check your inbox or try again tomorrow.');
            $last=$this->one('SELECT created_at FROM marketing_consent_challenges WHERE audience_id=? AND contact_id=? ORDER BY id DESC LIMIT 1',[$this->audienceId,$personId]);if($last&&strtotime($last['created_at'].' UTC')>time()-60)throw new AudienceRateLimitException('confirmation_wait','Wait one minute before requesting another confirmation.');
            $audience=$this->one('SELECT name,settings_json FROM marketing_audiences WHERE id=?',[$this->audienceId]);
            $organization=audienceBrandIdentity(audienceJson($audience['settings_json']),(string)$audience['name'])['LIST:COMPANY'];
            $token=bin2hex(random_bytes(32));$operation=hash('sha256',$token);$url=audienceDispatchBase($base).'/audience_subscription.php?confirm='.$token;$message=['email'=>$person['email'],'subject'=>'Confirm your email subscription','text'=>"Confirm that you want to receive emails from {$organization}:\n\n".$url."\n\nThis link expires in 24 hours. Nothing changes until you confirm. If you did not request this, ignore this email.",'html'=>null,'from_name'=>'MOED MessageMonkey','from_email'=>$ses['from_email'],'ses_binding'=>audienceSesBinding($ses),'to_name'=>'','message_id'=>'<confirm-'.substr($operation,0,40).'@message-monkey.invalid>'];
            $this->write("INSERT INTO marketing_service_mail(audience_id,contact_id,kind,operation_key,payload_ciphertext,message_id,next_attempt_at,expires_at) VALUES (?,?,'confirmation',?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR))",[$this->audienceId,$personId,$operation,\Dnr\Security\ApplicationKey::seal(json_encode(['message'=>$message],JSON_THROW_ON_ERROR)),$message['message_id']]);$mail=(int)$this->db->insert_id;
            $this->write('UPDATE marketing_consent_challenges SET used_at=UTC_TIMESTAMP() WHERE audience_id=? AND contact_id=? AND used_at IS NULL',[$this->audienceId,$personId]);
            $this->write('INSERT INTO marketing_consent_challenges(audience_id,contact_id,email_hash,token_hash,service_mail_id,expires_at) VALUES (?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR))',[$this->audienceId,$personId,audienceDispatchEmailHash($person['email']),hash('sha256',$token),$mail]);
            $challengeId=(int)$this->db->insert_id;
            // Bind pending signup additions to this contact and challenge, outside the email body.
            if($collection){
                $context['challenge_id']=$challengeId;
                if($person['is_archived'])$context['archive_event_id']=audienceLatestArchiveEvent($this->db,$this->audienceId,$personId);
                if(isset($collection['profile'])||isset($collection['memberships']))$context['profile_ciphertext']=\Dnr\Security\ApplicationKey::seal(json_encode(['audience'=>$this->audienceId,'contact'=>$personId,'challenge'=>$challengeId,'email_hash'=>audienceDispatchEmailHash($person['email']),'profile'=>$collection['profile']??[],'memberships'=>$collection['memberships']??[]],JSON_THROW_ON_ERROR));
                $this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json) VALUES (?,NULL,'Signup form','recipient','collection-confirmation',?)",[$personId,json_encode($context,JSON_THROW_ON_ERROR)]);
            }
        }, readCommitted: true);
    }
    public function confirmSubscription(string $token,array $interactionLocation=[]):bool
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
        return $this->transaction(function()use($token,$interactionLocation){
            $challenge=$this->one("SELECT q.*,m.state mail_state FROM marketing_consent_challenges q JOIN marketing_service_mail m ON m.id=q.service_mail_id AND m.audience_id=q.audience_id AND m.contact_id=q.contact_id WHERE q.audience_id=? AND q.token_hash=? FOR UPDATE",[$this->audienceId,hash('sha256',$token)]);
            if(!$challenge||$challenge['used_at']||strtotime($challenge['expires_at'].' UTC')<=time()||$challenge['mail_state']!=='accepted')return false;
            $person=$this->one('SELECT * FROM marketing_contacts WHERE audience_id=? AND id=? FOR UPDATE',[$this->audienceId,(int)$challenge['contact_id']]);
            if(!$person||$person['deleted_at']||$person['email_status']==='cleaned'||!hash_equals($challenge['email_hash'],audienceDispatchEmailHash($person['email'])))return false;
            $attribution=$this->one("SELECT id,details_json,created_at FROM marketing_contact_events WHERE contact_id=? AND event_type='collection-confirmation' AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.challenge_id'))=? ORDER BY id DESC LIMIT 1",[$person['id'],(string)$challenge['id']]);
            $deleted=$this->one('SELECT deleted_at FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=? FOR SHARE',[$this->audienceId,$challenge['email_hash']]);
            // A pre-deletion token or an administrator's confirmation request cannot lift suppression.
            if($deleted&&(!$attribution||$person['created_at']<$deleted['deleted_at']||$challenge['created_at']<$deleted['deleted_at']||$attribution['created_at']<$deleted['deleted_at']))return false;
            $context=$attribution?audienceJson($attribution['details_json']):[];
            if(!audienceConfirmationArchiveAllowed($this->db,$this->audienceId,$person,(int)$challenge['id'],$context))return false;
            $memberships=null;
            if(isset($context['profile_ciphertext'])){
                try{$pending=json_decode(\Dnr\Security\ApplicationKey::open($context['profile_ciphertext']),true,64,JSON_THROW_ON_ERROR);}catch(Throwable){return false;}
                if(($pending['audience']??null)!==$this->audienceId||($pending['contact']??null)!==(int)$person['id']||($pending['challenge']??null)!==(int)$challenge['id']||!hash_equals($challenge['email_hash'],$pending['email_hash']??'')||!is_array($pending['profile']??null))return false;
                if(isset($pending['memberships'])&&!is_array($pending['memberships']))return false;
                $memberships=$pending['memberships']??null;
                $profile=audienceCollectionProfileAdditions($person,$pending['profile'],$this->fields());
                if($profile['changed_fields']){
                    $this->write('UPDATE marketing_contacts SET first_name=?,last_name=?,custom_json=? WHERE audience_id=? AND id=?',[$profile['first_name'],$profile['last_name'],json_encode((object)$profile['custom'],JSON_THROW_ON_ERROR),$this->audienceId,$person['id']]);
                    $this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json) VALUES (?,NULL,'Email recipient','recipient','contact_updated',?)",[$person['id'],json_encode(['changed_fields'=>$profile['changed_fields'],'origin'=>'Confirmed signup form','resource_id'=>$context['resource_id'],'challenge_id'=>(int)$challenge['id']],JSON_THROW_ON_ERROR)]);
                }
                $this->write("UPDATE marketing_contact_events SET details_json=JSON_REMOVE(details_json,'$.profile_ciphertext') WHERE id=?",[$attribution['id']]);
            }
            if($memberships===null&&$attribution){
                // Links issued before membership staging still use their original published tags.
                $revision=$this->one('SELECT document_json FROM marketing_collection_revisions WHERE audience_id=? AND resource_id=? AND id=?',[$this->audienceId,(int)($context['resource_id']??0),(int)($context['revision_id']??0)]);
                $memberships=['tag_ids'=>$revision?(audienceJson($revision['document_json'])['tag_ids']??[]):[]];
            }
            if($person['email_status']!=='subscribed')$this->activatePendingSignupTags((int)$person['id']);
            if($memberships!==null)$this->applyCollectionSignupMemberships((int)$person['id'],$memberships,$context);
            $this->write("UPDATE marketing_contacts SET email_status='subscribed',is_archived=0,version=version+1 WHERE audience_id=? AND id=?",[$this->audienceId,$person['id']]);$this->write('DELETE FROM marketing_email_optouts WHERE audience_id=? AND email_hash=?',[$this->audienceId,$challenge['email_hash']]);$this->write('UPDATE marketing_consent_challenges SET used_at=UTC_TIMESTAMP() WHERE id=?',[$challenge['id']]);
            if($person['is_archived'])$this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json) VALUES (?,NULL,'Email recipient','recipient','contact_restored',?)",[$person['id'],json_encode(['source'=>'Confirmed signup form','resource_id'=>$context['resource_id'],'challenge_id'=>(int)$challenge['id']],JSON_THROW_ON_ERROR)]);
            $details=['from'=>$person['email_status'],'to'=>'subscribed','source'=>'Delivered single-use confirmation'];
            if($deleted)$details['resubscribed_email_hash']=$challenge['email_hash'];
            if($interactionLocation)$details['interaction_location']=$interactionLocation;
            $this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json) VALUES (?,NULL,'Email recipient','recipient','subscription-confirmed',?)",[$person['id'],json_encode($details,JSON_THROW_ON_ERROR)]);
            if(($person['is_archived']||$person['email_status']!=='subscribed')&&$attribution&&$this->collectionAvailable()){
                $context=audienceJson($attribution['details_json']);
                // Deleting a form must not invalidate an already delivered opt-in confirmation.
                if($this->one('SELECT id FROM marketing_collection_resources WHERE audience_id=? AND id=? FOR UPDATE',[$this->audienceId,(int)($context['resource_id']??0)]))$this->recordCollectionConversion((int)$person['id'],$context,'double');
            }
            return true;
        });
    }
    public function savePublicPreferences(int $personId,int $version,array $input,?array $scope=null,array $interactionLocation=[]):void
    {
        $this->transaction(function()use($personId,$version,$input,$scope,$interactionLocation){
            $person=$this->person($personId,true);if($person['is_archived'])throw new InvalidArgumentException('These preferences are unavailable.');if((int)$person['version']!==$version)throw new InvalidArgumentException('Your preferences changed. Reload before saving.');
            $custom=$person['custom'];$values=is_array($input['custom']??null)?$input['custom']:[];
            foreach($this->fields()as$f)if($f['is_public']&&($scope===null||in_array('custom:'.$f['id'],$scope['fields'],true))){
                if(isset($scope['required']))$f['required']=in_array('custom:'.$f['id'],$scope['required'],true);
                $custom[$f['id']]=audienceCollectionFieldValue($f,$values[$f['id']]??'');
            }
            $public=[];$groups=[];foreach($this->groups()as$g)if($g['display_type']!=='hidden'&&($scope===null||in_array((int)$g['id'],$scope['group_ids'],true))){foreach($g['options']as$o)$public[]=(int)$o['id'];$groups[]=$g;}
            $chosen=audienceIds([...(array)($input['group_ids']??[]),...array_filter((array)($input['group_pick']??[]))]);if(array_diff($chosen,$public))throw new InvalidArgumentException('Choose valid interests.');
            foreach($groups as$g)if(in_array($g['display_type'],['radio','dropdown'],true)&&count(array_intersect($chosen,array_column($g['options'],'id')))>1)throw new InvalidArgumentException('Choose one interest for '.$g['name'].'.');
            if($scope!==null){foreach(['first_name','last_name']as$key)if(!in_array($key,$scope['fields'],true))$input[$key]=$person[$key];$input['timezone']=$person['timezone'];}
            $zone=audienceText($input,'timezone',80);if($zone!==''&&!in_array($zone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Choose a valid time zone.');
            $this->write('UPDATE marketing_contacts SET first_name=?,last_name=?,custom_json=?,timezone=?,version=version+1 WHERE audience_id=? AND id=?',[audienceText($input,'first_name',100),audienceText($input,'last_name',100),json_encode((object)$custom,JSON_THROW_ON_ERROR),$zone,$this->audienceId,$personId]);
            foreach($public as$option)$this->write('DELETE FROM marketing_contact_groups WHERE contact_id=? AND option_id=?',[$personId,$option]);foreach($chosen as$option)$this->write('INSERT INTO marketing_contact_groups(contact_id,option_id) VALUES (?,?)',[$personId,$option]);
            $changed=[];foreach(['first_name','last_name']as$key)if($person[$key]!==audienceText($input,$key,100))$changed[]=$key;if($person['timezone']!==$zone)$changed[]='timezone';foreach($custom as$key=>$value)if(($person['custom'][$key]??'')!==$value)$changed[]=(string)$key;
            $this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json) VALUES (?,NULL,'Email recipient','recipient','preferences',?)",[$personId,json_encode(['source'=>'Private email preferences','changed_fields'=>$changed]+($interactionLocation?['interaction_location'=>$interactionLocation]:[]),JSON_THROW_ON_ERROR)]);
            $beforeGroups=$person['group_ids'];$afterGroups=$this->person($personId)['group_ids'];if($beforeGroups!==$afterGroups)$this->event($personId,'groups_changed',['added'=>array_values(array_diff($afterGroups,$beforeGroups)),'removed'=>array_values(array_diff($beforeGroups,$afterGroups))]);
        });
    }
    public function recordDeliveryEvent(int $recipientId,string $type,string $key,string $source,string $at,array $details=[]):bool
    {
        if(!in_array($type,['open','click','delivered','soft-bounce','hard-bounce','complaint','send','delay','rejected'],true)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!in_array($source,['browser','provider'],true))throw new InvalidArgumentException('Invalid delivery event.');
        return $this->transaction(function()use($recipientId,$type,$key,$source,$at,$details){
            $recipient=$this->one('SELECT * FROM marketing_campaign_recipients WHERE audience_id=? AND id=? FOR UPDATE',[$this->audienceId,$recipientId]);if(!$recipient)throw new InvalidArgumentException('This recipient is unavailable.');
            if($source==='browser'&&!in_array($type,['open','click'],true))throw new InvalidArgumentException('Only a verified provider can record delivery or suppression events.');
            $person=null;
            if(isset($details['bounce'])||in_array($type,AUDIENCE_DELIVERY_OUTCOMES,true)){
                $person=$this->one('SELECT id,email,email_status FROM marketing_contacts WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE',[$this->audienceId,$recipient['contact_id']]);
                // Diagnostics can contain an address. Late receipts must not undo deletion redaction.
                if(!$person)unset($details['bounce']);
            }
            $this->write('INSERT IGNORE INTO marketing_message_events(audience_id,recipient_id,event_type,event_key,source,event_at,details_json) VALUES (?,?,?,?,?,?,?)',[$this->audienceId,$recipientId,$type,$key,$source,$at,json_encode($details,JSON_THROW_ON_ERROR)]);$inserted=(int)$this->one('SELECT ROW_COUNT() n')['n']===1;if(!$inserted)return false;
            $this->applyDeliverySuppression($person,$recipient['email_hash'],$recipient['delivery_started_at'],$type,$at,$details);
            return true;
        });
    }

    /** Apply a recorded outcome while holding the matching connection's row lock. */
    public function applyDeliverySuppression(?array $person,string $addressHash,?string $sentAt,string $type,string $at,array $details):void
    {
        if (!$person || !in_array($type,['hard-bounce','complaint'],true)
            || !hash_equals($addressHash,audienceDispatchEmailHash($person['email']))) return;

        $audit=array_intersect_key($details,array_flip(['provider','message_id','bounce','inbox_service_mail_id']));
        $status='cleaned';
        if ($type==='hard-bounce') {
            if ($sentAt===null) return;
            $history=$this->hardBounceHistory((int)$person['id']);
            if ($sentAt<=$history['reset_at'] || $at<$history['reset_at']) return;

            $settings=audienceJson($this->one('SELECT settings_json FROM marketing_audiences WHERE id=?',[$this->audienceId])['settings_json']);
            $threshold=audienceHardBounceThreshold($settings['hard_bounce_threshold']??null)??AUDIENCE_DEFAULT_HARD_BOUNCE_THRESHOLD;
            $streak=$history['streaks'][$addressHash]??0;
            if ($streak<$threshold) return;
            $audit+=['hard_bounce_threshold'=>$threshold,'hard_bounce_streak'=>$streak];
        } else {
            $confirmed=$this->one("SELECT created_at FROM marketing_contact_events WHERE contact_id=? AND event_type='subscription-confirmed' ORDER BY id DESC LIMIT 1",[$person['id']]);
            if ($confirmed && new DateTimeImmutable($confirmed['created_at'],new DateTimeZone('UTC'))>new DateTimeImmutable($at,new DateTimeZone('UTC'))) return;
            $status=$person['email_status']==='cleaned'?'cleaned':'unsubscribed';
            $this->write('INSERT IGNORE INTO marketing_email_optouts(audience_id,email_hash) VALUES (?,?)',[$this->audienceId,$addressHash]);
        }
        $this->write('UPDATE marketing_contacts SET email_status=?,version=version+1 WHERE audience_id=? AND id=?',[$status,$this->audienceId,$person['id']]);
        $this->write("INSERT INTO marketing_contact_events(contact_id,actor_user_id,actor_label,actor_type,event_type,details_json)
            VALUES (?,NULL,'Authenticated event source','provider','status',?)",[$person['id'],json_encode([
                'from'=>$person['email_status'],'to'=>$status,'source'=>$type,
            ]+$audit,JSON_THROW_ON_ERROR)]);
        $this->archiveOnUnsubscribe((int)$person['id'], $person['email_status'], $status);
    }

    private function hardBounceHistory(int $contactId):array
    {
        $resets=$this->hardBounceResetTimes($contactId);
        $streaks=[];
        $numbers=[];
        $nextReset=0;
        foreach ($this->deliveryOutcomes($contactId) as $message) {
            while (isset($resets[$nextReset]) && $message['sent_at']>$resets[$nextReset]) {
                $streaks=[];
                ++$nextReset;
            }
            $address=$message['address_hash'];
            $number=($streaks[$address]??0)+1;
            if ($message['had_hard_bounce']) $numbers[$message['lane'].'-'.$message['id']]=$number;
            $streaks[$address]=$message['event_type']==='hard-bounce'?$number:0;
        }
        return [
            'numbers'=>$numbers,
            'streaks'=>isset($resets[$nextReset])?[]:$streaks,
            'reset_at'=>$resets?end($resets):'1000-01-01 00:00:00',
        ];
    }

    private function hardBounceResetTimes(int $contactId):array
    {
        $events=$this->all("SELECT created_at,details_json->>'$.email' AS email,
                (event_type='subscription-confirmed'
                OR (event_type='subscription_changed' AND details_json->>'$.from'='cleaned' AND details_json->>'$.to'='subscribed')
                OR (event_type='contact_updated' AND JSON_CONTAINS(details_json,'\"email\"','$.changed_fields'))) AS resets_streak
            FROM marketing_contact_events WHERE contact_id=?
                AND event_type IN ('contact_added','contact_updated','subscription_changed','subscription-confirmed')
            ORDER BY created_at,id",[$contactId]);
        $resets=[];
        $previousEmail=null;
        foreach ($events as $event) {
            $email=$event['email'];
            if ($event['resets_streak'] || ($email!==null && $previousEmail!==null && strcasecmp($email,$previousEmail)!==0)) {
                $resets[]=$event['created_at'];
            }
            $previousEmail=$email??$previousEmail;
        }
        return $resets;
    }

    private function deliveryOutcomes(int $contactId):array
    {
        $types="'".implode("','",AUDIENCE_DELIVERY_OUTCOMES)."'";
        // The delivery and contact key avoids scanning every recipient of each campaign.
        $sql="SELECT 'campaign' AS lane,r.id,r.email_hash AS address_hash,
                COALESCE(r.delivery_started_at,r.accepted_at,e.event_at) AS sent_at,e.event_at,e.event_type
            FROM marketing_campaign_deliveries d
            STRAIGHT_JOIN marketing_campaign_recipients r ON r.delivery_id=d.id AND r.audience_id=d.audience_id AND r.contact_id=?
            JOIN marketing_message_events e ON e.audience_id=r.audience_id AND e.recipient_id=r.id
            WHERE d.audience_id=? AND e.source='provider' AND e.event_type IN ($types)";
        $params=[$contactId,$this->audienceId];
        if ($this->inboxAvailable()) {
            $sql.=" UNION ALL SELECT 'service',m.id,m.recipient_hash,COALESCE(m.delivery_started_at,e.event_at),e.event_at,e.event_type
                FROM marketing_service_mail m
                JOIN marketing_inbox_delivery_events e ON e.audience_id=m.audience_id AND e.service_mail_id=m.id
                WHERE m.contact_id=? AND m.audience_id=? AND m.kind IN ('inbox','subscription-notice') AND e.event_type IN ($types)";
            $params=[...$params,...$params];
        }
        // Use a single outcome per send and order by when messages were sent, even if receipts arrive out of order.
        return $this->all("WITH receipts AS ($sql), outcomes AS (
                SELECT *,MAX(event_type='hard-bounce') OVER (PARTITION BY lane,id) AS had_hard_bounce,ROW_NUMBER() OVER (
                    PARTITION BY lane,id ORDER BY event_at DESC,FIELD(event_type,$types) DESC
                ) AS outcome_rank FROM receipts
            ) SELECT lane,id,address_hash,sent_at,event_type,had_hard_bounce FROM outcomes WHERE outcome_rank=1
                ORDER BY sent_at,event_at,(event_type='hard-bounce') DESC,lane,id",$params);
    }
}

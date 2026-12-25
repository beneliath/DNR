<?php
declare(strict_types=1);

// Leave a little room below Gmail's roughly 102 KB clipping threshold.
const AUDIENCE_DISPATCH_HTML_WARNING_BYTES=100000;

function audienceDispatchMessageSize(array $message):array
{
    $htmlBytes=strlen($message['html']??'');
    return ['html_bytes'=>$htmlBytes,'text_bytes'=>strlen($message['text']??''),'warning'=>$htmlBytes>=AUDIENCE_DISPATCH_HTML_WARNING_BYTES];
}

function audienceDispatchEmailHash(string $email):string { return hash('sha256',strtolower(trim($email))); }

/** Preserve the frozen reply choice for the restricted reader without exposing a recipient's snapshot. */
function audienceCampaignMessageId(array $snapshot, string $kind): string
{
    $tracked = !empty($snapshot['reply_to']) && $snapshot['reply_to'] === ($snapshot['draft']['from_email'] ?? '');
    $prefix = $tracked ? 'mm-reply-' : $kind.'-';
    $host = $kind === 'resend' ? 'message-monkey.invalid' : parse_url($snapshot['base'], PHP_URL_HOST);
    return '<'.$prefix.bin2hex(random_bytes($kind === 'resend' ? 20 : 24)).'@'.$host.'>';
}

/** Deletion remains an import block; only fresh form-confirmed consent permits delivery. */
function audienceDeletedEmailSuppressionSql(string $contactAlias='c'):string
{
    if(!preg_match('/^[a-z][a-z0-9_]*$/D',$contactAlias))throw new InvalidArgumentException('Invalid contact alias.');
    return "EXISTS(SELECT 1 FROM marketing_deleted_emails deleted_email
        WHERE deleted_email.audience_id=$contactAlias.audience_id
        AND deleted_email.email_hash=SHA2(LOWER(TRIM($contactAlias.email)),256)
        AND NOT EXISTS(SELECT 1 FROM marketing_contact_events renewed_consent
            WHERE renewed_consent.contact_id=$contactAlias.id
            AND renewed_consent.event_type='subscription-confirmed'
            AND renewed_consent.created_at>=deleted_email.deleted_at
            AND JSON_UNQUOTE(JSON_EXTRACT(renewed_consent.details_json,'$.resubscribed_email_hash'))=deleted_email.email_hash))";
}

function audienceDeletedEmailSuppressed(mysqli $db,int $audience,int $contact,string $emailHash):bool
{
    $policy=audienceDeletedEmailSuppressionSql();
    $row=$db->execute_query("SELECT $policy blocked FROM marketing_contacts c
        WHERE c.audience_id=? AND c.id=? AND SHA2(LOWER(TRIM(c.email)),256)=?",[$audience,$contact,$emailHash])->fetch_assoc();
    return !$row||(bool)$row['blocked'];
}

function audienceDispatchBase(string $base):string
{
    $base=rtrim($base,'/');$host=strtolower((string)parse_url($base,PHP_URL_HOST));
    if(!filter_var($base,FILTER_VALIDATE_URL)||parse_url($base,PHP_URL_SCHEME)!=='https'||!$host||!str_contains($host,'.')||$host==='localhost'||str_ends_with($host,'.localhost')||filter_var($host,FILTER_VALIDATE_IP)||parse_url($base,PHP_URL_USER)!==null||parse_url($base,PHP_URL_PASS)!==null||parse_url($base,PHP_URL_QUERY)!==null||parse_url($base,PHP_URL_FRAGMENT)!==null)throw new InvalidArgumentException('Configure this account’s public HTTPS address before sending. Subscription links must be reachable by recipients.');
    return $base;
}

function audienceDispatchDue(array $send,?int $now=null):string
{
    $now??=time();$mode=$send['mode']??'';
    if(!in_array($mode,['now','schedule'],true)||($mode==='schedule'&&!in_array($send['delivery']??'specific',['specific','optimized','timewarp'],true)))throw new InvalidArgumentException('Choose Send now or Schedule. Tag-triggered delivery belongs to Automations.');
    if($mode==='now')return gmdate('Y-m-d H:i:s',$now);
    $zone=$send['timezone']??'';$local=$send['local']??'';
    if(!in_array($zone,DateTimeZone::listIdentifiers(),true)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D',$local))throw new InvalidArgumentException('Choose a valid delivery date, time and time zone.');
    $date=new DateTimeImmutable($local,new DateTimeZone($zone));
    if($date->format('Y-m-d H:i')!==$local)throw new InvalidArgumentException('That local time does not exist because of daylight saving time.');
    // A repeated fall-back hour must be resolved by choosing an unambiguous time.
    $transitions=(new DateTimeZone($zone))->getTransitions($date->getTimestamp()-86400,$date->getTimestamp()+86400);$previous=null;
    foreach($transitions?:[]as$t){if($previous!==null&&$previous>$t['offset']){$wall=$t['ts']+$t['offset'];$localEpoch=strtotime($local.' UTC');if($localEpoch>=$wall&&$localEpoch<$wall+$previous-$t['offset'])throw new InvalidArgumentException('That local time occurs twice because of daylight saving time. Choose a time outside the repeated hour.');}$previous=$t['offset'];}
    if($date->getTimestamp()<$now+300)throw new InvalidArgumentException('Schedule your email at least 5 minutes in the future.');
    if($date->getTimestamp()>$now+366*86400)throw new InvalidArgumentException('Schedule your email within the next year.');
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function audienceDispatchHostAssets(string $html,array $snapshot):string
{
    if(empty($snapshot['asset_key']))return $html;
    return preg_replace_callback('~data:(image/(?:png|jpeg|webp|gif|svg\+xml)|font/(?:woff2?|ttf));base64,[A-Za-z0-9+/=]+~',static function(array $match)use($snapshot):string{
        // Font URLs live inside CSS, where HTML entities are not decoded.
        $parameter=str_starts_with($match[1],'font/')?'&font=':'&amp;image=';
        return $snapshot['base'].'/audience_email_asset.php?key='.$snapshot['asset_key'].$parameter.hash('sha256',$match[0]);
    },$html);
}

/** A confirmation-scoped renderer: prepare immutable assets once, but personalize and validate every message. */
function audienceDispatchRenderer(array $snapshot):Closure
{
    if(accountsEnabled())$snapshot['base']=currentAccountPublicUrl();
    $snapshot['base']=audienceDispatchBase($snapshot['base']);$designs=[];
    $render=static function(array $design,array $context,string $variantKey)use(&$designs,$snapshot):string{
        if(!isset($designs[$variantKey])){
            $document=audienceDesign($design);
            // Fonts in <head> and image src values do not contribute to plain
            // text. Host them before rendering to avoid scanning large base64
            // payloads per recipient. The saved design stays untouched.
            $document['styles']['webFont']=audienceDispatchHostAssets($document['styles']['webFont'],$snapshot);
            $image=static fn(string $value):string=>str_starts_with($value,'data:image/')?html_entity_decode(audienceDispatchHostAssets($value,$snapshot),ENT_QUOTES,'UTF-8'):$value;
            foreach($document['rows']as&$row)foreach($row['columns']as&$column)foreach($column as&$block){
                $block['image']=$image($block['image']);
                foreach($block['images']as&$item)$item['image']=$image($item['image']);
                unset($item);
                // The rich-text sanitizer emits <img src="…">. Host those bytes before
                // laying out wrapped images for every recipient. Leave visible text alone.
                $block['html'] = preg_replace_callback(
                    '~<img src="(data:image/[^"]+)"~',
                    static fn(array $match): string => '<img src="'.audienceDispatchHostAssets($match[1], $snapshot).'"',
                    $block['html']
                );
            }
            unset($row,$column,$block);
            $designs[$variantKey]=$document;
        }
        return audienceDesignRenderDocument($designs[$variantKey],$context);
    };
    return static fn(array $context,string $token,string $messageId,string $variantKey='0'):array=>audienceDispatchMessage($snapshot,$context,$token,$messageId,$variantKey,$render);
}

/** Every recipient gets an identity/address/footer, including custom plain text. */
function audienceDispatchMessage(array $snapshot,array $context,string $token,string $messageId,string $variantKey='0',?Closure $renderDesign=null):array
{
    // Older snapshots may contain the primary Account URL. Recipient tokens and
    // hosted assets must always resolve against the Account owning this database.
    if(accountsEnabled())$snapshot['base']=currentAccountPublicUrl();
    $draft=$snapshot['draft'];if(isset($snapshot['variants'][(int)$variantKey])){$v=$snapshot['variants'][(int)$variantKey];$draft['subject']=$v['subject'];$draft['from_name']=$v['from_name'];if($v['design']!==null)$draft['design']=$v['design'];}if(!empty($snapshot['is_resend'])&&!empty($draft['resend']['subject']))$draft['subject']=$draft['resend']['subject'];$base=$snapshot['base']=audienceDispatchBase($snapshot['base']);
    $link=!empty($snapshot['test'])?$base.'/audience_subscription.php?test=1':$base.'/audience_subscription.php?token='.$token;
    $context=array_replace($snapshot['identity'],$context,['UNSUB'=>$link,'UPDATE_PROFILE'=>$link.'&preferences=1','ARCHIVE'=>$link.'&email=1']);
    $subject=audienceDesignMerge((string)$draft['subject'],$context,false);
    $html=null;
    if($snapshot['type']==='plain-text')$text=audienceDesignMerge((string)$draft['text'],$context,false);
    else{
        audienceGivingLinks($draft['design']);
        $html=$renderDesign?$renderDesign($draft['design'],$context,$variantKey):audienceDesignHtml($draft['design'],$context);
        if(function_exists('audienceCollectionMerge'))$html=audienceCollectionMerge($html,$snapshot,$token,true);
        if (isset($draft['design']['plainText'])) {
            $text = audienceDesignPlainText($draft['design'], $context);
        } else {
            $trackHref = !empty($draft['tracking']['plain_clicks']) && function_exists('audienceClickTracker') ? audienceClickTracker($snapshot, $token) : null;
            $text = audienceDesignPlainTextFromHtml($html, $context, $trackHref);
        }
    }
    if(function_exists('audienceCollectionMerge'))$text=audienceCollectionMerge($text,$snapshot,$token,false);
    $reminder=audiencePermissionReminder($context);
    $footer="\n\n".($reminder!==''&&!audienceHasPermissionReminder($text,$reminder,false)?$reminder."\n\n":'').$context['LIST:COMPANY']."\n".$context['LIST:ADDRESS']."\nUpdate your preferences: ".$context['UPDATE_PROFILE']."\nUnsubscribe: ".$context['UNSUB'];
    $text.=$footer;
    if($html!==null&&(!str_contains($html,htmlspecialchars($link,ENT_QUOTES,'UTF-8'))||!str_contains($html,htmlspecialchars($context['LIST:ADDRESS'],ENT_QUOTES,'UTF-8'))))$html.='<div style="padding:24px;font-size:12px;text-align:center">'.nl2br(htmlspecialchars($footer,ENT_QUOTES,'UTF-8')).'</div>';
    if(preg_match('/\*\|[^|\r\n]{1,300}\|\*/',$subject.$text.($html??'')))throw new InvalidArgumentException('Resolve all merge tags before sending this email.');
    if(trim($subject)===''||preg_match('/[\r\n]/',$subject.$draft['from_name'].$draft['from_email']))throw new InvalidArgumentException('The email subject or sender contains invalid characters.');
    if($html!==null)$html=audienceDispatchHostAssets($html,$snapshot);
    if(($context['__email_format']??'html')==='text')$html=null;
    if(function_exists('audienceTrackMessage')){[$tracked,$text]=audienceTrackMessage($snapshot,$html??'',$text,$token);if($html!==null)$html=$tracked;}
    // Measure the delivered bodies, after image hosting and tracking expansion.
    if(strlen($text)+strlen($html??'')>AUDIENCE_DESIGN_MAX_BYTES)throw new InvalidArgumentException('Keep the rendered email below 10 MB.');
    $toName=!empty($draft['personalize_to'])?trim((string)($context[$draft['to_merge']??'FNAME']??'')):'';
    if(preg_match('/[\r\n]/',$toName))throw new InvalidArgumentException('The personalized To name contains invalid characters.');
    return ['email'=>$context['EMAIL'],'subject'=>$subject,'text'=>$text,'html'=>$html,'from_name'=>$draft['from_name'],'from_email'=>$draft['from_email'],'to_name'=>$toName,'message_id'=>$messageId,'unsubscribe'=>$link,'reply_to'=>$snapshot['reply_to']??''];
}

function audienceDispatchLock(mysqli $db,int $audience,int $campaign):string
{
    $name='mm-dispatch-'.$audience.'-'.$campaign;
    if((int)$db->execute_query('SELECT GET_LOCK(?,5) acquired',[$name])->fetch_assoc()['acquired']!==1)throw new InvalidArgumentException('Delivery is busy. Wait a moment and try again.');
    return $name;
}

trait AudienceDispatch
{
    public function campaignDispatchAvailable():bool
    {
        return (int)$this->one("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='marketing_campaign_deliveries'")['n']===1;
    }
    private function dispatchCandidateFilter(array $draft):array
    {
        if(empty($draft['recipients_saved']))throw new InvalidArgumentException('Save your recipients before sending.');
        [$where,$params]=$this->campaignTarget($draft);
        $deletedEmailPolicy=audienceDeletedEmailSuppressionSql();
        return ["$where AND NOT EXISTS(SELECT 1 FROM marketing_email_optouts o WHERE o.audience_id=c.audience_id AND o.email_hash=SHA2(LOWER(TRIM(c.email)),256)) AND NOT $deletedEmailPolicy",$params];
    }
    public function dispatchCandidateCount(array $draft):int
    {
        [$where,$params]=$this->dispatchCandidateFilter($draft);
        return (int)$this->one("SELECT COUNT(*) n FROM marketing_contacts c WHERE $where",$params)['n'];
    }
    private function dispatchPreviewCandidates(array $draft):array
    {
        [$where,$params]=$this->dispatchCandidateFilter($draft);
        return $this->all("SELECT c.id,c.email,c.first_name,c.last_name,COUNT(*) OVER() eligible_count FROM marketing_contacts c WHERE $where ORDER BY c.id LIMIT 100",$params);
    }
    /** Keyset batches retain the caller's transaction snapshot without buffering the audience. */
    private function dispatchCandidateBatches(array $draft):Generator
    {
        [$where,$params]=$this->dispatchCandidateFilter($draft);
        $last=0;$count=0;
        do{
            // Keep JSON out of the ordered membership query: MySQL can otherwise
            // materialize the entire audience's JSON in a temporary sort table.
            $matching=$this->all("SELECT STRAIGHT_JOIN c.id
                FROM marketing_contacts c FORCE INDEX (PRIMARY) WHERE $where AND c.id>? ORDER BY c.id LIMIT 200",[...$params,$last]);
            $count+=count($matching);
            if($count>100000)throw new InvalidArgumentException('Choose no more than 100,000 eligible subscribers.');
            if(!$matching)break;
            $marks=implode(',',array_fill(0,count($matching),'?'));
            $sizes=$this->all("SELECT c.id,OCTET_LENGTH(c.custom_json)+1024 bytes FROM marketing_contacts c
                WHERE c.audience_id=? AND c.id IN ($marks)",[$this->audienceId,...array_column($matching,'id')]);
            usort($sizes,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
            $groups=[];$ids=[];$bytes=0;
            foreach($sizes as$row){
                if((int)$row['bytes']>16*1024*1024)throw new InvalidArgumentException('One connection exceeds the 16 MB recipient data budget. Reduce its custom field data before sending.');
                if($ids&&$bytes+(int)$row['bytes']>2*1024*1024){$groups[]=$ids;$ids=[];$bytes=0;}
                $ids[]=(int)$row['id'];$bytes+=(int)$row['bytes'];$last=(int)$row['id'];
            }
            if($ids)$groups[]=$ids;
            foreach($groups as$ids){
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $rows=$this->all("SELECT c.id,c.email,c.version,c.first_name,c.last_name,c.source,c.email_status,c.custom_json,c.timezone
                    FROM marketing_contacts c WHERE c.audience_id=? AND c.id IN ($marks)",[$this->audienceId,...$ids]);
                usort($rows,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);yield $rows;
            }
        }while(count($matching)===200);
    }

    /** Preserve the existing review fingerprint's exact JSON, hashing one contact at a time. */
    private function dispatchReviewFingerprint(array $snapshot,bool $scheduled,array $fields):string
    {
        $hash=hash_init('sha256');
        hash_update($hash,'['.json_encode($snapshot,JSON_THROW_ON_ERROR).',[');
        $separator='';
        if(!$scheduled)foreach($this->dispatchCandidateBatches($snapshot['draft'])as$batch)foreach($batch as$person){
            hash_update($hash,$separator.json_encode($person,JSON_THROW_ON_ERROR));$separator=',';
        }
        hash_update($hash,'],'.json_encode($fields,JSON_THROW_ON_ERROR).','
            .json_encode($this->tags(true,!$scheduled),JSON_THROW_ON_ERROR).','
            .json_encode($this->groups(true,!$scheduled),JSON_THROW_ON_ERROR).']');
        return hash_final($hash);
    }
    private function dispatchSnapshot(array $row,array $audience,string $base):array
    {
        $draft=$row['draft'];
        if(!empty($draft['experiment'])||!empty($draft['design_variants']))throw new InvalidArgumentException('A/B testing is not available in MessageMonkey.');
        if(!$this->deliveryRuntimeAvailable())throw new InvalidArgumentException('The delivery upgrade is being qualified. Try again after installation.');
        if($row['status']!=='draft')throw new InvalidArgumentException('This campaign has already been confirmed. View its delivery status.');
        if(!$this->sesAvailable())throw new InvalidArgumentException('Install and configure this account’s SES connection before sending.');
        if(!empty($draft['resend']['enabled'])&&in_array($draft['resend']['segment']??'',['non-openers','non-clickers'],true)&&empty($draft['tracking'][($draft['resend']['segment']??'')==='non-clickers'?'clicks':'opens']))throw new InvalidArgumentException('Enable the corresponding open or click tracking before scheduling an automatic resend.');
        if($row['campaign_type']==='plain-text'&&!empty($draft['resend']['enabled'])&&($draft['resend']['segment']??'')==='non-openers')throw new InvalidArgumentException('Plain-text emails cannot measure opens. Choose Did not click for the resend audience.');
        $winner=$draft['experiment']['winner']??'manual';if(in_array($winner,['opens','clicks'],true)&&empty($draft['tracking'][$winner==='opens'?'opens':'clicks']))throw new InvalidArgumentException('Enable the corresponding tracking setting before using an automatic test winner.');
        if(($draft['send_time']['delivery']??'')==='optimized'){
            $evidence=$this->analyticsTimingEvidence();
            $draft['send_time']['optimization_basis']='Not enough observed click history; using your selected time.';
            if($evidence['ready']){$chosen=new DateTimeImmutable(substr($draft['send_time']['utc'],0,10).' '.sprintf('%02d:00',$evidence['best_hour']),new DateTimeZone('UTC'));$local=$chosen->setTimezone(new DateTimeZone($draft['send_time']['timezone']));$draft['send_time']['local']=$local->format('Y-m-d H:i');$draft['send_time']['utc']=$chosen->format('Y-m-d H:i:s');$draft['send_time']['optimization_basis']='Selected from observed click hours for at least 100 distinct recipients; not a guarantee of engagement.';}
        }
        if(($draft['send_time']['delivery']??'')==='timewarp')audienceRecipientDue($draft['send_time'],$draft['send_time']['timezone']);
        if(empty($draft['subject'])||empty($draft['from_email'])||empty($draft['from_name'])||($row['campaign_type']==='plain-text'?empty($draft['text']):empty($draft['design'])))throw new InvalidArgumentException('Complete To, From, Subject, Send time and Content before sending.');
        if (!empty($draft['design'])) audienceGivingLinks($draft['design']);
        audienceDispatchDue($draft['send_time']??[]);
        $settings=audienceJson($audience['settings_json']);$ready=$this->sendingReadiness($draft['from_email'],$settings);
        if(!$ready['ready'])throw new InvalidArgumentException(implode(' ',$ready['reasons']));
        $collectionLinks=[];
        if($this->collectionAvailable())foreach($this->all("SELECT public_key,kind FROM marketing_collection_resources WHERE audience_id=? AND kind IN ('survey','preferences') AND state='published' AND deleted_at IS NULL",[$this->audienceId])as$r)$collectionLinks[$r['public_key']]=$r['kind'];
        return ['reply_to'=>$this->inboxCampaignReplyTo($draft),'ses'=>audienceSesBinding($this->sesSettings()),'collection_links'=>$collectionLinks,'variants'=>audienceExperimentVariants($draft),'draft'=>$draft,'type'=>$row['campaign_type'],'identity'=>$this->designRecipientContext(0,$audience),'base'=>audienceDispatchBase($base)];
    }
    /** Scheduled reviews authorize the audience filters. Send Now also authorizes the exact recipients. */
    public function reviewCampaignDispatch(int $id,array $audience,string $base):array
    {
        return $this->transaction(function()use($id,$audience,$base):array{
        $row=$this->campaign($id);$snapshot=$this->dispatchSnapshot($row,$audience,$base);
        $scheduled=$snapshot['draft']['send_time']['mode']==='schedule';
        $candidates=$this->dispatchPreviewCandidates($row['draft']);
        $count=(int)($candidates[0]['eligible_count']??0);
        if($count>100000)throw new InvalidArgumentException('Choose no more than 100,000 eligible subscribers.');
        if(!$scheduled&&!$candidates)throw new InvalidArgumentException('Choose at least one eligible subscriber.');
        // Render before confirmation to surface unresolved tags and malformed headers.
        $fields=$this->fields();
        if($candidates)$first=$this->designRecipientContext((int)$candidates[0]['id'],$audience);
        else{
            $first=['EMAIL'=>'preview@example.invalid','FNAME'=>'Preview','LNAME'=>'Recipient','SOURCE'=>'','EMAIL_STATUS'=>'subscribed'];
            foreach($fields as$field)$first[$field['merge_tag']]=$field['default_value'];
        }
        // Measure the delivered HTML even when this sample connection prefers text.
        // Fixed-length keys include the same hosting and tracking overhead as dispatch.
        $message=audienceDispatchMessage($snapshot+['asset_key'=>str_repeat('0',64),'tracking_key'=>str_repeat('0',64)],array_replace($first,['__email_format'=>'html']),str_repeat('0',64),'<review@message-monkey.invalid>');
        $fingerprint=$this->dispatchReviewFingerprint($snapshot,$scheduled,$fields);
        $proof=\Dnr\Security\ApplicationKey::seal(json_encode(['audience'=>$this->audienceId,'campaign'=>$id,'version'=>(int)$row['version'],'actor'=>$this->actorId,'expires'=>time()+900,'fingerprint'=>$fingerprint],JSON_THROW_ON_ERROR));
        $preview=array_map(static fn(array $person):array=>['id'=>(int)$person['id'],'email'=>$person['email'],'first_name'=>$person['first_name'],'last_name'=>$person['last_name']],array_slice($candidates,0,100));
        return ['proof'=>$proof,'count'=>$count,'recipients'=>$preview,'due'=>audienceDispatchDue($snapshot['draft']['send_time']),'snapshot'=>$snapshot,'fingerprint'=>$fingerprint,'message_size'=>audienceDispatchMessageSize($message)];
        });
    }
    public function confirmCampaignDispatch(int $id,int $version,string $proof,array $audience,string $base):int
    {
        try{$receipt=json_decode(\Dnr\Security\ApplicationKey::open($proof),true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new InvalidArgumentException('Review this email again before confirming delivery.');}
        if(($receipt['audience']??0)!==$this->audienceId||($receipt['campaign']??0)!==$id||($receipt['version']??0)!==$version||($receipt['actor']??0)!==$this->actorId||($receipt['expires']??0)<time())throw new InvalidArgumentException('This review expired or changed. Review this email again.');
        $lock=audienceDispatchLock($this->db,$this->audienceId,$id);
        try{return $this->transaction(function()use($id,$version,$receipt,$base){
            $row=$this->campaign($id,true);
            // A repeated confirmed request returns the same durable operation.
            $prior=$this->one('SELECT id FROM marketing_campaign_deliveries WHERE audience_id=? AND campaign_id=? AND confirmed_version=? AND flow_run_id=0',[$this->audienceId,$id,$version]);if($prior)return (int)$prior['id'];
            if((int)$row['version']!==$version)throw new InvalidArgumentException('This campaign changed. Review it again before sending.');
            $freshAudience=$this->one('SELECT * FROM marketing_audiences WHERE id=? FOR UPDATE',[$this->audienceId]);
            $review=$this->reviewCampaignDispatch($id,$freshAudience,$base);
            if(!hash_equals((string)($receipt['fingerprint']??''),$review['fingerprint']))throw new InvalidArgumentException('Your recipients or sender settings changed. Review the updated email before sending.');
            $snapshot=$review['snapshot'];
            $snapshot['asset_key']=bin2hex(random_bytes(32));
            $snapshot['tracking_key']=bin2hex(random_bytes(32));
            $draft=$snapshot['draft'];
            $send=$draft['send_time'];
            $scheduled=$send['mode']==='schedule';
            $state=$scheduled?'scheduled':'sending';
            $due=$review['due'];
            if($scheduled)$snapshot['recipients_resolved']=false;
            else $this->setDispatchResendAudience($snapshot);
            // Wake at the first possible local send time, including zones of future subscribers.
            $firstDue=$scheduled&&($send['delivery']??'')==='timewarp'?min(audienceTimewarpTimes($send)):$due;
            $this->write('INSERT INTO marketing_campaign_deliveries(audience_id,campaign_id,confirmed_version,state,due_at,timezone,snapshot_ciphertext,asset_key,recipient_count,actor_id,actor_label) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$this->audienceId,$id,$version,$state,$firstDue,$send['timezone']??'America/Chicago',\Dnr\Security\ApplicationKey::seal(json_encode($snapshot,JSON_THROW_ON_ERROR)),$snapshot['asset_key'],$review['count'],$this->actorId,$this->actorLabel]);
            $delivery=(int)$this->db->insert_id;
            if(!empty($draft['resend']['enabled'])){
                $zone=new DateTimeZone($send['timezone']??'America/Chicago');
                $resend=(new DateTimeImmutable($due,new DateTimeZone('UTC')))->setTimezone($zone)->modify('+'.(int)$draft['resend']['days'].' days');
                $resend=new DateTimeImmutable($resend->format('Y-m-d').' '.$draft['resend']['time'],$zone);
                $this->write('UPDATE marketing_campaign_deliveries SET resend_due_at=? WHERE id=?',[$resend->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),$delivery]);
            }
            if(!$scheduled)$this->queueDispatchRecipients($delivery,$snapshot,$this->dispatchCandidateBatches($draft),$due);
            $this->write('UPDATE marketing_campaigns SET status=?,version=version+1,actor_label=? WHERE audience_id=? AND id=?',[$state,$this->actorLabel,$this->audienceId,$id]);
            return $delivery;
        });}finally{$this->db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
    private function setDispatchResendAudience(array &$snapshot):void
    {
        $resend=$snapshot['draft']['resend']??[];
        if(empty($resend['enabled'])||in_array($resend['segment'],['non-openers','non-clickers'],true))return;
        // Save membership with each encrypted recipient, never an audience-sized ID array.
        $snapshot['resend_membership_frozen']=true;
    }

    /** Called with the campaign dispatch lock held, before claiming any recipient. */
    public function resolveScheduledRecipients(array $job,array $snapshot,?callable $progress=null):bool
    {
        return $this->transaction(function()use($job,$snapshot,$progress){
            $delivery=(int)$job['id'];
            $send=$snapshot['draft']['send_time'];
            $legacy=!array_key_exists('recipients_resolved',$snapshot);
            if($legacy&&$this->scheduledRecipientsResolved($job,$snapshot)){
                $snapshot['recipients_resolved']=true;
                $this->write('UPDATE marketing_campaign_deliveries SET snapshot_ciphertext=? WHERE id=?',[\Dnr\Security\ApplicationKey::seal(json_encode($snapshot,JSON_THROW_ON_ERROR)),$delivery]);
                return true;
            }
            $candidateCount=$this->dispatchCandidateCount($snapshot['draft']);
            if($candidateCount>100000)throw new InvalidArgumentException('More than 100,000 subscribers match the scheduled audience.');
            $due=$job['due_at'];
            $localTimes=[];
            if(($send['delivery']??'')==='timewarp'){
                $localTimes=audienceTimewarpTimes($send);
                $due=$localTimes[$send['timezone']];
                $now=$this->one('SELECT UTC_TIMESTAMP() AS dispatch_time')['dispatch_time'];
                $first=null;
                foreach($this->dispatchCandidateBatches($snapshot['draft'])as$batch)foreach($batch as$person){
                    $at=$localTimes[$person['timezone']]??$due;
                    if($first===null||$at<$first)$first=$at;
                }
                // Keep membership open until the first matching recipient is due. A new
                // subscriber can be in any zone, so wake at the next possible local time.
                $future=array_filter($localTimes,static fn($at)=>$at>$now);
                if(($first===null||$first>$now)&&$future){
                    $this->write('UPDATE marketing_campaign_deliveries SET due_at=? WHERE id=?',[min($future),$delivery]);
                    return false;
                }
            }
            if($legacy){
                // Unsent legacy rows are retained for reporting. Matching rows will be refreshed below.
                $this->write("UPDATE marketing_campaign_recipients SET state='suppressed',error_message='Outside the audience at send time.' WHERE delivery_id=? AND state='queued'",[$delivery]);
            }
            $this->setDispatchResendAudience($snapshot);
            if($candidateCount)$this->queueDispatchRecipients($delivery,$snapshot,$this->dispatchCandidateBatches($snapshot['draft']),$due,$localTimes,$legacy,$progress);
            $snapshot['recipients_resolved']=true;
            $this->write('UPDATE marketing_campaign_deliveries SET recipient_count=?,snapshot_ciphertext=? WHERE id=?',[$candidateCount,\Dnr\Security\ApplicationKey::seal(json_encode($snapshot,JSON_THROW_ON_ERROR)),$delivery]);
            return true;
        });
    }

    private function queueDispatchRecipients(int $delivery,array $snapshot,iterable $batches,string $due,array $localTimes=[],bool $replaceUnsent=false,?callable $progress=null):void
    {
        $fields=$this->fields();$tagIds=array_column($this->tags(true,false),'id');$groupIds=[];foreach($this->groups(true,false)as$g)foreach($g['options']as$o)$groupIds[]=$o['id'];
        $render=audienceDispatchRenderer($snapshot);$pending=[];$pendingBytes=0;
        $flush=function()use(&$pending,&$pendingBytes,$replaceUnsent):void{
            if(!$pending)return;
            $values=implode(',',array_fill(0,(int)(count($pending)/10),'(?,?,?,?,?,?,?,?,?,?)'));
            // A legacy schedule can have untouched rows from its original confirmation.
            $update=$replaceUnsent?" AS incoming ON DUPLICATE KEY UPDATE email_hash=incoming.email_hash,context_ciphertext=incoming.context_ciphertext,token_hash=incoming.token_hash,message_id=incoming.message_id,next_attempt_at=incoming.next_attempt_at,state='queued',error_message=''":'';
            $this->write('INSERT INTO marketing_campaign_recipients(audience_id,delivery_id,contact_id,email_hash,context_ciphertext,token_hash,message_id,next_attempt_at,variant_key,phase) VALUES '.$values.$update,$pending);
            $pending=[];$pendingBytes=0;
        };
        foreach($batches as$candidates){
        if($progress)$progress();
        $ids=array_column($candidates,'id');$placeholders=implode(',',array_fill(0,count($ids),'?'));
        $memberships=[];
        foreach($this->all("SELECT ct.contact_id,ct.tag_id FROM marketing_contact_tags ct JOIN marketing_tags t ON t.id=ct.tag_id WHERE t.audience_id=? AND ct.contact_id IN ($placeholders)",[$this->audienceId,...$ids])as$m)$memberships[$m['contact_id']]['tag:'.$m['tag_id']]='1';
        foreach($this->all("SELECT cg.contact_id,cg.option_id FROM marketing_contact_groups cg JOIN marketing_group_options o ON o.id=cg.option_id JOIN marketing_group_categories g ON g.id=o.category_id WHERE g.audience_id=? AND cg.contact_id IN ($placeholders)",[$this->audienceId,...$ids])as$m)$memberships[$m['contact_id']]['group:'.$m['option_id']]='1';
        $formats=[];
        foreach($this->all("SELECT e.contact_id,JSON_UNQUOTE(JSON_EXTRACT(e.details_json,'$.email_format')) format FROM marketing_contact_events e JOIN (
            SELECT events.contact_id,MAX(events.id) id FROM marketing_contact_events events JOIN marketing_contacts c ON c.id=events.contact_id
            WHERE c.audience_id=? AND c.id IN ($placeholders) AND events.actor_type='recipient' AND events.event_type='signup-permission'
            AND JSON_UNQUOTE(JSON_EXTRACT(events.details_json,'$.email_format')) IN ('html','text') GROUP BY events.contact_id
        ) latest ON latest.id=e.id",[$this->audienceId,...$ids])as$preference)$formats[$preference['contact_id']]=$preference['format'];
        $resendAllowed=[];
        if(!empty($snapshot['resend_membership_frozen'])){
            [$resendWhere,$resendParams]=$this->campaignTarget(['recipients_saved'=>true,'include'=>[$snapshot['draft']['resend']['segment']],'exclude'=>[]]);
            $resendAllowed=array_fill_keys(array_column($this->all("SELECT c.id FROM marketing_contacts c WHERE $resendWhere AND c.id IN ($placeholders)",[...$resendParams,...$ids]),'id'),true);
        }
        foreach($candidates as$person){
            $custom=audienceJson($person['custom_json']);
            $context=['EMAIL'=>$person['email'],'FNAME'=>$person['first_name'],'LNAME'=>$person['last_name'],'SOURCE'=>$person['source'],'EMAIL_STATUS'=>$person['email_status']];
            foreach($fields as$f){$value=$custom[$f['id']]??'';if($value===''||$value===[])$value=$f['default_value'];$context[$f['merge_tag']]=is_array($value)?implode(', ',$value):(string)$value;}
            foreach($tagIds as$t)$context['tag:'.$t]=$memberships[$person['id']]['tag:'.$t]??'';foreach($groupIds as$g)$context['group:'.$g]=$memberships[$person['id']]['group:'.$g]??'';
            $context['__email_format']=$formats[$person['id']]??'html';
            $token=bin2hex(random_bytes(32));$mid=audienceCampaignMessageId($snapshot,'mm');
            $recipientDue=$localTimes[$person['timezone']]??$due;
            $render($context,$token,$mid);
            $sealed=['context'=>$context,'token'=>$token];
            if(!empty($snapshot['resend_membership_frozen']))$sealed['resend_allowed']=isset($resendAllowed[$person['id']]);
            $ciphertext=\Dnr\Security\ApplicationKey::seal(json_encode($sealed,JSON_THROW_ON_ERROR));
            array_push($pending,$this->audienceId,$delivery,$person['id'],audienceDispatchEmailHash($person['email']),$ciphertext,hash('sha256',$token),$mid,$recipientDue,'0','main');
            $pendingBytes+=strlen($ciphertext)+512;
            if(count($pending)>=1000||$pendingBytes>=524288)$flush();
        }
        }
        $flush();
    }

    public function campaignDelivery(int $campaign):?array
    {
        return $this->one('SELECT * FROM marketing_campaign_deliveries WHERE audience_id=? AND campaign_id=? AND flow_run_id=0 ORDER BY id DESC LIMIT 1',[$this->audienceId,$campaign]);
    }
    public function scheduledRecipientsResolved(array $delivery,array $snapshot):bool
    {
        if(isset($snapshot['recipients_resolved']))return (bool)$snapshot['recipients_resolved'];
        // Older schedules already had queued rows. Only evidence of processing fixes their audience.
        return (bool)$this->one("SELECT id FROM marketing_campaign_recipients WHERE audience_id=? AND delivery_id=? AND (state<>'queued' OR phase<>'main' OR attempts>0 OR started_at IS NOT NULL) LIMIT 1",[$this->audienceId,$delivery['id']]);
    }
    public function campaignDeliveryCounts(int $delivery):array
    {
        return array_column($this->all('SELECT state,COUNT(*) n FROM marketing_campaign_recipients WHERE audience_id=? AND delivery_id=? GROUP BY state',[$this->audienceId,$delivery]),'n','state');
    }
    /** Average SES acceptances per second over the trailing 60 seconds, including idle time. */
    public function campaignDeliveryRate(int $delivery):float
    {
        $recent=$this->one("SELECT COUNT(*) n FROM marketing_campaign_recipients
            WHERE audience_id=? AND state='accepted' AND delivery_id=?
              AND accepted_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND AND accepted_at<=UTC_TIMESTAMP()",
            [$this->audienceId,$delivery]);
        return (int)$recent['n']/60;
    }
    /** Acknowledge only the displayed attempts; later uncertainties still alert. */
    public function reviewCampaignUncertain(int $campaign,int $delivery,array $ids):int
    {
        $ids=audienceIds($ids);
        if(!$ids||count($ids)>10000)throw new InvalidArgumentException('Reload the delivery page and select the uncertain sends to review.');
        sort($ids,SORT_NUMERIC);
        return $this->transaction(function()use($campaign,$delivery,$ids){
            $actor=$this->one('SELECT role,account_status FROM users WHERE id=? FOR SHARE',[$this->actorId]);
            if(!$actor||$actor['role']!=='admin'||$actor['account_status']!=='active')throw new InvalidArgumentException('Reviewing uncertain sends requires an active administrator.');
            if(!$this->one('SELECT id FROM marketing_campaign_deliveries WHERE audience_id=? AND campaign_id=? AND id=?',[$this->audienceId,$campaign,$delivery]))throw new InvalidArgumentException('This campaign delivery is unavailable.');
            $placeholders=implode(',',array_fill(0,count($ids),'?'));
            $rows=$this->all("SELECT id,state,uncertainty_reviewed_at FROM marketing_campaign_recipients WHERE audience_id=? AND delivery_id=? AND id IN ($placeholders) ORDER BY id FOR UPDATE",[$this->audienceId,$delivery,...$ids]);
            if(count($rows)!==count($ids))throw new InvalidArgumentException('The selected sends do not belong to this campaign delivery. Reload before continuing.');
            $reviewed=0;
            foreach($rows as$row){
                // Receipts may arrive while the confirmation is open. Never
                // overwrite their outcome, or duplicate an existing review.
                if($row['state']!=='uncertain'||$row['uncertainty_reviewed_at']!==null)continue;
                $this->write('UPDATE marketing_campaign_recipients SET uncertainty_reviewed_at=UTC_TIMESTAMP(),uncertainty_reviewed_by=?,uncertainty_reviewed_by_label=? WHERE audience_id=? AND delivery_id=? AND id=?',[$this->actorId,$this->actorLabel,$this->audienceId,$delivery,$row['id']]);
                if(!recordAuditEvent($this->db,['event_category'=>'maintenance','event_type'=>'campaign_uncertainty_reviewed',
                    'actor_user_id'=>$this->actorId,'entity_type'=>'marketing_campaign_recipient','entity_id'=>(int)$row['id'],
                    'entity_label'=>'Campaign #'.$campaign.' / delivery #'.$delivery,
                    'details'=>'Reviewed with outcome unknown. No resend or cancellation; original attempt and receipt metadata preserved.']))throw new RuntimeException('The uncertainty review could not be recorded.');
                ++$reviewed;
            }
            return $reviewed;
        });
    }
    public function campaignDeliveryOperation(int $id,int $version,string $operation):void
    {
        $lock=audienceDispatchLock($this->db,$this->audienceId,$id);
        try{$this->transaction(function()use($id,$version,$operation){
            $row=$this->campaign($id,true);$job=$this->campaignDelivery($id);
            if(!$job||(int)$job['version']!==$version)throw new InvalidArgumentException('Delivery changed. Reload before continuing.');
            if(!in_array($job['state'],['scheduled','sending','paused'],true))throw new InvalidArgumentException('This delivery is already finished.');
            $state=match($operation){'pause'=>'paused','resume'=>$job['due_at']>gmdate('Y-m-d H:i:s')?'scheduled':'sending','cancel'=>'cancelled',default=>throw new InvalidArgumentException('Unknown delivery operation.')};
            if($operation==='resume'&&$job['state']!=='paused')throw new InvalidArgumentException('Only paused deliveries can be resumed.');
            if($operation==='cancel')$this->write("UPDATE marketing_campaign_recipients SET state='cancelled',error_message='Cancelled by an account editor.' WHERE audience_id=? AND delivery_id=? AND state='queued'",[$this->audienceId,$job['id']]);
            $started=(int)$this->one('SELECT COUNT(*) n FROM marketing_campaign_recipients WHERE audience_id=? AND delivery_id=? AND attempts>0',[$this->audienceId,$job['id']])['n'];
            $campaignState=$state==='cancelled'?($started?'paused':'draft'):$state;
            $this->write('UPDATE marketing_campaign_deliveries SET state=?,error_message=\'\',version=version+1 WHERE audience_id=? AND id=?',[$state,$this->audienceId,$job['id']]);
            $this->write('UPDATE marketing_campaigns SET status=?,version=version+1 WHERE audience_id=? AND id=?',[$campaignState,$this->audienceId,$id]);
        });}finally{$this->db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
}

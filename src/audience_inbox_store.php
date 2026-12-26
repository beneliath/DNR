<?php
declare(strict_types=1);
require_once __DIR__.'/audience_inbox.php';
require_once __DIR__.'/audience_inbox_compose.php';
require_once __DIR__.'/audience_inbox_forward.php';

trait AudienceInbox
{
    use AudienceInboxCompose, AudienceInboxForward;
    // Only unlinked donor mail needs the Inbox reader.
    private const DONOR_MAIL_SQL = "(t.source='direct' AND t.source_ref=".AUDIENCE_INBOX_DONOR_MAIL.")";
    private const INBOX_VISIBLE = "(NOT ".self::DONOR_MAIL_SQL." OR t.contact_id IS NULL)";
    // Linking a connection or marking a conversation done resolves the review without changing sender verification.
    private const UNREVIEWED_SENDER = "t.contact_id IS NULL AND ((t.source='email' AND t.sender_verified=0)
        OR (t.source='direct' AND t.source_ref=".AUDIENCE_INBOX_PROTON_LABEL.") OR ".self::DONOR_MAIL_SQL.")";
    private const INBOX_FOLDER_SQL = "CASE WHEN t.status='todo' AND ".self::UNREVIEWED_SENDER." THEN 'review' ELSE t.status END";
    // External replies have a real Message-ID but no local sender or queued delivery.
    private const PROTON_REPLY_SQL = "m.direction='outbound' AND m.service_mail_id IS NULL
        AND m.actor_id IS NULL AND m.rfc_message_id<>'' AND m.sender_email<>''";
    // Donor ingestion verifies the exact From alias and deduplicates each sent letter.
    private const SENT_DONOR_MAIL = " FROM marketing_inbox_threads t
        JOIN marketing_inbox_messages m ON m.audience_id=t.audience_id AND m.thread_id=t.id
        WHERE ".self::DONOR_MAIL_SQL." AND ".self::PROTON_REPLY_SQL;
    private const SENT_DONOR_EMAILS = self::SENT_DONOR_MAIL." AND t.audience_id=? AND m.occurred_at>=? AND m.occurred_at<?";
    public const SENT_DONOR_MAIL_FOR_CONTACT = self::SENT_DONOR_MAIL." AND t.audience_id=c.audience_id
        AND t.contact_id=c.id AND m.occurred_at<=UTC_TIMESTAMP()";
    public function inboxAvailable():bool{return audienceInboxInstalled($this->db);}
    public function inboxSettings():array
    {
        $s=$this->one('SELECT * FROM marketing_inbox_settings WHERE audience_id=?',[$this->audienceId]);
        if(!$s)throw new InvalidArgumentException('Inbox requires the qualified database update.');
        $s['document']=audienceJson($s['contact_document']);return $s;
    }
    public function saveInboxSettings(int $version,array $input):void
    {
        $this->transaction(function()use($version,$input){
            $s=$this->one('SELECT * FROM marketing_inbox_settings WHERE audience_id=? FOR UPDATE',[$this->audienceId]);
            if(!$s||(int)$s['version']!==$version)throw new InvalidArgumentException('Inbox settings changed. Reload before saving.');
            $document=[];foreach(['title'=>150,'intro'=>2000,'button'=>60,'success'=>500]as$key=>$limit){$document[$key]=audienceText($input,$key,$limit);if($document[$key]==='')throw new InvalidArgumentException('Complete the contact form text.');}
            $gateway=($input['gateway_confirmed']??'')==='1';
            if($gateway){$address=(string)(getenv('DNR_INBOUND_ADDRESS')?:'');audienceInboxAddress($address,currentAccountKey(),1,accountMailSigningKey());}
            $contact=($input['contact_enabled']??'')==='1';$token=$s['contact_token'];if($contact&&$token==='')$token=bin2hex(random_bytes(32));
            $this->write('UPDATE marketing_inbox_settings SET campaign_replies=?,survey_replies=?,gateway_confirmed=?,contact_enabled=?,contact_token=?,contact_document=?,version=version+1 WHERE audience_id=?',[(int)(($input['campaign_replies']??'')==='1'),(int)(($input['survey_replies']??'')==='1'),(int)$gateway,(int)$contact,$token,json_encode($document,JSON_THROW_ON_ERROR),$this->audienceId]);
            if($gateway){$this->inboxReplyRoute('email');$this->inboxReplyRoute('direct');}
        });
    }
    /** Prepare an account-bound receiving address without connecting sources or sending mail. */
    public function prepareInboxRoutingTest():string
    {
        $gateway=(string)(getenv('DNR_INBOUND_ADDRESS')?:'');
        audienceInboxAddress($gateway,currentAccountKey(),1,accountMailSigningKey());
        $this->write("INSERT IGNORE INTO marketing_inbox_routes(audience_id,source,reference_id) VALUES (?,'direct',0)",[$this->audienceId]);
        $route=$this->one("SELECT id,enabled FROM marketing_inbox_routes WHERE audience_id=? AND source='direct' AND reference_id=0",[$this->audienceId]);
        if(!$route||!$route['enabled'])throw new InvalidArgumentException('The direct-message route is disconnected.');
        return audienceInboxAddress($gateway,currentAccountKey(),(int)$route['id'],accountMailSigningKey());
    }
    public function inboxRoutingStatus():array
    {
        $status=['configured'=>false,'address'=>'','latest'=>null,'verified_at'=>null];
        if ($this->audienceId === 1 && ($recipient = protonCorrespondenceRecipient()) !== null) {
            $status['proton_recipient'] = $recipient;
            $labels = [PROTON_CORRESPONDENCE_MAILBOX, PROTON_CORRESPONDENCE_SENT_MAILBOX, PROTON_CORRESPONDENCE_REPLIES_MAILBOX,
                ...array_keys(PROTON_DONOR_FOLDERS)];
            $checks = array_column($this->all('SELECT mailbox_label, MAX(last_checked_at) checked_at
                FROM inbound_mailbox_state WHERE mailbox_label IN ('.implode(',',array_fill(0,count($labels),'?')).')
                GROUP BY mailbox_label', $labels), 'checked_at', 'mailbox_label');
            $status['proton_checked_at'] = $checks[PROTON_CORRESPONDENCE_MAILBOX] ?? null;
            $status['proton_sent_checked_at'] = $checks[PROTON_CORRESPONDENCE_SENT_MAILBOX] ?? null;
            $status['proton_replies_checked_at'] = $checks[PROTON_CORRESPONDENCE_REPLIES_MAILBOX] ?? null;
            $status['donor_checks'] = array_intersect_key($checks, PROTON_DONOR_FOLDERS);
        }
        $gateway=(string)(getenv('DNR_INBOUND_ADDRESS')?:'');
        try{audienceInboxAddress($gateway,currentAccountKey(),1,accountMailSigningKey());}catch(InvalidArgumentException){return $status;}
        $status['configured']=true;
        $route=$this->one("SELECT id FROM marketing_inbox_routes WHERE audience_id=? AND source='direct' AND reference_id=0 AND enabled=1",[$this->audienceId]);
        if(!$route)return $status;
        $status['address']=audienceInboxAddress($gateway,currentAccountKey(),(int)$route['id'],accountMailSigningKey());
        if(audienceInboxRouteReceiptsInstalled($this->db)){
            $status['latest']=$this->one('SELECT sender_verified,authentication_method,received_at FROM marketing_inbox_route_receipts WHERE audience_id=? AND route_id=? ORDER BY received_at DESC,inbound_id DESC LIMIT 1',[$this->audienceId,$route['id']]);
            $status['verified_at']=$this->one('SELECT MAX(received_at) at FROM marketing_inbox_route_receipts WHERE audience_id=? AND route_id=? AND sender_verified=1',[$this->audienceId,$route['id']])['at']??null;
        }
        return $status;
    }
    public function inboxCampaignReplyTo(array $draft):string
    {
        if(!$this->inboxAvailable())return '';
        $settings=$this->inboxSettings();
        if (!$settings['gateway_confirmed'] || (!$settings['campaign_replies'] && empty($draft['tracking']['inbox']))) return '';
        $route = $this->inboxReplyRoute('email');
        return $this->audienceId === 1 ? audienceInboxReplyAddress($draft['from_email'] ?? '', $route) : $route;
    }
    public function inboxSurveyResponse(array $resource,array $answers,?array $contact,int $response):void
    {
        if(!$this->inboxAvailable()||!$this->inboxSettings()['survey_replies'])return;
        $email=$contact['email']??'';$name=$contact?trim($contact['first_name'].' '.$contact['last_name']):'';$lines=[];$hasText=false;
        foreach($resource['document']['questions']as$q){$answer=$answers[$q['id']]??'';
            if($q['type']==='email'&&is_string($answer)&&$answer!=='')$email=$answer;
            if($q['type']==='contact'&&is_array($answer)&&!empty($answer['email'])){$email=$answer['email'];$name=trim(($answer['first_name']??'').' '.($answer['last_name']??''));}
            if($q['type']==='text'&&is_string($answer)&&trim($answer)!=='')$hasText=true;
            if($q['type']!=='content')$lines[]=$q['label'].': '.(is_array($answer)?implode(', ',array_map('strval',$answer)):$answer);
        }
        if(!$hasText||!filter_var($email,FILTER_VALIDATE_EMAIL))return;
        // Only a signed recipient link authenticates an identity; typed email is a claim.
        $verified=$contact&&$contact['email']!==null&&strtolower($contact['email'])===strtolower($email);
        $this->inboxReceive('survey',(int)$resource['id'],$email,$name,$resource['name'],implode("\n\n",$lines),hash('sha256','survey-response:'.$this->audienceId.':'.$response),(bool)$verified,[],0,[],true);
    }
    public function inboxReplyRoute(string $source,int $reference=0):string
    {
        if(!in_array($source,['email','direct','thread'],true)||$reference<0)throw new InvalidArgumentException('Invalid Inbox reply source.');
        if(empty($this->inboxSettings()['gateway_confirmed']))throw new InvalidArgumentException('An administrator must confirm Inbox reply routing in Sources.');
        $this->write('INSERT IGNORE INTO marketing_inbox_routes(audience_id,source,reference_id) VALUES (?,?,?)',[$this->audienceId,$source,$reference]);
        $route=$this->one('SELECT id,enabled FROM marketing_inbox_routes WHERE audience_id=? AND source=? AND reference_id=?',[$this->audienceId,$source,$reference]);
        if(!$route||!$route['enabled'])throw new InvalidArgumentException('This reply source is disconnected.');
        return audienceInboxAddress((string)(getenv('DNR_INBOUND_ADDRESS')?:''),currentAccountKey(),(int)$route['id'],accountMailSigningKey());
    }
    public function inboxLabels():array
    {
        return $this->all("SELECT l.*,COUNT(t.id) message_count FROM marketing_inbox_labels l LEFT JOIN marketing_inbox_thread_labels tl ON tl.audience_id=l.audience_id AND tl.label_id=l.id LEFT JOIN marketing_inbox_threads t ON t.id=tl.thread_id AND t.audience_id=tl.audience_id AND t.status<>'trash' AND t.last_message_id>0 WHERE l.audience_id=? AND l.deleted_at IS NULL GROUP BY l.id ORDER BY l.name,l.id",[$this->audienceId]);
    }
    public function inboxTemplates(bool $archived=false):array{return $this->all('SELECT * FROM marketing_inbox_templates WHERE audience_id=? AND deleted_at IS '.($archived?'NOT NULL':'NULL').' ORDER BY name,id',[$this->audienceId]);}
    public function inboxTemplateOperation(int $id,int $version,string $operation):void
    {
        if(!in_array($operation,['archive','restore','delete'],true))throw new InvalidArgumentException('Invalid message template action.');
        $this->transaction(function()use($id,$version,$operation){
            $row=$this->one('SELECT version,deleted_at FROM marketing_inbox_templates WHERE audience_id=? AND id=? FOR UPDATE',[$this->audienceId,$id]);
            if(!$row||(int)$row['version']!==$version)throw new InvalidArgumentException('This template changed. Reload before trying again.');
            $archived=$row['deleted_at']!==null;
            if($operation==='delete'){
                if(!$archived)throw new InvalidArgumentException('Archive this template before permanently deleting it.');
                $this->write('DELETE FROM marketing_inbox_templates WHERE audience_id=? AND id=? AND version=?',[$this->audienceId,$id,$version]);
            }else{
                if(($operation==='archive')===$archived)throw new InvalidArgumentException('This template changed. Reload before trying again.');
                $this->write('UPDATE marketing_inbox_templates SET deleted_at='.($operation==='archive'?'UTC_TIMESTAMP()':'NULL').',version=version+1 WHERE audience_id=? AND id=? AND version=?',[$this->audienceId,$id,$version]);
            }
        });
    }
    public function saveInboxNamed(string $kind,array $input,int $id=0,int $version=0):int
    {
        if(!in_array($kind,['label','template'],true))throw new InvalidArgumentException('Invalid Inbox item.');
        $name=audienceText($input,'name',100);if($name==='')throw new InvalidArgumentException('Enter a name.');
        $subject=$kind==='template'?audienceInboxSubject(audienceText($input,'subject',250)):'';
        $html=$kind==='template'?audienceDesignRichText(audienceText($input,'body_html',30000)):'';
        if($kind==='template'&&audienceInboxPlain($html)==='')throw new InvalidArgumentException('Enter the message template body.');
        $table=$kind==='label'?'marketing_inbox_labels':'marketing_inbox_templates';
        return $this->transaction(function()use($table,$name,$subject,$html,$id,$version,$kind){
            if($id){$row=$this->one("SELECT id,version FROM $table WHERE audience_id=? AND id=? AND deleted_at IS NULL FOR UPDATE",[$this->audienceId,$id]);if(!$row||(int)$row['version']!==$version)throw new InvalidArgumentException('This item changed. Reload before saving.');
                $this->write("UPDATE $table SET name=?,version=version+1".($kind==='template'?',subject=?,body_html=?':'').' WHERE audience_id=? AND id=?',$kind==='template'?[$name,$subject,$html,$this->audienceId,$id]:[$name,$this->audienceId,$id]);return $id;}
            $old=$this->one("SELECT id FROM $table WHERE audience_id=? AND name=? AND deleted_at IS NOT NULL FOR UPDATE",[$this->audienceId,$name]);
            if($old){if($kind==='template')throw new InvalidArgumentException('A template with this name is archived. Restore it from Archived or choose another name.');$this->write("UPDATE $table SET deleted_at=NULL,version=version+1 WHERE audience_id=? AND id=?",[$this->audienceId,$old['id']]);return (int)$old['id'];}
            if($kind==='template')$this->write("INSERT INTO $table(audience_id,name,subject,body_html) VALUES (?,?,?,?)",[$this->audienceId,$name,$subject,$html]);else $this->write("INSERT INTO $table(audience_id,name) VALUES (?,?)",[$this->audienceId,$name]);return (int)$this->db->insert_id;
        });
    }
    public function removeInboxNamed(string $kind,int $id,int $version):void
    {
        if($kind==='template'){$this->inboxTemplateOperation($id,$version,'delete');return;}
        if($kind!=='label')throw new InvalidArgumentException('Invalid Inbox item.');
        $this->write('UPDATE marketing_inbox_labels SET deleted_at=UTC_TIMESTAMP(),version=version+1 WHERE audience_id=? AND id=? AND version=? AND deleted_at IS NULL',[$this->audienceId,$id,$version]);
        if($this->db->affected_rows!==1)throw new InvalidArgumentException('This item changed. Reload before removing it.');
    }
    private function inboxFolderFilter(string $status): array
    {
        $where='t.audience_id=? AND t.last_message_id>0 AND '.self::INBOX_VISIBLE;$p=[$this->audienceId];
        if ($status === 'all') {
            $where .= " AND t.status<>'trash'";
        } else {
            $where .= ' AND t.status=?';
            $p[] = $status === 'review' ? 'todo' : $status;
            if ($status === 'todo' || $status === 'review') {
                $where .= ($status === 'todo' ? ' AND NOT (' : ' AND (').self::UNREVIEWED_SENDER.')';
            }
        }
        return [$where, $p];
    }
    public function inboxList(array $input,bool $withNeighbors=false):array
    {
        $status=in_array($input['status']??'todo',['todo','review','done','trash','all'],true)?($input['status']??'todo'):'todo';
        $source=in_array($input['source']??'',['email','contact','survey','direct'],true)?$input['source']:'';
        $sort=($input['sort']??'')==='oldest'?'oldest':'newest';
        $direction=$sort==='oldest'?'ASC':'DESC';
        $q=audienceText($input,'q',100);$label=max(0,(int)($input['label']??0));$unread=($input['unread']??'')==='1';
        [$where, $p] = $this->inboxFolderFilter($status);
        $folder = self::INBOX_FOLDER_SQL;
        if($source!==''){$where.=' AND t.source=?';$p[]=$source;}
        if($label){$where.=' AND EXISTS(SELECT 1 FROM marketing_inbox_thread_labels tl JOIN marketing_inbox_labels l ON l.audience_id=tl.audience_id AND l.id=tl.label_id AND l.deleted_at IS NULL WHERE tl.audience_id=t.audience_id AND tl.thread_id=t.id AND tl.label_id=?)';$p[]=$label;}
        if($q!==''){$where.=' AND (LOCATE(?,t.subject)>0 OR LOCATE(?,t.sender_email)>0 OR LOCATE(?,t.sender_name)>0 OR EXISTS(SELECT 1 FROM marketing_inbox_messages sm WHERE sm.audience_id=t.audience_id AND sm.thread_id=t.id AND LOCATE(?,sm.body_text)>0))';array_push($p,$q,$q,$q,$q);}
        $read='COALESCE((SELECT last_read_id FROM marketing_inbox_read_state rs WHERE rs.audience_id=t.audience_id AND rs.thread_id=t.id AND rs.user_id='.(int)$this->actorId.'),0)';
        if($unread)$where.=" AND t.last_message_id>$read";
        $size = audiencePageSize($input);
        $total = (int)$this->one("SELECT COUNT(*) n FROM marketing_inbox_threads t WHERE $where",$p)['n'];
        $page = max(1,min(max(1,(int)ceil($total/$size)),(int)($input['page']??1)));
        $offset = ($page-1)*$size;
        // One neighbor on each side keeps the conversation arrows usable across
        // pages. Scrolling uses the last observed activity and ID to avoid drift.
        $previousId = $nextId = null;
        $edge = $input['inbox_edge'] ?? '';
        $seek = $withNeighbors && !in_array($status,['review','trash'],true) && is_string($edge)
            && preg_match('/^(before|after):(\d{4}-\d{2}-\d{2} (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:[.]\d{1,6})?):([1-9]\d{0,18})$/D',$edge,$parts)
            && validIsoDate(substr($parts[2],0,10));
        if ($seek) {
            if ($parts[1]==='before') $direction = $direction==='ASC' ? 'DESC' : 'ASC';
            $op = $direction==='ASC' ? '>' : '<';
            $where .= " AND (t.last_activity_at $op ? OR (t.last_activity_at=? AND t.id $op ?))";
            array_push($p,$parts[2],$parts[2],(int)$parts[3]);
            $offset=0;
        }
        $lead = (int)($withNeighbors && $offset>0);
        $items = $this->all("SELECT t.*,$folder folder,t.last_message_id>$read unread,LEFT(m.body_text,180) preview,m.direction,
            (SELECT COUNT(*) FROM marketing_inbox_messages history
                WHERE history.audience_id=t.audience_id AND history.thread_id=t.id) message_count
            FROM marketing_inbox_threads t JOIN marketing_inbox_messages m ON m.id=t.last_message_id AND m.audience_id=t.audience_id
            WHERE $where ORDER BY t.last_activity_at $direction,t.id $direction LIMIT ? OFFSET ?",
            [...$p,$size+$lead+(int)$withNeighbors,$offset-$lead]);
        if ($lead) $previousId = array_shift($items)['id'] ?? null;
        if (count($items)>$size) $nextId = array_pop($items)['id'];
        if ($seek && $parts[1]==='before') $items = array_reverse($items);
        $itemLabels=[];
        if($items){$ids=array_column($items,'id');foreach($this->all('SELECT tl.thread_id,l.name FROM marketing_inbox_thread_labels tl JOIN marketing_inbox_labels l ON l.id=tl.label_id AND l.audience_id=tl.audience_id AND l.deleted_at IS NULL WHERE tl.audience_id=? AND tl.thread_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY l.name',[$this->audienceId,...$ids])as$l)$itemLabels[$l['thread_id']][]=$l['name'];}
        $forwardStates=$this->inboxForwardStates(array_column($items,'id'));
        foreach($items as&$item){
            if ($item['direction'] === 'comment') $item['preview'] = audienceInboxNoteDisplay($item['preview']);
            $item['labels']=$itemLabels[$item['id']]??[];
            $item['forward_state']=$forwardStates[$item['id']]??'';
        }unset($item);
        $visible = self::INBOX_VISIBLE;
        $counts=['todo'=>0,'review'=>0,'done'=>0,'trash'=>0,'all'=>0];foreach($this->all("SELECT $folder folder,COUNT(*) n FROM marketing_inbox_threads t WHERE t.audience_id=? AND t.last_message_id>0 AND $visible GROUP BY folder",[$this->audienceId])as$r){$counts[$r['folder']]=(int)$r['n'];if($r['folder']!=='trash')$counts['all']+=(int)$r['n'];}
        $sources=['email'=>0,'contact'=>0,'survey'=>0,'direct'=>0];foreach($this->all("SELECT source,COUNT(*) n FROM marketing_inbox_threads t WHERE audience_id=? AND last_message_id>0 AND status<>'trash' AND $visible GROUP BY source",[$this->audienceId])as$r)$sources[$r['source']]=(int)$r['n'];
        return ['per_page'=>$size]+compact('items','previousId','nextId','total','page','status','source','q','label','unread','sort','counts','sources');
    }
    /** Resolve both positions in the Inbox's default newest-first order at click time. */
    public function inboxReplyEmailPosition(int $messageId): array
    {
        $folder = self::INBOX_FOLDER_SQL;
        $email = $this->one("SELECT m.thread_id,t.last_activity_at,$folder AS folder,
            (SELECT COUNT(*) FROM marketing_inbox_messages newer
                WHERE newer.audience_id=m.audience_id AND newer.thread_id=m.thread_id
                AND (newer.occurred_at,newer.id) > (m.occurred_at,m.id)) AS newer_messages
            FROM marketing_inbox_messages m JOIN marketing_inbox_threads t ON t.audience_id=m.audience_id AND t.id=m.thread_id
            WHERE m.audience_id=? AND m.id=? AND m.direction IN ('inbound','outbound') AND NOT ".self::DONOR_MAIL_SQL,
            [$this->audienceId, $messageId]);
        if (!$email) throw new InvalidArgumentException('This message is no longer available in Inbox.');

        // Needs Review also has a stored status of todo, but isn't in the To Do list.
        $status = in_array($email['folder'], ['todo', 'trash'], true) ? $email['folder'] : 'all';
        [$where, $params] = $this->inboxFolderFilter($status);
        $newer = $this->one("SELECT COUNT(*) AS n FROM marketing_inbox_threads t
            WHERE $where AND (t.last_activity_at,t.id) > (?,?)",
            [...$params, $email['last_activity_at'], $email['thread_id']]);
        return ['status'=>$status, 'thread_id'=>$email['thread_id'],
            'newer_threads'=>(int)$newer['n'], 'newer_messages'=>(int)$email['newer_messages']];
    }
    public function inboxThread(int $id,bool $lock=false):array
    {
        $t=$this->one('SELECT t.*, '.self::INBOX_FOLDER_SQL.' AS folder FROM marketing_inbox_threads t WHERE t.audience_id=? AND t.id=? AND '.self::INBOX_VISIBLE.($lock?' FOR UPDATE':''),[$this->audienceId,$id]);
        if(!$t)throw new InvalidArgumentException('This conversation is unavailable in this audience.');
        $t['contact']=$t['contact_id']?$this->one('SELECT id,email,first_name,last_name,email_status,is_archived FROM marketing_contacts WHERE audience_id=? AND id=? AND deleted_at IS NULL AND LOWER(email)=LOWER(?)',[$this->audienceId,$t['contact_id'],$t['sender_email']]):null;
        $t['labels']=array_map('intval',array_column($this->all('SELECT label_id FROM marketing_inbox_thread_labels WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]),'label_id'));
        return $t;
    }
    /** The review menu and the write both use the sender stored on the conversation. */
    public function inboxSenderReview(string $email, bool $lock = false): array
    {
        $match = $this->one('SELECT id,is_archived FROM marketing_contacts
            WHERE audience_id=? AND email=? AND deleted_at IS NULL'.($lock ? ' FOR UPDATE' : ''),
            [$this->audienceId, $email]);
        if ($match) return ['state'=>$match['is_archived'] ? 'archived' : 'match', 'id'=>(int)$match['id']];
        $deleted = $this->one('SELECT email_hash FROM marketing_deleted_emails WHERE audience_id=? AND email_hash=?',
            [$this->audienceId, hash('sha256', strtolower($email))]);
        return ['state'=>$deleted ? 'deleted' : 'new'];
    }

    /** Only the Bridge review path stores a campaign recipient and two server-derived
     * references on an unverified email. Ordinary unverified routes have neither. */
    public function inboxCampaignSuggestion(array $thread, int $contactId, bool $lock = false): ?array
    {
        if ($thread['folder'] !== 'review' || $thread['source'] !== 'email' || $thread['sender_verified']
            || $thread['contact_id'] !== null || !$thread['source_ref'] || protonCorrespondenceRecipient() === null) return null;
        $row = $this->one("SELECT c.first_name,c.last_name,c.email,p.name AS campaign,m.references_json,
                r.provider_message_id,r.provider_region,r.message_id
            FROM marketing_campaign_recipients r
            JOIN marketing_contacts c ON c.audience_id=r.audience_id AND c.id=r.contact_id
            JOIN marketing_campaign_deliveries d ON d.audience_id=r.audience_id AND d.id=r.delivery_id
            JOIN marketing_campaigns p ON p.audience_id=d.audience_id AND p.id=d.campaign_id
            JOIN marketing_inbox_messages m ON m.audience_id=r.audience_id AND m.thread_id=? AND m.id=?
            JOIN marketing_inbox_routes rt ON rt.audience_id=r.audience_id AND rt.source='email'
                AND rt.reference_id=0 AND rt.enabled=1
            JOIN marketing_inbox_settings s ON s.audience_id=r.audience_id AND s.gateway_confirmed=1
            WHERE r.audience_id=? AND r.id=? AND r.contact_id=? AND r.email_hash=?
                AND r.provider='ses' AND r.state='accepted' AND r.message_id LIKE '<mm-reply-%'
                AND c.is_archived=0 AND c.deleted_at IS NULL AND p.deleted_at IS NULL
                AND m.direction='inbound' AND m.sender_email=c.email AND m.rfc_message_id=''"
            .($lock ? ' FOR SHARE' : ''), [$thread['id'], $thread['last_inbound_id'], $this->audienceId,
                $thread['source_ref'], $contactId, audienceDispatchEmailHash($thread['sender_email'])]);
        if (!$row || $row['email'] === null || strtolower($row['email']) !== $thread['sender_email']) return null;
        $parent = audienceSesReplyId((string)$row['provider_message_id'], (string)$row['provider_region']);
        if (!$parent || audienceJson($row['references_json']) !== [$parent, audienceInboxReplyReference($row['message_id'])]) return null;
        return ['name'=>trim($row['first_name'].' '.$row['last_name']), 'campaign'=>$row['campaign']];
    }

    /** Return the destination profile when the resolved item leaves the Inbox. */
    public function linkInboxSender(int $threadId, int $version, bool $create, ?array $campaignMatch = null): ?int
    {
        return $this->transaction(function () use ($threadId, $version, $create, $campaignMatch) {
            $thread = $this->inboxThread($threadId, true);
            $donor = audienceIsDonorMail($thread);
            if ((int)$thread['version'] !== $version || $thread['contact'] || ($donor && $thread['folder'] !== 'review')) {
                throw new InvalidArgumentException('This conversation changed. Reload before linking.');
            }
            $email = audienceInboxEmail($thread['sender_email']);
            $review = $this->inboxSenderReview($email, true);
            if ($campaignMatch !== null && ($create || $review['state'] !== 'match'
                || $campaignMatch['contact'] !== $review['id'] || $campaignMatch['recipient'] !== (int)$thread['source_ref']
                || !$this->inboxCampaignSuggestion($thread, $review['id'], true))) {
                throw new InvalidArgumentException('This campaign match changed. Reload to review the sender.');
            }
            if ($create) {
                if ($thread['folder'] !== 'review' || $review['state'] !== 'new') {
                    throw new InvalidArgumentException('Only new senders in Needs Review can be added. Reload to review this sender.');
                }
                $name = trim($thread['sender_name']);
                $parts = str_contains($name, '@') ? [] : preg_split('/\s+/u', $name, 2);
                $contactId = $this->savePerson([
                    'email'=>$email, 'email_status'=>'non-subscribed',
                    'first_name'=>$parts[0] ?? '', 'last_name'=>$parts[1] ?? '',
                ], origin: $donor ? 'Donor correspondence' : 'sent message to info@');
            } else {
                if ($review['state'] !== 'match') {
                    throw new InvalidArgumentException('No active connection matches this address. Reload to review this sender.');
                }
                $contactId = $review['id'];
            }
            $this->write('UPDATE marketing_inbox_threads SET contact_id=?,status=?,version=version+1
                WHERE audience_id=? AND id=? AND version=?', [$contactId, $donor ? 'done' : $thread['status'], $this->audienceId, $threadId, $version]);
            if ($this->db->affected_rows !== 1) throw new InvalidArgumentException('This conversation changed. Reload before linking.');
            return $donor ? $contactId : null;
        });
    }

    /** Only the reader folds quoted mail. Proton imports already check the configured recipient. */
    public function inboxTeamQuotes(array $messages): array
    {
        $mailbox = $this->audienceId === 1 ? protonCorrespondenceRecipient() : null;
        if (!$mailbox) return [];
        $quotes = [];
        foreach ($messages as $message) {
            if ($message['direction'] !== 'inbound' || !isset($message['email_subject'])) continue;
            $parts = audienceInboxTeamQuote($message['body_text'], $mailbox);
            if ($parts) $quotes[(int)$message['id']] = $parts;
        }
        if (!$quotes) return [];

        // A conversation can mix delivery routes. Check each gateway message against
        // the team mailbox or the audience's signed campaign reply address.
        $slots = implode(',', array_fill(0, count($quotes), '?'));
        $otherRecipients = $this->all("SELECT m.id,e.gateway_address,e.to_addresses,e.cc_addresses,r.id AS campaign_route_id
            FROM marketing_inbox_messages m
            JOIN inbound_email_messages e ON e.deduplication_hash=UNHEX(m.source_key)
            LEFT JOIN marketing_inbox_routes r ON r.audience_id=m.audience_id AND r.source='email' AND r.reference_id=0
            WHERE m.audience_id=? AND m.id IN ($slots) AND NOT JSON_CONTAINS(e.to_addresses,JSON_QUOTE(?))",
            [$this->audienceId, ...array_keys($quotes), $mailbox]);
        foreach ($otherRecipients as $row) {
            try {
                if ($row['campaign_route_id'] !== null && audienceInboxHasRouteRecipient($row, (int)$row['campaign_route_id'])) continue;
            } catch (InvalidArgumentException|RuntimeException) {
                // Leave the full message visible if the gateway or signing key is unavailable.
            }
            unset($quotes[(int)$row['id']]);
        }
        return $quotes;
    }

    /** Use the loaded page first. Resolve older parents together, in the same order as history. */
    private function inboxNoteParents(array $messages, int $thread, int $before, int $page, int $size): array
    {
        $parents = [];
        $needed = array_filter(array_column($messages, 'parent_id'));
        if (!$needed) return [];
        foreach ($messages as $message) {
            if ($message['direction'] === 'comment') {
                $parents[$message['id']] = ['occurred_at'=>$message['occurred_at'], 'page'=>$page];
            }
        }
        $missing = array_diff(array_unique($needed), array_keys($parents));
        if ($missing) {
            $slots = implode(',', array_fill(0, count($missing), '?'));
            $rows = $this->all("SELECT id, occurred_at, position_in_thread FROM (
                SELECT id, occurred_at, direction, ROW_NUMBER() OVER (ORDER BY occurred_at DESC, id DESC) position_in_thread
                FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=?".($before ? ' AND id<?' : '')."
                ) history WHERE direction='comment' AND id IN ($slots)",
                [$this->audienceId, $thread, ...($before ? [$before] : []), ...$missing]);
            foreach ($rows as $row) {
                $parents[$row['id']] = ['occurred_at'=>$row['occurred_at'], 'page'=>1+intdiv((int)$row['position_in_thread']-1,$size)];
            }
        }
        return $parents;
    }

    public function inboxMessages(int $thread,int $before=0,int $page=1,int $size=100):array
    {
        // Validate audience ownership without loading the contact and labels for every history page.
        $source = $this->one('SELECT source,source_ref FROM marketing_inbox_threads t WHERE audience_id=? AND id=? AND '.self::INBOX_VISIBLE, [$this->audienceId,$thread]);
        if (!$source) {
            throw new InvalidArgumentException('This conversation is unavailable in this audience.');
        }
        $size=audiencePageSize(['per_page'=>$size],'per_page',100);$page=max(1,$page);
        // Mail may arrive out of order. Page by message time, with a stable tie-breaker.
        $messages=$this->all("SELECT m.*,(".self::PROTON_REPLY_SQL.") proton_reply,
                s.state delivery_state,s.error_message delivery_error,s.provider_message_id,
                u.username note_username,CONCAT_WS(' ',TRIM(u.first_name),TRIM(u.last_name)) note_author
            FROM marketing_inbox_messages m
            LEFT JOIN marketing_service_mail s ON s.id=m.service_mail_id AND s.audience_id=m.audience_id
            LEFT JOIN users u ON m.direction='comment' AND u.id=m.actor_id
            WHERE m.audience_id=? AND m.thread_id=?".($before?' AND m.id<?':'').'
            ORDER BY m.occurred_at DESC, m.id DESC LIMIT ? OFFSET ?',
            [...($before?[$this->audienceId,$thread,$before]:[$this->audienceId,$thread]),$size,($page-1)*$size]);
        $events=[];$attachments=[];
        $mailIds=array_values(array_unique(array_filter(array_column($messages,'service_mail_id'))));
        if($mailIds)foreach($this->all('SELECT service_mail_id,event_type,event_at FROM marketing_inbox_delivery_events WHERE audience_id=? AND service_mail_id IN ('.implode(',',array_fill(0,count($mailIds),'?')).') ORDER BY id',[$this->audienceId,...$mailIds])as$row){$id=$row['service_mail_id'];unset($row['service_mail_id']);$events[$id][]=$row;}
        if ($messages && !audienceIsDonorMail($source)) {
            foreach ($this->all('SELECT message_id,id,filename,mime_type,byte_size FROM marketing_inbox_attachments WHERE audience_id=? AND message_id IN ('.implode(',',array_fill(0,count($messages),'?')).') ORDER BY id',[$this->audienceId,...array_column($messages,'id')]) as $row) {
                $id = $row['message_id'];
                unset($row['message_id']);
                $attachments[$id][] = $row;
            }
        }
        $forwards = $this->inboxAcceptedForwards(array_column($messages, 'id'));
        $parents = $this->inboxNoteParents($messages, $thread, $before, $page, $size);
        foreach ($messages as &$m) {
            if ($m['direction'] === 'comment') {
                $m['body_html'] = audienceInboxNoteDisplay($m['body_html']);
                $m['body_text'] = audienceInboxNoteDisplay($m['body_text']);
                if ($m['parent_id']) $m['parent_note'] = $parents[$m['parent_id']] ?? null;
            }
            $m['delivery_events'] = $events[(int)$m['service_mail_id']] ?? [];
            $m['attachments'] = $attachments[$m['id']] ?? [];
            $m['forwards'] = $forwards[$m['id']] ?? [];
        }
        unset($m);
        return array_reverse($messages);
    }
    public function inboxMarkRead(int $id, bool $read, ?int $through=null, ?int $observed=null): void
    {
        $this->transaction(function () use ($id,$read,$through,$observed) {
            $thread = $this->inboxThread($id,true);
            // Trusted, explicit whole-thread actions may omit the boundary. The
            // browser always supplies the highest message actually rendered.
            $boundary = $read ? ($through ?? (int)$thread['last_message_id']) : 0;
            if ($read && (!$boundary || !$this->one('SELECT id FROM marketing_inbox_messages
                WHERE audience_id=? AND thread_id=? AND id=?',[$this->audienceId,$id,$boundary]))) {
                throw new InvalidArgumentException('Refresh this conversation before marking it read.');
            }
            $key = [$this->audienceId,$id,$this->actorId];
            $current = $this->one('SELECT last_read_id FROM marketing_inbox_read_state
                WHERE audience_id=? AND thread_id=? AND user_id=? FOR UPDATE',$key);
            // A manual unread in another tab takes precedence over a delayed POST.
            if ($read && $observed!==null && $current && (int)$current['last_read_id']===0 && $observed!==0) {
                throw new InvalidArgumentException('This conversation was marked unread. Refresh to continue.');
            }
            $update = $read ? 'GREATEST(last_read_id,VALUES(last_read_id))' : '0';
            $this->write("INSERT INTO marketing_inbox_read_state(audience_id,thread_id,user_id,last_read_id)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE last_read_id=$update",[...$key,$boundary]);
            if ($read) $this->write('UPDATE marketing_inbox_notifications SET read_at=UTC_TIMESTAMP()
                WHERE audience_id=? AND thread_id=? AND user_id=? AND message_id<=? AND read_at IS NULL',[...$key,$boundary]);
        });
    }
    public function inboxThreadOperation(int $id,int $version,string $operation,array $input=[]):void
    {
        $lock='mm-inbox-'.$this->audienceId.'-'.$id;
        if((int)$this->one('SELECT GET_LOCK(?,0) acquired',[$lock])['acquired']!==1)throw new InvalidArgumentException('A message is being sent. Wait for its receipt before changing this conversation.');
        try{$this->transaction(function()use($id,$version,$operation,$input){
            $t=$this->inboxThread($id,true);if((int)$t['version']!==$version)throw new InvalidArgumentException('This conversation changed. Reload before continuing.');
            if (audienceIsDonorMail($t) && !in_array($operation, ['trash','restore','purge'], true)) {
                throw new InvalidArgumentException('Review the donor sender or move this copy to Trash.');
            }
            if($operation==='restore'&&$t['status']!=='trash')throw new InvalidArgumentException('Only conversations in Trash can be restored.');
            if($operation==='todo'&&$t['status']!=='done')throw new InvalidArgumentException('Only conversations in Done can be reopened.');
            if(in_array($operation,['trash','purge'],true)&&$this->inboxForwardingInstalled())$this->cancelInboxForwards($id,$operation==='purge');
            if(in_array($operation,['todo','done','trash','restore'],true)){
                if($operation==='trash')$this->write("UPDATE marketing_service_mail s JOIN marketing_inbox_messages m ON m.service_mail_id=s.id AND m.audience_id=s.audience_id SET s.state='cancelled',s.error_message='The conversation was moved to Trash.' WHERE m.audience_id=? AND m.thread_id=? AND (s.state='queued' OR (s.state='processing' AND s.delivery_started_at IS NULL))",[$this->audienceId,$id]);
                $status=$operation==='restore'?$t['previous_status']:$operation;
                $this->write('UPDATE marketing_inbox_threads SET previous_status=?,status=?,version=version+1 WHERE audience_id=? AND id=?',[$t['status']==='trash'?$t['previous_status']:$t['status'],$status,$this->audienceId,$id]);
            }elseif($operation==='purge'){
                if($t['status']!=='trash')throw new InvalidArgumentException('Move this conversation to Trash before permanently deleting it.');
                // Keep delivery receipts, but remove frozen message payloads and stop unsent mail.
                $cancel="s.state=IF(s.state='queued' OR (s.state='processing' AND s.delivery_started_at IS NULL),'cancelled',s.state),s.payload_ciphertext=''";
                $this->write("UPDATE marketing_service_mail s JOIN marketing_inbox_messages m ON m.service_mail_id=s.id AND m.audience_id=s.audience_id SET $cancel WHERE m.audience_id=? AND m.thread_id=? AND s.kind='inbox'",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_service_mail s JOIN marketing_inbox_drafts d ON d.service_mail_id=s.id AND d.audience_id=s.audience_id SET $cancel WHERE d.audience_id=? AND d.thread_id=? AND s.kind='inbox'",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_service_mail s JOIN marketing_inbox_notifications n ON n.email_mail_id=s.id AND n.audience_id=s.audience_id SET $cancel WHERE n.audience_id=? AND n.thread_id=? AND s.kind='inbox-alert'",[$this->audienceId,$id]);
                $this->write("UPDATE marketing_inbox_routes SET enabled=0 WHERE audience_id=? AND source='thread' AND reference_id=?",[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_attachments WHERE audience_id=? AND (message_id IN (SELECT id FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=?) OR draft_id IN (SELECT id FROM marketing_inbox_drafts WHERE audience_id=? AND thread_id=?))',[$this->audienceId,$this->audienceId,$id,$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_notifications WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_read_state WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_thread_labels WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_presence WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_drafts WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write('DELETE FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                $this->write("DELETE FROM marketing_inbox_threads WHERE audience_id=? AND id=? AND status='trash' AND version=?",[$this->audienceId,$id,$version]);
                if($this->db->affected_rows!==1)throw new InvalidArgumentException('This conversation changed. Reload before continuing.');
            }elseif($operation==='labels'){
                $labels=audienceIds($input['labels']??[]);if(count($labels)>100)throw new InvalidArgumentException('Choose up to 100 labels.');
                foreach($labels as$label)if(!$this->one('SELECT id FROM marketing_inbox_labels WHERE audience_id=? AND id=? AND deleted_at IS NULL',[$this->audienceId,$label]))throw new InvalidArgumentException('Choose an existing label.');
                $this->write('DELETE FROM marketing_inbox_thread_labels WHERE audience_id=? AND thread_id=?',[$this->audienceId,$id]);
                foreach($labels as$label)$this->write('INSERT INTO marketing_inbox_thread_labels(audience_id,thread_id,label_id) VALUES (?,?,?)',[$this->audienceId,$id,$label]);
                $this->write('UPDATE marketing_inbox_threads SET version=version+1 WHERE audience_id=? AND id=?',[$this->audienceId,$id]);
            }else throw new InvalidArgumentException('Choose a supported conversation action.');
        });if($operation==='purge'&&function_exists('recordAuditEvent'))recordAuditEvent($this->db,['event_type'=>'marketing_inbox_conversation_purged','actor_user_id'=>$this->actorId,'actor_username'=>$this->actorLabel,'entity_type'=>'marketing_inbox_threads','entity_id'=>$id,'details'=>'Conversation and Inbox content permanently deleted.']);}finally{$this->one('SELECT RELEASE_LOCK(?) released',[$lock]);}
    }
    public function inboxBulkThreadOperation(mixed $selected,string $operation):int
    {
        if(!in_array($operation,['restore','todo','purge'],true))throw new InvalidArgumentException('Choose a supported conversation action.');
        if(!is_array($selected)||!array_is_list($selected)||!$selected||count($selected)>1000)throw new InvalidArgumentException('Select up to 1,000 conversations.');
        $versions=[];
        foreach($selected as$value){
            if(!is_string($value)||!preg_match('/\A([1-9][0-9]*):([1-9][0-9]*)\z/D',$value,$match))throw new InvalidArgumentException('Reload the list and select conversations again.');
            $id=filter_var($match[1],FILTER_VALIDATE_INT);$version=filter_var($match[2],FILTER_VALIDATE_INT);
            if($id===false||$version===false||isset($versions[$id]))throw new InvalidArgumentException('Reload the list and select conversations again.');
            $versions[$id]=$version;
        }
        ksort($versions,SORT_NUMERIC);
        $this->transaction(function()use($versions,$operation){
            foreach($versions as$id=>$version)$this->inboxThreadOperation($id,$version,$operation);
        });
        return count($versions);
    }
    private function inboxNotify(int $thread,int $message,string $kind,bool $inAppOnly=false):void
    {
        $this->write("INSERT IGNORE INTO marketing_inbox_notifications(audience_id,user_id,thread_id,message_id,kind,email_checked_at)
            SELECT ?,id,?,?,?,IF(?,UTC_TIMESTAMP(),NULL) FROM users WHERE role IN ('admin','editor') AND account_status='active' AND id<>?",
            [$this->audienceId,$thread,$message,$kind,(int)$inAppOnly,$this->actorId]);
    }
    public function inboxComment(int $id,string $html,int $parent=0,bool $inAppOnly=false):int
    {
        [$html, $text] = audienceInboxNoteContent($html);
        return $this->transaction(function()use($id,$html,$text,$parent,$inAppOnly){
            $t=$this->inboxThread($id,true);
            if (audienceIsDonorMail($t)) throw new InvalidArgumentException('Donor correspondence is read-only.');
            if($parent&&!$this->one("SELECT id FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=? AND id=? AND direction='comment'",[$this->audienceId,$id,$parent]))throw new InvalidArgumentException('Choose an internal comment from this conversation.');
            $this->write("INSERT INTO marketing_inbox_messages(audience_id,thread_id,direction,source_key,references_json,sender_name,actor_id,body_text,body_html,parent_id) VALUES (?,?,'comment',?,JSON_ARRAY(),?,?,?,?,?)",[$this->audienceId,$id,bin2hex(random_bytes(32)),$this->actorLabel,$this->actorId,$text,$html,$parent?:null]);$message=(int)$this->db->insert_id;
            $this->write('UPDATE marketing_inbox_threads SET last_message_id=?,last_activity_at=UTC_TIMESTAMP(6),version=version+1 WHERE audience_id=? AND id=?',[$message,$this->audienceId,$id]);
            $this->inboxNotify($id,$message,'comment',$inAppOnly);
            return $message;
        });
    }
    private function lockInboxNote(int $threadId, int $messageId, int $version, bool $isAdmin): array
    {
        $thread = $this->inboxThread($threadId, true);
        $note = $this->one('SELECT direction,actor_id FROM marketing_inbox_messages
            WHERE audience_id=? AND thread_id=? AND id=? FOR UPDATE', [$this->audienceId,$threadId,$messageId]);
        if (!$note || !audienceInboxCanManageNote($note, $this->actorId, $isAdmin)) {
            throw new InvalidArgumentException('Only the author or an administrator can change an internal note.');
        }
        if ((int)$thread['version'] !== $version) {
            throw new InvalidArgumentException('This conversation changed. Refresh it before changing the note.');
        }
        return $thread;
    }

    public function editInboxComment(int $threadId, int $messageId, int $version, string $html, bool $isAdmin): void
    {
        [$html, $text] = audienceInboxNoteContent($html);
        $this->transaction(function () use ($threadId, $messageId, $version, $html, $text, $isAdmin) {
            $this->lockInboxNote($threadId, $messageId, $version, $isAdmin);
            $this->write('UPDATE marketing_inbox_messages SET body_html=?,body_text=?
                WHERE audience_id=? AND thread_id=? AND id=?', [$html,$text,$this->audienceId,$threadId,$messageId]);
            $this->write('UPDATE marketing_inbox_threads SET version=version+1 WHERE audience_id=? AND id=?',
                [$this->audienceId,$threadId]);
        });
    }

    public function deleteInboxComment(int $threadId, int $messageId, int $version, bool $isAdmin): void
    {
        $this->transaction(function () use ($threadId, $messageId, $version, $isAdmin) {
            $thread = $this->lockInboxNote($threadId, $messageId, $version, $isAdmin);
            $key = [$this->audienceId,$threadId,$messageId];
            // Only the note's own alerts are affected, including any still waiting for delivery.
            $this->write("UPDATE marketing_service_mail s JOIN marketing_inbox_notifications n
                ON n.audience_id=s.audience_id AND n.email_mail_id=s.id
                SET s.state='cancelled',s.payload_ciphertext=''
                WHERE n.audience_id=? AND n.thread_id=? AND n.message_id=? AND s.kind='inbox-alert'
                AND (s.state='queued' OR (s.state='processing' AND s.delivery_started_at IS NULL))", $key);
            $this->write('DELETE FROM marketing_inbox_notifications WHERE audience_id=? AND thread_id=? AND message_id=?', $key);
            // Keep teammates' replies as standalone notes.
            $this->write("UPDATE marketing_inbox_messages SET parent_id=NULL
                WHERE audience_id=? AND thread_id=? AND parent_id=? AND direction='comment'", $key);
            $this->write('DELETE FROM marketing_inbox_messages WHERE audience_id=? AND thread_id=? AND id=?', $key);

            if ((int)$thread['last_message_id'] === $messageId) {
                $latest = $this->one('SELECT id,occurred_at FROM marketing_inbox_messages
                    WHERE audience_id=? AND thread_id=? ORDER BY occurred_at DESC,id DESC LIMIT 1',
                    [$this->audienceId,$threadId]);
                $this->write('UPDATE marketing_inbox_threads SET last_message_id=?,last_activity_at=?,version=version+1
                    WHERE audience_id=? AND id=?', [$latest['id'] ?? 0,$latest['occurred_at'] ?? $thread['created_at'],$this->audienceId,$threadId]);
            } else {
                $this->write('UPDATE marketing_inbox_threads SET version=version+1 WHERE audience_id=? AND id=?',
                    [$this->audienceId,$threadId]);
            }
        });
    }

    private function inboxStoreEmail(array $row, array $attachments): int
    {
        $this->write('INSERT INTO marketing_inbox_messages('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')', array_values($row));
        $message = (int)$this->db->insert_id;
        $total = 0;
        foreach ($attachments as $a) {
            $total += strlen($a['data']);
            if ($total > AUDIENCE_INBOX_ATTACHMENTS_BYTES || count($attachments) > 10) {
                throw new InvalidArgumentException('Attachments exceed the Inbox message limit.');
            }
            $this->write('INSERT INTO marketing_inbox_attachments(audience_id,message_id,filename,mime_type,byte_size,sha256,content) VALUES (?,?,?,?,?,?,?)',
                [$this->audienceId,$message,$a['filename'],$a['content_type'],strlen($a['data']),hash('sha256',$a['data']),$a['data']]);
        }
        return $message;
    }

    /** Fetch metadata only for the requested page. The thread stores the recipient at send time. */
    public function sentDonorEmails(string $start, string $end, ?array $list = null): array
    {
        $params = [$this->audienceId, $start, $end];
        // Count every letter for the pager, but identify repeat recipients across the whole period.
        $byRecipient = $this->inboxAvailable() ? array_column($this->all(
            'SELECT t.contact_id, COUNT(*) AS sent'.self::SENT_DONOR_EMAILS.' GROUP BY t.contact_id', $params
        ), 'sent', 'contact_id') : [];
        $total = array_sum($byRecipient);
        $size = audiencePageSize($list ?? [], 'thank_you_size');
        $state = paginationState($total, $size, $list['thank_you_page'] ?? 1);
        $rows = $list !== null && $total ? $this->all('SELECT m.id, t.sender_email AS recipient, t.subject, m.occurred_at'
            .self::SENT_DONOR_EMAILS.' ORDER BY m.occurred_at DESC, m.id DESC LIMIT ? OFFSET ?',
            [...$params, $size, $state['offset']]) : [];
        return $state + compact('size', 'rows', 'byRecipient');
    }

    public function sentDonorEmail(int $id, string $start, string $end): ?array
    {
        if (!$this->inboxAvailable()) return null;
        return $this->one('SELECT t.subject, m.sender_email AS sender, t.sender_email AS recipient, m.occurred_at, m.body_text,
            (SELECT c.id FROM marketing_contacts c
             WHERE c.id=t.contact_id AND c.audience_id=t.audience_id AND c.deleted_at IS NULL) AS contact_id'
            .self::SENT_DONOR_EMAILS.' AND m.id=?', [$this->audienceId, $start, $end, $id]);
    }

    /** One text-only, read-only profile item per letter. No delivery, notification or consent writes. */
    public function recordDonorCorrespondence(array $target, array $message, bool $incoming, string $text, string $date): void
    {
        $subject = mb_substr(trim($message['subject']), 0, 250) ?: '(No subject)';
        $name = mb_substr($message['sender_name'], 0, 100);
        $this->write("INSERT INTO marketing_inbox_threads
            (audience_id,contact_id,sender_email,sender_name,subject,source,source_ref,sender_verified,status,last_activity_at)
            VALUES (?,?,?,?,?,'direct',?,?,?,?)", [$this->audienceId, $target['contact'], $target['email'],
            $incoming ? $name : '', $subject, AUDIENCE_INBOX_DONOR_MAIL, (int)$target['verified'],
            $target['contact'] ? 'done' : 'todo', $date]);
        $thread = (int)$this->db->insert_id;
        $id = $this->inboxStoreEmail([
            'audience_id'=>$this->audienceId, 'thread_id'=>$thread, 'direction'=>$incoming ? 'inbound' : 'outbound',
            'source_key'=>bin2hex($target['key']), 'rfc_message_id'=>$target['id'],
            'references_json'=>'[]', 'sender_email'=>$message['sender_address'], 'sender_name'=>$name,
            'body_text'=>$text, 'body_html'=>'', 'occurred_at'=>$date,
        ], []);
        $this->write('UPDATE marketing_inbox_threads SET last_message_id=?,last_inbound_id=? WHERE audience_id=? AND id=?',
            [$id, $incoming ? $id : 0, $this->audienceId, $thread]);
    }

    /** The caller holds the matched thread lock and commits the Sent cursor with this copy. */
    public function inboxRecordProtonReply(int $thread, array $message, array $references, string $text, array $attachments, string $sentAt): void
    {
        $row = [
            'audience_id'=>$this->audienceId, 'thread_id'=>$thread, 'direction'=>'outbound',
            'source_key'=>bin2hex($message['deduplication_hash']), 'rfc_message_id'=>'<'.$message['rfc_message_id'].'>',
            'references_json'=>json_encode($references, JSON_THROW_ON_ERROR), 'sender_email'=>$message['sender_address'],
            'sender_name'=>mb_substr($message['sender_name'], 0, 100), 'body_text'=>$text, 'body_html'=>'', 'occurred_at'=>$sentAt,
        ];
        if ($this->inboxForwardingInstalled()) $row['email_subject'] = mb_substr($message['subject'], 0, 250);
        $id = $this->inboxStoreEmail($row, $attachments);
        // A copy of an already-sent reply must not queue delivery, mark incoming mail read or reopen Trash.
        $this->write('UPDATE marketing_inbox_threads SET last_message_id=IF(last_activity_at<=?, ?, last_message_id),
            last_activity_at=GREATEST(last_activity_at,?),version=version+1 WHERE audience_id=? AND id=?',
            [$sentAt,$id,$sentAt,$this->audienceId,$thread]);
    }

    /** The caller may join a collection/inbound transaction, retaining exactly-once effects. */
    public function inboxReceive(string $source,int $reference,string $email,string $name,string $subject,string $text,string $key,bool $verified,array $references=[],int $thread=0,array $attachments=[],bool $inTransaction=false,string $rfcMessageId='',?string $receivedAt=null,bool $protonReply=false):int
    {
        if(!in_array($source,['email','contact','survey','direct'],true))throw new InvalidArgumentException('Invalid message source.');
        if ($source === 'direct' && $reference === AUDIENCE_INBOX_DONOR_MAIL) throw new InvalidArgumentException('Invalid Inbox route.');
        $email=audienceInboxEmail($email);$name=mb_substr(trim($name),0,100);$subject=audienceInboxSubject(mb_substr(preg_replace('/[\x00-\x1f\x7f]/',' ',$subject)??'',0,250))?:'(No subject)';
        if(strlen($text)>AUDIENCE_INBOX_TEXT_BYTES)throw new InvalidArgumentException('The message exceeds the retained text limit.');
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$key))throw new InvalidArgumentException('Invalid message receipt.');
        if(count($references)>20)throw new InvalidArgumentException('The message has too many references.');
        foreach([...$references,...($rfcMessageId!==''?[$rfcMessageId]:[])]as$ref)if(!is_string($ref)||!preg_match('/\A<[A-Za-z0-9.!#$%&\x27*+\/=?^_`{|}~@-]{1,500}>\z/D',$ref))throw new InvalidArgumentException('Invalid message reference.');
        $perform=function()use($source,$reference,$email,$name,$subject,$text,$key,$verified,$references,$thread,$attachments,$rfcMessageId,$receivedAt,$protonReply):int{
            $old=$this->one('SELECT thread_id FROM marketing_inbox_messages WHERE audience_id=? AND source_key=?',[$this->audienceId,$key]);if($old)return (int)$old['thread_id'];
            $labelled = $source === 'direct' && $reference === AUDIENCE_INBOX_PROTON_LABEL;
            $contacts = $verified ? $this->all('SELECT id FROM marketing_contacts WHERE audience_id=? AND LOWER(email)=? AND deleted_at IS NULL AND is_archived=0 LIMIT 2',[$this->audienceId,$email]) : [];
            $contact = count($contacts) === 1 ? $contacts[0] : null;
            $target=$thread;
            if($target){$t=$this->inboxThread($target,true);if(audienceIsDonorMail($t)||strtolower($t['sender_email'])!==$email)throw new InvalidArgumentException('The sender does not match this conversation.');}
            // A matched first newsletter reply starts its own thread. Quoted IDs cannot redirect it.
            if (!$target && !$protonReply && $references && (!$labelled || $contact)) {
                $scope = $labelled ? " AND t.source='direct' AND t.contact_id=?" : '';
                $scope .= ' AND NOT '.self::DONOR_MAIL_SQL;
                $matches = $this->all("SELECT DISTINCT t.id FROM marketing_inbox_threads t
                    JOIN marketing_inbox_messages m ON m.thread_id=t.id AND m.audience_id=t.audience_id
                    WHERE t.audience_id=? AND LOWER(t.sender_email)=? $scope
                    AND NOT (t.source='email' AND t.sender_verified=0 AND t.source_ref>0)
                    AND (JSON_OVERLAPS(m.references_json,CAST(? AS JSON)) OR m.rfc_message_id IN ("
                    .implode(',',array_fill(0,count($references),'?')).')) LIMIT 2',
                    [$this->audienceId,$email,...($labelled ? [$contact['id']] : []),json_encode($references,JSON_THROW_ON_ERROR),...$references]);
                if (count($matches)===1) $target=(int)$matches[0]['id'];
            }
            if(!$target){$this->write('INSERT INTO marketing_inbox_threads(audience_id,contact_id,sender_email,sender_name,subject,source,source_ref,sender_verified) VALUES (?,?,?,?,?,?,?,?)',[$this->audienceId,$contact['id']??null,$email,$name,$subject,$source,$reference,(int)$verified]);$target=(int)$this->db->insert_id;}
            $messageId=$rfcMessageId;
            $row=['audience_id'=>$this->audienceId,'thread_id'=>$target,'direction'=>'inbound','source_key'=>$key,'rfc_message_id'=>$messageId,
                'references_json'=>json_encode($references,JSON_THROW_ON_ERROR),'sender_email'=>$email,'sender_name'=>$name,'body_text'=>$text,'body_html'=>''];
            if ($receivedAt !== null) $row['occurred_at'] = $receivedAt;
            if(in_array($source,['email','direct'],true)&&$this->inboxForwardingInstalled())$row['email_subject']=$subject;
            $message=$this->inboxStoreEmail($row, $attachments);
            // Keep the preview and activity time together when older mail is labeled later.
            $this->write("UPDATE marketing_inbox_threads SET
                last_activity_at=COALESCE(IF(last_message_id=0,?,GREATEST(last_activity_at,?)),UTC_TIMESTAMP(6)),
                last_message_id=IF(last_message_id=0 OR ? IS NULL OR last_activity_at<=?, ?, last_message_id),
                last_inbound_id=?,status='todo',sender_verified=GREATEST(sender_verified,?),version=version+1
                WHERE audience_id=? AND id=?",[$receivedAt,$receivedAt,$receivedAt,$receivedAt,$message,$message,(int)$verified,$this->audienceId,$target]);
            // Filing historical correspondence must never reset an existing one-to-one opt-out.
            if($verified && !$labelled && !$protonReply)$this->write('INSERT INTO marketing_inbox_preferences(audience_id,email_hash,last_inbound_at) VALUES (?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE last_inbound_at=UTC_TIMESTAMP(6)',[$this->audienceId,hash('sha256',$email)]);
            if ($labelled ? $contact !== null : ($source !== 'email' || $verified)) {
                $this->inboxNotify($target, $message, 'inbound', inAppOnly: $labelled || $protonReply);
            }
            return $target;
        };
        return $inTransaction?$perform():$this->transaction($perform);
    }
    public function inboxNotificationSettings():array{return $this->one('SELECT * FROM marketing_inbox_user_settings WHERE audience_id=? AND user_id=?',[$this->audienceId,$this->actorId])??['browser_alerts'=>0,'email_alerts'=>0,'version'=>0];}
    public function saveInboxNotificationSettings(int $version,array $input):void
    {
        $this->transaction(function()use($version,$input){$old=$this->one('SELECT version FROM marketing_inbox_user_settings WHERE audience_id=? AND user_id=? FOR UPDATE',[$this->audienceId,$this->actorId]);if((int)($old['version']??0)!==$version)throw new InvalidArgumentException('Notification settings changed. Reload before saving.');$this->write('INSERT INTO marketing_inbox_user_settings(audience_id,user_id,browser_alerts,email_alerts) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE browser_alerts=VALUES(browser_alerts),updated_at=IF(email_alerts<>VALUES(email_alerts),CURRENT_TIMESTAMP(6),updated_at),email_alerts=VALUES(email_alerts),version=version+1',[$this->audienceId,$this->actorId,(int)(($input['browser_alerts']??'')==='1'),(int)(($input['email_alerts']??'')==='1')]);});
    }
    public function inboxNotifications(int $after=0):array
    {
        return $this->all('SELECT n.id,n.thread_id,n.kind,n.created_at FROM marketing_inbox_notifications n JOIN marketing_inbox_threads t ON t.audience_id=n.audience_id AND t.id=n.thread_id AND t.status<>\'trash\' WHERE n.audience_id=? AND n.user_id=? AND n.id>? AND n.read_at IS NULL ORDER BY n.id DESC',[$this->audienceId,$this->actorId,$after]);
    }
    public function inboxPresence(int $thread,bool $typing):array
    {
        $this->inboxThread($thread);
        $this->write('INSERT INTO marketing_inbox_presence(audience_id,user_id,thread_id,is_typing,seen_at) VALUES (?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE thread_id=VALUES(thread_id),is_typing=VALUES(is_typing),seen_at=UTC_TIMESTAMP()',[$this->audienceId,$this->actorId,$thread,(int)$typing]);
        return $this->all("SELECT p.user_id,p.is_typing,COALESCE(NULLIF(CONCAT_WS(' ',u.first_name,u.last_name),''),u.username) name FROM marketing_inbox_presence p JOIN users u ON u.id=p.user_id AND u.role IN ('admin','editor') AND u.account_status='active' WHERE p.audience_id=? AND p.thread_id=? AND p.user_id<>? AND p.seen_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 45 SECOND)",[$this->audienceId,$thread,$this->actorId]);
    }
}

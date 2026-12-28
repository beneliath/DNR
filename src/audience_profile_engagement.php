<?php
declare(strict_types=1);

trait AudienceProfileEngagement
{
    public function personInsights(int $person):array
    {
        $this->person($person);
        $rows=$this->analyticsRecipients('1970-01-01 00:00:00',gmdate('Y-m-d H:i:s',time()+1),'filtered',['contact_id'=>$person]);
        $groups=[];foreach($rows as$row)$groups[(int)$row['campaign_id']][]=$row;
        $campaigns=[];
        if($groups)foreach($this->all('SELECT id,name FROM marketing_campaigns WHERE audience_id=? AND id IN ('.implode(',',array_fill(0,count($groups),'?')).') ORDER BY sent_at DESC,id DESC',[$this->audienceId,...array_keys($groups)])as$c)$campaigns[]=$c+['metrics'=>$this->analyticsTotals($groups[(int)$c['id']])];
        return ['totals'=>$this->analyticsTotals($rows),'campaigns'=>$campaigns];
    }

    private function profileCorrespondenceFrom(bool $withContact = false): string
    {
        // Use the recipient at send time, even if the connection's email changes later.
        $from = "FROM marketing_inbox_threads t
            JOIN marketing_inbox_messages m ON m.audience_id=t.audience_id AND m.thread_id=t.id
            LEFT JOIN marketing_service_mail s ON s.audience_id=m.audience_id AND s.id=m.service_mail_id";
        $source = "t.audience_id=? AND t.source IN ('direct','email')";
        $threadMail = "(m.direction='inbound' OR (".self::PROTON_REPLY_SQL."))";
        $sentMail = "(m.direction='outbound' AND s.kind='inbox' AND s.state='accepted')";
        if ($withContact) {
            return "$from JOIN marketing_contacts c ON c.audience_id=t.audience_id
                AND c.id=CASE WHEN $threadMail THEN t.contact_id WHEN $sentMail THEN s.contact_id END
                WHERE $source";
        }
        return "$from WHERE $source AND (($threadMail AND t.contact_id=?) OR ($sentMail AND s.contact_id=?))";
    }

    /** Return the latest matching message per conversation, with a bounded plain-text excerpt. */
    public function searchCorrespondence(string $query, int $limit = 10, int $offset = 0): array
    {
        if (!$this->inboxAvailable() || $query === '') return [];
        $from = $this->profileCorrespondenceFrom(withContact: true);
        $subject = $this->inboxForwardingInstalled() ? 'm.email_subject' : 'NULL';
        return $this->all("SELECT hits.*,
                SUBSTRING(m.body_text,GREATEST(1,CAST(hits.body_at AS SIGNED)-55),320) body
            FROM (
                SELECT c.id contact_id,c.first_name,c.last_name,c.email,c.is_archived,t.id thread_id,t.source,t.source_ref,
                    t.subject,$subject message_subject,m.id message_id,LOCATE(?,m.body_text) body_at,
                    COALESCE(s.delivery_started_at,m.occurred_at) sent_at,
                    ROW_NUMBER() OVER (PARTITION BY t.id ORDER BY COALESCE(s.delivery_started_at,m.occurred_at) DESC,m.id DESC) latest
                $from AND c.deleted_at IS NULL AND t.status<>'trash'
                    AND (NOT ".self::DONOR_MAIL_SQL." OR (t.status='done' AND m.id=t.last_message_id AND t.contact_id=c.id))
                    AND (LOCATE(?,t.subject)>0 OR LOCATE(?,$subject)>0 OR LOCATE(?,m.body_text)>0)
            ) hits JOIN marketing_inbox_messages m ON m.id=hits.message_id
            WHERE hits.latest=1 ORDER BY hits.sent_at DESC,hits.message_id DESC LIMIT ? OFFSET ?",
            [$query, $this->audienceId, $query, $query, $query, $limit, $offset]);
    }

    /** Recent message excerpts only, with the same recipient rules as Correspondence. */
    public function briefingCorrespondence(int $person): array
    {
        if (!$this->inboxAvailable()) return [];
        $from = $this->profileCorrespondenceFrom();
        return $this->all("SELECT m.direction, LEFT(t.subject,160) subject, LEFT(m.body_text,1600) body,
                COALESCE(s.delivery_started_at,m.occurred_at) sent_at
            $from AND t.status<>'trash'
            ORDER BY sent_at DESC,m.id DESC LIMIT 12", [$this->audienceId, $person, $person]);
    }

    /** Subject-only links for an authorized MOED contact briefing. Keep donor letters in MessageMonkey. */
    public function relationshipMessages(int $person, int $limit): array
    {
        if (!$this->inboxAvailable()) return [];
        $from = $this->profileCorrespondenceFrom();
        $subject = $this->inboxForwardingInstalled() ? "NULLIF(m.email_subject,'')" : 'NULL';
        return $this->all("SELECT m.id, m.direction, COALESCE($subject, t.subject) subject,
                COALESCE(s.delivery_started_at,m.occurred_at) sent_at
            $from AND t.status<>'trash' AND NOT ".self::DONOR_MAIL_SQL."
            ORDER BY sent_at DESC,m.id DESC LIMIT ?", [$this->audienceId, $person, $person, $limit]);
    }

    /** One link per Inbox conversation or independent donor letter. */
    public function personCorrespondence(int $person, int $page, int $size, bool $includeRows = true): array
    {
        $size = audiencePageSize(['per_page'=>$size]);
        $from = $this->profileCorrespondenceFrom();
        $params = [$this->audienceId, $person, $person];
        $total = $this->inboxAvailable() ? (int)$this->one("SELECT COUNT(DISTINCT t.id) n $from", $params)['n'] : 0;
        $page = max(1, min($page, (int)ceil($total / $size)));
        $rows = $includeRows && $total ? $this->all("SELECT thread_id, subject, source, source_ref, status, direction, sender, sent_at FROM (
                SELECT t.id thread_id, t.subject, t.source, t.source_ref, t.status, m.direction,
                    CASE WHEN ".self::DONOR_MAIL_SQL." AND m.direction='outbound' THEN m.sender_email
                        ELSE COALESCE(NULLIF(m.sender_name,''), NULLIF(m.sender_email,''), s.actor_label) END sender,
                    COALESCE(s.delivery_started_at,m.occurred_at) sent_at,
                    ROW_NUMBER() OVER (PARTITION BY t.id ORDER BY COALESCE(s.delivery_started_at,m.occurred_at) DESC, m.id DESC) latest
                $from
            ) history WHERE latest=1 ORDER BY sent_at DESC, thread_id DESC LIMIT ? OFFSET ?",
            [...$params, $size, ($page - 1) * $size]) : [];
        return compact('rows', 'total', 'page', 'size');
    }

    /** Fetch only the opened letter for this profile, without files from older imports. */
    public function personDonorLetter(int $person, int $thread): ?array
    {
        return $this->one("SELECT t.subject,t.sender_email AS connection_email,t.sender_verified,
                m.id,m.direction,m.body_text,m.occurred_at
            FROM marketing_inbox_threads t JOIN marketing_inbox_messages m
                ON m.audience_id=t.audience_id AND m.thread_id=t.id AND m.id=t.last_message_id
            WHERE t.audience_id=? AND t.contact_id=? AND t.id=? AND t.status='done' AND ".self::DONOR_MAIL_SQL,
            [$this->audienceId, $person, $thread]);
    }

    /** Metadata only; Inbox content and bodies never enter the profile timeline. */
    public function personActivity(int $person,string|array $type,int $days,int $year,bool $includeInbox,string $direction='desc'):array
    {
        $this->person($person);
        // Giving History has one row per gift. The corresponding audit event records
        // when it was entered and may be missing or obsolete after a sync.
        $union="SELECT CONCAT('contact-',e.id) event_id,e.event_type,e.actor_label,e.details_json,e.created_at
            FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id
            WHERE c.audience_id=? AND c.id=? AND e.event_type NOT IN ('donation_added','donor_link_approved','donor_link_revoked')
            UNION ALL SELECT CONCAT('donation-',LPAD(d.id,20,'0')),'donation_added',d.actor_label,
                JSON_OBJECT('donation_id',d.id,'amount',d.amount),d.donated_at
            FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
            WHERE c.audience_id=? AND c.id=?
            UNION ALL SELECT CONCAT('accepted-',r.id),'email_accepted','Email Delivery',JSON_OBJECT('campaign',m.name,'campaign_id',m.id),r.accepted_at FROM marketing_campaign_recipients r JOIN marketing_campaign_deliveries d ON d.id=r.delivery_id AND d.audience_id=r.audience_id JOIN marketing_campaigns m ON m.id=d.campaign_id AND m.audience_id=d.audience_id WHERE r.audience_id=? AND r.contact_id=? AND r.state='accepted'
            UNION ALL SELECT CONCAT('message-',e.id),CONCAT('email_',e.event_type),'Email activity',
                JSON_OBJECT('campaign',m.name,'campaign_id',m.id,'bot',(COALESCE(e.details_json->>'$.bot','false')='true'),
                    'interaction_location',JSON_EXTRACT(e.details_json,'$.interaction_location'),'bounce',JSON_EXTRACT(e.details_json,'$.bounce'),
                    'message_id',JSON_EXTRACT(e.details_json,'$.message_id'),'bounce_message',CONCAT('campaign-',r.id)),e.event_at
            FROM marketing_message_events e
            JOIN marketing_campaign_recipients r ON r.id=e.recipient_id AND r.audience_id=e.audience_id
            JOIN marketing_campaign_deliveries d ON d.id=r.delivery_id AND d.audience_id=r.audience_id
            JOIN marketing_campaigns m ON m.id=d.campaign_id AND m.audience_id=d.audience_id
            WHERE r.audience_id=? AND r.contact_id=? AND e.event_type<>'send'
                AND (e.event_type<>'hard-bounce' OR e.id=(
                    SELECT b.id FROM marketing_message_events b
                    WHERE b.audience_id=r.audience_id AND b.recipient_id=r.id AND b.event_type='hard-bounce' AND b.source='provider'
                    ORDER BY JSON_CONTAINS_PATH(b.details_json,'one','$.bounce.diagnostic_code') DESC,b.event_at DESC,b.id DESC LIMIT 1
                ))";
        $params=[$this->audienceId,$person,$this->audienceId,$person,$this->audienceId,$person,$this->audienceId,$person];
        if ($this->inboxAvailable()) {
            $union.=" UNION ALL SELECT CONCAT('service-bounce-',m.id),'email_hard-bounce','Email activity',
                    JSON_OBJECT('message_id',m.provider_message_id,'bounce_message',CONCAT('service-',m.id)),MIN(e.event_at)
                FROM marketing_service_mail m
                JOIN marketing_inbox_delivery_events e ON e.audience_id=m.audience_id AND e.service_mail_id=m.id
                WHERE m.audience_id=? AND m.contact_id=? AND m.kind IN ('inbox','subscription-notice') AND e.event_type='hard-bounce'
                GROUP BY m.id,m.provider_message_id";
            array_push($params,$this->audienceId,$person);
        }
        if($includeInbox){
            $union.=" UNION ALL SELECT CONCAT('inbox-',m.id),CONCAT('inbox_',m.direction),'Inbox',JSON_OBJECT('subject',t.subject,'thread_id',t.id),m.occurred_at FROM marketing_inbox_messages m JOIN marketing_inbox_threads t ON t.id=m.thread_id AND t.audience_id=m.audience_id WHERE t.audience_id=? AND t.contact_id=? AND t.status<>'trash' AND NOT ".self::DONOR_MAIL_SQL;
            array_push($params,$this->audienceId,$person);
            // Use the Giving Dashboard's sent-mail filter and only link letters this profile can open.
            $union.=" UNION ALL SELECT CONCAT('donor-',m.id),'thank_you_sent',m.sender_email,
                    JSON_OBJECT('letter_id',t.id,'subject',t.subject),m.occurred_at"
                .self::SENT_DONOR_MAIL." AND t.audience_id=? AND t.contact_id=? AND t.status='done' AND m.id=t.last_message_id";
            array_push($params,$this->audienceId,$person);
        }
        if($includeInbox&&$this->inboxForwardingInstalled()){
            $union.=" UNION ALL SELECT CONCAT('forward-',MIN(s.id)),'inbox_forward',s.actor_label,
                JSON_OBJECT('subject',COALESCE(NULLIF(m.email_subject,''),t.subject),'thread_id',t.id,
                    'recipients',JSON_ARRAYAGG(JSON_OBJECT('email',f.recipient_email,'state',s.state))),MIN(s.created_at)
                FROM marketing_inbox_threads t JOIN marketing_inbox_messages m ON m.audience_id=t.audience_id AND m.thread_id=t.id
                JOIN marketing_inbox_forwards f ON f.audience_id=m.audience_id AND f.message_id=m.id
                JOIN marketing_service_mail s ON s.audience_id=f.audience_id AND s.id=f.service_mail_id
                WHERE t.audience_id=? AND t.contact_id=? AND t.status<>'trash'
                GROUP BY f.batch_key,t.id,t.subject,m.email_subject,s.actor_label";
            array_push($params,$this->audienceId,$person);
        }
        // Include historical types even when a date filter hides all their events.
        $options=$this->all("SELECT DISTINCT YEAR(created_at) year,event_type FROM ($union) activity ORDER BY year DESC,event_type",$params);
        $years=array_values(array_unique(array_map('intval',array_column($options,'year'))));
        $types=array_values(array_unique(array_column($options,'event_type')));
        $where='1=1';
        $filter=is_array($type)?array_values($type):($type===''?[]:[$type]);
        if($filter) $where.=' AND event_type IN ('.implode(',',array_fill(0,count($filter),'?')).')';
        if($year){$where.=' AND created_at>=? AND created_at<?';$filter[]=$year.'-01-01 00:00:00';$filter[]=($year+1).'-01-01 00:00:00';}
        elseif($days){$where.=' AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? DAY)';$filter[]=$days;}
        // Reverse the tie-breaker too, so events with identical timestamps stay in sequence.
        $order=$direction==='asc'?'ASC':'DESC';
        $rows=$this->all("SELECT * FROM ($union) activity WHERE $where ORDER BY created_at $order,event_id $order",[...$params,...$filter]);
        if (in_array('email_hard-bounce',array_column($rows,'event_type'),true)) {
            $numbers=$this->hardBounceHistory($person)['numbers'];
            foreach ($rows as &$row) {
                if ($row['event_type']!=='email_hard-bounce') continue;
                $message=audienceJson($row['details_json'])['bounce_message']??'';
                $row['hard_bounce_number']=$numbers[$message]??null;
            }
            unset($row);
        }
        return ['years'=>$years,'types'=>$types,'total'=>count($rows),'rows'=>$rows];
    }
}

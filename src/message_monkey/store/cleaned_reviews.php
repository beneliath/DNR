<?php
declare(strict_types=1);

trait AudienceCleanedReviews
{
    public const CLEANED_REVIEW_DAYS = 30;

    /**
     * Derive the queue from recorded receipts, including cleanings predating this feature.
     * The window ends at the bounce, so an outstanding review never ages out.
     */
    public function cleanedAddressReviews(?int $contactId = null, bool $pendingOnly = true): array
    {
        $params = [$this->audienceId];
        $scope = '';
        if ($contactId !== null) {
            $scope = ' AND c.id=?';
            $params[] = $contactId;
        }
        // Only a transition into Cleaned opens a case. Another notification for
        // the same message cannot reopen a decision or move the original date.
        $pending = $pendingOnly ? 'HAVING reviewed=0' : '';
        $candidates = $this->all("SELECT c.id, c.email, s.id AS cleaning_id,
                s.details_json->>'$.message_id' AS message_id,
                EXISTS (SELECT 1 FROM marketing_contact_events a
                    WHERE a.contact_id=c.id AND a.event_type='cleaned_review' AND a.id>s.id
                        AND a.details_json->>'$.cleaning_id'=s.id) AS reviewed
            FROM marketing_contacts c
            JOIN marketing_contact_events s ON s.id=(
                SELECT t.id FROM marketing_contact_events t
                WHERE t.contact_id=c.id AND t.event_type IN ('status','subscription_changed')
                    AND t.details_json->>'$.from'<>t.details_json->>'$.to'
                ORDER BY t.id DESC LIMIT 1)
            WHERE c.audience_id=? AND c.email_status='cleaned' AND c.is_archived=0 AND c.deleted_at IS NULL $scope
                AND s.actor_type='provider' AND s.details_json->>'$.source'='hard-bounce'
                AND s.details_json->>'$.to'='cleaned' AND s.details_json->>'$.message_id' IS NOT NULL
                $pending", $params);
        if (!$candidates) return [];

        // Batch lookups by the indexed delivery/contact pair. Match the current
        // address as well as the contact, even when looking up the cleaning itself.
        foreach ($candidates as &$candidate) {
            $candidate['address_hash'] = audienceDispatchEmailHash($candidate['email']);
            unset($candidate['email']);
        }
        unset($candidate);
        $types = "'".implode("','",AUDIENCE_DELIVERY_OUTCOMES)."'";
        $receipts = "SELECT c.contact_id,c.cleaning_id,c.bounced_id,r.provider_message_id AS message_id,
                p.name AS subject,e.event_type,e.event_at
            FROM candidates c
            STRAIGHT_JOIN marketing_campaign_deliveries d ON d.audience_id=?
            STRAIGHT_JOIN marketing_campaign_recipients r ON r.audience_id=d.audience_id
                AND r.delivery_id=d.id AND r.contact_id=c.contact_id AND r.email_hash=c.address_hash
            JOIN marketing_campaigns p ON p.audience_id=d.audience_id AND p.id=d.campaign_id
            JOIN marketing_message_events e ON e.audience_id=r.audience_id AND e.recipient_id=r.id
            WHERE e.source='provider' AND e.event_type IN ($types)";
        $params = [json_encode($candidates, JSON_THROW_ON_ERROR), $this->audienceId];
        if ($this->inboxAvailable()) {
            $receipts .= " UNION ALL SELECT c.contact_id,c.cleaning_id,c.bounced_id,m.provider_message_id,
                    IF(m.kind='inbox','Inbox message','Subscription notice'),e.event_type,e.event_at
                FROM candidates c JOIN marketing_service_mail m ON m.audience_id=? AND m.contact_id=c.contact_id
                    AND m.recipient_hash=c.address_hash AND m.kind IN ('inbox','subscription-notice')
                JOIN marketing_inbox_delivery_events e ON e.audience_id=m.audience_id AND e.service_mail_id=m.id
                WHERE e.event_type IN ($types)";
            $params[] = $this->audienceId;
        }
        // A mail server can accept a message and later bounce it. Count only
        // distinct messages with a delivery receipt and no adverse outcome.
        $params[] = self::CLEANED_REVIEW_DAYS;
        $rows = $this->all("WITH candidates AS (
                SELECT * FROM JSON_TABLE(?, '$[*]' COLUMNS (
                    contact_id INT PATH '$.id', cleaning_id BIGINT PATH '$.cleaning_id',
                    bounced_id VARBINARY(256) PATH '$.message_id',
                    address_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PATH '$.address_hash'
                )) AS j
            ), receipts AS ($receipts), messages AS (
                SELECT contact_id,cleaning_id,bounced_id,CAST(message_id AS BINARY) AS mid,MAX(subject) AS title,
                    MIN(IF(event_type='hard-bounce',event_at,NULL)) AS bounced_at,
                    IF(MIN(event_type='delivered'),MAX(event_at),NULL) AS delivered_at
                FROM receipts WHERE message_id IS NOT NULL
                GROUP BY contact_id,cleaning_id,bounced_id,CAST(message_id AS BINARY)
            )
            SELECT b.contact_id,b.cleaning_id,b.bounced_at,b.title AS bounced_title,
                   d.delivered_at,d.title AS delivered_title
            FROM messages b JOIN messages d ON d.contact_id=b.contact_id AND d.mid<>b.mid
                AND d.delivered_at>=b.bounced_at-INTERVAL ? DAY AND d.delivered_at<b.bounced_at
            WHERE b.mid=b.bounced_id AND b.bounced_at IS NOT NULL
            ORDER BY b.bounced_at,b.contact_id,d.delivered_at DESC,d.mid", $params);
        $reviewed = array_column($candidates, 'reviewed', 'id');
        $reviews = [];
        foreach ($rows as $row) {
            $id = (int)$row['contact_id'];
            $reviews[$id] ??= $row + ['reviewed'=>(bool)$reviewed[$id]];
        }
        return $reviews;
    }

    private function recordCleanedReview(int $id, array $review, string $outcome): void
    {
        $this->event($id, 'cleaned_review', ['cleaning_id'=>(int)$review['cleaning_id'], 'outcome'=>$outcome,
            'delivered_at'=>$review['delivered_at'], 'bounced_at'=>$review['bounced_at']]);
    }

    public function keepAddressCleaned(int $id, int $version, int $cleaningId): void
    {
        $this->transaction(function () use ($id, $version, $cleaningId) {
            $person = $this->person($id, true);
            $review = $this->cleanedAddressReviews($id)[$id] ?? null;
            if ((int)$person['version'] !== $version || !$review || (int)$review['cleaning_id'] !== $cleaningId) {
                throw new InvalidArgumentException('This review changed or was already completed. Reload the connection.');
            }
            $this->recordCleanedReview($id, $review, 'kept_cleaned');
            $this->write('UPDATE marketing_contacts SET version=version+1 WHERE audience_id=? AND id=?', [$this->audienceId,$id]);
        });
    }
}

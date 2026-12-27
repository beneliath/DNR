<?php
declare(strict_types=1);

require_once __DIR__.'/audience_giving_rules.php';
require_once __DIR__.'/audience_pagination.php';

/** Page the display only. All affected gifts are included in the decision and its preview stamp. */
function donorLinkPage(array $rows, array $input, string $key): array
{
    $size=audiencePageSize($input,$key.'_size');
    $page=paginationState(count($rows),$size,$input[$key.'_page']??1);
    return $page+['size'=>$size,'size_key'=>$key.'_size','page_key'=>$key.'_page','anchor'=>'donor-'.$key];
}

/** Only compare identifying fields. None of these values are copied into the audit log. */
function donorLinkIdentity(array $row, array $fields): array
{
    $normalize = static fn(string $s): string => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    $name = trim($row['first_name'].' '.$row['last_name']);
    $keys = ['name'=>$normalize(preg_replace('/^o:\s*/iu', '', $name))];
    $custom = audienceJson($row['custom_json']);
    foreach ($fields as $field) {
        $value = $custom[$field['id']] ?? null;
        if (!$value) continue;
        if ($field['field_type']==='phone' && is_string($value)) {
            $phone = preg_replace('/\D/','',$value);
            if (strlen($phone)===11 && $phone[0]==='1') $phone=substr($phone,1);
            if (strlen($phone)>=10) $keys['phone']=$phone;
        }
        if ($field['field_type']==='address') {
            $parts = audienceAddressParts($value);
            $street = $normalize($parts['address1'].' '.$parts['address2']);
            $postal = $normalize($parts['postal_code']);
            if ($street!=='' && $postal!=='') $keys['address']=$street.'|'.$postal;
        }
    }
    return array_filter($keys);
}

/** Load just the two records during a decision, including any competing link. */
function donorLinkPeople(AudienceStore $store, array $ids = []): array
{
    $filter = $ids ? ' AND c.id IN (?,?)' : ' AND (g.gifts IS NOT NULL OR m.sent_at IS NOT NULL OR l.peer_id IS NOT NULL)';
    $rows = $store->all("SELECT c.id,c.version,c.first_name,c.last_name,c.email,c.email_status,c.is_archived,
            c.created_at,c.custom_json,g.gifts,g.net,m.sent_at,m.letters,l.peer_id,l.event_id,
            (SELECT COUNT(*) FROM marketing_subsplash_profiles p WHERE p.contact_id=c.id AND p.audience_id=c.audience_id) profiles
        FROM marketing_contacts c
        LEFT JOIN (SELECT contact_id,COUNT(*) gifts,SUM(amount)*100 net FROM marketing_donations
            WHERE donated_at<=UTC_TIMESTAMP(6) GROUP BY contact_id) g ON g.contact_id=c.id
        LEFT JOIN (".audienceLatestThanksSql().") m ON m.contact_id=c.id
        LEFT JOIN (".audienceDonorLinksSql().") l ON l.contact_id=c.id
        WHERE c.audience_id=? AND c.deleted_at IS NULL $filter ORDER BY c.id", [null,$store->audienceId,...$ids]);
    $fields = $store->all("SELECT id,field_type FROM marketing_fields WHERE audience_id=?
        AND field_type IN ('phone','address') ORDER BY id",[$store->audienceId]);
    $people = [];
    foreach ($rows as $row) {
        $row['identity']=donorLinkIdentity($row,$fields);
        unset($row['custom_json']);
        $people[(int)$row['id']]=$row;
    }
    return $people;
}

/**
 * A sync can move posted gifts while the old connection retains its import
 * events. Count distinct exact UTC time/net matches, never duplicate events.
 * Restrict both reads to the short list of possible pairs in this audience.
 */
function donorLinkHistory(AudienceStore $store, array $ids): array
{
    if (!$ids) return [];
    $in=implode(',',array_map('intval',$ids));
    $history=[];
    $result=$store->db->execute_query("SELECT e.contact_id,e.details_json
        FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id
        WHERE c.audience_id=? AND c.deleted_at IS NULL AND e.event_type='donation_added'
          AND e.contact_id IN ($in) AND JSON_CONTAINS_PATH(e.details_json,'all','$.donated_at','$.amount')",[$store->audienceId]);
    while ($row=$result->fetch_assoc()) {
        $d=audienceJson($row['details_json']);
        if (!is_string($d['donated_at']??null) || !is_numeric($d['amount']??null)) continue;
        $at=explode('.', $d['donated_at'],2);
        $instant=$at[0].'.'.str_pad($at[1]??'',6,'0');
        $history[$row['contact_id']]['past'][$instant.'|'.round(100*$d['amount'])]=true;
    }
    $result=$store->db->execute_query("SELECT d.contact_id,d.donated_at,CAST(d.amount*100 AS UNSIGNED) cents
        FROM marketing_donations d JOIN marketing_contacts c ON c.id=d.contact_id
        WHERE c.audience_id=? AND c.deleted_at IS NULL AND d.contact_id IN ($in) AND d.donated_at<=UTC_TIMESTAMP(6)",[$store->audienceId]);
    while ($row=$result->fetch_assoc()) {
        $history[$row['contact_id']]['posted'][$row['donated_at'].'|'.$row['cents']]=true;
    }
    return $history;
}

function donorLinkEvidence(array $a, array $b, array $history): array
{
    $first=$history[$a['id']]??[];
    $second=$history[$b['id']]??[];
    $matches=array_intersect_key($first['past']??[],$second['posted']??[])
        + array_intersect_key($second['past']??[],$first['posted']??[]);
    $shared=array_intersect_assoc($a['identity'],$b['identity']);
    // A common name, household address, phone or donation alone is insufficient.
    $eligible=($a['gifts'] && $b['letters'] || $b['gifts'] && $a['letters'])
        && (($matches && $shared) || (isset($shared['name']) && count($shared)>1));
    return ['fields'=>array_keys($shared),'matches'=>count($matches),'eligible'=>(bool)$eligible];
}

/** No automatic actions. Only compare records sharing at least one identity field. */
function donorLinkReview(AudienceStore $store): array
{
    $people=donorLinkPeople($store);
    $pairs=$linked=$index=$possible=[];
    foreach ($people as $id=>$p) {
        if ($p['peer_id']) {
            if ($id < $p['peer_id']) $linked[]=[$id,(int)$p['peer_id']];
            continue;
        }
        foreach ($p['identity'] as $field=>$value) {
            foreach ($index[$field][$value]??[] as $other) {
                if (!(($p['gifts'] && $people[$other]['letters']) || ($p['letters'] && $people[$other]['gifts']))) continue;
                $pairs[$other.':'.$id]=[$other,$id];
                $possible[$other]=$possible[$id]=true;
            }
            $index[$field][$value][]=$id;
        }
    }
    $history=donorLinkHistory($store,array_keys($possible));
    $suggested=[];
    foreach ($pairs as [$a,$b]) {
        $evidence=donorLinkEvidence($people[$a],$people[$b],$history);
        if ($evidence['eligible']) $suggested[]=[$a,$b,$evidence];
    }
    usort($suggested,static fn($a,$b)=>$b[2]['matches']<=>$a[2]['matches']);
    $log=$store->all("SELECT e.contact_id,e.event_type,e.actor_label,e.created_at,e.details_json,
            c.first_name,c.last_name,p.first_name peer_first,p.last_name peer_last
        FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id
        JOIN marketing_contacts p ON p.id=CAST(e.details_json->>'$.peer_id' AS UNSIGNED) AND p.audience_id=c.audience_id
        WHERE c.audience_id=? AND c.deleted_at IS NULL AND p.deleted_at IS NULL AND c.id<p.id
        AND e.event_type IN ('donor_link_approved','donor_link_revoked') ORDER BY e.id DESC LIMIT 50",[$store->audienceId]);
    return compact('people','suggested','linked','log');
}

/** Show every changed gift across all dates, including the effect of undoing a link. */
function donorLinkPreview(AudienceStore $store, int $left, int $right): array
{
    if ($left<1 || $left >= $right) throw new InvalidArgumentException('Select two different connections from the review list.');
    $ids=[$left,$right];
    $people=donorLinkPeople($store,$ids);
    if (count($people)!==2) throw new InvalidArgumentException('A connection is no longer available.');
    [$a,$b]=array_values($people);
    $linked=(int)$a['peer_id']===$right && (int)$b['peer_id']===$left;
    if (!$linked && ($a['peer_id'] || $b['peer_id'])) throw new InvalidArgumentException('One connection is already linked. Review its existing link first.');
    $evidence=donorLinkEvidence($a,$b,donorLinkHistory($store,$ids));
    if (!$linked && !$evidence['eligible']) throw new InvalidArgumentException('There is insufficient evidence for this link. Review the suggested pairs again.');
    $changes=[];
    foreach ($people as $id=>$person) {
        $other=$id===$left?$b:$a;
        if (!$other['sent_at'] || $other['sent_at']<=$person['sent_at']) continue;
        $changes=$store->all("SELECT id,contact_id,donated_at,CAST(amount*100 AS UNSIGNED) cents
            FROM marketing_donations WHERE contact_id=? AND donated_at>=? AND donated_at<?
            ORDER BY donated_at DESC,id DESC",[$id,$person['sent_at']??'1000-01-01',$other['sent_at']]);
    }
    $last=$store->one("SELECT MAX(id) id FROM marketing_contact_events WHERE contact_id IN (?,?)
        AND event_type IN ('donor_link_approved','donor_link_revoked')",$ids);
    $stamp=hash('sha256',json_encode([$store->audienceId,$people,$evidence,$changes,$last],JSON_THROW_ON_ERROR));
    return compact('people','linked','evidence','changes','stamp');
}

function donorLinkDecide(AudienceStore $store, int $left, int $right, array $input): void
{
    if (!hasRole(['admin']) || $store->actorId<1 || $store->actorId!==(int)($_SESSION['user_id']??0)) {
        throw new InvalidArgumentException('Administrator access is required.');
    }
    $reason=audienceText($input,'reason',250);
    if ($reason==='' || ($input['confirmed']??'')!=='1') throw new InvalidArgumentException('Confirm the decision and enter a reason.');
    $store->transaction(static function() use ($store,$left,$right,$input,$reason) {
        // Serialize competing approvals before establishing a consistent preview snapshot.
        $store->all("SELECT id FROM marketing_contacts WHERE audience_id=? AND id IN (?,?) ORDER BY id FOR UPDATE",
            [$store->audienceId,$left,$right]);
        $preview=donorLinkPreview($store,$left,$right);
        $remove=$preview['linked'];
        if (($input['action']??'')!==($remove?'revoke_donor_link':'approve_donor_link')
            || !hash_equals($preview['stamp'],audienceText($input,'preview',64))) {
            throw new InvalidArgumentException('The records changed. Check the updated preview and confirm again.');
        }
        $type=$remove?'donor_link_revoked':'donor_link_approved';
        $details=['decision'=>bin2hex(random_bytes(16)),'reason'=>$reason,'changed_gifts'=>count($preview['changes'])];
        $store->event($left,$type,['peer_id'=>$right]+$details);
        $store->event($right,$type,['peer_id'=>$left]+$details);
    });
}

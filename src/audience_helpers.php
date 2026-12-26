<?php
declare(strict_types=1);
require_once __DIR__.'/user_time_helpers.php';
require_once __DIR__.'/audience_pagination.php';
require_once __DIR__.'/shared/csv.php';

function audienceCanConfigureSubsplash(bool $canDelete): bool
{
    return $canDelete && accountSecurityAccessAllowed() && !isRestrictedDemoSession();
}

final class AudienceRateLimitException extends InvalidArgumentException
{
    public function __construct(public readonly string $publicMessageKey,string $message)
    {
        parent::__construct($message);
    }
}

/** Archive events bind a fresh form confirmation to the current archive decision. */
function audienceLatestArchiveEvent(mysqli $db,int $audience,int $contact):int
{
    return (int)$db->execute_query("SELECT COALESCE(MAX(e.id),0) id FROM marketing_contact_events e JOIN marketing_contacts c ON c.id=e.contact_id WHERE c.audience_id=? AND c.id=? AND e.event_type='contact_archived'",[$audience,$contact])->fetch_assoc()['id'];
}

function audienceConfirmationArchiveAllowed(mysqli $db,int $audience,array $person,int $challenge,?array $context=null):bool
{
    if(!$person['is_archived'])return true;
    if($context===null){
        $event=$db->execute_query("SELECT details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='collection-confirmation' AND JSON_UNQUOTE(JSON_EXTRACT(details_json,'$.challenge_id'))=? ORDER BY id DESC LIMIT 1",[$person['id'],(string)$challenge])->fetch_assoc();
        $context=audienceJson($event['details_json']??'');
    }
    $archive=$context['archive_event_id']??null;
    return is_int($archive)&&$archive>=0&&$archive===audienceLatestArchiveEvent($db,$audience,(int)$person['id']);
}

const AUDIENCE_STATUSES = ['non-subscribed', 'subscribed', 'unsubscribed', 'pending', 'cleaned', 'no_email_address'];

function audienceStatusLabel(string $status): string
{
    return $status === 'no_email_address' ? 'No Email Address' : ucfirst($status);
}
const AUDIENCE_PERMISSION_EVENT_TYPES=['contact_added','subscription_changed','subscription-confirmed','status','collection-converted'];

/** One address per line; validate the complete list before queuing any changes. */
function audienceUnsubscribeAddresses(string $input): array
{
    $addresses=[];
    foreach(preg_split('/\R/u',$input)?:[]as$index=>$line){
        $email=strtolower(trim($line));if($email==='')continue;
        if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid email address on line '.($index+1).'.');
        $addresses[$email]=$email;
        if(count($addresses)>5000)throw new InvalidArgumentException('Unsubscribe up to 5,000 email addresses at a time.');
    }
    if(!$addresses)throw new InvalidArgumentException('Enter at least one email address.');
    return array_values($addresses);
}

function audienceText(array $input, string $key, int $max = 100): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Invalid ' . str_replace('_', ' ', $key) . '.');
    }
    $value = trim($value);
    if (mb_strlen($value) > $max || str_contains($value, "\0")) {
        throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $key)) . ' is too long or contains invalid characters.');
    }
    return $value;
}

/** Accept both existing single-type bookmarks and the Overview checkboxes. */
function audienceActivityFilters(array $input): array
{
    $values = $input['activity_type'] ?? [];
    if (!is_array($values)) $values = [$values];
    $types = [];
    foreach ($values as $value) {
        $type = audienceText(['activity_type'=>$value], 'activity_type');
        if ($type !== '') $types[] = $type;
    }
    return array_values(array_unique($types));
}

function audienceContactInput(array $input, bool $allowMissingEmail = false): array
{
    $email = strtolower(audienceText($input, 'email', 254));
    $status = audienceText($input, 'email_status');
    if ($allowMissingEmail && $email === '' && $status === 'no_email_address') {
        $email = null;
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if (!in_array($status, AUDIENCE_STATUSES, true) || ($email !== null && $status === 'no_email_address')) {
        throw new InvalidArgumentException('Choose a valid subscription status.');
    }
    $tags = [];
    foreach (explode(',', audienceText($input, 'tags', 2000)) as $name) {
        $name = trim($name);
        if ($name === '') continue;
        if (mb_strlen($name) > 100) throw new InvalidArgumentException('Tag names must be 100 characters or fewer.');
        $tags[mb_strtolower($name)] = $name;
    }
    if (count($tags) > 20) throw new InvalidArgumentException('Choose up to 20 tags per connection.');
    return [
        'email' => $email, 'first_name' => audienceText($input, 'first_name'),
        'last_name' => audienceText($input, 'last_name'), 'email_status' => $status,
        'source' => audienceText($input, 'source') ?: 'Manual Entry',
        'notes' => audienceText($input, 'notes', 10000), 'tags' => array_values($tags),
        'consent_note' => audienceText($input, 'consent_note', 1000),
    ];
}

function audienceRequireConsent(array $data, ?array $previous, bool $allowCleanedResubscribe = false): void
{
    $newSubscription = $previous === null || $previous['email_status'] !== 'subscribed'
        || strcasecmp($previous['email'], $data['email']) !== 0;
    if ($data['email_status'] === 'subscribed' && $newSubscription && $data['consent_note'] === '') {
        throw new InvalidArgumentException('Record when and how this connection gave permission before marking them subscribed.');
    }
    // Only an authorized profile edit or bulk subscription may restore a cleaned address with recorded consent.
    if ($previous !== null && $previous['email_status'] === 'cleaned'
        && $data['email_status'] !== 'cleaned' && strcasecmp($previous['email'], $data['email']) === 0
        && !($allowCleanedResubscribe && $data['email_status'] === 'subscribed')) {
        throw new InvalidArgumentException('A cleaned email address remains suppressed. An Editor or Admin can restore it through Subscription Status or bulk Subscribe with consent and a permission record.');
    }
}

function audienceFilters(array $input): array
{
    $status = audienceText($input, 'status');
    if ($status !== '' && !in_array($status, AUDIENCE_STATUSES, true)) {
        throw new InvalidArgumentException('Unknown subscription status.');
    }
    return ['q' => audienceText($input, 'q', 254), 'status' => $status,
        'tag' => audienceText($input, 'tag'), 'source' => audienceText($input, 'source'),
        'archived' => ($input['archived'] ?? '') === '1' ? '1' : '0'];
}

/** Only fixed SQL fragments enter the query; every filter value is bound. */
function audienceWhere(array $filters): array
{
    $sql = 'c.is_archived = ?';
    $params = [(int) $filters['archived']];
    if ($filters['q'] !== '') {
        $sql .= " AND (LOCATE(?, c.email) > 0 OR LOCATE(?, CONCAT(c.first_name, ' ', c.last_name)) > 0)";
        array_push($params, $filters['q'], $filters['q']);
    }
    foreach (['status' => 'email_status', 'source' => 'source'] as $filter => $column) {
        if ($filters[$filter] !== '') {
            $sql .= ' AND c.' . $column . ' = ?';
            $params[] = $filters[$filter];
        }
    }
    if ($filters['tag'] !== '') {
        $sql .= ' AND EXISTS (SELECT 1 FROM marketing_contact_tags ct JOIN marketing_tags t ON t.id = ct.tag_id WHERE ct.contact_id = c.id AND t.name = ?)';
        $params[] = $filters['tag'];
    }
    return [$sql, $params];
}

function audienceEvent(mysqli $db, int $id, int $actor, string $type, array $details): void
{
    $db->execute_query('INSERT INTO marketing_contact_events (contact_id, actor_user_id, event_type, details_json) VALUES (?, ?, ?, ?)',
        [$id, $actor, $type, json_encode($details, JSON_THROW_ON_ERROR)]);
}

function audienceSaveContact(mysqli $db, array $input, int $id, int $version, int $actor): int
{
    $data = audienceContactInput($input);
    $db->begin_transaction();
    try {
        $previous = $id > 0 ? $db->execute_query('SELECT * FROM marketing_contacts WHERE id = ? FOR UPDATE', [$id])->fetch_assoc() : null;
        if ($id > 0 && (!$previous || (int) $previous['version'] !== $version)) {
            throw new InvalidArgumentException('This connection changed or is unavailable. Reload before editing.');
        }
        audienceRequireConsent($data, $previous);
        $values = [$data['email'], $data['first_name'], $data['last_name'], $data['email_status'], $data['source'], $data['notes']];
        if ($id > 0) {
            $db->execute_query('UPDATE marketing_contacts SET email=?, first_name=?, last_name=?, email_status=?, source=?, notes=?, version=version+1 WHERE id=?', [...$values, $id]);
        } else {
            $db->execute_query('INSERT INTO marketing_contacts (email, first_name, last_name, email_status, source, notes) VALUES (?, ?, ?, ?, ?, ?)', $values);
            $id = (int) $db->insert_id;
        }
        $db->execute_query('DELETE FROM marketing_contact_tags WHERE contact_id=?', [$id]);
        $assignedTags = [];
        foreach ($data['tags'] as $tag) {
            $db->execute_query('INSERT INTO marketing_tags (name) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$tag]);
            $tagId = (int) $db->insert_id;
            if (isset($assignedTags[$tagId])) continue;
            $assignedTags[$tagId] = true;
            $db->execute_query('INSERT INTO marketing_contact_tags (contact_id, tag_id) VALUES (?, ?)', [$id, $tagId]);
        }
        audienceEvent($db, $id, $actor, $previous ? 'contact_updated' : 'contact_added', [
            'previous_email' => $previous['email'] ?? null,
            'email' => $data['email'], 'previous_status' => $previous['email_status'] ?? null,
            'status' => $data['email_status'], 'consent_note' => $data['consent_note'],
        ]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollback();
        if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) {
            throw new InvalidArgumentException('This email address already belongs to a connection, including archived connections. Open that connection to update it.');
        }
        throw $error;
    }
}

function audienceArchiveContact(mysqli $db, int $id, int $version, bool $archive, int $actor): void
{
    $db->begin_transaction();
    try {
        $db->execute_query('UPDATE marketing_contacts SET is_archived=?, version=version+1 WHERE id=? AND version=?', [(int) $archive, $id, $version]);
        if ($db->affected_rows !== 1) throw new InvalidArgumentException('This connection changed or is unavailable. Reload and try again.');
        audienceEvent($db, $id, $actor, $archive ? 'contact_archived' : 'contact_restored', []);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}

function audienceCsvCell(string $value): string
{
    return spreadsheetCsvText($value);
}

/** Conversion is recorded only when a signup actually becomes subscribed. */
function audiencePermissionStatus(array $details,string $type):string
{
    return (string)($details['to']??$details['status']??($type==='collection-converted'?'subscribed':(($details['action']??'')==='unsubscribe'?'unsubscribed':'')));
}

/** Preserve source dates without inventing a timezone or treating an import as consent. */
function audienceMarketingDetails(array $person, ?array $permissionEvent, ?array $importEvent): array
{
    $status=$person['email_status'];
    $label=match($status){'subscribed'=>'Opt In','unsubscribed'=>'Opt Out','cleaned'=>'Cleaned','pending'=>'Requested',default=>'Added'};
    $source=(string)$person['source'];$raw='';$isImport=$importEvent&&(!$permissionEvent||(int)$importEvent['id']>(int)$permissionEvent['id']);
    if($isImport){
        $detail=audienceJson($importEvent['details_json']);$metadata=$detail['source_metadata']??[];
        $source=(string)($metadata['SOURCE']??$source);
        $keys=match($status){'subscribed'=>['OPTIN_TIME','CONFIRM_TIME'],'unsubscribed'=>['UNSUB_TIME'],'cleaned'=>['CLEAN_TIME'],default=>[]};
        foreach($keys as$key){$candidate=(string)($metadata[$key]??'');if($candidate!==''&&!str_starts_with($candidate,'0000-')){$raw=$candidate;break;}}
    }elseif($permissionEvent){
        $detail=audienceJson($permissionEvent['details_json']);
        $eventStatus=audiencePermissionStatus($detail,(string)($permissionEvent['event_type']??''));
        if($eventStatus===$status)$raw=$permissionEvent['created_at'];
    }
    $date='';$datetime='';$note=$isImport?'Original Mailchimp timestamp; the export does not specify its time zone.':'Recorded in UTC';
    if($raw!==''&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/',$raw)){
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',substr($raw,0,19),new DateTimeZone('UTC'));$errors=DateTimeImmutable::getLastErrors();
        if($parsed&&(!$errors||(!$errors['warning_count']&&!$errors['error_count']))){$date=$isImport?$parsed->format('M j, Y, g:i A').' (timezone not recorded)':formatUserTimestamp($parsed);$datetime=$parsed->format('Y-m-d\TH:i:s').($isImport?'':'Z');}
    }
    return ['label'=>$label,'date'=>$date,'datetime'=>$datetime,'source'=>$source,'note'=>$note];
}

/** Use the same Inbox permissions for profile navigation and direct tab requests. */
function audienceProfileTabs(bool $canManage): array
{
    $tabs = ['overview'=>'Overview', 'insights'=>'Insights', 'notes'=>'Notes'];
    if ($canManage) $tabs['correspondence'] = 'Correspondence';
    return $tabs + ['giving'=>'Giving', 'settings'=>'Settings'];
}

/** Native history is stored in UTC; do not guess a zone for imported permission dates. */
function audienceProfileDate(string $value): string
{
    return formatUserTimestamp($value);
}

/** Selection values use the same language codes accepted by connection settings. */
function audienceLanguageOptions(string $current=''):array
{
    $languages=[''=>'Not Set','ar'=>'Arabic','bg'=>'Bulgarian','ca'=>'Catalan','zh'=>'Chinese','hr'=>'Croatian','cs'=>'Czech','da'=>'Danish','nl'=>'Dutch','en'=>'English','en-US'=>'English (United States)','en-GB'=>'English (United Kingdom)','et'=>'Estonian','fi'=>'Finnish','fr'=>'French','de'=>'German','el'=>'Greek','he'=>'Hebrew','hi'=>'Hindi','hu'=>'Hungarian','id'=>'Indonesian','it'=>'Italian','ja'=>'Japanese','ko'=>'Korean','lv'=>'Latvian','lt'=>'Lithuanian','ms'=>'Malay','no'=>'Norwegian','fa'=>'Persian','pl'=>'Polish','pt'=>'Portuguese','pt-BR'=>'Portuguese (Brazil)','ro'=>'Romanian','ru'=>'Russian','sr'=>'Serbian','sk'=>'Slovak','sl'=>'Slovenian','es'=>'Spanish','sw'=>'Swahili','sv'=>'Swedish','th'=>'Thai','tr'=>'Turkish','uk'=>'Ukrainian','ur'=>'Urdu','vi'=>'Vietnamese'];
    if($current!==''&&!isset($languages[$current]))$languages[$current]=$current;
    return $languages;
}

/** Pipe-delimited list cells use CSV quoting so names may contain pipes and quotes. */
function audienceListCell(array $values): string
{
    if (!$values) return '';
    $stream=fopen('php://temp','w+');
    fputcsv($stream,array_values($values),'|','"','');rewind($stream);
    $result=stream_get_contents($stream);fclose($stream);
    return substr($result,0,-1);
}
function audienceParseListCell(string $value): array
{
    if (trim($value)==='') return [];
    return array_values(array_filter(array_map(static fn($v)=>trim((string)$v),str_getcsv($value,'|','"','')),static fn($v)=>$v!==''));
}

/** Remember the Connections sort in this browser for the current account and user. */
function audienceConnectionSortPreference(array $input,array $sortColumns,int $userId):array
{
    $default=['sort'=>'created_at','direction'=>'desc'];
    $valid=static fn(array $value):bool=>is_string($value['sort']??null)
        &&in_array($value['sort'],$sortColumns,true)
        &&in_array($value['direction']??null,['asc','desc'],true);
    $requested=['sort'=>$input['sort']??null,'direction'=>$input['direction']??'desc'];
    if($userId<1)return $valid($requested)?$requested:$default;

    $cookieName='dnr_mm_connection_sort_'.substr(hash('sha256',currentAccountKey().':'.$userId),0,24);
    $cookie=$_COOKIE[$cookieName]??null;
    $stored=is_string($cookie)?json_decode($cookie,true):null;
    $remembered=is_array($stored)&&$valid($stored)
        ?['sort'=>$stored['sort'],'direction'=>$stored['direction']]:$default;
    if(!$valid($requested))return $remembered;

    $encoded=json_encode($requested,JSON_THROW_ON_ERROR);
    if($cookie!==$encoded&&!headers_sent()){
        setcookie($cookieName,$encoded,[
            'expires'=>time()+365*86400,
            // The primary account also supports root URLs on localhost.
            'path'=>accountIsPrimary()?'/':accountCookiePath(),
            'secure'=>requestUsesHttps()||applicationRequiresHttps(),
            'httponly'=>true,
            'samesite'=>'Lax',
        ]);
        $_COOKIE[$cookieName]=$encoded;
    }
    return $requested;
}

/** Date columns use typed values, with empty dates last in either direction. */
function audienceConnectionOrder(string $sort,string $direction,array $fields):string
{
    $direction=$direction==='asc'?'ASC':'DESC';
    if($sort==='all_time_giving')return "all_time_giving $direction,c.id $direction";
    foreach($fields as$field)if($field['field_type']==='date'&&$sort==='custom:'.(int)$field['id']){
        $value="JSON_UNQUOTE(JSON_EXTRACT(c.custom_json,'$.\"".(int)$field['id']."\"'))";
        $date="CASE WHEN $value REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN CAST($value AS DATE) ELSE NULL END";
        return "($date IS NULL) ASC,$date $direction,c.id $direction";
    }
    if(!in_array($sort,['email','first_name','last_name','email_status','source','created_at','updated_at'],true))$sort='created_at';
    return "c.$sort $direction,c.id $direction";
}

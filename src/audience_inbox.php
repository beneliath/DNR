<?php
declare(strict_types=1);
require_once __DIR__.'/audience_design.php';
require_once __DIR__.'/account_mail_helpers.php';

const AUDIENCE_INBOX_ATTACHMENT_BYTES=5*1024*1024;
const AUDIENCE_INBOX_ATTACHMENTS_BYTES=6*1024*1024;
const AUDIENCE_INBOX_TEXT_BYTES=1_000_000;
const AUDIENCE_INBOX_INTERNAL_NOTE_MAX = 4000;
// Direct conversations normally use source_ref 0. Imported copies have explicit sources.
const AUDIENCE_INBOX_PROTON_LABEL=1;
const AUDIENCE_INBOX_DONOR_MAIL=2;
const AUDIENCE_INBOX_FOLDERS=['todo'=>'To Do','review'=>'Needs Review','done'=>'Done','all'=>'All Conversations','trash'=>'Trash'];

function audienceIsDonorMail(array $thread): bool
{
    return $thread['source'] === 'direct' && (int)($thread['source_ref'] ?? 0) === AUDIENCE_INBOX_DONOR_MAIL;
}

function audienceDownloadMailAttachment(array $file): void
{
    header('Content-Type: '.$file['mime_type']);
    header('Content-Disposition: attachment; filename="attachment"; filename*=UTF-8\'\''.rawurlencode($file['filename']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('Content-Length: '.strlen($file['content']));
    echo $file['content'];
}

/**
 * Split the displayed reply at a mail client's attribution to our exact mailbox.
 * The stored message, search results and forwarded copy retain the full text.
 * @return array{reply:string,quote:string,after:string}|null
 */
function audienceInboxTeamQuote(string $text, string $mailbox): ?array
{
    if ($mailbox === '' || stripos($text, $mailbox) === false) return null;
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $address = preg_quote($mailbox, '~');
    // Some clients quote the attribution itself. A wrapped header must not consume a new "On ..." line.
    $sender = '(?:<'.$address.'>|(?<!\S)'.$address.')';
    $attribution = '~^([\h>]*)On\h+[^\n@]{1,250}(?:\n(?![\h>]*On\h)[^\n@]{0,160})?'.$sender.'\s+wrote:\h*\n~imu';
    if (!preg_match($attribution, $text, $match, PREG_OFFSET_CAPTURE)) return null;
    [$header, $start] = $match[0];
    $body = $start + strlen($header);
    if (!preg_match('/\S/u', $text, $first, PREG_OFFSET_CAPTURE, $body)) return null;

    // Preserve a connection's own response below explicitly quoted lines.
    $end = strlen($text);
    if ($first[0][0] === '>' || str_contains($match[1][0], '>')) {
        if (preg_match('/^\h*[^>\s]/mu', $text, $next, PREG_OFFSET_CAPTURE, $body)) $end = $next[0][1];
        if (!preg_match('/[^>\s]/u', substr($text, $body, $end - $body))) return null;
    }
    return [
        'reply' => rtrim(substr($text, 0, $start)),
        'quote' => rtrim(substr($text, $start, $end - $start)),
        'after' => substr($text, $end),
    ];
}

function audienceInboxInternalNote(mixed $note): string
{
    // Browsers submit textarea line breaks as CRLF but count each as one character.
    if (is_string($note)) $note = str_replace(["\r\n", "\r"], "\n", $note);
    return audienceText(['note' => $note], 'note', AUDIENCE_INBOX_INTERNAL_NOTE_MAX);
}

function audienceInboxInstalled(mysqli $db):bool
{
    if(!(int)$db->query("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='marketing_inbox_settings'")->fetch_assoc()['n'])return false;
    return (int)($db->query('SELECT runtime_version FROM marketing_inbox_settings WHERE audience_id=1')->fetch_assoc()['runtime_version']??0)===1;
}
function audienceInboxEmail(string $value):string
{
    $value=strtolower(trim($value));
    if(strlen($value)>254||!filter_var($value,FILTER_VALIDATE_EMAIL)||preg_match('/[\x00-\x20\x7f]/',$value))throw new InvalidArgumentException('Enter one valid email address.');
    return $value;
}
function audienceInboxRouteReceiptsInstalled(mysqli $db):bool
{
    return (int)$db->query("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='marketing_inbox_route_receipts'")->fetch_assoc()['n']===1;
}
function audienceInboxSubject(string $value):string
{
    if(mb_strlen($value)>250||preg_match('/[\x00-\x1f\x7f]/',$value))throw new InvalidArgumentException('Use a subject up to 250 characters without line breaks.');
    return trim($value);
}
function audienceInboxPlain(string $html):string
{
    return trim(html_entity_decode(strip_tags(preg_replace('/<\/(?:p|div|li|h[1-6])>|<br\s*\/?\s*>/i',"\n",$html)??$html),ENT_QUOTES|ENT_HTML5,'UTF-8'));
}
function audienceInboxCanManageNote(array $message, int $actor, bool $isAdmin): bool
{
    return $actor > 0 && $message['direction'] === 'comment'
        && ($isAdmin || (int)($message['actor_id'] ?? 0) === $actor);
}

function audienceInboxNoteAuthor(array $message): string
{
    $username = trim($message['note_username'] ?? '');
    $name = trim($message['note_author'] ?? '');
    if ($username === '') return trim($message['sender_name'] ?? '') ?: 'Former team member';
    return $name !== '' && $name !== $username ? $name.' ('.$username.')' : $username;
}

/** Use the current assignment heading in history and previews without rewriting saved notes. */
function audienceInboxNoteDisplay(string $content): string
{
    $pattern = str_starts_with($content, '<p>')
        ? '~\A(<p>Reply task)(?: #\d+)? sent to(?= <strong>[^<]+</strong>\.</p>)~'
        : '~\A(Reply task)(?: #\d+)? sent to(?= [^\r\n]+\.(?:\r?\n|$))~';
    return preg_replace($pattern, '$1 assigned to', $content) ?? $content;
}

/** @return array{string,string} Sanitized HTML and its searchable text. */
function audienceInboxNoteContent(string $html): array
{
    $html = audienceDesignRichText($html);
    $text = audienceInboxPlain($html);
    if (!preg_match('/\S/u', $text)) throw new InvalidArgumentException('Enter an internal note.');
    return [$html, $text];
}

function audienceInboxReferences(string $headers, bool $includeMessageId = true):array
{
    $out=[];
    $headers=preg_replace('/\r?\n[ \t]+/',' ',$headers)??'';
    $fields = $includeMessageId ? 'Message-ID|In-Reply-To|References' : 'In-Reply-To|References';
    if(preg_match_all('/^(?:'.$fields.'):([^\r\n]{1,8000})/mi',$headers,$matches))foreach($matches[1]as$value){
        if(preg_match_all('/<[A-Za-z0-9.!#$%&\x27*+\/=?^_`{|}~@-]{1,500}>/',$value,$ids))foreach($ids[0]as$id)$out[$id]=true;
    }
    return array_slice(array_keys($out),-20);
}
function audienceInboxAutoReply(string $headers):bool
{
    $headers=preg_replace('/\r?\n[ \t]+/',' ',$headers)??'';
    return (bool)preg_match('/^(?:Auto-Submitted:\s*(?!no\b)\S+|X-Autoreply:\s*yes|X-Autorespond:\s*yes|Precedence:\s*(?:bulk|junk|list)\b)/mi',$headers);
}
/** File names/MIME/bytes are all validated; downloads never execute or render inline. */
function audienceInboxAttachment(string $name,string $bytes,bool $scan=true):array
{
    if($bytes===''||strlen($bytes)>AUDIENCE_INBOX_ATTACHMENT_BYTES)throw new InvalidArgumentException('Each attachment must be no larger than 5 MB.');
    $name=basename(str_replace('\\','/',$name));$name=preg_replace('/[\x00-\x1f\x7f]/','',$name)??'';
    if($name===''||mb_strlen($name)>180)throw new InvalidArgumentException('Choose an attachment with a file name up to 180 characters.');
    $types=['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif'];
    $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));$mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if(!isset($types[$extension])||$mime!==$types[$extension])throw new InvalidArgumentException('Use a PDF, JPG, PNG or GIF attachment with its matching file extension.');
    if($mime==='application/pdf'&&!str_starts_with($bytes,'%PDF-'))throw new InvalidArgumentException('This PDF is invalid.');
    if(str_starts_with($mime,'image/')&&(!($info=@getimagesizefromstring($bytes))||($info['mime']??'')!==$mime||($info[0]??0)*($info[1]??0)>40_000_000))throw new InvalidArgumentException('This image is invalid or exceeds 40 million pixels.');
    if($scan&&getenv('DNR_DOCUMENT_SCANNING')==='1'){
        require_once __DIR__.'/document_scanning_helpers.php';$stream=fopen('php://temp','w+b');
        try{fwrite($stream,$bytes);rewind($stream);if(!scanDocumentStream($stream,strlen($bytes)))throw new InvalidArgumentException('The attachment failed its security scan.');}
        finally{fclose($stream);}
    }
    return ['filename'=>$name,'content_type'=>$mime,'data'=>$bytes,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
}
function audienceInboxContext(array $person,array $audience):array
{
    return ['FNAME'=>(string)($person['first_name']??''),'LNAME'=>(string)($person['last_name']??''),'EMAIL'=>(string)($person['email']??''),'LIST:COMPANY'=>(string)($audience['name']??'')];
}

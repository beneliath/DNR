<?php
declare(strict_types=1);
require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/../src/audience_inbox_email.php';
$checks=0;
$expect=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);$checks++;};
$url='https://example.test/audiences/audience.php?view=inbox&thread=42';
putenv('DNR_PUBLIC_BASE_URL=https://example.test/a/shalom-in-messiah');
$email=audienceInboxAlertEmail($url,true,'inbound','America/Chicago',new DateTimeImmutable('2026-12-13T00:00:00Z'));
$expect(str_starts_with($email['subject'],'[Sample]'),'Samples are clearly labeled');
$expect(str_contains($email['text'],$url)&&str_contains($email['html'],'Open Inbox'),'Both alternatives contain an Inbox destination');
$expect(!preg_match('/ASCII Art Cat|\(_Y_\.\)|Do you see Him\?/',$email['html'].$email['text']),'Inbox alerts exclude dashboard artwork and its caption');
$expect(str_contains($email['html'],'#f5f6fb')&&str_contains($email['html'],'#5146ce'),'Alert uses the digest palette');
$expect(str_contains($email['html'],'view=inbox&amp;thread=42'),'HTML URLs are escaped');
$images=audienceInboxAlertInlineImages($email['inline_images']);
$expect($images===[],'New notifications have no embedded logo attachments');
$doc=new DOMDocument();@$doc->loadHTML($email['html']);
foreach($doc->getElementsByTagName('img')as$img)$expect(str_starts_with($img->getAttribute('src'),'https://'),'Every email graphic loads from a remote HTTPS URL');
$expect(str_contains($email['html'],'/assets/dnr-logo-email.svg?'),'MOED masthead uses the remote SVG logo');
$logo=new DOMDocument();$expect($logo->load(__DIR__.'/../src/assets/dnr-logo-email.svg')&&$logo->documentElement->localName==='svg'&&$logo->getElementsByTagName('image')->length===0,'MOED email logo is a standalone vector SVG');
$expect($doc->getElementsByTagName('img')->length===1&&!str_contains($email['html'],'audience-logo-email.png')
    &&str_contains($email['html'],'MessageMonkey · Audience Inbox'),'Only the MOED logo appears alongside the MessageMonkey name');
$expect(!str_contains($email['html'],'@import') && substr_count($email['html'],'url(')===1
    &&substr_count($email['html'],'https://example.test/a/shalom-in-messiah/assets/daily-email-landscape.png?')===2,
    'The background uses only the account landscape in the CSS and HTML fallback');
$_SESSION['display_timezone']='Pacific/Auckland';
foreach ([
    ['2026-12-12T23:59:59Z','America/Chicago',true],
    ['2026-12-13T00:00:00Z','America/Chicago',false],
    ['2026-12-13T00:00:00Z','America/Los_Angeles',true],
    ['2026-12-13T00:00:00Z','UTC',true],
    ['2026-12-13T00:00:00Z',null,false],
    ['2026-12-13T00:00:00Z','invalid',false],
    ['2026-12-13T05:59:59Z','America/Chicago',false],
    ['2026-12-13T06:00:00Z','America/Chicago',true],
    ['2026-07-01T23:00:00Z','America/Chicago',false],
    ['2026-07-01T12:30:00Z','Asia/Kolkata',false],
] as [$instant,$zone,$light]) {
    $message=audienceInboxAlertEmail($url,false,'inbound',$zone,new DateTimeImmutable($instant));
    $asset=$light?'daily-email-landscape-light.png':'daily-email-landscape.png';
    $expect(str_contains($message['html'],'/assets/'.$asset.'?'),"Recipient scenery for $zone at $instant");
}
unset($_SESSION['display_timezone']);
$raw=smtpMessageData('team@example.test','MOED','person@example.test',$email['subject'],$email['text'],'',$email['html'],null,'<sample@example.test>',$images);
$expect(str_contains($raw,'multipart/alternative')&&!str_contains($raw,'Content-ID:')&&!str_contains($raw,'multipart/related'),'MIME carries HTML and plain text without embedded images');
$expect(count(audienceInboxAlertInlineImages([emailBrandInlineImage()]))===1,'Older queued notifications can still deliver their embedded artwork');
$real=audienceInboxAlertEmail($url,false,'comment');
$expect(!str_contains($real['subject'],'[Sample]')&&str_contains($real['text'],'internal note'),'Actual note notifications use the branded renderer without sample copy');
$task=audienceInboxReplyTaskEmail(248,'Alex <Morgan>','2026-12-21','high','America/Chicago',new DateTimeImmutable('2026-12-19T20:00:00Z'));
$expect(str_contains($task['html'],'Alex &lt;Morgan&gt;')&&!str_contains($task['html'],'<Morgan>'),'The assigning user is escaped');
$expect(str_contains($task['html'],'daily-email-landscape-light.png')&&str_contains($task['html'],'dnr-logo-email.svg')
    &&str_contains($task['html'],dailyTaskDigestPriorityStyle('high')['background']),'Assignments use the Inbox masthead and task digest priority badge');
foreach(['html','text'] as $part){
    $body=html_entity_decode($task[$part],ENT_QUOTES,'UTF-8');
    $expect(str_contains($body,'Monday, December 21, 2026')&&str_contains($body,'High')&&str_contains($body,'reply to an email')
        &&str_contains($body,'https://example.test/a/shalom-in-messiah/tasks.php?scope=mine&view=all&task_id=248'),'Both assignment alternatives identify the task, due date and urgency');
}
$note="Please check <the schedule> & confirm.\nThank you, Zoë!";
$withNote=audienceInboxReplyTaskEmail(248,'Alex <Morgan>','2026-12-21','high','America/Chicago',new DateTimeImmutable('2026-12-19T20:00:00Z'),$note);
$expect(str_contains($withNote['html'],"Please check &lt;the schedule&gt; &amp; confirm.<br>\nThank you, Zoë!")
    && str_contains($withNote['text'],$note) && $withNote['subject']===$task['subject'], 'The assignment note preserves line breaks and escapes HTML');
$blank=audienceInboxReplyTaskEmail(248,'Alex <Morgan>','2026-12-21','high','America/Chicago',new DateTimeImmutable('2026-12-19T20:00:00Z')," \n\t");
$expect($blank===$task && !str_contains($task['html'],'Assignment Note') && !str_contains($task['text'],'Assignment note'),
    'Missing and blank notes leave no extra section');
$undated=audienceInboxReplyTaskEmail(249,'Alex',null,'normal','America/Chicago',new DateTimeImmutable('2026-12-20T02:00:00Z'));
$expect(str_contains($undated['text'],'No due date')&&str_contains($undated['html'],'No due date')&&str_contains($undated['html'],'Normal')
    &&str_contains($undated['html'],'daily-email-landscape.png'),'Undated assignments and nighttime branding');
try{audienceInboxAlertEmail('javascript:alert(1)');throw new RuntimeException('Unsafe URL accepted');}catch(InvalidArgumentException){$checks++;}
echo "Inbox HTML notification passed ($checks checks).\n";

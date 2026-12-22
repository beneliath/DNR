<?php
declare(strict_types=1);
require_once __DIR__.'/../vendor/autoload.php';require_once __DIR__.'/../src/audience_store.php';require_once __DIR__.'/../src/email_helpers.php';
$checks=0;$expect=static function(bool $ok,string $message)use(&$checks){if(!$ok)throw new RuntimeException($message);$checks++;};$reject=static function(callable $fn)use($expect){try{$fn();}catch(InvalidArgumentException|DomainException){$expect(true,'Rejected invalid input');return;}throw new RuntimeException('Expected rejection.');};
$key=str_repeat('R',32);$address=audienceInboxAddress('reply@example.test','shalom-in-messiah',42,$key);
$markers=audienceInboxAddressMarkers(['to_addresses'=>[strtolower($address)]],static fn($digest)=>$digest===substr(hash('sha256','shalom-in-messiah'),0,12)?'shalom-in-messiah':null);
$route=resolveAccountMailMarkers($markers,static fn($account)=>$account==='shalom-in-messiah'?$key:null);
$expect($route['account_key']==='shalom-in-messiah'&&$route['targets']===[['account_key'=>'shalom-in-messiah','type'=>'M','id'=>42]],'Signed address selects one Inbox route');
$forged=substr_replace($address,$address[strpos($address,'@')-1]==='x'?'y':'x',strpos($address,'@')-1,1);
$expect(resolveAccountMailMarkers(audienceInboxAddressMarkers(['to_addresses'=>[$forged]],static fn()=>'shalom-in-messiah'),static fn()=>$key)['account_key']===null,'Forged reply route fails closed');
$expect(resolveAccountMailMarkers($markers.' [MOED@foreign#M42.'.accountMailMarkerTag('foreign','M',42,$key).']',static fn()=>$key)['account_key']===null,'Mixed-account markers cannot pick an account');
$reject(fn()=>audienceInboxAddress('not-an-address','shalom-in-messiah',1,$key));
$reject(fn()=>audienceInboxEmail("one@example.test\nBcc: two@example.test"));$reject(fn()=>audienceInboxSubject("Hello\r\nInjected: true"));
$expect(audienceInboxEmail(' Person@Example.test ')==='person@example.test','Email normalization is exact');
$expect(audienceInboxNoteAuthor(['note_username'=>'example-user','note_author'=>'Casey Smith','sender_name'=>'Team']) === 'Casey Smith (example-user)'
    && audienceInboxNoteAuthor(['note_username'=>'example-user','note_author'=>'']) === 'example-user'
    && audienceInboxNoteAuthor(['sender_name'=>'Previous author']) === 'Previous author', 'Notes prefer the account name and username and keep a historical fallback');
$expect(!audienceInboxCanManageNote(['direction'=>'inbound','actor_id'=>5],5,true)
    && !audienceInboxCanManageNote(['direction'=>'comment','actor_id'=>null],0,false), 'Only real team notes and signed-in authors are eligible');
foreach (['Reply task #123 sent to', 'Reply task sent to'] as $heading) {
    $expect(audienceInboxNoteDisplay('<p>'.$heading.' <strong>Sam</strong>.</p><p>Check #456.</p>')
        === '<p>Reply task assigned to <strong>Sam</strong>.</p><p>Check #456.</p>'
        && audienceInboxNoteDisplay($heading." Sam.\nCheck #456.") === "Reply task assigned to Sam.\nCheck #456.",
        'Older assignment notes and previews use the current wording and keep the instructions');
}
$expect(audienceInboxNoteDisplay('<p>Reply task #123 is important.</p>') === '<p>Reply task #123 is important.</p>'
    && audienceInboxNoteDisplay('<p>Reply task sent to the wrong person.</p>') === '<p>Reply task sent to the wrong person.</p>',
    'Other note text stays unchanged');
$team = 'team@correspondence.example.test';
foreach (['Dec 15, 2026, at 1:43 PM', 'Dec 19, 2026, at 10:30 AM'] as $stamp) {
    $quote = "On $stamp, $team wrote:\n\nA newsletter or team reply\n\nSignature and footer";
    $expect(audienceInboxTeamQuote("Any updates?\n\n\n".$quote,$team)
        === ['reply'=>'Any updates?', 'quote'=>$quote, 'after'=>''], 'Both the attribution and the whole original message fold');
}
$quoted = "On Sat, Dec 19, 2026 at 10:30 AM Team\n<".strtoupper($team)."> wrote:\n> line 1\n> line 2";
$expect(audienceInboxTeamQuote("Hi!\r\n\r\n".$quoted."\n\nMy answer",$team)
    === ['reply'=>'Hi!', 'quote'=>$quoted, 'after'=>'My answer'], 'Wrapped senders match exactly and bottom replies stay visible');
$prefixed = "> On Dec 18, 2026, at 1:03\u{202F}PM, $team wrote:\n>\n> Here are the details.\n>\n> Team";
$expect(audienceInboxTeamQuote("Thank you!\nSent from my iPhone\n\n".$prefixed,$team)
    === ['reply'=>"Thank you!\nSent from my iPhone", 'quote'=>$prefixed, 'after'=>''],
    'A quote marker before the attribution folds with the whole quoted block');
$expect(audienceInboxTeamQuote("On Friday I replied\n".$prefixed."\n\nOne more question",$team)
    === ['reply'=>'On Friday I replied', 'quote'=>$prefixed, 'after'=>'One more question'],
    'Unquoted text on either side of a marked attribution stays visible');
foreach (["Contact $team for details.", "On Friday, other@example.test wrote:\nContact $team", "On Friday, other$team wrote:\nBody",
    "> On Friday, other@example.test wrote:\n> Contact $team", "> On Friday, $team wrote:\n>\nMy answer",
    "> On Friday, $team wrote:\nMy answer",
    "On Friday, $team.invalid wrote:\nBody", "On Friday, $team wrote:\n\n"] as $plain) {
    $expect(audienceInboxTeamQuote($plain,$team)===null,'Unrelated text, other senders and empty quotes remain visible');
}
$expect(audienceInboxReferences("Message-ID: <new@example.test>\r\nReferences: <old@example.test>\r\n <first@example.test>\r\nIn-Reply-To: <old@example.test>")===['<new@example.test>','<old@example.test>','<first@example.test>'],'Folded message references deduplicate');
$expect(audienceInboxAutoReply("Auto-Submitted: auto-replied\r\n"),'Auto reply filtered');$expect(!audienceInboxAutoReply("Auto-Submitted: no\r\n"),'Explicit human message retained');
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=');$attachment=audienceInboxAttachment('../pixel.png',$png,false);$expect($attachment['filename']==='pixel.png'&&$attachment['content_type']==='image/png','Attachment bytes and filename validated');
$reject(fn()=>audienceInboxAttachment('pixel.pdf',$png,false));$reject(fn()=>audienceInboxAttachment('active.html','<script>alert(1)</script>',false));$reject(fn()=>audienceInboxAttachment('large.pdf',str_repeat('x',AUDIENCE_INBOX_ATTACHMENT_BYTES+1),false));
$html=audienceDesignRichText('<p>Hello <script>alert(1)</script><a href="javascript:alert(1)">link</a></p>');$expect(!str_contains($html,'<script')&&!str_contains($html,'javascript:'),'Authored messages use safe HTML');
$wire=smtpMessageData('sender@example.test','Team','person@example.test','Hello','Plain',$address,'<p>Body</p>',null,'<inbox@example.test>',[$attachment],['In-Reply-To'=>'<old@example.test>','References'=>'<old@example.test>']);
$expect(str_contains($wire,'Reply-To: <'.$address.'>')&&str_contains($wire,'In-Reply-To: <old@example.test>')&&str_contains($wire,'image/png'),'MIME carries signed reply route, threading and validated attachment');
$reject(fn()=>smtpMessageData('sender@example.test','Team','person@example.test','Hello','Plain',"a@example.test\r\nBcc: b@example.test"));
$reject(fn()=>smtpMessageData('sender@example.test','Team','person@example.test','Hello','Plain','',null,null,null,[],['References'=>"<valid@example.test>\r\nBcc: x@example.test"]));
echo "Inbox pure validation passed ($checks checks).\n";

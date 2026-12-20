<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TARGET')!=='disposable'||getenv('MYSQL_USER')!=='dnrmaildispatch')exit(1);
require '/var/www/html/bootstrap.php';
require_once '/var/www/html/audience_store.php';
require_once '/var/www/html/audience_delivery_lifecycle.php';
$address=trim((string)fgets(STDIN));
if(!preg_match('/\A127\.0\.0\.1:([0-9]+)\z/D',$address,$port))throw new RuntimeException('Expected the loopback SMTP receiver.');
putenv('DNR_SMTP_HOST=127.0.0.1');putenv('DNR_SMTP_PORT='.$port[1]);putenv('DNR_SMTP_ENCRYPTION=none');
putenv('DNR_MAIL_FROM=moed-relay@example.test');putenv('DNR_MAIL_TRANSPORT=smtp');
$db=applicationDatabaseConnection();$s=new AudienceStore($db,1,0,'SMTP worker qualification');
$jobs=$s->all("SELECT s.id,s.message_id,f.recipient_email FROM marketing_inbox_forwards f
    JOIN marketing_service_mail s ON s.id=f.service_mail_id AND s.audience_id=f.audience_id
    JOIN marketing_inbox_messages m ON m.id=f.message_id AND m.audience_id=f.audience_id
    WHERE f.audience_id=1 AND s.state='queued' AND m.email_subject='SMTP forwarding fixture' ORDER BY s.id");
if(count($jobs)!==2)throw new RuntimeException('Missing SMTP forward fixtures.');
$assignment=$s->one("SELECT id,message_id,payload_ciphertext FROM marketing_service_mail WHERE kind='inbox-alert' AND state='queued' AND message_id LIKE '<inbox-reply-task-%'");
if(!$assignment)throw new RuntimeException('Missing reply task fixture.');
$assigned=json_decode(\Dnr\Security\ApplicationKey::open($assignment['payload_ciphertext']),true)['message'];
$ids=[...array_column($jobs,'id'),$assignment['id']];
$prior=$s->all("SELECT id,next_attempt_at FROM marketing_service_mail WHERE state='queued' AND id NOT IN (?,?,?)",$ids);
$enabled=$s->sesSettings()['enabled'];
try {
    $s->write('UPDATE marketing_ses_settings SET enabled=0 WHERE audience_id=1');
    $s->write("UPDATE marketing_service_mail SET next_attempt_at=IF(id IN (?,?,?),UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 DAY)) WHERE state='queued'",$ids);
    $sesCalls=0;
    processAudienceServiceMail($db,3,static function()use(&$sesCalls){++$sesCalls;throw new RuntimeException('Unexpected SES dispatch');});
    foreach($jobs as $i=>$job){
        $state=$s->one('SELECT state,ses_correlation FROM marketing_service_mail WHERE id=?',[$job['id']]);
        if($sesCalls!==0||$state['state']!==($i===0?'accepted':'uncertain')||$state['ses_correlation']!==null)throw new RuntimeException('Wrong SMTP receipt: '.json_encode($state));
        $wire=json_decode((string)fgets(STDIN),true,32,JSON_THROW_ON_ERROR);
        if(!in_array('MAIL FROM:<moed-relay@example.test>',$wire['envelope'],true)
            ||array_values(preg_grep('/^RCPT TO:/',$wire['envelope']))!==['RCPT TO:<'.$job['recipient_email'].'>']
            ||!str_contains($wire['data'],'Message-ID: '.$job['message_id'])
            ||!str_contains($wire['data'],base64_encode('Fwd: SMTP forwarding fixture'))
            ||!str_contains($wire['data'],"Please review.\r\nThanks!\r\n\r\n---------- Forwarded email ----------")
            ||!str_contains($wire['data'],'Original SMTP fixture body')
            ||!str_contains($wire['data'],'filename="Small_image.png"')
            ||!str_contains(str_replace("\r\n",'',$wire['data']),'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=')
        )throw new RuntimeException('The MOED SMTP envelope, content or attachment changed.');
        if(!$s->one("SELECT id FROM marketing_relay_usage WHERE message_id=? AND lane='operational'",[$job['message_id']]))throw new RuntimeException('Forward bypassed the operational mail allowance.');
    }
    $state=$s->one("SELECT state,error_message FROM marketing_service_mail WHERE id=?",[$assignment['id']]);
    if($state['state']!=='accepted')throw new RuntimeException('Reply task email failed: '.json_encode($state));
    $notice=json_decode((string)fgets(STDIN),true,32,JSON_THROW_ON_ERROR);
    preg_match_all('/Content-Transfer-Encoding: base64\r\n\r\n([a-zA-Z0-9+\/=\r\n]+)/',$notice['data'],$parts);
    $bodies=array_map('base64_decode',$parts[1]);
    if(array_values(preg_grep('/^RCPT TO:/',$notice['envelope']))!==['RCPT TO:<'.$assigned['email'].'>']
        ||!str_contains($notice['data'],'Message-ID: '.$assignment['message_id'])||count($bodies)!==2
        ||!str_contains($bodies[1],'Open Task')||!str_contains($bodies[1],'dnr-logo-email.svg')
    )throw new RuntimeException('The task notification envelope or branding changed.');
    if (!str_contains($bodies[0], 'Please confirm the date & time.') || !str_contains($bodies[0], 'Ask about <accessibility>.')
        || !str_contains($bodies[1], 'Please confirm the date &amp; time.') || !str_contains($bodies[1], 'Ask about &lt;accessibility&gt;.')) {
        throw new RuntimeException('The assignment note did not reach the assignee in both SMTP alternatives.');
    }
    foreach($bodies as $body)if(!str_contains($body,'task_id='.$assigned['inbox_reply_task_id'])||!str_contains($body,'Urgent')
        ||!str_contains($body,'June 14, 2030')||str_contains($body,'Original SMTP fixture body'))throw new RuntimeException('Bad notification content.');
    if(processAudienceServiceMail($db,1)!==0)throw new RuntimeException('Replayed an uncertain forward.');
}finally{
    $s->write('UPDATE marketing_ses_settings SET enabled=? WHERE audience_id=1',[$enabled]);
    foreach($prior as $old)$s->write('UPDATE marketing_service_mail SET next_attempt_at=? WHERE id=?',[$old['next_attempt_at'],$old['id']]);
}
echo "Inbox forwards and reply task notifications passed via MOED SMTP with SES disabled. Notes, separate recipients, attachment, relay budget, task links and uncertain receipt verified.\n";

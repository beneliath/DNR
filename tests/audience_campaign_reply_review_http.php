<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");

// The gateway suite separately checks which messages can produce this isolated review.
$reviewId = $ib->inboxReceive('email', $reviewRecipient, $reader, 'Untrusted display name',
    'Winter campaign response', 'A sample reply', hash('sha256','campaign-review-http'), false, $reviewRefs, protonReply:true);
$pendingReply = $ib->inboxThread($reviewId);
$reviewUrl = $inboxPath.'&status=review&thread='.$reviewId;
$reviewHtml = $editor($reviewUrl)['body'];
$readerHistory = 'audience.php?view=contact&id='.$readerId.'&tab=correspondence';
audienceHttpExpect($pendingReply['folder']==='review' && $pendingReply['contact_id']===null
    && str_contains($reviewHtml,'Confirm &amp; Link') && str_contains($reviewHtml,'<strong>Reply reader</strong>')
    && str_contains($reviewHtml,'SPF passed · DMARC none · Sender unverified') && !str_contains($reviewHtml,'Review Sender')
    && !str_contains($editor($readerHistory)['body'],'Winter campaign response'),
    'One-click review uses the database name and leaves the reply off the profile until confirmed');
$confirmReply = ['action'=>'inbox_confirm_campaign_reply','thread_id'=>$reviewId,'version'=>$pendingReply['version'],
    'contact_id'=>$readerId,'recipient_id'=>$reviewRecipient,'csrf_token'=>$inboxCsrf];
$confirmJson = ['format'=>'json']+$confirmReply;
audienceHttpExpect($reviewer($reviewUrl,$confirmJson)['status']===403
    && $editor($reviewUrl,['csrf_token'=>'wrong']+$confirmJson)['status']===400,
    'Only an authorized editor or administrator with a valid token can confirm');
foreach (['thread_id'=>$labelThread,'contact_id'=>$inboxPerson,'recipient_id'=>0,'version'=>0] as $key=>$wrong) {
    audienceHttpExpect($editor($reviewUrl,[$key=>$wrong]+$confirmJson)['status']===422,
        'A changed '.$key.' cannot redirect the confirmation');
}
$conn->execute_query("UPDATE marketing_campaign_recipients SET provider_region='us-west-2' WHERE id=?",[$reviewRecipient]);
audienceHttpExpect($editor($reviewUrl,$confirmJson)['status']===422
    && !str_contains($editor($reviewUrl)['body'],'inbox_confirm_campaign_reply'),
    'A changed SES receipt removes the suggestion and blocks a stale click');
$conn->execute_query("UPDATE marketing_campaign_recipients SET provider_region='us-east-1' WHERE id=?",[$reviewRecipient]);
$conn->execute_query('UPDATE marketing_contacts SET is_archived=1 WHERE id=?',[$readerId]);
audienceHttpExpect($editor($reviewUrl,$confirmJson)['status']===422 && !$ib->inboxThread($reviewId)['contact_id'],
    'A newly archived connection cannot be linked');
$conn->execute_query('UPDATE marketing_contacts SET is_archived=0 WHERE id=?',[$readerId]);
$originalPreference = $ib->one('SELECT * FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[audienceDispatchEmailHash($reader)]);
$mailCount = (int)$conn->query('SELECT COUNT(*) FROM marketing_service_mail')->fetch_column();
$linkedReply = $editor($reviewUrl,$confirmReply);
$afterConfirmation = $ib->inboxThread($reviewId);
preg_match('/class="inbox-error"[^>]*>([^<]+)/',$linkedReply['body'],$replyError);
audienceHttpExpect($linkedReply['status']===302, 'Campaign confirmation redirect failed with HTTP '.$linkedReply['status'].' '.($replyError[1]??''));
preg_match('/^Location:\s*([^\r\n]+)/mi',$linkedReply['headers'],$replyRedirect);
parse_str((string)parse_url($replyRedirect[1]??'',PHP_URL_QUERY),$replyDestination);
audienceHttpExpect(($replyDestination['view']??'')==='inbox' && ($replyDestination['status']??'')==='todo'
    && (int)($replyDestination['thread']??0)===$reviewId,
    'A single POST redirects to the confirmed thread in To Do');
audienceHttpExpect($afterConfirmation['folder']==='todo' && (int)$afterConfirmation['contact_id']===$readerId
    && !(int)$afterConfirmation['sender_verified'], 'Confirmation links the exact connection and keeps the sender unverified');
$confirmedHistory = $editor($readerHistory);
audienceHttpExpect($confirmedHistory['status']===200 && str_contains($confirmedHistory['body'],'Winter campaign response'),
    'The approved reply appears on the connection profile, HTTP '.$confirmedHistory['status']);
audienceHttpExpect($editor($reviewUrl,$confirmJson)['status']===422 && $ib->person($readerId)['email_status']==='subscribed'
    && $originalPreference===$ib->one('SELECT * FROM marketing_inbox_preferences WHERE audience_id=1 AND email_hash=?',[audienceDispatchEmailHash($reader)])
    && $mailCount===(int)$conn->query('SELECT COUNT(*) FROM marketing_service_mail')->fetch_column(),
    'Confirmation cannot be replayed and does not change consent or queue mail');

<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");

$donorFixture = static function (string $name, string $email, ?int $contact, bool $incoming) use ($ib): int {
    $from = $incoming ? $email : 'gratitude@example.test';
    $to = $incoming ? 'gratitude@example.test' : $email;
    $id = '<donor-ui-'.$name.'@example.test>';
    $raw = "From: Donor Fixture <$from>\r\nTo: $to\r\nMessage-ID: $id\r\nSubject: Donor fixture $name\r\n\r\nPrivate text <b>$name</b>";
    $mail = parseInboundEmail($raw);
    $target = compact('email','contact','id') + ['verified'=>$name!=='unverified', 'key'=>$mail['deduplication_hash']];
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6ks8AAAAASUVORK5CYII=');
    $ib->transaction(fn()=>$ib->recordDonorCorrespondence($target, $mail, $incoming, $mail['body_text'],
        [audienceInboxAttachment('example.png', $png, false)], '2024-01-14 11:00:00'));
    return (int)$ib->one('SELECT thread_id FROM marketing_inbox_messages WHERE source_key=?',
        [bin2hex($mail['deduplication_hash'])])['thread_id'];
};
$beforeDonor = $ib->inboxList(['status'=>'all']);
$donorSentId = $donorFixture('sent','inbox-person@example.test',$inboxPerson,false);
$donorReceivedId = $donorFixture('reply','inbox-person@example.test',$inboxPerson,true);
$afterDonor = $ib->inboxList(['status'=>'all','q'=>'Donor fixture']);
audienceHttpExpect(!$afterDonor['total'] && $beforeDonor['counts']===$afterDonor['counts'] && $beforeDonor['sources']===$afterDonor['sources']
    && !$ib->inboxList(['status'=>'done','q'=>'Donor fixture'])['total'], 'Matched donor history is absent from Inbox search, counts and folders');
$donorProfile = $editor($correspondencePath)['body'];
audienceHttpExpect(str_contains($donorProfile, 'letter='.$donorSentId.'#donor-letter') && str_contains($donorProfile, 'letter='.$donorReceivedId.'#donor-letter')
    && str_contains($donorProfile, 'Donor Correspondence') && !str_contains($donorProfile, 'Private text')
    && !str_contains($editor($profilePath.'&activity_days=0')['body'],'Donor fixture'), 'Profile links only, with no Inbox activity link');
$donorPath = $correspondencePath.'&letter='.$donorSentId;
$openLetter = $editor($donorPath);
audienceHttpExpect($openLetter['status']===200 && str_contains($openLetter['body'],'Private text &lt;b&gt;sent&lt;/b&gt;')
    && str_contains($openLetter['body'], 'Sent to') && str_contains($openLetter['body'], 'example.png')
    && str_contains($editor($correspondencePath.'&letter='.$donorReceivedId)['body'], 'Received from'),
    'Both directions open as read-only text in the profile');
$donorFile = $ib->personDonorLetter($inboxPerson,$donorSentId)['attachments'][0]['id'];
audienceHttpExpect(str_starts_with($editor($donorPath.'&attachment='.$donorFile)['body'],"\x89PNG")
    && $editor($correspondencePath.'&letter='.$donorReceivedId.'&attachment='.$donorFile)['status']===404
    && $editor('audience.php?view=contact&id='.$addedSender['id'].'&tab=correspondence&letter='.$donorSentId)['status']===404
    && !str_contains($reviewer($donorPath)['body'], 'Private text') && !$otherStore->personDonorLetter($inboxPerson, $donorSentId)
    && $editor($inboxPath.'&inbox_api=thread&thread='.$donorSentId)['status']===422,
    'Donor bodies and attachments require the right profile, letter, role and audience');
foreach (['unmatched','unverified'] as $kind) {
    $new = $kind==='unmatched';
    $email = $new ? 'donor-review-ui@example.test' : 'inbox-person@example.test';
    $donorReviewId = $donorFixture($kind,$email,null,true);
    $reviewUrl = $inboxPath.'&status=review&thread='.$donorReviewId;
    $reviewBody = $editor($reviewUrl)['body'];
    audienceHttpExpect($ib->inboxList(['status'=>'review','q'=>'Donor fixture '.$kind])['total']===1
        && str_contains($reviewBody,'Donor Correspondence') && str_contains($reviewBody, $new ? 'Add to Audience as Non-Subscribed' : 'Link Matching Connection')
        && !str_contains($reviewBody,'id="inbox-reply"'), 'Donor review provides the appropriate linking action without a composer');
    $result = $editor($reviewUrl,['action'=>$new?'inbox_add_sender':'inbox_link','thread_id'=>$donorReviewId,
        'csrf_token'=>$inboxCsrf,'version'=>$ib->inboxThread($donorReviewId)['version']]);
    $personId = $ib->inboxSenderReview($email)['id'];
    audienceHttpExpect($result['status']===302 && str_contains($result['headers'],"id=$personId&tab=correspondence&letter=$donorReviewId")
        && $ib->personDonorLetter($personId, $donorReviewId) && !$ib->inboxList(['status'=>'all','q'=>'Donor fixture'])['total'],
        'Resolving donor review opens the profile and removes the item from the Inbox');
    if ($new) audienceHttpExpect($ib->person($personId)['email_status']==='non-subscribed'
        && $ib->person($personId)['source']==='Donor correspondence','Review creates a non-subscribed donor with the correct source');
}
$ordinary = $ib->inboxReceive('direct',0,'inbox-person@example.test','','Separate message','Ordinary reply',
    hash('sha256','donor-reference-isolation'),true,['<donor-ui-sent@example.test>']);
audienceHttpExpect($ordinary!==$donorSentId,'An ordinary reply cannot use an email reference to join donor history');

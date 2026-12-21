<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");

$donorFixture = static function (string $name, string $email, ?int $contact, bool $incoming) use ($ib): array {
    $from = $incoming ? $email : 'gratitude@example.test';
    $to = $incoming ? 'gratitude@example.test' : $email;
    $id = '<donor-ui-'.$name.'@example.test>';
    $displayName = $incoming ? 'Donor Fixture' : '"owner@example.test"';
    $raw = "From: $displayName <$from>\r\nTo: $to\r\nMessage-ID: $id\r\nSubject: Donor fixture $name\r\n\r\nPrivate text <b>$name</b>";
    $mail = parseInboundEmail($raw);
    $target = compact('email','contact','id') + ['verified'=>$name!=='unverified', 'key'=>$mail['deduplication_hash']];
    $ib->transaction(fn()=>$ib->recordDonorCorrespondence($target, $mail, $incoming, $mail['body_text'], '2024-01-14 11:00:00'));
    $row = $ib->one('SELECT id,thread_id FROM marketing_inbox_messages WHERE source_key=?', [bin2hex($mail['deduplication_hash'])]);
    // Simulate an older import that already has a signature image.
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6ks8AAAAASUVORK5CYII=');
    $ib->write("INSERT INTO marketing_inbox_attachments(audience_id,message_id,filename,mime_type,byte_size,sha256,content)
        VALUES (?,?,'example.png','image/png',?,?,?)", [$ib->audienceId,$row['id'],strlen($png),hash('sha256',$png),$png]);
    return [(int)$row['thread_id'], (int)$ib->db->insert_id];
};
$beforeDonor = $ib->inboxList(['status'=>'all']);
[$donorSentId,$donorFile] = $donorFixture('sent','inbox-person@example.test',$inboxPerson,false);
[$donorReceivedId] = $donorFixture('reply','inbox-person@example.test',$inboxPerson,true);
$afterDonor = $ib->inboxList(['status'=>'all','q'=>'Donor fixture']);
audienceHttpExpect(!$afterDonor['total'] && $beforeDonor['counts']===$afterDonor['counts'] && $beforeDonor['sources']===$afterDonor['sources']
    && !$ib->inboxList(['status'=>'done','q'=>'Donor fixture'])['total'], 'Matched donor history is absent from Inbox search, counts and folders');
$donorProfile = $editor($correspondencePath)['body'];
audienceHttpExpect(str_contains($donorProfile, 'Sent by gratitude@example.test') && !str_contains($donorProfile, 'owner@example.test')
    && str_contains($donorProfile, 'Received from Donor Fixture'), 'Sent donor mail shows the From address and replies keep the donor display name');
audienceHttpExpect(str_contains($donorProfile, 'letter='.$donorSentId.'"') && str_contains($donorProfile, 'letter='.$donorReceivedId.'"')
    && !str_contains($donorProfile, '#donor-letter'), 'Sent and received letters open at the top of the connection profile');
$donorPath = $correspondencePath.'&letter='.$donorSentId;
audienceHttpExpect(str_contains($donorProfile, 'Donor Correspondence') && !str_contains($donorProfile, 'Private text'),
    'Correspondence shows donor subjects without message bodies');
$thankYouActivityPath=$profilePath.'&activity_type=thank_you_sent&activity_year=2024';
$thankYouActivity=html_entity_decode($editor($thankYouActivityPath)['body'],ENT_QUOTES,'UTF-8');
audienceHttpExpect(str_contains($thankYouActivity,'href="'.$donorPath.'"') && str_contains($thankYouActivity,'Donor fixture sent')
    && str_contains($thankYouActivity,'data-icon="heart"') && str_contains($thankYouActivity,'1 event<')
    && !str_contains($thankYouActivity,'Donor fixture reply') && !str_contains($thankYouActivity,'Private text'),
    'Only the sent thank-you appears in Activity and opens its own Correspondence letter');
audienceHttpExpect(!str_contains($reviewer($thankYouActivityPath)['body'],'Donor fixture')
    && !$ib->personActivity($inboxPerson,'thank_you_sent',0,2024,1,false)['total']
    && !$ib->personActivity($inboxPerson,'thank_you_sent',0,2023,1,true)['total'],
    'Thank-you activity respects Correspondence access and the selected period');
$ib->event($inboxPerson,'historical_fixture');
$mixedTypes=['thank_you_sent','historical_fixture'];
$mixedEvents=$ib->personActivity($inboxPerson,$mixedTypes,0,0,1,true);
$publicEvents=$ib->personActivity($inboxPerson,$mixedTypes,0,0,1,false);
audienceHttpExpect(count(array_intersect($mixedTypes,array_column($mixedEvents['rows'],'event_type')))===2
    && str_contains($editor($thankYouActivityPath)['body'],'Historical Fixture')
    && !in_array('thank_you_sent',$publicEvents['types'],true)
    && !in_array('thank_you_sent',array_column($publicEvents['rows'],'event_type'),true),
    'Combined activity types match either choice and keep private events and choices out of reviewer results');
$openLetter = $editor($donorPath);
audienceHttpExpect($openLetter['status']===200 && str_contains($openLetter['body'],'Private text &lt;b&gt;sent&lt;/b&gt;')
    && str_contains($openLetter['body'], 'Sent to') && !str_contains($openLetter['body'], 'example.png')
    && str_contains($editor($correspondencePath.'&letter='.$donorReceivedId)['body'], 'Received from'),
    'Both directions open as read-only text in the profile');
audienceHttpExpect($editor($donorPath.'&attachment='.$donorFile)['status']===404
    && $editor($correspondencePath.'&letter='.$donorReceivedId.'&attachment='.$donorFile)['status']===404
    && $editor('audience.php?view=contact&id='.$addedSender['id'].'&tab=correspondence&letter='.$donorSentId)['status']===404
    && !str_contains($reviewer($donorPath)['body'], 'Private text') && !$otherStore->personDonorLetter($inboxPerson, $donorSentId)
    && $editor($inboxPath.'&inbox_api=thread&thread='.$donorSentId)['status']===422,
    'Older donor downloads are unavailable and text requires the right profile, letter, role and audience');
foreach (['unmatched','unverified'] as $kind) {
    $new = $kind==='unmatched';
    $email = $new ? 'donor-review-ui@example.test' : 'inbox-person@example.test';
    [$donorReviewId,$reviewFile] = $donorFixture($kind,$email,null,true);
    $reviewUrl = $inboxPath.'&status=review&thread='.$donorReviewId;
    $reviewBody = $editor($reviewUrl)['body'];
    audienceHttpExpect(!str_contains($reviewBody,'example.png') && !$ib->inboxMessages($donorReviewId)[0]['attachments']
        && !str_starts_with($editor($reviewUrl.'&attachment='.$reviewFile)['body'],"\x89PNG"), 'Needs Review hides previously imported files');
    audienceHttpExpect($ib->inboxList(['status'=>'review','q'=>'Donor fixture '.$kind])['total']===1
        && str_contains($reviewBody,'Donor Correspondence') && str_contains($reviewBody, $new ? 'Add to Audience as Non-Subscribed' : 'Link Matching Connection')
        && !str_contains($reviewBody,'id="inbox-reply"'), 'Donor review provides the appropriate linking action without a composer');
    $result = $editor($reviewUrl,['action'=>$new?'inbox_add_sender':'inbox_link','thread_id'=>$donorReviewId,
        'csrf_token'=>$inboxCsrf,'version'=>$ib->inboxThread($donorReviewId)['version']]);
    $personId = $ib->inboxSenderReview($email)['id'];
    audienceHttpExpect($result['status']===302 && str_contains($result['headers'],"id=$personId&tab=correspondence&letter=$donorReviewId")
        && !str_contains($result['headers'], '#donor-letter')
        && $ib->personDonorLetter($personId, $donorReviewId) && !$ib->inboxList(['status'=>'all','q'=>'Donor fixture'])['total'],
        'Resolving donor review opens the profile and removes the item from the Inbox');
    if ($new) audienceHttpExpect($ib->person($personId)['email_status']==='non-subscribed'
        && $ib->person($personId)['source']==='Donor correspondence','Review creates a non-subscribed donor with the correct source');
}
$ordinary = $ib->inboxReceive('direct',0,'inbox-person@example.test','','Separate message','Ordinary reply',
    hash('sha256','donor-reference-isolation'),true,['<donor-ui-sent@example.test>']);
audienceHttpExpect($ordinary!==$donorSentId,'An ordinary reply cannot use an email reference to join donor history');

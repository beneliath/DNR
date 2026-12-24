<?php
// Disposable HTTP suite only. Every receipt is signed locally and belongs to a synthetic send.
(static function () use ($campaignStore,$otherStore,$editor,$admin,$reviewer,$clientUserIds,$makeReceiptRecipient,$sesEvent,$signSes,$fetch): void {
    $store = $campaignStore;
    $send = static function (array $event) use ($store,$signSes,$fetch): void {
        $signed = $signSes($event,'review-'.bin2hex(random_bytes(8)));
        audienceHttpExpect(audienceSnsReceive($store,$signed,$fetch)==='accepted','Receipt accepted in cleaned review fixture');
    };
    $base = time()-60;
    $fixture = static function (string $label, int $age, bool $sameMessage=false) use ($store,$makeReceiptRecipient,$sesEvent,$send,$base): array {
        $address = 'cleaned-review-'.$label.'@example.test';
        $id = $store->savePerson(['email'=>$address,'email_status'=>'subscribed','consent_note'=>'Fixture consent']);
        $first = $makeReceiptRecipient($id,$base-$age-1);
        $delivery = $sesEvent($first,'Delivery');
        $delivery['delivery'] = ['timestamp'=>gmdate('c',$base-$age)];
        if ($age>30*86400) {
            // SES rejects new notifications older than 30 days. Seed a retained historical receipt.
            $store->recordDeliveryEvent($first['id'],'delivered',bin2hex(random_bytes(32)),'provider',gmdate('Y-m-d H:i:s',$base-$age));
        } else {
            $send($delivery);
        }
        $last = $sameMessage ? $first : $makeReceiptRecipient($id,$base-1);
        $bounce = $sesEvent($last,'Bounce');
        $bounce['bounce'] = ['timestamp'=>gmdate('c',$base),'bounceType'=>'Permanent','bounceSubType'=>'General',
            'bouncedRecipients'=>[['emailAddress'=>$address,'status'=>'5.1.1','diagnosticCode'=>'550 <unknown user>']]];
        $send($bounce);
        audienceHttpExpect($store->person($id)['email_status']==='cleaned','The first hard bounce still cleans immediately');
        return [$id,$bounce,$last['id']];
    };
    [$id,$bounce,$recipient] = $fixture('keep',9*86400);
    [$restore] = $fixture('restore',29*86400);
    [$expired] = $fixture('expired',31*86400);
    [$same] = $fixture('same',15,true);
    $reviews = $store->cleanedAddressReviews();
    audienceHttpExpect(isset($reviews[$id],$reviews[$restore]) && !isset($reviews[$expired]) && !isset($reviews[$same]),
        'A distinct, recent, successful delivery is required even when the bounced message first reported delivery');
    audienceHttpExpect(!$otherStore->cleanedAddressReviews($id),'Review evidence cannot cross audiences');
    $cleaned = 'audience.php?archived=0&status%5B0%5D=cleaned';
    $path = 'audience.php?view=contact&id='.$id;
    $list = $editor($cleaned)['body'];
    audienceHttpExpect(str_contains($list,'Review Next') && str_contains($list,'Review cleaned-review-keep@example.test')
        && !str_contains($list,'Review cleaned-review-expired@example.test'),'Connections flags only eligible rows');
    $page = $editor($path);
    audienceHttpExpect(str_contains($page['body'],'Last Successful Delivery') && str_contains($page['body'],'550 &lt;unknown user&gt;')
        && !str_contains($page['body'],'550 <unknown user>'),'The profile presents escaped delivery evidence');
    $person = $store->person($id);
    $post = ['csrf_token'=>audienceHttpCsrf($page),'id'=>$id,'version'=>$person['version'],
        'action'=>'keep_address_cleaned','cleaning_id'=>$reviews[$id]['cleaning_id']];
    $viewer = $reviewer($path);
    audienceHttpExpect(!str_contains($viewer['body'],'keep_address_cleaned') && !str_contains($reviewer($cleaned)['body'],'Review Next')
        && $reviewer($path,array_replace($post,['csrf_token'=>audienceHttpCsrf($viewer)]))['status']===403,'Reviewer cannot resolve or access the queue');
    audienceHttpExpect($editor($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400,'Keeping an address cleaned requires CSRF');
    $wrong = $editor($path,array_replace($post,['cleaning_id'=>$reviews[$restore]['cleaning_id']]));
    audienceHttpExpect(str_contains($wrong['body'],'review changed') && $store->cleanedAddressReviews($id),'Reject a decision for a different cleaning');
    $before = $store->one('SELECT state,attempts,accepted_at FROM marketing_campaign_recipients WHERE id=?',[$recipient]);
    audienceHttpExpect($editor($path,$post)['status']===302 && !$store->cleanedAddressReviews($id)
        && $store->person($id)['email_status']==='cleaned','Keep Cleaned resolves the review without restoring eligibility');
    $resolved = $editor($path)['body'];
    audienceHttpExpect(!str_contains($resolved,'id="cleaned-address-review"') && str_contains($resolved,'name="address_verified"'),
        'Keeping the address cleaned closes the prompt without certifying the address for future subscription');
    $send($bounce);
    audienceHttpExpect(!$store->cleanedAddressReviews($id) && str_contains($editor($path,$post)['body'],'review changed'),
        'A repeated bounce for the same message cannot reopen the case or repeat a stale decision');
    $audit = $store->all("SELECT actor_user_id,details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='cleaned_review'",[$id]);
    audienceHttpExpect(count($audit)===1 && (int)$audit[0]['actor_user_id']===$clientUserIds['editor']
        && audienceJson($audit[0]['details_json'])['outcome']==='kept_cleaned' && str_contains($editor($path)['body'],'Reviewed and kept cleaned'),
        'Activity records the editor decision once');
    audienceHttpExpect($store->one('SELECT state,attempts,accepted_at FROM marketing_campaign_recipients WHERE id=?',[$recipient])===$before,
        'Review never changes a campaign receipt');

    $path = 'audience.php?view=contact&id='.$restore;
    $person = $store->person($restore);
    $restorePost = ['csrf_token'=>audienceHttpCsrf($admin($path)),'id'=>$restore,'version'=>$person['version'],
        'action'=>'save_profile_section','section'=>'marketing','email'=>$person['email'],'email_consent'=>'1',
        'consent_note'=>'Recipient confirmed address and permission in person','cleaning_id'=>$reviews[$restore]['cleaning_id']];
    audienceHttpExpect(str_contains($admin($path,$restorePost)['body'],'verified the address') && $store->cleanedAddressReviews($restore),
        'Consent alone cannot bypass pending address verification');
    try {
        $store->mutatePerson($restore,(int)$person['version'],'subscribe',$restorePost+['address_verified'=>'1'],true);
        throw new RuntimeException('Bulk subscription bypassed address verification');
    } catch (InvalidArgumentException $error) {
        audienceHttpExpect(str_contains($error->getMessage(),'individually'),'Bulk subscription cannot self-certify an address review');
    }
    $restorePost['address_verified']='1';
    audienceHttpExpect($admin($path,array_replace($restorePost,['consent_note'=>'']))['status']===200 && $store->cleanedAddressReviews($restore),
        'Verification alone cannot bypass the permission record');
    audienceHttpExpect($admin($path,$restorePost)['status']===302 && !$store->cleanedAddressReviews($restore)
        && $store->person($restore)['email_status']==='subscribed','An admin can restore a verified address with permission');
    $audit = $store->one("SELECT actor_user_id,details_json FROM marketing_contact_events WHERE contact_id=? AND event_type='subscription_changed' ORDER BY id DESC LIMIT 1",[$restore]);
    $detail = audienceJson($audit['details_json']);
    audienceHttpExpect((int)$audit['actor_user_id']===$clientUserIds['admin'] && $detail['address_verified']===true
        && $detail['cleaning_id']===(int)$restorePost['cleaning_id'] && $detail['consent_note']===$restorePost['consent_note'],
        'Verified restoration retains its cleaning reference, actor and explicit permission');
    // A later cleaning on a new send must have its own decision, even after a completed review.
    $next = $sesEvent($makeReceiptRecipient($restore,time()+2),'Bounce');
    $next['bounce'] = ['timestamp'=>gmdate('c',time()+3),'bounceType'=>'Permanent'];
    $send($next);
    $newReview = $store->cleanedAddressReviews($restore)[$restore] ?? null;
    audienceHttpExpect($newReview && (int)$newReview['cleaning_id']!==(int)$restorePost['cleaning_id'],
        'A new hard bounce after restoration reopens the review under a new cleaning ID');
    $store->mutatePerson($restore,(int)$store->person($restore)['version'],'archive');
    audienceHttpExpect(!$store->cleanedAddressReviews($restore),'Archived contacts are absent from the active review queue');
    echo "Cleaned address review HTTP checks passed.\n";
})();

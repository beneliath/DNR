<?php
declare(strict_types=1);

// Use the authenticated clients and isolated MySQL instance from the Audience suite.
(static function() use ($admin,$editor,$reviewer,$clientUserIds,$conn,$suffix,$source): void {
    require_once $source.'/audience_giving_dashboard.php';
    $s=new AudienceStore($conn,1,$clientUserIds['admin'],'Review fixture');
    $dashboard='audience.php?view=analytics&section=giving';
    $review=$dashboard.'&review=duplicates';
    $first=$admin($dashboard);
    audienceHttpExpect($first['status']===200 && str_contains($first['body'],'Review Duplicate Connections')
        && str_contains($first['body'],'every gift made before it was sent'),'Admin entry and cumulative thank-you help');
    foreach ([$editor,$reviewer] as $client) {
        audienceHttpExpect(!str_contains($client($dashboard)['body'],'review=duplicates')
            && $client($review)['status']===403
            && $client($review,['action'=>'approve_donor_link'])['status']===403,'Admin-only review and writes');
    }
    $email=static fn($label)=>"link-$label-$suffix@example.invalid";
    $create=static fn($label)=>$s->savePerson(['email'=>$email($label),'first_name'=>'Donor','last_name'=>$suffix,
        'email_status'=>$label==='old'?'unsubscribed':'non-subscribed']);
    $old=$create('old'); $current=$create('new'); $other=$create('other');
    $at='2024-04-01 12:00:00.000000';
    $gift=static function(int $who,string $when,string $amount) use ($s): void {
        $s->write("INSERT INTO marketing_donations (contact_id,donated_at,amount,source,actor_label,gross_cents,fee_cents)
            VALUES (?,?,?,'Import','Test',?*100,0)",[$who,$when,$amount,$amount]);
    };
    $gift($current,$at,'29.11');
    $gift($current,'2024-05-02 12:00:00','31');
    $gift($other,$at,'29.11');
    $send=static function(int $who,string $address,string $when) use ($s): void {
        $s->recordDonorCorrespondence(['contact'=>$who,'email'=>$address,'verified'=>true,
            'id'=>'<link-'.bin2hex(random_bytes(8)).'@example.test>','key'=>random_bytes(32)],
            ['subject'=>'Test thank-you','sender_name'=>'','sender_address'=>'gratitude@example.test'],false,'Fixture',$when);
    };
    $send($old,$email('old'),'2024-05-03 12:00:00');
    $pair=$review.'&left='.$old.'&right='.$current;
    $check=static function(bool $linked,bool $deleted=false,string $sendDay='May 3, 2024') use ($s,$current,$old,$other): void {
        $window=givingWindow(['range'=>'custom','start'=>'2024-04-01','end'=>'2024-05-03'],
            new DateTimeImmutable('2024-05-04 12:00:00 UTC'));
        $g=givingDashboard($s,$window);
        audienceHttpExpect(in_array($current,$g['cohorts']['needs_thanks'])!==$linked
            && in_array($other,$g['cohorts']['needs_thanks']),'Only the intended donor changes coverage');
        $gifts=givingTrendGifts($s,$window,'2024-04-01','net')['gifts'];
        $badges=array_column($gifts,'thanked','contact_id');
        $matches=array_column($gifts,'thank_you','contact_id');
        audienceHttpExpect(!$linked ? !isset($matches[$current]) : ($matches[$current]['linked']
            && $matches[$current]['recipient_id']===$old && str_contains($matches[$current]['sent'],$sendDay)),
            'Gift explanations use the approved linked recipient only while the link is valid');
        audienceHttpExpect($badges[$current]===$linked && !$badges[$other],'Gift envelope agrees with donor count');
        foreach (['net','gross'] as $basis) {
            [$sql,$args]=$s->where(['archived'=>'all'],givingUnthankedRule($window,$basis));
            audienceHttpExpect((bool)$s->one("SELECT c.id FROM marketing_contacts c WHERE c.id=? AND $sql",[$current,...$args])!==$linked,
                'Saved follow-up segment matches the dashboard');
        }
        [$sql,$args]=$s->where(['archived'=>'all'],['field'=>'giving:thank_you','operator'=>'between',
            'value'=>'2024-04-01','end_date'=>'2024-05-03','timezone'=>'UTC']);
        audienceHttpExpect(array_map('intval',array_column($s->all("SELECT c.id FROM marketing_contacts c WHERE c.id IN (?,?) AND $sql",
            [$old,$current,...$args]),'id'))===($deleted?[]:[$old]),'Mail attribution stays on the original recipient');
    };
    $check(false);
    $period=['range'=>'custom','start'=>'2024-04-01','end'=>'2024-05-03'];
    foreach ([
        [[], ' · Hiding No Email Address and Cleaned'],
        [['hide_no_email'=>'0'], ' · Hiding Cleaned'],
        [['hide_cleaned'=>'0'], ' · Hiding No Email Address'],
        [['hide_no_email'=>'0','hide_cleaned'=>'0'], ''],
    ] as [$choices,$label]) {
        $window=givingWindow($period+$choices,new DateTimeImmutable('2024-05-04 12:00:00 UTC'));
        $contacts=$admin(givingConnectionsUrl(givingCohortRules($window)['needs_thanks']));
        audienceHttpExpect($contacts['status']===200 && str_contains($contacts['body'],
            'Unthanked donors · Gifts 2024-04-01 – 2024-05-03'.$label.'<'),'Connections shows the active follow-up exclusions');
    }
    audienceHttpExpect($admin($pair)['status']===400 && !str_contains($admin($review)['body'],$email('old')),
        'Name alone never qualifies or enables a direct approval');
    $s->event($old,'donation_added',['donated_at'=>$at,'amount'=>'29.11']);
    $s->event($old,'donation_added',['donated_at'=>$at,'amount'=>'29.11']);
    $otherPair=$review.'&left='.$old.'&right='.$other;
    $list=$admin($review);
    audienceHttpExpect($list['status']===200 && str_contains($list['body'],$email('new')) &&
        str_contains($list['body'],'1 historical gift with identical'),'Suggest corroborated contacts once per distinct match');
    $form=static function(string $url,bool $remove=false) use ($admin): array {
        $response=$admin($url);
        audienceHttpExpect($response['status']===200 && preg_match('/name="preview" value="([a-f0-9]{64})"/',$response['body'],$match)===1,
            'Decision form must include an up-to-date preview');
        return ['csrf_token'=>audienceHttpCsrf($response),'action'=>$remove?'revoke_donor_link':'approve_donor_link',
            'preview'=>$match[1],'confirmed'=>'1','reason'=>'Reviewed & verified'];
    };
    $post=$form($pair);
    $comparison=$admin($pair)['body'];
    $profile='audience.php?view=contact&id=';
    audienceHttpExpect(!str_contains($admin($profile.$current)['body'],'person-donor-link'),
        'A suggested match alone does not mark the profile as linked');
    audienceHttpExpect(str_contains($comparison,'2 gifts would be marked thanked'),'Show affected gifts before approval');
    foreach ([$old=>'old',$current=>'new'] as $id=>$label) {
        $href='audience.php?view=contact&id='.$id;
        $anchor='<a href="'.htmlspecialchars($href).'" target="_blank" rel="noopener"';
        audienceHttpExpect(str_contains($list['body'],'<strong>'.$anchor) && str_contains($comparison,'<h3>'.$anchor)
            && str_contains($admin($href)['body'],$email($label)),'Identically named connections open their own profiles in new tabs');
    }
    audienceHttpExpect($admin($pair,['csrf_token'=>'invalid']+$post)['status']===400
        && $admin($pair,['confirmed'=>'0']+$post)['status']===400 && $admin($pair,['reason'=>'']+$post)['status']===400,
        'Require CSRF, explicit confirmation and reason');
    $gift($current,'2024-05-02 15:00:00','32');
    audienceHttpExpect($admin($pair,$post)['status']===400,'Changed preview must be reviewed again');
    $conflict=$form($otherPair);
    $post=$form($pair);
    audienceHttpExpect($admin($pair,$post)['status']===303,'Approve reviewed pair');
    audienceHttpExpect($admin($pair,$post)['status']===400 && $admin($otherPair,$conflict)['status']===400,
        'No replay, competing link or chain');
    $check(true);
    foreach ([$old=>$current,$current=>$old] as $id=>$peer) {
        $page=$admin($profile.$id);
        audienceHttpExpect($page['status']===200 && str_contains($page['body'],'id="linked-connection-title">Linked Connection')
            && str_contains($page['body'],'href="'.htmlspecialchars($profile.$peer).'" target="_blank" rel="noopener"')
            && str_contains($page['body'],$email($peer===$old?'old':'new'))
            && str_contains($page['body'],'href="'.htmlspecialchars($pair).'"')
            && !str_contains($page['body'],'Reviewed &amp; verified'),
            'Both profiles link to the other connection and the same administrator review without publishing the reason');
    }
    foreach ([$editor,$reviewer] as $client) {
        $page=$client($profile.$current.'&tab=giving');
        audienceHttpExpect($page['status']===200 && str_contains($page['body'],'person-donor-link')
            && str_contains($page['body'],$email('old')) && !str_contains($page['body'],'review=duplicates')
            && !str_contains($page['body'],'Reviewed &amp; verified'),'Profile readers can see an approved link without administrative access');
    }
    audienceHttpExpect(!str_contains($admin($profile.$other)['body'],'person-donor-link'),
        'An identical name on a third profile does not display a link');
    $list=$admin($review);
    audienceHttpExpect(str_contains($list['body'],'Approved Donor Links · 1') && str_contains($list['body'],'Reviewed &amp; verified'),
        'Audited administrator approval is visible and escaped');
    $export=$editor('audience.php?export=person&id='.$current);
    audienceHttpExpect($export['status']===200 && !str_contains($export['body'],'donor_link_approved')
        && !str_contains($export['body'],'Reviewed & verified'),'Administrator decisions stay out of contact exports');
    audienceHttpExpect($s->person($old)['email_status']==='unsubscribed' && $s->person($current)['email_status']==='non-subscribed'
        && (int)$s->one('SELECT COUNT(*) n FROM marketing_donations WHERE contact_id=?',[$current])['n']===3,
        'No contact consent or gift movement');
    $gift($current,'2024-05-03 12:00:00','35');
    $gift($current,'2024-05-03 12:00:00.000001','45');
    [$status,$args]=audienceGiftThanksSql('2024-05-03 00:00:00',1);
    audienceHttpExpect((int)$s->one("SELECT SUM(thanked) n FROM ($status) f WHERE contact_id=?",[...$args,$current])['n']===0,
        'A linked letter cannot thank simultaneous or later gifts');
    $send($old,$email('old'),'2024-05-04 10:00:00');
    $check(true,false,'May 4, 2024');
    audienceHttpExpect(str_contains($admin($pair)['body'],'5 gifts would need a thank-you again'),'Preview removal including later mail');
    audienceHttpExpect($admin($pair,$form($pair,true))['status']===303,'Remove link');
    $check(false);
    audienceHttpExpect(!str_contains($admin($profile.$old)['body'],'person-donor-link')
        && !str_contains($admin($profile.$current)['body'],$email('old')),'Removing the link clears both profiles');
    audienceHttpExpect($admin($pair,$post)['status']===400,'Replaying the pre-revocation approval cannot recreate the link');
    for ($day=1;$day<=11;$day++) $gift($current,sprintf('2024-03-%02d 12:00:00',$day),'10');
    $firstPage=$admin($pair.'&affected_size=10')['body'];
    $lastPage=$admin($pair.'&affected_size=10&affected_page=99')['body'];
    audienceHttpExpect(str_contains($firstPage,'1–10 of 16') && str_contains($firstPage,'&amp;left='.$old.'&amp;right='.$current.'&amp;affected_page=2')
        && str_contains($lastPage,'11–16 of 16') && str_contains($lastPage,'16 gifts would be marked thanked'),
        'Review pages retain the pair, clamp to the last page and count all changes');
    audienceHttpExpect($admin($pair,$form($pair))['status']===303,'An administrator can review and approve again');
    $s->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$old]);
    $check(false,true);
    audienceHttpExpect(!str_contains($admin($profile.$current)['body'],'person-donor-link'),'A deleted connection is no longer shown');
    audienceHttpExpect($admin($pair)['status']===400,'Deleted records cannot contribute letters or be relinked');
    echo "Donor link review, matching and removal passed.\n";
})();

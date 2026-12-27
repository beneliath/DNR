<?php
declare(strict_types=1);

$givingTableStore = new AudienceStore($conn, 1, $clientUserIds['editor'], 'Giving table fixture');
$givingTableCookies = file_get_contents($cookies[1]);
$givingTablePrefix = 'giving-table-'.$suffix;
$givingTableExpected = [];
foreach (['0.00','2.00','9.01','10.00','99.99','100.00','1000.00','100.01','10.01','0.00','500.00','10.00'] as $index=>$amount) {
    $personId = $givingTableStore->savePerson(['email'=>$givingTablePrefix.'-'.$index.'@example.invalid','email_status'=>'non-subscribed']);
    $givingTableExpected[] = ['id'=>$personId,'cents'=>(int)str_replace('.','',$amount),'display'=>'$'.number_format((float)$amount,2)];
    if ($amount === '0.00') continue;
    foreach ($amount === '100.01' ? ['40.01','60.00'] : [$amount] as $part) {
        $givingTableStore->saveDonation($personId,['donated_at'=>'2026-01-01 12:00:00','amount'=>$part]);
    }
}
$scheduledId = $givingTableExpected[0]['id'];
$givingTableStore->write("INSERT INTO marketing_giving_schedules (audience_id,run_key,remote_id,contact_id,status,cadence,published)
    VALUES (1,?,UUID(),?,'active','FREQ=MONTHLY',1)",[$suffix,$scheduledId]);
foreach (['asc','desc'] as $direction) {
    $expected = $givingTableExpected;
    usort($expected,static fn($a,$b)=>(($a['cents']<=>$b['cents'])?:($a['id']<=>$b['id']))*($direction==='asc'?1:-1));
    $actualIds = [];
    foreach ([1,2] as $pageNumber) {
        $response = $editor('audience.php?'.http_build_query(['q'=>$givingTablePrefix,'sort'=>'all_time_giving','direction'=>$direction,'per_page'=>10,'page'=>$pageNumber]));
        audienceHttpExpect($response['status']===200,'Giving totals list loads in either sort direction');
        $document=new DOMDocument();@$document->loadHTML($response['body']);$xpath=new DOMXPath($document);
        $heading=$xpath->query('//th[@data-column="all_time_giving"]')->item(0);
        audienceHttpExpect($heading && !$heading->hasAttribute('hidden') && $heading->getAttribute('aria-sort')===($direction==='asc'?'ascending':'descending'),'All-Time Giving is visible and reports its sort direction');
        foreach ($xpath->query('//tr[@data-connection-row]') as $row) {
            $link=$xpath->query('.//td[@data-column="email"]/a',$row)->item(0);parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY),$personQuery);
            $personId=(int)$personQuery['id'];$actualIds[]=$personId;
            $badges=$xpath->query('.//td[@data-column="email"]/span[@class="giving-recurring-badge"]',$row);
            audienceHttpExpect($badges->length===(int)($personId===$scheduledId),'The recurring badge follows its connection through sorting and paging');
            $expectedRow=array_values(array_filter($expected,static fn($entry)=>$entry['id']===$personId))[0];
            audienceHttpExpect(trim($xpath->query('.//td[@data-column="all_time_giving"]',$row)->item(0)->textContent)===$expectedRow['display'],'All-Time Giving displays the complete donation sum, including zero');
        }
        $sortLink=$xpath->query('.//a',$heading)->item(0);parse_str(parse_url($sortLink->getAttribute('href'),PHP_URL_QUERY),$nextSort);
        audienceHttpExpect(($nextSort['direction']??'')===($direction==='asc'?'desc':'asc') && ($nextSort['q']??'')===$givingTablePrefix && (int)($nextSort['per_page']??0)===10,'Giving sort toggles direction while retaining search and page size');
    }
    audienceHttpExpect($actualIds===array_column($expected,'id'),'All-Time Giving sorts numerically across the full paginated result with stable ties');
}
$readOnlyList = $reviewer('audience.php?view=contacts&q='.$givingTablePrefix.'-0');
audienceHttpExpect(str_contains($readOnlyList['body'],$givingTablePrefix.'-0@example.invalid')
    && !str_contains($readOnlyList['body'],'giving-recurring-badge'),'Reviewers see the connection without restricted schedule details');
$scheduledPath = 'audience.php?view=contact&id='.$scheduledId;
foreach (['overview','giving'] as $profileTab) {
    $profile = $editor($scheduledPath.'&tab='.$profileTab);
    audienceHttpExpect($profile['status']===200 && substr_count($profile['body'],'class="giving-recurring-badge"')===1,
        'The current schedule badge stays visible across profile tabs');
}
audienceHttpExpect(!str_contains($reviewer($scheduledPath)['body'],'giving-recurring-badge'),
    'The profile applies the same schedule visibility as the list');
$givingTableStore->write('DELETE FROM marketing_giving_schedules WHERE contact_id=? AND run_key=?',[$scheduledId,$suffix]);
// Equal timestamps still have a deterministic cumulative order, with exact cents.
$givingTiePerson=$givingTableStore->savePerson(['email'=>'giving-ties-'.$suffix.'@example.invalid','email_status'=>'non-subscribed']);
foreach (['0.10','0.20','0.30'] as $amount) $givingTableStore->saveDonation($givingTiePerson,['donated_at'=>'2026-01-01 12:00:00','amount'=>$amount]);
$givingTiePath='audience.php?view=contact&id='.$givingTiePerson.'&tab=giving';
audienceHttpExpect($givingRunningValues($editor($givingTiePath.'&giving_direction=asc'))===['$0.10','$0.30','$0.60'],'Running totals distinguish equal timestamps in chronological insertion order');
audienceHttpExpect($givingRunningValues($editor($givingTiePath))===['$0.60','$0.30','$0.10'],'Reversing display order preserves each gift’s running total');
// Leave the shared editor client with the suite's initial Connections sort preference.
$editor('audience.php?sort=created_at&direction=desc');
file_put_contents($cookies[1], $givingTableCookies);

<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST') !== '1' || getenv('DNR_INTEGRATION_TARGET') !== 'disposable') { echo "Short link HTTP tests skipped (disposable server required).\n"; exit; }
$source = getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__ . '/../src';
require_once $source . '/bootstrap.php';
require_once __DIR__ . '/integration_auth_helpers.php';
require_once $source . '/presentation_helpers.php';
$base = rtrim(getenv('DNR_TEST_BASE_URL') ?: 'http://127.0.0.1:8080','/');
if (!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)) throw new RuntimeException('Loopback server required.');
function expectLinkHttp(bool $ok,string $message):void { if(!$ok) throw new RuntimeException($message); }
$request=static function(string $path,?array $post=null,string $cookie='',array $extra=[],bool $head=false)use($base):array{
 $c=curl_init($base.'/'.$path);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_USERAGENT=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36']);
 if($cookie!=='')curl_setopt($c,CURLOPT_COOKIE,$cookie);if($post!==null)curl_setopt($c,CURLOPT_POSTFIELDS,count(array_filter($post,fn($v)=>$v instanceof CURLFile)) ? $post : http_build_query($post));if($extra)curl_setopt($c,CURLOPT_HTTPHEADER,$extra);if($head)curl_setopt($c,CURLOPT_NOBODY,true);
 $r=curl_exec($c);expectLinkHttp(is_string($r),'HTTP request failed: '.curl_error($c));$size=(int)curl_getinfo($c,CURLINFO_HEADER_SIZE);
 return ['status'=>(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE),'headers'=>substr($r,0,$size),'body'=>substr($r,$size)];
};
$speaker=saveSpeaker($conn,['name'=>'HTTP QR Fixture '.bin2hex(random_bytes(3)),'email'=>'qr-http@example.com','phone'=>'+19494002892','website_url'=>'https://example.com/path?a=1&b=2','donation_url'=>'https://example.com/give']);
$conn->query("INSERT INTO organizations(organization_name) VALUES ('HTTP QR Fixture ".bin2hex(random_bytes(4))."')");$org=(int)$conn->insert_id;
$conn->query("INSERT INTO engagements(organization_id,event_title,event_start_date,event_end_date,event_type,confirmation_status) VALUES ($org,'HTTP QR Fixture','2026-10-01','2026-10-01','conference','under_review')");$event=(int)$conn->insert_id;
$conn->begin_transaction();syncEngagementPresentations($conn,$event,normalizeEngagementPresentations([['speaker_id'=>$speaker,'topic_title'=>'HTTP QR Fixture']],'2026-10-01','2026-10-01',$speaker));$conn->commit();
$pid=(int)$conn->query("SELECT id FROM presentations WHERE engagement_id=$event")->fetch_assoc()['id'];
$links=fetchPresentationShortLinks($conn,$pid);$web=$links[0];$userIds=[];$sessionIds=[];
try{
 expectLinkHttp($request('short_links.php')['status']===302,'Statistics require authentication');
 expectLinkHttp($request('short_link_qr.php?id='.$web['id'])['status']===302,'QR downloads require authentication');
 $r=$request('surls/'.$web['code'].'?code=ffffffffffffffff');
 expectLinkHttp($r['status']===302&&str_contains($r['headers'],'Location: https://example.com/path?a=1&b=2'),'Dedicated route resolves persisted destination and ignores injected code');
 expectLinkHttp(str_contains(strtolower($r['headers']),'no-store')&&!str_contains(strtolower($r['headers']),'set-cookie:'),'Redirect is not cached and sets no visitor cookie');
 $count=fn()=>(int)$conn->query('SELECT COALESCE(SUM(visits),0) AS n FROM short_link_stats WHERE link_id='.(int)$web['id'])->fetch_assoc()['n'];
 expectLinkHttp($count()===1,'Ordinary visit counted once');
 $request('surls/'.$web['code'],null,'',[],true);
 $request('surls/'.$web['code'],null,'',['User-Agent: Googlebot']);
 expectLinkHttp($count()===1,'HEAD and bots excluded');
 expectLinkHttp($request('surls/ffffffffffffffff')['status']===404,'Unknown short link returns 404');
 expectLinkHttp(array_column($links,'link_type')===['website','donation'],'New presentation without PDF has only website and donation links');
 $pdf="%PDF-1.4\nNotes fixture\nstartxref\n0\n%%EOF\n";
 $asset=['data'=>$pdf,'filename'=>'http-notes.pdf','size'=>strlen($pdf),'sha256'=>hash('sha256',$pdf,true)];
 $conn->begin_transaction();
 applyPresentationAssetChanges($conn,$event,$pid,['speaker_notes'=>['action'=>'replace','asset'=>$asset]]);
 ensurePresentationShortLinks($conn,$pid);
 $conn->commit();
 $links=fetchPresentationShortLinks($conn,$pid);$notes=array_values(array_filter($links,fn($link)=>$link['link_type']==='notes'))[0];
 $notesCount=fn()=>(int)$conn->query('SELECT COALESCE(SUM(visits),0) AS n FROM short_link_stats WHERE link_id='.(int)$notes['id'])->fetch_assoc()['n'];
 $notesQrBefore=$conn->query('SELECT * FROM short_link_qr_images WHERE link_id='.(int)$notes['id'])->fetch_assoc();
 $r=$request('surls/'.$notes['code']);
 expectLinkHttp($r['status']===302&&preg_match('/^Location:\s*(\/surls\/[a-f0-9]{16}\/speaker-notes\.pdf)\s*$/mi',$r['headers'],$downloadMatch)===1,'Scanning the existing notes QR redirects directly to a named PDF');
 $notesDownload=ltrim($downloadMatch[1],'/');
 expectLinkHttp($notesDownload==='surls/'.$notes['code'].'/speaker-notes.pdf','Download destination preserves the original bearer code');
 expectLinkHttp(!str_contains(strtolower($r['headers']),'set-cookie:')&&str_contains(strtolower($r['headers']),'no-store'),'Notes redirect needs no session and is not cached');
 expectLinkHttp(!str_contains(strtolower($r['headers']),'content-disposition:')&&$notesCount()===1,'QR navigation counts one link visit before cached PDF delivery');
 expectLinkHttp($request('surls/'.$notes['code'],null,'',[],true)['status']===302&&$notesCount()===1,'HEAD follows the same redirect without counting');
 $r=$request($notesDownload);
 expectLinkHttp($r['status']===200&&$r['body']===$pdf&&str_contains($r['headers'],'inline; filename="http-notes.pdf"'),'Public notes view serves the exact PDF inline');
 expectLinkHttp(str_contains(strtolower($r['headers']),'content-type: application/pdf')&&str_contains($r['headers'],"default-src 'none'; frame-ancestors 'none'")&&str_contains(strtolower($r['headers']),'x-content-type-options: nosniff'),'Named PDF supports browser viewing with resource restrictions and nosniff');
 expectLinkHttp(preg_match('/^Content-Security-Policy:[^\r\n]*\bsandbox\b/mi',$r['headers'])===0,'The PDF response does not sandbox the browser viewer');
 expectLinkHttp(!str_contains(strtolower($r['headers']),'set-cookie:')&&$notesCount()===1,'PDF delivery does not double-count the redirect and sets no cookie');
 $head=$request($notesDownload,null,'',[],true);
 expectLinkHttp($head['status']===200&&$head['body']===''&&str_contains($head['headers'],'Content-Length: '.strlen($pdf))&&$notesCount()===1,'PDF HEAD reports the file size without downloading or counting');
 $r=$request($notesDownload,null,'',['Range: bytes=3-10']);
 expectLinkHttp($r['status']===206&&$r['body']===substr($pdf,3,8),'Notes support byte ranges');
 expectLinkHttp($notesCount()===1,'Continuation ranges do not inflate downloads');
 expectLinkHttp($request($notesDownload,null,'',['Range: bytes=99999-'])['status']===416,'Invalid range rejected');
 $mobileAgents=[
  'iPhone Firefox'=>'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/142.0 Mobile/15E148 Safari/605.1.15',
  'iPhone Safari'=>'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1',
  'Android Chrome'=>'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36',
 ];
 foreach($mobileAgents as$agentName=>$agent){
  $scan=$request('surls/'.$notes['code'],null,'',['User-Agent: '.$agent]);
  expectLinkHttp($scan['status']===302&&str_contains($scan['headers'],'Location: /'.$notesDownload),'Same redirect for '.$agentName);
  $download=$request($notesDownload,null,'',['User-Agent: '.$agent]);
  expectLinkHttp($download['status']===200&&$download['body']===$pdf&&str_contains($download['headers'],'inline; filename="http-notes.pdf"')&&str_contains(strtolower($download['headers']),'content-type: application/pdf'),'Same inline PDF response for '.$agentName);
 }
 expectLinkHttp($notesCount()===4,'Each redirect plus download counts once');
 $r=$request($notesDownload.'?code=ffffffffffffffff&download=0',null,'',['Sec-Purpose: prefetch']);
 expectLinkHttp($r['status']===200&&$r['body']===$pdf&&$notesCount()===4,'Named PDF route ignores injected query values and excludes prefetches');
 expectLinkHttp($request($notesDownload,[])['status']===405,'PDF endpoint rejects unsupported methods');
 expectLinkHttp($request('surls/'.$web['code'].'/speaker-notes.pdf')['status']===404,'PDF endpoint cannot redirect a different resource type');
 expectLinkHttp($conn->query('SELECT * FROM short_link_qr_images WHERE link_id='.(int)$notes['id'])->fetch_assoc()===$notesQrBefore,'Download routing preserves stored QR images and their URL');
 $donate=(int)array_column($links,'id','link_type')['donation'];
 $conn->begin_transaction();
 try {
  $conn->execute_query("INSERT INTO marketing_contacts(audience_id,email,notes,custom_json) VALUES (1,?,'',JSON_OBJECT())",['qr-'.bin2hex(random_bytes(6)).'@example.invalid']);
  $giver=(int)$conn->insert_id;
  $conn->execute_query("UPDATE marketing_contacts SET first_name='Casey',last_name='A & B' WHERE id=?",[$giver]);
  $conn->execute_query("INSERT INTO short_link_stats_archive(link_id,visit_hour,visits) VALUES (?,'2018-05-01 22:00:00',2)",[$donate]);
  foreach ([[$donate,'2018-05-01 23:00:00'],[$web['id'],'2018-05-01 10:00:00'],[$donate,'2018-05-02 00:00:00']] as [$resource,$hour]) {
   $conn->execute_query("INSERT INTO short_link_stats(link_id,visit_hour,browser,os,country,referrer,visits) VALUES (?,?,'Chrome','Linux','US','',3)",[$resource,$hour]);
  }
  foreach (['2018-05-01 21:59:59','2018-05-01 22:00:00','2018-05-02 14:00:00','2018-05-02 22:59:59','2018-05-02 23:00:00'] as $time) {
   $conn->execute_query("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label) VALUES (?,?,12.34,'Manual Entry','QR fixture')",[$giver,$time]);
  }
  $start=new DateTimeImmutable('2018-05-01 22:00:00 UTC');
  $giving=shortLinkGivingContext($conn,$donate,$start,1);
  expectLinkHttp($giving['min_visits']===2 && $giving['max_visits']===2 && $giving['cents']===1234,'One hour includes the start and excludes the next hour');
  $giving=shortLinkGivingContext($conn,$donate,$start,25);
  expectLinkHttp($giving['gifts']===3 && $giving['donors']===1 && $giving['cents']===3702 && $giving['min_visits']===8,'Count account gifts up to but excluding the exact end of a multi-day presentation window');
  expectLinkHttp(!isset($giving['donations']) && !isset($giving['locations']),'Card does not fetch donor or visit details');
  $conn->execute_query("UPDATE short_link_stats SET region='Texas',city='Dallas' WHERE link_id=? AND visit_hour='2018-05-01 23:00:00'",[$donate]);
  $giving=shortLinkGivingContext($conn,$donate,$start,25,['donations_page'=>90]);
  expectLinkHttp(array_column($giving['donations'],'donor')===array_fill(0,3,'Casey A & B') &&
      (int)array_sum(array_column($giving['donations'],'cents'))===$giving['cents'] && $giving['donations_pager']['page']===1,
      'Donor names, individual gifts and page limits reconcile to summary');
  expectLinkHttp($giving['places']===3 && array_sum(array_column($giving['locations'],'max_visits'))===8,
      'City estimates, country-only visits and archived counts appear separately');
  $linkId=$donate; $givingHours=25;
  $h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
  $visitCount=static fn($row)=>number_format((int)$row['max_visits']);
  require_once $source.'/audience_giving.php';
  ob_start();
  require $source.'/templates/presentation_giving_details.php';
  $details=ob_get_clean();
  expectLinkHttp(substr_count($details,'Casey A &amp; B')===3 && substr_count($details,'$12.34')===3 &&
      str_contains($details,'Dallas, Texas, United States') && str_contains($details,'Location unavailable'),
      'Display escaped donors and amounts separately from anonymous locations');
  $giving=shortLinkGivingContext($conn,$donate,$start->modify('+15 minutes'),1,[]);
  expectLinkHttp($giving['min_visits']===0 && $giving['max_visits']===5 && $giving['gifts']===0,'Partial hours bound uncertain visits, with exact gift timestamps');
  expectLinkHttp(!$giving['donations'] && array_sum(array_column($giving['locations'],'min_visits'))===0 &&
      array_sum(array_column($giving['locations'],'max_visits'))===5,'Partial-hour locations share the visit bounds');
  // 22:15 is included, 23:15 is excluded. Minute zero is distinct from the old hourly total.
  foreach ([['22',14],['22',15],['23',0],['23',14],['23',15]] as [$hour,$minute]) {
   $conn->execute_query("INSERT INTO short_link_stats(link_id,visit_hour,visit_minute,browser,os,country,referrer,region,city)
       VALUES (?,?,?,'Chrome','Linux','US','','Texas','Dallas')",[$donate,"2018-05-01 $hour:00:00",$minute]);
  }
  $giving=shortLinkGivingContext($conn,$donate,$start->modify('+15 minutes'),1,[]);
  expectLinkHttp($giving['min_visits']===3 && $giving['max_visits']===8 && $giving['places']===2 &&
      (int)$giving['locations'][0]['min_visits']===3 && (int)$giving['locations'][0]['max_visits']===6,
      'Only in-window minute visits count alongside older hourly totals');
  $giving=shortLinkGivingContext($conn,$donate,$start->modify('+74 minutes'),1,[]);
  expectLinkHttp($giving['min_visits']===2 && $giving['max_visits']===8,'A later start uses the same minute counts');
  $giving=shortLinkGivingContext($conn,$donate,$start->modify('+16 hours'),1,[]);
  expectLinkHttp(!$giving['locations'] && count($giving['donations'])===1 && (int)$giving['donations'][0]['contact_id']===$giver,'Account-wide giving is context even without visits');
  $dst=new DateTimeImmutable('2025-03-09 01:15:00',new DateTimeZone('America/Chicago'));
  expectLinkHttp(shortLinkGivingContext($conn,$donate,$dst,48)['end']->format('Y-m-d H:i')==='2025-03-11 02:15','Window counts elapsed hours over daylight saving');
  // Render the actual card inside the fixture transaction so no test donor survives rollback.
  $localStart=$start->setTimezone(applicationTimezone());
  $conn->execute_query('UPDATE presentations SET presentation_date=?,presentation_time=? WHERE id=?',
      [$localStart->format('Y-m-d'),$localStart->format('H:i:s'),$pid]);
  $short_link_presentation_id=$pid;
  $engagement_id=$event;
  $_SESSION['role']='editor';
  ob_start();
  require $source.'/templates/presentation_short_links.php';
  $cards=ob_get_clean();
  expectLinkHttp(substr_count($cards,'Account net giving · 2 hours')===1 && str_contains($cards,'1 donation · $12.34'),'Only Donate shows gifts in the fixed two-hour window');
  expectLinkHttp(str_contains($details,'Hide Non-First Recurring Gifts') && str_contains($details,'aria-checked="true"'),
      'The recurring filter is visible and defaults to hiding later installments');
  $planA='aaaaaaaa-0000-4000-8000-000000000001';
  $planB='bbbbbbbb-0000-4000-8000-000000000002';
  $conn->execute_query("UPDATE marketing_donations SET frequency='recurring',recurring_id=? WHERE contact_id=? AND donated_at<=?",
      [$planA,$giver,'2018-05-01 22:00:00']);
  // A different first payment, a tied second payment, a gift with no plan and a one-time gift.
  foreach ([[$planB,'recurring',25],[$planB,'recurring',30],[null,'recurring',10],[null,'one_time',5]] as [$plan,$frequency,$amount]) {
   $conn->execute_query("INSERT INTO marketing_donations(contact_id,donated_at,amount,source,actor_label,frequency,recurring_id)
       VALUES (?,'2018-05-01 22:15:00',?,'Manual Entry','QR fixture',?,?)",[$giver,$amount,$frequency,$plan]);
  }
  $all=shortLinkGivingContext($conn,$donate,$start,2,['hide_repeats'=>'0']);
  $filtered=shortLinkGivingContext($conn,$donate,$start,2,[]);
  expectLinkHttp(shortLinkGivingContext($conn,$donate,$start,2)['cents']===$filtered['cents'],'Card matches the default report');
  expectLinkHttp($all['gifts']===5 && $all['cents']===8234 && $filtered['gifts']===3 && $filtered['cents']===4000 &&
      $filtered['donors']===1 && $filtered['donations_pager']['total']===3 && count($filtered['donations'])===3 &&
      $filtered['locations']===$all['locations'],'Filter prior plan installments across the full history without altering anonymous visits');
  unset($_SESSION['role']);
 } finally { $conn->rollback(); }
 foreach(['admin','editor','reviewer']as$role){
  $name='qr-http-'.bin2hex(random_bytes(5));$hash=password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT);
  $stmt=$conn->prepare('INSERT INTO users(username,password,role) VALUES(?,?,?)');$stmt->bind_param('sss',$name,$hash,$role);$stmt->execute();$uid=(int)$conn->insert_id;$userIds[]=$uid;
  startSecureSession();$_SESSION=['user_id'=>$uid,'username'=>$name,'role'=>$role,'authenticated_role'=>$role,'auth_version'=>1,'auth_complete'=>true,'_csrf_token'=>bin2hex(random_bytes(32))];
        completeIntegrationTestMfaSession();$csrf=$_SESSION['_csrf_token'];$sessionIds[]=session_id();$cookie=session_name().'='.session_id();session_write_close();
  foreach(['slides','notes']as$assetType){
   $assetPath='presentation_asset.php?id='.$pid.'&type='.$assetType;
   expectLinkHttp($request($assetPath)['status']===302,'Presentation download button still requires login: '.$assetType);
   $buttonDownload=$request($assetPath,null,$cookie,['User-Agent: '.$mobileAgents['iPhone Firefox']]);
   $expectedPdf=isset($uploadedPdf)?$uploadedPdf:$pdf;
   $expectedFilename=isset($uploadedPdf)?'uploaded-notes.pdf':'http-notes.pdf';
   expectLinkHttp($buttonDownload['status']===200&&$buttonDownload['body']===$expectedPdf&&str_contains(strtolower($buttonDownload['headers']),'content-type: application/pdf')&&str_contains($buttonDownload['headers'],'inline; filename="'.$expectedFilename.'"')&&str_contains($buttonDownload['headers'],"default-src 'none'; frame-ancestors 'none'"),'View buttons and the public QR use the same inline PDF response: '.$role.' '.$assetType);
  }
  $r=$request('short_links.php?presentation_id='.$pid,null,$cookie);
  expectLinkHttp($r['status']===200&&str_contains($r['body'],'HTTP QR Fixture'),'All MOED roles can view statistics: '.$role);
  expectLinkHttp(preg_match('/<script[^>]*id="short-link-stats-data"[^>]*>(.*?)<\/script>/s',$r['body'],$chartMatch)===1,'Authenticated chart data is included: '.$role);
  $chartData=json_decode($chartMatch[1],true,512,JSON_THROW_ON_ERROR);
  expectLinkHttp($chartData['total']===$count()+$notesCount(),'Combined presentation statistics include website and notes traffic: '.$role);
  $combinedDoc=new DOMDocument();@$combinedDoc->loadHTML($r['body']);$combinedXpath=new DOMXPath($combinedDoc);
  expectLinkHttp($combinedXpath->query('//form[@id="short-link-filters"]//a[normalize-space()="Clear Filters" and @href="short_links.php?presentation_id='.$pid.'"]')->length===1,'Clearing date and resource filters preserves the presentation');
  expectLinkHttp($combinedXpath->query('//a[normalize-space()="Back to Presentation" and @href="view_engagement.php?id='.$event.'#presentation-'.$pid.'"]')->length===1,'Combined report returns to the particular presentation');
  expectLinkHttp($chartData['total']>0 && array_sum(array_column($chartData['timeline'],'total'))===$chartData['total'],'Chart series matches the filtered visit total: '.$role);
  expectLinkHttp(str_contains($r['body'],'name="target_url"')===($role!=='reviewer'),'Reviewer sees no edit form');
  $qrReport=$request('short_links.php?id='.$web['id'],null,$cookie);
  expectLinkHttp($qrReport['status']===200&&str_contains($qrReport['body'],'Website QR Code Statistics'),'Resource-specific QR report available: '.$role);
  expectLinkHttp(preg_match('/<script[^>]*id="short-link-stats-data"[^>]*>(.*?)<\/script>/s',$qrReport['body'],$qrChartMatch)===1,'QR report contains chart data');
  $qrChartData=json_decode($qrChartMatch[1],true,512,JSON_THROW_ON_ERROR);
  expectLinkHttp($qrChartData['total']===$count(),'QR report includes only this code, excluding notes traffic');
  $qrDoc=new DOMDocument();@$qrDoc->loadHTML($qrReport['body']);$qrXpath=new DOMXPath($qrDoc);
  expectLinkHttp($qrXpath->query('//form[@id="short-link-filters"]//input[@name="id" and @value="'.$web['id'].'"]')->length===1,'Date filtering retains the QR ID');
  expectLinkHttp($qrXpath->query('//form[@id="short-link-filters"]//a[normalize-space()="Clear Filters" and @href="short_links.php?id='.$web['id'].'"]')->length===1,'Clear Filters retains the QR ID');
  expectLinkHttp($qrXpath->query('//a[starts-with(@href,"short_links.php?presentation_id='.$pid.'&") and normalize-space()="Combined Presentation Statistics"]')->length===1,'A per-code report links to combined statistics with the current date range');
  expectLinkHttp($qrXpath->query('//select[@name="speaker_id" or @name="type"]')->length===0,'QR report offers date filters without cross-speaker filters');
  $engagementView=$request('view_engagement.php?id='.$event,null,$cookie);
  $viewDoc=new DOMDocument();@$viewDoc->loadHTML($engagementView['body']);$viewXpath=new DOMXPath($viewDoc);
  $allowed=$role!=='reviewer';
  expectLinkHttp($viewXpath->query('//details[@class="presentation-resources" and @open]/summary[normalize-space()="Files and QR Codes"]')->length>0,'Presentation resources start expanded: '.$role);
  expectLinkHttp($viewXpath->query('//div[@class="presentation-qr-giving"]')->length===(int)$allowed,'Only editors and admins see the Donate giving summary');
  $donateUrl='short_links.php?id='.$donate.'&giving_hours=';
  $donateReport=$request($donateUrl.'2',null,$cookie);
  expectLinkHttp($viewXpath->query('//a[@href="'.$donateUrl.'2" and normalize-space()="Giving Response"]')->length===(int)$allowed,'Donate QR tile role guard: '.$role);
  expectLinkHttp($donateReport['status']===($allowed?200:403),'Direct Donate URL role guard: '.$role);
  if($allowed){
   expectLinkHttp(str_contains($donateReport['body'],'value="2" selected>2 Hours') && str_contains($request('short_links.php?id='.$donate,null,$cookie)['body'],'giving_hours=2"'), 'Both entry points default to two hours');
   expectLinkHttp(str_contains($donateReport['body'],'Edit Presentations')&&!str_contains($donateReport['body'],'Account Net Giving'),'Missing start cannot invent a giving window');
   $conn->query("UPDATE presentations SET presentation_date='2026-10-01',presentation_time='10:15:00' WHERE id=$pid");
   $timed=$request($donateUrl.'37&from=unused&to=unused',null,$cookie);
   expectLinkHttp(str_contains($timed['body'],'id="giving-donations"') && str_contains($timed['body'],'id="giving-locations"'),'Both detail sections on the authorized report');
   $conn->query("UPDATE presentations SET presentation_date=NULL,presentation_time=NULL WHERE id=$pid");
   expectLinkHttp($timed['status']===200 && str_contains($timed['body'],'Presentation Attribution') && str_contains($timed['body'],'Account Net Giving') && str_contains($timed['body'],'37 Hours')
       && str_contains($timed['body'],'Oct 2, 2026, 11:15 PM') && !str_contains($timed['body'],'from_filter') && !str_contains($timed['body'],'to_filter'),'Presentation schedule sets the entire window');
   foreach(['0','49','1.5','bogus'] as $invalid) expectLinkHttp($request($donateUrl.$invalid,null,$cookie)['status']===400,'Invalid hours');
   expectLinkHttp($request('short_links.php?id='.$web['id'].'&giving_hours=1',null,$cookie)['status']===404,'Only Donate links have giving reports');
  }
  expectLinkHttp(!str_contains($qrReport['body'],'id="giving-response"') && !str_contains($r['body'],'id="giving-response"'),'No giving report for website or combined statistics');
  foreach($links as$generatedLink)expectLinkHttp($viewXpath->query('//div[contains(@class,"presentation-qr-display")]//a[@href="short_links.php?id='.$generatedLink['id'].'"]')->length===1,'Each presentation QR card opens its own statistics: '.$role);
  expectLinkHttp($viewXpath->query('//a[@href="short_links.php?presentation_id='.$pid.'" and normalize-space()="Statistics"]')->length===1,'Each presentation offers combined statistics alongside its per-code links');
  expectLinkHttp($viewXpath->query('//a[starts-with(@href,"reset_presentation_stats.php?")]')->length===0,'View Engagement hides all link and presentation reset controls for every role');
  expectLinkHttp($viewXpath->query('//a[@class="presentation-view-pdf" and @href="presentation_asset.php?id='.$pid.'&type=notes" and @target="_blank" and @rel="noopener" and normalize-space()="View PDF Speaker Notes"]')->length===1,'Each uploaded notes file has its own correctly labelled new-tab button: '.$role);
  $preview=$viewXpath->query('//div[contains(@class,"presentation-qr-display")]//img')->item(0);
  expectLinkHttp($preview instanceof DOMElement && $preview->getAttribute('src')==='data:image/png;base64,'.base64_encode($web['qr_png']),'QR preview embeds the stored PNG without a separate image request');
  foreach(['png','svg']as$format){
   $path='short_link_qr.php?id='.$web['id'].'&format='.$format.'&download=1';
   $stored=$conn->query('SELECT '.$format.' AS bytes FROM short_link_qr_images WHERE link_id='.(int)$web['id'])->fetch_assoc()['bytes'];
   $r=$request($path,null,$cookie);
   expectLinkHttp($r['status']===200&&str_contains($r['headers'],'attachment;')&&$r['body']===$stored,'Authenticated QR download serves exact stored bytes: '.$role.' '.$format);
   $etag='"'.hash('sha256',$stored).'"';
   expectLinkHttp(str_contains($r['headers'],'ETag: '.$etag)&&str_contains($r['headers'],'private, max-age=300'),'Private QR caching with content validator');
   $cached=$request($path,null,$cookie,['If-None-Match: '.$etag]);
   expectLinkHttp($cached['status']===304&&$cached['body']==='','Unchanged stored images support revalidation');
   expectLinkHttp($request($path,null,'',['If-None-Match: '.$etag])['status']===302,'Revalidation still requires authentication');
   $head=$request($path,null,$cookie,[],true);
   expectLinkHttp($head['status']===200&&$head['body']===''&&str_contains($head['headers'],'Content-Length: '.strlen($stored)),'HEAD reports stored image size without a body');
  }
  $post=['link_id'=>$web['id'],'version'=>1,'target_url'=>'https://example.com/changed','is_enabled'=>1,'csrf_token'=>$csrf];
  expectLinkHttp($request('short_links.php?presentation_id='.$pid,array_replace($post,['csrf_token'=>'invalid']),$cookie)['status']===($role==='reviewer'?403:400),'CSRF and reviewer write protection');
  if ($role === 'editor') {
   $edit = $request('edit_engagement.php?id='.$event,null,$cookie);
   expectLinkHttp($edit['status']===200,'Presentation edit form available');
   $doc = new DOMDocument(); @$doc->loadHTML($edit['body']); $xpath = new DOMXPath($doc); $form = [];
   foreach ($xpath->query('//form[@id="engagement-edit-form"]//input | //form[@id="engagement-edit-form"]//select | //form[@id="engagement-edit-form"]//textarea') as $control) {
    $name=$control->getAttribute('name'); $type=$control->getAttribute('type');
    if ($control->hasAttribute('disabled') || $xpath->query('ancestor::template',$control)->length > 0) continue;
    if($name===''||in_array($type,['file','submit','button'],true)||($type==='checkbox'||$type==='radio')&&!$control->hasAttribute('checked'))continue;
    if($control->tagName==='textarea')$value=$control->textContent;
    elseif($control->tagName==='select'){$value='';foreach($control->getElementsByTagName('option')as$index=>$option){if($index===0||$option->hasAttribute('selected'))$value=$option->getAttribute('value');if($option->hasAttribute('selected'))break;}}
    else $value=$control->getAttribute('value');
    $form[$name]=$value;
   }
   $input=$xpath->query('//input[@type="file" and contains(@name,"[speaker_notes]")]')->item(0);
   expectLinkHttp($input instanceof DOMElement,'Notes upload field present');
   expectLinkHttp($xpath->query('//div[contains(@class,"presentation-entry")]//input[@type="file" and contains(@name,"[speaker_notes]")]')->length===1,'Exactly one PDF upload appears per presentation');
   expectLinkHttp(str_contains($edit['body'],'No Replacement Selected'),'Saved PDF is distinguished from a pending replacement');
   $path=tempnam(sys_get_temp_dir(),'qr-notes-upload-');
   $uploadedPdf="%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\nxref\n0 2\n0000000000 65535 f \n0000000009 00000 n \ntrailer\n<< /Root 1 0 R /Size 2 >>\nstartxref\n52\n%%EOF\n";
   file_put_contents($path,$uploadedPdf);
   try {
    $form[$input->getAttribute('name')]=new CURLFile($path,'application/pdf','uploaded-notes.pdf');$form['save_engagement']='1';
    $uploadPrefix=preg_replace('/\[speaker_notes\]$/','',$input->getAttribute('name'));
    $form[$uploadPrefix.'[uploaded_by]']='2147483647';$form[$uploadPrefix.'[uploaded_by_username_snapshot]']='Forged uploader';
    $saved=$request('edit_engagement.php?id='.$event,$form,$cookie);
    if ($saved['status'] !== 302) { preg_match('/<div[^>]*class="[^"]*form-error-summary[^"]*"[^>]*>(.*?)<\/div>/s', $saved['body'], $failure); throw new RuntimeException('Notes upload failed with HTTP '.$saved['status'].': '.strip_tags($failure[1] ?? substr($saved['body'], 0, 200))); }
    $uploadMetadata=$conn->query('SELECT uploaded_by, uploaded_by_username_snapshot, updated_at FROM presentation_notes WHERE presentation_id='.$pid.' AND speaker_id='.$speaker)->fetch_assoc();
    expectLinkHttp((int)$uploadMetadata['uploaded_by']===$uid&&$uploadMetadata['uploaded_by_username_snapshot']===$_SESSION['username'],'The HTTP upload persists the signed-in editor identity');
    $uploadedLabel=(new DateTimeImmutable($uploadMetadata['updated_at'],new DateTimeZone('UTC')))->format('M j, Y g:i A T');
    $savedEdit=$request('edit_engagement.php?id='.$event,null,$cookie);
    expectLinkHttp($savedEdit['status']===200&&str_contains($savedEdit['body'],'By '.htmlspecialchars($uploadMetadata['uploaded_by_username_snapshot'],ENT_QUOTES,'UTF-8'))&&str_contains($savedEdit['body'],'Uploaded '.$uploadedLabel),'The edit page displays the persisted uploader and explicit UTC upload time without a selected profile timezone');
    $invalidForm=$form;unset($invalidForm[$input->getAttribute('name')]);$invalidForm[$uploadPrefix.'[expected_attendance]']='-1';
    $invalidSave=$request('edit_engagement.php?id='.$event,$invalidForm,$cookie);
    expectLinkHttp($invalidSave['status']===200&&str_contains($invalidSave['body'],'By '.htmlspecialchars($uploadMetadata['uploaded_by_username_snapshot'],ENT_QUOTES,'UTF-8'))&&str_contains($invalidSave['body'],'Uploaded '.$uploadedLabel),'Validation errors retain the saved uploader and explicit UTC upload time');
    expectLinkHttp($request('surls/'.$notes['code'])['status']===302&&$request($notesDownload)['body']===$uploadedPdf,'Uploaded notes replace the PDF behind the original QR and download URLs');
   }finally{unlink($path);}
  }
  if($role==='reviewer')expectLinkHttp($request('short_links.php',$post,$cookie)['status']===403,'Reviewer cannot mutate even with valid CSRF');
 }
 // Exercise multiple presentations independently, including cards without notes.
 $moreIds=[];
 for($index=2;$index<=4;$index++){
  $conn->begin_transaction();
  $conn->query("INSERT INTO presentations (engagement_id,speaker_id,topic_title) VALUES ($event,$speaker,'Presentation $index')");
  $moreId=(int)$conn->insert_id;$moreIds[]=$moreId;
  if($index<4)applyPresentationAssetChanges($conn,$event,$moreId,['speaker_notes'=>['action'=>'replace','asset'=>$asset]]);
  ensurePresentationShortLinks($conn,$moreId);$conn->commit();
 }
 $multiView=$request('view_engagement.php?id='.$event,null,$cookie);
 $multiDoc=new DOMDocument();@$multiDoc->loadHTML($multiView['body']);$multiXpath=new DOMXPath($multiDoc);
 expectLinkHttp($multiXpath->query('//a[@class="presentation-view-pdf"]')->length===3,'All three presentations with PDFs have view buttons; an empty presentation has none');
 foreach(array_merge([$pid],array_slice($moreIds,0,2))as$notesId){
  expectLinkHttp($multiXpath->query('//a[@class="presentation-view-pdf" and @href="presentation_asset.php?id='.$notesId.'&type=notes" and @target="_blank" and normalize-space()="View PDF Speaker Notes"]')->length===1,'Presentation '.$notesId.' opens its own Speaker Notes');
 }
 // Remove the added test presentations before the single-resource removal assertions.
 $conn->query('DELETE FROM presentations WHERE id IN ('.implode(',',$moreIds).')');
 $conn->begin_transaction();
 applyPresentationAssetChanges($conn,$event,$pid,['speaker_notes'=>['action'=>'remove']]);
 ensurePresentationShortLinks($conn,$pid);$conn->commit();
 $removedView=$request('view_engagement.php?id='.$event,null,$cookie);
 expectLinkHttp(!str_contains($removedView['body'],'alt="Speaker Notes QR code"')&&!str_contains($removedView['body'],'Speaker Notes QR Code Statistics'),'Removed notes leave no QR image or placeholder card in Presentations');
 expectLinkHttp($request('surls/'.$notes['code'])['status']===404,'Removed notes are unavailable publicly');
 expectLinkHttp($request($notesDownload)['status']===404,'An already resolved download URL cannot serve removed notes');
 $conn->begin_transaction();
 applyPresentationAssetChanges($conn,$event,$pid,['speaker_notes'=>['action'=>'replace','asset'=>$asset]]);
 ensurePresentationShortLinks($conn,$pid);$conn->commit();
 expectLinkHttp(str_contains($request('view_engagement.php?id='.$event,null,$cookie)['body'],'alt="Speaker Notes QR code"'),'Re-uploaded notes reveal the original QR code');
 expectLinkHttp($request('surls/'.$notes['code'])['status']===302&&$request($notesDownload)['body']===$pdf,'Re-uploading restores the same automatic download chain');
 updateShortLink($conn,(int)$notes['id'],1,'',false);
 expectLinkHttp($request('surls/'.$notes['code'])['status']===410&&$request($notesDownload)['status']===410,'Disabling notes revokes both the QR and resolved PDF URL');
 $missingCode=bin2hex(random_bytes(8));
 $conn->query("INSERT INTO short_links (code,engagement_id,presentation_id,speaker_id,link_type,target_url) VALUES ('$missingCode',$event,$pid,$speaker,'bio','https://example.com/bio')");
 $missingId=(int)$conn->insert_id;
 expectLinkHttp($request('short_link_qr.php?id='.$missingId,null,$cookie)['status']===503,'An unprepared legacy QR is never rendered on demand');
 expectLinkHttp($conn->query("SELECT link_id FROM short_link_qr_images WHERE link_id=$missingId")->num_rows===0,'Viewing a missing QR does not write images to the database');
 $before=$conn->query('SELECT * FROM short_link_qr_images WHERE link_id='.(int)$web['id'])->fetch_assoc();
 expectLinkHttp(backfillShortLinkQrImages($conn)===1,'Explicit backfill prepares the legacy link');
 expectLinkHttp(backfillShortLinkQrImages($conn)===0,'Backfill is safely re-runnable without re-rendering existing images');
 expectLinkHttp($conn->query('SELECT * FROM short_link_qr_images WHERE link_id='.(int)$web['id'])->fetch_assoc()===$before,'Backfill preserves existing image bytes, encoded URL and creation time');
 expectLinkHttp($request('short_link_qr.php?id='.$missingId,null,$cookie)['status']===200,'Backfilled image is immediately available');
 updateShortLink($conn,(int)$web['id'],1,'https://example.com/new',false);
 expectLinkHttp($request('surls/'.$web['code'])['status']===410,'Disabled links return 410');
 expectLinkHttp($count()===1,'Disabled links do not record visits');
 $knownReferrer='fixture-0.example.test';
 expectLinkHttp($request('surls/'.$missingCode,null,'',['Referer: https://'.$knownReferrer.'/'])['status']===302,'A visit records its initial breakdown');
 $seed=$conn->execute_query('SELECT visit_hour,browser,os,country FROM short_link_stats WHERE link_id=?',[$missingId])->fetch_assoc();
 // Put the first visit in a different minute so the repeat always exercises the hourly limit across minutes.
 $conn->execute_query('UPDATE short_link_stats SET visit_minute=MOD(visit_minute+30,60) WHERE link_id=? AND visit_minute>=0',[$missingId]);
 for($i=1;$i<512;$i++){
  $conn->execute_query('INSERT INTO short_link_stats(link_id,visit_hour,browser,os,country,referrer) VALUES (?,?,?,?,?,?)',[$missingId,...array_values($seed),'fixture-'.$i.'.example.test']);
 }
 foreach([$knownReferrer,'another.example.test','different.example.test'] as $referrer){
  expectLinkHttp($request('surls/'.$missingCode,null,'',['Referer: https://'.$referrer.'/'])['status']===302,'A full analytics budget leaves redirects available');
 }
 $cappedStats=$conn->execute_query("SELECT COUNT(DISTINCT browser,os,country,referrer,region,city) AS buckets,SUM(visits) AS total,
   COUNT(DISTINCT IF(referrer=?,visit_minute,NULL)) AS known_minutes,
   SUM(IF(browser='Unclassified',visits,0)) AS overflow,SUM(IF(referrer=?,visits,0)) AS known
   FROM short_link_stats WHERE link_id=? AND visit_hour=?",[$knownReferrer,$knownReferrer,$missingId,$seed['visit_hour']])->fetch_assoc();
 expectLinkHttp((int)$cappedStats['known_minutes']===2,'Repeated visits retain both minutes within the same hourly dimension');
 expectLinkHttp((int)$cappedStats['buckets']===513&&(int)$cappedStats['total']===515&&(int)$cappedStats['overflow']===2&&(int)$cappedStats['known']===2,
   'A link hour retains 512 detailed buckets and one overflow bucket while counting all visits');
 expectLinkHttp((int)$conn->execute_query('SELECT SUM(visits) FROM short_link_stats WHERE link_id=? AND visit_minute>=0',
     [$missingId])->fetch_row()[0]===4,'Normal and overflow visits retain their minute');
 // Different cities can share every other dimension. A one-row batch must retire only its own bucket.
 require_once $source.'/data_maintenance_helpers.php';
 foreach(['Dallas'=>3,'Houston'=>2] as $city=>$visits) {
  $conn->execute_query("INSERT INTO short_link_stats(link_id,visit_hour,browser,os,country,region,city,referrer,visits)
      VALUES (?,'2001-01-01 00:00:00','Chrome','Linux','US','Texas',?,'',?)",[$donate,$city,$visits]);
 }
 foreach([1,0] as $remaining) {
  expectLinkHttp(archiveShortLinkStatistics($conn,1)===1,'Archive one place at a time');
  $archived=$conn->execute_query("SELECT SUM(visits),SUM(city<>'') FROM short_link_report_stats
      WHERE link_id=? AND visit_hour='2001-01-01 00:00:00'",[$donate])->fetch_row();
  expectLinkHttp((int)$archived[0]===5 && (int)$archived[1]===$remaining,'Archiving removes places without losing counts');
 }
 foreach([14,15] as $minute) {
  $conn->execute_query("INSERT INTO short_link_stats(link_id,visit_hour,visit_minute,browser,os,country,referrer,visits)
      VALUES (?,'2001-01-02 09:00:00',?,'Chrome','Linux','US','',2)",[$donate,$minute]);
 }
 foreach([1,0] as $remaining) {
  expectLinkHttp(archiveShortLinkStatistics($conn,1)===1,'Archive a single minute');
  $old=shortLinkGivingContext($conn,$donate,new DateTimeImmutable('2001-01-02 09:15:00 UTC'),1);
  expectLinkHttp($old['min_visits']===2 && $old['max_visits']===2,'Archive preserves exact minute boundaries');
 }
}finally{
 $conn->query("DELETE FROM engagements WHERE id=$event");$conn->query("DELETE FROM organizations WHERE id=$org");foreach($userIds as$uid)$conn->query("DELETE FROM users WHERE id=$uid");
 foreach($sessionIds as$id){if(session_status()===PHP_SESSION_ACTIVE)session_write_close();session_id($id);session_start();session_destroy();}
}

echo "Short link HTTP integration tests passed.\n";

<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Subsplash HTTP tests require a disposable database.\n");
require_once (getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src').'/bootstrap.php';
require_once (getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src').'/audience_subsplash_worker.php';
require_once __DIR__.'/integration_auth_helpers.php';
$db=applicationDatabaseConnection();$suffix=bin2hex(random_bytes(5));$cookies=[];$users=[];$checks=0;
$expect=static function(bool $ok,string $message)use(&$checks):void{if(!$ok)throw new RuntimeException($message);$checks++;};
$csrf=static function(array $r):string{preg_match('/name="csrf_token"[^>]*value="([^"]+)"/',$r['body'],$m);if(empty($m[1]))preg_match('/"csrf":"([^"]+)"/',$r['body'],$m);if(empty($m[1]))throw new RuntimeException('Missing CSRF token.');return html_entity_decode($m[1],ENT_QUOTES);};
try{
    $clients=[];
    foreach(['admin','editor','reviewer'] as $role){
        $username='subsplash-'.$role.'-'.$suffix;$password=bin2hex(random_bytes(20));
        $db->execute_query('INSERT INTO users(username,password,role) VALUES (?,?,?)',[$username,password_hash($password,PASSWORD_DEFAULT),$role]);$users[]=(int)$db->insert_id;
        $cookie=tempnam(sys_get_temp_dir(),'subsplash-http-');$cookies[]=$cookie;
        $client=static function(string $path,?array $post=null)use($cookie):array{$c=curl_init('http://127.0.0.1/'.$path);curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIEFILE=>$cookie,CURLOPT_COOKIEJAR=>$cookie,CURLOPT_TIMEOUT=>20]);if($post!==null)curl_setopt($c,CURLOPT_POSTFIELDS,http_build_query($post));$raw=curl_exec($c);if($raw===false)throw new RuntimeException('HTTP fixture failed.');$n=curl_getinfo($c,CURLINFO_HEADER_SIZE);return ['status'=>curl_getinfo($c,CURLINFO_RESPONSE_CODE),'headers'=>substr($raw,0,$n),'body'=>substr($raw,$n)];};
        $r=$client('login.php');$r=$client('login.php',['csrf_token'=>$csrf($r),'username'=>$username,'password'=>$password]);$r=finishIntegrationTestEnrollment($client,$r);$expect($r['status']===302,'Fixture login.');$clients[$role]=$client;
    }
    $path='audience.php?view=subsplash';$admin=$clients['admin'];$page=$admin($path);
    $expect($page['status']===200 && str_contains($page['body'],'Connect Subsplash Giving'),'Administrator settings page renders.');
    $expect(str_contains($page['body'],'Donations in the Last 90 Days') && str_contains($page['body'],'Donations by Calendar Day'),
        'The sync panel explains the donation chart window and interval.');
    $expect(!preg_match('/(?:Warning|Deprecated|Fatal error):/',$page['body']),'No PHP rendering warnings.');
    $expect(str_contains($page['body'],'Connection not configured'),'The connection state is explicit before credentials are saved.');
    $expect(str_contains(strtolower($page['headers']),'cache-control: no-store'),'Settings are not cached.');
    $dashboard='audience.php?view=analytics&section=giving';
    $reviewPath=$dashboard.'&review=unmatched&history=all';
    foreach (['admin','editor','reviewer'] as $role) {
        $report=$clients[$role]($dashboard);
        $expect($report['status']===($role==='reviewer'?403:200),'Giving Dashboard permission for '.$role);
        $review=$clients[$role]($reviewPath);
        $expect($review['status']===$report['status'],'Unmatched review requires Giving Dashboard access.');
        if ($role!=='reviewer') {
            $expect(!str_contains($report['body'],'review=unmatched') && !str_contains($clients[$role]($path)['body'],'review=unmatched')
                && str_contains($review['body'],'No completed Subsplash sync') && str_contains(strtolower($review['headers']),'cache-control: no-store'),
                'The private review is available by direct URL only, including before the first sync.');
            $expect($clients[$role]($reviewPath,['action'=>'save_giving_goals'])['status']===405,'Review is read-only.');
        }
        $matchedReport=$clients[$role]($dashboard.'&scope=audience');
        $expect($matchedReport['status']===$report['status'],'Both giving scopes require the same permission.');
        $giftsPath=$dashboard.'&api=trend_gifts&range=custom&start=2024-02-01&end=2024-02-29&trend_basis=net';
        $dailyGifts=$clients[$role]($giftsPath.'&bin=2024-02-29');
        $expect($dailyGifts['status']===$report['status'],'Gift details require dashboard access for '.$role);
        if ($role!=='reviewer') {
            $expect((bool)preg_match('/<a class="analytics-card giving-segment" href="([^"]+)" target="_blank" rel="noopener"/',$report['body'],$donations),
                'The Gifts card opens a separate donor list.');
            $connections=$clients[$role](html_entity_decode($donations[1],ENT_QUOTES));
            $expect($connections['status']===200 && str_contains($connections['body'],'All donors · ')
                && str_contains($connections['body'],'Save as Segment'),'Dashboard filters open an editable Connections segment.');
            $dated=$clients[$role]($dashboard.'&range=custom&start=2024-02-01&end=2024-02-29');
            $expect((bool)preg_match('/id="giving-recurring"[^>]*>.*?<a class="giving-segment" href="([^"]+)"/s',$dated['body'],$recurring),
                'The recurring payment list is available independently of current schedule data.');
            $connections=$clients[$role](html_entity_decode($recurring[1],ENT_QUOTES));
            $expect($connections['status']===200 && str_contains($connections['body'],'Recurring donors · 2024-02-01 – 2024-02-29')
                && str_contains($connections['body'],'Save as Segment'),'Recurring donors open with the selected payment dates in Connections.');
            $expect(str_contains(strtolower($dailyGifts['headers']),'cache-control: no-store')
                && isset(json_decode($dailyGifts['body'],true,flags:JSON_THROW_ON_ERROR)['gifts']),'Gift details are uncached JSON.');
            $expect($clients[$role]($giftsPath.'&bin=2024-03-01')['status']===400
                && $clients[$role]($giftsPath.'&bin=2024-02-29&scope=bad')['status']===400,'Invalid gift detail filters fail closed.');
        }
        $mail=$clients[$role]($dashboard.'&cohort=thank_you&thank_you_size=10');
        $expect($mail['status']===$report['status'],'Thank-you list permission for '.$role);
        if ($role!=='reviewer') $expect(str_contains($mail['body'],'id="giving-email-reader"')
            && str_contains($mail['body'],'name="thank_you_size"')
            && str_contains($mail['body'],'Received Thank You Email(s)')
            && str_contains($mail['body'],'Needing Thank-You')
            && str_contains(urldecode($mail['body']),'giving:unthanked')
            && str_contains(urldecode($mail['body']),'giving:thank_you'),'Thank-you list has pagination, matching connections and a reader.');
        $letter=$clients[$role]($dashboard.'&api=thank_you_email&id=invalid');
        $expect($letter['status']===($role==='reviewer'?403:400),'Check reader permissions before validating the message for '.$role);
        $givingChat=$clients[$role]('audience.php?view=assistant&mode=analytics&dataset=giving&start=2024-01-01&end=2024-01-31&compare=year&scope=subsplash&prompt=How+did+net+giving+change%3F');
        $expect($givingChat['status']===$report['status'],'Giving analysis requires dashboard permission for '.$role);
        if ($role!=='reviewer') $expect(str_contains($givingChat['body'],'>How did net giving change?</textarea>')
            && substr_count($givingChat['body'],'data-ai-starter')===3
            && str_contains($givingChat['body'],'"scope":"subsplash"') && str_contains($givingChat['body'],'"compare":"year"')
            && str_contains($givingChat['body'],'section=giving&amp;range=custom'),'Giving chat preserves the prompt and selected filters.');
        if ($role!=='reviewer') $expect(str_contains($report['body'],'value="audience" aria-checked="false"')
            && str_contains($matchedReport['body'],'value="subsplash" aria-checked="true"')
            && str_contains($report['body'],'Hide Non-Attributable Gifts')
            && str_contains($report['body'],'giving-scope-note'),'Unmatched gifts are included by default and can be hidden.');
        if ($role!=='reviewer') $expect(str_contains($report['body'],'Giving Dashboard') && substr_count($report['body'],'Donor Statistics and Appreciation')===1
            && !str_contains($report['body'],'Donor Activity &amp; Communication')
            && strpos($report['body'],'id="giving-filters"')<strpos($report['body'],'id="giving-goals"')
            && strpos($report['body'],'id="giving-goals"')<strpos($report['body'],'class="giving-results"')
            && strpos($report['body'],'class="giving-charts"')<strpos($report['body'],'id="giving-donors"')
            && str_contains($report['body'],'id="giving-donor-list" hidden')
            && str_contains($report['body'],'id="giving-schedule-list" hidden')
            && !preg_match('/(?:Warning|Deprecated|Fatal error):/',$report['body'])
            && !str_contains($report['body'],'API Activity'),'Giving dashboard renders without admin operations.');
        $search=$clients[$role]('audience.php?api=workspace_search&q=Giving');
        $expect(str_contains($search['body'],'Giving Dashboard')===($role!=='reviewer'),'Dashboard search permission for '.$role);
        $export=$clients[$role]($path.'&download=skipped');
        $expect($export['status']===($role==='admin'?200:403),'Skipped CSV access for '.$role);
    }
    $goalsPage=$clients['editor']($dashboard.'&range=30');
    preg_match('/name="action" value="save_giving_goals".*?name="version" value="(\d+)"/s',$goalsPage['body'],$version);
    $goals=['action'=>'save_giving_goals','version'=>$version[1]??'','monthly'=>'1000.05','annual'=>'12000','csrf_token'=>$csrf($goalsPage)];
    $expect($clients['reviewer']($dashboard,$goals)['status']===403,'Reviewers cannot edit giving goals.');
    $expect($clients['editor']($dashboard,['csrf_token'=>'bad']+$goals)['status']===400,'Giving goals require CSRF.');
    $expect($clients['editor']($dashboard,['monthly'=>'-5']+$goals)['status']===400,'Goal amounts must be positive.');
    $saved=$clients['editor']($dashboard.'&range=30&scope=audience',$goals);
    $expect($saved['status']===303 && str_contains($saved['headers'],'range=30') && str_contains($saved['headers'],'scope=audience')
        && !str_contains($saved['headers'],'#giving-goals'),'Saving returns to the top with the selected dates and scope.');
    $expect($clients['editor']($dashboard,$goals)['status']===400,'A stale goal form cannot overwrite newer settings.');
    $shared=$admin($dashboard);
    $expect(str_contains($shared['body'],'$1,000.05') && str_contains($shared['body'],'$12,000.00')
        && substr_count($shared['body'],'Projected at current pace')===2,'Goals appear on the same audience for another manager.');
    preg_match('/name="action" value="save_giving_goals".*?name="version" value="(\d+)"/s',$shared['body'],$version);
    $expect($admin($dashboard,['version'=>$version[1]??'','monthly'=>'','annual'=>'','csrf_token'=>$csrf($shared)]+$goals)['status']===303
        && !str_contains($admin($dashboard)['body'],'Projected at current pace'),'Blank goals clear both shared targets.');
    $expect($clients['editor']($dashboard.'&scope=invalid')['status']===400,'Unknown giving scopes are rejected.');
    $expanded=$clients['editor']($dashboard.'&cohort=first&schedule_page=1');
    $expect(str_contains($expanded['body'],'id="giving-donor-list">')
        && str_contains($expanded['body'],'id="giving-schedule-list">'),'Linked lists open with their summary cards.');
    $expect(str_contains($page['body'],'API Activity'),'Admin monitor is present.');
    $editor=$clients['editor']; $overview=$editor($path);
    $expect($overview['status']===200 && str_contains($overview['body'],'Donations in the Last 90 Days')
        && str_contains($overview['body'],'How Donations Are Counted') && str_contains($overview['body'],'How Donors Are Matched'),
        'Editors can see the chart and both explanations.');
    $expect($clients['reviewer']($path)['status']===403,'Reviewers cannot access the donation chart.');
    foreach(['editor','reviewer'] as $role){
        $p=$clients[$role]('audience.php');
        $expect(str_contains($p['body'],'>Subsplash Sync</a>')===($role==='editor'),'Sidebar matches chart access.');
        $search=$clients[$role]('audience.php?api=workspace_search&q=Subsplash');
        $expect(str_contains($search['body'],'Subsplash Sync')===($role==='editor'),'Search matches chart access.');
        foreach(['subsplash_save','subsplash_sync','subsplash_test'] as $action) {
            $body=['csrf_token'=>$csrf($p),'action'=>$action];
            $expect($clients[$role]($path,$body)['status']===403,'Only administrators may submit '.$action.'.');
            $expect($clients[$role]('audience.php?view=contacts',$body)['status']===403,'Changing views cannot bypass authorization.');
        }
    }
    $secret=bin2hex(random_bytes(32));$state=$db->query('SELECT version FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();
    $post=['action'=>'subsplash_save','csrf_token'=>$csrf($page),'version'=>$state['version'],'org_key'=>'TEST0001','client_id'=>'00000000-0000-4000-8000-000000000099','client_secret'=>$secret,'interval_minutes'=>60];
    $expect($admin($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400,'CSRF required.');
    $expect($admin($path,$post)['status']===303,'Credentials can be configured entirely through the UI.');
    $saved=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();
    $expect(!str_contains($saved['credential_ciphertext'],$secret),'Database stores ciphertext.');
    $page=$admin($path);$expect(!str_contains($page['body'],$secret),'Saved secret never returns in HTML.');
    $expect(str_contains($page['body'],'Connection not tested') && str_contains($page['body'],'Schedule off'),'Untested credentials and disabled scheduling have separate labels.');
    $expect((bool)preg_match('/type="password" name="client_secret"[^>]*autocomplete="new-password"/',$page['body']),'Secret uses a password control.');
    $secretInput=static function(array $response):DOMElement{$document=new DOMDocument();@$document->loadHTML('<?xml encoding="UTF-8">'.$response['body']);$input=$document->getElementById('subsplash-secret');if(!$input instanceof DOMElement)throw new RuntimeException('Missing secret field.');return $input;};
    $field=$secretInput($page);
    $expect($field->getAttribute('placeholder')===str_repeat('●',mb_strlen($secret,'UTF-8')),'Saved secret shows one solid circle per character.');
    $expect(!$field->hasAttribute('value'),'Saved secret mask is display-only and never submitted as a replacement.');
    $post['version']=$saved['version'];$post['client_secret']='';$expect($admin($path,$post)['status']===303,'Blank secret retains current credentials.');
    $new=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();$expect($new['credential_ciphertext']===$saved['credential_ciphertext'],'Blank secret does not replace encryption payload.');
    $expect($secretInput($admin($path))->getAttribute('placeholder')===$field->getAttribute('placeholder'),'Saving unchanged settings retains the saved-secret indicator.');
    $expect($admin($path,$post)['status']===400,'Stale settings updates are rejected.');
    $replacement=bin2hex(random_bytes(20)).'é';$post['version']=$new['version'];$post['client_secret']=$replacement;
    $expect($admin($path,$post)['status']===303,'The masked field accepts a replacement secret.');
    $new=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();$page=$admin($path);
    $expect($new['credential_ciphertext']!==$saved['credential_ciphertext'] && !str_contains($page['body'],$replacement),'Replacement is encrypted and never returned in HTML.');
    $expect($secretInput($page)->getAttribute('placeholder')===str_repeat('●',mb_strlen($replacement,'UTF-8')),'Replacing the secret updates the circle count by characters, not bytes.');
    $post['version']=$new['version'];$post['client_secret']=$secret;$post['org_key']='bad';$error=$admin($path,$post);$expect($error['status']===400 && !str_contains($error['body'],$secret),'Submitted secrets are not reflected on validation errors.');
    $expect($admin($path,['action'=>'subsplash_test','csrf_token'=>$csrf($page)])['status']===303,'UI can queue a read-only connection test.');
    $expect($db->query('SELECT phase FROM marketing_subsplash_state WHERE audience_id=1')->fetch_assoc()['phase']==='test','Connection test reaches the worker queue.');
    $expect(str_contains($admin($path)['body'],'Testing connection'),'A queued connection test is visibly in progress.');
    $expect($admin($path,['action'=>'subsplash_sync','csrf_token'=>$csrf($page)])['status']===400,'Disabled sync cannot be forced through Sync Now.');
    $transport=static function(string $url,?string $body):array{
        if($body!==null)return ['status'=>200,'body'=>'{"access_token":"fixture-access","expires_in":3600}'];
        $kind=str_contains($url,'/people/')?'profiles':'donations';
        return ['status'=>200,'body'=>json_encode(['_embedded'=>[$kind=>[]],'total'=>0,'count'=>0])];
    };
    processSubsplashSync($db,$transport);
    $expect(str_contains($admin($path)['body'],'Testing connection'),'Giving access alone does not prematurely report a successful test.');
    processSubsplashSync($db,$transport);$page=$admin($path);
    $expect(str_contains($page['body'],'Connection verified') && str_contains($page['body'],'Giving and People read access confirmed.'),'Success explicitly confirms both permissions before any sync.');
    $state=$db->query('SELECT * FROM marketing_subsplash_state WHERE audience_id=1')->fetch_assoc();$verifiedAt=$state['last_test_at'];
    $expect($verifiedAt!==null && $state['last_success_at']===null && $state['next_run_at']===null && str_contains($page['body'],'Schedule off'),'A verified connection does not enable or run a sync.');
    $saved=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();
    $post=array_replace($post,['version'=>$saved['version'],'org_key'=>'TEST0001','client_secret'=>'','interval_minutes'=>30]);
    $expect($admin($path,$post)['status']===303,'Scheduling settings can be edited after testing.');
    $state=$db->query('SELECT * FROM marketing_subsplash_state WHERE audience_id=1')->fetch_assoc();
    $expect($state['last_test_at']===$verifiedAt && str_contains($admin($path)['body'],'Connection verified'),'Schedule edits preserve verification of unchanged credentials.');
    $expect($admin($path,['action'=>'subsplash_test','csrf_token'=>$csrf($page)])['status']===303,'A verified connection can be tested again.');
    $page=$admin($path);$expect(str_contains($page['body'],'Testing connection') && !str_contains($page['body'],'Connection verified</strong>'),'A new test replaces the previous success indicator while pending.');
    processSubsplashSync($db,static fn()=>['status'=>403,'body'=>'private failure']);$page=$admin($path);
    $expect(str_contains($page['body'],'Connection test failed') && !str_contains($page['body'],'Connection verified</strong>') && !str_contains($page['body'],'private failure'),'A failed re-test cannot display stale success or raw API response data.');
    $db->query('UPDATE marketing_subsplash_settings SET enabled=1 WHERE audience_id=1');
    $db->execute_query("UPDATE marketing_subsplash_state SET phase='idle',last_test_at=?,last_error='The donation download will retry.' WHERE audience_id=1",[$verifiedAt]);
    $page=$admin($path);$expect(str_contains($page['body'],'Connection verified') && str_contains($page['body'],'Retry scheduled'),'A download failure is distinguished from both connection verification and a sync that has never been attempted.');
    $statusPath=$path.'&status=1';
    foreach(['editor','reviewer'] as $role)$expect($clients[$role]($statusPath)['status']===403,'Live progress remains administrator-only.');
    $response=$admin($statusPath);$live=json_decode($response['body'],true,32,JSON_THROW_ON_ERROR);
    $expect($response['status']===200 && str_contains(strtolower($response['headers']),'application/json') && str_contains(strtolower($response['headers']),'cache-control: no-store'),'Live progress is JSON and cannot be cached.');
    $expect(!str_contains($response['body'],$replacement) && !str_contains($response['body'],'credential_ciphertext') && !str_contains($response['body'],'client_id') && !str_contains($response['body'],'backup_json'),'Live status exposes neither credentials nor backup metadata.');
    $expect(!$live['progress']['active'] && !$live['progress']['downloading'],'A retry wait does not animate as an active download.');
    $chart=$live['progress']['donations'];
    $expect($chart['bins']===array_fill(0,90,0) && count($chart['days'])===90 && $chart['total_label']==='0 donations totaling $0.00' && is_int($chart['until']),
        'Live status includes 90 empty calendar days before the first sync.');
    $cachedPath=$statusPath.'&chart='.rawurlencode($chart['revision']);
    $cached=json_decode($admin($cachedPath)['body'],true,32,JSON_THROW_ON_ERROR)['progress']['donations'];
    $expect($cached===null || $cached['revision']!==$chart['revision'],'A poll can reuse the chart until the minute or last successful sync changes.');
    $issuesVisible=static function(array $response):bool{$document=new DOMDocument();@$document->loadHTML($response['body']);$xpath=new DOMXPath($document);return $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," subsplash-issues ") and not(@hidden)]')->length>0;};
    $run=bin2hex(random_bytes(16));$profileId='00000000-0000-4000-8000-000000000101';$giftId='00000000-0000-4000-8000-000000000102';
    $db->execute_query('INSERT INTO marketing_subsplash_profiles (audience_id,remote_id,run_key) VALUES (1,?,?)',[$profileId,$run]);
    $db->execute_query("INSERT INTO marketing_subsplash_gifts (audience_id,run_key,remote_id,profile_id,donated_at,amount,source_status) VALUES (1,?,?,?,UTC_TIMESTAMP(),10.00,'paid')",[$run,$giftId,$profileId]);
    foreach(['donations','hidden','profiles','publish'] as $phase){
        $db->execute_query("UPDATE marketing_subsplash_state SET phase=?,run_key=?,last_error='',last_success_at=UTC_TIMESTAMP() WHERE audience_id=1",[$phase,$run]);
        $page=$admin($path);
        $expect(!$issuesVisible($page) && !str_contains($page['body'],$giftId),'Pending donor matches are not reported as failures during '.$phase.'.');
        $live=json_decode($admin($statusPath)['body'],true,32,JSON_THROW_ON_ERROR);
        $expect(array_sum($live['progress']['donations']['bins'])===0,'A staged donation never appears before publication.');
        $expect($live['progress']['active'] && $live['issues']===[],'Live progress reports the active phase without premature donor failures.');
        if($phase==='profiles')$expect($live['progress']['done']===0 && $live['progress']['total']===1,'Profile progress counts only downloaded or resolved profiles in this run.');
        if($phase==='publish')$expect(!$live['progress']['downloading'] && $live['progress']['total']===null,'Final validation does not pretend to have a download percentage.');
    }
    $db->execute_query("UPDATE marketing_subsplash_profiles SET reason='The donor has no valid email address.' WHERE audience_id=1 AND remote_id=?",[$profileId]);
    $expect(!$issuesVisible($admin($path)),'Even confirmed source problems wait until publishing completes.');
    $db->query("UPDATE marketing_subsplash_state SET phase='profiles' WHERE audience_id=1");
    $live=json_decode($admin($statusPath)['body'],true,32,JSON_THROW_ON_ERROR);
    $expect($live['progress']['done']===1 && $live['progress']['total']===1,'An unavailable profile is processed work, so it does not stall the progress bar.');
    $db->query("UPDATE marketing_subsplash_state SET phase='idle' WHERE audience_id=1");
    $page=$admin($path);
    $expect($issuesVisible($page) && str_contains($page['body'],$giftId) && str_contains($page['body'],'The donor has no valid email address.'),'Completed syncs show confirmed donor issues.');
    $expect(str_contains($page['body'],'from the last completed sync.'),'Issue records are labelled as results from a completed sync.');
    $expect(str_contains($page['body'],'No action is required in MessageMonkey.') && !str_contains($page['body'],'Needing Attention'),'Skipped donations are informational, not a required action queue.');
    $live=json_decode($admin($statusPath)['body'],true,32,JSON_THROW_ON_ERROR);
    $reviewStore=new AudienceStore($db,1,0,'Subsplash HTTP fixture');
    $reviewId=$reviewStore->savePerson(['first_name'=>'Review <Sample>','email'=>"review-$suffix@example.invalid",'email_status'=>'non-subscribed']);
    $db->execute_query('UPDATE marketing_subsplash_state SET stats_json=? WHERE audience_id=1',
        [json_encode(['added'=>37,'profiles'=>43,'funds'=>false,'schedules'=>false,'contact_review'=>[$reviewId=>'email']],JSON_THROW_ON_ERROR)]);
    $reviewHtml=$admin($path)['body'];
    $reviewLive=json_decode($admin($statusPath)['body'],true,32,JSON_THROW_ON_ERROR)['monitor'];
    foreach ([$reviewHtml,$reviewLive] as $html) {
        $expect(str_contains($html,'Review Connection Details (1)') && str_contains($html,'Review &lt;Sample&gt;')
            && str_contains($html,'view=contact&amp;id='.$reviewId) && !str_contains($html,"review-$suffix@example.invalid"),
            'Admins can open flagged profiles from both the last sync and its live refresh without exposing email addresses.');
    }
    $overview=$editor($path);
    $expect(str_contains($overview['body'],'API Activity') && str_contains($overview['body'],'Last Completed Sync')
        && str_contains($overview['body'],'New Donations</dt><dd>37</dd>')
        && str_contains($overview['body'],'Profiles Refreshed</dt><dd>43</dd>'),'Editors can read aggregate request and sync results.');
    foreach(['Review Connection Details','Review &lt;Sample&gt;','data-subsplash-status-url','Connect Subsplash Giving','Connection &amp; Sync Status','client_secret','TEST0001',
        'subsplash_save','subsplash_test','subsplash_sync','subsplash-issues','Check Subsplash read permissions','The donor has no valid email address.','Export CSV',$giftId] as $private) {
        $expect(!str_contains($overview['body'],$private),'The editor response omits sync details and controls.');
    }
    preg_match('/data-subsplash-initial="([^"]+)"/',$overview['body'],$match);
    $initial=json_decode(html_entity_decode($match[1]),true,32,JSON_THROW_ON_ERROR);
    $expect(array_keys($initial)===['donations'] && array_keys($initial['donations'])===['days','bins','cents','until','total_label'],
        'The Editor chart payload contains only published donation data.');
    $expect(!$live['progress']['active'] && count($live['issues'])===1,'Completion stops the active indicator and makes final skipped details available.');
    $csv=$admin($path.'&download=skipped&issue_search=valid');
    $expect(str_contains($csv['body'],$giftId) && str_contains($csv['headers'],'text/csv'),'Skipped CSV exports matching rows.');
    $expect(!str_contains($admin($path.'&issue_search=no-match-here')['body'],$giftId),'Skipped search is applied server-side.');
    $db->execute_query('UPDATE marketing_subsplash_profiles SET reason=? WHERE audience_id=1 AND remote_id=?',
        ['The donor deleted their Subsplash account.',$profileId]);
    $legacyCsv=$admin($path.'&download=skipped&issue_search=Unavailable');
    $expect(str_contains($legacyCsv['body'],$giftId) && str_contains($legacyCsv['body'],'Subsplash Profile Unavailable')
        && !str_contains($legacyCsv['body'],'deleted their'), 'Search and exports relabel snapshots made before the upgrade.');
    $db->query("UPDATE marketing_subsplash_state SET last_error='The donation download will retry.' WHERE audience_id=1");
    $expect(!$issuesVisible($admin($path)),'Failed downloads do not present unfinished donor matching as final results.');
    $profileKey=(int)$db->execute_query('SELECT id FROM marketing_subsplash_profiles WHERE audience_id=1 AND remote_id=?',[$profileId])->fetch_row()[0];
    $db->execute_query('UPDATE marketing_subsplash_state SET managed=1,stats_json=? WHERE audience_id=1',
        [json_encode(['checkpoint'=>['run'=>$run],'unmatched_profiles'=>[$profileKey=>'gdpr']],JSON_THROW_ON_ERROR)]);
    foreach (['editor','admin'] as $role) {
        $list=$clients[$role]($reviewPath);
        $detail=$clients[$role]($reviewPath.'&profile='.$profileKey);
        $expect($list['status']===200 && str_contains($list['body'],'Subsplash Profile Unavailable')
            && $detail['status']===200 && str_contains($detail['body'],'Subsplash did not provide enough consistent information to identify this donor.')
            && str_contains($detail['body'],'$10.00') && !preg_match('/(?:Warning|Deprecated|Fatal error):/',$list['body'].$detail['body']),
            'A failed download keeps the last completed donor review and gift details.');
        $expect(str_contains($list['body'],$profileId)===($role==='admin') && str_contains($detail['body'],$giftId)===($role==='admin')
            && !str_contains($list['body'].$detail['body'],$replacement),'Provider identifiers stay with authorized administrators.');
    }
    $sync=['action'=>'subsplash_sync','csrf_token'=>$csrf($admin($path))];
    $beforeVersion=(int)$db->query('SELECT version FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_column();
    $invalid=$admin($statusPath,['action'=>'subsplash_sync','csrf_token'=>'wrong']);
    $expect($invalid['status']===400 && isset(json_decode($invalid['body'],true)['error']), 'Live sync validates CSRF and returns a readable error.');
    $expect($editor($statusPath,$sync)['status']===403,'Live sync keeps the settings permission check.');
    $response=$admin($statusPath,$sync);
    $queued=json_decode($response['body'],true,32,JSON_THROW_ON_ERROR);
    $expect($response['status']===200 && $queued['queued_version']===$beforeVersion+1
        && $queued['progress']['phase']==='queued' && $queued['progress']['poll_ms']<=1000
        && $queued['progress']['active'] && !$queued['progress']['downloading']
        && !str_contains($response['body'],$replacement),'Live sync returns the first status immediately without a redirect or credentials.');
    $expect(str_contains($admin($path)['body'],'Sync queued'),'The queue remains visible between the request and the first worker tick.');
    $db->query("UPDATE marketing_subsplash_state SET phase='idle',next_run_at=UTC_TIMESTAMP()+INTERVAL 15 MINUTE WHERE audience_id=1");
    $idle=json_decode($admin($statusPath)['body'],true,32,JSON_THROW_ON_ERROR)['progress'];
    $expect(!$idle['active'] && $idle['phase']==='idle' && $idle['poll_ms']===30000,'A future schedule returns to the slower idle poll.');
    $expect($admin($path,$sync)['status']===303,'Sync Now still works as a normal form without JavaScript.');
    echo "$checks Subsplash HTTP authorization, settings, CSRF and credential checks passed.\n";
}finally{
    if (isset($reviewId)) $reviewStore->mutatePerson($reviewId,(int)$reviewStore->person($reviewId)['version'],'delete');
    $db->query('DELETE FROM marketing_subsplash_gifts WHERE audience_id=1');$db->query('DELETE FROM marketing_subsplash_profiles WHERE audience_id=1');
    $db->query('DELETE FROM marketing_subsplash_settings WHERE audience_id=1');$db->query('DELETE FROM marketing_subsplash_state WHERE audience_id=1');
    foreach($cookies as $cookie)@unlink($cookie);
    foreach($users as $id)$db->execute_query('DELETE FROM users WHERE id=?',[$id]);
}

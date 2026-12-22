<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Connection notes HTTP tests require a disposable server.\n");
ob_start();
$source=getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src';
require_once $source.'/bootstrap.php';
require_once $source.'/audience_store.php';
require_once __DIR__.'/integration_auth_helpers.php';
$base=getenv('DNR_TEST_BASE_URL')?:'http://127.0.0.1';
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true))throw new RuntimeException('Loopback server required.');
$db=applicationDatabaseConnection();$users=$sessions=$people=[];$checks=0;
$expect=static function(bool $condition,string $message)use(&$checks):void{if(!$condition)throw new RuntimeException($message);$checks++;};
$request=static function(array $query,string $cookie='')use($base):array{
    $curl=curl_init($base.'/audience.php?'.http_build_query(['view'=>'notes']+$query));
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIE=>$cookie,CURLOPT_TIMEOUT=>20]);
    $raw=curl_exec($curl);if(!is_string($raw))throw new RuntimeException(curl_error($curl));
    $size=curl_getinfo($curl,CURLINFO_HEADER_SIZE);
    return ['status'=>curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'headers'=>substr($raw,0,$size),'body'=>substr($raw,$size)];
};
$xpath=static function(array $response):DOMXPath{$doc=new DOMDocument();@$doc->loadHTML($response['body']);return new DOMXPath($doc);};
$ids=static function(array $response)use($xpath):array{return array_map(static fn(DOMElement $node):int=>(int)$node->getAttribute('data-note-id'),iterator_to_array($xpath($response)->query('//article[@data-note-id]')));};
try{
    $suffix=bin2hex(random_bytes(6));$prefix='Notes browser '.$suffix;
    foreach(['admin','editor','reviewer']as$role){
        $name='notes-browser-'.$role.'-'.$suffix;
        $db->execute_query('INSERT INTO users(username,password,role) VALUES (?,?,?)',[$name,password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT),$role]);
        $users[$role]=(int)$db->insert_id;
        session_id('notes-browser-'.bin2hex(random_bytes(16)));startSecureSession();
        $_SESSION=['user_id'=>$users[$role],'username'=>$name,'role'=>$role,'authenticated_role'=>$role,'auth_complete'=>true,'_csrf_token'=>bin2hex(random_bytes(32))];
        completeIntegrationTestMfaSession();$sessions[$role]=['id'=>session_id(),'cookie'=>session_name().'='.session_id()];session_write_close();
    }
    $store=new AudienceStore($db,1,$users['admin'],'Notes author '.$suffix);
    $connectionName='Browser '.$suffix.' Connection';$email='notes-'.$suffix.'@example.test';
    $person=$people[]=$store->savePerson(['email'=>$email,'first_name'=>'Browser '.$suffix,'last_name'=>'Connection','email_status'=>'non-subscribed']);
    $archived=$people[]=$store->savePerson(['email'=>'archived-'.$email,'email_status'=>'non-subscribed']);
    $deleted=$people[]=$store->savePerson(['email'=>'deleted-'.$email,'email_status'=>'non-subscribed']);
    $store->write('UPDATE marketing_contacts SET is_archived=1 WHERE id=?',[$archived]);
    $store->write('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP(6) WHERE id=?',[$deleted]);
    $store->write("INSERT INTO marketing_audiences(name,settings_json) VALUES (?,JSON_OBJECT())",['Other '.$suffix]);
    $otherAudience=(int)$db->insert_id;
    $store->write("INSERT INTO marketing_contacts(audience_id,email,notes,custom_json) VALUES (?,?,'',JSON_OBJECT())",[$otherAudience,'other-'.$email]);
    $other=$people[]=(int)$db->insert_id;
    $expected=[];$specialId=0;
    for($number=1;$number<=26;$number++){
        // Insert out of date order, with tied timestamps, so ID-only sorting fails.
        $created=sprintf('2026-12-%02d 12:30:00',intdiv(26-$number,2)+1);
        $body=$prefix.' Note '.$number;
        if($number===7)$body.="\nPriority review 100%_complete <script>alert(\"x\")</script>";
        if($number===8)$body.=' Priority review 100XXcomplete';
        $store->write('INSERT INTO marketing_notes(contact_id,actor_user_id,actor_label,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[$person,$users['admin'],$store->actorLabel,$body,$created,'2026-12-30 12:30:00']);
        $noteId=(int)$db->insert_id;$expected[]=['id'=>$noteId,'created'=>$created];if($number===7)$specialId=$noteId;
    }
    foreach([$archived,$deleted,$other]as$connection){
        $store->write("INSERT INTO marketing_notes(contact_id,actor_label,body,created_at) VALUES (?,'Archived author',?,'2026-01-01 12:00:00')",[$connection,$prefix.' hidden or archived']);
        if($connection===$archived)$expected[]=['id'=>(int)$db->insert_id,'created'=>'2026-01-01 12:00:00'];
    }
    usort($expected,static fn(array $a,array $b):int=>[$b['created'],$b['id']]<=>[$a['created'],$a['id']]);
    $newest=array_column($expected,'id');$oldest=array_reverse($newest);
    $admin=static fn(array $query=[],string $cookies=''):array=>$request($query,$sessions['admin']['cookie'].($cookies!==''?'; '.$cookies:''));
    $filter=['note_search'=>$prefix,'per_page'=>10];
    $expect($request([])['status']===302,'Notes require login');
    $first=$admin($filter);$dom=$xpath($first);
    $expect($first['status']===200&&!preg_match('/(?:Warning|Fatal error):/',strip_tags($first['body'])),'Notes page renders without PHP errors');
    $expect($ids($first)===array_slice($newest,0,10),'Newest-first ordering uses creation date and a stable ID tiebreaker: '.json_encode(['expected'=>array_slice($newest,0,10),'actual'=>$ids($first)],JSON_THROW_ON_ERROR));
    $expect($dom->query('//a[@aria-current="page" and contains(@href,"view=notes")]')->length===1,'Audience submenu selects Notes');
    $expect(str_contains($first['body'],'1–10 of 27'),'Count includes archived connections and excludes deleted connections and other audiences');
    $expect($ids($admin($filter+['page'=>2]))===array_slice($newest,10,10),'Second page contains the next distinct notes');
    $last=$admin($filter+['page'=>999]);
    $expect($ids($last)===array_slice($newest,20),'Out-of-range pages clamp to the last page');
    $expect($xpath($first)->query('//button[@aria-label="Previous Page" and @disabled]')->length===1&&$xpath($last)->query('//button[@aria-label="Next Page" and @disabled]')->length===1,'First and last page boundaries are disabled');
    $expect($ids($admin($filter+['note_order'=>'oldest']))===array_slice($oldest,0,10),'Oldest-first reverses date and ID ordering');
    $expect($ids($admin($filter+['note_order'=>['invalid'],'page'=>-1]))===array_slice($newest,0,10),'Malformed sort and page use safe defaults');
    $special=$admin(['note_search'=>'100%_complete','per_page'=>100]);$specialDom=$xpath($special);
    $expect($ids($special)===[$specialId],'Search treats percent and underscore as literal characters');
    $expect(str_contains($special['body'],'&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;')&&!str_contains($special['body'],'<script>alert('),'Note content is escaped');
    $expect(str_contains($specialDom->query('//article//p[contains(@class,"preserve-lines")]')->item(0)->textContent,"\nPriority review"),'Note line breaks are retained');
    $profile=$specialDom->query('//article//a')->item(0)->getAttribute('href');
    $expect($profile==='audience.php?view=contact&id='.$person.'&tab=notes','Connection link opens the profile at the top with the Notes tab selected');
    foreach([[$connectionName,26],[$email,27],['Notes author '.$suffix,26]]as[$search,$matches]){
        $expect(count($ids($admin(['note_search'=>$search,'per_page'=>100])))===$matches,'Search finds connection names, emails, and authors: '.$search);
    }
    $empty=$admin(['note_search'=>'missing-'.$suffix]);
    $expect($ids($empty)===[]&&str_contains($empty['body'],'No connection notes match your search.')&&str_contains($empty['body'],'0 of 0'),'Empty search results render with shared pagination');
    foreach([['note_search'=>['invalid']],['note_search'=>str_repeat('x',201)]]as$invalid){
        $response=$admin($invalid);
        $expect($response['status']===200&&$xpath($response)->query('//*[@data-operation-error and @role="alert"]')->length===1,'Invalid search input shows a validation message');
    }
    $filtered=$admin($filter+['note_order'=>'oldest','page'=>2]);$filteredDom=$xpath($filtered);
    foreach($filteredDom->query('//nav[contains(@class,"mm-pagination")]//a')as$link){
        parse_str((string)parse_url($link->getAttribute('href'),PHP_URL_QUERY),$query);
        $expect($query['note_search']===$prefix&&$query['note_order']==='oldest'&&(int)$query['per_page']===10,'Pagination links retain search and sorting');
    }
    $expect($filteredDom->query('//form[.//select[@name="per_page"]]//input[@name="page" and @value="1"]')->length===1,'Changing page size resets to page one');
    $sizes=$filteredDom->query('//select[@name="per_page"]/option');
    $expect(array_map(static fn(DOMElement $option):string=>$option->getAttribute('value'),iterator_to_array($sizes))===['10','25','50','100','200'],'Shared page sizes are available');
    foreach([25,50,100,200,999]as$size)$expect(count($ids($admin(['note_search'=>$prefix,'per_page'=>$size])))===min(27,$size===999?25:$size),'Valid sizes are respected and invalid size defaults to 25');
    $preference=$admin(['note_search'=>$prefix,'per_page'=>10,'page_size_change'=>'per_page']);
    preg_match('/Set-Cookie: (dnr_rows_per_page_[^=]+=[^;]+)/i',$preference['headers'],$cookieMatch);
    $expect(isset($cookieMatch[1])&&count($ids($admin(['note_search'=>$prefix],$cookieMatch[1])))===10,'Notes page size is remembered');
    foreach(['editor','reviewer']as$role){
        $response=$request(['note_search'=>$prefix],$sessions[$role]['cookie'].'; '.$cookieMatch[1]);
        $expect($response['status']===200&&count($ids($response))===25,'Existing read access is preserved and page-size preferences are user-specific: '.$role);
        $expect($xpath($response)->query('//section[@aria-label="Connection Notes"]//form[@method="post"]')->length===0,'Notes browser is read-only');
    }
    echo "Connection notes HTTP: $checks checks passed.\n";
}finally{
    foreach($people as$person)$db->execute_query('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP(6) WHERE id=?',[$person]);
    foreach($sessions as$session){session_id($session['id']);startSecureSession();$_SESSION=[];session_destroy();}
    foreach($users as$user)$db->execute_query('DELETE FROM users WHERE id=?',[$user]);
}
ob_end_flush();

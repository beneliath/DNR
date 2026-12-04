<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Subsplash HTTP tests require a disposable database.\n");
require_once (getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src').'/bootstrap.php';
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
    $expect(!preg_match('/(?:Warning|Deprecated|Fatal error):/',$page['body']),'No PHP rendering warnings.');
    $expect(str_contains(strtolower($page['headers']),'cache-control: no-store'),'Settings are not cached.');
    foreach(['editor','reviewer'] as $role){$expect($clients[$role]($path)['status']===403,'Settings are administrator-only.');$p=$clients[$role]('audience.php');$expect(!str_contains($p['body'],'>Subsplash Sync</a>'),'Restricted navigation is hidden.');$expect($clients[$role]('audience.php?view=contacts',['csrf_token'=>$csrf($p),'action'=>'subsplash_save'])['status']===403,'An action on another view cannot bypass authorization.');}
    $secret=bin2hex(random_bytes(32));$state=$db->query('SELECT version FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();
    $post=['action'=>'subsplash_save','csrf_token'=>$csrf($page),'version'=>$state['version'],'org_key'=>'TEST0001','client_id'=>'00000000-0000-4000-8000-000000000099','client_secret'=>$secret,'interval_minutes'=>60];
    $expect($admin($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400,'CSRF required.');
    $expect($admin($path,$post)['status']===303,'Credentials can be configured entirely through the UI.');
    $saved=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();
    $expect(!str_contains($saved['credential_ciphertext'],$secret),'Database stores ciphertext.');
    $page=$admin($path);$expect(!str_contains($page['body'],$secret),'Saved secret never returns in HTML.');
    $expect((bool)preg_match('/type="password" name="client_secret"[^>]*autocomplete="new-password"/',$page['body']),'Secret uses a password control.');
    $post['version']=$saved['version'];$post['client_secret']='';$expect($admin($path,$post)['status']===303,'Blank secret retains current credentials.');
    $new=$db->query('SELECT * FROM marketing_subsplash_settings WHERE audience_id=1')->fetch_assoc();$expect($new['credential_ciphertext']===$saved['credential_ciphertext'],'Blank secret does not replace encryption payload.');
    $expect($admin($path,$post)['status']===400,'Stale settings updates are rejected.');
    $post['version']=$new['version'];$post['client_secret']=$secret;$post['org_key']='bad';$error=$admin($path,$post);$expect($error['status']===400 && !str_contains($error['body'],$secret),'Submitted secrets are not reflected on validation errors.');
    $expect($admin($path,['action'=>'subsplash_test','csrf_token'=>$csrf($page)])['status']===303,'UI can queue a read-only connection test.');
    $expect($db->query('SELECT phase FROM marketing_subsplash_state WHERE audience_id=1')->fetch_assoc()['phase']==='test','Connection test reaches the worker queue.');
    $expect($admin($path,['action'=>'subsplash_sync','csrf_token'=>$csrf($page)])['status']===400,'Disabled sync cannot be forced through Sync Now.');
    echo "$checks Subsplash HTTP authorization, settings, CSRF and credential checks passed.\n";
}finally{
    $db->query('DELETE FROM marketing_subsplash_settings WHERE audience_id=1');$db->query('DELETE FROM marketing_subsplash_state WHERE audience_id=1');
    foreach($cookies as $cookie)@unlink($cookie);
    foreach($users as $id)$db->execute_query('DELETE FROM users WHERE id=?',[$id]);
}

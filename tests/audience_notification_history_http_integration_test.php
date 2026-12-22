<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Notification history HTTP tests require a disposable server.\n");
ob_start();
$source=getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src';
require_once $source.'/bootstrap.php';
require_once $source.'/audience_store.php';
require_once $source.'/audience_notification_state.php';
require_once __DIR__.'/integration_auth_helpers.php';
$base=getenv('DNR_TEST_BASE_URL')?:'http://127.0.0.1';
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true))throw new RuntimeException('Loopback server required.');
$db=applicationDatabaseConnection();$users=[];$sessions=[];$checks=0;
$expect=static function(bool $condition,string $message)use(&$checks):void{if(!$condition)throw new RuntimeException($message);$checks++;};
$request=static function(string $path,string $cookie='',?array $post=null)use($base):array{
    $curl=curl_init($base.'/'.$path);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIE=>$cookie,CURLOPT_TIMEOUT=>20]);
    if($post!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query($post));
    $raw=curl_exec($curl);if(!is_string($raw))throw new RuntimeException(curl_error($curl));
    $size=curl_getinfo($curl,CURLINFO_HEADER_SIZE);
    return ['status'=>curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'headers'=>substr($raw,0,$size),'body'=>substr($raw,$size)];
};
$xpath=static function(array $response):DOMXPath{$doc=new DOMDocument();@$doc->loadHTML($response['body']);return new DOMXPath($doc);};
$path='audience.php?view=notifications&per_page=10';
try{
    foreach(['admin','editor','reviewer','superadmin']as$role){
        $name='notification-history-'.$role.'-'.bin2hex(random_bytes(6));
        $assignedRole=$role==='superadmin'?'admin':$role;
        $db->execute_query('INSERT INTO users(username,password,role) VALUES (?,?,?)',[$name,password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT),$assignedRole]);
        $users[$role]=(int)$db->insert_id;
        if($role==='superadmin')$db->execute_query('UPDATE users SET is_superadmin=1 WHERE id=?',[$users[$role]]);
        session_id('notification-history-'.bin2hex(random_bytes(16)));startSecureSession();
        $_SESSION=['user_id'=>$users[$role],'username'=>$name,'role'=>$assignedRole,'authenticated_role'=>$assignedRole,'is_superadmin'=>$role==='superadmin','auth_complete'=>true,'_csrf_token'=>bin2hex(random_bytes(32))];
        completeIntegrationTestMfaSession();
        $sessions[$role]=['id'=>session_id(),'cookie'=>session_name().'='.session_id(),'csrf'=>$_SESSION['_csrf_token']];
        session_write_close();
    }
    $store=new AudienceStore($db,1,$users['admin'],'History administrator');
    $cutoff=audienceNotificationRetentionCutoff(30);
    $old=(new DateTimeImmutable($cutoff,new DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d H:i:s');
    foreach(['admin','editor']as$role){
        foreach(range(1,$role==='admin'?32:1)as$number){
            $store->write("INSERT INTO marketing_jobs(audience_id,actor_user_id,actor_label,job_type,name,state,params_json,updated_at)
                VALUES (1,?,'History HTTP fixture','export',?,'complete',JSON_OBJECT(),?)",[$users[$role],'History HTTP '.$number,$number<=12?$old:gmdate('Y-m-d H:i:s')]);
        }
    }
    $admin=static fn(string $url,?array $post=null):array=>$request($url,$sessions['admin']['cookie'],$post);
    $count=static fn():int=>(int)$store->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE audience_id=1 AND user_id=?',[$users['admin']])['n'];
    $unlock=static function(?int $at,bool $expirePreview=false)use($sessions):void{
        session_id($sessions['admin']['id']);startSecureSession();
        unset($_SESSION['_admin_elevated_at'],$_SESSION['_admin_elevation_expires_at']);
        if($at!==null)$_SESSION['_admin_elevated_at']=$at;
        if($expirePreview)$_SESSION['_notification_history_preview']['expires_at']=time()-1;
        session_write_close();
    };
    $expect($request($path)['status']===302,'History requires login');
    $expect($request($path,$sessions['reviewer']['cookie'])['status']===403,'Reviewers cannot access notification history');
    $page=$admin($path.'&retention_days=30');$dom=$xpath($page);
    $expect($page['status']===200&&!preg_match('/(?:Warning|Fatal error):/',$page['body'])&&$count()===32,'History captures older notifications and renders without errors');
    $expect($dom->query('//table[@data-mm-paginated-table]/tbody/tr')->length===10,'History limits the first page to ten notifications');
    $expect(array_map(static fn(DOMNode $node):string=>trim($node->textContent),iterator_to_array($dom->query('//table[@data-mm-paginated-table]/thead/tr/th')))===['Date','Notification','Related Item','Result','Bell Status'],'History includes the related item, result and bell status columns');
    $expect($dom->query('//form[@data-audience-protected-form and @data-admin-unlock-required]//button[@data-admin-unlock-required]')->length===1,'Clearing uses the shared protected form and Admin Unlock control');
    $expect(str_contains($page['body'],'id="admin-unlock-dialog"'),'History includes the shared Admin Unlock dialog');
    $person=$store->savePerson(['email'=>'note-history-'.bin2hex(random_bytes(8)).'@example.test','email_status'=>'non-subscribed']);
    $notePath='audience.php?view=contact&id='.$person.'&tab=notes';
    $noteBody='Connection note saved with notification history present.';
    $savedNote=$admin($notePath,['csrf_token'=>$sessions['admin']['csrf'],'action'=>'save_note','id'=>$person,'body'=>$noteBody]);
    $expect($savedNote['status']===302&&str_contains($savedNote['headers'],'Location: '.$notePath),'Adding a connection note redirects to its Notes tab');
    $notePage=$admin($notePath);
    $expect($notePage['status']===200&&str_contains($notePage['body'],$noteBody)&&str_contains($notePage['body'],'Note saved.'),'The redirected Notes tab renders the saved note and notification bell');
    $expect((int)$store->one('SELECT COUNT(*) n FROM marketing_notes WHERE contact_id=?',[$person])['n']===1,'The successful save creates exactly one connection note');
    $pageTwo=$admin($path.'&page=2&retention_days=30');
    $expect($xpath($pageTwo)->query('//table[@data-mm-paginated-table]/tbody/tr')->length===10,'A second page renders ten different notifications');
    $expect($xpath($admin($path.'&page=999'))->query('//table[@data-mm-paginated-table]/tbody/tr')->length===2,'Out-of-range pages clamp to the last page');
    $editor=$request($path.'&retention_days=30',$sessions['editor']['cookie']);
    $expect($editor['status']===200&&!str_contains($editor['body'],'id="notification-retention-title"')&&!str_contains($editor['body'],'value="clear_notification_history"'),'Editors can view history but cannot see the clearing pane, including with a direct preview URL');
    $superadmin=$request($path,$sessions['superadmin']['cookie']);
    $expect($superadmin['status']===200&&str_contains($superadmin['body'],'id="notification-retention-title"'),'SuperAdmins can see the clearing pane');
    $expect(str_contains($superadmin['body'],'No notification history to show'),'Empty notification history renders without errors');
    $fields=static function(array $page)use($xpath):array{
        $values=[];foreach($xpath($page)->query('//form[@data-audience-protected-form]//input')as$input)$values[$input->getAttribute('name')]=$input->getAttribute('value');return $values;
    };
    $post=$fields($admin($path.'&retention_days=30'));
    $expect(($post['retention_days']??'')==='30'&&!empty($post['preview_token']),'Clearing binds to a specific preview');
    $editorPost=array_replace($post,['csrf_token'=>$sessions['editor']['csrf']]);
    $expect($request($path,$sessions['editor']['cookie'],$editorPost)['status']===403&&$count()===32,'Direct editor POST cannot clear notifications');
    foreach([null,time()-301]as$at){
        $unlock($at);$blocked=$admin($path,$post);
        $expect($blocked['status']===302&&str_contains($blocked['headers'],'admin_elevation.php?')&&$count()===32,'Locked and expired administrator sessions cannot clear notifications');
        $expect(str_contains(rawurldecode($blocked['headers']),'retention_days=30'),'Admin Unlock preserves the preview retention period');
    }
    $unlock(time());
    $expect($admin($path,array_replace($post,['csrf_token'=>'invalid']))['status']===400&&$count()===32,'Unlock does not bypass CSRF protection');
    $expect($admin($path,array_replace($post,['preview_token'=>'invalid']))['status']===400&&$count()===32,'An invalid preview token cannot clear notifications');
    $unlock(time(),true);
    $expect($admin($path,$post)['status']===400&&$count()===32,'An expired preview cannot clear notifications');
    $post=$fields($admin($path.'&retention_days=30'));
    $cleared=$admin($path,$post);
    $expect($cleared['status']===302&&!str_contains($cleared['headers'],'admin_elevation.php')&&$count()===20,'An unlocked administrator clears only older notifications');
    $expect(str_contains($admin($path)['body'],'12 notifications cleared from history and the bell.'),'Successful clearing displays its result');
    $expect((int)$store->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE user_id=?',[$users['editor']])['n']===1,'Clearing preserves another user’s notification history');
    echo json_encode(['notification_history_http_checks'=>$checks],JSON_THROW_ON_ERROR)."\n";
}finally{
    foreach($users as$id){
        $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.history_deleted',true) WHERE audience_id=1 AND actor_user_id=?",[$id]);
        $db->execute_query('DELETE FROM users WHERE id=?',[$id]);
    }
    foreach($sessions as$session){session_id($session['id']);startSecureSession();session_destroy();}
}

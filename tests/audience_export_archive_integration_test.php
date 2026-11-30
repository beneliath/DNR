<?php
declare(strict_types=1);
if(getenv('DNR_INTEGRATION_TEST')!=='1'||getenv('DNR_INTEGRATION_TARGET')!=='disposable')exit("Disposable export archive fixture required.\n");
$source=getenv('DNR_TEST_SOURCE_DIR')?:__DIR__.'/../src';
require_once $source.'/bootstrap.php';require_once $source.'/audience_store.php';require_once $source.'/audience_export_jobs.php';require_once $source.'/queue_health_helpers.php';
$db=applicationDatabaseConnection();$checks=0;
$expect=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$root=persistentFileRoot().'/.audience-export-test-'.bin2hex(random_bytes(6));mkdir($root,0700);putenv('DNR_AUDIENCE_EXPORT_PATH='.$root);
$db->execute_query("INSERT INTO users(username,password,role) VALUES (?,?,'admin')",['export-test-'.bin2hex(random_bytes(6)),password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT)]);$actor=(int)$db->insert_id;
$db->query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Private archive fixture',JSON_OBJECT())");$audience=(int)$db->insert_id;
$store=new AudienceStore($db,$audience,$actor,'Archive fixture');
try{
    $person=$store->savePerson(['email'=>'archive-fixture@example.invalid','first_name'=>'Original','email_status'=>'non-subscribed']);
    $id=$store->queueSelection('export','Archive fixture',['c.audience_id=?',[$audience]]);
    $store->processJob($id);
    $saved=$store->person($person);$store->savePerson(array_replace($saved,['first_name'=>'Later edit']),$person,(int)$saved['version']);
    $job=$store->job($id);$generation=$job['params']['archive_generation'];$directory=audienceExportDirectory($audience,$id,$generation);mkdir($directory,0700);
    file_put_contents($directory.'/audience-export-interrupted','partial CSV');
    $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive_state','building') WHERE id=?",[$id]);
    $expect(processAudienceExportArchives($db,1,$audience)===1,'Interrupted build is recovered from saved rows');
    $job=$store->job($id);$expect(audienceExportReady($job),'Ready is published only after a completed archive');
    $expect(!is_file($directory.'/audience-export-interrupted'),'Interrupted plaintext staging files are removed');
    $expect((fileperms($directory.'/archive.zip')&0777)===0600,'Archive is private');
    $zip=new ZipArchive();$expect($zip->open($directory.'/archive.zip',ZipArchive::CHECKCONS)===true,'Completed archive passes ZIP consistency checks');
    $csv=$zip->getFromName('nonsubscribed_email_audience_export_'.$job['params']['export_token'].'.csv');$zip->close();
    $expect(str_contains($csv,'Original')&&!str_contains($csv,'Later edit'),'Archive uses frozen values');
    $expect(hash_file('sha256',$directory.'/archive.zip')===$job['params']['archive']['sha256'],'Published checksum matches the artifact');
    $expect(processAudienceExportArchives($db,1,$audience)===0,'Completed archive is not rebuilt on each worker pass');
    $expect(requestAudienceExportArchive($store,$id)['params']['archive_generation']===$generation,'Repeated prepare requests reuse the artifact');

    $reader=fopen($directory.'/.lock','rb');flock($reader,LOCK_SH);
    $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive.expires_at',?) WHERE id=?",[time()-1,$id]);
    pruneAudienceExportArchives($db);$expect(is_file($directory.'/archive.zip'),'Expiry cleanup preserves an active download');fclose($reader);
    pruneAudienceExportArchives($db);$expect(!is_dir($directory),'Expired artifact is removed after the download closes');
    $job=requestAudienceExportArchive($store,$id);$expect($job['params']['archive_generation']!==$generation,'Expired download gets a new generation');
    putenv('DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES='.PHP_INT_MAX);
    processAudienceExportArchives($db,1,$audience);
    $expect($store->job($id)['params']['archive_state']==='failed','Disk exhaustion produces a recoverable failure');
    putenv('DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES');
    $unhealthy=false;try{requireHealthyAudienceExports($db);}catch(RuntimeException){$unhealthy=true;}$expect($unhealthy,'Gatus health probe detects failed archive work');
    $queues=array_column(applicationQueueHealth($db)['queues'],null,'key');$expect($queues['audience_exports']['failed']>0,'Queue monitoring includes archive failures');
    requestAudienceExportArchive($store,$id);processAudienceExportArchives($db,1,$audience);
    $expect(audienceExportReady($store->job($id)),'Prepare retries a failed build');
    $missing=$store->job($id);$missingPath=audienceExportDirectory($audience,$id,$missing['params']['archive_generation']).'/archive.zip';
    unlink($missingPath);clearstatcache();
    $expect(!audienceExportAvailable($missing),'Missing cached ZIP offers preparation instead of a broken download');
    requestAudienceExportArchive($store,$id);processAudienceExportArchives($db,1,$audience);
    $expect(audienceExportAvailable($store->job($id)),'Missing ZIP is regenerated from the saved export');

    $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive.expires_at',0) WHERE id=?",[$id]);
    requestAudienceExportArchive($store,$id);$db->execute_query("UPDATE users SET role='reviewer' WHERE id=?",[$actor]);
    processAudienceExportArchives($db,1,$audience);$expect($store->job($id)['params']['archive_state']==='failed','Revoked export permission prevents publication');
    $db->execute_query("UPDATE users SET role='admin' WHERE id=?",[$actor]);requestAudienceExportArchive($store,$id);processAudienceExportArchives($db,1,$audience);
    $before=$store->job($id);$oldDirectory=audienceExportDirectory($audience,$id,$before['params']['archive_generation']);
    $saved=$store->person($person);$store->mutatePerson($person,(int)$saved['version'],'delete');
    $after=$store->job($id);$expect(!audienceExportReady($after)&&$after['params']['archive_generation']!==$before['params']['archive_generation'],'Contact erasure immediately invalidates the old artifact');
    processAudienceExportArchives($db,1,$audience);pruneAudienceExportArchives($db);$expect(!is_dir($oldDirectory),'Redacted cached files are purged');
    $after=$store->job($id);$zip->open(audienceExportDirectory($audience,$id,$after['params']['archive_generation']).'/archive.zip');
    $csv=$zip->getFromName('nonsubscribed_email_audience_export_'.$after['params']['export_token'].'.csv');$zip->close();
    $expect(!str_contains($csv,'archive-fixture@example.invalid'),'Rebuilt archive excludes the erased connection');
    $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive_state','building','$.archive_progress_at',?) WHERE id=?",[time()-1900,$id]);
    $unhealthy=false;try{requireHealthyAudienceExports($db);}catch(RuntimeException){$unhealthy=true;}$expect($unhealthy,'Live-worker health detects stalled packaging');
    $store->deleteExportHistory([$id]);pruneAudienceExportArchives($db);
    $expect(iterator_count(new FilesystemIterator($root))===0,'Deleting history removes retained artifacts');

    // A large CSV stream exceeds the former RAM-backed staging budget under 128 MB PHP.
    if(getenv('DNR_AUDIENCE_LARGE_EXPORT')==='1'){
        // Buffered database reads must also remain bounded when rows are unusually large.
        ini_set('memory_limit','64M');
        $db->execute_query("INSERT INTO marketing_jobs(audience_id,job_type,name,actor_user_id,actor_label,params_json,state) VALUES (?,'export','Large saved rows',?,'Archive fixture',JSON_OBJECT(),'complete')",[$audience,$actor]);$wideJob=(int)$db->insert_id;
        $wideJson=json_encode(['status'=>'subscribed','row'=>[str_repeat('x',2*1024*1024)]],JSON_THROW_ON_ERROR);
        for($i=1;$i<=100;$i++)$db->execute_query("INSERT INTO marketing_job_items(job_id,source_row,payload_json,result_json,state) VALUES (?,?,JSON_OBJECT(),?,'exported')",[$wideJob,$i,$wideJson]);
        unset($wideJson);$readBytes=0;$readRows=0;
        foreach(audienceExportRecords($db,$wideJob)as$record){$readBytes+=strlen($record['row'][0]);++$readRows;}
        $expect($readRows===100&&$readBytes===200*1024*1024&&memory_get_peak_usage(true)<64*1024*1024,'Saved export JSON exceeding 200 MB streams below 64 MB PHP');
        echo 'Saved export JSON: '.$readBytes.' bytes; peak PHP '.memory_get_peak_usage(true)." bytes.\n";
        $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.history_deleted',true) WHERE id=?",[$wideJob]);
        ini_set('memory_limit','128M');$params=$after['params'];$bytes=0;
        $records=(static function()use($params,&$bytes):Generator{
            $headers=audienceExportHeaders($params,'subscribed');$notes=array_search('NOTES',$headers,true);
            for($i=0;$i<2700;$i++){$row=array_fill(0,count($headers),'');$row[0]='large-'.$i.'@example.invalid';$row[$notes]=str_repeat('x',1048576);$bytes+=strlen($row[$notes]);yield ['status'=>'subscribed','row'=>$row];}
        })();
        audienceWithExportArchive($params,$records,static function(string $path)use($expect):void{
            $zip=new ZipArchive();$expect($zip->open($path,ZipArchive::CHECKCONS)===true,'Multi-gigabyte streamed export passes ZIP verification');$zip->close();
        },$root,static function(bool $beforeZip=false)use($root):void{requireAudienceExportSpace($root);});
        $expect($bytes>2560*1024*1024&&memory_get_peak_usage(true)<128*1024*1024,'Export exceeds 2.5 GiB while staying below 128 MiB PHP');
        echo 'Large audience export: '.$bytes.' CSV data bytes; peak PHP '.memory_get_peak_usage(true)." bytes.\n";
    }
    echo "Audience archive recovery, retention and authorization: $checks checks passed.\n";
}finally{
    $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.history_deleted',true) WHERE audience_id=?",[$audience]);
    pruneAudienceExportArchives($db);@rmdir($root);putenv('DNR_AUDIENCE_EXPORT_PATH');putenv('DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES');
}

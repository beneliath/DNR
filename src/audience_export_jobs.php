<?php
declare(strict_types=1);

require_once __DIR__.'/audience_export.php';
require_once __DIR__.'/worker_health_helpers.php';

const AUDIENCE_EXPORT_RETENTION_SECONDS=86400;
const AUDIENCE_EXPORT_RECORD_BYTES=16*1024*1024;

final class AudienceExportInterrupted extends RuntimeException {}

function audienceExportRoot():string
{
    $root=rtrim(getenv('DNR_AUDIENCE_EXPORT_PATH')?:'/var/lib/dnr/audience-exports','/');
    if($root===''||$root[0]!=='/'||!is_dir($root)||is_link($root))throw new RuntimeException('Audience export storage is unavailable.');
    return $root;
}

function audienceExportDirectory(int $audience,int $job,string $generation):string
{
    if($audience<1||$job<1||!preg_match('/\A[a-f0-9]{32}\z/D',$generation))throw new RuntimeException('Invalid export reference.');
    $directory=audienceExportRoot().'/'.$audience.'-'.$job.'-'.$generation;
    if(is_link($directory))throw new RuntimeException('Invalid export storage.');
    return $directory;
}

function audienceExportReady(array $job):bool
{
    $params=$job['params']??json_decode($job['params_json'],true,64,JSON_THROW_ON_ERROR);
    return $job['state']==='complete'&&($params['archive_state']??'')==='ready'
        &&(int)($params['archive']['expires_at']??0)>time()&&empty($params['history_deleted']);
}

/** Missing cache files must offer regeneration instead of a permanently broken link. */
function audienceExportAvailable(array $job):bool
{
    if(!audienceExportReady($job))return false;
    $params=$job['params']??json_decode($job['params_json'],true,64,JSON_THROW_ON_ERROR);
    try{
        $path=audienceExportDirectory((int)$job['audience_id'],(int)$job['id'],$params['archive_generation']).'/archive.zip';
        return is_file($path)&&!is_link($path)&&filesize($path)===(int)$params['archive']['size'];
    }catch(RuntimeException){return false;}
}

/** Reuse a completed snapshot; never reselect live contacts when a download expires. */
function requestAudienceExportArchive(AudienceStore $store,int $id):array
{
    return $store->transaction(function()use($store,$id):array{
        $job=$store->job($id,true);$params=$job['params'];
        if($job['job_type']!=='export'||$job['state']!=='complete'||($params['export_format']??'')!=='mailchimp')throw new InvalidArgumentException('Wait for this export to finish.');
        $ready=audienceExportAvailable($job);
        if($ready||in_array($params['archive_state']??'',['queued','building'],true))return $job;
        $params=array_replace($params,['archive_generation'=>bin2hex(random_bytes(16)),'archive_state'=>'queued','archive'=>null,'archive_error'=>'','archive_progress_at'=>time()]);
        $store->write('UPDATE marketing_jobs SET params_json=?,actor_user_id=?,actor_label=? WHERE id=? AND audience_id=?',
            [json_encode($params,JSON_THROW_ON_ERROR),$store->actorId,$store->actorLabel,$id,$store->audienceId]);
        return $store->job($id);
    });
}

/** Bound buffered JSON by bytes as well as row count. The source is the saved export. */
function audienceExportRecords(mysqli $db,int $job):Generator
{
    $last=0;
    do{
        $matching=$db->execute_query("SELECT id FROM marketing_job_items
            WHERE job_id=? AND id>? AND state='exported' ORDER BY id LIMIT 100",[$job,$last])->fetch_all(MYSQLI_ASSOC);
        if(!$matching)break;
        $marks=implode(',',array_fill(0,count($matching),'?'));
        // Do not sort JSON in MySQL: even one wide row can exhaust its sort buffer.
        $sizes=$db->execute_query("SELECT id,OCTET_LENGTH(result_json) bytes FROM marketing_job_items WHERE job_id=? AND id IN ($marks)",[$job,...array_column($matching,'id')])->fetch_all(MYSQLI_ASSOC);
        usort($sizes,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
        $groups=[];$ids=[];$bytes=0;
        foreach($sizes as$row){
            if((int)$row['bytes']>AUDIENCE_EXPORT_RECORD_BYTES)throw new RuntimeException('One exported connection exceeds the 16 MB record budget. Reduce its saved notes before creating a new export.');
            if($ids&&$bytes+(int)$row['bytes']>2*1024*1024){$groups[]=$ids;$ids=[];$bytes=0;}
            $ids[]=(int)$row['id'];$bytes+=(int)$row['bytes'];$last=(int)$row['id'];
        }
        if($ids)$groups[]=$ids;
        foreach($groups as$group){
            $marks=implode(',',array_fill(0,count($group),'?'));
            $rows=$db->execute_query("SELECT id,result_json FROM marketing_job_items WHERE job_id=? AND state='exported' AND id IN ($marks)",[$job,...$group])->fetch_all(MYSQLI_ASSOC);
            usort($rows,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
            foreach($rows as$row)yield json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR);
        }
    }while(count($matching)===100);
}

function audienceExportDiskReserve():int
{
    return max(67108864,(int)(getenv('DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES')?:1073741824));
}

function requireAudienceExportSpace(string $directory,int $additional=0):void
{
    $free=disk_free_space($directory);
    if($free===false||$free<audienceExportDiskReserve()+$additional)throw new RuntimeException('Not enough disk space to prepare this export. Free storage and prepare the download again.');
}

/** Used by Docker's audience worker health check and therefore the Gatus collector. */
function requireHealthyAudienceExports(mysqli $db):void
{
    if(!is_writable(audienceExportRoot()))throw new RuntimeException('Audience export storage is not writable.');
    requireAudienceExportSpace(audienceExportRoot());
    $row=$db->query("SELECT COUNT(*) n FROM marketing_jobs WHERE job_type='export' AND state='complete'
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.history_deleted')),'0') NOT IN ('1','true') AND (
        (JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_state')) IN ('queued','building')
            AND COALESCE(JSON_EXTRACT(params_json,'$.archive_progress_at'),UNIX_TIMESTAMP(updated_at))<UNIX_TIMESTAMP()-1800)
        OR (JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_state'))='failed' AND updated_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR))")->fetch_assoc();
    if((int)$row['n']>0)throw new RuntimeException('An audience export failed or has stopped making progress.');
}

/** The database advisory lock and private directory lock survive request/worker retries. */
function processAudienceExportArchives(mysqli $db,int $limit=1,?int $audienceId=null):int
{
    $jobs=$db->query("SELECT id,audience_id FROM marketing_jobs WHERE job_type='export' AND state='complete'
        AND JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.export_format'))='mailchimp'
        AND JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_state')) IN ('queued','building')
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.history_deleted')),'0') NOT IN ('1','true')
        ".($audienceId===null?'':' AND audience_id='.(int)$audienceId)." ORDER BY updated_at,id LIMIT ".max(1,min(10,$limit)))->fetch_all(MYSQLI_ASSOC);
    $processed=0;
    foreach($jobs as$candidate){
        $lock='mm-export-'.$candidate['audience_id'].'-'.$candidate['id'];
        if((int)$db->execute_query('SELECT GET_LOCK(?,0) acquired',[$lock])->fetch_assoc()['acquired']!==1)continue;
        $handle=null;$generation='';$directory=null;
        try{
            $job=$db->execute_query('SELECT * FROM marketing_jobs WHERE id=? AND audience_id=?',[$candidate['id'],$candidate['audience_id']])->fetch_assoc();
            if(!$job)continue;
            $params=json_decode($job['params_json'],true,64,JSON_THROW_ON_ERROR);
            if($job['state']!=='complete'||!empty($params['history_deleted'])||($params['export_format']??'')!=='mailchimp'||!in_array($params['archive_state']??'',['queued','building'],true))continue;
            $generation=(string)$params['archive_generation'];
            $directory=audienceExportDirectory((int)$job['audience_id'],(int)$job['id'],$generation);
            if(!is_dir($directory)&&!mkdir($directory,0700))throw new RuntimeException('Unable to create private export storage.');
            $handle=fopen($directory.'/.lock','c+b');
            if(!$handle||!flock($handle,LOCK_EX|LOCK_NB))continue;
            // An interrupted build is always rebuilt from immutable database rows.
            foreach(new DirectoryIterator($directory)as$file)if($file->isFile()&&$file->getFilename()!=='.lock')unlink($file->getPathname());
            $lastProgress=0;
            $progress=static function(bool $beforeZip=false,bool $force=false)use($db,$job,$generation,$directory,&$lastProgress):void{
                if(!$beforeZip&&!$force&&microtime(true)-$lastProgress<1)return;
                $current=$db->execute_query('SELECT j.state,j.params_json,u.role,u.account_status FROM marketing_jobs j LEFT JOIN users u ON u.id=j.actor_user_id WHERE j.id=? AND j.audience_id=?',[$job['id'],$job['audience_id']])->fetch_assoc();
                $currentParams=$current?json_decode($current['params_json'],true,64,JSON_THROW_ON_ERROR):[];
                if(!$current||$current['state']!=='complete'||!empty($currentParams['history_deleted'])||($currentParams['archive_generation']??'')!==$generation)throw new AudienceExportInterrupted('Export changed while its download was being prepared.');
                if($current['account_status']!=='active'||!in_array($current['role'],['admin','editor'],true))throw new RuntimeException('The initiating user no longer has export permission. An authorized editor can prepare the download again.');
                $additional=0;
                if($beforeZip)foreach(new DirectoryIterator($directory)as$file)if($file->isFile())$additional+=$file->getSize();
                requireAudienceExportSpace($directory,(int)ceil($additional*1.01)+1048576);
                $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive_state','building','$.archive_progress_at',?) WHERE id=? AND JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_generation'))=?",[time(),$job['id'],$generation]);
                recordWorkerHeartbeat('audience-jobs',true);$lastProgress=microtime(true);
            };
            $progress(true);
            audienceWithExportArchive($params,audienceExportRecords($db,(int)$job['id']),static function(string $path,string $filename)use($db,$job,$generation,$directory,$progress):void{
                $progress(false,true);
                $stream=fopen($path,'rb');$hash=hash_init('sha256');$size=0;
                try{
                    if(!$stream)throw new RuntimeException('Unable to verify the completed export.');
                    while(!feof($stream)){
                        $chunk=fread($stream,1048576);if($chunk===false)throw new RuntimeException('Unable to verify the completed export.');
                        hash_update($hash,$chunk);$size+=strlen($chunk);$progress();
                    }
                    if(!$size||!fsync($stream))throw new RuntimeException('Unable to persist the completed export.');
                }finally{if(is_resource($stream))fclose($stream);}
                $archive=['filename'=>$filename,'size'=>$size,'sha256'=>hash_final($hash),'expires_at'=>time()+AUDIENCE_EXPORT_RETENTION_SECONDS];
                if(!rename($path,$directory.'/archive.zip'))throw new RuntimeException('Unable to publish the completed export.');
                $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive_state','ready','$.archive',CAST(? AS JSON),'$.archive_error','')
                    WHERE id=? AND state='complete' AND JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_generation'))=?
                    AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.history_deleted')),'0') NOT IN ('1','true')",[json_encode($archive,JSON_THROW_ON_ERROR),$job['id'],$generation]);
                if($db->affected_rows!==1){unlink($directory.'/archive.zip');throw new AudienceExportInterrupted('Export changed before publication.');}
            },$directory,$progress);
            ++$processed;
        }catch(AudienceExportInterrupted){
            // Redaction, cancellation and history deletion win over a cached artifact.
        }catch(Throwable $error){
            applicationLog('error','Audience archive preparation failed',['job_id'=>(int)$candidate['id'],'type'=>get_class($error)]);
            $message=$error instanceof RuntimeException&&!($error instanceof mysqli_sql_exception)?$error->getMessage():'Unable to prepare this export. Try preparing the download again.';
            $db->execute_query("UPDATE marketing_jobs SET params_json=JSON_SET(params_json,'$.archive_state','failed','$.archive_error',?,'$.archive_progress_at',?)
                WHERE id=? AND JSON_UNQUOTE(JSON_EXTRACT(params_json,'$.archive_generation'))=?",[mb_substr($message,0,300),time(),$candidate['id'],$generation]);
        }finally{
            if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
            $db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
    return $processed;
}

/** Remove expired, redacted, deleted and interrupted artifacts without disrupting downloads. */
function pruneAudienceExportArchives(mysqli $db):void
{
    foreach(new DirectoryIterator(audienceExportRoot())as$entry){
        if(!$entry->isDir()||$entry->isLink()||!preg_match('/\A([1-9][0-9]*)-([1-9][0-9]*)-([a-f0-9]{32})\z/D',$entry->getFilename(),$parts))continue;
        $lock='mm-export-'.$parts[1].'-'.$parts[2];
        if((int)$db->execute_query('SELECT GET_LOCK(?,0) acquired',[$lock])->fetch_assoc()['acquired']!==1)continue;
        $handle=null;
        try{
            $job=$db->execute_query('SELECT state,params_json FROM marketing_jobs WHERE audience_id=? AND id=?',[$parts[1],$parts[2]])->fetch_assoc();
            $params=$job?json_decode($job['params_json'],true,64,JSON_THROW_ON_ERROR):[];
            if($job&&!empty($params['archive_generation'])&&$params['archive_generation']===$parts[3]&&empty($params['history_deleted'])
                &&($job['state']==='complete')&&(audienceExportReady($job)||in_array($params['archive_state']??'',['queued','building'],true)))continue;
            $directory=$entry->getPathname();$handle=fopen($directory.'/.lock','c+b');
            if(!$handle||!flock($handle,LOCK_EX|LOCK_NB))continue;
            foreach(new DirectoryIterator($directory)as$file)if(!$file->isDot()&&!$file->isDir())unlink($file->getPathname());
            rmdir($directory);
        }finally{if(is_resource($handle))fclose($handle);$db->execute_query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
}

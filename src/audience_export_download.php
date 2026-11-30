<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/two_factor_helpers.php';
require_once __DIR__.'/audience_store.php';
require_once __DIR__.'/audience_export_jobs.php';
require_once __DIR__.'/presentation_asset_helpers.php';
startSecureSession();requireLogin();
if(!hasRole(['admin','editor'])){http_response_code(403);exit('Exports require an editor or administrator.');}
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){http_response_code(405);header('Allow: GET, HEAD');exit;}
$id=\Dnr\Http\RequestInput::positiveInt($_GET,'id')??0;
$store=new AudienceStore(applicationDatabaseConnection(),1,(int)$_SESSION['user_id'],'Export download');
releaseApplicationSessionLock();$lock=null;$file=null;
try{
    $job=$store->job($id);
    if($job['job_type']!=='export'||!audienceExportAvailable($job)){http_response_code(410);exit('Return to Export History and prepare this download again.');}
    $archive=$job['params']['archive'];
    $directory=audienceExportDirectory(1,$id,$job['params']['archive_generation']);
    if(!is_file($directory.'/.lock')||is_link($directory.'/.lock')||is_link($directory.'/archive.zip'))throw new RuntimeException('Export unavailable.');
    $lock=fopen($directory.'/.lock','rb');
    if(!$lock||!flock($lock,LOCK_SH))throw new RuntimeException('Export unavailable.');
    // Recheck after taking the file lock: history deletion/redaction must invalidate old ZIPs.
    $current=$store->job($id);
    if(!audienceExportReady($current)||$current['params']['archive_generation']!==$job['params']['archive_generation']){http_response_code(410);exit('Return to Export History and prepare this download again.');}
    $file=fopen($directory.'/archive.zip','rb');
    $size=(int)$archive['size'];
    if(!$file||fstat($file)['size']!==$size)throw new RuntimeException('Export unavailable.');
    $etag='"'.$archive['sha256'].'"';
    $rangeHeader=$_SERVER['HTTP_RANGE']??'';
    if(isset($_SERVER['HTTP_IF_RANGE'])&&$_SERVER['HTTP_IF_RANGE']!==$etag)$rangeHeader='';
    try{$range=presentationAssetByteRange($rangeHeader,$size);}catch(OutOfRangeException){http_response_code(416);header('Content-Range: bytes */'.$size);exit;}
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="messagemonkey_audience_export_'.$job['params']['export_token'].'.zip"');
    header('Accept-Ranges: bytes');header('ETag: '.$etag);
    header('Content-Length: '.($range['length']??$size));
    if($range){http_response_code(206);header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$size);}
    if($_SERVER['REQUEST_METHOD']==='HEAD')exit;
    set_time_limit(0);
    if(fseek($file,$range['start']??0)!==0)throw new RuntimeException('Unable to seek export.');
    $remaining=$range['length']??$size;
    while($remaining>0&&!connection_aborted()){
        $bytes=fread($file,min(65536,$remaining));
        if($bytes===false||$bytes==='')throw new RuntimeException('Export interrupted.');
        echo $bytes;$remaining-=strlen($bytes);
    }
}catch(InvalidArgumentException){http_response_code(404);echo 'Export unavailable.';}
catch(Throwable){if(!headers_sent()){http_response_code(503);echo 'The export download is unavailable. Return to Export History and prepare it again.';}}
finally{if(is_resource($file))fclose($file);if(is_resource($lock))fclose($lock);}

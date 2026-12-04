<?php
declare(strict_types=1);
// Render the real history and workspace with synthetic records and no database.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
require_once __DIR__.'/../../src/audience_pagination.php';
$role=($_GET['fixture_role']??'admin')==='editor'?'editor':'admin';
$_SESSION=['user_id'=>11,'username'=>'History Fixture','role'=>$role,'_csrf_token'=>'fixture-token'];
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$view='notifications';$pageTitle='Notification History';$displayName='History Fixture';$actor=11;$audienceId=1;
$themeKey='notification-history-fixture';$canManage=true;$canDelete=$role==='admin';$message=$error='';$csrf=csrfInput();
$catalog=$tags=$groups=$fields=[];$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);$segment=$job=null;
$historyTotal=isset($_GET['empty'])?0:57;$historySize=audiencePageSize($_GET);
$historyPage=max(1,min(max(1,(int)ceil($historyTotal/$historySize)),(int)($_GET['page']??1)));
$retentionInput=(string)($_GET['retention_days']??30);
$retentionPreview=['count'=>$historyTotal?12:0,'days'=>(int)$retentionInput,'cutoff'=>'2026-11-03 00:00:00','token'=>'fixture-preview'];
$historyItems=[];
for($i=($historyPage-1)*$historySize;$i<min($historyTotal,$historyPage*$historySize);$i++){
    $historyItems[]=['notification_key'=>hash('sha256','history-fixture-'.$i),'occurred_at'=>'2026-12-03 12:00:00',
        'label'=>'Export complete','description'=>'Community Update '.($i+1),'target_url'=>'audience.php?view=job&id='.($i+1),
        'related_item'=>'Community Update '.($i+1),'related_detail'=>'','result'=>'24 of 24 processed','result_detail'=>'',
        'bell_status'=>$i%3===0?'In Bell':($i%3===1?'Dismissed':'History Only'),'dismissed_at'=>$i%3===1?'2026-12-03 12:02:00':null];
}
echo '<!doctype html><html lang="en">';
renderPageHead($pageTitle,['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js']]);
require __DIR__.'/../../src/templates/audience/workspace.php';
echo '</html>';

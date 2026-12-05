<?php
declare(strict_types=1);
require_once __DIR__.'/audience_notification_state.php';

function renderAudienceNotifications(AudienceStore $store,array $audience,string $message,bool $canManage,bool $canDelete,string $displayName,int $actor):void
{
    if(!$canManage){http_response_code(403);exit('Notifications require an editor or administrator.');}
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit('Use GET or POST.');}
    if(!audienceNotificationHistoryAvailable($store)){http_response_code(503);exit('Notification history requires the database update.');}
    $historySize=audiencePageSize($_GET);
    $scope=currentAccountKey().':'.$store->audienceId.':'.$actor;
    $error='';
    if($_SERVER['REQUEST_METHOD']==='POST'){
        requireValidCsrfToken();
        if(!$canDelete){http_response_code(403);exit('Clearing notification history requires an administrator and Admin Unlock.');}
        $days=audienceNotificationRetentionDays($_POST['retention_days']??null);
        $preview=$_SESSION['_notification_history_preview']??[];
        $token=is_string($_POST['preview_token']??null)?$_POST['preview_token']:'';
        if(($_POST['action']??'')!=='clear_notification_history'||$days===null){
            http_response_code(400);$error='Choose from 1 through 36500 days to keep.';
        }elseif(($preview['scope']??null)!==$scope||($preview['days']??null)!==$days||($preview['expires_at']??0)<time()
            ||$token===''||!hash_equals($preview['token']??'',$token)){
            http_response_code(400);$error='Preview this retention period again before clearing notifications.';
        }else{
            requireRecentAdminElevation('audience.php?'.http_build_query(['view'=>'notifications','per_page'=>$historySize,'retention_days'=>$days]));
            $count=audienceClearNotificationHistory($store,$preview['cutoff'],$days);
            unset($_SESSION['_notification_history_preview']);
            $_SESSION['audience_message']=$count.' notification'.($count===1?'':'s').' cleared from history and the bell.';
            header('Location: audience.php?'.http_build_query(['view'=>'notifications','per_page'=>$historySize]));
            return;
        }
    }
    // Include available older records as well as snapshots captured by the bell.
    $bellItems=audienceBellItems($store);
    audienceBackfillNotificationHistory($store);
    $state=$store->one('SELECT retention_days FROM marketing_notification_history_state WHERE audience_id=? AND user_id=?',[$store->audienceId,$actor]);
    $retentionValue=$_GET['retention_days']??(string)$state['retention_days'];
    $retentionInput=is_scalar($retentionValue)?mb_substr((string)$retentionValue,0,20):'';
    $retentionDays=audienceNotificationRetentionDays($retentionValue);
    $retentionPreview=null;
    $historyTotal=(int)$store->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE audience_id=? AND user_id=?',[$store->audienceId,$actor])['n'];
    if($canDelete&&array_key_exists('retention_days',$_GET)){
        if($retentionDays===null)$error='Choose from 1 through 36500 days to keep.';
        else{
            $cutoff=audienceNotificationRetentionCutoff($retentionDays);
            $count=(int)$store->one('SELECT COUNT(*) n FROM marketing_notification_history WHERE audience_id=? AND user_id=? AND occurred_at<?',[$store->audienceId,$actor,$cutoff])['n'];
            $retentionPreview=['scope'=>$scope,'days'=>$retentionDays,'cutoff'=>$cutoff,'count'=>$count,'token'=>bin2hex(random_bytes(24)),'expires_at'=>time()+600];
            $_SESSION['_notification_history_preview']=$retentionPreview;
        }
    }
    $historyPage=max(1,min(max(1,(int)ceil($historyTotal/$historySize)),\Dnr\Http\RequestInput::positiveInt($_GET,'page')??1));
    $historyItems=$store->all('SELECT h.notification_key,h.occurred_at,h.label,h.description,h.target_url,d.dismissed_at FROM marketing_notification_history h
        LEFT JOIN marketing_notification_dismissals d ON d.audience_id=h.audience_id AND d.user_id=h.user_id AND d.notification_key=h.notification_key
        WHERE h.audience_id=? AND h.user_id=? ORDER BY h.occurred_at DESC,h.notification_key LIMIT ? OFFSET ?',[$store->audienceId,$actor,$historySize,($historyPage-1)*$historySize]);
    $historyItems=audienceNotificationHistoryDetails($store,$historyItems,$bellItems);
    $view='notifications';$pageTitle='Notification History';$audienceId=$store->audienceId;$canExport=$canManage;
    $h=static fn($value):string=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    $url=static fn(array $params=[]):string=>'audience.php'.($params?'?'.http_build_query($params):'');
    $themeKey=currentAccountKey().':'.$actor.':'.$audienceId;
    $catalog=$tags=$groups=$fields=[];$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);$segment=$job=null;$csrf=csrfInput();
    releaseApplicationSessionLock();

    $workspacePageTitle = applicationPageTitle($pageTitle);
    $workspaceHeadOptions = ['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js']];
    $workspaceBodyTemplate = 'workspace';
    require __DIR__ . '/templates/audience/page.php';
}

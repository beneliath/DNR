<?php
declare(strict_types=1);
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
require_once __DIR__.'/../../src/audience_subsplash.php';
$_SESSION=['user_id'=>11,'username'=>'Subsplash Fixture','role'=>'admin','_csrf_token'=>'fixture-token','display_timezone'=>'America/Chicago'];
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$view='subsplash';$pageTitle='Subsplash Sync';$displayName='Subsplash Fixture';$actor=11;$audienceId=1;
$themeKey='subsplash-fixture';$canManage=$canDelete=true;$message=$error='';$csrf=csrfInput();
$catalog=$tags=$groups=$fields=$issues=[];$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);$segment=$job=null;
$secretSaved=true;$secretMask='●●●●●●●●';
$settings=['org_key'=>'TEST0001','client_id'=>'fixture','enabled'=>false,'managed'=>true,'version'=>1,'interval_minutes'=>15];
$connectionResult=['success','Connection verified','Giving and People read access confirmed.'];
$until=strtotime('2026-12-14 21:30:00 UTC');
$progress=['active'=>false,'managed'=>true,'enabled'=>false,'downloading'=>false,'phase'=>'idle','step'=>'','done'=>0,'total'=>null,
    'poll_ms'=>0,'activity'=>'No sync running','schedule'=>'Schedule paused','verified_at'=>'Dec 13, 2026, 8:15 AM CST',
    'last_success'=>'Dec 14, 2026, 3:30 PM CST','next_run'=>'Not scheduled','error'=>'','skipped'=>0,
    'counts'=>'Last incremental sync: 3 changed donations downloaded. History checked: 10,202 donations · 9,524 included · 678 excluded.',
    'donations'=>['until'=>$until,'revision'=>'initial','total_label'=>'0 donations totaling $0.00','days'=>subsplashDonationDayStarts($until,userDisplayTimezone()),'bins'=>array_fill(0,90,0),'cents'=>array_fill(0,90,0)]];
if (in_array($argv[1] ?? '', ['test-editor','test-admin'], true)) {
    putenv('DNR_ACCOUNTS_ENABLED=1');
    putenv('DNR_ACCOUNT_MODE=member');
    putenv('DNR_ACCOUNT_KEY=test-account');
}
if (in_array($argv[1] ?? '', ['editor','test-editor'], true)) $_SESSION['role']='editor';
$canDelete=hasRole(['admin']);
$canConfigureSubsplash=audienceCanConfigureSubsplash($canDelete);
$hourly=array_fill(0,24,['requests'=>2,'failed'=>0,'limited'=>0,'retried'=>0,'duration'=>400]);
$hourly[0]=array_fill_keys(array_keys($hourly[0]),0);
$hourly[23]=['requests'=>4,'failed'=>1,'limited'=>1,'retried'=>1,'duration'=>800];
$api=['hours'=>array_column($hourly,'requests'),'hourly'=>$hourly,'start'=>$until-23*3600,'last'=>null,'stats'=>['added'=>7],
    'requests'=>48,'failed'=>1,'limited'=>1,'retried'=>1,'duration'=>9600];
if ($canConfigureSubsplash) {
    $issues=[['remote_id'=>'skipped-fixture','reason'=>'Missing donor']];
    $contactReview=['total'=>2,'page'=>1,'pages'=>1,'rows'=>[
        ['id'=>17,'first_name'=>'Casey','last_name'=>'Sample','reason'=>'email'],
        ['id'=>18,'first_name'=>'Taylor','last_name'=>'Example','reason'=>'shared'],
    ]];
    $progress['skipped']=1;
} else {
    $progress=['donations'=>$progress['donations']];
    unset($settings);
    unset($progress['donations']['revision']);
    $progress['donations']['bins'][89]=4;
    $progress['donations']['cents'][89]=123457;
    $progress['donations']['total_label']='4 donations totaling $1,234.57';
}
echo '<!doctype html><html lang="en">';
renderPageHead($pageTitle,['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-subsplash.min.js']]);
require __DIR__.'/../../src/templates/audience/workspace.php';
echo '</html>';

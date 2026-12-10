<?php
declare(strict_types=1);
// Exercise the real workspace and notes template with synthetic display data.
parse_str($argv[1]??'',$_GET);
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
require_once __DIR__.'/../../src/audience_pagination.php';
$_SESSION=['user_id'=>11,'username'=>'Notes Fixture','role'=>'editor','_csrf_token'=>'fixture-token'];
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$view='notes';$pageTitle='Connection Notes';$displayName='Notes Fixture';$actor=11;$audienceId=1;
$themeKey='connection-notes-fixture';$canManage=true;$canDelete=false;$message=$error='';$csrf=csrfInput();
$catalog=$tags=$groups=$fields=[];$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);$segment=$job=null;
$pageSize=audiencePageSize($_GET);$noteSearch=audienceText($_GET,'note_search',200);
$noteOrder=($_GET['note_order']??'newest')==='oldest'?'oldest':'newest';
$noteQuery=['view'=>'notes','note_search'=>$noteSearch,'note_order'=>$noteOrder,'per_page'=>$pageSize];
$noteTotal=$noteSearch==='missing'?0:27;$notePage=max(1,min(max(1,(int)ceil($noteTotal/$pageSize)),(int)($_GET['page']??1)));
$noteRows=[];
for($i=($notePage-1)*$pageSize;$i<min($noteTotal,$notePage*$pageSize);$i++){
    $number=$noteOrder==='oldest'?$i+1:27-$i;
    $noteRows[]=['id'=>$number,'contact_id'=>1,'first_name'=>'Taylor','last_name'=>'Morgan','email'=>'taylor.morgan@example.test',
        'is_archived'=>$number===1,'actor_label'=>'Jordan Lee','created_at'=>'2026-12-03 12:30:00.000000','version'=>$number===27?2:1,
        'body'=>"Follow-up note $number: Asked for details about the upcoming community event.\nSend the schedule when it is ready. ".($i===0?str_repeat('LongText',40):'')];
}
echo '<!doctype html><html lang="en">';
renderPageHead($pageTitle,['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js']]);
require __DIR__.'/../../src/templates/audience/workspace.php';
echo '</html>';

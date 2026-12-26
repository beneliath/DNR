<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/audience_store.php';
sendApplicationSecurityHeaders();
$conn=applicationDatabaseConnection();
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
$formArchive=isset($_GET['form']);
$key=\Dnr\Http\RequestInput::string($_GET,$formArchive?'form':(isset($_GET['archive'])?'archive':'key'));
if(!preg_match('/^[a-f0-9]{64}$/D',$key)){http_response_code(404);exit('This email is unavailable.');}
if($formArchive){
    $form=(new AudienceStore($conn,1,0,'Public archive'))->collectionPublished($key);
    $publication=$form&&$form['kind']==='embedded'&&!empty($form['document']['embedded']['show_archive'])?['audience_id'=>$form['audience_id'],'title'=>'Email Archive','description'=>'']:null;
}else $publication=$conn->execute_query("SELECT p.*,c.sent_at FROM marketing_campaign_publications p JOIN marketing_campaigns c ON c.id=p.campaign_id AND c.audience_id=p.audience_id WHERE p.public_key=? AND p.enabled=1 AND c.status='sent' AND c.deleted_at IS NULL",[$key])->fetch_assoc();
if(!$publication){http_response_code(404);exit('This email is unavailable.');}
if(isset($_GET['image'])&&!$formArchive){
    if(!preg_match('~^data:(image/(?:png|jpeg|webp));base64,([a-zA-Z0-9+/=]+)$~D',$publication['image_data'],$image)){http_response_code(404);exit;}
    header('Content-Type: '.$image[1]);header('X-Content-Type-Options: nosniff');echo base64_decode($image[2],true);exit;
}
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$nonce=contentSecurityPolicyNonce();
$archive=$formArchive||isset($_GET['archive']);
if($archive){
    $archiveParam=$formArchive?'form':'archive';
    $archiveWhere="p.audience_id=? AND p.enabled=1 AND p.archive_listed=1 AND c.status='sent' AND c.deleted_at IS NULL";
    $total=(int)$conn->execute_query("SELECT COUNT(*) n FROM marketing_campaign_publications p JOIN marketing_campaigns c ON c.id=p.campaign_id AND c.audience_id=p.audience_id WHERE $archiveWhere",[$publication['audience_id']])->fetch_assoc()['n'];
    $size=audiencePageSize($_GET);
    $pages=max(1,(int)ceil($total/$size));
    $page=($_GET['page_size_change']??null)==='per_page' ? 1 : min($pages,\Dnr\Http\RequestInput::positiveInt($_GET,'page')??1);
    $entries=$conn->execute_query("SELECT p.public_key,p.title,c.sent_at FROM marketing_campaign_publications p JOIN marketing_campaigns c ON c.id=p.campaign_id AND c.audience_id=p.audience_id WHERE $archiveWhere ORDER BY c.sent_at DESC,p.id DESC LIMIT ? OFFSET ?",[$publication['audience_id'],$size,($page-1)*$size])->fetch_all(MYSQLI_ASSOC);
}
?><!doctype html><html lang="en">
<?php
ob_start();renderPageHead($archive?'Email Archive':$publication['title'],[
    'styles'=>['assets/css/pages/audience.min.css'],
    'scripts'=>$archive ? ['assets/js/audience-public.min.js'] : [],
]);$head=(string)ob_get_clean();
$meta='<meta property="og:type" content="article"><meta property="og:title" content="'.$h($publication['title']).'"><meta property="og:description" content="'.$h($publication['description']).'"><meta name="description" content="'.$h($publication['description']).'">';
try{$publicBase=currentAccountPublicUrl();}catch(InvalidArgumentException){$publicBase='';}
if($publicBase!==''&&!$archive){$meta.='<meta property="og:url" content="'.$h($publicBase.'/audience_campaign_public.php?key='.$key).'">';if($publication['image_data']!=='')$meta.='<meta property="og:image" content="'.$h($publicBase.'/audience_campaign_public.php?key='.$key.'&image=1').'">';}
echo str_replace('</head>',$meta.'</head>',$head);
?>
<body class="audience-app campaign-public"><main>
<?php if($archive): ?>
    <h1>Email Archive</h1>
    <?php foreach($entries as $item): ?>
        <article><time><?= $h(substr($item['sent_at']??'',0,10)) ?></time><h2><a href="?key=<?= $h($item['public_key']) ?>"><?= $h($item['title']) ?></a></h2></article>
    <?php endforeach; ?>
    <?php if(!$entries): ?><p>No published emails in this archive.</p><?php endif; ?>
    <?php audiencePagination([
        'total'=>$total, 'page'=>$page, 'size'=>$size, 'label'=>'Archive Pages',
        'params'=>[$archiveParam=>$key],
        'url'=>static fn(array $params)=>'audience_campaign_public.php?'.http_build_query($params),
    ]); ?>
<?php else: ?><header><h1><?= $h($publication['title']) ?></h1><a href="?archive=<?= $h($key) ?>">Past Emails</a></header><p><?= $h($publication['description']) ?></p><iframe title="Email Browser Version" sandbox="" referrerpolicy="no-referrer" srcdoc="<?= $h(audienceDesignPreviewSource($publication['html'],$nonce)) ?>"></iframe><p class="audience-help">To manage your subscription, use the links in the email you received.</p><?php endif; ?>
</main></body></html>

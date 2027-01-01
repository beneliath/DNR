<?php
declare(strict_types=1);
// Actual designer template with synthetic content and no database, AI, or email.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_store.php';
if (($argv[1] ?? '') === 'render-links') {
    // Round-trip a saved block through the preview and the actual tracked delivery renderer.
    $block=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $design=audienceDesign(['schema'=>1,'rows'=>[['columns'=>[[$block]]]]]);
    $snapshot=['base'=>'https://public.example/a/community','tracking_key'=>str_repeat('b',64),'type'=>'regular',
        'identity'=>['LIST:COMPANY'=>'Community','LIST:ADDRESS'=>'123 Fixture Street'],
        'draft'=>['subject'=>'News','from_name'=>'Community','from_email'=>'sender@example.test',
            'tracking'=>['clicks'=>true],'design'=>$design]];
    $message=audienceDispatchRenderer($snapshot)(['EMAIL'=>'reader@example.test'],str_repeat('a',64),'<fixture@example.test>');
    echo json_encode(['preview'=>audienceDesignPreviewHtml($design,'previewnonce123'),'html'=>$message['html'],'text'=>$message['text']],JSON_THROW_ON_ERROR);
    exit;
}
$_SESSION=['user_id'=>11,'username'=>'order-fixture','role'=>'admin','_csrf_token'=>'fixture-token'];
$canManage=true;
$_SERVER['PHP_SELF']='audience.php';
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$url=static fn(array $params=[])=>'audience.php?'.http_build_query($params);
$themeKey='designer-order-fixture';$kind='template';$record=['id'=>7,'name'=>'Ordering example','version'=>1];$csrf=csrfInput();
$starters=audienceDesignStarters();$design=$starters['blank']['design'];$design['rows']=[];
foreach(['Alpha','Bravo','Charlie']as$i=>$name){
    $blocks=[];foreach(['first','second']as$j=>$text)$blocks[]=['id'=>'block-'.$i.'-'.$j,'type'=>'text','text'=>$name.' '.$text,'padding'=>20];
    $design['rows'][]=['id'=>'section-'.$i,'name'=>$name,'columns'=>[$blocks]];
}
if (($argv[1] ?? '') === 'links') {
    $href='https://example.org/books?edition=1&amp;ref='.str_repeat('a',460);
    $design['rows'][0]['columns'][0][0]['styles']=['background'=>'#102030','color'=>'#ffffff'];
    $design['rows'][0]['columns'][0][0]['html']='<p>Read <a href="'.$href.'"><em>Our</em></a><a href="'.$href.'"><em> </em></a>'
        .'<a href="'.$href.'"><strong style="color:#335577">latest book</strong></a> or <a href="'.$href.'">order here</a>.</p>';
    $png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAGAAAABICAIAAACGBWc0AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAK0lEQVR4nO3BAQ0AAADCoPdPbQ43oAAAAAAAAAAAAAAAAAAAAAAAAAAAPgxRSAABHLYB8AAAAABJRU5ErkJggg==';
    $design['rows'][0]['columns'][0][1]['html']='<p><a href="'.$href.'"><img src="'.$png.'" width="96" alt="Book cover" align="left"></a>Read the book</p>';
    $photo=['image'=>$png,'url'=>'https://example.org/photo','alt'=>'Photo'];
    $design['rows'][1]['columns'][0]=[
        ['id'=>'photo','type'=>'image']+$photo,
        ['id'=>'gallery','type'=>'image-group','images'=>[$photo,['url'=>'https://example.org/map','alt'=>'Map']+$photo]],
    ];
}
$design=audienceDesign($design);
$designerConfig=['design'=>$design,'version'=>1,'nonce'=>'fixture-nonce','endpoint'=>'audience.php','exit'=>'audience.php?view=templates','starters'=>$starters,'saved'=>[],'mergeTags'=>[],'dynamicFields'=>[],'recoveryKey'=>'order-fixture','kind'=>'template','canSend'=>false,'brandLogos'=>(object)[],'brandFont'=>[]];
if (($argv[1] ?? '') === 'links') {
    $designerConfig['mergeTags']=['FNAME'=>'First Name','LANG'=>'Preferred Language'];
    $designerConfig['brandFont']=['name'=>'Ubuntu Light','data'=>'fixture'];
}
$aiConfig=['enabled'=>false];
echo '<!doctype html><html lang="en">';
renderPageHead('Order fixture',['styles'=>['assets/css/pages/audience.min.css','assets/css/pages/audience-designer.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-designer.min.js']]);
require __DIR__.'/../../src/templates/audience/designer.php';
echo '</html>';

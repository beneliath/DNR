<?php
declare(strict_types=1);
require_once (getenv('DNR_TEST_SOURCE_DIR') ?: __DIR__.'/../src').'/audience_subsplash_client.php';
function subsplashExpect(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function subsplashReject(callable $operation): void {
    try { $operation(); } catch (SubsplashException|InvalidArgumentException) { return; }
    throw new RuntimeException('Expected Subsplash validation rejection.');
}
function subsplashFixtureId(int $n): string { return sprintf('00000000-0000-4000-8000-%012d',$n); }
function subsplashFixtureGift(int $n, int $profile = 1): array {
    return ['id'=>subsplashFixtureId($n),'org_key'=>'TEST0001','status'=>'paid','auth_date'=>'2026-11-01T12:00:00-06:00',
        'total_amount'=>['value'=>12345,'currency'=>'USD'],'total_fee'=>['value'=>345,'currency'=>'USD'],
        '_embedded'=>['profile'=>['id'=>subsplashFixtureId($profile)],'refunds'=>[]]];
}
$gift = subsplashFixtureGift(1);
$parsed = subsplashGift($gift,'TEST0001');
subsplashExpect($parsed['amount']==='120.00' && $parsed['donated_at']==='2026-11-01 18:00:00.000000','Exact minor-unit net amounts and UTC dates.');
foreach (['pending','transfer pending','transfer_pending','failed','refunded','partial refund','disputed','deleted'] as $status) subsplashExpect(subsplashGift(array_replace($gift,['status'=>$status]),'TEST0001')['amount']===null,'Only settled gifts count.');
$refunded=$gift; $refunded['_embedded']['refunds']=[['id'=>subsplashFixtureId(9),'amount'=>100]];
subsplashExpect(subsplashGift($refunded,'TEST0001')['amount']===null,'Paid gifts with refunds must also be excluded.');
subsplashReject(fn()=>subsplashGift($gift,'OTHERORG'));
subsplashReject(fn()=>subsplashGift(array_replace($gift,['status'=>'new-status']),'TEST0001'));
$bad=$gift;$bad['total_amount']['value']=1.2;subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));
$bad=$gift;unset($bad['_embedded']['refunds']);subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));
$bad=$gift;$bad['auth_date']='2026-11-01 12:00:00';subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));
$foreign=$gift;$foreign['total_amount']['currency']='CAD';subsplashExpect(subsplashGift($foreign,'TEST0001')['amount']===null,'No implicit FX conversion.');
foreach ([[],['_embedded'=>['donations'=>[]]],['_embedded'=>['donations'=>[]],'total'=>1,'count'=>1]] as $bad) subsplashReject(fn()=>subsplashCollection($bad,'donations'));
$secret=bin2hex(random_bytes(32));$calls=[];
$transport=static function(string $url,?string $body,array $headers)use(&$calls,$secret):array {
    $calls[]=[$url,$body,$headers];
    subsplashExpect(!str_contains($url,$secret),'Secrets never enter URLs.');
    if ($body!==null) {
        subsplashExpect($url==='https://api.subsplash.com/tokens/v1/token','Use documented token gateway.');
        parse_str($body,$form);subsplashExpect($form['client_secret']===$secret && $form['grant_type']==='client_credentials','OAuth credentials supplied only in POST.');
        return ['status'=>200,'body'=>json_encode(['access_token'=>'fixture-token','expires_in'=>3600])];
    }
    return ['status'=>200,'body'=>'{"_embedded":{"donations":[]},"total":0,"count":0}'];
};
$client=new SubsplashClient(subsplashFixtureId(50),['secret'=>$secret],$transport);
$client->get('/donations/v1/donations',['filter[org_key]'=>'TEST0001']);$client->get('/donations/v1/donations',[]);
subsplashExpect(count($calls)===3,'Reuse unexpired tokens.');
$client=new SubsplashClient(subsplashFixtureId(50),['secret'=>$secret],fn()=>['status'=>403,'body'=>$secret]);
try {$client->get('/people/v1/profiles',[]);throw new LogicException('Expected denied access.');}catch(SubsplashException $e){subsplashExpect(!str_contains($e->getMessage(),$secret),'API error bodies never leak secrets.');}
$client=new SubsplashClient(subsplashFixtureId(50),['secret'=>$secret],fn()=>['status'=>429,'body'=>'','retry_after'=>1200]);
try {$client->get('/people/v1/profiles',[]);throw new LogicException('Expected rate limit.');}catch(SubsplashException $e){subsplashExpect($e->retryAfter===1200,'Respect Retry-After.');}
echo "Subsplash API normalization, authentication, pagination and secret handling passed.\n";

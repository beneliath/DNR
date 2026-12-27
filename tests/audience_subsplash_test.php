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
        '_embedded'=>['profile'=>['id'=>subsplashFixtureId($profile)]]];
}
$gift = subsplashFixtureGift(1);
$foreignOwner = $gift;
$foreignOwner['_embedded']['profile']['org_key'] = 'TEST0002';
subsplashReject(fn()=>subsplashGift($foreignOwner,'TEST0001'));
$parsed = subsplashGift($gift,'TEST0001');
subsplashExpect($parsed['payment_method']===null,'Missing payment methods remain unclassified.');
foreach (['Visa','MasterCard','American Express','Discover','JCB','Diners Club','card'] as $brand) {
    $card=$gift;
    $card['_embedded']['instrument']=['type'=>$brand,'last_four'=>'4242','id'=>subsplashFixtureId(51)];
    subsplashExpect(subsplashGift($card,'TEST0001')===array_replace($parsed,['payment_method'=>'card']),
        'Only the category is retained for an embedded card instrument.');
}
foreach ([' ACH '=>'ach','Cash'=>'cash','Check'=>'check','QCD'=>'other','Cash equivalent'=>'other','Other'=>'other'] as $type=>$category) {
    subsplashExpect(subsplashGift(['instrument_type'=>$type]+$gift,'TEST0001')['payment_method']===$category,
        'Group the reported payment method for '.$type);
}
subsplashExpect(subsplashPaymentMethod(['instrument_type'=>[],'_embedded'=>['instrument'=>['type'=>'']]])===null,
    'Malformed optional payment details do not imply a method.');
$anonymous=$gift;
unset($anonymous['_embedded']['profile']);
subsplashExpect(subsplashGift($anonymous,'TEST0001')===array_replace($parsed,['profile_id'=>null]),
    'Settled gifts without a profile retain their financial details without creating an identity.');
subsplashExpect($parsed['amount']==='120.00' && $parsed['donated_at']==='2026-11-01 18:00:00.000000','Exact minor-unit net amounts and UTC dates.');
foreach (['batched','transfer pending','transfer_pending'] as $status) {
    subsplashExpect(subsplashGift(array_replace($gift,['status'=>$status]),'TEST0001')===array_replace($parsed,['status'=>$status]),
        'Processed gifts keep the original ID, donation date, net, fees and donor regardless of transfer status.');
}
foreach (['pending','failed','refunded','partial refund','disputed','deleted'] as $status) subsplashExpect(subsplashGift(array_replace($gift,['status'=>$status]),'TEST0001')['amount']===null,'Unprocessed and reversed gifts must not count.');
$refunded=$gift; $refunded['_embedded']['refunds']=[['id'=>subsplashFixtureId(9),'amount'=>100]];
$pendingAch = ['status'=>'pending','instrument_type'=>' ACH '];
$pendingGift = subsplashGift($pendingAch+$gift,'TEST0001');
subsplashExpect($pendingGift===array_replace($parsed,['status'=>'pending','payment_method'=>'ach','amount'=>null]),
    'Pending ACH retains the date, donor and exact dashboard cents without a posted amount.');
foreach (['Visa','unknown',null] as $method) {
    $otherPending = subsplashGift(['status'=>'pending','instrument_type'=>$method]+$gift,'TEST0001');
    subsplashExpect(!isset($otherPending['gross_cents']) && $otherPending['donated_at']===null,
        'A pending payment must be explicitly identified as ACH.');
}
foreach ([$pendingAch+$refunded, ['status'=>'failed','instrument_type'=>'ACH']+$gift,
    $pendingAch+['total_amount'=>['value'=>345,'currency'=>'USD']]+$gift,
    $pendingAch+['total_amount'=>['value'=>10000,'currency'=>'CAD']]+$gift] as $excluded) {
    subsplashExpect(!isset(subsplashGift($excluded,'TEST0001')['gross_cents']),
        'Failed, refunded, zero-net and non-USD payments never enter provisional giving.');
}
subsplashExpect(subsplashGift($refunded,'TEST0001')['amount']===null,'Paid gifts with refunds must also be excluded.');
subsplashExpect(subsplashGift(array_replace($refunded,['status'=>'transfer pending']),'TEST0001')['amount']===null,'Transfer Pending gifts with refunds must also be excluded.');
subsplashReject(fn()=>subsplashGift($gift,'OTHERORG'));
subsplashReject(fn()=>subsplashGift(array_replace($gift,['status'=>'new-status']),'TEST0001'));
$bad=$gift;$bad['total_amount']['value']=1.2;subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));
$empty=$gift;$empty['_embedded']['refunds']=[];subsplashExpect(subsplashGift($empty,'TEST0001')===$parsed,'Absent and explicitly empty refund lists both represent an unrefunded gift.');
foreach([null,'',false,['id'=>subsplashFixtureId(9)]] as $invalid){$bad=$gift;$bad['_embedded']['refunds']=$invalid;subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));}
$bad=$gift;$bad['auth_date']='2026-11-01 12:00:00';subsplashReject(fn()=>subsplashGift($bad,'TEST0001'));
$profile=['org_key'=>'TEST0001','phone'=>'2535550100','phone_number'=>['country'=>['calling_code'=>'+1'],'significant'=>'2535550101'],
    '_embedded'=>['address'=>['org_key'=>'TEST0001','street'=>"123 Example Street\nSuite 2",'city'=>'Example City','state'=>'TN','postal_code'=>'37024','country'=>'US']]];
$details=subsplashProfileDetails($profile);
$normalized=subsplashProfileData($profile+['first_name'=>'  Léa ','last_name'=>'Jones','email'=>'  Test@EXAMPLE.invalid ']);
subsplashExpect($normalized===['email'=>'test@example.invalid','first_name'=>'Léa','last_name'=>'Jones']+$details,
    'Normalize valid profile fields before matching and comparing.');
foreach ([[],true,"invalid\nname",str_repeat('x',101)] as $badName) {
    $data=subsplashProfileData(['first_name'=>$badName,'last_name'=>'Kept','email'=>['invalid']]);
    subsplashExpect($data['first_name']==='' && $data['last_name']==='Kept' && $data['email']==='',
        'Malformed provider fields are ignored individually.');
}
subsplashExpect($details['phone']==='+12535550101' && $details['address']['address1']==='123 Example Street' && $details['address']['address2']==='Suite 2','Copy expanded mailing addresses and prefer phone numbers with their country calling code.');
subsplashExpect(subsplashProfileDetails(['phone'=>'2535550100'])['phone']==='2535550100','Keep a valid legacy phone exactly as supplied without guessing a country.');
subsplashExpect(subsplashProfileDetails([])===['address'=>null,'phone'=>''],'Missing optional contact details remain empty.');
$profile['_embedded']['address']['deleted_at']='2026-01-01';subsplashExpect(subsplashProfileDetails($profile)['address']===null,'Deleted mailing addresses are not copied.');
unset($profile['_embedded']['address']['deleted_at']);$profile['_embedded']['address']['org_key']='OTHERORG';subsplashExpect(subsplashProfileDetails($profile)['address']===null,'Do not copy an embedded address from another organization.');
subsplashExpect(subsplashProfileDetails(['phone'=>['invalid'],'phone_number'=>'invalid','_embedded'=>['address'=>['street'=>['invalid']]]])===['address'=>null,'phone'=>''],'Malformed optional contact details do not fail a valid donation sync.');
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

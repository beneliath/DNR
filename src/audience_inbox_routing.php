<?php
declare(strict_types=1);

/** Only the configured correspondence owner can replace a MessageMonkey reply address. */
function audienceInboxReplyAddress(string $from, string $route): string
{
    $address = protonCorrespondenceRecipient();
    return $address !== null && $address !== '' && strtolower(trim($from)) === $address ? $address : $route;
}

/** SES replaces the local Message-ID. The recipient replies to the delivered ID. */
function audienceSesReplyId(string $id, string $region): string
{
    if (!preg_match('/\A[a-zA-Z0-9-]{1,256}\z/D', $id) || !preg_match('/\A[a-z0-9-]{1,40}\z/D', $region)) return '';
    return '<'.$id.'@'.$region.'.amazonses.com>';
}

/** A unique thread reference for Proton's filter. It conveys no routing authority. */
function audienceInboxReplyReference(string $messageId): string
{
    return '<'.substr(hash('sha256', $messageId), 0, 40).'@replies.message-monkey.invalid>';
}

/** A signed plus-address selects an Account, never a sender/name/database parameter. */
function audienceInboxAddress(string $gateway,string $account,int $route,string $secret):string
{
    $gateway=strtolower(trim($gateway));
    if(!filter_var($gateway,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Configure the existing inbound gateway before connecting Inbox email replies.');
    [$local,$domain]=explode('@',$gateway,2);
    $local=explode('+',$local,2)[0].'+mm.'.substr(hash('sha256',$account),0,12).'.'.$route.'.'.bin2hex(base64_decode(strtr(accountMailMarkerTag($account,'M',$route,$secret),'-_','+/').'==',true));
    if(strlen($local)>64)throw new InvalidArgumentException('The inbound gateway address is too long for signed Inbox routing.');
    return $local.'@'.$domain;
}

/** Match the full signed recipient at receipt time, never just a marker in the subject or body. */
function audienceInboxHasRouteRecipient(array $message, int $routeId): bool
{
    require_once __DIR__.'/moed/inbound/parsing.php';
    $address = audienceInboxAddress($message['gateway_address'], currentAccountKey(), $routeId, accountMailSigningKey());
    return in_array($address, inboundEmailDecodeAddressList($message['to_addresses']), true)
        || in_array($address, inboundEmailDecodeAddressList($message['cc_addresses']), true);
}

/** Resolve only Inbox-shaped addresses; malformed capabilities force ordinary mail review. */
function audienceInboxAddressMarkers(array $message,callable $accountForDigest):string
{
    $text='';
    foreach(['to_addresses','cc_addresses']as$field){
        $addresses=$message[$field]??[];
        if(is_string($addresses))$addresses=json_decode($addresses,true)??[];
        if(!is_array($addresses)||count($addresses)>50)return "\n[MOED@invalid]";
        foreach($addresses as$address){
            if(!is_string($address))continue;
            if(!str_contains(strtolower($address),'+mm.'))continue;
            $address=strtolower($address);
            if(!preg_match('/\A[^@+]{1,64}\+mm\.([a-f0-9]{12})\.([1-9][0-9]{0,9})\.([a-f0-9]{32})@[^@\s]{1,253}\z/D',$address,$m)||(int)$m[2]>2147483647)return "\n[MOED@invalid]";
            $account=$accountForDigest($m[1]);
            if(!is_string($account)||!preg_match('/\A[a-z][a-z0-9-]{2,63}\z/D',$account))return "\n[MOED@invalid]";
            $text.="\n[MOED@".$account.'#M'.$m[2].'.'.rtrim(strtr(base64_encode(hex2bin($m[3])),'+/','-_'),'=').']';
        }
    }
    return $text;
}

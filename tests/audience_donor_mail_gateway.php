<?php
declare(strict_types=1);
if (getenv('DNR_INTEGRATION_TEST')!=='1' || getenv('DNR_INTEGRATION_TARGET')!=='disposable') exit("Disposable suite required.\n");
// Second connection in the real correspondence worker. Fail on a broad search, a body read
// for an unrelated address, any write to the mailbox, or replay after UIDVALIDITY changes.
$socket = stream_socket_accept($server, 10);
if (!$socket) throw new RuntimeException('Donor worker did not connect.');
stream_set_timeout($socket, 5);
fwrite($socket, "* OK synthetic donor mailbox\r\n");
$transcript = [['LOGIN "'.$owner.'" "fixture-only"', '']];
if ($pass==='original') {
    $expect(fgets($socket)==="DNR00001 ".$transcript[0][0]."\r\n", 'Donor login uses separate credentials');
    fwrite($socket, "DNR00001 NO login rejected by fixture\r\n");
    $expect(fgets($socket)==="DNR00002 LOGOUT\r\n", 'Failed donor login stops before opening any folder');
    fwrite($socket, "* BYE\r\nDNR00002 OK done\r\n");
    fclose($socket);
    return;
}
$outgoingDonor = [
    1=>$make('donor-sent', $sender, 'internal', "Date: Wed, 17 Jan 2024 10:00:00 -0600\r\n", $alias),
    $make('donor-private', $sender, 'internal', '', $owner),
    $make('donor-substring', $sender, 'internal', '', 'other'.$alias),
    $make('donor-unmatched-sent', 'nobody@example.test', 'internal', '', $alias),
    $make('donor-group', $sender, 'internal', "Bcc: someone@example.test\r\n", $alias),
    $make('donor-duplicate', $sender, 'internal', "From: $owner\r\n", $alias),
];
$incomingDonor = [
    1=>$make('donor-reply', $alias, 'dmarc', "In-Reply-To: <gateway-donor-sent@example.test>\r\n", $sender),
    $make('donor-review', $alias, 'internal', '', 'new-donor@example.test'),
    $make('donor-unverified', $alias, 'unverified', '', $sender),
    $make('donor-private-reply', $owner, 'dmarc', '', $sender),
    $make('donor-extra', $alias.', '.$owner, 'dmarc', '', $sender),
    $make('donor-auto', $alias, 'dmarc', "Auto-Submitted: auto-replied\r\n", $sender),
    $make('donor-mismatch', $alias, 'dmarc', '', $sender),
    $make('donor-resent', $alias, 'dmarc', "Resent-To: $owner\r\n", $sender),
];
// A filed reply and a new sender exist only in All Mail. Copies of Inbox messages
// have different UIDs and must not trigger a second body fetch or review item.
$allMail = [
    1=>$make('donor-filed', $alias, 'dmarc', "In-Reply-To: <gateway-donor-sent@example.test>\r\n", $sender),
    $incomingDonor[1],
    $make('donor-recipient-substring', 'other'.$alias, 'internal', '', $sender),
    $incomingDonor[2],
    $make('donor-filed-review', $alias, 'internal', '', 'unknown-filed@example.test'),
    $incomingDonor[4],
    $incomingDonor[5],
];
if ($pass!=='unlabeled') {
    $incomingDonor[] = $make('donor-new', $alias, 'internal', '', $sender);
    $allMail[] = $make('donor-filed-new', $alias, 'internal', '', $sender);
}
foreach (['Sent'=>$outgoingDonor, 'INBOX'=>$incomingDonor, 'All Mail'=>$allMail] as $folder=>$candidates) {
    $in = $folder!=='Sent';
    $bodyUids = match ($folder) {
        'Sent' => [1],
        'INBOX' => [1,2,3,9],
        'All Mail' => [1,5,8],
    };
    $total = count($candidates);
    $generation = $pass==='reindexed' ? 52 : 51;
    $transcript[] = ['LIST "" "'.$folder.'"', "* LIST (\\HasNoChildren) \"/\" \"$folder\"\r\n"];
    $transcript[] = ['EXAMINE "'.$folder.'"', "* $total EXISTS\r\n* OK [UIDVALIDITY $generation] valid\r\n* OK [UIDNEXT ".($total+1)."] next\r\n"];
    if ($pass==='repeat' && !$in) continue;
    if ($pass==='repeat') $candidates = [$total=>$candidates[$total]];
    $range = array_key_first($candidates).':'.$total;
    $transcript[] = ['UID SEARCH UID '.$range.($in?' TO "':' FROM "').$alias.'"', '* SEARCH '.implode(' ',array_keys($candidates))."\r\n"];
    $section = substr($in ? $replyFields : $fields, 0, -1).' RESENT-FROM RESENT-TO RESENT-CC RESENT-BCC RESENT-SENDER RESENT-DATE RESENT-MESSAGE-ID)';
    foreach ($candidates as $uid=>$raw) {
        preg_match_all('/^(?:From|To|Cc|Bcc|Message-ID|In-Reply-To|References|Resent-To|Auto-Submitted|X-Dnr-Sender-Authentication):[^\r\n]*/mi',$raw,$headers);
        $transcript[] = ["UID FETCH $uid (UID BODY.PEEK[$section])",$fetch($uid,$section,implode("\r\n",$headers[0])."\r\n\r\n")];
        $mismatch = $folder==='INBOX' && $uid===7;
        if ($mismatch) $raw = str_replace("To: $alias", "To: $owner", $raw);
        if ($mismatch || ($pass!=='reindexed' && in_array($uid, $bodyUids, true))) {
            $transcript[] = ["UID FETCH $uid (UID RFC822.SIZE BODY.PEEK[])", $fetch($uid,'',$raw)];
        }
    }
}
$transcript[] = ['LOGOUT',"* BYE\r\n"];
foreach ($transcript as $step=>[$expectedCommand,$response]) {
    $line = fgets($socket);
    $expect(is_string($line) && preg_match('/^(DNR\d+) (.*)\r\n$/D',$line,$parts) && $parts[2]===$expectedCommand,
        "Donor worker $pass, unexpected IMAP request at step $step");
    fwrite($socket, $response.$parts[1]." OK done\r\n");
}
fclose($socket);

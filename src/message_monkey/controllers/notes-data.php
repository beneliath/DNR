<?php
declare(strict_types=1);

$noteSearch='';
try {
    $noteSearch=audienceText($_GET,'note_search',200);
} catch (InvalidArgumentException $exception) {
    $error=$exception->getMessage();
}
$noteOrder=\Dnr\Http\RequestInput::enum($_GET,'note_order',['newest','oldest'],'newest');
$noteDirection=$noteOrder==='oldest'?'ASC':'DESC';
$noteWhere='c.audience_id=? AND c.deleted_at IS NULL';
$noteParams=[$audienceId];
if($noteSearch!==''){
    $noteWhere.=' AND (LOCATE(?,n.body)>0 OR LOCATE(?,n.actor_label)>0 OR LOCATE(?,c.email)>0 OR LOCATE(?,CONCAT_WS(\' \',c.first_name,c.last_name))>0)';
    array_push($noteParams,$noteSearch,$noteSearch,$noteSearch,$noteSearch);
}
$noteFrom='FROM marketing_notes n INNER JOIN marketing_contacts c ON c.id=n.contact_id';
$noteTotal=(int)$store->one("SELECT COUNT(*) total $noteFrom WHERE $noteWhere",$noteParams)['total'];
$notePage=max(1,min(max(1,(int)ceil($noteTotal/$pageSize)),\Dnr\Http\RequestInput::positiveInt($_GET,'page')??1));
$noteRows=$store->all("SELECT n.id,n.contact_id,n.actor_label,n.body,n.created_at,n.version,c.first_name,c.last_name,c.email,c.is_archived
    $noteFrom WHERE $noteWhere ORDER BY n.created_at $noteDirection,n.id $noteDirection LIMIT ? OFFSET ?",
    [...$noteParams,$pageSize,($notePage-1)*$pageSize]);
$noteQuery=['view'=>'notes','note_search'=>$noteSearch,'note_order'=>$noteOrder,'per_page'=>$pageSize];

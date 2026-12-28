<?php

declare(strict_types=1);
require_once __DIR__.'/../../audience_export_jobs.php';

/** Contacts, definitions, and transfer screens after the shared authentication/access gates. */
function renderAudienceContactsWorkspace(
    AudienceStore $store, array $audience, string $view, int $id, string $message,
    string $error, bool $canManage, bool $canDelete, string $displayName, int $actor
): void {
    $db = $store->db;
    $audienceId = $store->audienceId;
    $canExport = $canManage;
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $url = static fn(array $params = []): string => 'audience.php' . ($params ? '?' . http_build_query($params) : '');
    $redirect = $url(['view' => $view]);
// Only the management tables display membership totals. Filters need just the definitions.
$tags=$store->tags(true,$view==='tags',withArchivedCounts:$view==='tags');
$groups=$store->groups(true,$view==='groups');
$fields=$store->fields();
$catalog = $store->catalogForDefinitions($fields, $tags, $groups);
// A shared Connections link must not disclose correspondence membership to reviewers.
if (!$canManage && $view==='contacts') unset($catalog['giving:thank_you'], $catalog['giving:unthanked']);
$definitionArchiveAvailable=$store->definitionArchiveAvailable();
$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);$segment=null;
try{
    $filters=audienceListFilters($isPost?$_POST:$_GET);
    if(!empty($_GET['tag'])){foreach($tags as$tag)if($tag['name']===audienceText($_GET,'tag'))$filters['tags'][]=(int)$tag['id'];}
    $rulesText=audienceText($isPost?$_POST:$_GET,'rules',50000);if($rulesText!=='')$rules=audienceJson($rulesText);
    $segmentId=\Dnr\Http\RequestInput::positiveInt($_GET,'segment')??0;
    if($segmentId){$segment=$store->one('SELECT * FROM marketing_segments WHERE id=? AND audience_id=?',[$segmentId,$audienceId]);if(!$segment)throw new InvalidArgumentException('That segment is unavailable.');if($rulesText==='')$rules=audienceLegacyRules(audienceJson($segment['filters_json']),$tags);}
    audienceCompileRules(audienceActiveRules($filters,$rules),$catalog);
}catch(InvalidArgumentException $e){$error=$e->getMessage();$rules=['match'=>'all','rules'=>[]];$filters=audienceListFilters([]);}

if($isPost){
    requireValidCsrfToken();if(!$canManage){http_response_code(403);exit('You do not have permission to manage Audience.');}
    try{
        if(isset($_POST['audience'])&&(string)$_POST['audience']!=='1')throw new InvalidArgumentException('Audience has been consolidated. Reload this page before saving.');
        $action=audienceText($_POST,'action');$version=\Dnr\Http\RequestInput::positiveInt($_POST,'version')??0;
        $protectedViews=['delete_tag'=>'tags','delete_segment'=>'segments','delete_group'=>'groups','delete_field'=>'fields','undo_import'=>'job','delete_export_history'=>'jobs','delete_donation'=>'contact'];
        $protectedView=$protectedViews[$action]??null;
        if($action==='resume_job'){
            $resumeJob=$store->job($id);
            if($resumeJob['job_type']==='bulk'&&($resumeJob['params']['action']??'')==='delete')$protectedView='job';
        }
        if($action==='archive_definition')$protectedView=match(audienceText($_POST,'kind')){'tag'=>'tags','segment'=>'segments','group'=>'groups',default=>throw new InvalidArgumentException('Choose a tag, segment, or group.')};
        if(in_array($action,['person_action','bulk'],true)&&audienceText($_POST,'operation')==='delete')$protectedView=$action==='person_action'?'contact':'contacts';
        if($action==='delete_selected_definitions'&&in_array(audienceText($_POST,'kind'),['tags','segments'],true))$protectedView=audienceText($_POST,'kind');
        if($action==='save_group'&&$id){
            $oldOptions=$store->all('SELECT o.id FROM marketing_group_options o JOIN marketing_group_categories g ON g.id=o.category_id WHERE g.id=? AND g.audience_id=?',[$id,$audienceId]);
            $keptOptions=[];foreach(is_array($_POST['options']??null)?$_POST['options']:[]as$option)if(is_array($option)&&is_string($option['name']??null)&&trim($option['name'])!=='')$keptOptions[]=(int)($option['id']??0);
            if(array_diff(array_map('intval',array_column($oldOptions,'id')),$keptOptions))$protectedView='groups';
        }
        if($protectedView!==null){
            if(!$canDelete){http_response_code(403);exit('This operation requires an administrator and Admin Unlock.');}
            $return=['view'=>$protectedView];if(in_array($action,['undo_import','resume_job'],true))$return['id']=$id;if($action==='delete_export_history')$return['kind']='export';
            if($action==='person_action')$return['id']=$id;
            if($action==='delete_donation'){$return['id']=$id;$return['tab']='giving';}
            requireRecentAdminElevation($url($return));
        }
        if($error!=='')throw new InvalidArgumentException($error);
        switch($action){
            case 'save_person':
                $old=$id?$store->person($id):null;$status=audienceText($_POST,'email_status');
                if(in_array($status,['pending','cleaned'],true)&&(!$old||$old['email_status']!==$status))throw new InvalidArgumentException('Pending and cleaned states are set by confirmation and delivery events.');
                $id=$store->savePerson($_POST,$id,$version);$redirect=$url(['view'=>'contact','id'=>$id]);$message='Connection saved.';break;
            case 'save_profile_section':
                $section=audienceText($_POST,'section');$store->saveProfileSection($id,$version,$section,$_POST,$canManage);
                $redirect=$url(['view'=>'contact','id'=>$id,'tab'=>$section==='settings'?'settings':'overview']);$message='Changes saved.';break;
            case 'keep_address_cleaned':
                $store->keepAddressCleaned($id,$version,\Dnr\Http\RequestInput::positiveInt($_POST,'cleaning_id')??0);
                $redirect=$url(['archived'=>'0','status'=>['cleaned']]);$message='Review complete. The address remains cleaned.';break;
            case 'person_action':
                $operation=audienceText($_POST,'operation');if($operation==='delete'&&(!$canDelete||audienceText($_POST,'confirm_text')!=='DELETE'))throw new InvalidArgumentException('An administrator must type DELETE to permanently remove a connection.');
                $store->mutatePerson($id,$version,$operation,$_POST);$redirect=$operation==='delete'?$url():$url(['view'=>'contact','id'=>$id]);$message=$operation==='delete'?'Connection permanently removed.':'Connection updated.';break;
            case 'create_person_tag':
                $name=audienceText($_POST,'name');
                $store->transaction(function()use($store,$id,$version,$name){$store->person($id,true);$tagId=$store->ensureTag($name);$store->mutatePerson($id,$version,'tag',['tag_id'=>$tagId]);});
                $redirect=$url(['view'=>'contact','id'=>$id]);$message='Tag added.';break;
            case 'save_donation':
                $donation = [
                    'donated_at'=>audienceDonationTimestamp(audienceText($_POST, 'donation_date', 100), '', audienceText($_POST, 'donation_timezone', 80)),
                    'amount'=>audienceText($_POST, 'donation_amount', 50),
                ];
                $store->saveDonation($id, $donation, \Dnr\Http\RequestInput::positiveInt($_POST, 'donation_id') ?? 0, $version);
                $redirect=$url(['view'=>'contact','id'=>$id,'tab'=>'giving']);$message='Donation saved.';break;
            case 'delete_donation':
                $store->deleteDonation($id, \Dnr\Http\RequestInput::positiveInt($_POST, 'donation_id') ?? 0, $version);
                $redirect=$url(['view'=>'contact','id'=>$id,'tab'=>'giving']);$message='Donation deleted.';break;
            case 'save_note':$store->saveNote($id,audienceText($_POST,'body',10000),(int)($_POST['note_id']??0),$version);$redirect=$url(['view'=>'contact','id'=>$id,'tab'=>'notes']);$message='Note saved.';break;
            case 'delete_note':
                $store->transaction(function()use($store,$id,$version){$store->person($id,true);$store->write('DELETE FROM marketing_notes WHERE id=? AND contact_id=? AND version=?',[(int)($_POST['note_id']??0),$id,$version]);if($store->db->affected_rows!==1)throw new InvalidArgumentException('This note changed. Reload before deleting it.');$store->event($id,'note_deleted');$store->write('UPDATE marketing_contacts SET version=version+1 WHERE id=?',[$id]);});$redirect=$url(['view'=>'contact','id'=>$id,'tab'=>'notes']);$message='Note deleted.';break;
            case 'delete_selected_definitions':
                $kind=audienceText($_POST,'kind');if(!is_array($_POST['selected_ids']??null)||!is_array($_POST['versions']??null))throw new InvalidArgumentException('Select items to delete.');
                $deleted=$store->deleteSelectedDefinitions($kind,$_POST['selected_ids'],$_POST['versions']);$redirect=$url(['view'=>$kind]);$message=$deleted.' '.$kind.' deleted. Connections were kept.';break;
            case 'archive_definition':case 'restore_definition':
                $kind=audienceText($_POST,'kind');$targetView=match($kind){'tag'=>'tags','segment'=>'segments','group'=>'groups',default=>throw new InvalidArgumentException('Choose a tag, segment, or group.')};
                $archive=$action==='archive_definition';$store->setDefinitionArchived($kind,$id,$version,$archive);
                $redirect=$url(['view'=>$targetView,'definition_status'=>$archive?'active':'archived']);
                $message=ucfirst($kind).($archive?' archived. Existing assignments and saved filters were kept.':' restored.');break;
            case 'save_tag':$store->saveTag(audienceText($_POST,'name'),$id,$version);$redirect=$url(['view'=>'tags']);$message='Tag saved.';break;
            case 'delete_tag':$store->deleteTag($id,$version);$redirect=$url(['view'=>'tags']);$message='Tag deleted. Its connections were kept.';break;
            case 'save_group':$store->saveGroup($_POST,$id,$version);$redirect=$url(['view'=>'groups']);$message='Group saved.';break;
            case 'delete_group':$store->deleteGroup($id,$version);$redirect=$url(['view'=>'groups']);$message='Group deleted. Its connections were kept.';break;
            case 'save_field':$store->saveField($_POST,$id,$version);$redirect=$url(['view'=>'fields']);$message='Audience field saved.';break;
            case 'delete_field':if(!$canDelete)throw new InvalidArgumentException('Only administrators can delete fields and their values.');$store->deleteField($id,$version);$redirect=$url(['view'=>'fields']);$message='Field and its stored values removed.';break;
            case 'save_segment':$savedSegment=$store->saveSegment(audienceText($_POST,'name'),$rules,$id,$version);$redirect=($_POST['return_to']??'')==='contacts'?$url(['segment'=>$savedSegment,'archived'=>$filters['archived']]):$url(['view'=>'segments']);$message='Segment saved.';break;
            case 'delete_segment':$store->write('DELETE FROM marketing_segments WHERE id=? AND audience_id=? AND version=?',[$id,$audienceId,$version]);if($db->affected_rows!==1)throw new InvalidArgumentException('This segment changed. Reload before deleting.');$redirect=$url(['view'=>'segments']);$message='Segment deleted.';break;
            case 'rename_segment':$original=$store->one('SELECT * FROM marketing_segments WHERE id=? AND audience_id=?',[$id,$audienceId]);if(!$original)throw new InvalidArgumentException('Segment unavailable.');$store->saveSegment(audienceText($_POST,'name'),audienceLegacyRules(audienceJson($original['filters_json']),$tags),$id,$version);$redirect=$url(['view'=>'segments']);$message='Segment renamed.';break;
            case 'duplicate_segment':$original=$store->one('SELECT * FROM marketing_segments WHERE id=? AND audience_id=?',[$id,$audienceId]);if(!$original)throw new InvalidArgumentException('Segment unavailable.');$store->saveSegment(audienceText($_POST,'name'),audienceLegacyRules(audienceJson($original['filters_json']),$tags),0,0);$redirect=$url(['view'=>'segments']);$message='Segment copied.';break;
            case 'preview_segment':
                [$where,$params]=$store->where($filters,$rules);$count=(int)$store->one("SELECT COUNT(*) n FROM marketing_contacts c WHERE $where",$params)['n'];$sample=$store->all("SELECT c.id,c.email,c.first_name,c.last_name FROM marketing_contacts c WHERE $where ORDER BY c.id DESC LIMIT 10",$params);releaseApplicationSessionLock();header('Content-Type: application/json');header('Cache-Control: no-store');echo json_encode(['count'=>$count,'people'=>$sample],JSON_THROW_ON_ERROR);exit;
            case 'prepare_export':requestAudienceExportArchive($store,$id);$redirect=$url(['view'=>'job','id'=>$id]);$message='Your download is being prepared.';break;
            case 'queue_export':$id=$store->queueSelection('export','Connections export',$store->selectedWhere($_POST,$filters,$rules));$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'unsubscribe_emails':$id=$store->queueEmailUnsubscribe(audienceText($_POST,'emails',1300000));$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'bulk':
                $operation=audienceText($_POST,'operation');if(!in_array($operation,['archive','restore','subscribe','unsubscribe','tag','untag','group','ungroup','delete'],true))throw new InvalidArgumentException('Choose a bulk action.');
                if($operation==='delete'&&(!$canDelete||audienceText($_POST,'confirm_text')!=='DELETE'))throw new InvalidArgumentException('An administrator must type DELETE to permanently remove selected connections.');
                $id=$store->queueSelection('bulk',ucfirst($operation).' connections',$store->selectedWhere($_POST,$filters,$rules),[
                    'action'=>$operation,'tag_id'=>(int)($_POST['tag_id']??0),'new_tag_name'=>$_POST['new_tag_name']??null,
                    'option_id'=>(int)($_POST['option_id']??0),'consent_note'=>audienceText($_POST,'consent_note',1000),
                ]);$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'bulk_tag_paste':
                $emails=preg_split('/[\s,;]+/',audienceText($_POST,'emails',200000),-1,PREG_SPLIT_NO_EMPTY);if(!$emails)throw new InvalidArgumentException('Enter at least one email address.');$selected=[];foreach(array_unique(array_map('strtolower',$emails))as$email){if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Invalid address: '.$email);$p=$store->one('SELECT id FROM marketing_contacts WHERE audience_id=? AND email=? AND deleted_at IS NULL',[$audienceId,$email]);if(!$p)throw new InvalidArgumentException('No connection found for '.$email.'. Import new connections first.');$selected[]=(int)$p['id'];}
                $operation=audienceText($_POST,'operation');
                if(!in_array($operation,['tag','untag'],true))throw new InvalidArgumentException('Choose a tag action.');
                $id=$store->queueSelection('bulk','Bulk Tag Connections',$store->selectedWhere(['selected'=>$selected],audienceListFilters(['archived'=>'all']),['match'=>'all','rules'=>[]]),[
                    'action'=>$operation,'tag_id'=>(int)($_POST['tag_id']??0),'new_tag_name'=>$_POST['new_tag_name']??null,
                ]);$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'import_upload':
                $file=$_FILES['import_file']??null;
                if(is_array($file)&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){if($file['error']!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('The upload failed. Check the file size and try again.');if($file['size']>20*1024*1024)throw new InvalidArgumentException('Use a file of 20 MB or less.');$name=basename((string)$file['name']);$extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(!in_array($extension,['csv','txt','tsv','xlsx'],true))throw new InvalidArgumentException('Choose a CSV, TXT, TSV or XLSX file.');$parsed=$extension==='xlsx'?audienceParseXlsx($file['tmp_name']):audienceParseImport((string)file_get_contents($file['tmp_name']));}
                else{$name='Pasted connections';$parsed=audienceParseImport(audienceText($_POST,'paste',20*1024*1024));}
                $id=$store->createImport($parsed,$name);if(($_POST['suppress']??'')==='1')$store->configureImport($id,['import_status'=>'unsubscribed'],false);$redirect=$url(['view'=>'import','id'=>$id,'step'=>'organize']);break;
            case 'create_import_tag':
                $tag=$store->createImportTag($id,$_POST);releaseApplicationSessionLock();header('Content-Type: application/json');header('Cache-Control: no-store');echo json_encode(['tag'=>$tag],JSON_THROW_ON_ERROR);exit;
            case 'configure_import':$store->configureImport($id,$_POST,false);$step=audienceText($_POST,'next_step');$redirect=$url(['view'=>'import','id'=>$id,'step'=>in_array($step,['organize','tag','match','subscribe','review'],true)?$step:'review']);break;
            case 'start_import':$store->configureImport($id,$_POST,true);$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'cancel_job':$store->cancelJob($id);$redirect=$url(['view'=>'job','id'=>$id]);$message='Operation cancelled. Completed rows have been kept.';break;
            case 'undo_import':$result=$store->undoImport($id);$redirect=$url(['view'=>'job','id'=>$id]);$message=$result['undone'].' newly imported connections archived; '.$result['changed'].' subsequently changed connections kept. Existing updates were not reverted.';break;
            case 'process_job':
                // Compatibility for already-open pages. Work is owned by the CLI worker.
                $job=$store->job($id);releaseApplicationSessionLock();header('Content-Type: application/json');header('Cache-Control: no-store');echo json_encode(['accepted'=>true,'state'=>$job['state']],JSON_THROW_ON_ERROR);exit;
            case 'delete_export_history':
                if(!$canDelete){http_response_code(403);exit('Only administrators can delete export history.');}
                $deleted=$store->deleteExportHistory(is_array($_POST['export_ids']??null)?$_POST['export_ids']:[],($_POST['delete_all']??'')==='1');$redirect=$url(['view'=>'jobs','kind'=>'export']);$message=$deleted.' export history entries and saved downloads deleted. Connections were kept.';break;
            case 'resume_job':$store->resumeJob($id);$redirect=$url(['view'=>'job','id'=>$id]);break;
            case 'save_audience':
                if(!$canDelete)throw new InvalidArgumentException('Only administrators can change audience defaults.');$store->saveAudienceDefaults($_POST,$version);$redirect=$url(['view'=>'settings']);$message='Audience defaults saved.';break;
            default:throw new InvalidArgumentException('Unknown Audience action.');
        }
        $_SESSION['audience_message']=$message;header('Location: '.$redirect);exit;
    }catch(InvalidArgumentException $e){$error=$e->getMessage();if(in_array($_POST['action']??'',['preview_segment','process_job','create_import_tag'],true)){http_response_code(422);header('Content-Type: application/json');echo json_encode(['error'=>$error],JSON_THROW_ON_ERROR);exit;}}
    catch(Throwable $e){applicationLog('error','Audience operation failed',['error'=>$e->getMessage()]);$error=$e instanceof mysqli_sql_exception&&$e->getCode()===1062?'That name already exists in this audience.':'Unable to save these changes. Please reload and try again.';if(in_array($_POST['action']??'',['preview_segment','process_job','create_import_tag'],true)){http_response_code(500);header('Content-Type: application/json');echo json_encode(['error'=>$error],JSON_THROW_ON_ERROR);exit;}}
}

if(($_GET['api']??'')==='job'){
    if(!$canManage){http_response_code(403);exit;}try{$job=$store->job($id);}catch(InvalidArgumentException){http_response_code(404);exit('Operation not found.');}releaseApplicationSessionLock();header('Content-Type: application/json');header('Cache-Control: no-store');echo json_encode(array_intersect_key($job,array_flip(['id','state','total','processed','added','updated','skipped','errors','error_message','updated_at']))+['archive_state'=>$job['params']['archive_state']??''],JSON_THROW_ON_ERROR);exit;
}
if(isset($_GET['download'])){
    if(!$canExport){http_response_code(403);exit('Export requires an editor or administrator.');}
    try{$job=$store->job($id);}catch(InvalidArgumentException){http_response_code(404);exit('Operation not found.');}$errors=($_GET['download']==='errors');if(!$errors&&($job['job_type']!=='export'||$job['state']!=='complete')){http_response_code(409);exit('Wait for the export to finish.');}
    if(!$errors&&($job['params']['export_format']??'')==='mailchimp'){
        releaseApplicationSessionLock();
        header('Location: '.(audienceExportAvailable($job)?'audience_export_download.php?id='.$id:$url(['view'=>'job','id'=>$id])),true,303);
        exit;
    }
    releaseApplicationSessionLock();header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="audience-'.($errors?'import-errors':'people').'-'.$id.'.csv"');header('Cache-Control: no-store');$output=fopen('php://output','w');$last=0;$written=false;
    do{$items=$store->all('SELECT * FROM marketing_job_items WHERE job_id=? AND id>? AND state=? ORDER BY id LIMIT 500',[$id,$last,$errors?'error':'exported']);foreach($items as$item){$row=$errors?['Row'=>$item['source_row'],'Error'=>$item['error_message'],'Original values'=>json_encode(audienceJson($item['payload_json']),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]:audienceJson($item['result_json']);if(!$written){fputcsv($output,array_map('audienceCsvCell',array_keys($row)),',','"','');$written=true;}fputcsv($output,array_map(fn($v)=>audienceCsvCell((string)$v),array_values($row)),',','"','');$last=(int)$item['id'];}}while(count($items)===500);if(!$written)fputcsv($output,[$errors?'No errors':'No exported connections'],',','"','');fclose($output);exit;
}
if(($_GET['export']??'')==='person'){
    if(!$canExport){http_response_code(403);exit;}$person=$store->person($id);$data=['person'=>$store->exportPerson($person,['fields'=>$store->fields(),'tag_names'=>array_column($store->tags(),'name','id'),'group_names'=>$store->catalog()['groups']['options']]),'donations'=>$store->all('SELECT donated_at,amount,source,created_at,updated_at FROM marketing_donations WHERE contact_id=? ORDER BY donated_at,id',[$id]),'donation_currency'=>'USD','donation_timezone'=>'UTC','notes'=>$store->all('SELECT body,actor_label,created_at,updated_at FROM marketing_notes WHERE contact_id=? ORDER BY id',[$id]),'activity'=>$store->all("SELECT event_type,details_json,actor_label,created_at FROM marketing_contact_events
        WHERE contact_id=? AND event_type NOT IN ('donor_link_approved','donor_link_revoked') ORDER BY id",[$id])];releaseApplicationSessionLock();header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="audience-person-'.$id.'.json"');header('Cache-Control: no-store');echo json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;
}
if ($isPost) {
    // A submitted operation may have changed the choices or membership counts.
    $tags=$store->tags(true,$view==='tags',withArchivedCounts:$view==='tags');
    $groups=$store->groups(true,$view==='groups');
    $fields=$store->fields();
    $catalog = $store->catalogForDefinitions($fields, $tags, $groups);
}
$activeTags=array_values(array_filter($tags,static fn($tag)=>empty($tag['archived_at'])));
$activeGroups=array_values(array_filter($groups,static fn($group)=>empty($group['archived_at'])));
$segments=$store->all('SELECT * FROM marketing_segments WHERE audience_id=? ORDER BY name,id',[$audienceId]);
$pageSize=audiencePageSize($_GET);
$sortColumns=['email','first_name','last_name','all_time_giving','email_status','source','created_at','updated_at'];foreach($fields as$field)if($field['field_type']==='date')$sortColumns[]='custom:'.(int)$field['id'];
['sort'=>$sort,'direction'=>$direction]=audienceConnectionSortPreference($_GET,$sortColumns,$view==='contacts'?$actor:0);
$pageIds = $view==='contact' && $id ? [$id] : [];
if ($view === 'contacts') {
    $sources=$store->all('SELECT DISTINCT c.source,'.audienceSignupSourceExpression().' source_type FROM marketing_contacts c WHERE c.audience_id=? AND c.deleted_at IS NULL ORDER BY c.source',[$audienceId]);
    $counts = $store->connectionCounts();
    $cleanedReviews = $canManage && $counts['cleaned'] && $filters['archived']==='0'
        && (!$filters['status'] || in_array('cleaned',$filters['status'],true)) ? $store->cleanedAddressReviews() : [];
    [$where,$params] = $store->where($filters, $rules, $catalog);
    [$statusWhere,$statusParams]=$store->where(array_replace($filters,['archived'=>'all']),$rules,$catalog);
    $connectionStatusCounts=listStatusCounts($store->db,"FROM marketing_contacts c WHERE $statusWhere",$statusParams,['active'=>'c.is_archived=0','archived'=>'c.is_archived=1']);
    $total=$filters['archived']==='all'?array_sum($connectionStatusCounts):$connectionStatusCounts[$filters['archived']==='1'?'archived':'active'];
    $page = max(1,min(max(1,(int)ceil($total/$pageSize)),\Dnr\Http\RequestInput::positiveInt($_GET,'page')??1));
    $connectionOrder=audienceConnectionOrder($sort,$direction,$fields);
    $rows=$store->all("SELECT c.*,(SELECT COALESCE(SUM(d.amount),0.00) FROM marketing_donations d WHERE d.contact_id=c.id) AS all_time_giving FROM marketing_contacts c WHERE $where ORDER BY $connectionOrder LIMIT ? OFFSET ?",[...$params,$pageSize,($page-1)*$pageSize]);
    $pageIds = array_column($rows,'id');
    ['tags'=>$rowTags,'groups'=>$rowGroups]=$store->contactListRelations($pageIds);
}
$extendedGiving = $canManage && $pageIds && audienceGivingAnalyticsInstalled($db);
if ($extendedGiving) {
    require_once __DIR__.'/../../audience_giving_dashboard.php';
    $connectionBadges = givingConnectionBadges($store,$pageIds,new DateTimeImmutable('today',userDisplayTimezone()));
}
$query=$filters+['rules'=>json_encode($rules,JSON_THROW_ON_ERROR),'sort'=>$sort,'direction'=>$direction,'per_page'=>$pageSize];if($segment)$query['segment']=(int)$segment['id'];
$contact=['id'=>0,'version'=>0,'email'=>'','first_name'=>'','last_name'=>'','email_status'=>'non-subscribed','source'=>'Manual Entry','custom'=>[],'tag_ids'=>[],'group_ids'=>[],'language'=>'','timezone'=>'','is_archived'=>0,'consent_note'=>''];
$events=[];$notes=[];$interactionHistory=[];$eventTotal=0;
$tab=\Dnr\Http\RequestInput::enum($_GET,'tab',array_keys(audienceProfileTabs($canManage)),'overview');
if($view==='contact'&&$id){
    try {
        $contact=array_replace($contact,$store->person($id));
        $linkedDonor=$store->linkedDonorProfile($id);
        $cleanedReview = $canManage && $contact['email_status']==='cleaned'
            ? ($store->cleanedAddressReviews($id, pendingOnly:false)[$id] ?? null) : null;
        if ($cleanedReview && !$cleanedReview['reviewed']) {
            $reason = $store->one("SELECT details_json->>'$.bounce.diagnostic_code' AS diagnostic,
                    details_json->>'$.bounce.status' AS smtp_status
                FROM marketing_contact_events WHERE id=? AND contact_id=?",[$cleanedReview['cleaning_id'],$id]);
            $cleanedReview += $reason ?? [];
        }
        $eventFilter=audienceActivityFilters($_GET);
        $days=(int)($_GET['activity_days']??90);
        if(!in_array($days,[0,7,30,90,365],true))$days=90;
        $activityYear=(int)($_GET['activity_year']??0);
        $activityRange=audienceText($_GET,'activity_range');
        if(preg_match('/^year:([1-9][0-9]{3})$/D',$activityRange,$rangeMatch))$activityYear=(int)$rangeMatch[1];
        elseif(in_array($activityRange,['0','7','30','90','365'],true)){$days=(int)$activityRange;$activityYear=0;}
        if($activityYear<1000||$activityYear>(int)gmdate('Y'))$activityYear=0;
        $notes=$store->all('SELECT * FROM marketing_notes WHERE contact_id=? ORDER BY id DESC',[$id]);
    } catch(InvalidArgumentException $e){http_response_code(404);exit($h($e->getMessage()));}
    if ($tab === 'overview') {
        $activityDirection=\Dnr\Http\RequestInput::enum($_GET,'activity_direction',['asc','desc'],'desc');
        $profileActivity=$store->personActivity($id,$eventFilter,$days,$activityYear,$canManage,$activityDirection);
        $events=$profileActivity['rows'];$eventTotal=$profileActivity['total'];$activityYears=$profileActivity['years'];
    }
    if ($canManage) {
        $donorLetter = null;
        $letterId = \Dnr\Http\RequestInput::positiveInt($_GET, 'letter');
        if ($tab === 'correspondence' && $letterId) {
            if (isset($_GET['attachment'])) { http_response_code(404); exit('This attachment is unavailable.'); }
            $donorLetter = $store->personDonorLetter($id, $letterId);
            if (!$donorLetter) { http_response_code(404); exit('This letter is unavailable.'); }
        }
        $correspondence = $store->personCorrespondence($id,
            \Dnr\Http\RequestInput::positiveInt($_GET,'message_page') ?? 1, audiencePageSize($_GET,'message_size'),
            includeRows: $tab === 'correspondence' && !$donorLetter);
    }
    $givingSummary = $store->givingSummary($id);
    $givingManaged = subsplashGivingManaged($store);
    $givingRows = [];
    if ($tab === 'giving') {
        $givingFunds=$extendedGiving ? givingFundNames($store) : [];
        $schedules=$extendedGiving ? givingSchedules($store,$id) : ['rows'=>[]];
        $givingSize = audiencePageSize($_GET, 'giving_size');
        // Show every gift in a short history without changing the saved size on sort links.
        $givingLimit = $givingSummary['total'] <= AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT ? AUDIENCE_CONTACT_GIVING_UNPAGED_LIMIT : $givingSize;
        $givingDirection = \Dnr\Http\RequestInput::enum($_GET,'giving_direction',['asc','desc'],'desc');
        $givingOrder = $givingDirection === 'asc' ? 'ASC' : 'DESC';
        $givingPage = max(1, min((int)ceil($givingSummary['total'] / $givingLimit), (int)($_GET['giving_page'] ?? 1)));
        $activityDonation = \Dnr\Http\RequestInput::positiveInt($_GET, 'donation');
        $highlightedDonations = [];
        if ($activityDonation) {
            $matches = $store->activityDonations($id, $activityDonation, $givingManaged, $givingDirection);
            if ($matches) {
                $givingPage = 1 + intdiv((int)$matches[0]['row_num'] - 1, $givingLimit);
                $highlightedDonations = array_map('intval', array_column($matches, 'id'));
            }
        }
        $givingRows = $store->all("SELECT *,SUM(amount) OVER (ORDER BY donated_at,id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS running_total FROM marketing_donations WHERE contact_id=? ORDER BY donated_at $givingOrder,id $givingOrder LIMIT ? OFFSET ?", [$id, $givingLimit, ($givingPage - 1) * $givingLimit]);
    }
    $interactionHistory=$store->personInteractionHistory($id);
    $permissionEvent=$store->permissionEvent($id);
    $importEvent=$store->one("SELECT id,event_type,details_json,created_at FROM marketing_contact_events WHERE contact_id=? AND event_type IN ('imported','contact_imported') AND JSON_EXTRACT(details_json,'$.source_metadata') IS NOT NULL ORDER BY id DESC LIMIT 1",[$id]);
    $marketingDetails=audienceMarketingDetails($contact,$permissionEvent,$importEvent);
}
if($isPost&&$error!==''&&($_POST['action']??'')==='save_person'){$view='contact';$contact=array_replace($contact,array_intersect_key($_POST,$contact));}
$job=null;if(in_array($view,['job','import'],true)&&$id){try{$job=$store->job($id);}catch(InvalidArgumentException $e){http_response_code(404);exit($h($e->getMessage()));}}
$pageTitle=match($view){'notes'=>'Connection Notes','tags'=>'Tags','groups'=>'Groups','fields'=>'Fields and Merge Tags','segments'=>'Segments','contact'=>$id?'Connection Profile':'Add a Single Connection','settings'=>'Audience Settings','import'=>'Import Connections','jobs'=>(($_GET['kind']??'import')==='export'?'Export History':'Import History'),'job'=>$job['name']??'Operation',default=>$filters['archived']==='1'?'Archived Connections':'Connections'};
$editorRecovery=null;
if($isPost&&$error!==''){
    $recoveryDialogs=['save_tag'=>'tag-editor','save_group'=>'group-editor','save_field'=>'field-editor','save_segment'=>'segment-builder','rename_segment'=>'rename-segment','bulk_tag_paste'=>'bulk-tag','unsubscribe_emails'=>'unsubscribe-emails'];
    $failedAction=is_string($_POST['action']??null)?$_POST['action']:'';
    if(isset($recoveryDialogs[$failedAction])){
        $values=[];
        foreach(['id','version','name','display_type','label','merge_tag','field_type','position','default_value','options_text','required','is_public','tag_id','new_tag_name','operation','emails']as$key){
            if(isset($_POST[$key])&&is_scalar($_POST[$key]))$values[$key]=mb_substr((string)$_POST[$key],0,$key==='emails'?($failedAction==='unsubscribe_emails'?1300000:200000):10000);
        }
        foreach(['required','is_public']as$key)$values[$key]=$values[$key]??'0';
        if(is_array($_POST['options']??null)){
            $values['options']=[];
            foreach(array_slice($_POST['options'],0,100)as$option)if(is_array($option))$values['options'][]=['id'=>is_scalar($option['id']??null)?(int)$option['id']:0,'name'=>is_scalar($option['name']??null)?mb_substr((string)$option['name'],0,100):''];
        }
        $editorRecovery=['dialog'=>$recoveryDialogs[$failedAction],'values'=>$values,'error'=>$error];
    }
}
$csrf=csrfInput();$themeKey=currentAccountKey().':'.$actor.':'.$audienceId;
releaseApplicationSessionLock();
// Finish segment queries before sending the new page. Normal navigation keeps
// the previous page and its loading indicator visible during this work.
if ($view === 'segments') require __DIR__ . '/segments-data.php';
if ($view === 'notes') require __DIR__ . '/notes-data.php';

    $workspacePageTitle = applicationPageTitle($pageTitle);
    $workspaceHeadOptions = ['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>array_merge(['assets/js/audience.min.js'],$view==='import'?['assets/js/audience-import.min.js']:[])];
    $workspaceBodyTemplate = 'workspace';
    require dirname(__DIR__, 2) . '/templates/audience/page.php';
}

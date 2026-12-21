<?php
// Included only by the labelled disposable Audience HTTP suite.
$searchChecksBefore=$checks;
$searchTerm='Workspace search '.$suffix;
$searchPerson=$campaignStore->savePerson(['email'=>'workspace-'.$suffix.'@example.test','first_name'=>$searchTerm,'last_name'=>'<b>Literal name</b>','email_status'=>'non-subscribed']);
$searchArchived=$campaignStore->savePerson(['email'=>'archived-'.$suffix.'@example.test','first_name'=>$searchTerm,'email_status'=>'non-subscribed']);
$campaignStore->mutatePerson($searchArchived,1,'archive');
$searchDeleted=$campaignStore->savePerson(['email'=>'deleted-'.$suffix.'@example.test','first_name'=>$searchTerm,'email_status'=>'non-subscribed']);
$conn->execute_query('UPDATE marketing_contacts SET deleted_at=UTC_TIMESTAMP() WHERE id=?',[$searchDeleted]);
$searchTitle=$searchTerm.' <script>literal</script>';
$searchCampaign=$campaignStore->createCampaign(['name'=>$searchTitle,'campaign_type'=>'regular']);
$searchRemovedCampaign=$campaignStore->createCampaign(['name'=>$searchTerm.' removed','campaign_type'=>'regular']);
$campaignStore->campaignOperation('archive',[$searchRemovedCampaign],[$searchRemovedCampaign=>1]);
$campaignStore->campaignOperation('delete',[$searchRemovedCampaign],[$searchRemovedCampaign=>2]);
$conn->query("INSERT INTO marketing_audiences(name,settings_json) VALUES ('Search isolation fixture',JSON_OBJECT())");$searchForeignId=(int)$conn->insert_id;
$searchForeign=new AudienceStore($conn,$searchForeignId,1,'Search fixture');
$searchForeignPerson=$searchForeign->savePerson(['email'=>'foreign-search-'.$suffix.'@example.test','first_name'=>$searchTerm,'email_status'=>'non-subscribed']);
$searchForeign->createCampaign(['name'=>$searchTerm.' foreign campaign','campaign_type'=>'regular']);
$searchRead=static fn(string $query='',string $category='',?callable $client=null):array=>($client??$editor)('audience.php?'.http_build_query(['api'=>'workspace_search','q'=>$query,'category'=>$category]));
$searchItems=static function(array $response,string $key):array{foreach(json_decode($response['body'],true,32,JSON_THROW_ON_ERROR)['groups'] as $group)if($group['key']===$key)return $group['items'];return [];};
$searchPhrase='Wire instructions %_ '.$suffix;
$searchBody=str_repeat('Earlier text. ',40).$searchPhrase.' <b>literal</b> '.str_repeat('More text. ',40);
foreach([$searchPerson,$searchForeignPerson,$searchArchived,$searchDeleted] as $contactId){
    $conn->execute_query("INSERT INTO marketing_notes(contact_id,actor_user_id,actor_label,body) VALUES (?,?,'Search fixture',?)",
        [$contactId,$clientUserIds['editor'],$searchBody]);
    if($contactId===$searchPerson)$searchNoteId=(int)$conn->insert_id;
    $searchMailStore=$contactId===$searchForeignPerson?$searchForeign:$campaignStore;
    $searchMailStore->recordDonorCorrespondence(
        ['contact'=>$contactId,'email'=>'recipient@example.test','verified'=>true,'key'=>random_bytes(32),'id'=>'<'.$contactId.'-'.$suffix.'@example.test>'],
        ['subject'=>'Letter '.$suffix,'sender_address'=>'team@example.test','sender_name'=>'Team'],false,$searchBody,gmdate('Y-m-d H:i:s'));
}
$searchLetter=$campaignStore->one('SELECT id FROM marketing_inbox_threads WHERE contact_id=?',[$searchPerson])['id'];
$searchThread=$campaignStore->inboxReceive('direct',0,'workspace-'.$suffix.'@example.test','Test','Question '.$suffix,$searchBody,hash('sha256',$suffix.'search'),true);
$searchMessage=$campaignStore->one('SELECT last_message_id FROM marketing_inbox_threads WHERE id=?',[$searchThread])['last_message_id'];
$campaignStore->inboxReceive('direct',0,'workspace-'.$suffix.'@example.test','Test','Followup '.$suffix,'A different reply',hash('sha256',$suffix.'followup'),true,thread:$searchThread);
$searchBefore=['person'=>$campaignStore->person($searchPerson)['version'],'campaign'=>$campaignStore->campaign($searchCampaign)['version'],'events'=>(int)$conn->query('SELECT COUNT(*) n FROM marketing_contact_events')->fetch_assoc()['n']];
foreach(['contacts','campaigns','templates'] as $searchView){$searchPage=$editor('audience.php?view='.$searchView);audienceHttpExpect($searchPage['status']===200&&str_contains($searchPage['body'],'data-global-search-open')&&str_contains($searchPage['body'],'id="audience-search"'),'Search dialog available in '.$searchView);}
$searchDoc=new DOMDocument();@$searchDoc->loadHTML($searchPage['body']);$searchMarkup=$searchDoc->saveHTML((new DOMXPath($searchDoc))->query('//*[@id="audience-search"]')->item(0));
audienceHttpExpect(!str_contains($searchMarkup,'Integrations')&&!str_contains($searchMarkup,'Popular integrations')&&!str_contains($searchMarkup,'Not the results you expected'),'Search omits excluded integrations and feedback');
audienceHttpExpect(str_contains($searchMarkup,'data-search-category="notes"')&&str_contains($searchMarkup,'data-search-category="correspondence"'),'Editor sees both connection history filters');
$searchHistory=$searchRead(strtolower($searchPhrase));
$noteHits=$searchItems($searchHistory,'notes');
$mailHits=$searchItems($searchHistory,'correspondence');
audienceHttpExpect(count($noteHits)===1&&$noteHits[0]['href']==="audience.php?view=contact&id=$searchPerson&tab=notes#note-$searchNoteId",
    'Default search opens the matching note on an active connection in the current audience');
audienceHttpExpect(count($mailHits)===2&&in_array("audience.php?view=contact&id=$searchPerson&tab=correspondence&letter=$searchLetter",array_column($mailHits,'href'),true)
    &&in_array("audience.php?view=inbox&reply_email=$searchMessage",array_column($mailHits,'href'),true),
    'Default search links to the matching donor letter and the specific older Inbox reply');
foreach([...$noteHits,...$mailHits] as $hit)audienceHttpExpect(str_contains($hit['title'],$searchTerm)&&str_contains($hit['description'],$searchPhrase)
    &&mb_strlen($hit['description'])<=162&&!str_contains($searchHistory['body'],'<b>'),'Search safely excerpts the actual match in long notes and correspondence');
audienceHttpExpect(count($searchItems($searchRead('Question '.$suffix,'correspondence'),'correspondence'))===1
    &&count($searchItems($searchRead('Followup '.$suffix,'correspondence',$admin),'correspondence'))===1,
    'Thread and individual message subjects are searchable without duplicate conversations');
$reviewHistory=$searchRead($searchPhrase,'',$reviewer);
audienceHttpExpect(count($searchItems($reviewHistory,'notes'))===1&&$searchItems($reviewHistory,'correspondence')===[]
    &&$searchRead($searchPhrase,'correspondence',$reviewer)['status']===400
    &&!str_contains($reviewer('audience.php?view=contacts')['body'],'data-search-category="correspondence"'),
    'Reviewers can search notes but cannot request or see correspondence');
audienceHttpExpect($searchItems($searchRead('','notes'),'notes')===[]&&$searchItems($searchRead('','correspondence'),'correspondence')===[],
    'Empty searches never enumerate notes or correspondence');
audienceHttpExpect($searchItems($searchRead($searchPhrase,'notes'),'correspondence')===[]&&$searchItems($searchRead($searchPhrase,'correspondence'),'notes')===[],
    'History filters restrict results to the selected category');
$conn->execute_query("UPDATE marketing_inbox_threads SET status='trash' WHERE id=?",[$searchThread]);
audienceHttpExpect($searchItems($searchRead('Question '.$suffix),'correspondence')===[],'Trashed correspondence is excluded from search');
$searchResponse=$searchRead($searchTerm,'connections');$searchPeople=$searchItems($searchResponse,'connections');
audienceHttpExpect($searchResponse['status']===200&&stripos($searchResponse['headers'],'Cache-Control: no-store')!==false,'Authenticated search returns uncached JSON');
audienceHttpExpect(count($searchPeople)===1&&str_contains($searchPeople[0]['href'],'id='.$searchPerson),'Search excludes other audiences, archived and deleted connections');
audienceHttpExpect(str_contains($searchPeople[0]['description'],'<b>Literal name</b>')&&!str_contains($searchResponse['body'],'<b>'),'Search preserves literal names in safe JSON');
audienceHttpExpect(count($searchItems($searchRead(strtoupper($searchTerm),'connections'),'connections'))===1,'Search matches names without case sensitivity');
$searchEmail='workspace-'.$suffix.'@example.test';audienceHttpExpect(count($searchItems($searchRead($searchEmail,'connections'),'connections'))===1,'Search matches email');
audienceHttpExpect($searchItems($searchRead('foreign-search-'.$suffix.'@example.test','connections'),'connections')===[],'Foreign-audience email is not searchable');
$searchCampaignResponse=$searchRead($searchTerm,'campaigns');$searchCampaigns=$searchItems($searchCampaignResponse,'campaigns');
audienceHttpExpect(count($searchCampaigns)===1&&$searchCampaigns[0]['title']===$searchTitle,'Campaign search excludes other audiences and deleted campaigns');
audienceHttpExpect(!str_contains($searchCampaignResponse['body'],'<script>')&&count(json_decode($searchCampaignResponse['body'],true)['groups'])===1,'Campaign filter returns only safely encoded campaign results');
$searchLong=json_decode($searchRead(str_repeat('x',101),'campaigns')['body'],true,32,JSON_THROW_ON_ERROR);audienceHttpExpect($searchLong['groups'][0]['more']===null,'Long search omits a campaign-list link beyond that page’s input limit');
$searchRecent=$searchItems($searchRead(),'campaigns');audienceHttpExpect(count($searchRecent)<=5&&in_array($searchTitle,array_column($searchRecent,'title'),true),'Blank search offers at most five current-account recent campaigns');
audienceHttpExpect(!in_array($searchTerm.' foreign campaign',array_column($searchRecent,'title'),true),'Recent campaigns do not leak another audience');
audienceHttpExpect($searchItems($searchRead(),'connections')===[],'Blank search does not enumerate people');
audienceHttpExpect(count($searchItems($searchRead('Brand Kit','pages'),'pages'))===1,'Available workspace pages are searchable');
audienceHttpExpect(count($searchItems($searchRead('SES','help'),'help'))===2,'Existing SES help articles are searchable');
audienceHttpExpect(count($searchItems($searchRead('','actions'),'actions'))>0,'Editors can find permitted quick actions');
audienceHttpExpect($searchItems($searchRead('','actions',$reviewer),'actions')===[],'Reviewer search does not expose editor quick actions');
$searchReviewerPages=$searchItems($searchRead('','pages',$reviewer),'pages');audienceHttpExpect(!in_array('audience.php?view=import',array_column($searchReviewerPages,'href'),true)&&!in_array('audience.php?view=delivery',array_column($searchReviewerPages,'href'),true),'Reviewer pages omit restricted import and delivery destinations');
$searchEditorPages=array_column($searchItems($searchRead('','pages',$editor),'pages'),'href');audienceHttpExpect(in_array('audience.php?view=import',$searchEditorPages,true)&&!in_array('audience.php?view=delivery',$searchEditorPages,true),'Editor search retains import and omits administrator-only delivery');
audienceHttpExpect(in_array('audience.php?view=delivery',array_column($searchItems($searchRead('Email Delivery','pages',$admin),'pages'),'href'),true),'Administrator search retains delivery settings');
audienceHttpExpect(count($searchItems($searchRead($searchTerm,'campaigns',$reviewer),'campaigns'))===1,'Reviewers retain authorized read-only campaign search');
foreach(['api=workspace_search&q%5B%5D=bad','api=workspace_search&category=invalid','api=workspace_search&q='.str_repeat('x',201)] as $invalidSearch)audienceHttpExpect($editor('audience.php?'.$invalidSearch)['status']===400,'Invalid search input is rejected');
audienceHttpExpect($editor('audience.php?api=workspace_search',['q'=>$searchTerm])['status']===405,'Search endpoint is read-only GET');
$searchLiteral=$searchRead("%' OR 1=1 --",'connections');audienceHttpExpect($searchItems($searchLiteral,'connections')===[],'Search treats SQL/wildcard characters literally');
audienceHttpExpect($searchBefore===['person'=>$campaignStore->person($searchPerson)['version'],'campaign'=>$campaignStore->campaign($searchCampaign)['version'],'events'=>(int)$conn->query('SELECT COUNT(*) n FROM marketing_contact_events')->fetch_assoc()['n']],'Search does not change records or write activity events');
$searchAnonymous=curl_init('http://127.0.0.1/audience.php?api=workspace_search');curl_setopt_array($searchAnonymous,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true]);$searchAnonymousBody=curl_exec($searchAnonymous);$searchAnonymousStatus=curl_getinfo($searchAnonymous,CURLINFO_RESPONSE_CODE);
audienceHttpExpect($searchAnonymousStatus===302&&!str_contains($searchAnonymousBody,$searchTitle),'Search requires authentication');
echo 'Workspace search HTTP: '.($checks-$searchChecksBefore)." checks passed.\n";

<?php
declare(strict_types=1);

// Uses only fictional records in the disposable authenticated HTTP suite.
$tagStore = new AudienceStore($conn, 1, $clientUserIds['editor'], 'Import tag HTTP fixture');
$tagJob = $tagStore->createImport(['headers'=>['Email'], 'rows'=>[['import-tags-'.$suffix.'@example.invalid']]], 'Import tag fixture');
$tagPath = 'audience.php?view=import&id='.$tagJob.'&step=tag';
$tagPage = $editor($tagPath);
$tagToken = audienceHttpCsrf($tagPage);
audienceHttpExpect($tagPage['status'] === 200 && str_contains($tagPage['body'], 'data-import-create-tag') && str_contains($tagPage['body'], 'id="import-create-tag"'), 'Tag step renders the creation dialog');
$originalTag = $tagStore->ensureTag('Original import tag '.$suffix);
$tagCategory = $tagStore->saveGroup(['name'=>'Import tag group '.$suffix,'display_type'=>'checkboxes','options'=>[['name'=>'Keep selected']]], 0, 0);
$tagGroup = (int)$tagStore->one('SELECT id FROM marketing_group_options WHERE category_id=?', [$tagCategory])['id'];
$tagPost = ['csrf_token'=>$tagToken,'action'=>'create_import_tag','id'=>$tagJob,'import_step'=>'tag','mapping'=>['email'],'import_status'=>'non-subscribed','donation_timezone'=>'America/Chicago','tag_ids'=>[$originalTag],'group_ids'=>[$tagGroup]];
$createdTagIds = [$originalTag];
foreach (['First popup tag ', 'Second popup tag '] as $tagPrefix) {
    $tagResponse = $editor($tagPath, $tagPost + ['name'=>$tagPrefix.$suffix]);
    $tagResult = json_decode($tagResponse['body'], true, flags: JSON_THROW_ON_ERROR);
    audienceHttpExpect($tagResponse['status'] === 200 && $tagResult['tag']['name'] === $tagPrefix.$suffix, 'Editor creates a tag without leaving the wizard');
    $createdTagIds[] = (int)$tagResult['tag']['id'];
    $tagPost['tag_ids'] = $createdTagIds;
    $tagDraft = $tagStore->job($tagJob);
    audienceHttpExpect($tagDraft['state'] === 'draft' && $tagDraft['params']['tag_ids'] === $createdTagIds && $tagDraft['params']['group_ids'] === [$tagGroup], 'Repeated creation saves all tags and preserves selected groups without starting the import');
}
$tagDuplicate = $editor($tagPath, $tagPost + ['name'=>'first POPUP tag '.$suffix]);
$tagDuplicateResult = json_decode($tagDuplicate['body'], true, flags: JSON_THROW_ON_ERROR);
audienceHttpExpect($tagDuplicate['status'] === 200 && (int)$tagDuplicateResult['tag']['id'] === $createdTagIds[1] && $tagDuplicateResult['tag']['name'] === 'First popup tag '.$suffix, 'Existing tag names reuse the canonical tag');
audienceHttpExpect($tagStore->job($tagJob)['params']['tag_ids'] === $createdTagIds, 'Reusing a tag does not duplicate the draft selection');
$tagReload = $editor($tagPath);
foreach ($createdTagIds as $selectedTag) audienceHttpExpect((bool)preg_match('/name="tag_ids\[\]" value="'.$selectedTag.'" checked/', $tagReload['body']), 'Created tag remains selected after reload');
$archivedTag = $tagStore->ensureTag('Archived popup tag '.$suffix);
$tagStore->write('UPDATE marketing_tags SET archived_at=UTC_TIMESTAMP() WHERE id=?', [$archivedTag]);
foreach (['', 'Archived popup tag '.$suffix, str_repeat('a',101)] as $invalidName) {
    $tagFailure = $editor($tagPath, $tagPost + ['name'=>$invalidName]);
    audienceHttpExpect($tagFailure['status'] === 422 && isset(json_decode($tagFailure['body'], true)['error']), 'Invalid or archived tags return an inline JSON error');
}
$tagFailure = $editor($tagPath, array_replace($tagPost, ['name'=>'Rolled back popup tag '.$suffix, 'group_ids'=>[2147483647]]));
audienceHttpExpect($tagFailure['status'] === 422 && !$tagStore->one('SELECT id FROM marketing_tags WHERE name=?', ['Rolled back popup tag '.$suffix]), 'Invalid selection rolls back tag creation');
audienceHttpExpect($tagStore->job($tagJob)['params']['tag_ids'] === $createdTagIds, 'Failed creation preserves all prior selections');
audienceHttpExpect($editor($tagPath, array_replace($tagPost, ['name'=>'Denied popup tag '.$suffix,'csrf_token'=>'invalid']))['status'] === 400, 'Tag creation requires a valid CSRF token');
$tagReviewerToken = audienceHttpCsrf($reviewer('audience.php'));
audienceHttpExpect($reviewer('audience.php', array_replace($tagPost, ['name'=>'Denied popup tag '.$suffix,'csrf_token'=>$tagReviewerToken]))['status'] === 403, 'Reviewers cannot create import tags');
audienceHttpExpect($editor($tagPath, array_replace($tagPost, ['name'=>'Unavailable popup tag '.$suffix,'id'=>2147483647]))['status'] === 422, 'Tag creation requires an available import draft');
$tagNext = $editor($tagPath, array_replace($tagPost, ['action'=>'configure_import','next_step'=>'match']));
audienceHttpExpect($tagNext['status'] === 302 && str_contains($tagNext['headers'], 'step=match'), 'The wizard continues normally after creating multiple tags');
$tagStarted = $editor($tagPath, array_replace($tagPost, ['action'=>'start_import']));
audienceHttpExpect($tagStarted['status'] === 302, 'Import starts with the selected new tags');
for ($tagAttempt = 0; $tagAttempt < 60; $tagAttempt++) {
    $tagFinal = $tagStore->job($tagJob);
    if ($tagFinal['state'] === 'complete') break;
    usleep(100000);
}
$tagPersonId = (int)($tagStore->one('SELECT id FROM marketing_contacts WHERE email=?', ['import-tags-'.$suffix.'@example.invalid'])['id'] ?? 0);
audienceHttpExpect($tagFinal['state'] === 'complete' && $tagPersonId > 0, 'Fictional import finishes successfully');
$tagPerson = $tagStore->person($tagPersonId);
audienceHttpExpect(count($tagPerson['tag_ids']) === 3 && !array_diff($createdTagIds, $tagPerson['tag_ids']) && $tagPerson['group_ids'] === [$tagGroup], 'All created tags and the preserved group are applied to the imported connection');
audienceHttpExpect($editor($tagPath, $tagPost + ['name'=>'Too late popup tag '.$suffix])['status'] === 422, 'Processed imports cannot create new tags');

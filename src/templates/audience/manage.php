<?php
$definitionStatus=($_GET['definition_status']??'active')==='archived'?'archived':'active';
$listSearch=audienceText($_GET,'list_search');$listPage=max(1,(int)($_GET['list_page']??1));$listSize=audiencePageSize($_GET,'list_size');
if($view==='tags')$items=array_values(array_filter($tags,fn($t)=>($definitionStatus==='archived'?!empty($t['archived_at']):empty($t['archived_at']))&&($listSearch===''||mb_stripos($t['name'],$listSearch)!==false)));
elseif($view==='groups')$items=array_values(array_filter($groups,fn($g)=>$definitionStatus==='archived'?!empty($g['archived_at']):empty($g['archived_at'])));
else $items=$fields;
$definitionStatusCounts=['active'=>0,'archived'=>0];
foreach($view==='tags'?$tags:($view==='groups'?$groups:[])as$definition){
    if($view==='tags'&&$listSearch!==''&&mb_stripos($definition['name'],$listSearch)===false)continue;
    ++$definitionStatusCounts[empty($definition['archived_at'])?'active':'archived'];
}
$listTotal=count($items);$listPage=min($listPage,max(1,(int)ceil($listTotal/$listSize)));$visibleItems=array_slice($items,($listPage-1)*$listSize,$listSize);
?>
<?php if($definitionArchiveAvailable&&in_array($view,['tags','groups'],true)): ?>
<nav class="audience-tabs audience-definition-tabs" aria-label="<?= $h(ucfirst($view)) ?> Status">
    <?php foreach(['active'=>'Active','archived'=>'Archived']as$status=>$label): ?><a href="<?= $h($url(array_replace(array_intersect_key($_GET,array_flip(['list_search','list_size','tag_sort'])),['view'=>$view,'definition_status'=>$status]))) ?>"<?= $definitionStatus===$status?' aria-current="page"':'' ?>><?= $label ?> <?= listCountBadge($definitionStatusCounts[$status]) ?></a><?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if($view==='settings'): $settings=audienceJson($audience['settings_json']);
    $defaultsRecovery=$error!==''&&($_POST['action']??'')==='save_audience';
    if($defaultsRecovery){
        foreach(['from_name','from_email','default_subject','permission_reminder','mailing_address']as$key)if(is_string($_POST[$key]??null))$settings[$key]=$_POST[$key];
        if (($submittedThreshold=audienceHardBounceThreshold($_POST['hard_bounce_threshold']??null))!==null) $settings['hard_bounce_threshold']=$submittedThreshold;
        $submittedArchive = $_POST['auto_archive_unsubscribed'] ?? null;
        if (in_array($submittedArchive, ['0', '1'], true)) $settings['auto_archive_unsubscribed'] = $submittedArchive === '1';
        if(is_string($_POST['name']??null))$audience['name']=$_POST['name'];
        $audience['version']=(int)($_POST['version']??0);
    }
?>
    <form method="post" class="audience-edit-form audience-defaults-form" data-audience-defaults-form data-audience-defaults-recovery="<?= $defaultsRecovery?'1':'0' ?>">
    <?= $csrf ?><?php audienceInputs($baseForm+['action'=>'save_audience','version'=>$audience['version']]); ?>
    <fieldset<?= !$canDelete?' disabled':'' ?>><legend class="sr-only">Audience Defaults</legend>
    <div class="section-title"><h2>Audience Defaults</h2><?php if($canDelete): ?><button type="submit" class="primary" data-audience-defaults-save aria-describedby="audience-defaults-unsaved-status">Save Audience Defaults</button><?php endif; ?></div>
    <span id="audience-defaults-unsaved-status" class="sr-only" role="status" data-audience-defaults-status></span>
    <div class="audience-defaults-columns">
    <section class="audience-panel audience-defaults-panel" aria-labelledby="audience-sender-defaults-heading">
    <h2 id="audience-sender-defaults-heading">Audience Name and Defaults</h2>
    <label for="audience-name">Audience Name</label><input id="audience-name" name="name" value="<?= $h($audience['name']) ?>" maxlength="100" required><p class="audience-help">One audience for this account. Organize your connections with tags, groups, and segments.</p>
    <?php foreach(['from_name'=>'Default from Name','from_email'=>'Default from Email','default_subject'=>'Default Email Subject (Optional)','permission_reminder'=>'Permission Reminder','mailing_address'=>'Mailing Address']as$key=>$label): ?><label for="setting-<?= $key ?>"><?= $label ?></label><?php if(in_array($key,['permission_reminder','mailing_address'],true)): ?><textarea id="setting-<?= $key ?>" name="<?= $key ?>" maxlength="1000" rows="3"><?= $h($settings[$key]??'') ?></textarea><?php else: ?><input id="setting-<?= $key ?>" name="<?= $key ?>" type="<?= $key==='from_email'?'email':'text' ?>" value="<?= $h($settings[$key]??'') ?>"><?php endif; ?><?php if($key==='permission_reminder'): ?><p class="audience-help">Shown in your email footer to explain why recipients receive your messages. Leave blank to omit it.</p><?php endif; ?><?php endforeach; ?>
    <p class="audience-help"><?php if($canDelete): ?>Verify your From address and domain in <a href="<?= $h($url(['view'=>'delivery'])) ?>">Email Delivery Setup</a>.<?php else: ?>An administrator verifies sending addresses and domains.<?php endif; ?></p>
    </section>
    <?php if($canDelete): ?>
    <section class="audience-panel audience-defaults-panel" aria-labelledby="audience-cleaning-notifications-heading">
        <h2 id="audience-cleaning-notifications-heading">Cleaning and Notifications</h2>
        <?php $bounceThreshold=audienceHardBounceThreshold($settings['hard_bounce_threshold']??null)??AUDIENCE_DEFAULT_HARD_BOUNCE_THRESHOLD; ?>
        <label for="setting-hard-bounce-threshold">Consecutive Hard Bounces Before Cleaning</label>
        <select id="setting-hard-bounce-threshold" name="hard_bounce_threshold" aria-describedby="hard-bounce-threshold-help hard-bounce-threshold-caution">
            <?php for($limit=1;$limit<=AUDIENCE_MAX_HARD_BOUNCE_THRESHOLD;++$limit): ?>
                <option value="<?= $limit ?>"<?= $limit===$bounceThreshold?' selected':'' ?>><?= $limit ?><?= $limit===AUDIENCE_DEFAULT_HARD_BOUNCE_THRESHOLD?' (Default)':'' ?></option>
            <?php endfor; ?>
        </select>
        <p id="hard-bounce-threshold-help" class="audience-help">MessageMonkey marks an address as Cleaned after this many emails in a row permanently bounce. A successful delivery, temporary bounce, or rejection breaks the streak.</p>
        <div id="hard-bounce-threshold-caution" class="audience-bounce-caution">
            <svg width="22" height="22" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2 1 22h22L12 2Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M12 8v6m0 3v1" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <p><strong>Caution: Protect sender reputation.</strong> Repeated hard bounces can damage your reputation with receiving email providers and reduce delivery of future messages, including messages to valid addresses. Amazon SES may review or pause sending when bounce rates are too high. Keep the threshold at <strong>1</strong> and do not resubscribe Cleaned addresses simply to test whether they now work. Changing a status or resetting a bounce count does not undo past bounces at the provider.</p>
        </div>
        <input type="hidden" name="auto_archive_unsubscribed" value="0">
        <label class="audience-check">
            <input type="checkbox" name="auto_archive_unsubscribed" value="1" aria-describedby="auto-archive-unsubscribed-help"<?= ($settings['auto_archive_unsubscribed']??false)===true?' checked':'' ?>>
            Automatically Archive Connections on Unsubscribe
        </label>
        <p id="auto-archive-unsubscribed-help" class="audience-help">Newly unsubscribed connections move to Archived Connections. Their opt-out and Activity history are kept.</p>
        <?php include __DIR__.'/audience-notification-settings.php'; ?>
    </section>
    <?php endif; ?>
    </div>
    <?php if($canDelete): ?><div class="audience-defaults-actions"><button type="submit" class="primary" data-audience-defaults-save aria-describedby="audience-defaults-unsaved-status">Save Audience Defaults</button></div><?php endif; ?>
    </fieldset></form>
    <div class="audience-settings-links"><a href="<?= $h($url(['view'=>'fields'])) ?>">Fields and Merge Tags →</a><a href="<?= $h($url(['view'=>'groups'])) ?>">Groups →</a><a href="<?= $h($url(['view'=>'forms'])) ?>">Signup Forms and Opt-in Settings →</a><a href="<?= $h($url(['view'=>'preferences'])) ?>">Subscriber Preferences →</a><?php if($canManage): ?><a href="<?= $h($url(['view'=>'jobs','kind'=>'import'])) ?>">Import History →</a><a href="<?= $h($url(['view'=>'jobs','kind'=>'export'])) ?>">Export History →</a><?php endif; ?></div>
<?php elseif($view==='tags'): ?>
    <?php
    $tagSortOptions = [
        'name'=>'Name (A–Z)','name_desc'=>'Name (Z–A)',
        'active_asc'=>'Active (Low to High)','active_desc'=>'Active (High to Low)',
        'archived_asc'=>'Archived (Low to High)','archived_desc'=>'Archived (High to Low)',
        'newest'=>'Date Created (Newest)','oldest'=>'Date Created (Oldest)',
    ];
    $tagSort = in_array($_GET['tag_sort']??'',array_keys($tagSortOptions),true) ? $_GET['tag_sort'] : 'name';
    usort($items,static fn($a,$b)=>(match($tagSort){
        'name'=>strnatcasecmp($a['name'],$b['name']),
        'name_desc'=>strnatcasecmp($b['name'],$a['name']),
        'active_asc'=>(int)($a['contact_count']??0)<=>(int)($b['contact_count']??0),
        'active_desc'=>(int)($b['contact_count']??0)<=>(int)($a['contact_count']??0),
        'archived_asc'=>(int)($a['archived_contact_count']??0)<=>(int)($b['archived_contact_count']??0),
        'archived_desc'=>(int)($b['archived_contact_count']??0)<=>(int)($a['archived_contact_count']??0),
        'oldest'=>strcmp($a['created_at']??'',$b['created_at']??'')?:$a['id']<=>$b['id'],
        'newest'=>strcmp($b['created_at']??'',$a['created_at']??'')?:$b['id']<=>$a['id'],
    })?:strnatcasecmp($a['name'],$b['name']));
    $visibleItems=array_slice($items,($listPage-1)*$listSize,$listSize);
    $tagHeaderParams=['view'=>'tags','definition_status'=>$definitionStatus,'list_search'=>$listSearch,'list_size'=>$listSize];
    ?>
    <section class="audience-tags-card" aria-label="Tags">
        <div class="audience-definition-controls mm-search-row">
            <form method="get" class="audience-list-search audience-definition-search"><?php audienceInputs($baseForm+['view'=>'tags','definition_status'=>$definitionStatus,'tag_sort'=>$tagSort,'list_size'=>$listSize]); ?><label class="search-with-icon"><?php audienceNavIcon('search'); ?><input id="tag-list-search" type="search" autocomplete="off" name="list_search" list="tag-search-options" placeholder="Search Tags" aria-label="Search Tags" value="<?= $h($listSearch) ?>"></label><button type="submit" data-mm-search-text="tag-list-search">Search</button></form>
            <?php if($canDelete): ?><div class="audience-definition-toolbar"><?php include __DIR__.'/definition-selection.php'; ?></div><?php endif; ?>
            <form method="get" class="audience-definition-sort"><?php audienceInputs($baseForm+$tagHeaderParams); ?><label for="tag-sort">Sort By</label><select id="tag-sort" name="tag_sort" data-auto-submit><?php foreach($tagSortOptions as $value=>$label): ?><option value="<?= $value ?>"<?= $tagSort===$value?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></form><a class="mm-clear-all" href="<?= $h($url(array_replace($tagHeaderParams,['list_search'=>'']))) ?>">Clear All</a>
        </div>
        <table class="data-table audience-table audience-tag-list" data-mm-paginated-table data-mm-sort-control="tag-sort" aria-label="Tags on This Page">
            <thead><tr>
                <?php if($canDelete): ?><th scope="col" class="definition-check"><span class="sr-only">Select Tag</span></th><?php endif; ?>
                <th scope="col" class="tag-name" aria-sort="<?= $tagSort==='name'?'ascending':($tagSort==='name_desc'?'descending':'none') ?>"><a class="audience-definition-sort-link" href="<?= $h($url($tagHeaderParams+['tag_sort'=>$tagSort==='name'?'name_desc':'name'])) ?>">Tag Name <span aria-hidden="true"><?= $tagSort==='name'?'↑':($tagSort==='name_desc'?'↓':'↕') ?></span></a></th>
                <?php foreach (['active'=>'Active','archived'=>'Archived'] as $status=>$label):
                    $ascending = $tagSort===$status.'_asc';
                    $descending = $tagSort===$status.'_desc';
                    $nextOrder = $status.($ascending?'_desc':'_asc');
                ?>
                    <th scope="col" class="tag-count tag-count-<?= $status ?>" aria-label="<?= $label ?> Connections" aria-sort="<?= $ascending?'ascending':($descending?'descending':'none') ?>"><a class="audience-definition-sort-link" href="<?= $h($url($tagHeaderParams+['tag_sort'=>$nextOrder])) ?>"><?= $label ?> <span aria-hidden="true"><?= $ascending?'↑':($descending?'↓':'↕') ?></span></a></th>
                <?php endforeach; ?>
                <th scope="col" class="tag-created" aria-sort="<?= $tagSort==='oldest'?'ascending':($tagSort==='newest'?'descending':'none') ?>"><a class="audience-definition-sort-link" href="<?= $h($url($tagHeaderParams+['tag_sort'=>$tagSort==='newest'?'oldest':'newest'])) ?>">Created <span aria-hidden="true"><?= $tagSort==='oldest'?'↑':($tagSort==='newest'?'↓':'↕') ?></span></a></th>
                <?php if($canManage): ?><th scope="col" class="tag-actions">Actions</th><?php endif; ?>
            </tr></thead>
            <tbody><?php foreach($visibleItems as$tag): ?><tr data-definition-row>
                <?php if($canDelete): ?><td class="definition-check"><input form="definition-selection" type="checkbox" name="selected_ids[]" value="<?= (int)$tag['id'] ?>" data-definition-item aria-label="Select <?= $h($tag['name']) ?>"><input form="definition-selection" type="hidden" name="versions[<?= (int)$tag['id'] ?>]" value="<?= (int)$tag['version'] ?>"></td><?php endif; ?>
                <td class="tag-name"><span class="tag-label"><?= $h($tag['name']) ?></span><?= !empty($tag['archived_at'])?' <span class="audience-help">Archived</span>':'' ?></td>
                <?php foreach (['active'=>'contact_count','archived'=>'archived_contact_count'] as $status=>$countKey):
                    $count = number_format((int)($tag[$countKey]??0));
                    $connectionsUrl = $url(['view'=>'contacts','tags'=>[$tag['id']],'archived'=>$status==='archived'?'1':'0']);
                ?>
                    <td class="tag-count tag-count-<?= $status ?>"><a href="<?= $h($connectionsUrl) ?>" aria-label="View <?= $count ?> <?= ucfirst($status) ?> Connections Tagged <?= $h($tag['name']) ?>"><?= $count ?></a></td>
                <?php endforeach; ?>
                <td class="tag-created">
                    <?php if(!empty($tag['created_at'])): ?>
                        <time datetime="<?= $h(str_replace(' ','T',substr($tag['created_at'],0,19)).'Z') ?>"><?= $h(formatUserTimestamp($tag['created_at'],'M j, Y, g:i A')) ?></time>
                    <?php else: ?>
                        <span aria-label="Creation Date Unavailable">—</span>
                    <?php endif; ?>
                </td>
                <?php if($canManage): ?><td class="tag-actions"><?php $menuKind='tag';$menuModel=$tag;include __DIR__.'/row-menu.php'; ?></td><?php endif; ?>
            </tr><?php endforeach; ?>
            <?php if(!$visibleItems): ?><tr><td colspan="<?= 4+(int)$canManage+(int)$canDelete ?>" class="audience-empty">No tags found.<?= $canManage?' Create a tag to get started.':'' ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
<?php elseif($view==='groups'): ?>
    <p>Groups let connections choose their interests. Keep them separate from the tags your team applies.</p>
    <div class="audience-group-grid">
    <?php foreach($visibleItems as$group): ?><article class="audience-panel audience-group-card">
        <header class="audience-group-heading"><div><h2><?= $h($group['name']) ?><?= !empty($group['archived_at'])?' <span class="audience-help">Archived</span>':'' ?></h2><span class="audience-help"><?= $h(\Dnr\Domain\ReferenceData::label($group['display_type'])) ?> · <?= count($group['options']) ?> <?= count($group['options'])===1?'choice':'choices' ?></span></div>
        <?php if($canManage): ?><div class="group-toolbar">
        <?php if(!empty($group['archived_at'])): ?><form method="post"><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'restore_definition','kind'=>'group','id'=>$group['id'],'version'=>$group['version']]); ?><button type="submit" class="action-icon-button" aria-label="Restore <?= $h($group['name']) ?>" data-tooltip="Restore"><?= actionIconSvg('restore') ?></button></form>
        <?php else: ?><button type="button" class="action-icon-button" data-group-edit="<?= $h(json_encode($group,JSON_THROW_ON_ERROR)) ?>" aria-label="Edit <?= $h($group['name']) ?>" data-tooltip="Edit"><?= actionIconSvg('edit') ?></button>
        <?php if($definitionArchiveAvailable&&$canDelete): ?><form method="post" data-audience-protected-form data-admin-unlock-required data-confirm="Are you sure you want to archive this group? Existing choices, connection assignments, and saved filters will keep working. Active forms, automations, and jobs that add it must be changed first."><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'archive_definition','kind'=>'group','id'=>$group['id'],'version'=>$group['version']]); ?><button type="submit" class="action-icon-button" data-admin-unlock-required aria-label="Archive <?= $h($group['name']) ?>" data-tooltip="Archive (Admin Unlock Required)"><?= actionIconSvg('archive') ?></button></form><?php endif; ?><?php endif; ?>
        <?php if($canDelete&&(!$definitionArchiveAvailable||!empty($group['archived_at']))): ?><form method="post" data-audience-protected-form data-admin-unlock-required data-confirm="Delete this group category and its choices? Connections will be kept."><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'delete_group','id'=>$group['id'],'version'=>$group['version']]); ?><button type="submit" class="action-icon-button" data-admin-unlock-required aria-label="Delete <?= $h($group['name']) ?>" data-tooltip="Delete (Admin Unlock Required)"><?= actionIconSvg('delete') ?></button></form><?php endif; ?></div><?php endif; ?></header>
        <table class="data-table audience-table"><thead><tr><th scope="col">Group Name</th><th scope="col">Connections</th></tr></thead><tbody><?php foreach($group['options']as$option): $groupRules=['match'=>'all','rules'=>[['field'=>'groups','operator'=>'any','value'=>[(int)$option['id']]]]]; ?><tr><td><?= $h($option['name']) ?></td><td><a href="<?= $h($url(['rules'=>json_encode($groupRules,JSON_THROW_ON_ERROR)])) ?>" aria-label="View <?= number_format((int)$option['contact_count']) ?> Connections in <?= $h($option['name']) ?>"><?= number_format((int)$option['contact_count']) ?> <span aria-hidden="true">↗</span></a></td></tr><?php endforeach; ?></tbody></table>
    </article><?php endforeach; ?></div><?php if(!$items): ?><div class="audience-panel audience-empty"><h2>Organize Connections by Interest</h2><p>Create a group category, then add choices connections can select.</p></div><?php endif; ?>
<?php else: ?>
    <p>Use audience fields to store information and personalize messages with merge tags.</p><div class="audience-table-card"><div class="audience-table-scroll"><table data-mm-paginated-table class="data-table audience-table"><thead><tr><th>Field Label</th><th>Data Type</th><th>Merge Tag</th><th>Default Merge Tag Value</th><th>Actions</th></tr></thead><tbody>
    <?php foreach(['EMAIL'=>'Email Address','FNAME'=>'First Name','LNAME'=>'Last Name']as$key=>$label): ?><tr><td><?= $label ?></td><td><?= $key==='EMAIL'?'Email':'Text' ?></td><td><code>*|<?= $key ?>|*</code></td><td>—</td><td>Built-in field</td></tr><?php endforeach; ?>
    <?php foreach($visibleItems as$field): ?><tr><td><?= $h($field['label']) ?></td><td><?= $h(AUDIENCE_FIELD_TYPES[$field['field_type']]) ?></td><td><code>*|<?= $h($field['merge_tag']) ?>|*</code></td><td><?= $h($field['default_value'])?:'—' ?></td><td><?php if($canManage): ?><div class="audience-actions audience-field-actions" role="group" aria-label="<?= $h($field['label']) ?> Actions"><button type="button" class="action-icon-button" data-field-edit="<?= $h(json_encode($field,JSON_THROW_ON_ERROR)) ?>" aria-label="Edit <?= $h($field['label']) ?>" data-tooltip="Edit"><?= actionIconSvg('edit') ?></button><?php if($canDelete): ?><form method="post" data-audience-protected-form data-admin-unlock-required data-confirm="Delete this field and all stored values? This cannot be undone."><?= $csrf ?><?php audienceInputs($baseForm+['action'=>'delete_field','id'=>$field['id'],'version'=>$field['version']]); ?><button type="submit" class="action-icon-button" data-admin-unlock-required aria-label="Delete <?= $h($field['label']) ?>" data-tooltip="Delete"><?= actionIconSvg('delete') ?></button></form><?php endif; ?></div><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<?php if($view!=='settings')audiencePagination(['total'=>$listTotal,'page'=>$listPage,'size'=>$listSize,'page_key'=>'list_page','size_key'=>'list_size','label'=>ucfirst($view).' pages','params'=>array_replace($baseForm,['view'=>$view,'definition_status'=>$definitionStatus,'list_search'=>$listSearch],isset($tagSort)?['tag_sort'=>$tagSort]:[]),'url'=>$url]); ?>

<datalist id="tag-search-options"><?= audienceSearchOptions(array_column($tags,'name')) ?></datalist>

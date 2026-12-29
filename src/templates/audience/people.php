<?php $defaultConnectionColumns=['email','first_name','last_name','tags','all_time_giving','email_status','source','created_at','updated_at'];$columns=['email'=>'Email Address','first_name'=>'First Name','last_name'=>'Last Name','tags'=>'Tags','all_time_giving'=>'All-Time Giving','email_status'=>'Status','source'=>'Source','created_at'=>'Date Added','updated_at'=>'Last Changed'];foreach($groups as$group)$columns['group:'.$group['id']]='Groups: '.$group['name'];foreach($fields as$field)$columns['custom:'.$field['id']]=$field['label']; ?>
<?php
$statusHelp=['subscribed'=>'Opted in to Receive Audience Email','unsubscribed'=>'Opted Out After Subscribing','non-subscribed'=>'Never Opted in to Receive Audience Email','pending'=>'Waiting for Email Confirmation','cleaned'=>'Email Address Is Invalid or Bounced','no_email_address'=>'No Email Address on File'];
$sourceOptions=[];$sourceLabels=audienceSignupSourceLabels();foreach($sources as$source)$sourceOptions['type:'.$source['source_type']]=$sourceLabels[$source['source_type']];asort($sourceOptions);
foreach($filters['source']as$value)if(!str_starts_with($value,'type:'))$sourceOptions[$value]=$value;
$activeRules=audienceActiveRules($filters,$rules);$hasFilters=$activeRules['rules']!==[]||$segment;
$countStatuses=array_values(array_unique($filters['status']));sort($countStatuses,SORT_STRING);
$countSelections=$filters['archived']==='1'?((int)$total===(int)($counts['archived']??0)?['archived']:[]):match($countStatuses){['non-subscribed','subscribed','unsubscribed']=>['total'],['subscribed']=>['subscribed'],['unsubscribed']=>['unsubscribed'],['non-subscribed']=>['non-subscribed'],['pending']=>['pending'],['no_email_address']=>['no_email_address'],['cleaned']=>['cleaned'],default=>[]};
if($filters['archived']==='0'&&!$hasFilters)$countSelections=['total','pending','cleaned','no_email_address'];
$chips=[];
$reportScopeLink=null;
if($filters['q']!=='')$chips[]=['key'=>'q','value'=>$filters['q'],'label'=>'Search: '.$filters['q']];
foreach($filters['status']as$value)$chips[]=['key'=>'status','value'=>$value,'label'=>audienceStatusLabel($value)];
$tagNames=array_column($tags,'name','id');$filterTagNames=array_column(array_filter($tags,static fn($tag)=>empty($tag['archived_at'])),'name','id');
foreach($tags as$tag)if(!empty($tag['archived_at'])&&in_array((int)$tag['id'],array_map('intval',$filters['tags']),true))$filterTagNames[$tag['id']]=$tag['name'].' (Archived)';
foreach($filters['tags']as$value)$chips[]=['key'=>'tags','value'=>$value,'label'=>'Tag: '.($tagNames[$value]??'Unavailable tag')];
$pickerSegments=array_values(array_filter($segments,static fn($saved)=>empty($saved['archived_at'])||($segment&&(int)$segment['id']===(int)$saved['id'])));
foreach($filters['source']as$value)$chips[]=['key'=>'source','value'=>$value,'label'=>'Source: '.($sourceOptions[$value]??$value)];
if($segment)$chips[]=['key'=>'segment','value'=>'','label'=>$segment['name']];
elseif($rules['rules']){
    $filterLabel='Advanced Filters';
    $conditions=$rules['rules'];
    $singleRule=count($conditions)===1 ? ($conditions[0]??[]) : [];
    $reportDonors=$rules['match']==='all' && count($conditions)===2 && !isset($conditions[1]['rules'])
        && ($conditions[1]['field']??'')==='giving:history' && ($conditions[1]['operator']??'')==='ever';
    $unthanked=$rules['match']==='all' && count($conditions)===2
        && ($conditions[0]['field']??'')==='giving:payment_method' && ($conditions[0]['value']??'')==='any'
        && ($conditions[0]['period']??'')==='between' && ($conditions[1]['field']??'')==='giving:thank_you'
        && ($conditions[1]['operator']??'')==='not_between';
    $followUp=($singleRule || $rules['match']==='all') && !isset($conditions[0]['rules'])
        && ($conditions[0]['field']??'')==='giving:unthanked' && ($conditions[0]['period']??'')==='between';
    $hiddenStatuses=[];
    if($followUp) foreach(array_slice($conditions,1) as $condition){
        if(isset($condition['rules']) || ($condition['field']??'')!=='email_status' || ($condition['operator']??'')!=='is_not'
            || !in_array($condition['value']??'',['no_email_address','cleaned'],true)){
            $followUp=false;
            break;
        }
        $hiddenStatuses[$condition['value']]=audienceStatusLabel($condition['value']);
    }
    if($followUp){
        $gift=$conditions[0];
        $filterLabel='Unthanked donors · '.($gift['operator']==='gross'?'Gross gifts':'Gifts').' '.$gift['start_date'];
        if($gift['start_date']!==$gift['end_date'])$filterLabel.=' – '.$gift['end_date'];
        if($hiddenStatuses)$filterLabel.=' · Hiding '.implode(' and ',$hiddenStatuses);
    }elseif($unthanked){
        [$gift,$thanks]=$conditions;
        $filterLabel='Unthanked donors · '.($gift['operator']==='gross'?'Gross gifts':'Gifts').' '.$gift['start_date'];
        if($gift['start_date']!==$gift['end_date'])$filterLabel.=' – '.$gift['end_date'];
        if($gift['start_date']!==$thanks['value'] || $gift['end_date']!==$thanks['end_date']){
            $filterLabel.=' · No thank-you '.$thanks['value'].' – '.$thanks['end_date'];
        }
    }elseif(!isset($singleRule['rules']) && ($singleRule['field']??'')==='giving:payment_method' && ($singleRule['period']??'')==='between'){
        $method=audienceText($singleRule,'value',100);
        $filterLabel=$method==='any'?'All donors':GIVING_PAYMENT_METHODS[$method].' donors';
        if($singleRule['operator']==='gross')$filterLabel.=' · Gross';
        $filterLabel.=' · '.$singleRule['start_date'].' – '.$singleRule['end_date'];
    }elseif(!isset($singleRule['rules']) && ($singleRule['field']??'')==='giving:recurring_payment' && ($singleRule['operator']??'')==='between'){
        $filterLabel='Recurring donors · '.$singleRule['value'].' – '.$singleRule['end_date'];
    }elseif(!isset($singleRule['rules']) && ($singleRule['field']??'')==='giving:manual_recurring'){
        $frequency=audienceManualFrequency($singleRule['operator']);
        [$manualStart,$manualEnd]=audienceManualRecurringWindow(audienceGivingRuleDay($singleRule['value'],$singleRule));
        if($frequency==='annually')$manualStart=$manualStart->modify('-1 year');
        $filterLabel='Manually recurring donors · '.ucfirst($frequency).' · '.$manualStart->format('M Y').' – '.$manualEnd->modify('-1 month')->format('M Y');
    }elseif(!isset($singleRule['rules']) && ($singleRule['field']??'')==='giving:schedule' && ($singleRule['operator']??'')==='active'){
        $filterLabel='Donors with active recurring gifts';
    }elseif(($singleRule || $reportDonors) && !isset($conditions[0]['rules']) && ($conditions[0]['field']??'')==='email_report'){
        $reportRule=$conditions[0];
        $filterLabel=AUDIENCE_EMAIL_REPORT_METRICS[$reportRule['operator']].' · '.$catalog['email_report']['options'][audienceText($reportRule,'value')];
        if ($reportDonors) $filterLabel.=' · Donors Only';
        $nextConditions=[$reportRule];
        if (!$reportDonors) $nextConditions[]=['field'=>'giving:history','operator'=>'ever'];
        $reportScopeLink=$url(['view'=>'contacts','rules'=>json_encode(['match'=>'all','rules'=>$nextConditions],JSON_THROW_ON_ERROR)]+$filters);
    }
    $chips[]=['key'=>'rules','value'=>'','label'=>$filterLabel];
}
?>
<div class="audience-connections-controls">
<div class="audience-people-toolbar">
<form class="audience-filters audience-filter-popovers mm-search-row" method="get"><?php audienceInputs($baseForm+['archived'=>$filters['archived'],'rules'=>json_encode($rules,JSON_THROW_ON_ERROR),'sort'=>$sort,'direction'=>$direction,'per_page'=>$pageSize,'segment'=>$segment['id']??0]); ?>
    <label class="audience-people-search"><span class="sr-only">Search Connections</span><?php audienceNavIcon('search'); ?><input id="contact-search" list="connection-search-options" type="search" autocomplete="off" name="q" placeholder="Search Connections" value="<?= $h($filters['q']) ?>"></label>
    <button type="button" class="audience-filter-trigger" popovertarget="filter-segments" aria-haspopup="dialog" title="Filter by Segments"><?= $segment?$h($segment['name']):'Segments' ?><?php audienceNavIcon('chevron'); ?></button>
    <div id="filter-segments" class="audience-filter-panel" popover="auto" role="dialog" aria-label="Filter by Segments" data-filter-panel>
        <label class="filter-search"><?php audienceNavIcon('search'); ?><input type="search" autocomplete="off" placeholder="Search" aria-label="Search Segments" data-filter-search></label>
        <div class="filter-choice-scroll"><?php foreach($pickerSegments as$s): ?><a data-filter-choice href="<?= $h($url(['segment'=>$s['id'],'archived'=>$filters['archived'],'per_page'=>$pageSize,'sort'=>$sort,'direction'=>$direction])) ?>"<?= $segment&&(int)$segment['id']===(int)$s['id']?' aria-current="true"':'' ?>><?= $h($s['name']) ?><?= !empty($s['archived_at'])?' (Archived)':'' ?></a><?php endforeach; ?><?php if(!$pickerSegments): ?><p class="filter-empty">No saved segments yet.</p><?php endif; ?><p class="filter-empty" data-filter-empty hidden>No matching segments</p></div>
        <a class="filter-manage-link" href="<?= $h($url(['view'=>'segments'])) ?>">Manage Segments</a>
    </div>
    <?php foreach(['status'=>'Subscription Status','tags'=>'Tags','source'=>'Signup Source']as$key=>$label): $options=$key==='status'?array_combine(array_keys($statusHelp),array_map('audienceStatusLabel',array_keys($statusHelp))):($key==='tags'?$filterTagNames:$sourceOptions);$reopen=($_GET['open_filter']??'')===$key; ?>
    <button type="button" class="audience-filter-trigger<?= count($filters[$key])?' active':'' ?>" popovertarget="filter-<?= $key ?>" aria-haspopup="dialog" title="Filter by <?= $label ?>"><?= $label ?><?= count($filters[$key])?' ('.count($filters[$key]).')':'' ?><?php audienceNavIcon('chevron'); ?></button>
    <div id="filter-<?= $key ?>" class="audience-filter-panel" popover="auto" role="dialog" aria-label="Filter by <?= $label ?>" data-filter-panel<?= $reopen?' data-reopen-filter':'' ?>>
        <?php if($key==='status'): ?><div class="filter-section-label">Email</div><?php else: ?><label class="filter-search"><?php audienceNavIcon('search'); ?><input type="search" autocomplete="off" placeholder="Search" aria-label="Search <?= strtolower($label) ?>" value="<?= $reopen?$h(audienceText($_GET,'filter_query',200)):'' ?>" data-filter-search></label><?php endif; ?>
        <div class="filter-choice-scroll"><?php foreach($options as$value=>$text): ?><label class="filter-option" data-filter-choice><input type="checkbox" name="<?= $key ?>[]" value="<?= $h($value) ?>" data-instant-filter="<?= $key ?>"<?= in_array((string)$value,array_map('strval',$filters[$key]),true)?' checked':'' ?><?= $key==='status'?' aria-describedby="status-help-'.$h($value).'"':'' ?>><span><?= $h($text) ?><?php if($key==='status'): ?><small id="status-help-<?= $h($value) ?>"><?= $h($statusHelp[$value]) ?></small><?php endif; ?></span></label><?php endforeach; ?><?php if(!$options): ?><p class="filter-empty">No <?= strtolower($label) ?> yet.</p><?php endif; ?><p class="filter-empty" data-filter-empty hidden>No matches found</p></div>
        <?php if($key==='tags'): ?><a class="filter-manage-link" href="<?= $h($url(['view'=>'tags'])) ?>">Manage Tags</a><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if($canManage): ?><button type="button" class="audience-advanced-filters" data-segment-current><?php audienceNavIcon('filters'); ?>Advanced Filters</button><?php endif; ?>
    <button type="submit" class="filter-search-submit sr-only" aria-label="Search Connections">Search</button>
</form>
<nav class="audience-lifecycle-tabs" aria-label="Connection Status" data-audience-lifecycle><?php foreach(['0'=>'Active','1'=>'Archived']as$value=>$label): ?><a href="<?= $h($url(array_replace($query,['view'=>'contacts','archived'=>$value,'page'=>1]))) ?>"<?= $filters['archived']===(string)$value?' aria-current="page"':'' ?>><?= $label ?> <?= listCountBadge($connectionStatusCounts[(string)$value==='1'?'archived':'active']) ?></a><?php endforeach; ?></nav>
</div>
<p class="audience-notice error" data-filter-error role="alert" hidden></p>
<div data-audience-filter-summary>
<?php if($hasFilters): ?>
<div class="audience-active-filters" aria-label="Applied Filters">
    <div class="audience-filter-chips"><?php foreach($chips as$chip): $without=$query;
        if(in_array($chip['key'],['status','tags','source'],true))$without[$chip['key']]=array_values(array_filter($filters[$chip['key']],static fn($v)=>(string)$v!==(string)$chip['value']));
        elseif($chip['key']==='segment'){unset($without['segment']);$without['rules']=json_encode(['match'=>'all','rules'=>[]]);}
        elseif($chip['key']==='rules')$without['rules']=json_encode(['match'=>'all','rules'=>[]]);else $without[$chip['key']]='';
    ?><a class="audience-filter-chip" href="<?= $h($url($without)) ?>" aria-label="Remove <?= $h($chip['label']) ?>"><?= $h($chip['label']) ?><span aria-hidden="true">×</span></a><?php endforeach; ?>
        <?php if ($reportScopeLink): ?><a class="text-link" href="<?= $h($reportScopeLink) ?>"><?= $reportDonors?'Show All Matches':'Donors Only' ?></a><?php endif; ?>
        <a class="text-link" href="<?= $h($url(['archived'=>$filters['archived'],'per_page'=>$pageSize,'sort'=>$sort,'direction'=>$direction])) ?>">Clear Filters</a>
    </div>
    <?php if($canManage): ?><div class="audience-filter-actions"><button type="button" data-segment-current><?= $segment?'Edit Segment':'Edit Filters' ?></button><button data-button="secondary" type="button" data-open-dialog="filter-campaign">Send Campaign</button><button data-button="secondary" type="button" data-open-dialog="save-current-segment">Save as Segment</button></div><?php endif; ?>
</div>
<?php endif; ?>
<div class="audience-counts"><p>
<span class="audience-count-equation" role="group" aria-label="Total Connections Equals Subscribed Plus Unsubscribed Plus Non-Subscribed">
<a class="audience-count-pill<?= in_array('total',$countSelections,true)?' is-selected':'' ?>" data-audience-count="total" href="<?= $h($url(['archived'=>'0','status'=>['subscribed','unsubscribed','non-subscribed']])) ?>" title="Active connections excluding pending and cleaned addresses"<?= count($countSelections)===1&&in_array('total',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)$counts['total']) ?></strong> Total Connections</a>
<span class="audience-count-term"><span class="audience-count-operator" aria-hidden="true">=</span><span class="audience-count-brace" aria-hidden="true">{</span><a class="audience-count-pill<?= in_array('subscribed',$countSelections,true)?' is-selected':'' ?>" data-audience-count="subscribed" href="<?= $h($url(['archived'=>'0','status'=>['subscribed']])) ?>"<?= count($countSelections)===1&&in_array('subscribed',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)$counts['subscribed']) ?></strong> Subscribed</a></span>
<span class="audience-count-term"><span class="audience-count-operator" aria-hidden="true">+</span><a class="audience-count-pill<?= in_array('unsubscribed',$countSelections,true)?' is-selected':'' ?>" data-audience-count="unsubscribed" href="<?= $h($url(['archived'=>'0','status'=>['unsubscribed']])) ?>"<?= count($countSelections)===1&&in_array('unsubscribed',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)($counts['unsubscribed']??0)) ?></strong> Unsubscribed</a></span>
<span class="audience-count-term"><span class="audience-count-operator" aria-hidden="true">+</span><a class="audience-count-pill<?= in_array('non-subscribed',$countSelections,true)?' is-selected':'' ?>" data-audience-count="non-subscribed" href="<?= $h($url(['archived'=>'0','status'=>['non-subscribed']])) ?>"<?= count($countSelections)===1&&in_array('non-subscribed',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)($counts['non_subscribed']??0)) ?></strong> Non-subscribed</a><span class="audience-count-brace" aria-hidden="true">}</span></span>
</span>
<span class="audience-count-other" role="group" aria-label="Pending, Cleaned, No Email Address, and Archived Connections">
<a class="audience-count-pill<?= in_array('pending',$countSelections,true)?' is-selected':'' ?>" data-audience-count="pending" href="<?= $h($url(['archived'=>'0','status'=>['pending']])) ?>"<?= count($countSelections)===1&&in_array('pending',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)($counts['pending']??0)) ?></strong> Pending</a>
<a class="audience-count-pill<?= in_array('cleaned',$countSelections,true)?' is-selected':'' ?>" data-audience-count="cleaned" href="<?= $h($url(['archived'=>'0','status'=>['cleaned']])) ?>"<?= count($countSelections)===1&&in_array('cleaned',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)$counts['cleaned']) ?></strong> Cleaned<?php if(!empty($cleanedReviews)): ?> <span class="cleaned-review-badge"><?= number_format(count($cleanedReviews)) ?> to review</span><?php endif; ?></a>
<a class="audience-count-pill<?= in_array('no_email_address',$countSelections,true)?' is-selected':'' ?>" data-audience-count="no_email_address" href="<?= $h($url(['archived'=>'0','status'=>['no_email_address']])) ?>"<?= count($countSelections)===1&&in_array('no_email_address',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)($counts['no_email_address']??0)) ?></strong> No Email Address</a>
<a class="audience-count-pill<?= in_array('archived',$countSelections,true)?' is-selected':'' ?>" data-audience-count="archived" href="<?= $h($url(['archived'=>'1'])) ?>"<?= count($countSelections)===1&&in_array('archived',$countSelections,true)?' aria-current="page"':'' ?>><strong><?= number_format((int)($counts['archived']??0)) ?></strong> Archived</a>
</span>
</p></div>
<?php if($canManage && $countStatuses===['cleaned'] && $filters['archived']==='0' && !$segment && !$rules['rules'] && !$filters['q'] && !$filters['tags'] && !$filters['source']): ?>
<div class="cleaned-review-summary">
    <?php if(!empty($cleanedReviews)): ?>
        <span><strong><?= number_format(count($cleanedReviews)) ?> awaiting review</strong> · Each address had a delivery receipt for a different message in the <?= AudienceStore::CLEANED_REVIEW_DAYS ?> days before a hard bounce.</span>
        <a class="audience-button" href="<?= $h($url(['view'=>'contact','id'=>array_key_first($cleanedReviews)])) ?>">Review Next</a>
    <?php else: ?><span>No addresses awaiting review</span><?php endif; ?>
</div>
<?php endif; ?>
</div>
</div>
<section class="audience-table-card" aria-label="Connections" data-audience-results>
    <div class="audience-table-tools"><span class="audience-matching-count<?= $filters['archived']==='0'&&!$hasFilters?' is-aggregate':'' ?>"><?= number_format($total) ?> matching <?= $filters['archived']==='1'?'archived ':'' ?><?= $total === 1 ? 'connection' : 'connections' ?></span><div><button type="button" class="text-button audience-columns-trigger" popovertarget="columns" aria-haspopup="dialog">Columns <?php audienceNavIcon('chevron'); ?></button>
        <?php if($canExport): ?><form method="post" id="people-export"><?= $csrf ?><?php audienceInputs($baseForm+$query+['action'=>'queue_export','selection_scope'=>'all']); ?><span data-export-selection></span><button data-button="secondary" type="submit" data-export-label data-export-base-label="<?= $hasFilters?'Export Segment':'Export Connections' ?>"><?= $hasFilters?'Export Segment':'Export Connections' ?></button></form><?php endif; ?>
    </div></div>
    <?php if($canManage): ?><div class="audience-bulk-toolbar" hidden data-bulk-toolbar><span data-selection-count>0 connections selected</span><button data-button="secondary" data-select-matches type="button">Select All<?= $total > 1 ? ' ' . number_format($total) : '' ?></button><button data-button="secondary" type="button" data-open-dialog="bulk-people">Actions ⌄</button><button data-button="tertiary" data-clear-selection type="button">Clear Selection</button></div><?php endif; ?>
    <div class="audience-table-scroll" tabindex="0" role="region" aria-label="Connections Table"><table data-mm-paginated-table class="data-table audience-table" data-people-table><thead><tr>
        <?php if($canManage): ?><th class="selection-cell"><input type="checkbox" data-select-page aria-label="Select This Page"></th><?php endif; ?>
        <?php foreach($columns as$key=>$label): ?><th scope="col" data-column="<?= $h($key) ?>"<?= !in_array($key,$defaultConnectionColumns,true)?' hidden':'' ?><?= in_array($key,$sortColumns,true)?' aria-sort="'.($sort===$key?($direction==='asc'?'ascending':'descending'):'none').'"':'' ?>><?php if(in_array($key,$sortColumns,true)): ?><a href="<?= $h($url(array_replace($query,['sort'=>$key,'direction'=>$sort===$key&&$direction==='asc'?'desc':'asc']))) ?>"><?= $h($label) ?><?= $sort===$key?($direction==='asc'?' ↑':' ↓'):'' ?></a><?php else: ?><?= $h($label) ?><?php endif; ?></th><?php endforeach; ?>
    </tr></thead><tbody>
    <?php foreach($rows as$row): $custom=audienceJson($row['custom_json']); $identity=$row['email'] ?? (trim($row['first_name'].' '.$row['last_name']) ?: 'Subsplash Donor #'.$row['id']); ?><tr data-connection-row>
        <?php if($canManage): ?><td class="selection-cell"><input type="checkbox" data-person-select value="<?= (int)$row['id'] ?>" aria-label="Select <?= $h($identity) ?>"></td><?php endif; ?>
        <?php foreach($columns as$key=>$label): ?><td data-column="<?= $h($key) ?>"<?= !in_array($key,$defaultConnectionColumns,true)?' hidden':'' ?>>
            <?php if($key==='email'): ?>
                <?php if(isset($connectionBadges[$row['id']])) audienceRecurringBadge($connectionBadges[$row['id']]); ?>
                <a data-connection-link href="<?= $h($url(['view'=>'contact','id'=>$row['id']])) ?>"><?= $h($identity) ?></a>
                <?php if(isset($cleanedReviews[$row['id']])): ?>
                    <a class="cleaned-review-badge" href="<?= $h($url(['view'=>'contact','id'=>$row['id']])) ?>" aria-label="Review <?= $h($row['email']) ?>">Review</a>
                <?php endif; ?>
            <?php elseif($key==='tags'): $connectionTags=$rowTags[$row['id']]; foreach(array_slice($connectionTags,0,3)as$tag): ?><a class="audience-tag" href="<?= $h($url(['tags'=>[$tag['id']]])) ?>"><?= $h($tag['name']) ?></a><?php endforeach; ?><?php if(count($connectionTags)>3): ?><a class="audience-more-tags" href="<?= $h($url(['view'=>'contact','id'=>$row['id']])) ?>" aria-label="View <?= count($connectionTags)-3 ?> More Tags" title="<?= $h(implode(', ',array_column(array_slice($connectionTags,3),'name'))) ?>">+ <?= count($connectionTags)-3 ?></a><?php endif; ?>
            <?php elseif(str_starts_with($key,'group:')): foreach($rowGroups[$row['id']]as$group): if((string)$group['category_id']!==substr($key,6))continue; ?><span class="audience-tag" title="<?= $h($group['category']) ?>"><?= $h($group['name']) ?></span><?php endforeach; ?>
            <?php elseif($key==='email_status'): ?><span class="audience-status <?= $h($row[$key]) ?>"><?= $h(\Dnr\Domain\ReferenceData::label($row[$key])) ?></span>
            <?php elseif($key==='all_time_giving'): ?>$<?= $h(number_format((float)($row[$key] ?? 0), 2, '.', ',')) ?>
            <?php elseif(str_starts_with($key,'custom:')): $v=$custom[substr($key,7)]??''; ?><?= $h(is_array($v)?implode(', ',$v):$v) ?>
            <?php else: ?><?= $h(in_array($key,['created_at','updated_at'],true)?formatUserTimestamp($row[$key],'Y-m-d H:i'):$row[$key]) ?><?php endif; ?>
        </td><?php endforeach; ?>
    </tr><?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="<?= count($columns)+($canManage?1:0) ?>" class="audience-empty"><h2><?= (int)($counts['records']??$counts['total'])===0?'Build Your Audience':'No Connections Found' ?></h2><p><?= (int)($counts['records']??$counts['total'])===0?'Import your connections or add a connection to get started.':'Try another search or change your filters.' ?></p><?php if($canManage): ?><a class="button primary" href="<?= $h($url(['view'=>'import'])) ?>">Import Connections</a><?php endif; ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <?php audiencePagination(['total'=>$total,'page'=>$page,'size'=>$pageSize,'label'=>'Connection Pages','params'=>array_replace($baseForm,$query),'url'=>$url]); ?>
</section>
<div id="columns" class="audience-columns-panel" popover="auto" role="dialog" aria-labelledby="columns-title">
    <div class="dialog-heading"><h2 id="columns-title">Columns</h2><button type="button" popovertarget="columns" popovertargetaction="hide" aria-label="Close Columns">×</button></div>
    <p>Customize how columns appear or go to <a href="<?= $h($url(['view'=>'fields'])) ?>">audience fields</a> to add new audience fields.</p>
    <p class="sr-only" id="columns-reorder-help">Drag a handle to reorder a column, or focus its handle and press the Up or Down arrow key. Select Apply to save changes.</p>
    <div data-column-list><?php foreach($columns as$key=>$label): ?><div class="column-choice" data-column-choice="<?= $h($key) ?>"><label class="audience-check"><input type="checkbox" data-column-toggle="<?= $h($key) ?>"<?= in_array($key,$defaultConnectionColumns,true)?' checked':'' ?><?= $key==='email'?' disabled':'' ?>><span><?= $h($label) ?></span></label><?php if($key!=='email'): ?><button type="button" class="column-drag-handle" data-column-drag aria-label="Reorder <?= $h($label) ?>" aria-describedby="columns-reorder-help"><?php audienceNavIcon('grip'); ?></button><?php endif; ?></div><?php endforeach; ?></div>
    <p class="sr-only" role="status" data-column-announcement></p>
    <div class="columns-footer"><button data-button="secondary" type="button" class="primary" data-apply-columns>Apply</button></div>
</div>

<datalist id="connection-search-options"><?= audienceSearchOptions(array_merge(array_column($rows,'email'),array_map(static fn($row)=>trim($row['first_name'].' '.$row['last_name']),$rows))) ?></datalist>

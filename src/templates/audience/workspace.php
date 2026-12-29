<?php
require_once __DIR__.'/../../audience_pagination.php';
require_once __DIR__.'/../../audience_rendering_helpers.php';
$baseForm=[];
$isFlowView=in_array($view,['automations','flow','flow-templates','flow-report'],true);
$isCollectionView=in_array($view,['forms','form','form-settings','landing-pages','surveys','collection-report','preferences','collection-create'],true);
$collectionKind=$resource['kind']??($view==='collection-create'?($creationKind??''):null);
$isFormsView=($view==='collection-create'&&!in_array($creationKind??'',['survey','landing','preferences'],true))||in_array($view,['forms','form-settings'],true)||($isCollectionView&&isset($resource)&&in_array($resource['kind'],['hosted','embedded','popup'],true));
$isCampaignView=$view==='landing-pages'||($isCollectionView&&$collectionKind==='landing')||in_array($view,['campaigns','campaign','templates','campaign-manager','campaign-plan','campaign-review','campaign-send','campaign-delivery','delivery'],true);$isAiAnalytics=$view==='assistant'&&($aiMode??'content')==='analytics';$isAiWriting=$view==='assistant'&&!$isAiAnalytics;$isContentView=in_array($view,['content','brand'],true)||$isAiWriting;
if (in_array($view, ['tags','groups'], true)) require __DIR__.'/definition-list.php';
$titleStatus = (in_array($view, ['tags','groups','segments'], true) && $definitionArchiveAvailable)
    || (in_array($view, ['surveys','preferences'], true) && $available);
$analyticsAiQuery=['view'=>'assistant','mode'=>'analytics'];
if(in_array($view,['home','analytics'],true)&&($section??'')!=='giving'){
    $analyticsAiQuery+=array_intersect_key($window,array_flip(['start','end','compare','bots','channel','messages_mode','messages','segment']));
    if($view==='analytics')$analyticsAiQuery+=['dataset'=>$definition['dataset']??($section==='audience'?'audience':($section==='conversions'?'forms':'email')),'source'=>$source];
}
?>
<body class="audience-app<?= $view==='form'?' audience-collection-editor-mode':'' ?><?= $view==='contacts'?' audience-connections-mode':'' ?><?= $isFlowView?' audience-flow-workspace':'' ?><?= $isAiAnalytics?' audience-analytics-ai-mode':'' ?><?= $isAiWriting?' audience-writing-ai-mode':'' ?><?= $view==='manual'?' audience-manual-mode':'' ?>" data-mm-workspace="workspace" data-audience-key="<?= $h($themeKey) ?>"<?= $view==='brand'?' data-mm-brand-kit':'' ?><?= $view==='campaigns'?' data-mm-campaign-list':'' ?><?php if($view==='assistant' && !empty($aiConfig['history']['items'])): ?> data-mm-history-key="<?= $h('moed-audience-ai-history-reset-'.$aiConfig['key'].'-'.$aiMode) ?>"<?php endif; ?>>
<?php renderScript('assets/js/audience-layout-init.min.js',false); ?>
<?php include __DIR__.'/../deployment-notice.php'; ?>
<?php include __DIR__.'/../admin-unlock-banner.php'; ?>
<?php include __DIR__.'/../role-preview-banner.php'; ?>
<a class="audience-skip" href="#audience-content">Skip to Main Content</a>
<header class="audience-topbar">
    <button type="button" class="audience-mobile-menu-button" data-audience-nav-toggle aria-controls="audience-sidebar" aria-expanded="false" aria-label="Open MessageMonkey Navigation"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
    <div class="audience-brand">
        <a class="audience-logo-wrap" href="<?= $h($url(['view'=>'home'])) ?>" data-audience-logo data-dashboard-url="dashboard.php" aria-label="MessageMonkey Home" title="MessageMonkey Home (Ctrl-Click for MOED Dashboard)"><?php readfile(__DIR__.'/../../assets/audience-logo-transparent.svg'); ?></a>
        <a class="audience-brand-logo" href="dashboard.php" aria-label="Return to MOED Dashboard" title="Return to MOED Dashboard">
            <?php require __DIR__ . '/../navigation-logo.php'; ?>
        </a>
    </div>
    <button type="button" class="audience-global-search" data-global-search-open aria-label="Search MessageMonkey" aria-haspopup="dialog" aria-controls="audience-search"><?php audienceNavIcon('search'); ?><span>Search...</span></button>
    <?php include __DIR__.'/account-tools.php'; ?>
</header>
<button type="button" class="audience-sidebar-backdrop" data-audience-nav-backdrop aria-label="Close MessageMonkey Navigation" tabindex="-1" hidden></button>
<aside id="audience-sidebar" class="audience-sidebar" aria-label="MessageMonkey Navigation">
    <button type="button" class="audience-sidebar-close" data-audience-nav-close>Close Navigation</button>
    <?php if($canManage): ?><a aria-label="Create Campaign" class="audience-create"<?= audienceTooltip('Create Campaign') ?> href="<?= $h($url(['view'=>'campaigns','create'=>1])) ?>"<?= in_array($view,['campaigns','campaign'],true)?' data-open-dialog="campaign-create"':'' ?>><?php audienceSidebarIcon('create'); ?><span>Create Campaign</span></a><?php endif; ?>
    <nav>
        <?php foreach(['Home'=>'home','Campaigns'=>'campaigns','Automations'=>'automations','Forms'=>'forms']as$label=>$icon): ?><?php if($label==='Home'): ?><a aria-label="Home" class="audience-nav-item<?= $view==='home'?' selected':'' ?>" href="<?= $h($url(['view'=>'home'])) ?>"<?= $view==='home'?' aria-current="page"':'' ?><?= audienceTooltip('Home') ?>><?php audienceSidebarIcon('home'); ?><span>Home</span></a><?php continue; endif; ?><?php if($label==='Automations'): ?><a aria-label="Automations" class="audience-nav-item<?= $isFlowView?' selected':'' ?>" href="<?= $h($url(['view'=>'automations'])) ?>"<?= $view==='automations'?' aria-current="page"':'' ?><?= audienceTooltip('Automations') ?>><?php audienceSidebarIcon('automations'); ?><span>Automations</span></a><?php if($isFlowView): ?><div class="audience-subnav"><a href="<?= $h($url(['view'=>'flow-templates'])) ?>"<?= $view==='flow-templates'?' aria-current="page"':'' ?><?= audienceTooltip('Flow Templates') ?>>Flow Templates</a></div><?php endif; ?><?php continue; endif; ?><?php if($label==='Forms'): ?><a aria-label="Forms" class="audience-nav-item<?= $isFormsView?' selected':'' ?>" href="<?= $h($url(['view'=>'forms'])) ?>"<?= $isFormsView?' aria-current="page"':'' ?><?= audienceTooltip('Forms') ?>><?php audienceSidebarIcon('forms'); ?><span>Forms</span></a><?php continue; endif; ?><?php if($label==='Campaigns'): ?><a aria-label="Campaigns" class="audience-nav-item<?= $isCampaignView?' selected':'' ?>" href="<?= $h($url(['view'=>'campaigns'])) ?>"<?= $isCampaignView?' aria-current="page"':'' ?><?= audienceTooltip('Campaigns') ?>><?php audienceSidebarIcon('campaigns'); ?><span>Campaigns</span></a><?php if($isCampaignView): ?><div class="audience-subnav campaign-subnav"><a href="<?= $h($url(['view'=>'landing-pages'])) ?>"<?= $view==='landing-pages'||($isCollectionView&&$collectionKind==='landing')?' aria-current="page"':'' ?><?= audienceTooltip('Landing Pages') ?>>Landing Pages</a><a href="<?= $h($url(['view'=>'campaign-manager'])) ?>"<?= in_array($view,['campaign-manager','campaign-plan'],true)?' aria-current="page"':'' ?><?= audienceTooltip('Campaign Manager') ?>>Campaign Manager</a><a href="<?= $h($url(['view'=>'templates','tab'=>'saved'])) ?>"<?= $view==='templates'?' aria-current="page"':'' ?><?= audienceTooltip('Email Templates') ?>>Email Templates</a><?php if($canDelete): ?><a href="<?= $h($url(['view'=>'delivery'])) ?>"<?= $view==='delivery'?' aria-current="page"':'' ?><?= audienceTooltip('Email Delivery') ?>>Email Delivery</a><?php endif; ?></div><?php endif; ?><?php continue; endif; ?><span class="audience-nav-item unavailable" aria-label="<?= $h($label) ?>" aria-disabled="true" tabindex="0"<?= audienceTooltip($label) ?>><?php audienceSidebarIcon($icon); ?><span><?= $label ?></span></span><?php endforeach; ?>
        <a aria-label="Audience" class="audience-nav-item<?= !in_array($view,['home','analytics','assistant','manual'],true)&&!$isCampaignView&&!$isContentView&&!$isAiAnalytics&&!$isFormsView&&!$isFlowView?' selected':'' ?>"<?= audienceTooltip('Audience') ?> href="<?= $h($url()) ?>"<?= in_array($view,['contacts','contact'],true)?' aria-current="page"':'' ?>><?php audienceSidebarIcon('audience'); ?><span>Audience</span></a>
        <div class="audience-subnav"<?= in_array($view,['home','analytics','manual'],true)||$isCampaignView||$isContentView||$isAiAnalytics||$isFormsView||$isFlowView?' hidden':'' ?>>
            <?php if($canManage): ?><a href="<?= $h($url(['view'=>'subsplash'])) ?>"<?= $view==='subsplash'?' aria-current="page"':'' ?><?= audienceTooltip('Subsplash Sync', audienceCanConfigureSubsplash($canDelete)) ?>>Subsplash Sync</a><?php endif; ?>
            <?php foreach(['notes'=>'Notes','tags'=>'Tags','segments'=>'Segments','groups'=>'Groups']as$key=>$label): ?><a href="<?= $h($url(['view'=>$key])) ?>"<?= audienceTooltip($label) ?><?= $view===$key?' aria-current="page"':'' ?>><?= $label ?></a><?php endforeach; ?>
            <?php foreach(['surveys'=>'Surveys','preferences'=>'Preferences']as$key=>$label): ?><a href="<?= $h($url(['view'=>$key])) ?>"<?= $view===$key||($isCollectionView&&$collectionKind===($key==='surveys'?'survey':'preferences'))?' aria-current="page"':'' ?><?= audienceTooltip($label) ?>><?= $label ?></a><?php endforeach; ?><?php if($canManage): ?><a href="<?= $h($url(['view'=>'inbox'])) ?>"<?= audienceTooltip('Inbox') ?>>Inbox</a><?php endif; ?>
        </div>
        <a class="audience-nav-item<?= $isContentView&&!$isAiWriting?' selected':'' ?>" href="<?= $h($url(['view'=>'content'])) ?>" aria-label="Content"<?= audienceTooltip('Content') ?>><?php audienceSidebarIcon('content-studio'); ?><span>Content</span></a><?php if(in_array($view,['content','brand'],true)): ?><div class="audience-subnav"><a href="<?= $h($url(['view'=>'content'])) ?>"<?= $view==='content'?' aria-current="page"':'' ?><?= audienceTooltip('My Files') ?>>My Files</a><a href="<?= $h($url(['view'=>'brand'])) ?>"<?= $view==='brand'?' aria-current="page"':'' ?><?= audienceTooltip('Brand Kit') ?>>Brand Kit</a></div><?php endif; ?><a class="audience-nav-item<?= $view==='analytics'?' selected':'' ?>" href="<?= $h($url(['view'=>'analytics'])) ?>" aria-label="Analytics"<?= $view==='analytics'?' aria-current="page"':'' ?><?= audienceTooltip('Analytics') ?>><?php audienceSidebarIcon('analytics'); ?><span>Analytics</span></a><?php if($view==='analytics'): ?><div class="audience-subnav"><a href="<?= $h($url(['view'=>'analytics'])) ?>"<?= $section==='email'?' aria-current="page"':'' ?><?= audienceTooltip('Email Dashboard') ?>>Email Dashboard</a><?php if($canManage): ?><a href="<?= $h($url(['view'=>'analytics','section'=>'giving'])) ?>"<?= $section==='giving'?' aria-current="page"':'' ?><?= audienceTooltip('Giving Dashboard') ?>>Giving Dashboard</a><?php endif; ?><a href="<?= $h($url(['view'=>'analytics','section'=>'audience'])) ?>"<?= $section==='audience'?' aria-current="page"':'' ?><?= audienceTooltip('Audience Growth') ?>>Audience</a><a href="<?= $h($url(['view'=>'analytics','section'=>'conversions'])) ?>"<?= $section==='conversions'?' aria-current="page"':'' ?><?= audienceTooltip('Conversion Insights') ?>>Conversion Insights</a><?php foreach(['reports'=>'Custom Reports','activity'=>'Recipient Activity','links'=>'Link Performance','devices'=>'Locations and Clients','locations'=>'Interaction Locations','insights'=>'Benchmarks and Timing']as$reportSection=>$label): ?><a href="<?= $h($url(['view'=>'analytics','section'=>$reportSection])) ?>"<?= $section===$reportSection||($reportSection==='reports'&&$section==='custom')?' aria-current="page"':'' ?><?= audienceTooltip($label) ?>><?= $h($label) ?></a><?php endforeach; ?></div><?php endif; ?>
        <a class="audience-nav-item<?= $isAiAnalytics?' selected':'' ?>" href="<?= $h($url($analyticsAiQuery)) ?>" aria-label="Ask Analytics AI"<?= $isAiAnalytics?' aria-current="page"':'' ?><?= audienceTooltip('Ask Analytics AI') ?>><?php audienceSidebarIcon('analytics-ai'); ?><span>Ask Analytics AI</span></a>
        <?php if($canManage): ?><a class="audience-nav-item<?= $isAiWriting?' selected':'' ?>" href="<?= $h($url(['view'=>'assistant','mode'=>'content'])) ?>" aria-label="Write with AI"<?= $isAiWriting?' aria-current="page"':'' ?><?= audienceTooltip('Write with AI') ?>><?php audienceSidebarIcon('writing-ai'); ?><span>Write with AI</span></a><?php endif; ?>
        <a class="audience-nav-item audience-manual-link<?= $view==='manual'?' selected':'' ?>" href="<?= $h($url(['view'=>'manual'])) ?>" aria-label="User Manual"<?= $view==='manual'?' aria-current="page"':'' ?><?= audienceTooltip('User Manual') ?>><?php audienceSidebarIcon('manual'); ?><span>User Manual</span></a>
        <button type="button" class="audience-nav-item" data-theme-toggle aria-label="Switch to Dark Theme" data-audience-tooltip="Switch the theme on this screen. Press Shift + Control + Command + L to switch all MOED and MessageMonkey screens.">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path fill="currentColor" d="M12 3a9 9 0 0 0 0 18Z"/></svg>
            <span class="theme-label">Dark Theme</span>
        </button>
    </nav>
    <?php include dirname(__DIR__) . '/quick-jump.php'; ?>
    <?php (require dirname(__DIR__) . '/phone-pages.php')($canManage, $canDelete); ?>
    <div class="audience-sidebar-footer">
        <button type="button" class="audience-sidebar-toggle" data-sidebar-toggle aria-controls="audience-sidebar" aria-expanded="true" aria-label="Minimize Navigation"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" fill="none" stroke="currentColor" stroke-width="2"/><path d="M4 5h6v14H4z" fill="var(--audience-primary)"/><path d="M10 4v16" stroke="currentColor" stroke-width="2"/></svg></button>
    </div>
</aside>
<main id="audience-content" class="audience-content">
    <div class="audience-page-heading<?= match ($view) {
        'home' => ' analytics-home-heading audience-sticky-heading',
        'campaigns' => ' campaign-list-heading audience-sticky-heading',
        'campaign' => ' campaign-editor-heading audience-sticky-heading',
        'tags', 'segments', 'groups' => ' audience-definition-heading audience-sticky-heading',
        default => ' audience-sticky-heading',
    } ?>">
        <?php if($view==='flow-templates'&&!empty($flowPreview)): ?><div class="flow-preview-heading"><a href="<?= $h($url(['view'=>'flow-templates'])) ?>" data-flow-catalog-back aria-label="Back to Flow Templates">←</a><div><nav class="flow-preview-breadcrumbs" aria-label="Breadcrumbs"><a href="<?= $h($url(['view'=>'automations'])) ?>">Automation Flows</a><span>/</span><a data-flow-catalog-back href="<?= $h($url(['view'=>'flow-templates'])) ?>">Flow Templates</a></nav><h1><?= $h($pageTitle) ?></h1></div></div><?php else: ?><div<?= $view==='form'?' class="collection-editor-heading"':($view==='campaign'?' class="campaign-editor-title"':'') ?>>
            <?php if($view==='form'): ?><a class="collection-editor-back" href="<?= $h($url(['view'=>'forms'])) ?>" aria-label="Back to Forms" title="Back to Forms">←</a><a class="audience-logo-wrap collection-editor-logo" href="<?= $h($url(['view'=>'home'])) ?>" data-audience-logo data-dashboard-url="dashboard.php" aria-label="MessageMonkey Home" title="MessageMonkey Home (Ctrl-Click for MOED Dashboard)"><?php readfile(__DIR__.'/../../assets/audience-logo-transparent.svg'); ?></a><?php endif; ?>
            <h1><?= $h($pageTitle) ?><?php if($isAiAnalytics): ?><span class="analytics-ai-beta">Beta</span><?php endif; ?></h1>
            <?php if($view==='contact' && $id): ?>
                <span class="audience-record-state<?= $contact['is_archived']?' is-archived':'' ?>"><?= $contact['is_archived']?'Archived':'Active' ?></span>
            <?php endif; ?>
            <?php if ($titleStatus) require __DIR__.'/list-status.php'; ?>
        <?php if($view==='campaign'&&$canManage&&$campaign['status']==='draft'&&audienceCampaignCanRename($campaign)): ?>
                <button data-button="secondary" type="button" data-campaign-op="rename"
                    data-campaign-row="<?= $campaignJson(array_intersect_key($campaign,array_flip(['id','name','version']))) ?>"
                    aria-label="Rename <?= $h($campaign['name']) ?>">Rename</button>
            <?php endif; ?>
        </div><?php endif; ?>
        <?php if($view==='home'): ?><div class="analytics-home-date-tools"><?php include __DIR__.'/analytics-filters.php'; ?></div><?php include __DIR__.'/analytics-range-summary.php'; ?><?php endif; ?>
        <div class="audience-actions">
        <?php if($isFlowView): ?>
        <?php if($canManage&&$view==='flow-templates'&&$flowPreview): ?><form method="post"><?= $csrf ?><?php audienceInputs(['action'=>'flow_create','template'=>$flowPreview,'name'=>audienceFlowTemplates()[$flowPreview]['name']]); ?><button class="primary">Use This Flow</button></form>
        <?php elseif($canManage&&in_array($view,['automations','flow-templates'],true)): ?><button data-button="secondary" data-open-dialog="flow-create">Build from Scratch</button><?php if($view==='automations'): ?><a class="audience-button flow-template-choice" href="<?= $h($url(['view'=>'flow-templates'])) ?>">Choose Flow Template</a><?php endif; ?>
        <?php elseif($flow&&!empty($flow['deleted_at'])): ?><span class="campaign-status">Archived</span><a class="audience-button" href="<?= $h($url(['view'=>'automations','trash'=>'1'])) ?>">Back to Archived</a><?php if($canManage): ?><form method="post"><?= $csrf ?><?php audienceInputs(['action'=>'flow_operation','id'=>$id,'version'=>$flow['version'],'operation'=>'restore']); ?><button data-button="secondary">Restore as Draft</button></form><?php endif; ?><?php if($canDelete): ?><button data-button="destructive" type="button" data-flow-lifecycle="delete" data-flow-record='<?= $h(json_encode(array_intersect_key($flow,array_flip(['id','name','version'])),JSON_THROW_ON_ERROR)) ?>' data-open-dialog="flow-delete" data-admin-unlock-required>Delete Permanently</button><?php endif; ?>
        <?php elseif($canManage&&$flow): ?>
        <span class="campaign-status"><?= $flow['state']==='running'?'Active':$h(\Dnr\Domain\ReferenceData::label($flow['state'])) ?></span>
        <?php if($flow['state']==='running'): ?><form method="post" data-confirm="Pause this flow? Connections keep their positions while it is paused."><?= $csrf ?><?php audienceInputs(['action'=>'flow_operation','id'=>$id,'version'=>$flow['version'],'operation'=>'pause']); ?><button data-button="secondary">Pause &amp; Edit</button></form>
        <?php else: ?><?php if($view==='flow'): ?><button type="button" class="audience-history-action" data-flow-undo aria-label="Undo" title="Undo"><?php audienceNavIcon('undo'); ?></button><button type="button" class="audience-history-action" data-flow-redo aria-label="Redo" title="Redo"><?php audienceNavIcon('redo'); ?></button><button data-button="primary" type="button" data-flow-save>Save</button><button type="button" class="primary" data-flow-review><?= $flow['state']==='paused'?'Turn Back On':'Continue' ?></button><?php else: ?><a class="audience-button" href="<?= $h($url(['view'=>'flow','id'=>$id])) ?>">Edit Flow</a><?php endif; ?><?php endif; ?><button data-button="secondary" type="button" data-flow-lifecycle="archive" data-flow-record='<?= $h(json_encode(array_intersect_key($flow,array_flip(['id','name','version'])),JSON_THROW_ON_ERROR)) ?>' data-open-dialog="flow-archive">Archive</button>
        <?php endif; ?>
        <?php elseif($isCollectionView): require __DIR__.'/collection-actions.php'; ?>
        <?php elseif($view==='home'&&$canManage): ?><details class="audience-menu"><summary class="audience-home-hover">Quick Actions <span aria-hidden="true">⌄</span></summary><div><a href="<?= $h($url(['view'=>'import'])) ?>">Import Connections</a><a href="<?= $h($url(['view'=>'contact'])) ?>">Add a Single Connection</a><a href="<?= $h($url(['view'=>'automations'])) ?>">Create Automation</a></div></details><a class="audience-button primary" href="<?= $h($url(['view'=>'campaigns','create'=>1])) ?>">Create Email</a><?php elseif($view==='campaigns'): include __DIR__.'/campaign-list-heading.php'; ?>
        <?php elseif($view==='templates'&&$canManage): ?><button data-button="secondary" type="button" data-open-dialog="template-package-import">Import Template</button><button data-button="secondary" type="button" data-template-legacy>Create a Legacy Template</button><button data-button="secondary" type="button" data-template-import>Code Your Own</button><form method="post"><?= $csrf ?><?php audienceInputs(['action'=>'template_create','starter'=>'blank']); ?><button class="primary">Create from Scratch</button></form>
        <?php elseif(in_array($view,['campaign-manager','campaign-plan'],true)&&$canManage): ?><button data-button="secondary" data-open-dialog="campaign-plan-editor"><?= $view==='campaign-plan'?'Campaign Settings':'Create Campaign' ?></button><button class="primary" data-touchpoint-new>Add Touchpoint</button>
        <?php elseif($view==='campaign'): ?><button data-button="secondary" type="button" data-open-dialog="campaign-tracking" aria-label="Settings and Tracking">Settings &amp; Tracking</button><button data-button="secondary" type="button" data-open-dialog="campaign-team-share">Share</button><a data-button="tertiary" class="audience-button" href="<?= $h($url(['view'=>'campaigns'])) ?>">Finish Later</a><?php if($campaign['status']==='draft'&&($canSend??false)): ?><a class="audience-button primary" href="<?= $h($url(['view'=>'campaign-send','id'=>$id])) ?>"><?= ($campaign['draft']['send_time']['mode']??'now')==='schedule'?'Schedule':'Send' ?></a><?php elseif(!empty($delivery)): ?><a class="audience-button primary" href="<?= $h($url(['view'=>'campaign-delivery','id'=>$id])) ?>">View Delivery</a><?php endif; ?>
        <?php elseif($view==='contacts'): ?>
            <details class="audience-menu"><summary aria-label="Manage Audience">•••</summary><div>
                <?php foreach(['settings'=>'Audience Settings','fields'=>'Fields and Merge Tags','groups'=>'Groups']as$v=>$label): ?><a href="<?= $h($url(['view'=>$v])) ?>"><?= $label ?></a><?php endforeach; ?>
                <a href="<?= $h($url(['archived'=>'1'])) ?>">Archived Connections</a>
                <?php if($canManage): ?><a href="<?= $h($url(['view'=>'jobs','kind'=>'import'])) ?>">Import History</a><a href="<?= $h($url(['view'=>'jobs','kind'=>'export'])) ?>">Export History</a><button data-button="destructive" type="button" data-open-dialog="unsubscribe-emails">Unsubscribe Emails</button><?php endif; ?>
            </div></details>
            <?php if($canManage): ?><details class="audience-menu primary"><summary>Add Connections <span aria-hidden="true">⌄</span></summary><div><a href="<?= $h($url(['view'=>'import'])) ?>">Import Connections</a><a href="<?= $h($url(['view'=>'contact'])) ?>" data-open-dialog="add-person">Add a Single Connection</a></div></details><?php endif; ?>
        <?php elseif($view==='tags'&&$canManage): ?><button data-button="secondary" data-open-dialog="bulk-tag">Bulk Tag</button><button class="primary" data-tag-edit='{"id":0,"version":0,"name":""}'>Create New Tag</button>
        <?php elseif($view==='groups'&&$canManage): ?><button class="primary" data-group-edit='{"id":0,"version":0,"name":"","display_type":"checkboxes","options":[]}'>Create Group</button>
        <?php elseif($view==='fields'&&$canManage): ?><button class="primary" data-field-edit='{"id":0,"version":0,"field_type":"text","is_public":1}'>Create a New Field</button>
        <?php elseif($view==='segments'&&$canManage): ?><button class="primary" data-segment-new>Create Segment</button>
        <?php elseif($view==='contact'&&$id): ?>
            <details class="audience-menu primary"><summary>Actions ⌄</summary><div>
                <?php if($canExport): ?><a href="<?= $h($url(['view'=>'contact','id'=>$id,'export'=>'person'])) ?>">Export</a><?php endif; ?>
                <?php if($canManage): ?><button data-button="secondary" data-person-operation="<?= $contact['is_archived']?'restore':'archive' ?>"><?= $contact['is_archived']?'Unarchive':'Archive' ?></button><button data-button="destructive" data-person-operation="unsubscribe">Unsubscribe (Email)</button><?php if($canDelete): ?><button class="danger-text" data-person-operation="delete" data-admin-unlock-required title="Permanently Delete (Admin Unlock Required)">Permanently Delete</button><?php endif; ?><?php endif; ?>
            </div></details>
        <?php endif; ?>
        </div>
    </div>
    <div class="audience-page-body">
    <?php if($message!==''): ?><p class="audience-notice success" role="status"><?= $h($message) ?></p><?php endif; ?>
    <?php if($error!==''): ?><p class="audience-notice error" role="alert" tabindex="-1" data-operation-error><?= $h($error) ?></p><?php endif; ?>
    <?php include __DIR__.'/'.match($view){'subsplash'=>'subsplash.php','notifications'=>'notification-history.php','notes'=>'notes.php','manual'=>'manual.php','assistant'=>'ai.php','home'=>'analytics.php','analytics'=>$section==='giving'?'giving-dashboard.php':'analytics-dashboard.php','automations','flow','flow-templates','flow-report'=>'flows.php','forms','form','form-settings','landing-pages','surveys','collection-report','preferences','collection-create'=>'collection.php','templates'=>'email-templates.php','campaigns','campaign'=>'campaigns.php','campaign-manager','campaign-plan'=>'campaign-manager.php','campaign-review'=>'campaign-review.php','campaign-send','campaign-delivery'=>'campaign-delivery.php','content','brand'=>'content.php','delivery'=>'delivery-setup.php','contact'=>'person.php','tags','groups','fields','settings'=>'manage.php','segments'=>'segments.php','import','jobs','job'=>'imports.php',default=>'people.php'}; ?>
    </div>
    <?php
    if (!$isAiAnalytics && !$isAiWriting && !in_array($view, ['form','contacts'], true)) {
        $showFooterDedication = $view === 'home';
        include __DIR__ . '/../app-footer.php';
    }
    ?>
</main>
<?php include __DIR__.'/search.php'; ?>
<?php if($canManage&&!in_array($view,['home','analytics','assistant','manual','notifications','notes','subsplash'],true)&&!$isCampaignView&&!$isContentView&&!$isCollectionView&&!$isFlowView)include __DIR__.'/dialogs.php'; ?>
<?php if($canManage&&$view==='contacts'): $personModal=true; ?>
<dialog id="add-person" class="audience-wide-dialog" aria-labelledby="add-person-title"><div class="dialog-heading"><h2 id="add-person-title">Add a Connection</h2><button type="button" data-close-dialog aria-label="Close">×</button></div><?php include __DIR__.'/person-form.php'; ?></dialog>
<?php endif; ?>
<script type="application/json" id="audience-config"><?= json_encode(['recovery'=>$editorRecovery??null,'canDelete'=>$canDelete,'audience'=>$audienceId,'url'=>$url(),'catalog'=>$catalog,'operators'=>audienceRuleOperatorCatalog($catalog),'givingTimezones'=>userTimezoneOptions(),'rules'=>$rules,'currentRules'=>audienceActiveRules($filters,$rules),'listContext'=>$view==='contacts'?['archived'=>$filters['archived'],'sort'=>$sort,'direction'=>$direction,'per_page'=>$pageSize]:[],'segment'=>$segment,'csrf'=>generateCsrfToken(),'job'=>$job?array_intersect_key($job,array_flip(['id','state','total','processed','job_type'])):null],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
<?php include __DIR__.'/../admin-unlock-dialog.php'; ?>
</body>

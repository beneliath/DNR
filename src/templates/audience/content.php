<?php
$contentForm=static function(string $action,array $values=[])use($csrf):void{echo $csrf;audienceInputs(['action'=>$action]+$values);};
$contentFolders=$contentContext['settings']['content_folders']??[];
?>
<nav class="campaign-tabs" aria-label="Content Views"><a href="<?= $h($url(['view'=>'content'])) ?>"<?= $view==='content'?' aria-current="page"':'' ?>>My Files</a><a href="<?= $h($url(['view'=>'brand'])) ?>"<?= $view==='brand'?' aria-current="page"':'' ?>>Brand Kit</a></nav>
<?php if($view==='brand'):
$canEditBrand=$canDelete;
$brandIdentity=audienceBrandIdentity($contentContext['settings'],(string)$audience['name']);
$brandValues=($campaignRecovery['action']??'')==='brand_save'?$campaignRecovery:($brand['styles']??[])+['organization_name'=>$brandIdentity['LIST:COMPANY'],'mailing_address'=>$brandIdentity['LIST:ADDRESS'],'logo'=>$brand['logo']??'','secondary_logo'=>$brand['secondary_logo']??'','web_font'=>$brand['styles']['webFont']??'','web_font_name'=>$brand['web_font_name']??''];
$brandValues['web_font_name']=audienceFontName((string)($brandValues['web_font']??''))?:($brandValues['web_font_name']??'');
?>
<div class="content-brand-layout">
<section class="audience-panel content-brand-settings">
<div class="content-brand-heading"><h2>Your Brand</h2><button type="submit" form="brand-settings-form" class="primary" data-brand-save data-pending-reminder="brand-settings" aria-describedby="brand-unsaved-status"<?= !$canEditBrand?' disabled':'' ?>>Save Brand Settings</button></div>
<p>Set your logos, fonts, colors and button styles. Apply them to a saved template when you are ready.</p>
<form method="post" id="brand-settings-form" data-brand-form data-brand-recovery="<?= ($campaignRecovery['action']??'')==='brand_save'?'1':'0' ?>">
<?php $contentForm('brand_save',['version'=>$contentContext['version']]); ?>
<fieldset<?= !$canEditBrand?' disabled':'' ?>>
<div class="content-brand-sections">
<section class="content-brand-section content-brand-wide" aria-labelledby="brand-organization-title">
<h3 id="brand-organization-title">Organization Details</h3>
<p class="audience-help">Used for your email footer and preview. Enter the organization name and physical mailing address recipients should see.</p>
<div class="content-brand-fields content-brand-identity-fields">
<label>Organization Name<input name="organization_name" maxlength="150" value="<?= $h($brandValues['organization_name']??'') ?>" autocomplete="organization"></label>
<label>Mailing Address<textarea name="mailing_address" rows="3" maxlength="1000" autocomplete="street-address"><?= $h($brandValues['mailing_address']??'') ?></textarea></label>
</div>
</section>
<section class="content-brand-section content-brand-wide" aria-labelledby="brand-logos-title">
<h3 id="brand-logos-title">Logos</h3>
<p class="audience-help">Previews fit each logo’s artwork while preserving its proportions. Saved logos keep their matching dimensions.</p>
<div class="content-brand-logo-grid">
<?php foreach(['logo'=>'Default Logo','secondary_logo'=>'Secondary Logo']as$key=>$label): ?>
<div class="content-brand-upload">
<?php $uploadId='brand-'.$key.'-file';$uploadLabel=$label;$uploadKey=$key;$uploadAccept='image/svg+xml,.svg,image/png,image/jpeg,image/webp';$uploadHelp='SVG up to 2 MB stays vector · PNG, JPEG or WebP up to 20 MB';$uploadTypes='Choose an SVG, PNG, JPEG or WebP logo.';include __DIR__.'/file-drop.php'; ?>
<input type="hidden" name="<?= $key ?>" value="<?= $h($brandValues[$key]??'') ?>">
<div class="content-brand-logo-actions">
<div class="content-brand-logo-stage"<?= empty($brandValues[$key])?' hidden':'' ?>><img class="content-logo-preview" alt="<?= $label ?> Preview" data-content-preview="<?= $key ?>" src="<?= $h($brandValues[$key]??'') ?>"<?= empty($brandValues[$key])?' hidden':'' ?>></div>
<span class="audience-help" data-brand-logo-dimensions="<?= $key ?>"></span>
<button data-button="destructive" type="button" data-content-clear="<?= $key ?>">Remove <?= $label ?></button>
</div>
</div>
<?php endforeach; ?>
</div>
</section>
<section class="content-brand-section content-brand-type-section" aria-labelledby="brand-fonts-title">
<h3 id="brand-fonts-title">Fonts and Text</h3>
<div class="content-brand-fields content-brand-type-fields">
<label>Default Font and Email Fallback<select name="font"><?php foreach(['Arial','Georgia','Verdana','Tahoma','Times New Roman']as$font): ?><option<?= ($brandValues['font']??'Arial')===$font?' selected':'' ?>><?= $font ?></option><?php endforeach; ?></select></label>
<label>Paragraph Size<input type="number" name="fontSize" min="12" max="30" value="<?= (int)($brandValues['fontSize']??16) ?>"></label>
</div>
<div class="content-brand-upload content-brand-font-upload">
<?php $uploadId='brand-font-file';$uploadLabel='Upload a Brand Font';$uploadKey='web_font';$uploadAccept='.woff,.woff2,.ttf';$uploadHelp='WOFF, WOFF2 or TTF · up to 500 KB';$uploadTypes='Choose a WOFF, WOFF2 or TTF font.';$uploadStatus=empty($brandValues['web_font'])?'No file selected.':(!empty($brandValues['web_font_name'])?'Uploaded font: '.$brandValues['web_font_name']:'Uploaded brand font.');include __DIR__.'/file-drop.php';unset($uploadStatus); ?>
<input type="hidden" name="web_font" value="<?= $h($brandValues['web_font']??'') ?>">
<input type="hidden" name="web_font_name" value="<?= $h($brandValues['web_font_name']??'') ?>">
<label class="audience-check"><input type="checkbox" name="font_license" value="1"<?= !empty($brandValues['web_font'])?' checked':'' ?>>My Font License Permits Embedding This Font in Emails</label>
<button data-button="destructive" type="button" data-content-clear="web_font">Remove Uploaded Font</button>
<p class="audience-help">Email clients that do not support embedded fonts use your selected fallback.</p>
</div>
</section>
<section class="content-brand-section content-brand-color-section" aria-labelledby="brand-colors-title">
<h3 id="brand-colors-title">Colors and Buttons</h3>
<?php $brandColorGroups=[
    ['background'=>['Email Background','#f4f4f4'],'body'=>['Content Background','#ffffff'],'text'=>['Text','#24292d']],
    ['link'=>['Links','#007c89'],'button'=>['Button','#007c89'],'buttonText'=>['Button Text','#ffffff']]
];foreach($brandColorGroups as$colorRow=>$colors): ?>
<?php if($colorRow===0): ?><div class="content-color-grid content-brand-primary-colors"><?php else: ?><div class="content-brand-secondary-colors"><div class="content-color-grid"><?php endif; ?>
<?php foreach($colors as$key=>[$label,$default]): ?>
<?php $color=($brandValues[$key]??$default);$color=is_string($color)&&preg_match('/^#[0-9a-f]{6}$/iD',$color)?$color:$default; ?>
<div class="audience-color-field"><span><?= $h($label) ?></span><span class="audience-color-control audience-color-tile" data-brand-color-tile>
    <input type="color" name="<?= $key ?>" value="<?= $h($color) ?>" aria-label="<?= $h($label) ?>">
    <button type="button" class="audience-color-trigger" aria-label="<?= $h($label) ?>" aria-haspopup="dialog" aria-expanded="false"><span class="audience-color-chip" style="background-color:<?= $h($color) ?>"></span><span class="audience-color-code"><?= $h(strtoupper($color)) ?></span></button>
</span></div>
<?php endforeach; ?>
</div>
<?php if($colorRow===1): ?><label class="content-brand-radius">Button Corner Radius<input type="number" name="buttonRadius" min="0" max="50" value="<?= (int)($brandValues['buttonRadius']??4) ?>"></label></div><?php endif; ?>
<?php endforeach; ?>
</section>
</div>
<p role="status" data-content-status></p>
<span id="brand-unsaved-status" class="sr-only" role="status" data-brand-unsaved-status></span>
<div class="dialog-actions"><button type="submit" class="primary" data-brand-save data-pending-reminder="brand-settings" aria-describedby="brand-unsaved-status">Save Brand Settings</button></div>
</fieldset>
</form>
<?php if($canManage): ?>
<section class="content-brand-section content-brand-apply" aria-labelledby="brand-apply-title">
<h3 id="brand-apply-title">Apply to a Template</h3>
<form method="post" data-brand-apply>
<?php $contentForm('brand_apply',['version'=>$brandTemplates[0]['version']??0]); ?>
<div class="content-brand-apply-row">
<label>Saved Template<select name="template_id" required><?php foreach($brandTemplates as$template): ?><option value="<?= $template['id'] ?>" data-version="<?= $template['version'] ?>"><?= $h($template['name']) ?></option><?php endforeach; ?></select></label>
<button data-button="secondary" data-pending-reminder="apply-brand"<?= !$brandTemplates?' disabled':'' ?>>Apply Brand Kit</button>
</div>
<label class="audience-check"><input type="checkbox" name="include_logo" value="1">Add the Default Logo to the Top of a Visual Template</label>
<p class="audience-help">Uses your saved brand settings. Explicit block styles and existing campaign snapshots are preserved; a template revision records the change.</p>
</form>
</section>
<?php endif; ?>
</section>
<aside class="audience-panel"><h2>Brand Preview</h2><iframe class="campaign-email-frame" title="Brand Preview" sandbox="allow-same-origin" srcdoc="<?= $h(audienceDesignPreviewHtml($brandPreview,contentSecurityPolicyNonce(),$brandIdentity)) ?>"></iframe></aside>
</div>
<?php else: $library=$contentLibrary;$fileItem=$contentItem && in_array($contentItem['item_type'],['image','file'],true)?$contentItem:null;$itemValues=($campaignRecovery['action']??'')==='content_save'?$campaignRecovery:($fileItem?['id'=>$fileItem['id'],'version'=>$fileItem['version'],'name'=>$fileItem['name']]+$fileItem['data']:[]); ?>
<div class="section-title"><p>Store images, PDF documents and reusable sections for your emails.</p><div class="audience-actions"><?php if($canManage): ?><button data-button="secondary" type="button" data-open-dialog="content-folder">Manage Folders</button><button type="button" class="primary" data-content-new>Upload</button><?php endif; ?><a href="<?= $h($contentUrl(['trash'=>$library['trash']?'0':'1','page'=>1])) ?>"><?= $library['trash']?'Back to files':'Trash' ?></a></div></div>
<form method="get" class="content-filters mm-search-row"><?php audienceInputs(['view'=>'content','trash'=>$library['trash']?'1':'0','per_page'=>$library['per_page']]); ?><label class="campaign-search"><?php audienceNavIcon('search'); ?><input id="content-list-search" type="search" autocomplete="off" list="content-search-options" name="search" value="<?= $h($library['search']) ?>" placeholder="Search Files" aria-label="Search Files"></label><button type="submit" data-mm-search-text="content-list-search">Search</button><label>Folder:<select name="folder"><option value="">All Folders</option><option value="unfiled"<?= $library['folder']==='unfiled'?' selected':'' ?>>Unfiled</option><?php foreach($contentFolders as$folder): ?><option<?= $library['folder']===$folder?' selected':'' ?>><?= $h($folder) ?></option><?php endforeach; ?></select></label><?php audienceSelectFilter('Type','type',[''=>'All Files','image'=>'Images','file'=>'PDF Documents','section'=>'Saved Sections'],$library['type']); ?><label>Sort By:<select name="sort"><?php foreach(['updated_at'=>'Date Modified','created_at'=>'Date Added','name'=>'File Name','size'=>'File Size']as$key=>$label): ?><option value="<?= $key ?>"<?= $library['sort']===$key?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label><label>Order:<select name="direction"><option value="desc"<?= $library['direction']==='desc'?' selected':'' ?>>Descending</option><option value="asc"<?= $library['direction']==='asc'?' selected':'' ?>>Ascending</option></select></label><label>View:<select name="layout"><option value="grid"<?= $library['layout']==='grid'?' selected':'' ?>>Grid</option><option value="list"<?= $library['layout']==='list'?' selected':'' ?>>List</option></select></label><a class="content-filter-clear mm-clear-all" href="<?= $h($contentUrl(['search'=>'','folder'=>'','type'=>'','sort'=>'updated_at','direction'=>'desc','layout'=>'grid','page'=>1])) ?>">Clear All</a></form>
<form method="post" data-content-selection><?php $contentForm('content_operation',['confirm_delete'=>'']); ?><?php if($canManage): ?><div class="content-bulk"><label class="audience-check"><input type="checkbox" data-content-all>Select This Page</label><span data-content-count>0 selected</span><label>Move To<select name="folder"><option value="">Unfiled</option><?php foreach($contentFolders as$folder): ?><option><?= $h($folder) ?></option><?php endforeach; ?></select></label><?php if(!$library['trash']): ?><button data-button="secondary" name="operation" value="move">Move</button><?php if($canDelete): ?><button data-button="destructive" name="operation" value="delete" data-admin-unlock-required>Move to Trash</button><?php endif; ?><?php else: ?><button data-button="secondary" name="operation" value="restore">Restore</button><?php if($canDelete): ?><button data-button="destructive" name="operation" value="purge" data-admin-unlock-required>Delete Permanently</button><?php endif; ?><?php endif; ?></div><?php endif; ?>
<p class="audience-help">Files in Trash can be restored. Administrators can permanently delete selected files after Admin Unlock. Existing emails keep their inserted copies.</p>
<div class="content-library <?= $library['layout']==='list'?'content-library-list':'' ?>">
<?php foreach($library['items']as$item): ?>
<article<?php if(!$library['trash']): ?> data-content-card data-content-type="<?= $h($item['item_type']) ?>" data-content-id="<?= (int)$item['id'] ?>" data-content-version="<?= (int)$item['version'] ?>" data-content-name="<?= $h($item['name']) ?>" data-content-alt="<?= $h($item['data']['alt']??'') ?>" data-content-link="<?= $h($item['data']['url']??$item['data']['link']??'') ?>" data-content-folder="<?= $h($item['data']['folder']??'') ?>" data-content-rows="<?= (int)$item['row_count'] ?>"<?php endif; ?>>
<?php if(!$library['trash']): ?><a href="<?= $h($contentUrl(['item'=>$item['id']])) ?>" class="content-thumbnail" aria-label="Open <?= $h($item['name']) ?>"><?php if($item['item_type']==='image'): ?><img loading="lazy" decoding="async" src="<?= $h($url(['view'=>'content','api'=>'content_image','id'=>$item['id'],'v'=>$item['version']])) ?>" alt="<?= $h($item['data']['alt']??'') ?>"><?php else: ?><span aria-label="<?= $item['item_type']==='file'?'PDF document':'Saved section' ?>">▤</span><?php endif; ?></a><?php endif; ?>
<div class="content-file-details">
<?php if($canManage): ?><label class="audience-check"><input type="checkbox" name="selected[]" value="<?= $item['id'] ?>" aria-label="Select <?= $h($item['name']) ?>" data-content-select><span class="sr-only"><?= $h($item['name']) ?></span></label><input type="hidden" name="versions[<?= $item['id'] ?>]" value="<?= $item['version'] ?>"><?php endif; ?>
<div><strong><?= $h($item['name']) ?></strong><?php if($fileSize=audienceContentFileSize($item)): ?><small data-content-file-size><?= $h($fileSize) ?></small><?php endif; ?><small><?= $h($item['data']['folder']??'Unfiled') ?> · <?= $h(formatUserTimestamp($item['updated_at'],'Y-m-d H:i')) ?></small><small>Private to this account</small></div>
</div>
</article>
<?php endforeach; ?>
<?php if(!$library['items']): ?><p class="audience-empty">No files found.</p><?php endif; ?>
</div></form>
<?php audiencePagination(['total'=>$library['total'],'page'=>$library['page'],'size'=>$library['per_page'],'label'=>'Content Pages','url'=>$contentUrl]); ?>
<?php if($library['trash']&&$canDelete): ?>
<dialog id="content-delete-confirm" aria-labelledby="content-delete-title" aria-describedby="content-delete-message">
<form method="dialog">
<h2 id="content-delete-title">Permanently Delete Files?</h2>
<p id="content-delete-message" data-content-delete-message>This cannot be undone. Existing emails keep their inserted copies.</p>
<div class="dialog-actions"><button data-button="tertiary" value="cancel" autofocus>Cancel</button><button data-button="destructive" value="delete" class="primary">Delete Permanently</button></div>
</form>
</dialog>
<?php endif; ?>
<?php if($canManage): ?><dialog id="content-folder" aria-labelledby="content-folder-title"><header class="dialog-heading"><h2 id="content-folder-title">Manage Folders</h2><button type="button" data-close-dialog aria-label="Close Folders">×</button></header><form method="post"><?php $contentForm('content_folder',['operation'=>'create','version'=>$contentContext['version']]); ?><label>New Folder Name<input name="name" maxlength="100" required></label><button class="primary">Create Folder</button></form><?php if($contentFolders): ?><hr><form method="post" data-content-folder-form><?php $contentForm('content_folder',['version'=>$contentContext['version']]); ?><label>Folder<select name="name"><?php foreach($contentFolders as$folder): ?><option><?= $h($folder) ?></option><?php endforeach; ?></select></label><label>New Name<input name="new_name" maxlength="100"></label><p class="audience-help">Only empty folders can be deleted. Files in Trash also count.</p><div class="dialog-actions"><button data-button="secondary" data-pending-reminder="rename-folder" name="operation" value="rename">Rename</button><?php if($canDelete): ?><button data-button="destructive" name="operation" value="delete" data-admin-unlock-required>Delete Folder</button><?php endif; ?></div></form><?php endif; ?></dialog><?php endif; ?>
<dialog id="content-edit" class="content-editor" aria-labelledby="content-edit-title"<?= $fileItem||($campaignRecovery['action']??'')==='content_save'?' data-reopen-dialog':'' ?>><header class="dialog-heading"><h2 id="content-edit-title"><?= $fileItem?'Edit File':'Upload File' ?></h2><div class="content-editor-heading-actions"><button type="submit" form="content-file-form" class="primary" data-content-save aria-describedby="content-file-unsaved-status"<?= !$canManage?' disabled':'' ?>>Save File</button><button type="button" data-close-dialog aria-label="Close File">×</button></div></header><?php if(($campaignRecovery['action']??'')==='content_save'): ?><p class="audience-notice error" role="alert"><?= $h($error) ?></p><?php endif; ?><form method="post" action="<?= $h($contentUrl($fileItem?['item'=>$fileItem['id']]:[])) ?>" enctype="multipart/form-data" id="content-file-form" data-content-editor data-content-recovery="<?= ($campaignRecovery['action']??'')==='content_save'?'1':'0' ?>"><?php $contentForm('content_save',['id'=>$itemValues['id']??0,'version'=>$itemValues['version']??0]); ?><fieldset<?= !$canManage?' disabled':'' ?>><?php $uploadId='content-upload-file';$uploadLabel='Upload or replace file';$uploadKey='image';$uploadAccept='image/png,image/jpeg,image/webp,image/gif,application/pdf';$uploadHelp='PNG, JPEG, WebP, GIF or PDF';$uploadTypes='Choose a PNG, JPEG, WebP, GIF or PDF file.';include __DIR__.'/file-drop.php'; ?><input type="hidden" name="file_kind" value="<?= $h($fileItem['item_type']??'image') ?>"><p class="audience-help">PNG, JPEG and WebP images up to 20 MB are automatically resized to 1 MB or less. Animated images up to 1 MB; PDF documents up to 10 MB. Cropping or rotating an animation keeps only its first frame.</p><?php if(($fileItem['item_type']??'')==='file'): ?><p><a href="<?= $h($url(['view'=>'content','download'=>'file','id'=>$fileItem['id']])) ?>">Download PDF</a></p><?php endif; ?><input type="hidden" name="image" value="<?= $h($itemValues['image']??'') ?>"><img class="content-image-preview" data-content-preview="image" alt="File Preview" src="<?= $h($itemValues['image']??'') ?>"<?= empty($itemValues['image'])?' hidden':'' ?>><p data-content-dimensions></p><label>File Name<input name="name" maxlength="100" required value="<?= $h($itemValues['name']??'') ?>"></label><label>Alt Text<input name="alt" maxlength="300" value="<?= $h($itemValues['alt']??'') ?>"></label><label>Image Link<input name="link" maxlength="2048" value="<?= $h($itemValues['url']??$itemValues['link']??'') ?>" placeholder="https://"></label><label>Folder<select name="folder"><option value="">Unfiled</option><?php foreach($contentFolders as$folder): ?><option<?= ($itemValues['folder']??'')===$folder?' selected':'' ?>><?= $h($folder) ?></option><?php endforeach; ?></select></label>
<details class="content-crop"><summary>Edit Image</summary><p>Crop and resize a copy. Existing emails keep the image that was inserted.</p><div class="form-grid"><?php foreach(['x'=>'Left','y'=>'Top','width'=>'Crop Width','height'=>'Crop Height','output_width'=>'Output Width','output_height'=>'Output Height']as$key=>$label): ?><label><?= $label ?><input type="number" min="<?= in_array($key,['x','y'],true)?0:1 ?>" max="16000" data-content-crop="<?= $key ?>"></label><?php endforeach; ?></div><button data-button="secondary" type="button" data-content-crop-apply>Apply Image Edits</button><button data-button="secondary" type="button" data-content-rotate>Rotate 90°</button></details>
<p class="audience-help" data-content-usage<?= !$fileItem?' hidden':'' ?>><?php if(($fileItem['item_type']??'')==='image'): ?><?= (int)$fileItem['usage'] ?> campaign or template snapshots use this image. Replacing or deleting this file does not change those snapshots.<?php else: ?>Existing campaign or template snapshots keep their inserted copies when this file is replaced or deleted.<?php endif; ?></p><p role="status" data-content-status></p><span id="content-file-unsaved-status" class="sr-only" role="status" data-content-unsaved-status></span><div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button type="submit" class="primary" data-content-save aria-describedby="content-file-unsaved-status">Save File</button></div></fieldset></form></dialog>
<?php $sectionItem=$contentItem && $contentItem['item_type']==='section'?$contentItem:null; ?>
<dialog id="content-section" class="content-editor" aria-labelledby="content-section-title"<?= $sectionItem?' data-reopen-dialog':'' ?>>
<header class="dialog-heading"><h2 id="content-section-title" data-content-section-title><?= $h($sectionItem['name']??'Saved Section') ?></h2><button type="button" data-close-dialog aria-label="Close Section">×</button></header>
<div class="content-section-body">
<p data-content-section-layouts>Saved section · <?= count($sectionItem['data']['rows']??[]) ?> layout</p>
<p>Insert this section from Saved sections in the visual designer.</p>
<?php if($canManage): ?><form method="post" action="<?= $h($contentUrl($sectionItem?['item'=>$sectionItem['id']]:[])) ?>" data-content-section-rename><?php $contentForm('content_rename',['id'=>$sectionItem['id']??0,'version'=>$sectionItem['version']??0]); ?><label>Section Name<input name="name" maxlength="100" required value="<?= $h($sectionItem['name']??'') ?>"></label><div class="dialog-actions"><button data-button="tertiary" type="button" data-close-dialog>Cancel</button><button class="primary" data-pending-reminder="rename-section">Rename Section</button></div></form><?php endif; ?>
</div>
</dialog>
<?php endif; ?>

<datalist id="content-search-options"><?= audienceSearchOptions(array_column($contentLibrary['items']??[],'name')) ?></datalist>

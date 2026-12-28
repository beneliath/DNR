<?php

require_once __DIR__ . '/audience_helpers.php';
require_once __DIR__ . '/audience_rules.php';
require_once __DIR__ . '/shared/rendering.php';

/** Render the initial filter choices and the native field that submits their value. */
function audienceSelectFilter(string $label,string $name,array $options,string $selected):void{
    $h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    $showChoices=count($options)>=2 && count($options)<=12;
    if($showChoices): ?>
    <div class="mm-filter-group" role="group" aria-label="<?= $h($label) ?>" data-mm-select-choices>
        <span class="mm-filter-label"><?= $h($label) ?></span>
        <?php foreach($options as$value=>$text): ?><button type="button" class="mm-filter-choice" data-value="<?= $h($value) ?>" aria-pressed="<?= (string)$value===$selected?'true':'false' ?>"><?= $h($text) ?></button><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <label<?= $showChoices?' data-mm-native-filter':'' ?>><?= $h($label) ?><select name="<?= $h($name) ?>"><?php foreach($options as$value=>$text): ?><option value="<?= $h($value) ?>"<?= (string)$value===$selected?' selected':'' ?>><?= $h($text) ?></option><?php endforeach; ?></select></label>
    <?php
}
function audienceProfileFieldValue(array $field, mixed $value): string
{
    if ($field['field_type'] !== 'address') {
        return is_array($value) ? implode(', ', $value) : (string)$value;
    }
    // Keep free-form imports intact. Structured addresses store six separate lines.
    if (is_string($value) && substr_count($value, "\n") !== 5) return $value;
    $parts = array_map('trim', audienceAddressParts($value));
    $nonEmpty = static fn(string $part): bool => $part !== '';
    $cityRegion = implode(', ', array_filter([$parts['city'], $parts['region']], $nonEmpty));
    $locality = trim($cityRegion . ' ' . $parts['postal_code']);
    return implode("\n", array_filter([$parts['address1'], $parts['address2'], $locality, $parts['country']], $nonEmpty));
}

function audienceFieldControl(array $field, mixed $value): void
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $name = 'custom[' . $field['id'] . ']';
    $fid = 'person-field-' . $field['id'];
    $type = $field['field_type'];
    $options = audienceJson($field['options_json']);

    if ($type === 'address') {
        if (is_string($value) && substr_count($value, "\n") > 5) {
            echo '<label for="' . $fid . '">' . $h($field['label']) . '</label><textarea id="' . $fid
                . '" name="' . $name . '" rows="6"' . ($field['required'] ? ' required' : '') . '>' . $h($value)
                . '</textarea><p class="audience-help">Original imported address formatting is preserved.</p>';
            return;
        }
        $parts = audienceAddressParts($value);
        echo '<fieldset class="address-fields"><legend>' . $h($field['label']) . ($field['required'] ? ' *' : '')
            . '</legend><div class="form-grid">';
        foreach ([
            'address1' => 'Street Address',
            'address2' => 'Address Line 2',
            'city' => 'City',
            'region' => 'State/Prov/Region',
            'postal_code' => 'Postal/Zip',
            'country' => 'Country',
        ] as $key => $label) {
            echo '<div' . (in_array($key, ['address1', 'address2'], true) ? ' class="span-two"' : '')
                . '><label for="' . $fid . '-' . $key . '">' . $label . '</label><input id="' . $fid . '-' . $key
                . '" name="' . $name . '[' . $key . ']" value="' . $h($parts[$key] ?? '') . '" maxlength="300"'
                . ($key === 'address1' && $field['required'] ? ' required' : '') . '></div>';
        }
        echo '</div></fieldset>';
        return;
    }

    if (in_array($type, ['checkboxes', 'radio'], true)) {
        echo '<fieldset class="custom-choice-field"><legend>' . $h($field['label'])
            . ($field['required'] ? ' *' : '') . '</legend>';
    } else {
        echo '<label for="' . $fid . '">' . $h($field['label'])
            . ($field['required'] ? ' <span aria-label="required">*</span>' : '') . '</label>';
    }

    if ($type === 'checkboxes') {
        echo '<input type="hidden" name="' . $name . '" value=""><div class="choice-list">';
        foreach ($options as $option) {
            echo '<label class="audience-check"><input type="checkbox" name="' . $name . '[]" value="' . $h($option)
                . '"' . (in_array($option, is_array($value) ? $value : audienceParseListCell((string) $value), true) ? ' checked' : '')
                . '>' . $h($option) . '</label>';
        }
        echo '</div>';
    } elseif ($type === 'radio') {
        echo '<div class="choice-list">';
        foreach ($options as $index => $option) {
            echo '<label class="audience-check"><input type="radio" id="' . $fid . '-' . $index . '" name="' . $name
                . '" value="' . $h($option) . '"' . ($value === $option ? ' checked' : '')
                . ($field['required'] ? ' required' : '') . '>' . $h($option) . '</label>';
        }
        if (!$field['required']) {
            echo '<label class="audience-check"><input type="radio" name="' . $name . '" value=""'
                . ($value === '' ? ' checked' : '') . '>None</label>';
        }
        echo '</div>';
    } elseif ($type === 'dropdown') {
        echo '<select id="' . $fid . '" name="' . $name . '"' . ($field['required'] ? ' required' : '')
            . '><option value="">Choose…</option>';
        foreach ($options as $option) {
            echo '<option value="' . $h($option) . '"' . ($value === $option ? ' selected' : '') . '>' . $h($option) . '</option>';
        }
        echo '</select>';
    } else {
        $htmlType = match ($type) {
            'number' => 'number',
            'url' => 'url',
            'phone' => 'tel',
            default => 'text',
        };
        echo '<input id="' . $fid . '" name="' . $name . '" type="' . $htmlType . '" value="'
            . $h(is_array($value) ? implode(' | ', $value) : $value) . '"' . ($type === 'number' ? ' step="any"' : '')
            . audienceDatePickerAttributes($type) . ($field['required'] ? ' required' : '') . '>';
    }

    if (in_array($type, ['checkboxes', 'radio'], true)) {
        echo '</fieldset>';
    }
}
/** Shared descriptions for the MessageMonkey sidebar and its submenus. */
function audienceTooltip(string $label, bool $canConfigureSubsplash = false):string {
    $help=[
        'Create Campaign'=>'Start a new email and choose who will receive it.',
        'Home'=>'View a snapshot of your recent campaign performance and audience growth.',
        'Campaigns'=>'Find drafts, check scheduled emails, and review results from past sends.',
        'Landing Pages'=>'Build pages to share with visitors and track how many respond.',
        'Campaign Manager'=>'Plan a campaign and track its messages and other activities on a timeline.',
        'Email Templates'=>'Start with a saved design or a ready-made layout for your next email.',
        'Email Delivery'=>'Check sending settings, delivery activity, and problems with outgoing email.',
        'Automations'=>'Set up a sequence of emails and actions triggered by a signup, gift, or other event.',
        'Flow Templates'=>'Browse sample automations and preview their steps before starting a flow.',
        'Forms'=>'Create signup forms and popups to collect contact details and email preferences.',
        'Audience'=>'Find connections and review their profiles, subscription status, and activity.',
        'Subsplash Sync'=>$canConfigureSubsplash
            ? 'Set up Subsplash API access, check the last sync, review daily donation totals, and spot failed requests.'
            : 'Check when Subsplash last synced, review daily donation totals, and spot failed requests.',
        'Notes'=>'Search notes by keyword, connection name, email address, or author.',
        'Tags'=>'Label connections by interest, event, or other details so you can find them later.',
        'Segments'=>'Save filters that select connections for targeted emails as their details change.',
        'Groups'=>'Organize choices that subscribers can select on forms and preference pages.',
        'Surveys'=>'Ask your audience for feedback and review their responses.',
        'Preferences'=>'Choose which details and interests subscribers can update themselves.',
        'Inbox'=>'Read replies and continue individual conversations with your connections.',
        'Content'=>'Find images and files for your emails and manage your brand settings.',
        'My Files'=>'Upload and organize images and documents to reuse in campaigns.',
        'Brand Kit'=>'Set your logo, colors, and fonts for a consistent look across emails.',
        'Analytics'=>'Compare campaign results, audience growth, and subscriber activity over time.',
        'Email Dashboard'=>'Compare email deliveries, opens, clicks, and unsubscribes across reporting periods.',
        'Giving Dashboard'=>'Compare net giving, fees, recurring gifts, and donor retention over time.',
        'Audience Growth'=>'Track how your audience changes and see where new connections came from.',
        'Conversion Insights'=>'Compare form responses, confirmed signups, and automation completions.',
        'Custom Reports'=>'Choose metrics, filters, and groupings to build a report you can use again.',
        'Recipient Activity'=>'See which recipients opened, clicked, unsubscribed, or had delivery problems.',
        'Link Performance'=>'Compare clicks to see which links drew the most interest in your emails.',
        'Locations and Clients'=>'Compare email activity by country, device, operating system, and email app.',
        'Interaction Locations'=>'Map email and subscriber activity by country and filter by interaction type.',
        'Benchmarks and Timing'=>'Compare results with past sends and see when recipients tend to click.',
        'Ask Analytics AI'=>'Explore campaigns, audience connections and the reports available to you.',
        'Write with AI'=>'Draft and refine email content, adjust tone, and explore subject lines with AI.',
        'User Manual'=>'Search step-by-step guidance for MessageMonkey workflows, roles, and troubleshooting.',
        'MOED Dashboard'=>'Return to MOED to review upcoming events, tasks, and reminders.',
    ];
    return ' data-audience-tooltip="'.htmlspecialchars($help[$label] ?? $label,ENT_QUOTES,'UTF-8').'"';
}
/** The Gifts legend labels its own icons. In Connections each badge stands alone. */
function audienceRecurringBadge(string $frequency, bool $legend = false): void
{
    $automatic = $frequency === 'recurring';
    if (!$automatic && !in_array($frequency,GIVING_MANUAL_FREQUENCIES,true)) return;
    $label = $automatic ? 'Recurring Donor · Active Schedule' : 'Manually Recurring Donor · '.ucfirst($frequency);
    $attributes = $legend ? 'aria-hidden="true"' : 'role="img" aria-label="'.$label.'" title="'.$label.'"';
    if ($automatic) echo '<span class="giving-recurring-badge" '.$attributes.'></span>';
    else echo '<span class="giving-manual-badge" data-frequency="'.$frequency.'" '.$attributes.'>'.$frequency[0].'</span>';
}

/** Sidebar icons use the reference normal/active pairs; action icons stay independent. */
function audienceSidebarIcon(string $name): void
{
    $icons = ['create', 'home', 'campaigns', 'automations', 'forms', 'audience', 'content-studio', 'analytics', 'analytics-ai', 'writing-ai', 'manual'];
    if (!in_array($name, $icons, true)) {
        throw new InvalidArgumentException('Unknown sidebar icon.');
    }
    echo '<span class="audience-sidebar-icon" data-sidebar-icon="' . $name . '" aria-hidden="true"></span>';
}

function audienceNavIcon(string $name): void
{
    $paths = [
        'sparkles' => '<path d="M10 4c.9 6.5 2.5 8.1 9 9-6.5.9-8.1 2.5-9 9-.9-6.5-2.5-8.1-9-9 6.5-.9 8.1-2.5 9-9Z"/><path d="M19 2v6m-3-3h6M20 17v4m-2-2h4"/>',
        'list' => '<path d="M8 5h13M8 12h13M8 19h13M3 5h1M3 12h1M3 19h1"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M7 2v6M17 2v6"/>',
        'chevron' => '<path d="m7 10 5 5 5-5"/>',
        'chevron-right' => '<path d="m9 5 7 7-7 7"/>',
        'close' => '<path d="m6 6 12 12M6 18 18 6"/>',
        'undo' => '<path d="M3 10h11a7 7 0 0 1 7 7M3 10l6-6m-6 6 6 6"/>',
        'redo' => '<path d="M21 10H10a7 7 0 0 0-7 7m18-7-6-6m6 6-6 6"/>',
        'external' => '<path d="M14 3h7v7M21 3l-9 9M10 5H4v16h16v-6"/>',
        'link' => '<path d="m10 6 2.5-2.5a5.66 5.66 0 0 1 8 8L18 14M14 18l-2.5 2.5a5.66 5.66 0 0 1-8-8L6 10m2.5 5.5 7-7"/>',
        'plus-circle' => '<circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/>',
        'info' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="7.5" r="1.35" fill="currentColor" stroke="none"/><path d="M10.5 11.5H12V17m-1.5 0h3"/>',
        'filters' => '<path d="M3 7h10m4 0h4M3 17h4m4 0h10"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
        'search' => '<circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/>',
        'export' => '<path d="M12 3H4v18h16v-8M10 15l10-10M14 5h6v6"/>',
        'rename' => '<path d="m4 16 12-12 4 4L8 20l-5 1ZM14 6l4 4"/>',
        'copy' => '<rect x="3" y="3" width="14" height="14" rx="2"/><path d="M8 17v4h13V8h-4"/>',
        'trash' => '<path d="M3 6h18M9 6V3h6v3M6 6v15h12V6M10 10v7M14 10v7"/>',
        'text' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 9V7h10v2M12 7v10M9 17h6"/>',
        'testing' => '<path d="M2 3h8v12H2Zm12 0h8v12h-8ZM4 18l4 4M8 18l-4 4M15 20l2 2 5-5"/>',
        'grip' => '<g fill="currentColor" stroke="none"><circle cx="9" cy="5" r="2"/><circle cx="15" cy="5" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="9" cy="19" r="2"/><circle cx="15" cy="19" r="2"/></g>',
        'home' => '<path d="m3 10 9-7 9 7v11h-6v-7H9v7H3Z"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="1"/><path d="m3 6 9 7 9-7"/>',
        'mail-alert' => '<rect x="3" y="5" width="18" height="14" rx="1"/><path d="m3 6 9 7 9-7"/>'
            . '<circle cx="18.5" cy="17" r="5.5" fill="currentColor" stroke="var(--audience-surface)" stroke-width="1"/>'
            . '<path d="M18.5 14.4v3.2" stroke="var(--audience-surface)" stroke-linecap="round" stroke-width="1.8"/>'
            . '<circle cx="18.5" cy="20" r="1" fill="var(--audience-surface)" stroke="none"/>',
        'mail-off' => '<path stroke-linecap="round" d="M2 2l20 20M9 5h11a1 1 0 0 1 1 1v10M17 19H4a1 1 0 0 1-1-1V6m0 0 9 7m3-2 6-5"/>',
        'mail-check' => '<path d="M21 11V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h6M4 6l8 6 8-6m-6 11 3 3 5-6"/>',
        'send' => '<path d="M21.5 2.5 3 10a.6.6 0 0 0 0 1.1l7 2.9 2.9 7a.6.6 0 0 0 1.1 0zM10 14 21.5 2.5"/>',
        'tag' => '<path d="M3 5a2 2 0 0 1 2-2h7l9 9a2 2 0 0 1 0 2.5L14.5 21a2 2 0 0 1-2.5 0l-9-9Z"/><circle cx="8" cy="8" r="1.5"/>',
        'heart' => '<path d="M12 21 3.8 12.4C-1.5 6.4 6.8-.6 12 5.8 17.2-.6 25.5 6.4 20.2 12.4Z"/>',
        'import' => '<path d="M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 3v.3"/>',
        'flow' => '<rect x="2" y="3" width="7" height="5" rx="1"/><rect x="15" y="16" width="7" height="5" rx="1"/><path d="M6 8v10h9M6 12h13V4h-5"/>',
        'sms' => '<path d="M21 11a9 9 0 0 1-9 9H3l2-5a9 9 0 1 1 16-4Z"/><path d="M8 8h8M8 12h6"/>',
        'form' => '<rect x="3" y="5" width="18" height="14"/><path d="M7 8h10M7 12h7M7 16h4"/>',
        'audience' => '<circle cx="8" cy="7" r="3"/><circle cx="17" cy="8" r="2"/><path d="M2 21v-5a6 6 0 0 1 12 0v5Zm12-8a5 5 0 0 1 8 4v4h-5"/>',
        'chart' => '<path d="M3 21V12h4v9Zm7 0V7h4v14Zm7 0V2h4v19Z"/>',
        'web' => '<rect x="3" y="3" width="18" height="18"/><path d="M3 8h18M7 12h10M7 16h7"/>',
        'content' => '<rect x="2" y="6" width="15" height="13"/><path d="M6 6V2h16v14h-5M4 17l4-5 3 3 3-2 3 4"/>',
        'grid' => '<path d="M3 3h7v7H3Zm11 0h7v7h-7ZM3 14h7v7H3Zm11 0h7v7h-7Z"/>',
    ];
    echo '<svg viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? $paths['grid']) . '</svg>';
}

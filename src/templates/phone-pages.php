<?php
// Supply direct destinations even when the desktop sidebar only renders the active section.
return static function (bool $manage, bool $admin): void {
    $pages = [
        'MessageMonkey' => [
            'home' => 'MessageMonkey Home', 'contacts' => 'Connections',
            'campaigns' => 'Campaigns', 'analytics' => 'Email Dashboard',
        ],
        'Create & send' => [
            'templates&tab=saved' => 'Email Templates', 'campaign-manager' => 'Campaign Manager',
            'automations' => 'Automations', 'flow-templates' => 'Flow Templates',
            'forms' => 'Forms', 'landing-pages' => 'Landing Pages', 'surveys' => 'Surveys',
            'content' => 'My Files', 'brand' => 'Brand Kit',
        ],
        'Audience' => [
            'notes' => 'Notes', 'tags' => 'Tags', 'segments' => 'Segments',
            'groups' => 'Groups', 'fields' => 'Audience Fields', 'preferences' => 'Subscriber Preferences',
            'settings' => 'Audience Settings',
        ],
        'Analytics' => [
            'analytics&section=audience' => 'Audience Growth', 'analytics&section=conversions' => 'Conversion Insights',
            'analytics&section=reports' => 'Custom Reports', 'analytics&section=activity' => 'Recipient Activity',
            'analytics&section=links' => 'Link Performance', 'analytics&section=devices' => 'Locations and Clients',
            'analytics&section=locations' => 'Interaction Locations', 'analytics&section=insights' => 'Benchmarks and Timing',
            'assistant&mode=analytics' => 'Ask Analytics AI', 'manual' => 'User Manual',
        ],
    ];
    if ($manage) {
        $pages['MessageMonkey'] += ['analytics&section=giving' => 'Giving Dashboard', 'inbox' => 'Inbox'];
        $pages['Create & send'] = ['campaigns&create=1' => 'Create Campaign', 'assistant&mode=content' => 'Write with AI'] + $pages['Create & send'];
        $pages['Audience'] += ['subsplash' => 'Subsplash Sync', 'import' => 'Import Connections'];
    }
    if ($admin) $pages['Create & send']['delivery'] = 'Email Delivery';
    echo '<script type="application/json" data-phone-pages data-user="', (int)($_SESSION['user_id'] ?? 0), '"',
        ' data-light-src="', htmlspecialchars(assetUrl(applicationBrandLogo('light') . '?rev=mobile-crop-1'), ENT_QUOTES, 'UTF-8'), '"',
        ' data-dark-src="', htmlspecialchars(assetUrl(applicationBrandLogo('dark') . '?rev=mobile-dark-1'), ENT_QUOTES, 'UTF-8'), '">',
        json_encode($pages, JSON_HEX_TAG | JSON_THROW_ON_ERROR), '</script>';
};

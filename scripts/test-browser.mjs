import {readdirSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// Fast fixture checks complement release-workflows.test.cjs, which needs the
// disposable application image and is run by integration_environment.py.
const standard = [
    'passkey',
    'audience-campaign-checklist', 'audience-campaign-review', 'audience-campaign-send-preview', 'audience-recipient-preview',
    'audience-collection-focus', 'audience-survey-preview', 'audience-collection-embedded', 'calendar-day-popover', 'date-picker',
    'initial-layout', 'dashboard-task-window', 'mobile-shell', 'sticky-banners', 'form-ux', 'dropdown-scroll', 'tooltip-dismissal', 'edit-engagement', 'new-engagement-location', 'inquiry-draft', 'directory-draft',
    'audience-mobile-workspace', 'audience-foldable-inbox', 'audience-form-reminders', 'audience-ai-visibility', 'audience-home-paint', 'audience-segments-paint', 'audience-page-paint', 'audience-campaign-rename', 'audience-notification-scroll', 'audience-notes',
];
const root = fileURLToPath(new URL('../', import.meta.url));
const environment = ['audience-mobile-layout', 'audience-notification-sync', 'maintenance-guard', 'maintenance-recovery', 'release-workflows'];
const files = readdirSync(new URL('../tests/browser/', import.meta.url)).filter(name => name.endsWith('.test.cjs'))
    .map(name => name.slice(0, -'.test.cjs'.length)).sort();
const assigned = [...standard, ...environment];
if (new Set(assigned).size !== assigned.length || assigned.some(name => !files.includes(name))) {
    throw new Error('Missing or duplicate browser suite in the inventory');
}
// New local fixtures enter the extended group automatically. Tests needing a
// running app or a separate ingress stack must be classified explicitly.
const extended = files.filter(name => !assigned.includes(name));
const mode = process.argv[2] || '--standard';
if (mode === '--inventory') {
    console.log(JSON.stringify({standard, extended, environment}, null, 2));
    process.exit(0);
}
if (!['--extended','--standard'].includes(mode)) throw new Error('Use --standard, --extended or --inventory');
const suites = mode === '--extended' ? extended : standard;
const result = spawnSync(process.execPath, ['--test', '--test-concurrency=2', '--test-timeout=600000',
    ...suites.map(name => `tests/browser/${name}.test.cjs`)], {cwd: root, stdio: 'inherit'});
if (result.error) console.error(result.error.message);
process.exitCode = result.status ?? 1;

import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// Fast fixture checks complement release-workflows.test.cjs, which needs the
// disposable application image and is run by integration_environment.py.
const suites = [
    'initial-layout', 'mobile-shell', 'sticky-banners', 'form-ux', 'dropdown-scroll', 'tooltip-dismissal', 'edit-engagement', 'new-engagement-location', 'inquiry-draft', 'directory-draft',
    'audience-mobile-workspace', 'audience-foldable-inbox', 'audience-form-reminders', 'audience-ai-visibility', 'audience-home-paint', 'audience-segments-paint', 'audience-page-paint', 'audience-campaign-rename', 'audience-notification-scroll', 'audience-notes',
];
const root = fileURLToPath(new URL('../', import.meta.url));
const result = spawnSync(process.execPath, ['--test', '--test-concurrency=2', '--test-timeout=600000',
    ...suites.map(name => `tests/browser/${name}.test.cjs`)], {cwd: root, stdio: 'inherit'});
if (result.error) console.error(result.error.message);
process.exitCode = result.status ?? 1;

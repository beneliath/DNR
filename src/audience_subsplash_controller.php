<?php
declare(strict_types=1);
require_once __DIR__.'/audience_subsplash.php';

function renderAudienceSubsplash(AudienceStore $store, array $audience, string $message, bool $canManage, bool $canDelete, string $displayName, int $actor): void
{
    $live = ($_GET['status'] ?? '') === '1';
    $export = ($_GET['download'] ?? '') === 'skipped';
    $canConfigureSubsplash = audienceCanConfigureSubsplash($canDelete);
    if (!$canManage || (!$canConfigureSubsplash && ($live || $export || !in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)))) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if (!subsplashInstalled($store->db)) { http_response_code(503); header('Retry-After: 60'); exit('Subsplash sync is being installed. Please try again shortly.'); }
    header('Cache-Control: no-store');
    $view = 'subsplash'; $pageTitle = 'Subsplash Sync'; $error = '';
    $audienceId = (int)$audience['id']; $canExport = $canManage;
    $h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $url = static fn(array $params = []): string => 'audience.php'.($params?'?'.http_build_query($params):'');
    $themeKey = currentAccountKey().':'.$actor.':'.$audienceId;
    $catalog = $tags = $groups = $fields = []; $rules = ['match'=>'all','rules'=>[]];
    $filters = audienceListFilters([]); $segment = $job = null;
    $workspacePageTitle = applicationPageTitle($pageTitle);
    $workspaceHeadOptions = ['styles'=>['assets/css/pages/audience.min.css'],'scripts'=>['assets/js/audience.min.js','assets/js/audience-subsplash.min.js']];
    $workspaceBodyTemplate = 'workspace';
    require_once __DIR__.'/audience_subsplash_monitor.php';
    if (!$canConfigureSubsplash) {
        // Read only this audience's aggregate activity. Never initialize or read connection settings here.
        $message = '';
        $csrf = csrfInput();
        $progress = ['donations'=>subsplashDonationChart($store, time(), userDisplayTimezone())];
        $api = audienceGivingAnalyticsInstalled($store->db) ? subsplashApiActivity($store) : null;
        releaseApplicationSessionLock();
        require __DIR__ . '/templates/audience/page.php';
        return;
    }
    $queuedVersion = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            if (!validateCsrfToken($_POST['csrf_token'] ?? null)) throw new InvalidArgumentException('Invalid or expired request token. Reload the page.');
            if ($live && ($_POST['action'] ?? '') !== 'subsplash_sync') throw new InvalidArgumentException('Choose Sync Now to start a sync.');
            switch ($_POST['action'] ?? '') {
                case 'subsplash_save':
                    $before = subsplashSettings($store); $backup = null;
                    if (!empty($_POST['enabled']) && !$before['managed']) {
                        requireRecentAdminElevation($url(['view'=>'subsplash']));
                        try { subsplashRequireBackup($before); }
                        catch (InvalidArgumentException) {
                            if (($_POST['backup_downloaded'] ?? '') !== '1') throw new InvalidArgumentException('Download the verified database backup before enabling the first sync.');
                            $backup = subsplashVerifiedUiBackup($store->db);
                        }
                    }
                    subsplashSaveSettings($store,$_POST,$backup); $message = 'Subsplash settings saved.'; break;
                case 'subsplash_test': subsplashQueue($store,true); $message = 'Connection test queued. The result will update automatically.'; break;
                case 'subsplash_sync': $queuedVersion = subsplashQueue($store,false); $message = 'Sync queued. Progress will update automatically.'; break;
                default: throw new InvalidArgumentException('Choose a valid Subsplash action.');
            }
            if (!$live) {
                $_SESSION['audience_message'] = $message;
                header('Location: '.$url(['view'=>'subsplash']),true,303); return;
            }
        } catch (InvalidArgumentException $exception) { $error = $exception->getMessage(); http_response_code(400); }
        catch (Throwable) { $error = $live ? 'The sync could not be queued. Check the connection and try again.' : 'The settings could not be saved. Check the backup service and account configuration, then retry.'; http_response_code(503); }
        if ($live && $error !== '') {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['error'=>$error], JSON_THROW_ON_ERROR);
            return;
        }
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') { http_response_code(405); header('Allow: GET, HEAD, POST'); return; }
    $settings = subsplashSettings($store);
    // Neither saved nor submitted secrets are passed to a template.
    $secretSaved = !empty($settings['credential_ciphertext']);
    $connectionResult = match (true) {
        !$secretSaved => ['', 'Connection not configured', 'Save your Subsplash credentials, then choose Test Connection.'],
        $settings['phase'] === 'test' && $settings['last_error'] !== '' => ['error', 'Connection test failed', 'Review the error below, update your credentials if needed, and test again.'],
        $settings['phase'] === 'test' => ['', 'Testing connection', 'Checking Giving and People read access. The result will update automatically.'],
        !empty($settings['last_test_at']) => ['success', 'Connection verified', 'Giving and People read access confirmed.'.(!$settings['enabled'] && !$settings['managed'] ? ' Complete the first-sync steps below to enable scheduled sync.' : '')],
        default => ['', 'Connection not tested', 'Credentials are saved. Choose Test Connection to verify Giving and People read access.'],
    };
    $progress = subsplashProgress($store, $live && is_string($_GET['chart'] ?? null) ? $_GET['chart'] : '');
    $issuePage = subsplashIssuePage($store,$_GET,$export);
    $contactReview = subsplashContactReview($store,$settings,$_GET);
    if ($contactReview) $issuePage['params']['review_page'] = $contactReview['page'];
    $issues = $issuePage['issues'];
    $api = audienceGivingAnalyticsInstalled($store->db) ? subsplashApiActivity($store,$settings) : null;
    $pagination = $issuePage + ['label'=>'Skipped Donation Pages','url'=>static fn($params)=>$url($params).'#skipped'];
    if ($live) {
        releaseApplicationSessionLock();
        ob_start();
        require __DIR__.'/templates/audience/subsplash-activity.php';
        audiencePagination($pagination);
        $monitor = ob_get_clean();
        header('Content-Type: application/json; charset=UTF-8');
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo json_encode(['progress'=>$progress,'queued_version'=>$queuedVersion,'connection'=>$connectionResult,'issues'=>$issues,'monitor'=>$monitor,'show_issues'=>$issues || $issuePage['search']!==''], JSON_THROW_ON_ERROR);
        return;
    }
    $secretMask = subsplashSecretMask($settings['credential_ciphertext']);
    unset($settings['credential_ciphertext']);
    $backupReady = false;
    try { subsplashRequireBackup($settings); $backupReady = true; } catch (InvalidArgumentException) {}
    $backupReceipt = audienceJson((string)($settings['backup_json'] ?? '{}'));
    $csrf = csrfInput(); releaseApplicationSessionLock();

    require __DIR__ . '/templates/audience/page.php';
}

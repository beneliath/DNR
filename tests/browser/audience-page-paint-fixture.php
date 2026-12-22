<?php
declare(strict_types=1);
// Real controllers and templates, with slow synthetic reads and no database.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_helpers.php';
require __DIR__.'/../../src/audience_rules.php';
require __DIR__.'/../../src/audience_search.php';
require __DIR__.'/../../src/audience_analytics.php';
require __DIR__.'/../../src/audience_notification_state.php';
require __DIR__.'/../../src/audience_analytics_controller.php';
require __DIR__.'/../../src/audience_manual_controller.php';
require __DIR__.'/../../src/message_monkey/controllers/contacts.php';

final class AudienceStore
{
    use AudienceAnalytics;
    public object $db;
    public int $audienceId = 1;
    public int $actorId = 11;
    private bool $delayed = false;
    public function __construct() { $this->db = new stdClass(); }
    private function read(string $kind): void {
        if (headers_sent()) throw new RuntimeException('Page started replacing the previous document before '.$kind.' was ready');
        if (($_GET['slow'] ?? '') !== $kind || $this->delayed) return;
        $this->delayed = true;
        usleep(1200000);
        if (isset($_GET['fail'])) throw new RuntimeException('Synthetic data failure');
    }
    public function tags(...$args): array { return []; }
    public function groups(...$args): array { return []; }
    public function fields(): array { return []; }
    public function catalogForDefinitions(...$args): array { return audienceRuleCatalog([], [], []); }
    public function definitionArchiveAvailable(): bool { return true; }
    public function inboxAvailable(): bool { return false; }
    public function subscriberNotifications(): array { $this->read('notifications'); return []; }
    public function userNotifications(): array { return []; }
    public function one(string $sql, array $params = []): ?array {
        if (str_contains($sql, 'SELECT settings_json FROM marketing_audiences')) return ['settings_json'=>'{}'];
        if (str_contains($sql, 'marketing_jobs')) { $this->read('imports'); return ['n'=>1]; }
        return null;
    }
    public function all(string $sql, array $params = []): array {
        if (str_contains($sql, 'SELECT * FROM marketing_jobs')) {
            $this->read('imports');
            return [['id'=>1,'name'=>'Fixture Import','job_type'=>'import','state'=>'complete','total'=>12,'errors'=>0,'created_at'=>'2026-12-01 12:00:00']];
        }
        return [];
    }
    public function analyticsOverview(array $w, bool $drafts = false, bool $email = true): array {
        $totals = $this->analyticsTotals([]);
        return ['totals'=>$totals,'previous'=>$totals,'includes_samples'=>false,'campaigns'=>[],
            'daily'=>[], 'cohorts'=>[], 'previous_cohorts'=>[],
            'audience'=>['visible_total'=>100,'subscribed'=>75,'added'=>5,'cleaned'=>0,'unsubscribed'=>0],
            'collections'=>[]];
    }
    public function analyticsHomeMetrics(array $w, bool $drafts = false): array { return []; }
    public function analyticsAudienceHistory(array $w, string $source = '', bool $bySource = true): array {
        $this->read('growth');
        return ['current'=>[],'previous'=>[],'sources'=>[],'unclassified'=>0];
    }
    public function analyticsTimingEvidence(): array {
        $this->read('timing');
        return ['ready'=>false,'best_hour'=>null,'contacts'=>12,'hours'=>[]];
    }
    public function analyticsContentPatterns(array $w, array $overview): array {
        $this->read('patterns');
        return [];
    }
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = 'audience.php';
$_SESSION = ['user_id'=>11,'username'=>'Fixture User','role'=>'editor','_csrf_token'=>'fixture-token'];
parse_str($argv[1] ?? 'view=analytics&section=insights&slow=timing', $_GET);
$store = new AudienceStore();
$audience = ['id'=>1,'name'=>'Fixture Audience','settings_json'=>'{}','version'=>1];
try {
    match ($_GET['view'] ?? '') {
        'manual' => renderAudienceManual($audience, true, false, 'Fixture User', 11, $store),
        'jobs' => renderAudienceContactsWorkspace($store, $audience, 'jobs', 0, '', '', true, false, 'Fixture User', 11),
        default => renderAudienceAnalytics($store, $audience, $_GET['view'] ?? 'analytics', '', '', true, false, 'Fixture User', 11),
    };
} catch (RuntimeException $error) {
    if (!isset($_GET['fail']) || $error->getMessage() !== 'Synthetic data failure') throw $error;
    if (headers_sent() || ob_get_level() !== 0) throw new RuntimeException('Failed rendering leaked a partial page or an output buffer');
    http_response_code(500);
    echo 'Synthetic data failure';
}

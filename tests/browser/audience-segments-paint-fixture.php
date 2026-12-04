<?php
declare(strict_types=1);
// Exercise the real controller with a deliberately slow, synthetic data store.
require __DIR__.'/../../src/functions.php';
require __DIR__.'/../../src/audience_helpers.php';
require __DIR__.'/../../src/audience_rules.php';
require __DIR__.'/../../src/audience_search.php';
require __DIR__.'/../../src/message_monkey/controllers/contacts.php';

final class AudienceStore
{
    public object $db;
    public int $audienceId = 1;
    public int $actorId = 11;
    public function __construct() { $this->db = new stdClass(); }
    public function tags(...$args): array { return []; }
    public function groups(...$args): array { return []; }
    public function fields(): array { return []; }
    public function catalogForDefinitions(...$args): array { return audienceRuleCatalog([], [], []); }
    public function definitionArchiveAvailable(): bool { return true; }
    public function inboxAvailable(): bool { return false; }
    public function subscriberNotifications(): array { return []; }
    public function userNotifications(): array { return []; }
    public function one(...$args): ?array { return null; }
    public function all(string $sql, array $params = []): array {
        if (!str_contains($sql, 'marketing_segments')) throw new RuntimeException('Unexpected fixture query');
        return [['id'=>1, 'version'=>1, 'name'=>'Fixture Segment', 'created_at'=>'2026-10-22 12:00:00',
            'updated_at'=>'2026-10-23 12:00:00', 'archived_at'=>null, 'filters_json'=>'{"match":"all","rules":[]}']];
    }
    public function segmentConnectionCounts(array $segments, ...$args): array {
        if (headers_sent()) throw new RuntimeException('Segments started replacing the page before its counts were ready');
        usleep(1200000);
        return [1=>['active'=>128,'archived'=>3]];
    }
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = 'audience.php';
$_SESSION = ['user_id'=>11,'username'=>'Fixture User','role'=>'reviewer','_csrf_token'=>'fixture-token'];
parse_str($argv[1] ?? 'view=segments', $_GET);
renderAudienceContactsWorkspace(new AudienceStore(), ['name'=>'Fixture Audience','settings_json'=>'{}','version'=>1],
    'segments', 0, '', '', false, false, 'Fixture User', 11);

<?php

declare(strict_types=1);

function expectCiWorkflowFeature(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "CI workflow feature test failed: {$message}\n");
        exit(1);
    }
}

$workflow = file_get_contents(dirname(__DIR__) . '/.github/workflows/ci.yml');

expectCiWorkflowFeature(
    is_string($workflow)
        && str_contains($workflow, 'group: ${{ github.workflow }}-${{ github.event.pull_request.number || github.ref }}')
        && str_contains($workflow, 'cancel-in-progress: true'),
    'superseded runs for the same branch or pull request should be cancelled.'
);
expectCiWorkflowFeature(
    substr_count($workflow, 'npm ci') === 3
        && substr_count($workflow, '--no-audit') === 3
        && substr_count($workflow, 'timeout 45s npm audit ') === 1
        && substr_count($workflow, 'timeout 45s composer audit ') === 1,
    'frontend installation should skip its implicit audit and explicit dependency audits should not be duplicated.'
);
expectCiWorkflowFeature(
    str_contains($workflow, 'dependency-audit:')
        && str_contains($workflow, 'frontend-quality:')
        && str_contains($workflow, "php-version: ['8.4', '8.5']"),
    'dependency, frontend, and PHP compatibility checks should remain independent parallel jobs.'
);
expectCiWorkflowFeature(
    str_contains($workflow, 'timeout 45s composer audit --locked --no-interaction')
        && str_contains($workflow, 'timeout 45s npm audit --package-lock-only --audit-level=high')
        && str_contains($workflow, '--fetch-retries=0')
        && str_contains($workflow, 'has("advisories") or has("abandoned")')
        && str_contains($workflow, '.metadata | has("vulnerabilities")'),
    'advisory-service calls should use bounded retries and distinguish outages from security findings.'
);
expectCiWorkflowFeature(
    str_contains($workflow, 'make -C mattermost-plugin webapp')
        && str_contains($workflow, 'git diff --exit-code -- src/assets mattermost-plugin'),
    'the single frontend job should still verify application and plugin build artifacts.'
);

expectCiWorkflowFeature(
    substr_count($workflow, 'python3 scripts/integration_environment.py release-browser') === 2
        && strpos($workflow, 'Verify browser workflows against the exact release image')
            < strpos($workflow, 'Write qualified release manifest'),
    'both integration and immutable release qualification should exercise real browser workflows.'
);

$lanes = [
    'integration-install' => ['migration_concurrency_test.py', 'database_encryption_runtime_test.py', 'http_authenticated_test.sh'],
    'integration-database' => ['sh scripts/run_integration_tests.sh disposable database'],
    'integration-storage' => ['sh scripts/run_integration_tests.sh disposable storage'],
    'integration-recovery' => ['integration_environment.py scanning', 'integration_environment.py recovery'],
    'integration-workflows' => ['integration_environment.py backups-http', 'integration_environment.py audience-capacity', 'integration_environment.py release-browser'],
];
foreach ($lanes as $job => $suites) {
    $parts = explode("\n  {$job}:\n", $workflow);
    expectCiWorkflowFeature(count($parts) === 2, "Expected a separate runner for {$job}.");
    $body = explode("\n\n", $parts[1], 2)[0];
    expectCiWorkflowFeature(!str_contains($body, 'needs:') && !str_contains($body, 'continue-on-error:'), "{$job} must run independently and fail closed.");
    foreach ($suites as $suite) {
        expectCiWorkflowFeature(str_contains($body, $suite), "Missing {$suite} in {$job}.");
    }
}
$required = implode(', ', array_keys($lanes));
expectCiWorkflowFeature(
    str_contains($workflow, "\n  integration:\n    if: always()\n    needs: [{$required}]")
        && str_contains($workflow, 'RESULTS: $' . '{{ toJSON(needs) }}')
        && str_contains($workflow, 'length == 5 and all(.[]; .result == "success")')
        && str_contains($workflow, 'needs: [dependency-audit, quality, frontend-quality, mattermost-plugin, integration]'),
    'Required integration must aggregate every parallel suite and block image publication on any non-success.'
);

echo "CI workflow feature test passed.\n";

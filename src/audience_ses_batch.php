<?php
declare(strict_types=1);

use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;

/**
 * One bounded dispatch pass. Only the network waits overlap. The worker still
 * owns each claim, reserves one recipient at a time and writes each receipt.
 */
final class AudienceSesBatch
{
    private const MAX_PENDING = 8;
    private ?CurlMultiHandler $multi = null;
    private ?object $client = null;
    private ?string $generation = null;
    private int $lastStart = 0;
    private ?array $usageKey = null;
    private int $earlierUsage = 0;
    /** @var array<int,array{PromiseInterface,Closure}> */
    private array $pending = [];
    private bool $deferred = false;

    public function client(array $settings, array $credentials, callable $factory): object
    {
        if ($this->generation !== $settings['generation']) {
            $this->multi ??= new CurlMultiHandler(['select_timeout' => 0.001]);
            $this->client = $factory('ses', $settings, $credentials, $this->multi);
            $this->generation = $settings['generation'];
        }
        return $this->client;
    }

    /** Only the closed part of the usage window is immutable. Expiring permits
     * stay counted conservatively for the few seconds left in this pass. */
    public function earlierUsage(mysqli $db, array $settings): int
    {
        $key = [$settings['aws_account_id'], $settings['region'], $settings['quota_checked_at']];
        if ($this->usageKey !== $key) {
            $this->earlierUsage = audienceSesEarlierUsage($db, $settings);
            $this->usageKey = $key;
        }
        return $this->earlierUsage;
    }

    private function tick(): void
    {
        $this->multi->tick();
        Utils::queue()->run();
    }

    /** Service active transfers while waiting for the shared database clock. */
    public function pace(int $delayUs): void
    {
        $until = hrtime(true) + $delayUs * 1000;
        while (($left = $until - hrtime(true)) > 0) {
            if ($this->pending && $left > 1_000_000) {
                $this->tick();
                // A completed transfer has no socket to wait on.
                if ($left > 2_000_000) usleep(250);
            } else {
                usleep((int)ceil($left / 1000));
            }
        }
    }

    public function start(object $client, array $request, int $intervalUs): PromiseInterface
    {
        // Database and policy checks have variable latency. Space the actual
        // request starts too, without adding their entire cost to each interval.
        $until = $this->lastStart + $intervalUs * 1000;
        while (($left = $until - hrtime(true)) > 0) usleep((int)ceil($left / 1000));
        try {
            $promise = $client->sendEmailAsync($request);
            // Signing and transport handoff can be deferred until this first tick.
            $this->tick();
            return $promise;
        } finally {
            // Preserve the full interval even if the handoff was slow or threw.
            $this->lastStart = hrtime(true);
        }
    }

    public function track(PromiseInterface $promise, Closure $record): void
    {
        $this->pending[] = [$promise, $record];
    }

    public function hasPending(): bool
    {
        return (bool)$this->pending;
    }

    /** Wait for capacity, or for every outstanding receipt on exit. Never retry a failed promise. */
    public function collect(bool $drain = false): bool
    {
        $error = null;
        while ($this->pending) {
            $this->tick();
            foreach ($this->pending as $key => [$promise, $record]) {
                if ($promise->getState() === PromiseInterface::PENDING) continue;
                unset($this->pending[$key]);
                try {
                    $outcome = $promise->wait();
                } catch (Throwable $failure) {
                    $outcome = $failure;
                    if ($failure instanceof MailBudgetDeferredException) $this->deferred = true;
                }
                try {
                    $record($outcome);
                } catch (Throwable $failure) {
                    $error ??= $failure;
                }
            }
            if (!$drain && count($this->pending) < self::MAX_PENDING) break;
            if ($this->pending) usleep(250);
        }
        if ($error) throw $error;
        return !$this->deferred;
    }
}

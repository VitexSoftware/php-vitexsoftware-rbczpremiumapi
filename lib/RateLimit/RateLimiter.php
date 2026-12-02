<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://github.com/VitexSoftware/php-vitexsoftware-rbczpremiumapi
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace VitexSoftware\Raiffeisenbank\RateLimit;

class RateLimiter
{
    /**
     * Pseudo client id used to key the host-wide, self-tracked request counter
     * in the store (see {@see checkGlobalBeforeRequest()}). Never collides with
     * a real client id, which is always a certificate SHA1 fingerprint.
     */
    public const GLOBAL_CLIENT_ID = '__global_host__';

    private RateLimitStoreInterface $store;
    private bool $waitMode;
    private string $lockDir;
    private int $globalRateLimitPerSecond;
    private int $maxWaitSeconds;

    /**
     * Create a RateLimiter configured with a storage backend and a handling mode for exceeded limits.
     *
     * @param RateLimitStoreInterface $store                    storage backend for per-client rate-limit state
     * @param bool                    $waitMode                 if true, the limiter will wait until the limit window resets; if false, it will throw a RateLimitExceededException when limits are exceeded
     * @param string                  $lockDir                  directory used to store per-client lock files that serialize concurrent requests (defaults to the system temp directory)
     * @param int                     $globalRateLimitPerSecond host-wide cap on requests per second across ALL certificates/clients sharing this store, enforced by {@see checkGlobalBeforeRequest()}; 0 disables it (default, no behavior change)
     * @param int                     $maxWaitSeconds           in wait mode, the longest this limiter will ever sleep for; a required wait beyond this (e.g. most of a day-window reset) throws RateLimitExceededException instead of blocking the caller
     */
    public function __construct(RateLimitStoreInterface $store, bool $waitMode = true, ?string $lockDir = null, int $globalRateLimitPerSecond = 0, int $maxWaitSeconds = 300)
    {
        $this->store = $store;
        $this->waitMode = $waitMode;
        $this->lockDir = $lockDir ?? sys_get_temp_dir();
        $this->globalRateLimitPerSecond = $globalRateLimitPerSecond;
        $this->maxWaitSeconds = $maxWaitSeconds;
    }

    /**
     * Acquire an exclusive, cross-process lock for the given client so that concurrent
     * processes sharing the same client (e.g. the same certificate) serialize their
     * check-send-update cycle instead of racing past each other's stale counters.
     *
     * The lock is released with {@see releaseLock()}; it is also released automatically
     * by the OS if the process dies while holding it.
     *
     * @param string $clientId identifier of the client to lock (used to derive the lock file name)
     *
     * @return resource the open, locked file handle to pass to releaseLock()
     */
    public function acquireLock(string $clientId)
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $clientId);
        $handle = fopen($this->lockDir.'/rbczpremiumapi_'.$safeId.'.lock', 'c');

        if ($handle === false) {
            throw new \RuntimeException('Unable to open rate-limit lock file for client '.$clientId);
        }

        flock($handle, \LOCK_EX);

        return $handle;
    }

    /**
     * Release a lock previously acquired with {@see acquireLock()}.
     *
     * @param resource $handle the file handle returned by acquireLock()
     */
    public function releaseLock($handle): void
    {
        flock($handle, \LOCK_UN);
        fclose($handle);
    }
    /**
     * Space out calls of one operation so they never exceed its own per-second limit.
     *
     * Raiffeisenbank caps some operations below the general 10 req/s, e.g. 'Get Transaction
     * List' at 4 req/s (announced November 2026). The bank's X-RateLimit-* headers only report
     * the quota of the last operation called, so the per-certificate counters cannot track that
     * lower cap. This method remembers when the operation was last called for the client and
     * sleeps for the rest of the minimal interval (at most 1/$perSecond s, i.e. 250 ms for
     * 4 req/s). It always sleeps, even when wait mode is off, because the delay is sub-second.
     *
     * Call it while holding {@see acquireLock()} for the same client, so the read-sleep-write
     * of the timestamp file is serialized across processes.
     *
     * @param string $clientId  client identifier (certificate fingerprint)
     * @param string $operation operation name, e.g. 'getTransactionList'
     * @param int    $perSecond maximal number of calls of this operation per second; 0 disables pacing
     */
    public function paceOperation(string $clientId, string $operation, int $perSecond): void
    {
        if ($perSecond <= 0) {
            return;
        }

        $interval = 1.0 / $perSecond;
        $safeId = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $clientId.'_'.$operation);
        $stampFile = $this->lockDir.'/rbczpremiumapi_'.$safeId.'.last';

        // The lock directory may be shared (system temp): never follow a planted
        // symlink and never let the stamp make us wait longer than one interval.
        clearstatcache(true, $stampFile);

        if (is_link($stampFile) || (file_exists($stampFile) && (!is_file($stampFile) || (\function_exists('posix_geteuid') && fileowner($stampFile) !== posix_geteuid())))) {
            return; // not our regular file (symlink, FIFO, someone else's): do not touch it
        }

        $last = is_readable($stampFile) ? (float) file_get_contents($stampFile, false, null, 0, 32) : 0.0;
        $now = microtime(true);

        if (!is_finite($last) || $last > $now) {
            $last = 0.0;
        }

        $wait = min(max($last + $interval - $now, 0.0), $interval);

        if ($wait > 0) {
            usleep((int) ceil($wait * 1000000));
        }

        $umask = umask(0077);
        @file_put_contents($stampFile, sprintf('%.6F', microtime(true)), \LOCK_EX);
        umask($umask);
    }

    /**
     * Indicates whether the limiter is configured to wait when a rate limit is exceeded.
     *
     * @return bool `true` if the limiter waits until the rate-limit window expires, `false` otherwise
     */
    public function isWaitMode(): bool
    {
        return $this->waitMode;
    }

    /**
     * Stores remaining rate-limit counts for a client for both the one-second and 24-hour windows.
     *
     * @param string $clientId        Fingerprint identifying the client (e.g., certificate SHA1, serial+issuer).
     * @param int    $remainingSecond remaining requests in the current one-second window
     * @param int    $remainingDay    remaining requests in the current 24-hour window
     * @param int    $timestamp       UNIX timestamp (seconds) when the limits were observed
     */
    public function handleRateLimits(
        string $clientId,
        int $remainingSecond,
        int $remainingDay,
        int $timestamp,
    ): void {
        $this->store->set($clientId, 'second', $remainingSecond, $timestamp);
        $this->store->set($clientId, 'day', $remainingDay, $timestamp);
    }

    /**
     * Ensures the client is allowed to make the next request by enforcing per-second and per-day rate limits.
     *
     * If a window is exhausted and wait mode is enabled, pauses execution for the required seconds to clear the window;
     * otherwise throws a RateLimitExceededException.
     *
     * @param string $clientId identifier of the client whose rate limits are checked
     *
     * @throws RateLimitExceededException if a rate limit is exceeded and wait mode is disabled
     */
    public function checkBeforeRequest(string $clientId): void
    {
        $now = time();

        $second = $this->store->get($clientId, 'second');
        $day = $this->store->get($clientId, 'day');

        // second window
        if ($second && $second['remaining'] <= 0) {
            $wait = max(0, 1 - ($now - $second['timestamp']));

            if ($wait > 0) {
                error_log(sprintf('Rate-limit (second window) exceeded. Waiting %d seconds', $wait));
                usleep($wait * 1_000_000);
            }
        }

        // day window
        if ($day && $day['remaining'] <= 0) {
            $wait = max(0, 86400 - ($now - $day['timestamp']));

            if ($wait > 0) {
                if ($this->waitMode && $wait <= $this->maxWaitSeconds) {
                    error_log(sprintf('Rate-limit (day window) exceeded. Waiting %d seconds', $wait));
                    sleep($wait);
                } else {
                    throw new RateLimitExceededException('Rate-limit (day window) exceeded');
                }
            }
        }
    }

    /**
     * Enforces a host-wide, self-tracked cap on requests per second across every
     * certificate/client sharing this store.
     *
     * Unlike {@see checkBeforeRequest()}, this does NOT rely on RB's response
     * headers: those only ever report the remaining quota for the certificate
     * that made the request, so a gateway-level limit shared by many
     * certificates (e.g. per source IP or per account-holder) never shows up
     * as an exhausted window on any single certificate — each one still has
     * plenty of headroom while the shared limit is being blown through. This
     * method instead counts requests this library itself has sent, in a
     * fixed one-second bucket, and self-throttles against a configured cap.
     *
     * The caller MUST serialize calls to this method across processes (see
     * {@see acquireLock()} with {@see GLOBAL_CLIENT_ID}), since the
     * read-increment-write cycle here is not atomic on its own.
     *
     * A no-op when the cap is 0 (default): the true scope and size of RB's
     * gateway-level limit is not documented, so this is opt-in until it has
     * been confirmed and a sane value configured.
     *
     * @throws RateLimitExceededException if the cap is exceeded and wait mode is disabled
     */
    public function checkGlobalBeforeRequest(): void
    {
        if ($this->globalRateLimitPerSecond <= 0) {
            return;
        }

        $now = time();
        $bucket = $this->store->get(self::GLOBAL_CLIENT_ID, 'second');
        $count = ($bucket !== null && $bucket['timestamp'] === $now) ? $bucket['remaining'] : 0;

        if ($count >= $this->globalRateLimitPerSecond) {
            if ($this->waitMode) {
                error_log(sprintf('Global self-tracked rate limit (%d req/s) exceeded. Waiting 1 second', $this->globalRateLimitPerSecond));
                sleep(1);
                $now = time();
                $count = 0;
            } else {
                throw new RateLimitExceededException('Global rate limit exceeded (self-tracked, host-wide)');
            }
        }

        $this->store->set(self::GLOBAL_CLIENT_ID, 'second', $count + 1, $now);
    }
}

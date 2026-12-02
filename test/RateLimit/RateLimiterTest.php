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

use PHPUnit\Framework\TestCase;
use VitexSoftware\Raiffeisenbank\RateLimit\RateLimiter;
use VitexSoftware\Raiffeisenbank\RateLimit\RateLimitStoreInterface;

class RateLimiterTest extends TestCase
{
    public function testIsWaitModeDefaultTrue(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $limiter = new RateLimiter($mockStore);
        $this->assertTrue($limiter->isWaitMode());
    }

    public function testIsWaitModeFalse(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $limiter = new RateLimiter($mockStore, false);
        $this->assertFalse($limiter->isWaitMode());
    }

    public function testHandleRateLimitsCallsStoreSet(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->expects($this->exactly(2))
            ->method('set');
        $limiter = new RateLimiter($mockStore);
        $limiter->handleRateLimits('client', 1, 2, time());
    }

    public function testCheckBeforeRequestDoesNotThrow(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')->willReturn(['remaining' => 1, 'timestamp' => time()]);
        $limiter = new RateLimiter($mockStore);
        $this->expectNotToPerformAssertions();
        $limiter->checkBeforeRequest('client');
    }

    public function testAcquireLockSerializesSameClient(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir();
        $limiter = new RateLimiter($mockStore, false, $lockDir);

        $clientId = 'test-client-'.uniqid('', true);
        $lockFile = $lockDir.'/rbczpremiumapi_'.$clientId.'.lock';

        $handle = $limiter->acquireLock($clientId);

        try {
            $this->assertFileExists($lockFile);

            $secondHandle = fopen($lockFile, 'c');
            $this->assertFalse(
                flock($secondHandle, \LOCK_EX | \LOCK_NB),
                'A second exclusive lock for the same client must fail while the first is held',
            );
            fclose($secondHandle);
        } finally {
            $limiter->releaseLock($handle);
        }

        $thirdHandle = fopen($lockFile, 'c');
        $this->assertTrue(
            flock($thirdHandle, \LOCK_EX | \LOCK_NB),
            'The lock must become acquirable again once released',
        );
        flock($thirdHandle, \LOCK_UN);
        fclose($thirdHandle);

        @unlink($lockFile);
    }

    public function testCheckGlobalBeforeRequestIsNoOpWhenCapIsZero(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->expects($this->never())->method('get');
        $mockStore->expects($this->never())->method('set');

        $limiter = new RateLimiter($mockStore, true, null, 0);
        $limiter->checkGlobalBeforeRequest();
    }

    public function testCheckGlobalBeforeRequestAllowsRequestsUnderCap(): void
    {
        $now = time();
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')
            ->with(RateLimiter::GLOBAL_CLIENT_ID, 'second')
            ->willReturn(['remaining' => 2, 'timestamp' => $now]);
        $mockStore->expects($this->once())
            ->method('set')
            ->with(RateLimiter::GLOBAL_CLIENT_ID, 'second', 3, $now);

        $limiter = new RateLimiter($mockStore, true, null, 5);
        $limiter->checkGlobalBeforeRequest();
    }

    public function testCheckGlobalBeforeRequestThrowsWhenCapReachedAndWaitModeDisabled(): void
    {
        $now = time();
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')
            ->with(RateLimiter::GLOBAL_CLIENT_ID, 'second')
            ->willReturn(['remaining' => 5, 'timestamp' => $now]);
        $mockStore->expects($this->never())->method('set');

        $limiter = new RateLimiter($mockStore, false, null, 5);

        $this->expectException(\VitexSoftware\Raiffeisenbank\RateLimit\RateLimitExceededException::class);
        $limiter->checkGlobalBeforeRequest();
    }

    public function testCheckGlobalBeforeRequestStartsNewBucketForNewSecond(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')
            ->with(RateLimiter::GLOBAL_CLIENT_ID, 'second')
            ->willReturn(['remaining' => 5, 'timestamp' => time() - 10]);
        $mockStore->expects($this->once())
            ->method('set')
            ->with(RateLimiter::GLOBAL_CLIENT_ID, 'second', 1, $this->isType('int'));

        $limiter = new RateLimiter($mockStore, false, null, 5);
        $limiter->checkGlobalBeforeRequest();
    }

    public function testCheckBeforeRequestThrowsWhenDayWaitExceedsMaxWaitEvenInWaitMode(): void
    {
        $now = time();
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')->willReturnMap([
            ['client', 'second', ['remaining' => 1, 'timestamp' => $now]],
            ['client', 'day', ['remaining' => 0, 'timestamp' => $now]],
        ]);

        // wait mode enabled, but the day window won't reset for ~86400s, far beyond maxWaitSeconds
        $limiter = new RateLimiter($mockStore, true, null, 0, 5);

        $this->expectException(\VitexSoftware\Raiffeisenbank\RateLimit\RateLimitExceededException::class);
        $limiter->checkBeforeRequest('client');
    }

    public function testCheckBeforeRequestSleepsWhenDayWaitIsWithinMaxWait(): void
    {
        $now = time();
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $mockStore->method('get')->willReturnMap([
            ['client', 'second', ['remaining' => 1, 'timestamp' => $now]],
            // day window resets in ~1s, well within maxWaitSeconds
            ['client', 'day', ['remaining' => 0, 'timestamp' => $now - 86399]],
        ]);

        $limiter = new RateLimiter($mockStore, true, null, 0, 300);
        $this->expectNotToPerformAssertions();
        $limiter->checkBeforeRequest('client');
    }

    public function testAcquireLockSanitizesClientIdIntoFilename(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir();
        $limiter = new RateLimiter($mockStore, false, $lockDir);

        $clientId = '../../etc/passwd:'.uniqid('', true);
        $handle = $limiter->acquireLock($clientId);
        $limiter->releaseLock($handle);

        $matches = glob($lockDir.'/rbczpremiumapi_*etc_passwd*.lock');
        $this->assertNotEmpty($matches, 'Lock file must be created inside the configured lock directory');
        $this->assertFileDoesNotExist('/etc/passwd.lock');

        foreach ($matches as $match) {
            @unlink($match);
        }
    }

    public function testPaceOperationSpacesCallsOfLimitedOperation(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir().'/rbpace_'.uniqid('', true);
        mkdir($lockDir);
        $limiter = new RateLimiter($mockStore, false, $lockDir);

        $start = microtime(true);
        $limiter->paceOperation('cert', 'getTransactionList', 4);
        $limiter->paceOperation('cert', 'getTransactionList', 4);
        $limiter->paceOperation('cert', 'getTransactionList', 4);
        $elapsed = microtime(true) - $start;

        // three calls at 4 req/s need at least two 250 ms gaps
        $this->assertGreaterThanOrEqual(0.49, $elapsed);

        array_map('unlink', glob($lockDir.'/*'));
        rmdir($lockDir);
    }

    public function testPaceOperationDisabledWithZeroLimit(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir().'/rbpace_'.uniqid('', true);
        mkdir($lockDir);
        $limiter = new RateLimiter($mockStore, false, $lockDir);

        $limiter->paceOperation('cert', 'other', 0);
        $this->assertEmpty(glob($lockDir.'/*'), 'No timestamp file is written when pacing is disabled');
        rmdir($lockDir);
    }

    public function testPaceOperationIgnoresPlantedStamp(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir().'/rbpace_'.uniqid('', true);
        mkdir($lockDir);
        $limiter = new RateLimiter($mockStore, false, $lockDir);
        $stamp = $lockDir.'/rbczpremiumapi_cert_getTransactionList.last';

        foreach ([sprintf('%.6F', microtime(true) + 3600), 'INF', 'garbage'] as $planted) {
            file_put_contents($stamp, $planted);
            $start = microtime(true);
            $limiter->paceOperation('cert', 'getTransactionList', 4);
            $this->assertLessThanOrEqual(0.3, microtime(true) - $start, 'A planted stamp must not stall: '.$planted);
        }

        array_map('unlink', glob($lockDir.'/*'));
        rmdir($lockDir);
    }

    public function testPaceOperationDoesNotFollowSymlink(): void
    {
        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir().'/rbpace_'.uniqid('', true);
        mkdir($lockDir);
        $victim = $lockDir.'/victim';
        file_put_contents($victim, 'keep');
        symlink($victim, $lockDir.'/rbczpremiumapi_cert_getTransactionList.last');

        (new RateLimiter($mockStore, false, $lockDir))->paceOperation('cert', 'getTransactionList', 4);

        $this->assertSame('keep', file_get_contents($victim));
        array_map('unlink', glob($lockDir.'/*'));
        rmdir($lockDir);
    }

    public function testPaceOperationIgnoresFifo(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo not available');
        }

        $mockStore = $this->createMock(RateLimitStoreInterface::class);
        $lockDir = sys_get_temp_dir().'/rbpace_'.uniqid('', true);
        mkdir($lockDir);
        posix_mkfifo($lockDir.'/rbczpremiumapi_cert_getTransactionList.last', 0600);

        $start = microtime(true);
        (new RateLimiter($mockStore, false, $lockDir))->paceOperation('cert', 'getTransactionList', 4);

        $this->assertLessThanOrEqual(0.3, microtime(true) - $start);
        array_map('unlink', glob($lockDir.'/*'));
        rmdir($lockDir);
    }
}

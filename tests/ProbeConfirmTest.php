<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/lib/probe.php';

final class ProbeConfirmTest extends TestCase
{
    public function testOnlineOnFirstAttemptDoesNotRetryOrWait(): void
    {
        $events = [];
        $result = probe_confirm(
            static function () use (&$events): array {
                $events[] = 'probe';
                return ['online' => true, 'ping' => 12, 'data' => ['ok' => true], 'error' => null];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe'], $events);
        self::assertTrue($result['online']);
        self::assertSame(12, $result['ping']);
    }

    public function testLaterOnlineAttemptIsKeptAfterWaiting(): void
    {
        $events = [];
        $result = probe_confirm(
            static function () use (&$events): array {
                $events[] = 'probe';
                if (self::probeCount($events) < 3) {
                    return ['online' => false, 'ping' => null, 'data' => null, 'error' => 'timeout'];
                }
                return ['online' => true, 'ping' => 40, 'data' => null, 'error' => null];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe', 'wait', 'probe', 'wait', 'probe'], $events);
        self::assertTrue($result['online']);
        self::assertSame(40, $result['ping']);
    }

    public function testEveryAttemptOfflineReturnsTheLastFailureWithoutTrailingWait(): void
    {
        $events = [];
        $result = probe_confirm(
            static function () use (&$events): array {
                $events[] = 'probe';
                return ['online' => false, 'ping' => null, 'data' => null, 'error' => 'fail-' . self::probeCount($events)];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe', 'wait', 'probe', 'wait', 'probe'], $events);
        self::assertFalse($result['online']);
        self::assertSame('fail-' . PROBE_CONFIRM_ATTEMPTS, $result['error']);
    }

    public function testOnlineResultRespondsWithoutDeferringOrWaiting(): void
    {
        $events = [];
        $result = probe_confirm_deferred(
            static function () use (&$events): array {
                $events[] = 'probe';
                return ['online' => true, 'ping' => 12, 'data' => null, 'error' => null];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'respond';
            },
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe'], $events);
        self::assertTrue($result['online']);
    }

    public function testFirstFailureRespondsBeforeWaitingAndRemainingProbes(): void
    {
        $events = [];
        $result = probe_confirm_deferred(
            static function () use (&$events): array {
                $events[] = 'probe';
                $attempt = self::probeCount($events);
                if ($attempt < PROBE_CONFIRM_ATTEMPTS) {
                    return ['online' => false, 'ping' => null, 'data' => null, 'error' => 'fail-' . $attempt];
                }
                return ['online' => true, 'ping' => 7, 'data' => null, 'error' => null];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'respond';
            },
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe', 'respond', 'wait', 'probe', 'wait', 'probe'], $events);
        self::assertTrue($result['online']);
        self::assertSame(7, $result['ping']);
    }

    public function testDeferredFailuresReturnTheLastFailure(): void
    {
        $events = [];
        $result = probe_confirm_deferred(
            static function () use (&$events): array {
                $events[] = 'probe';
                return ['online' => false, 'ping' => null, 'data' => null, 'error' => 'fail-' . self::probeCount($events)];
            },
            PROBE_CONFIRM_ATTEMPTS,
            static function () use (&$events): void {
                $events[] = 'respond';
            },
            static function () use (&$events): void {
                $events[] = 'wait';
            }
        );

        self::assertSame(['probe', 'respond', 'wait', 'probe', 'wait', 'probe'], $events);
        self::assertFalse($result['online']);
        self::assertSame('fail-' . PROBE_CONFIRM_ATTEMPTS, $result['error']);
    }

    /** @param list<string> $events */
    private static function probeCount(array $events): int
    {
        return count(array_filter($events, static function (string $event): bool {
            return $event === 'probe';
        }));
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/lib/store.php';

final class CollectLockTest extends TestCase
{
    public function testBusyLockReturnsWithoutWaiting(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn('0');
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('query')
            ->with("SELECT GET_LOCK('robotmc_status_collect', 0)")
            ->willReturn($statement);

        self::assertFalse(checks_collect_lock($pdo));
    }

    public function testFreeLockIsTaken(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(1);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('query')->willReturn($statement);

        self::assertTrue(checks_collect_lock($pdo));
    }
}

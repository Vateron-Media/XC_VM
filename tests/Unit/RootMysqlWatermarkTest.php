<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\RootMysqlCronJob;

final class RootMysqlWatermarkTest extends TestCase {
	public function testFailedSyslogReadDoesNotBecomeZeroWatermark(): void {
		$rRead = new ReflectionMethod(RootMysqlCronJob::class, 'syslogWatermark');
		$rDb = new class {
			public bool $ok = false;
			public array $row = [];
			public function query(string $sql): bool { return $this->ok; }
			public function get_row(): array { return $this->row; }
		};
		$this->assertNull($rRead->invoke(null, $rDb));
		$rDb->ok = true;
		$this->assertNull($rRead->invoke(null, $rDb));
		$rDb->row = ['date' => null];
		$this->assertSame(0, $rRead->invoke(null, $rDb));
		$rDb->row = ['date' => 42];
		$this->assertSame(42, $rRead->invoke(null, $rDb));
	}
}

<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\UsersCronJob;
use XcVm\Core\Cluster\NodeFlows;
use XcVm\Core\Database\DatabaseHandler;

final class UsersDivergenceRetryTest extends TestCase {
	public function testFailedDivergenceWriteKeepsSpeedFileForNextPass(): void {
		if (!defined('SERVER_ID')) { define('SERVER_ID', 1); }
		$rBefore = $GLOBALS['db'] ?? null;
		$rDir = sys_get_temp_dir() . '/xcvm-divergence-' . bin2hex(random_bytes(5)) . '/';
		mkdir($rDir);
		$rFile = $rDir . 'aaaa';
		file_put_contents($rFile, '10');
		$rFlows = tempnam(sys_get_temp_dir(), 'xcvm-flow-');
		file_put_contents($rFlows, json_encode(['mode' => 0, 'flows' => 0, 'state' => 'active']));
		NodeFlows::usePath($rFlows);
		$rDb = new class extends DatabaseHandler {
			public bool $writable = false;
			private array $rows = [];
			public function __construct() {}
			public function query(string $query, mixed $buffered = false): bool {
				if (str_starts_with($query, 'SELECT `lines_live`.`uuid`')) {
					$this->rows = [['uuid' => 'aaaa', 'bitrate' => 1000]];
				} elseif (str_starts_with($query, 'SELECT `uuid`, `activity_id`')) {
					$this->rows = [['uuid' => 'aaaa', 'activity_id' => 7]];
				}
				return !str_starts_with($query, 'INSERT') || $this->writable;
			}
			public function get_rows(bool $use_id = false, string $column_as_id = '', bool $unique_row = true, string $sub_row_id = ''): array {
				return $this->rows;
			}
		};
		$GLOBALS['db'] = $rDb;
		try {
			$rWrite = new ReflectionMethod(UsersCronJob::class, 'writeDivergence');
			$rWrite->invoke(new UsersCronJob(), false, $rDir);
			$this->assertFileExists($rFile);
			$rDb->writable = true;
			$rWrite->invoke(new UsersCronJob(), false, $rDir);
			$this->assertFileDoesNotExist($rFile);
		} finally {
			$GLOBALS['db'] = $rBefore;
			NodeFlows::usePath(null);
			@unlink($rFile);
			@unlink($rFlows);
			rmdir($rDir);
		}
	}
}

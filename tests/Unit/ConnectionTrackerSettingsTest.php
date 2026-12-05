<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Stream\ConnectionTracker;
use XcVm\Infrastructure\Database\DatabaseFactory;

final class ConnectionTrackerSettingsTest extends TestCase {
	public function testFailedDatabaseReadDoesNotBecomeAnEmptyConnectionList(): void {
		$previous = $GLOBALS['rSettings'] ?? null;
		$db = new class extends DatabaseHandler {
			public function __construct() {}
			public function query(string $query, mixed $buffered = false): bool { return true; }
			public function get_rows(bool $use_id = false, string $column_as_id = '', bool $unique_row = true, string $sub_row_id = '') { return false; }
		};
		DatabaseFactory::set($db);
		SettingsManager::set(['redis_handler' => 0]);
		$GLOBALS['rSettings'] = [];
		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Cannot read live connection rows');
			ConnectionTracker::getConnections();
		} finally {
			$GLOBALS['rSettings'] = $previous;
			SettingsManager::set([]);
			DatabaseFactory::reset();
		}
	}

	public function testMissingLegacyRedisSettingUsesBootSettings(): void {
		$rPrevious = $GLOBALS['rSettings'] ?? null;
		$rDb = new class extends DatabaseHandler {
			public int $queries = 0;
			public function __construct() {}
			public function query(string $query, mixed $buffered = false): bool {
				$this->queries++;
				return true;
			}
			public function get_rows(bool $use_id = false, string $column_as_id = '', bool $unique_row = true, string $sub_row_id = ''): array {
				return [];
			}
		};
		DatabaseFactory::set($rDb);
		SettingsManager::set(['redis_handler' => 0]);
		$GLOBALS['rSettings'] = [];
		try {
			$this->assertSame([], ConnectionTracker::getConnections());
			$this->assertSame(1, $rDb->queries);
		} finally {
			$GLOBALS['rSettings'] = $rPrevious;
			SettingsManager::set([]);
			DatabaseFactory::reset();
		}
	}
}

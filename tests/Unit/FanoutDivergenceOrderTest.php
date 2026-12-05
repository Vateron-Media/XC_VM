<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\FanoutSyncCommand;
use XcVm\Core\Cluster\NodeFlows;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Core\Database\DatabaseHandler;

final class FanoutDivergenceOrderTest extends TestCase {
	public function testDivergenceRowsFollowIndexOrderRegardlessOfDaemonOrder(): void {
		if (!defined('SERVER_ID')) { define('SERVER_ID', 1); }
		$rBefore = [$GLOBALS['db'] ?? null, $GLOBALS['rSettings'] ?? null];
		$rPath = tempnam(sys_get_temp_dir(), 'xcvm-flow-');
		file_put_contents($rPath, json_encode(['mode' => 0, 'flows' => 0, 'state' => 'active']));
		NodeFlows::usePath($rPath);
		NodeRole::useMainBuild(true);
		$rDb = new class extends DatabaseHandler {
			public array $writes = [];
			public function __construct() {}
			public function ping(): bool { return true; }
			public function query(string $query, mixed $buffered = false): bool {
				if (str_starts_with($query, 'INSERT')) { $this->writes[] = $query; }
				return true;
			}
			public function get_rows(bool $use_id = false, string $column_as_id = '', bool $unique_row = true, string $sub_row_id = ''): array {
				return [['stream_id' => 10, 'bitrate' => 1000]];
			}
		};
		$GLOBALS['db'] = $rDb;
		$GLOBALS['rSettings'] = ['redis_handler' => 0];
		try {
			$rConns = [
				['uuid' => 'zzzz', 'stream_id' => 10, 'activity_id' => 9],
				['uuid' => 'aaaa', 'stream_id' => 10, 'activity_id' => 2],
				['uuid' => "bad'quote", 'stream_id' => 10, 'activity_id' => 3],
			];
			(new ReflectionMethod(FanoutSyncCommand::class, 'writeDivergence'))->invoke(new FanoutSyncCommand(), $rConns, ['zzzz' => 10, 'aaaa' => 20, "bad'quote" => 10]);
			$this->assertCount(2, $rDb->writes);
			$this->assertLessThan(strpos($rDb->writes[0], "('zzzz'"), strpos($rDb->writes[0], "('aaaa'"));
			$this->assertLessThan(strpos($rDb->writes[1], '(9,'), strpos($rDb->writes[1], '(2,'));
			$this->assertStringNotContainsString("bad'quote", implode('', $rDb->writes));
		} finally {
			[$GLOBALS['db'], $GLOBALS['rSettings']] = $rBefore;
			NodeFlows::usePath(null);
			NodeRole::useMainBuild(null);
			unlink($rPath);
		}
	}
}

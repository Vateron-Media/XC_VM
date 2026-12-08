<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Core\Logging\FileLogger;
use XcVm\Domain\Cluster\ClusterRoute;
use XcVm\Domain\Cluster\CommandBus;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\FakeClusterCrypto;

final class CommandBusErrorTest extends TestCase {
	#[DataProvider('writeFailures')]
	public function testFailedWriteLogsDriverErrorAfterRollback(bool $rThrows): void {
		$rError = 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key server_seq';
		$rDb = new class ($rError, $rThrows) extends DatabaseHandler {
			public int $rInserts = 0;

			public function __construct(private string $rError, private bool $rThrows) {
				// No connection: exercise the same refused-write contract as Database.
			}

			public function beginTransaction() {
				return $this->inTransaction = true;
			}

			public function rollback() {
				$this->inTransaction = false;
				$this->lastError = '';
				return true;
			}

			public function query(string $query, mixed $buffered = false): bool {
				$this->lastError = '';
				if (str_starts_with($query, 'INSERT INTO `cluster_commands`')) {
					$this->rInserts++;
					if ($this->rThrows) {
						throw new PDOException($this->rError);
					}
					$this->lastError = $this->rError;
					return false;
				}
				return true;
			}

			public function get_raw_row(): ?array {
				return ['server_id' => 5, 'state' => 'active', 'mode' => 2, 'flows' => NodeRegistry::FLOW_COMMANDS | NodeRegistry::FLOW_CONNECTIONS, 'node_uuid' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'gen' => 5, 'cmd_seq' => 0];
			}

			public function get_row() {
				return ['seq' => 0];
			}

			public function num_rows() {
				return 1;
			}

		};
		$rLog = (string) tempnam(sys_get_temp_dir(), 'xcvm-command-error-');
		DatabaseFactory::set($rDb);
		SettingsManager::set(['cluster_api_enabled' => 1]);
		ClusterRoute::useCrypto(static fn() => new FakeClusterCrypto());
		FileLogger::setLogFile($rLog);
		try {
			$this->assertSame([true, false], ClusterRoute::closeConnection(5, 'v1', false));
			$this->assertSame(CommandBus::ATTEMPTS, $rDb->rInserts);
			$this->assertFalse($rDb->isInTransaction());
			$this->assertSame('', $rDb->error(), 'rollback can clear the handle\'s last error');
			$rEntries = array_map(static fn(string $rLine): array => json_decode((string) base64_decode($rLine), true), file($rLog, FILE_IGNORE_NEW_LINES));
			$this->assertCount(1, $rEntries);
			$this->assertSame('Command conn.close for server 5 not queued (Command conn.close for server 5 not stored after 8 tries)', $rEntries[0]['message']);
			$this->assertSame($rError, $rEntries[0]['extra']);
		} finally {
			FileLogger::setLogFile(null);
			unlink($rLog);
			ClusterRoute::useCrypto(null);
			SettingsManager::set([]);
			DatabaseFactory::reset();
		}
	}

	public static function writeFailures(): array {
		return ['false' => [false], 'exception' => [true]];
	}
}

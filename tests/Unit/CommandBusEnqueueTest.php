<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Core\Logging\FileLogger;
use XcVm\Domain\Cluster\ClusterBus;
use XcVm\Domain\Cluster\ClusterClock;
use XcVm\Domain\Cluster\ClusterRoute;
use XcVm\Domain\Cluster\CommandBus;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\FakeClusterCrypto;

/**
 * The panel's Database::query() catches every PDOException and answers
 * false: a refused INSERT (the unique `(server_id, seq)` a concurrent
 * enqueue took, a lost connection) does not throw. CommandBus::enqueue()
 * relied on a throw to retry, so it woke the node and returned a cmd_id for
 * a row it never stored, and ClusterRoute reported the command queued.
 * TestDb lets the exception through, which hid it; this double answers as
 * Database does.
 */
final class CommandBusEnqueueTest extends TestCase {
	private const SID = 17;

	private TestDb $rInner;

	/** Database's contract over rInner (falseDb()). */
	private DatabaseHandler $rDb;

	private FakeClusterCrypto $rCrypto;

	private string $rLog;

	protected function setUp(): void {
		$this->rInner = new TestDb();
		foreach (['029_create_cluster_nodes', '030_create_cluster_commands'] as $rName) {
			$rSql = (string) file_get_contents(MAIN_HOME . 'migrations/database/up/' . $rName . '.sql');
			$this->rInner->exec((string) $rSql);
		}
		$this->rInner->exec('ALTER TABLE `cluster_nodes` ADD COLUMN `root_ready` tinyint(1) NOT NULL DEFAULT 0');
		$this->rDb = self::falseDb($this->rInner);
		DatabaseFactory::set($this->rDb);
		ClusterClock::fix(1800000000000);
		ClusterBus::useSocket(sys_get_temp_dir() . '/no-such-bus-' . bin2hex(random_bytes(4)) . '/cluster.sock');
		SettingsManager::set(['cluster_api_enabled' => 1]);
		$this->rCrypto = new FakeClusterCrypto();
		ClusterRoute::useCrypto(fn() => $this->rCrypto);
		NodeRegistry::startEnrolment(self::SID, '0f8fad5b-d9cb-469f-a165-70867728950e', random_bytes(32), random_bytes(32), 1);
		NodeRegistry::update(self::SID, ['state' => 'active', 'mode' => 1, 'flows' => NodeRegistry::FLOW_COMMANDS]);
		$this->rLog = (string) tempnam(sys_get_temp_dir(), 'xcvm-log');
		FileLogger::setLogFile($this->rLog);
	}

	protected function tearDown(): void {
		FileLogger::setLogFile(null);
		@unlink($this->rLog);
		ClusterRoute::useCrypto(null);
		ClusterBus::useSocket(null);
		ClusterClock::fix(null);
		SettingsManager::set([]);
		DatabaseFactory::reset();
	}

	/** @return list<array{0: int, 1: string, 2: string}> [seq, cmd_id, type] */
	private function rows(): array {
		$this->rInner->query('SELECT `seq`, `cmd_id`, `type` FROM `cluster_commands` WHERE `server_id` = ? ORDER BY `seq`', self::SID);
		return array_map(static fn(array $rRow): array => [(int) $rRow['seq'], (string) $rRow['cmd_id'], (string) $rRow['type']], $this->rInner->get_rows());
	}

	/** A transient refused write is retried in a fresh transaction. */
	public function testARefusedWriteIsRetried(): void {
		$this->rDb->rRefuseNext = 1;
		$rCmdID = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
		$this->assertSame([[1, $rCmdID, 'conn.drop']], $this->rows());
		$this->assertSame([2, 1], [$this->rDb->rInserts, $this->rDb->rRefused], 'the first try was refused, the second stored');
		$this->assertSame(1, json_decode(CommandBus::pending(self::SID, 0)[0]['doc'], true)['seq'], 'the signed seq is the stored one');
	}

	/** A write that keeps being refused: no cmd_id for a row that is not there, and the route says so. */
	public function testAWriteNeverStoredIsNeverReportedQueued(): void {
		$this->rDb->rRefuseAll = true;
		try {
			CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
			$this->fail('a cmd_id for a row never stored');
		} catch (\RuntimeException $rE) {
			$this->assertSame('Command conn.drop for server 17 not stored after ' . CommandBus::ATTEMPTS . ' tries', $rE->getMessage());
		}
		$this->assertSame(CommandBus::ATTEMPTS, $this->rDb->rInserts);
		$this->assertSame([], $this->rows());

		$this->assertSame([true, false], ClusterRoute::kill(self::SID, 4242, false), 'routed, not queued');
		$rLog = array_map(static fn(string $rLine): array => (array) json_decode((string) base64_decode($rLine), true), file($this->rLog, FILE_IGNORE_NEW_LINES) ?: []);
		$this->assertSame(['Command conn.kill_worker for server 17 not queued (Command conn.kill_worker for server 17 not stored after ' . CommandBus::ATTEMPTS . ' tries)'], array_column($rLog, 'message'));
	}

	/** A handle that throws instead (TestDb, PDO in exception mode) is retried the same way. */
	public function testAThrowingWriteIsRetriedToo(): void {
		$this->rDb->rThrow = true;
		$this->rDb->rRefuseNext = 1;
		$rCmdID = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
		$this->assertSame([[1, $rCmdID, 'conn.drop']], $this->rows());
		$this->assertSame(2, $this->rDb->rInserts);
	}

	public static function transactions(): array {
		return ['own transaction' => [false], 'caller transaction' => [true]];
	}

	#[DataProvider('transactions')]
	public function testFailedReplacementKeepsThePreviousCommand(bool $rOuter): void {
		$rFirst = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1'], 'drop:v1');
		$rOther = new TestDb($this->rInner->schema());
		if ($rOuter) {
			$this->rDb->beginTransaction();
			NodeRegistry::update(self::SID, ['last_seen_at' => 42]);
		}
		try {
			$this->rDb->rRefuseAll = true;
			try {
				CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1'], 'drop:v1');
				$this->fail('the replacement must fail');
			} catch (\RuntimeException $rError) {
				$this->assertStringContainsString('not stored after 8 tries', $rError->getMessage());
			}
			$this->assertSame([true, $rOuter], [CommandBus::waiting(self::SID, 'drop:v1'), $this->rDb->isInTransaction()]);
			$this->assertSame([[$rFirst, 'conn.drop']], array_map(static fn(array $rRow): array => [json_decode($rRow['doc'], true)['cmd_id'], json_decode($rRow['doc'], true)['type']], CommandBus::pending(self::SID, 0)));
			if ($rOuter) {
				DatabaseFactory::set($rOther);
				$this->assertNotSame(42, (int) NodeRegistry::byServer(self::SID)['last_seen_at'], 'the caller was not committed');
				$this->rDb->commit();
				$this->assertSame(42, (int) NodeRegistry::byServer(self::SID)['last_seen_at'], 'earlier caller work survives the failed enqueue');
			}
		} finally {
			if ($this->rDb->isInTransaction()) {
				$this->rDb->rollback();
			}
			DatabaseFactory::set($this->rDb);
		}
	}

	#[DataProvider('transactions')]
	public function testDeadlockRetriesOnlyAnOwnedTransaction(bool $rOuter): void {
		$this->rDb->rDeadlockNext = true;
		if ($rOuter) {
			$this->rDb->beginTransaction();
			NodeRegistry::update(self::SID, ['last_seen_at' => 42]);
		}
		try {
			$rCmdID = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
			$this->assertFalse($rOuter, 'a deadlocked caller must retry its whole transaction');
			$this->assertSame([[1, $rCmdID, 'conn.drop']], $this->rows());
			$this->assertSame(2, $this->rDb->rInserts);
		} catch (\RuntimeException $rError) {
			$this->assertTrue($rOuter);
			$this->assertSame(40001, $rError->getCode());
			$this->assertSame(1, $this->rDb->rInserts);
			$this->assertSame([], $this->rows());
			$this->assertNotSame(42, (int) NodeRegistry::byServer(self::SID)['last_seen_at']);
		}
		$this->assertFalse($this->rDb->isInTransaction());
	}

	public function testARefusedCommitDoesNotPublishTheFailedAttempt(): void {
		$this->rDb->rRefuseCommit = true;
		$rCmdID = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
		$this->assertSame([[1, $rCmdID, 'conn.drop']], $this->rows());
		$this->assertSame(2, $this->rDb->rInserts);
		$this->assertFalse($this->rDb->isInTransaction());
	}

	public function testARefusedNodeLockNeverWritesACommand(): void {
		$this->rDb->rRefuseLock = true;
		try {
			CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
			$this->fail('an enqueue without the node lock must fail');
		} catch (\RuntimeException $rError) {
			$this->assertSame('refused node lock', $rError->getPrevious()->getMessage());
		}
		$this->assertSame(0, $this->rDb->rInserts);
		$this->assertSame([], $this->rows());
		$this->assertFalse($this->rDb->isInTransaction());
	}

	/** A refused signature must not strand the row lock or an open transaction. */
	public function testSigningFailureReleasesTheNodeRow(): void {
		DatabaseFactory::set($this->rInner);
		$this->rCrypto->rRefuseSign = 'CLOCK';
		try {
			CommandBus::enqueue($this->rCrypto, self::SID, 'stream.start', ['stream_id' => 1]);
			$this->fail('signing should be refused');
		} catch (\XcVm\Core\Cluster\Crypto\ClusterRefusedException $rE) {
			$this->assertFalse($this->rInner->isInTransaction());
			$rOther = new TestDb($this->rInner->schema());
			$rOther->beginTransaction();
			$this->assertTrue($rOther->query('SELECT `server_id` FROM `cluster_nodes` WHERE `server_id` = ? FOR UPDATE NOWAIT;', self::SID));
			$rOther->rollback();
		}
		$this->assertSame([], $this->rows());
	}

	/** Another worker's sequence lock must not add a two-second wait to playback. */
	public function testLegacySequenceLockDoesNotBlockEnqueue(): void {
		DatabaseFactory::set($this->rInner);
		$this->rInner->query("SELECT CONCAT(DATABASE(), '.cmd_seq_', ?);", self::SID);
		$rLock = $this->rInner->get_col();
		$rOther = new TestDb();
		$rOther->query('SELECT GET_LOCK(?, 0);', $rLock);
		$this->assertSame('1', (string) $rOther->get_col());
		try {
			$rStart = microtime(true);
			$rCmdID = CommandBus::enqueue($this->rCrypto, self::SID, 'conn.drop', ['uuid' => 'v1']);
			$this->assertLessThan(1.0, microtime(true) - $rStart);
			$this->assertSame([[1, $rCmdID, 'conn.drop']], $this->rows());
		} finally {
			$rOther->query('SELECT RELEASE_LOCK(?);', $rLock);
		}
	}

	public function testNonBlockingRpcSubmissionReportsARefusedWrite(): void {
		$this->rDb->rRefuseAll = true;
		$this->assertFalse(\XcVm\Core\Cluster\NodeRpc::submit(self::SID, ['action'=>'stream','function'=>'start','stream_ids'=>[1]]));
		$this->assertSame([], $this->rows());
	}

	/**
	 * Database's contract over a TestDb: a statement that fails answers false
	 * (it never throws), or, with rThrow, throws as TestDb does. rRefuseNext
	 * refuses that many INSERTs; rRefuseAll refuses every one.
	 */
	private static function falseDb(TestDb $rInner): DatabaseHandler {
		return new class ($rInner) extends DatabaseHandler {
			public int $rRefuseNext = 0;

			public bool $rDeadlockNext = false;

			public bool $rRefuseCommit = false;

			public bool $rRefuseLock = false;

			public bool $rRefuseAll = false;

			public bool $rThrow = false;

			public int $rInserts = 0;

			public int $rRefused = 0;

			public function __construct(private TestDb $rInner) {
				// No parent constructor: it would connect to MySQL.
			}

			public function beginTransaction() {
				return $this->rInner->beginTransaction();
			}

			public function commit() {
				if ($this->rRefuseCommit) {
					$this->rRefuseCommit = false;
					return false;
				}
				return $this->rInner->commit();
			}

			public function rollback() {
				return $this->rInner->rollback();
			}

			public function isInTransaction() {
				return $this->rInner->isInTransaction();
			}

			public function query($query, ...$args): bool {
				$this->lastError = '';
				$this->lastErrorCode = '';
				if ($this->rRefuseLock && str_starts_with($query, 'SELECT * FROM `cluster_nodes`') && str_contains($query, 'FOR UPDATE')) {
					$this->lastError = 'refused node lock';
					return false;
				}
				if (str_starts_with($query, 'INSERT INTO `cluster_commands`')) {
					$this->rInserts++;
					if ($this->rDeadlockNext) {
						$this->rDeadlockNext = false;
						$this->rInner->rollback(); // InnoDB rolls back the whole deadlocked transaction.
						$this->lastError = 'Deadlock found when trying to get lock';
						$this->lastErrorCode = '40001';
						return false;
					}
					if ($this->rRefuseAll || $this->rRefuseNext > 0) {
						$this->rRefuseNext = max(0, $this->rRefuseNext - 1);
						$this->rRefused++;
						$this->lastError = 'refused command INSERT';
						if ($this->rThrow) {
							throw new \PDOException($this->lastError);
						}
						return false;
					}
				}
				try {
					return $this->rInner->query($query, ...$args);
				} catch (\PDOException $rE) {
					$this->lastError = $rE->getMessage();
					$this->lastErrorCode = (string) $rE->getCode();
					if ($this->rThrow) {
						throw $rE;
					}
					$this->rRefused += str_starts_with($query, 'INSERT INTO `cluster_commands`') ? 1 : 0;
					return false;
				}
			}

			public function get_row() {
				return $this->rInner->get_row();
			}

			public function get_raw_rows(): array {
				return $this->rInner->get_raw_rows();
			}

			public function get_raw_row(): ?array {
				return $this->rInner->get_raw_row();
			}

			public function get_rows($use_id = false, $column_as_id = '', $unique_row = true, $sub_row_id = '') {
				return $this->rInner->get_rows($use_id, $column_as_id, $unique_row, $sub_row_id);
			}

			public function num_rows(): int {
				return $this->rInner->num_rows();
			}
		};
	}
}

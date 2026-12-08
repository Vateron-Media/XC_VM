<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Cluster\ClusterBus;
use XcVm\Domain\Cluster\ClusterClock;
use XcVm\Domain\Cluster\CommandBus;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\FakeClusterCrypto;
use XcVm\Tests\Support\QueryLogDb;

final class CommandBusPruneTest extends TestCase {
	public function testPruningCannotCommitACallersTransaction(): void {
		$rDb = new TestDb();
		DatabaseFactory::set($rDb);
		$rDb->beginTransaction();
		try {
			try {
				CommandBus::prune();
				$this->fail('pruning must own its short batch transactions');
			} catch (\LogicException $rError) {
				$this->assertTrue($rDb->isInTransaction());
			}
		} finally {
			$rDb->rollback();
			DatabaseFactory::reset();
		}
	}

	public function testPruningPagesKeepFreshOutcomesAndDeliveredCredentialStrips(): void {
		$rDb = new TestDb();
		foreach (['029_create_cluster_nodes', '030_create_cluster_commands'] as $rName) {
			$rDb->exec(file_get_contents(MAIN_HOME . 'migrations/database/up/' . $rName . '.sql'));
		}
		DatabaseFactory::set($rDb);
		ClusterClock::fix(1800000000000);
		try {
			foreach ([5, 6] as $rSID) {
				NodeRegistry::startEnrolment($rSID, '0f8fad5b-d9cb-469f-a165-70867728950' . $rSID, random_bytes(32), random_bytes(32), 1);
			}
			$rInsert = $rDb->pdo->prepare('INSERT INTO `cluster_commands` (`server_id`, `seq`, `cmd_id`, `type`, `action`, `class`, `payload`, `sig`, `state`, `created_at`, `exp`, `acked_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
			for ($rSeq = 1; $rSeq <= 605; $rSeq++) {
				$rState = 'queued';
				$rType = 'conn.close';
				$rAction = null;
				$rExp = 1799999999;
				$rAcked = null;
				if ($rSeq === 601 || $rSeq === 602) {
					$rState = 'delivered';
					$rType = 'node.root';
					$rAction = 'strip_db_credentials';
					if ($rSeq === 602) { $rExp = 1800000000 - 86401; }
				} elseif ($rSeq === 603 || $rSeq === 604) {
					$rState = 'acked';
					$rAcked = $rSeq === 603 ? 1799999999 : 1800000000 - 86401;
				} elseif ($rSeq === 605) {
					$rExp = 1800000300;
				}
				$rInsert->execute([$rSeq % 2 ? 5 : 6, $rSeq, str_pad((string) $rSeq, 32, '0', STR_PAD_LEFT), $rType, $rAction, 'R', '{}', str_repeat('x', 64), $rState, 1799999000, $rExp, $rAcked]);
			}
			$rObserver = new TestDb($rDb->schema());
			$rLog = new QueryLogDb($rDb);
			$rChanged = false;
			$rLog->rBefore = static function (string $rSQL) use ($rObserver, &$rChanged): void {
				if (!$rChanged && str_contains($rSQL, 'FROM `cluster_nodes`') && str_contains($rSQL, 'FOR UPDATE')) {
					$rChanged = true;
					$rObserver->query("UPDATE `cluster_commands` SET `state` = 'acked', `acked_at` = ? WHERE `seq` = 1", ClusterClock::now());
				}
			};
			DatabaseFactory::set($rLog);
			CommandBus::prune();
			$rDb->query('SELECT `seq` FROM `cluster_commands` ORDER BY `seq`');
			$this->assertSame([1, 601, 603, 605], array_map('intval', array_column($rDb->get_rows(), 'seq')), 'a command acked after candidate selection must survive too');
			$this->assertFalse($rDb->isInTransaction());
			CommandBus::prune();
			$rDb->query('SELECT COUNT(*) AS n FROM `cluster_commands`');
			$this->assertSame(4, (int) $rDb->get_row()['n']);
		} finally {
			ClusterClock::fix(null);
			DatabaseFactory::reset();
		}
	}

	public function testPruningWaitsForTheWriterBeforeLockingItsCommands(): void {
		$rDb = new TestDb();
		foreach (['029_create_cluster_nodes', '030_create_cluster_commands'] as $rName) {
			$rDb->exec(file_get_contents(MAIN_HOME . 'migrations/database/up/' . $rName . '.sql'));
		}
		DatabaseFactory::set($rDb);
		ClusterBus::useSocket('/tmp/xcvm-no-prune-bus/cluster.sock');
		$rCrypto = new FakeClusterCrypto();
		NodeRegistry::startEnrolment(5, '0f8fad5b-d9cb-469f-a165-70867728950e', random_bytes(32), random_bytes(32), 1);
		$rOld = CommandBus::enqueue($rCrypto, 5, 'conn.drop', ['uuid' => 'old-a'], null, -1);
		$rAcked = CommandBus::enqueue($rCrypto, 5, 'conn.drop', ['uuid' => 'old-b'], 'replace', -1);
		$rDb->query("UPDATE `cluster_commands` SET `state` = 'acked', `acked_at` = ? WHERE `cmd_id` = ?", ClusterClock::now() - 86401, $rAcked);
		$rObserver = new TestDb($rDb->schema());
		$rReady = tempnam(sys_get_temp_dir(), 'xcvm-prune-');
		unlink($rReady);
		$rWorker = null;
		try {
			$rDb->beginTransaction();
			$rNew = CommandBus::enqueue($rCrypto, 5, 'conn.drop', ['uuid' => 'new'], 'replace');
			$rCode = <<<'PHP'
require $argv[1];
$db = new class (TestDb::connect($argv[2])) extends XcVm\Core\Database\DatabaseHandler {
	public function __construct(PDO $pdo) { $this->dbh = $pdo; }
};
XcVm\Infrastructure\Database\DatabaseFactory::set($db);
$db->query('SET SESSION innodb_lock_wait_timeout = 5');
$db->query('SELECT CONNECTION_ID() AS id');
file_put_contents($argv[3], (string) $db->get_raw_row()['id']);
XcVm\Domain\Cluster\CommandBus::prune();
PHP;
			$rWorker = proc_open(array_merge(xcvm_test_child_php(), ['-r', $rCode, dirname(__DIR__) . '/bootstrap.php', $rDb->schema(), $rReady]), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
			$this->assertIsResource($rWorker);
			$rWaiting = false;
			$rDeadline = microtime(true) + 3;
			while (microtime(true) < $rDeadline) {
				if (is_file($rReady)) {
					$rObserver->query("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID = ? AND COMMAND <> 'Sleep' AND TIME >= 1", (int) file_get_contents($rReady));
					if ((int) $rObserver->get_row()['n'] > 0) { $rWaiting = true; break; }
				}
				usleep(2000);
			}
			$this->assertTrue($rWaiting, 'the pruner has reached its blocking lock');
			$rObserver->beginTransaction();
			$this->assertTrue($rObserver->query('SELECT `id` FROM `cluster_commands` WHERE `cmd_id` = ? FOR UPDATE NOWAIT;', $rOld), 'prune must not hold an old command while waiting for the writer');
			$rObserver->rollback();
			$rDb->commit();
		} finally {
			if ($rObserver->isInTransaction()) { $rObserver->rollback(); }
			if ($rDb->isInTransaction()) { $rDb->rollback(); }
			if (is_resource($rWorker)) {
				$rOutput = stream_get_contents($rPipes[1]);
				$rErrors = stream_get_contents($rPipes[2]);
				fclose($rPipes[1]);
				fclose($rPipes[2]);
				$this->assertSame(0, proc_close($rWorker), $rOutput . $rErrors);
				$this->assertSame('', $rErrors);
			}
			@unlink($rReady);
			ClusterBus::useSocket(null);
			DatabaseFactory::reset();
		}
		$rObserver->query('SELECT `cmd_id` FROM `cluster_commands` ORDER BY `seq`');
		$this->assertSame([$rNew], array_column($rObserver->get_rows(), 'cmd_id'));
	}
}

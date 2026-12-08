<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XcVm\Domain\Cluster\ClusterBus;
use XcVm\Domain\Cluster\CommandBus;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\FakeClusterCrypto;

final class CommandBusConcurrencyTest extends TestCase {
	public static function outcomes(): array {
		return ['commit' => [true], 'rollback' => [false]];
	}

	#[DataProvider('outcomes')]
	public function testAWriterCannotPublishPastAnUncommittedCommand(bool $rCommit): void {
		$rDb = new TestDb();
		foreach (['029_create_cluster_nodes', '030_create_cluster_commands'] as $rName) {
			$rDb->exec(file_get_contents(MAIN_HOME . 'migrations/database/up/' . $rName . '.sql'));
		}
		DatabaseFactory::set($rDb);
		ClusterBus::useSocket('/tmp/xcvm-no-command-bus/cluster.sock');
		$rCrypto = new FakeClusterCrypto();
		NodeRegistry::startEnrolment(5, '0f8fad5b-d9cb-469f-a165-70867728950e', random_bytes(32), random_bytes(32), 1);
		CommandBus::enqueue($rCrypto, 5, 'conn.drop', ['uuid' => 'seed']);
		$rOther = new TestDb($rDb->schema());
		$rStarted = tempnam(sys_get_temp_dir(), 'xcvm-enqueue-');
		unlink($rStarted);
		$rWorker = null;
		try {
			$rDb->beginTransaction();
			$rFirst = CommandBus::enqueue($rCrypto, 5, 'conn.drop', ['uuid' => 'first']);
			$rCode = <<<'PHP'
require $argv[1];
$db = new class (TestDb::connect($argv[2])) extends XcVm\Core\Database\DatabaseHandler {
	public function __construct(PDO $pdo) { $this->dbh = $pdo; }
};
XcVm\Infrastructure\Database\DatabaseFactory::set($db);
XcVm\Domain\Cluster\ClusterBus::useSocket('/tmp/xcvm-no-command-bus/cluster.sock');
file_put_contents($argv[3], 'ready');
echo XcVm\Domain\Cluster\CommandBus::enqueue(new XcVm\Tests\Support\FakeClusterCrypto(), 5, 'conn.drop', ['uuid' => 'second']);
PHP;
			$rWorker = proc_open(array_merge(xcvm_test_child_php(), ['-r', $rCode, dirname(__DIR__) . '/bootstrap.php', $rDb->schema(), $rStarted]), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
			$this->assertIsResource($rWorker);
			$rDeadline = microtime(true) + 5;
			while (!is_file($rStarted) && microtime(true) < $rDeadline) {
				usleep(1000);
			}
			$this->assertFileExists($rStarted);
			DatabaseFactory::set($rOther);
			usleep(50000);
			$this->assertSame([], CommandBus::pending(5, 1), 'no higher sequence can overtake the uncommitted command');
			$this->assertTrue(proc_get_status($rWorker)['running']);
			$rCommit ? $rDb->commit() : $rDb->rollback();
			$rSecond = stream_get_contents($rPipes[1]);
			$rErrors = stream_get_contents($rPipes[2]);
			fclose($rPipes[1]);
			fclose($rPipes[2]);
			$this->assertSame(0, proc_close($rWorker), $rErrors);
			$rWorker = null;
			$this->assertSame('', $rErrors);
			$rCommands = array_map(static fn(array $rRow): array => json_decode($rRow['doc'], true), CommandBus::pending(5, 1));
			$this->assertSame($rCommit ? [2, 3] : [2], array_column($rCommands, 'seq'));
			$this->assertSame($rCommit ? [$rFirst, $rSecond] : [$rSecond], array_column($rCommands, 'cmd_id'));
		} finally {
			if ($rDb->isInTransaction()) {
				$rDb->rollback();
			}
			if (is_resource($rWorker)) {
				proc_terminate($rWorker);
				foreach ($rPipes as $rPipe) {
					if (is_resource($rPipe)) {
						fclose($rPipe);
					}
				}
				proc_close($rWorker);
			}
			@unlink($rStarted);
			ClusterBus::useSocket(null);
			DatabaseFactory::reset();
		}
	}
}

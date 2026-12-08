<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Cache\CacheRunState;
use XcVm\Tests\Support\InstallSchema;

final class CacheEngineRunIsolationTest extends TestCase {
	private const ENTRY = <<<'PHP'
<?php
$mode = $argv[1];
$in = json_decode($argv[2], true);
define('PHP_BIN', escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' worker ' . escapeshellarg($argv[2]));
require $in['bootstrap'];
foreach (['LINES_TMP_PATH' => 'lines', 'CACHE_TMP_PATH' => 'cache', 'STREAMS_TMP_PATH' => 'streams', 'SERIES_TMP_PATH' => 'series'] as $name => $sub) {
	define($name, $in['dir'] . '/' . $sub . '/');
}
XcVm\Core\Logging\FileLogger::setLogFile($in['dir'] . '/panel.log');
$args = $mode === 'worker' ? array_slice($argv, 5) : ($in['role'] === 'forced' ? ['force'] : []);
$db = new class (TestDb::connect($in['schema']), $in, $mode === 'worker', $args[0] ?? '') extends XcVm\Core\Database\DatabaseHandler {
	public int $lastCacheWrites = 0;
	public function __construct(PDO $pdo, private array $in, private bool $worker, private string $type) { $this->dbh = $pdo; }
	public function query(string $query, mixed $buffered = false) {
		if ($this->worker && $this->in['fail'] && $this->type === 'groups' && str_contains($query, 'FROM `streams_episodes`')) { return false; }
		$result = parent::query(...func_get_args());
		if ($result && str_starts_with($query, 'UPDATE `settings` SET `last_cache`')) { $this->lastCacheWrites++; }
		return $result;
	}
};
$GLOBALS['db'] = $db;
XcVm\Infrastructure\Database\DatabaseFactory::set($db);
if ($mode === 'worker' && $in['role'] === 'scheduled' && $args[0] === 'lines_per_ip') {
	$deadline = microtime(true) + 10;
	while (!is_file($in['dir'] . '/release') && microtime(true) < $deadline) { usleep(1000); }
}
$job = new class extends XcVm\Cli\CronJobs\CacheEngineCronJob {
	protected function assertRunAsXcVm(): bool { return true; }
};
ob_start();
$code = $job->execute($args);
$output = ob_get_clean();
if ($mode === 'worker') {
	file_put_contents($in['dir'] . '/worker-' . $in['role'] . '-' . $args[0], (string) getenv('XCVM_CACHE_RUN_ID'));
	if ($args[0] === 'groups') { touch($in['dir'] . '/ready-' . $in['role']); }
} else {
	echo json_encode(['last_cache_writes' => $db->lastCacheWrites, 'output' => $output]);
}
exit($code);
PHP;

	private TestDb $rDb;
	private string $rDir;

	protected function setUp(): void {
		$this->rDb = new TestDb();
		foreach (['settings', 'streams', 'streams_series', 'streams_episodes', 'lines', 'lines_activity', 'users_groups'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rDb->query('INSERT INTO `settings` (`id`, `enable_cache`, `cache_changes`, `cache_thread_count`) VALUES (1, 1, 0, 6)');
		$this->rDir = sys_get_temp_dir() . '/xcvm-cache-isolation-' . bin2hex(random_bytes(6));
		foreach (['lines', 'cache', 'streams', 'series'] as $rSub) {
			mkdir($this->rDir . '/' . $rSub, 0700, true);
		}
		file_put_contents($this->rDir . '/entry.php', self::ENTRY);
	}

	protected function tearDown(): void {
		$rFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->rDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($rFiles as $rFile) {
			$rFile->isDir() ? rmdir($rFile->getPathname()) : unlink($rFile->getPathname());
		}
		rmdir($this->rDir);
	}

	private function start(string $rRole, bool $rFail, ?string $rRunID = null): array {
		$rIn = ['dir' => $this->rDir, 'schema' => $this->rDb->schema(), 'bootstrap' => dirname(__DIR__) . '/bootstrap.php', 'role' => $rRole, 'fail' => $rFail];
		$rEnv = $rRunID === null ? null : array_merge(getenv(), ['XCVM_CACHE_RUN_ID' => $rRunID]);
		$rProcess = proc_open([PHP_BINARY, $this->rDir . '/entry.php', 'coordinator', json_encode($rIn)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes, null, $rEnv);
		$this->assertIsResource($rProcess);
		return [$rProcess, $rPipes];
	}

	private function finish(array $rRun): array {
		[$rProcess, $rPipes] = $rRun;
		$rOutput = stream_get_contents($rPipes[1]);
		$rErrors = stream_get_contents($rPipes[2]);
		fclose($rPipes[1]);
		fclose($rPipes[2]);
		$this->assertSame(0, proc_close($rProcess), $rOutput . $rErrors);
		$this->assertSame('', $rErrors);
		return json_decode($rOutput, true, 512, JSON_THROW_ON_ERROR);
	}

	public static function failures(): array {
		return ['scheduled worker fails' => [true], 'forced worker fails' => [false]];
	}

	public function testAnInvalidWorkerRunIDIsRejected(): void {
		[$rProcess, $rPipes] = $this->start('forced', false, '../outside');
		$rResult = json_decode(stream_get_contents($rPipes[1]), true, 512, JSON_THROW_ON_ERROR);
		$rErrors = stream_get_contents($rPipes[2]);
		fclose($rPipes[1]);
		fclose($rPipes[2]);
		$this->assertSame(1, proc_close($rProcess));
		$this->assertSame('', $rErrors);
		$this->assertSame(0, $rResult['last_cache_writes']);
		$this->assertStringContainsString('Invalid cache run id', $rResult['output']);
		$this->assertSame([], glob($this->rDir . '/cache/*'));
	}

	#[DataProvider('failures')]
	public function testOverlappingRunsKeepTheirOwnWorkerFailures(bool $rScheduledFails): void {
		$rNginx = proc_open([PHP_BINARY, '-r', 'cli_set_process_title("nginx: master xcvm-isolation-test"); echo "ready\n"; sleep(30);'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
		$this->assertIsResource($rNginx);
		fgets($rPipes[1]);
		$rScheduled = $rForced = null;
		try {
			$rScheduled = $this->start('scheduled', $rScheduledFails);
			$rDeadline = microtime(true) + 5;
			while (!is_file($this->rDir . '/ready-scheduled') && microtime(true) < $rDeadline) { usleep(1000); }
			$this->assertFileExists($this->rDir . '/ready-scheduled');
			$rForced = $this->start('forced', !$rScheduledFails);
			$rForcedResult = $this->finish($rForced);
			$rForced = null;
			$this->assertSame(['failed' => false, 'stalled' => false], CacheRunState::state($this->rDir . '/cache/'));
			$this->assertFileExists($this->rDir . '/cache/' . CacheRunState::UNFINISHED, 'the forced run cannot finish the scheduled run');
		} finally {
			touch($this->rDir . '/release');
			if ($rScheduled !== null) { $rScheduledResult = $this->finish($rScheduled); }
			if ($rForced !== null && is_resource($rForced[0])) { $this->finish($rForced); }
			proc_terminate($rNginx);
			foreach ($rPipes as $rPipe) { fclose($rPipe); }
			proc_close($rNginx);
		}
		$this->assertSame($rScheduledFails ? 0 : 1, $rScheduledResult['last_cache_writes'], $rScheduledResult['output']);
		$this->assertSame($rScheduledFails ? 1 : 0, $rForcedResult['last_cache_writes'], $rForcedResult['output']);
		$this->assertSame($rScheduledFails, CacheRunState::state($this->rDir . '/cache/')['failed']);
		$rIDs = [];
		foreach (['scheduled', 'forced'] as $rRole) {
			$rWorkers = glob($this->rDir . '/worker-' . $rRole . '-*');
			$this->assertCount(6, $rWorkers);
			$rIDs[$rRole] = array_values(array_unique(array_map('file_get_contents', $rWorkers)));
			$this->assertCount(1, $rIDs[$rRole]);
			$this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $rIDs[$rRole][0]);
		}
		$this->assertNotSame($rIDs['scheduled'], $rIDs['forced']);
		$this->assertSame([], glob($this->rDir . '/cache/' . CacheRunState::FAILED . '.*'));
	}
}

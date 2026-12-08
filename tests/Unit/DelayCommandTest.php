<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DelayCommandTest extends TestCase {
	private const WORKER = <<<'PHP'
namespace XcVm\Cli\Commands {
	function posix_getpwuid($uid) { return ['name' => 'xc_vm']; }
}
namespace XcVm\Domain\Stream {
	class StreamSource {
		public static function nodeRow($id, $db) { return ['id' => $id, 'delay_minutes' => 1, 'parent_id' => 0, 'pid' => 123]; }
	}
	class StreamStateWriter { public static function update(...$args) {} }
	class StreamProcess { public static function updateStream($id) {} }
}
namespace XcVm\Core\Process {
	class ProcessManager {
		public static function isStreamRunning($pid, $id) {
			static $pass = 0;
			if (!isset($GLOBALS['windows'][$pass])) { return false; }
			\publishDelayPlaylist($GLOBALS['windows'][$pass++]);
			return true;
		}
	}
}
namespace {
	require $argv[1];
	define('STREAMS_PATH', $argv[2] . '/streams/');
	define('DELAY_PATH', $argv[2] . '/delay/');
	define('SERVER_ID', 1);
	$GLOBALS['windows'] = json_decode($argv[3], true);
	$GLOBALS['db'] = new class { public function close_mysql() {} };
	function publishDelayPlaylist($first) {
		$data = "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXT-X-MEDIA-SEQUENCE:$first\n";
		for ($seq = $first; $seq < $first + 3; $seq++) { $data .= "#EXTINF:1,\n7_$seq.ts\n"; }
		file_put_contents(DELAY_PATH . '7_.m3u8', $data);
	}
	publishDelayPlaylist($GLOBALS['windows'][0]);
	XcVm\Core\Config\SettingsManager::set(['seg_time' => 1, 'seg_list_size' => 3, 'seg_delete_threshold' => 1, 'fanout_enabled' => 0]);
	exit((new XcVm\Cli\Commands\DelayCommand())->execute([7]));
}
PHP;

	public static function playlistAdvances(): array {
		return [
			'backlog and skipped segments' => [[100, 105], 108, [104, 105, 106, 107, 108]],
			'1250 accumulated segments' => [[1250, 1255], 1258, [1254, 1255, 1256, 1257, 1258]],
			'sequence starts at zero' => [[0, 5], 8, [4, 5, 6, 7, 8]],
			'first playlist' => [[0], 3, [0, 1, 2, 3]],
		];
	}

	#[DataProvider('playlistAdvances')]
	public function testPublishingPrunesAllObsoleteCopies(array $rWindows, int $rLast, array $rKept): void {
		$rDir = sys_get_temp_dir() . '/xcvm-delay-' . bin2hex(random_bytes(6));
		mkdir($rDir . '/streams', 0700, true);
		mkdir($rDir . '/delay', 0700);
		$rWorker = null;
		try {
			for ($rSeq = 0; $rSeq <= $rLast; $rSeq++) {
				file_put_contents($rDir . '/delay/7_' . $rSeq . '.ts', 'source-' . $rSeq);
				file_put_contents($rDir . '/streams/7_' . $rSeq . '.ts', 'plain-' . $rSeq);
				file_put_contents($rDir . '/streams/7_' . $rSeq . '.ts.enc', 'encrypted-' . $rSeq);
			}
			$rUnrelated = ['70_0.ts', '70_0.ts.enc', '7_metadata.ts', '7_2.ts.enc.tmp', '7_.key', '7_.iv'];
			foreach ($rUnrelated as $rFile) {
				file_put_contents($rDir . '/streams/' . $rFile, 'keep');
			}
			file_put_contents($rDir . '/streams/7_.monitor_delay', '999999999');
			$rWorker = proc_open(array_merge(xcvm_test_child_php(), ['-r', self::WORKER, dirname(__DIR__) . '/bootstrap.php', $rDir, json_encode($rWindows)]), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rPipes);
			$this->assertIsResource($rWorker);
			$rOutput = stream_get_contents($rPipes[1]);
			$rErrors = stream_get_contents($rPipes[2]);
			fclose($rPipes[1]);
			fclose($rPipes[2]);
			$this->assertSame(0, proc_close($rWorker), $rOutput . $rErrors);
			$rWorker = null;
			$this->assertSame('', $rErrors);
			$rActual = array_values(preg_grep('/^7_\d+\.ts(?:\.enc)?$/D', scandir($rDir . '/streams')));
			$rExpected = [];
			foreach ($rKept as $rSeq) {
				$rExpected[] = '7_' . $rSeq . '.ts';
				$rExpected[] = '7_' . $rSeq . '.ts.enc';
			}
			sort($rExpected);
			$this->assertSame($rExpected, $rActual, 'retain the playlist, one preceding grace segment and newer copies');
			preg_match_all('/^7_\d+\.ts$/m', file_get_contents($rDir . '/streams/7_.m3u8'), $rPublished);
			$rFirst = end($rWindows);
			$this->assertSame(['7_' . $rFirst . '.ts', '7_' . ($rFirst + 1) . '.ts', '7_' . ($rFirst + 2) . '.ts'], $rPublished[0]);
			foreach ($rUnrelated as $rFile) {
				$this->assertSame('keep', file_get_contents($rDir . '/streams/' . $rFile), $rFile);
			}
			$this->assertFileExists($rDir . '/delay/7_0.ts', 'source retention is independent of published-copy cleanup');
		} finally {
			if (is_resource($rWorker)) {
				proc_terminate($rWorker);
				proc_close($rWorker);
			}
			foreach (['streams', 'delay'] as $rSubdir) {
				foreach (glob($rDir . '/' . $rSubdir . '/*') ?: [] as $rFile) {
					unlink($rFile);
				}
				rmdir($rDir . '/' . $rSubdir);
			}
			rmdir($rDir);
		}
	}
}

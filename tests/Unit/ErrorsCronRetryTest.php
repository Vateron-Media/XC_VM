<?php

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\ErrorsCronJob;
use XcVm\Core\Cluster\LogSink;
use XcVm\Core\Config\SettingsManager;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ErrorsCronRetryTest extends TestCase {
	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/xcvm-errors-' . bin2hex(random_bytes(5)) . '/';
		mkdir($this->dir, 0700);
		define('STREAMS_PATH', $this->dir);
		define('LOGS_TMP_PATH', $this->dir);
		defined('SERVER_ID') || define('SERVER_ID', 1);
		SettingsManager::set(['stream_logs_save' => 1]);
	}

	protected function tearDown(): void {
		LogSink::useSink(null);
		SettingsManager::set([]);
		foreach (glob($this->dir . '*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	private function drain(): void {
		(new ReflectionMethod(ErrorsCronJob::class, 'loadCron'))->invoke(new ErrorsCronJob(), []);
	}

	public function testMissingLogAfterRotationIsSkipped(): void {
		$rRead = new ReflectionMethod(ErrorsCronJob::class, 'parseLog');
		$this->assertSame([], $rRead->invoke(new ErrorsCronJob(), sys_get_temp_dir() . '/missing-xcvm-log-' . bin2hex(random_bytes(6))));
	}

	public function testStreamErrorFileSurvivesFailedLogDelivery(): void {
		$file = $this->dir . '7.errors';
		file_put_contents($file, 'Source failed');
		LogSink::useSink(static fn(): bool => false);
		$this->drain();
		$this->assertSame('Source failed', file_get_contents($file));
		LogSink::useSink(static fn(): bool => true);
		$this->drain();
		$this->assertFileDoesNotExist($file);
	}

	public function testLiveStderrSurvivesDrainsUntilProcessExits(): void {
		$file = $this->dir . '7.errors';
		$writer = proc_open([PHP_BINARY, '-r', 'while ($line = fgets(STDIN)) { fwrite(STDERR, $line); echo "ok\n"; }'],
			[['pipe', 'r'], ['pipe', 'w'], ['file', $file, 'a']], $pipes);
		try {
			$this->assertIsResource($writer);
			file_put_contents($this->dir . '7_.pid', (string) proc_get_status($writer)['pid']);
			$inode = fileinode($file);
			stream_set_timeout($pipes[1], 3);
			fwrite($pipes[0], "first\n");
			$this->assertSame("ok\n", fgets($pipes[1]));
			LogSink::useSink(static fn(): bool => false);
			$this->drain();
			$this->assertSame("first\n", file_get_contents($file));

			$errors = [];
			LogSink::useSink(static function (string $type, array $rows) use (&$errors, $pipes): bool {
				$errors[] = array_column($rows, 'error');
				if (count($errors) === 1) {
					fwrite($pipes[0], "during delivery\n");
					self::assertSame("ok\n", fgets($pipes[1]));
				}
				return true;
			});
			$this->drain();
			$this->assertSame("during delivery\n", file_get_contents($file));
			$this->drain();
			$this->assertSame('', file_get_contents($file));
			clearstatcache(true, $file);
			$this->assertSame($inode, fileinode($file));

			SettingsManager::set(['stream_logs_save' => 0]);
			fwrite($pipes[0], "discard\n");
			$this->assertSame("ok\n", fgets($pipes[1]));
			$this->drain();
			$this->assertSame('', file_get_contents($file));
			$this->assertSame([['first'], ['during delivery']], $errors);
			fclose($pipes[0]);
			fclose($pipes[1]);
			proc_close($writer);
			$this->drain();
			$this->assertFileDoesNotExist($file);
		} finally {
			if (is_resource($writer)) {
				proc_terminate($writer);
				proc_close($writer);
			}
		}
	}

	public function testDeliveryDoesNotConsumeReplacementOrLinkedFiles(): void {
		$dir = $this->dir;
		$file = $dir . '7.errors';
		file_put_contents($file, "old\n");
		file_put_contents($dir . 'replacement', "new\n");
		symlink($dir . 'replacement', $dir . '8.errors');
		LogSink::useSink(static function (string $type, array $rows) use ($dir, $file): bool {
			self::assertSame(['old'], array_column($rows, 'error'));
			return rename($dir . 'replacement', $file);
		});
		$this->drain();
		$this->assertSame("new\n", file_get_contents($file));
	}
}

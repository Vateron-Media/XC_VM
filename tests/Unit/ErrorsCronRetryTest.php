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
	public function testMissingLogAfterRotationIsSkipped(): void {
		$rRead = new ReflectionMethod(ErrorsCronJob::class, 'parseLog');
		$this->assertSame([], $rRead->invoke(new ErrorsCronJob(), sys_get_temp_dir() . '/missing-xcvm-log-' . bin2hex(random_bytes(6))));
	}

	public function testStreamErrorFileSurvivesFailedLogDelivery(): void {
		$dir = sys_get_temp_dir() . '/xcvm-errors-' . bin2hex(random_bytes(5)) . '/';
		mkdir($dir);
		defined('STREAMS_PATH') || define('STREAMS_PATH', $dir);
		defined('LOGS_TMP_PATH') || define('LOGS_TMP_PATH', $dir);
		defined('SERVER_ID') || define('SERVER_ID', 1);
		SettingsManager::set(['stream_logs_save' => 1]);
		$file = $dir . '7.errors';
		file_put_contents($file, 'Source failed');
		$method = new ReflectionMethod(ErrorsCronJob::class, 'loadCron');
		try {
			LogSink::useSink(static fn(): bool => false);
			$method->invoke(new ErrorsCronJob(), []);
			$this->assertFileExists($file);
			LogSink::useSink(static fn(): bool => true);
			$method->invoke(new ErrorsCronJob(), []);
			$this->assertFileDoesNotExist($file);
		} finally {
			LogSink::useSink(null);
			SettingsManager::set([]);
			@unlink($file);
			@rmdir($dir);
		}
	}
}

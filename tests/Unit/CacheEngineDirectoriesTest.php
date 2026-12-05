<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\CronJobs\CacheEngineCronJob;

final class CacheEngineDirectoriesTest extends TestCase {
	public function testMissingCacheDirectoriesAreCreatedBeforeWorkersStart(): void {
		$rRoot = sys_get_temp_dir() . '/xcvm-cache-dirs-' . bin2hex(random_bytes(5));
		$rPaths = [$rRoot . '/lines', $rRoot . '/streams', $rRoot . '/series'];
		try {
			$this->assertTrue((new ReflectionMethod(CacheEngineCronJob::class, 'ensureDirectories'))->invoke(null, $rPaths));
			foreach ($rPaths as $rPath) {
				$this->assertDirectoryExists($rPath);
			}
		} finally {
			foreach ($rPaths as $rPath) {
				@rmdir($rPath);
			}
			@rmdir($rRoot);
		}
	}
}

<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\LlodCommand;

final class LlodSourceFailureTest extends TestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testOpenFailureReportsSourceErrorWithoutMissingHeadersWarning(): void {
		$dir = sys_get_temp_dir() . '/xcvm-llod-' . bin2hex(random_bytes(4)) . '/';
		mkdir($dir);
		define('STREAMS_PATH', $dir);
		define('TIMEOUT', 1);
		$source = 'file://' . $dir . 'missing.ts';
		$sniffed = '';
		$method = new ReflectionMethod(LlodCommand::class, 'getActiveStream');
		$method->setAccessible(true);
		$bufferLevel = ob_get_level();
		try {
			ob_start();
			$result = $method->invokeArgs(new LlodCommand(), [7, [$source], [], false, &$sniffed]);
			$output = ob_get_clean();
			$this->assertFalse($result);
			$this->assertStringContainsString('Failed to open stream', $output);
			$this->assertStringNotContainsString('Undefined variable', $output);
		} finally {
			if (ob_get_level() > $bufferLevel) {
				ob_end_clean();
			}
			@unlink($dir . '7.errors');
			@rmdir($dir);
		}
	}
}

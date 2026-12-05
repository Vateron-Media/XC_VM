<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\ScannerCommand;

final class ScannerSourceListTest extends TestCase {
	public function testScannerDistinguishesAConfiguredSourceFromAnEmptyOrInvalidList(): void {
		$method = new ReflectionMethod(ScannerCommand::class, 'sourcesForScan');
		$method->setAccessible(true);
		$this->assertSame(['http://example.test/live.ts'], $method->invoke(null, '["http://example.test/live.ts"]'));
		$this->assertSame([], $method->invoke(null, '[]'));
		$this->assertSame([], $method->invoke(null, '{"source":"http://example.test/live.ts"}'));
		$this->assertSame([], $method->invoke(null, null));
	}
}

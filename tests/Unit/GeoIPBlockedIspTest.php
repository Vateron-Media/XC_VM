<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Util\GeoIP;

final class GeoIPBlockedIspTest extends TestCase {
	public function testCacheDirectoryIsRecreatedAfterCleanup(): void {
		$property = new ReflectionProperty(GeoIP::class, 'cachePath');
		$previous = $property->getValue(null);
		$directory = sys_get_temp_dir() . '/xcvm-geoip-' . bin2hex(random_bytes(6)) . '/';
		$property->setValue(null, $directory);
		try {
			$method = new ReflectionMethod(GeoIP::class, 'getCachePath');
			$this->assertSame($directory, $method->invoke(null));
			$this->assertDirectoryExists($directory);
			rmdir($directory);
			$this->assertSame($directory, $method->invoke(null));
			$this->assertDirectoryExists($directory);
		} finally {
			$property->setValue(null, $previous);
			@rmdir($directory);
		}
	}
	public function testFailedBlocklistReadDeniesInsteadOfThrowing(): void {
		$this->assertSame(1, GeoIP::isISPBlocked('Example ISP', false));
		$this->assertSame(2, GeoIP::isISPBlocked('Example ISP', [['isp' => 'example isp', 'blocked' => 2]]));
		$this->assertSame(0, GeoIP::isISPBlocked('Example ISP', []));
	}
}

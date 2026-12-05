<?php

use PHPUnit\Framework\TestCase;
use XcVm\Public\Controllers\PlayerV2\PlayerCategoryHelper;

final class PlayerCategoryExternalColorTest extends TestCase {
	public function testExternalCategoryUsesParsedTagColor(): void {
		session_save_path(sys_get_temp_dir());
		@session_start(['use_cookies' => 0, 'cache_limiter' => '']);
		$previous = $_SESSION;
		try {
			$_SESSION['is_external_xc'] = true;
			$_SESSION['external_xc'] = ['server' => 'http://example.test', 'username' => 'viewer', 'password' => 'fixture'];
			$_SESSION['ext_live_cats_' . md5('http://example.testviewer')] = [['id' => 7, 'category_name' => 'VIP | Sports']];
			$service = \XcVm\Domain\External\ExternalXtreamService::fromSession();
			$this->assertNotNull($service);
			$this->assertCount(1, $service->getLiveCategories());
			$categories = PlayerCategoryHelper::getCategories(['is_external_xc' => true], 'live');
			$this->assertSame('danger', $categories[0]['color']);
			$this->assertSame('VIP', $categories[0]['tag']);
		} finally {
			$_SESSION = $previous;
			session_destroy();
		}
	}
}

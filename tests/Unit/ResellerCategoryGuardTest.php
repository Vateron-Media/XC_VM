<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Http\RequestManager;

final class ResellerCategoryGuardTest extends TestCase {
	public function testAllResellerListsLabelAnEmptyOrUnknownCategory(): void {
		$source = (string) file_get_contents(MAIN_HOME . 'Public/Controllers/Reseller/ResellerTableController.php');
		preg_match_all('/\$rCategoryIDs = json_decode\(\$rRow\[.category_id.\], true\);(.*?)\$rReturn\[.data.\]\[\] =/s', $source, $matches);
		$this->assertCount(4, $matches[1]);
		foreach ($matches[1] as $body) {
			RequestManager::set([]);
			$rRow = ['category_id' => 'null', 'movie_properties' => '{}'];
			$rCategories = [];
			eval('use XcVm\\Core\\Http\\RequestManager; $rCategoryIDs = json_decode($rRow["category_id"], true);' . $body);
			$this->assertSame('No Category', $rCategory);

			RequestManager::set(['category' => '-1']);
			eval('use XcVm\\Core\\Http\\RequestManager; $rCategoryIDs = json_decode($rRow["category_id"], true);' . $body);
			$this->assertSame('No Category', $rCategory);
		}
	}
}

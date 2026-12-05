<?php

use PHPUnit\Framework\TestCase;
use XcVm\Public\Controllers\Reseller\ResellerTableController;

final class ResellerReportScopeTest extends TestCase {
	public function testApiAndSessionTableRequestsAlwaysIncludeTheResellersOwnId(): void {
		$rScope = new ReflectionMethod(ResellerTableController::class, 'reportScope');
		$this->assertSame([12, 14], $rScope->invoke(null, ['id' => 12], ['all_reports' => [14]]));
		$this->assertSame([12], $rScope->invoke(null, ['id' => 12, 'reports' => []], ['all_reports' => []]));
		$this->assertSame([12, 14], $rScope->invoke(null, ['id' => 12, 'reports' => [12, '14']], ['all_reports' => [99]]));
	}
}

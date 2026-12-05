<?php

use PHPUnit\Framework\TestCase;
use XcVm\Public\Controllers\Api\AdminAPIWrapper;

final class AdminApiParseErrorTest extends TestCase {
	public function testModuleCallResolvesStatusWithoutControllerErrorMap(): void {
		if (!defined('STATUS_XCVM_TEST_PARSE_ERROR')) {
			define('STATUS_XCVM_TEST_PARSE_ERROR', 731846);
		}
		class_exists(AdminAPIWrapper::class);
		$rPrevious = $GLOBALS['_ERRORS'] ?? null;
		$GLOBALS['_ERRORS'] = null;
		try {
			$this->assertSame('STATUS_XCVM_TEST_PARSE_ERROR', \XcVm\Public\Controllers\Api\parseError(['status' => STATUS_XCVM_TEST_PARSE_ERROR])['status']);
		} finally {
			$GLOBALS['_ERRORS'] = $rPrevious;
		}
	}
}

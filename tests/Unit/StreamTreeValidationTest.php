<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Stream\StreamService;

final class StreamTreeValidationTest extends TestCase {
	public function testMalformedServerTreeIsRejectedBeforeAnyStreamWrite(): void {
		defined('STATUS_INVALID_INPUT') || define('STATUS_INVALID_INPUT', 43);
		set_error_handler(static function (int $number, string $message): never { throw new ErrorException($message, 0, $number); });
		try {
			foreach ([[], ['server_tree_data' => '{'], ['server_tree_data' => []]] as $data) {
				$this->assertSame(STATUS_INVALID_INPUT, StreamService::process($data)['status']);
				$this->assertSame(STATUS_INVALID_INPUT, StreamService::massEdit(['c_server_tree' => '1'] + $data)['status']);
			}
		} finally {
			restore_error_handler();
		}
	}

	public function testMalformedTitleSyncIsRejectedBeforeAnyStreamWrite(): void {
		defined('STATUS_INVALID_INPUT') || define('STATUS_INVALID_INPUT', 43);
		foreach (['7', '7_', '_9', '0_9', '7_0', '7_9_extra', ['7_9']] as $titleSync) {
			$this->assertSame(STATUS_INVALID_INPUT, StreamService::process(['server_tree_data' => '[]', 'title_sync' => $titleSync])['status']);
		}
	}
}

<?php

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Bootstrap\AdminScopeBootstrap;

final class AdminSetupGateTest extends TestCase {
	public function testOnlyAConfirmedEmptyAdminCountAllowsSetup(): void {
		$db = new class {
			public bool $queryOk = true;
			public array $row = ['count' => 0];
			public function query(string $sql): bool { return $this->queryOk; }
			public function get_row(): array { return $this->row; }
		};
		$this->assertFalse(AdminScopeBootstrap::adminExists($db));
		$db->row = ['count' => 1];
		$this->assertTrue(AdminScopeBootstrap::adminExists($db));
		$db->row = [];
		$this->expectException(RuntimeException::class);
		AdminScopeBootstrap::adminExists($db);
	}

	public function testFailedQueryCannotOpenSetup(): void {
		$db = new class {
			public function query(string $sql): bool { return false; }
		};
		$this->expectException(RuntimeException::class);
		AdminScopeBootstrap::adminExists($db);
	}
}

<?php

use PHPUnit\Framework\TestCase;
use XcVm\Ministra\PortalHelpers;

final class MinistraAddedSortTest extends TestCase {
	public function testSortUsesEachRowsAvailableDateWithoutRequiringAdded(): void {
		$rows = [
			['last_modified' => '2026-01-02'],
			['added' => '2026-01-03'],
			['last_modified' => '2026-01-01'],
		];
		uasort($rows, [PortalHelpers::class, 'sortArrayStreamAdded']);
		$this->assertSame(['2026-01-03', '2026-01-02', '2026-01-01'], array_values(array_map(static fn(array $row) => $row['added'] ?? $row['last_modified'], $rows)));
	}
}

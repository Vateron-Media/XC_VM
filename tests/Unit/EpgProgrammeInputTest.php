<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Epg\EpgService;

final class EpgProgrammeInputTest extends TestCase {
	public function testMalformedRequestIdsDoNotReachTheEpgQuery(): void {
		$this->assertNull(EpgService::getProgramme('1', 'invalid'));
		$this->assertNull(EpgService::getProgramme(['1'], '2'));
		$this->assertNull(EpgService::getProgramme('1', ['2']));
	}
}

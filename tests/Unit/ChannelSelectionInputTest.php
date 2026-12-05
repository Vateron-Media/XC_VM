<?php

use PHPUnit\Framework\TestCase;

final class ChannelSelectionInputTest extends TestCase {
	public function testMissingSelectionsAreEmptyAndSubmittedSelectionsSurvive(): void {
		$source = (string) file_get_contents(MAIN_HOME . 'Domain/Stream/ChannelService.php');
		$start = strpos($source, "foreach (['bouquets', 'category_id'] as \$rSelection)");
		$end = strpos($source, "\n\t\tglobal \$rSettings;", $start);
		$this->assertNotFalse($start);
		$this->assertNotFalse($end);
		$normalize = substr($source, $start, $end - $start);
		$rData = ['bouquets' => null];
		eval($normalize);
		$this->assertSame(['bouquets' => [], 'category_id' => []], $rData);
		$rData = ['bouquets' => [3], 'category_id' => [7]];
		eval($normalize);
		$this->assertSame(['bouquets' => [3], 'category_id' => [7]], $rData);
	}
}

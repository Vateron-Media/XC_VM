<?php

use PHPUnit\Framework\TestCase;

final class MinistraRequestShapeTest extends TestCase {
	public function testMissingOrArrayRequestFieldsBecomeEmptyStrings(): void {
		$rSource = (string) file_get_contents(MAIN_HOME . 'Ministra/portal.php');
		$rStart = strpos($rSource, '$rReqType =');
		$rEnd = strpos($rSource, '// PortalHandler', $rStart);
		$this->assertNotFalse($rStart);
		$this->assertNotFalse($rEnd);
		$rRead = static function (array $rRequest) use ($rSource, $rStart, $rEnd): array {
			$_REQUEST = $rRequest;
			eval(substr($rSource, $rStart, $rEnd - $rStart));
			return [$rReqType, $rReqAction];
		};
		$rBefore = $_REQUEST;
		try {
			$this->assertSame(['', ''], $rRead([]));
			$this->assertSame(['', ''], $rRead(['type' => ['stb'], 'action' => ['handshake']]));
			$this->assertSame(['stb', 'handshake'], $rRead(['type' => 'stb', 'action' => 'handshake']));
		} finally {
			$_REQUEST = $rBefore;
		}
	}
}

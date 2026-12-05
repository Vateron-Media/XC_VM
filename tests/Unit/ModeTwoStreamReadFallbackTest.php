<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Cluster\NodeFlows;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Domain\Stream\NodeStreams;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Stream\StreamSource;

final class ModeTwoStreamReadFallbackTest extends TestCase {
	private string $rFlows;

	protected function setUp(): void {
		$this->rFlows = tempnam(sys_get_temp_dir(), 'xcvm-mode2-');
		file_put_contents($this->rFlows, json_encode(['mode' => 2, 'flows' => 0, 'state' => 'active']));
		NodeFlows::usePath($this->rFlows);
		NodeRole::useMainBuild(false);
		if (!defined('SERVER_ID')) {
			define('SERVER_ID', 1);
		}
	}

	protected function tearDown(): void {
		NodeFlows::usePath(null);
		NodeRole::useMainBuild(null);
		unlink($this->rFlows);
	}

	public function testMissingReplicaNeverFallsBackToMysql(): void {
		$this->assertTrue(NodeRole::refusesConnects());
		$this->assertFalse(StreamSource::local());
		$rDb = new class {
			public function query(): never {
				throw new RuntimeException('Unexpected MySQL query');
			}
		};
		$this->assertNull(NodeStreams::liveChecks(false, $rDb));
		$this->assertNull(NodeStreams::createdIDs($rDb));
		$this->assertSame([], NodeStreams::createdChannels($rDb));
		$this->assertSame(0, NodeStreams::analysisCount($rDb));
		$this->assertNull(StreamSource::serverRow(9, null, $rDb));
		$this->assertNull(StreamSource::plainRow(9, $rDb));
		$this->assertSame([], StreamSource::sourceRow(9, $rDb));
		$this->assertSame(StreamProcess::MONITOR_FENCED, StreamProcess::startMonitor(9));
	}

	public function testFailedLegacyAnalysisCountSkipsThisPass(): void {
		file_put_contents($this->rFlows, json_encode(['mode' => 0, 'flows' => 0, 'state' => 'active']));
		NodeFlows::usePath($this->rFlows);
		$rDb = new class {
			public function query(): bool { return false; }
			public function get_row(): never { throw new RuntimeException('Failed query was read'); }
		};
		$this->assertSame(0, NodeStreams::analysisCount($rDb));
	}
}

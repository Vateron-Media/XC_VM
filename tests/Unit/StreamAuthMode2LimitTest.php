<?php

namespace XcVm\Streaming\Auth {
	function generateError(string $code): never {
		throw new \RuntimeException($code);
	}
}

namespace {
	use PHPUnit\Framework\TestCase;
	use XcVm\Core\Cluster\NodeFlows;
	use XcVm\Core\Cluster\NodeRole;
	use XcVm\Streaming\Auth\StreamAuth;

	final class StreamAuthMode2LimitTest extends TestCase {
		private string $flows;

		protected function setUp(): void {
			$this->flows = tempnam(sys_get_temp_dir(), 'xcvm-flows-');
			file_put_contents($this->flows, json_encode(['mode' => 2, 'flows' => 0, 'state' => 'active']));
			NodeFlows::usePath($this->flows);
			NodeRole::useMainBuild(false);
		}

		protected function tearDown(): void {
			NodeFlows::usePath(null);
			NodeRole::useMainBuild(null);
			@unlink($this->flows);
		}

		public function testModeTwoRefusesLimitedViewerWhenAgentFlowIsOff(): void {
			$this->expectExceptionMessage('STREAM_OFFLINE');
			StreamAuth::validateConnections(['id' => 7, 'max_connections' => 1, 'pair_id' => null], false, '', '203.0.113.7', null, 'viewer-7');
		}
	}
}

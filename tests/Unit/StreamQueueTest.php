<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Stream\ConnectionTracker;

final class StreamQueueTest extends TestCase {
	private const STREAM_ID = 987654321;
	private static bool $ownDir = false;

	public static function setUpBeforeClass(): void {
		if (!defined('SIGNALS_TMP_PATH')) {
			define('SIGNALS_TMP_PATH', sys_get_temp_dir() . '/xcvm-signal-queue-test/');
			self::$ownDir = true;
		}
		@mkdir(SIGNALS_TMP_PATH, 0777, true);
	}

	protected function tearDown(): void {
		@unlink(SIGNALS_TMP_PATH . 'queue_' . self::STREAM_ID);
		@unlink(SIGNALS_TMP_PATH . 'queue_' . self::STREAM_ID . '.lock');
	}

	public function testMissingOrCorruptQueueReadsAsEmpty(): void {
		$this->assertSame([], ConnectionTracker::queuePids(self::STREAM_ID));
		file_put_contents(SIGNALS_TMP_PATH . 'queue_' . self::STREAM_ID, 'broken');
		$this->assertSame([], ConnectionTracker::queuePids(self::STREAM_ID));
	}

	public function testQueueWritesAtomicallyAndCanBeCleared(): void {
		ConnectionTracker::addToQueue(self::STREAM_ID, getmypid());
		$this->assertSame([getmypid()], ConnectionTracker::queuePids(self::STREAM_ID));
		ConnectionTracker::removeFromQueue(self::STREAM_ID, getmypid());
		$this->assertSame([], ConnectionTracker::queuePids(self::STREAM_ID));
		ConnectionTracker::addToQueue(self::STREAM_ID, getmypid());
		ConnectionTracker::clearQueue(self::STREAM_ID);
		$this->assertSame([], ConnectionTracker::queuePids(self::STREAM_ID));
	}

	public function testQueueDirectoryIsRecreatedAfterTmpCleanup(): void {
		if (!self::$ownDir) {
			$this->markTestSkipped('Shared SIGNALS_TMP_PATH must not be removed');
		}
		@rmdir(SIGNALS_TMP_PATH);
		ConnectionTracker::addToQueue(self::STREAM_ID, getmypid());
		$this->assertSame([getmypid()], ConnectionTracker::queuePids(self::STREAM_ID));
	}
}

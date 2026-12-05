<?php

use PHPUnit\Framework\TestCase;
use XcVm\Streaming\Codec\FFprobeRunner;

final class VodSourceTracksTest extends TestCase {
	public function testProbeTracksKeepIndicesAndLanguagesForRepeatedTitles(): void {
		$tracks = FFprobeRunner::listTracks(['streams' => [
			['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
			['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng', 'title' => 'Stereo'], 'disposition' => ['default' => 1]],
			['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'tags' => ['language' => 'rus', 'title' => 'Stereo']],
			['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'rus']],
			['index' => 4, 'codec_type' => 'attachment', 'codec_name' => 'ttf'],
		]]);

		$this->assertSame([0, 1, 2, 3], array_column($tracks, 'index'));
		$this->assertSame(['video', 'audio', 'audio', 'subtitle'], array_column($tracks, 'kind'));
		$this->assertSame(['und', 'eng', 'rus', 'rus'], array_column($tracks, 'language'));
		$this->assertSame([false, true, false, false], array_column($tracks, 'default'));
	}
}

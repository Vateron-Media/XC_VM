<?php

namespace XcVm\Streaming\Fanout;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Stream\StreamSource;
use XcVm\Domain\Stream\StreamStateWriter;

/** #538: a cron hand-over must never interrupt a running channel. */
final class FanoutMonitorMigrationTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testOnlyAnAcceptedAdoptionRetiresThePhpWatchdog(): void {
		$dir = sys_get_temp_dir() . '/xcvm-migrate-' . bin2hex(random_bytes(6)) . '/';
		mkdir($dir, 0700);
		foreach (['STREAMS_PATH', 'LOGS_TMP_PATH', 'CACHE_TMP_PATH', 'DELAY_PATH'] as $name) {
			define($name, $dir);
		}
		define('SERVER_ID', 5);
		define('FANOUT_CTL_SOCK', $dir . 'control.sock');
		touch(FANOUT_CTL_SOCK);

		// In this child only, answer the real client's cURL requests in order.
		function curl_exec($handle) {
			[$url, $code, $body] = array_shift($GLOBALS['replies']);
			TestCase::assertSame('http://localhost' . $url, \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL));
			$GLOBALS['httpCode'] = $code;
			return $body;
		}
		function curl_getinfo($handle, $option) {
			return $GLOBALS['httpCode'];
		}

		$GLOBALS['rSettings'] = [
			'fanout_enabled' => 1, 'fanout_supervise' => 1, 'fanout_source_backend' => 'ffmpeg',
			'seg_time' => 6, 'seg_list_size' => 8, 'seg_delete_threshold' => 4, 'encrypt_hls' => 1,
			'live_streaming_pass' => 'secret', 'priority_backup' => 0, 'ffmpeg_warnings' => 0,
			'read_native_hls' => 0, 'dts_legacy_ffmpeg' => 0, 'ignore_keyframes' => 0,
			'stream_max_analyze' => 0, 'probesize' => 1000000, 'probe_extra_wait' => 0,
		];
		SettingsManager::set($GLOBALS['rSettings']);
		$GLOBALS['rServers'] = [1 => ['public_url_ip' => 'http://parent.invalid/'], 5 => ['rtmp_port' => 1935]];
		$GLOBALS['rFFMPEG_CPU'] = $GLOBALS['rFFMPEG_GPU'] = '/bin/ffmpeg';
		$GLOBALS['rFFPROBE'] = '/bin/ffprobe';
		StreamProcess::setDb($this->createStub(DatabaseHandler::class));
		StreamSource::useLoader(static fn ($what) => match ($what) {
			'server' => ['parent_id' => 1, 'server_id' => 5, 'on_demand' => 1],
			'stream' => [
				'id' => 7, 'type_key' => 'live', 'stream_source' => '[]', 'direct_proxy' => 0,
				'delay_minutes' => 0, 'custom_ffmpeg' => '', 'stream_all' => 0, 'custom_map' => '',
				'gen_timestamps' => 0, 'read_native' => 0, 'enable_transcode' => 0, 'transcode_profile_id' => 0,
				'transcode_attributes' => '[]', 'profile_options' => '[]', 'rtmp_output' => 0,
				'probesize_ondemand' => 0, 'llod' => 0, 'external_push' => '[]',
			],
			default => [],
		});
		$writes = [];
		StreamStateWriter::useSink(static function ($where, $fields) use (&$writes) {
			$writes[] = $fields;
			return true;
		});

		$workers = [];
		try {
			$this->assertTrue(StreamProcess::supervisionEnabled());
			$key = random_bytes(16);
			$iv = random_bytes(16);
			file_put_contents($dir . '7_.key', $key);
			file_put_contents($dir . '7_.iv', $iv);
			$GLOBALS['replies'] = [];
			foreach (['XC_VM[7]', 'Loopback[7]', 'LLOD[7]', 'ffmpeg ' . $dir . '7_.m3u8'] as $title) {
				$worker = proc_open([PHP_BINARY, '-r', 'cli_set_process_title($argv[1]); echo "ready\n"; sleep(15);', $title], [1 => ['pipe', 'w']], $pipes);
				$workers[] = $worker;
				$this->assertSame("ready\n", fgets($pipes[1]));
				fclose($pipes[1]);
				$pid = proc_get_status($worker)['pid'];
				if ($title === 'XC_VM[7]') {
					$monitor = $worker;
					file_put_contents($dir . '7_.monitor', $pid);
					$this->assertFalse(StreamProcess::superviseStream(7, false, true), 'no PID file during a PHP restart');
					continue;
				}
				file_put_contents($dir . '7_.pid', $pid);
				if (!str_starts_with($title, 'ffmpeg')) {
					$this->assertFalse(StreamProcess::superviseStream(7, false, true));
					$this->assertTrue(proc_get_status($worker)['running']);
				}
			}

			$setup = [
				['/monitors/state', 200, '{"accepting":true,"daemon_pid":42,"streams":{}}'],
				['/ingest/7', 200, json_encode(['socket' => FANOUT_CTL_SOCK])],
			];
			$GLOBALS['replies'] = [...$setup, ['/monitor/7', 400, 'monitor executable "secret" is not allowed']];
			$this->assertFalse(StreamProcess::superviseStream(7, false, true));
			$this->assertSame([], $GLOBALS['replies']);
			$this->assertSame([], $writes);
			$this->assertTrue(proc_get_status($monitor)['running']);
			$this->assertFileExists($dir . '7_.monitor');
			$log = file_get_contents($dir . '7.errors');
			$this->assertStringContainsString('HTTP 400', $log);
			$this->assertStringNotContainsString('secret', $log);

			// A lost PUT reply is ambiguous. Check ownership without sending DELETE.
			$GLOBALS['replies'] = [...$setup, ['/monitor/7', 0, false], ['/monitor/7', 404, '']];
			$this->assertFalse(StreamProcess::superviseStream(7, false, true));
			$this->assertSame([], $GLOBALS['replies']);
			$this->assertSame([], $writes);
			$this->assertTrue(proc_get_status($monitor)['running']);

			$GLOBALS['replies'] = [...$setup, ['/monitor/7', 204, '']];
			$this->assertTrue(StreamProcess::superviseStream(7, false, true));
			$this->assertSame([], $GLOBALS['replies']);
			$this->assertSame([['monitor_pid' => 42]], $writes);
			$this->assertFileDoesNotExist($dir . '7_.monitor');
			$this->assertTrue(proc_get_status($worker)['running']);
			$this->assertSame($key, file_get_contents($dir . '7_.key'));
			$this->assertSame($iv, file_get_contents($dir . '7_.iv'));

			$GLOBALS['replies'] = [['/monitor/7', 0, false], ['/monitor/7', 200, '{"supervised":true}']];
			$this->assertTrue(FanoutClient::supervise(7, []));
			$this->assertSame([], $GLOBALS['replies']);
		} finally {
			foreach ($workers as $worker) {
				if (proc_get_status($worker)['running']) {
					proc_terminate($worker);
				}
				proc_close($worker);
			}
			foreach (glob($dir . '*') as $path) {
				unlink($path);
			}
			rmdir($dir);
		}
	}
}

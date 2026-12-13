<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Vod\Cron\TmdbCron;
use XcVm\Infrastructure\Database\DatabaseFactory;

final class TmdbCronEpisodeGuardTest extends TestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testMissingSeasonDoesNotCompleteRefreshAndMissingOptionalFieldsDoNotWarn(): void {
		eval('class TMDB { public static array $season = []; public function __construct(...$args) {} public function getTVShow($id) { return new class { public function getJSON() { return json_encode(["id" => 42, "name" => "Example Show", "episode_run_time" => []]); } }; } public function getSeason($id, $season) { return new class { public function getJSON() { return json_encode(TMDb::$season); } }; } }');
		$db = new class extends DatabaseHandler {
			public array $writes = [];
			private ?array $row = null;
			public function __construct() {}
			public function query($sql, ...$args): bool {
				if (str_contains($sql, 'FROM `streams` WHERE')) {
					$this->row = ['stream_source' => '["http://example.test/Example.Show.S01E02.mkv"]'];
				} elseif (str_contains($sql, 'FROM `streams_episodes` WHERE')) {
					$this->row = ['series_id' => 9, 'season_num' => 1, 'episode_num' => 2];
				} elseif (str_contains($sql, 'FROM `streams_series` WHERE')) {
					$this->row = ['id' => 9, 'tmdb_id' => '42', 'tmdb_language' => null];
				} else {
					$this->writes[] = [$sql, $args];
				}
				return true;
			}
			public function num_rows() { return $this->row === null ? 0 : 1; }
			public function get_row() { return $this->row; }
		};
		DatabaseFactory::set($db);
		SettingsManager::set(['parse_type' => '', 'download_images' => 0, 'tmdb_api_key' => 'fixture']);
		$method = new ReflectionMethod(TmdbCron::class, 'processEpisode');
		$method->setAccessible(true);
		$updates = [];

		\TMDB::$season = ['status_code' => 34, 'status_message' => 'not found'];
		$method->invokeArgs(null, [['id' => 5, 'stream_id' => 7], &$updates]);
		$this->assertSame([], $db->writes, 'an unavailable season must leave the refresh pending');
		\TMDB::$season = ['episodes' => [['episode_number' => 2]]];
		$method->invokeArgs(null, [['id' => 5, 'stream_id' => 7], &$updates]);
		$this->assertSame([], $db->writes, 'an episode without an ID must leave the refresh pending');

		\TMDB::$season = ['episodes' => [['episode_number' => 2, 'id' => 20, 'still_path' => null, 'name' => 'Pilot', 'air_date' => '', 'overview' => '', 'vote_average' => 0]]];
		$method->invokeArgs(null, [['id' => 5, 'stream_id' => 7], &$updates]);
		$this->assertCount(3, $db->writes);
		$properties = json_decode($db->writes[1][1][1], true);
		$this->assertSame(0, $properties['duration_secs']);
		$this->assertArrayNotHasKey('movie_image', $properties);
	}
}

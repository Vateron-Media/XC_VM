<?php

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Vod\VodImportResultEvent;
use XcVm\Domain\Vod\Import\VodItemImporter;
use PHPUnit\Framework\TestCase;

/**
 * VodItemImporter::run() end to end for the Series → Import (M3U) path: the
 * thread data SeriesService::import() hands to `vod_import_item`, a fake TMDb
 * client, and an existing series row (a brand-new series would fetch its
 * trailer over HTTP).
 */
final class VodItemImporterRunTest extends TestCase {

    private const STREAM_COLUMNS = array(
        'type' => 'int', 'category_id' => 'mediumtext', 'stream_source' => 'mediumtext', 'target_container' => 'varchar', 'read_native' => 'tinyint',
        'movie_symlink' => 'tinyint', 'remove_subtitles' => 'tinyint', 'transcode_profile_id' => 'int',
		'import_source_hash' => 'varchar', 'enable_transcode' => 'tinyint', 'direct_source' => 'tinyint', 'direct_proxy' => 'tinyint', 'order' => 'int', 'stream_display_name' => 'mediumtext',
        'movie_properties' => 'mediumtext', 'movie_subtitles' => 'mediumtext', 'series_no' => 'int', 'added' => 'int',
        'tmdb_language' => 'varchar', 'notes' => 'mediumtext',
    );

    private TestDb $db;
    private array $settingsBefore;
    private $globalDbBefore;
    /** @var VodImportResultEvent[] */
    private array $results = array();

    protected function setUp(): void {
        if (!defined('SERVER_ID')) {
            define('SERVER_ID', 1);
        }
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();

        $this->db = new TestDb();
        $rColumns = array();
        foreach (self::STREAM_COLUMNS as $rName => $rType) {
            $rColumns[] = '`' . $rName . '` ' . ($rType === 'varchar' ? 'varchar(255)' : $rType) . ' NULL';
        }
		$this->db->exec('CREATE TABLE streams (id INTEGER PRIMARY KEY AUTO_INCREMENT, ' . implode(', ', $rColumns) . ', UNIQUE KEY vod_import_source(type, import_source_hash));');
        $this->db->exec('CREATE TABLE streams_servers (stream_id INTEGER, server_id INTEGER, parent_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_episodes (season_num INTEGER, series_id INTEGER, stream_id INTEGER, episode_num INTEGER);');
        $this->db->exec('CREATE TABLE streams_series (id INTEGER PRIMARY KEY AUTO_INCREMENT, tmdb_id INTEGER, title TEXT, seasons TEXT, year INTEGER);');
        $this->db->exec("INSERT INTO streams_series (id, tmdb_id, title, seasons) VALUES (5, 1399, 'Les Psys', '[]');");


        $this->db->exec(\XcVm\Tests\Support\InstallSchema::table('vod_import_logs'));
        \XcVm\Domain\Vod\Import\VodImportLog::setDb($this->db);
        VodItemImporter::setDb($this->db);
        $this->globalDbBefore = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = $this->db;
        $this->settingsBefore = SettingsManager::getAll();
        SettingsManager::set(array('tmdb_api_key' => '', 'tmdb_language' => '', 'parse_type' => 'guessit', 'fallback_parser' => 0, 'percentage_match' => 80, 'download_images' => 0));
        EventDispatcher::listen(VodImportResultEvent::class, function (VodImportResultEvent $rEvent): void {
            $this->results[] = $rEvent;
        });
    }

    protected function tearDown(): void {
		\XcVm\Domain\Vod\Http\VodProviderHttp::useHttpTransport(null);
		\XcVm\Core\Cluster\NodeRpc::useTransport(null);
        EventDispatcher::unlisten(VodImportResultEvent::class);
        SettingsManager::set($this->settingsBefore);
        $GLOBALS['db'] = $this->globalDbBefore;
        @unlink(WATCH_TMP_PATH . 'lock_1399');
        @unlink(WATCH_TMP_PATH . 'series_1399');
        array_map('unlink', glob(WATCH_TMP_PATH . 'season_1399_*.cache') ?: array());
        \XcVm\Core\Process\ProcessRunner::useCapturer(null);
    }

    /** The payload SeriesService::import() builds for one M3U entry. */
    private function threadData(): array {
        return array(
            'import' => true, 'type' => 'series', 'title' => 'Les Psys (2026) - S01E02 - Épisode 2',
            'file' => 'http://provider.example/series/u/p/377778.mkv', 'subtitles' => array(), 'servers' => array(SERVER_ID),
            'fb_category_id' => array(7), 'fb_bouquets' => array(), 'disable_tmdb' => false, 'ignore_no_match' => false,
            'bouquets' => array(), 'category_id' => array(), 'language' => '', 'watch_categories' => array(),
            'read_native' => 0, 'movie_symlink' => 0, 'remove_subtitles' => 0, 'direct_source' => 0, 'direct_proxy' => 0,
            'auto_encode' => false, 'auto_upgrade' => false, 'fallback_title' => false, 'ffprobe_input' => false,
            'transcode_profile_id' => null, 'target_container' => 'mkv', 'max_genres' => 0, 'duplicate_tmdb' => true,
        );
    }

    private function tmdb(array $rSearchResults): FakeTmdbClient {
        return new FakeTmdbClient(array(
            'searchTVShow' => fn() => $rSearchResults,
            'getTVShow' => fn() => new TVShow(array(
                'id' => 1399, 'name' => 'Les Psys', 'seasons' => array(array('poster_path' => '/s1.jpg')),
                'genres' => array(), 'credits' => array('cast' => array(), 'crew' => array()), 'episode_run_time' => array(45),
            )),
            'getSeason' => fn() => new Season(array('episodes' => array(
                array('episode_number' => 2, 'name' => 'Épisode 2', 'id' => 222, 'air_date' => '2026-01-08', 'overview' => '', 'vote_average' => 7.1, 'still_path' => null),
            ))),
        ));
    }

    public function testFailedExplicitImdbIdStopsFolderAndLocalSeriesFallbacks(): void {
        $this->expectOutputRegex('/Scanning:/');
        SettingsManager::set(['vod_imdb_enabled' => 1, 'vod_metadata_source' => 'tmdb', 'vod_title_overrides' => 'Wrong = tt9999999', 'tmdb_api_key' => 'fixture'] + SettingsManager::getAll());
        \XcVm\Core\Process\ProcessRunner::useCapturer(static fn() => [0, '{}']);
        \XcVm\Domain\Vod\Http\VodProviderHttp::useHttpTransport(static fn() => ['status' => 200, 'body' => '{"tv_results":[]}']);
        $tmdb = new FakeTmdbClient(['searchTVShow' => static function () { throw new RuntimeException('An explicit ID must not fall back to another title'); }]);
        $data = ['title' => 'Wrong.S01E02', 'file' => 's:2:/media/Les Psys/Wrong.S01E02.mkv', 'fallback_title' => true, 'fallback_parser' => true] + $this->threadData();
        VodItemImporter::run($data, 60, $tmdb);
        $this->assertSame(VodImportResultEvent::STATUS_NO_MATCH, $this->results[0]->status);
        $this->assertSame(0, (int) $this->db->pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn());
    }

    public function testSubtitleDownloadsUseTheImportedShowAndKeepExplicitSelections(): void {
        $this->expectOutputRegex('/Success!/');
        $dir = sys_get_temp_dir() . '/vod-identity-' . bin2hex(random_bytes(5));
        mkdir($dir);
        $file = $dir . '/Wrong.S01E02.[tt9999999].mkv';
        $ru = $dir . '/Wrong.S01E02.[tt9999999].ru.srt';
        file_put_contents($file, 'fixture');
        file_put_contents($ru, 'existing subtitle');
        $text = "1\n00:00:01,000 --> 00:00:03,000\nFixture\n";
        $calls = [];
        SettingsManager::set(['vod_imdb_enabled' => 1, 'vod_title_overrides' => 'Wrong = tt1234567', 'tmdb_api_key' => 'fixture', 'vod_subtitle_providers' => '["subdl"]', 'vod_subtitle_languages' => '["en"]', 'vod_subdl_api_key' => 'fixture'] + SettingsManager::getAll());
        \XcVm\Core\Process\ProcessRunner::useCapturer(static fn() => [0, '{}']);
        \XcVm\Domain\Vod\Http\VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls, $text): array {
            $calls[] = $url;
            $body = match (true) {
                str_contains($url, '/find/tt1234567') => '{"tv_results":[{"id":1399,"name":"Les Psys"}]}',
                str_contains($url, '/tv/1399/external_ids') => '{"imdb_id":"tt1234567"}',
                str_contains($url, 'api.subdl.com') => '{"status":true,"subtitles":[{"url":"/fixture.srt"}]}',
                str_contains($url, 'dl.subdl.com') => $text,
                default => throw new RuntimeException('Unexpected metadata lookup: ' . $url),
            };
            return ['status' => 200, 'body' => $body];
        });
        $selected = ['files' => [$ru, '/custom/chosen.ass'], 'names' => ['Chosen Russian', 'Custom'], 'charset' => ['WINDOWS-1251', 'UTF-8'], 'location' => SERVER_ID];
        try {
            VodItemImporter::run(['title' => 'Wrong.S01E02', 'file' => $file, 'subtitles' => $selected, 'download_subtitles' => 1] + $this->threadData(), 60, $this->tmdb([]));
            $saved = json_decode($this->db->pdo->query('SELECT movie_subtitles FROM streams')->fetchColumn(), true);
            foreach (['files', 'names', 'charset'] as $key) $this->assertSame($selected[$key], array_slice($saved[$key], 0, 2));
            $this->assertCount(3, $saved['files']);
            $this->assertStringEndsWith('.en.srt', $saved['files'][2]);
            $provider = array_values(array_filter($calls, static fn($url) => str_contains($url, 'api.subdl.com')))[0];
            $this->assertStringContainsString('imdb_id=tt1234567', $provider);
            $this->assertStringContainsString('season_number=1', $provider);
            $this->assertStringContainsString('episode_number=2', $provider);
        } finally { foreach (glob($dir . '/*') as $path) unlink($path); rmdir($dir); }
    }

    public function testSubtitleFailureDoesNotLoseMovieOrLog(): void {
        $this->expectOutputRegex('/Success!/');
        $file = tempnam(sys_get_temp_dir(), 'vod-failure-');
        $settings = ['vod_subtitles_enabled' => 1, 'vod_subtitle_providers' => '["subdl"]', 'vod_subdl_api_key' => 'fixture'];
        SettingsManager::set($settings + SettingsManager::getAll());
        $called = false;
        \XcVm\Domain\Vod\Http\VodProviderHttp::useHttpTransport(static function () use (&$called) {
            $called = true;
            throw new \ValueError('bad provider payload');
        });
        try {
            $data = ['file' => 's:' . SERVER_ID . ':' . $file, 'title' => 'Movie', 'type' => 'movie',
                'disable_tmdb' => true, 'ignore_no_match' => true] + $this->threadData();
            VodItemImporter::run($data, 60, $this->tmdb([]));
            $this->assertTrue($called);
            $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
            $this->assertSame(1, (int) $this->db->pdo->query('SELECT COUNT(*) FROM streams s JOIN vod_import_logs l ON l.stream_id = s.id')->fetchColumn());
        } finally { unlink($file); }
    }

    public function testExpiredSubtitleBudgetStillPersistsTheImport(): void {
        $file = tempnam(sys_get_temp_dir(), 'vod-budget-');
        \XcVm\Domain\Vod\Http\VodProviderHttp::useHttpTransport(static function () { throw new RuntimeException('No request after the deadline'); });
        SettingsManager::set(['vod_subtitles_enabled' => 1, 'vod_subtitle_providers' => '["podnapisi"]'] + SettingsManager::getAll());
        ob_start();
        try {
            $data = ['file' => $file, 'subtitle_deadline' => microtime(true) - 1] + $this->threadData();
            try {
                VodItemImporter::persistImport($data, 2, $file, null, ['id' => 5], 1, 2, ['type' => 5, 'stream_source' => json_encode([$file]), 'stream_display_name' => 'Fixture'], [], []);
            } catch (\XcVm\Domain\Vod\Import\VodItemImportHalt) {}
            $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
            $this->assertSame(1, (int) $this->db->pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn());
        } finally { ob_end_clean(); unlink($file); }
    }

    public function testImportsAnM3uEpisodeIntoTheExistingSeries(): void {
        $this->expectOutputRegex('/Success!/');

        VodItemImporter::run($this->threadData(), 60, $this->tmdb(array(new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'first_air_date' => '2026-01-01')))));

        $this->assertCount(1, $this->results);
        $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
        $this->assertSame(2, $this->results[0]->type);
        $rStreamID = $this->results[0]->streamId;

        $this->db->query('SELECT `stream_display_name`, `series_no`, `stream_source` FROM `streams` WHERE `id` = ?;', $rStreamID);
        $rRow = $this->db->get_row();
        $this->assertSame('Les Psys - S01E02 - Épisode 2', $rRow['stream_display_name']);
        $this->assertSame(5, (int) $rRow['series_no']);
        $this->assertSame(array('http://provider.example/series/u/p/377778.mkv'), json_decode($rRow['stream_source'], true));

        $this->db->query('SELECT `season_num`, `series_id`, `episode_num` FROM `streams_episodes` WHERE `stream_id` = ?;', $rStreamID);
        $this->assertSame(array(1, 5, 2), array_map('intval', array_values($this->db->get_row())));
        $this->db->query('SELECT `server_id` FROM `streams_servers` WHERE `stream_id` = ?;', $rStreamID);
        $this->assertSame((string) SERVER_ID, (string) $this->db->get_col());
    }

	public function testDownloadedEpisodeKeepsVodSettingsAndUsesDestinationSource(): void {
		$this->expectOutputRegex('/Success!/');
		\XcVm\Core\Cluster\NodeRpc::useTransport(static function ($kind, $servers, $request): string {
			return json_encode($request['function'] === 'start' ? ['result' => true, 'id' => str_repeat('a', 64)] : ['result' => true, 'state' => 'complete', 'path' => '/media/series/episode.mkv']);
		});
		$data = ['download' => ['server_id' => 7, 'directory' => '/media/series'], 'servers' => [7], 'read_native' => 1, 'movie_symlink' => 1, 'remove_subtitles' => 1, 'transcode_profile_id' => 9] + $this->threadData();
		VodItemImporter::run($data, 60, $this->tmdb([new TVShow(['id' => 1399, 'name' => 'Les Psys', 'first_air_date' => '2026-01-01'])]));
		$this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
		$this->db->query('SELECT * FROM streams WHERE id = ?', $this->results[0]->streamId);
		$row = $this->db->get_row();
		$this->assertSame(['s:7:/media/series/episode.mkv'], json_decode($row['stream_source'], true));
		foreach (['read_native', 'movie_symlink', 'remove_subtitles', 'enable_transcode'] as $setting) {
			$this->assertSame(1, (int) $row[$setting], $setting);
		}
		$this->assertSame(9, (int) $row['transcode_profile_id']);
		$this->assertSame('mkv', $row['target_container']);
		$this->db->query('SELECT server_id FROM streams_servers WHERE stream_id = ?', $row['id']);
		$this->assertSame(7, (int) $this->db->get_col());
	}

	public function testFailedDownloadDoesNotCreateCatalogEntry(): void {
		\XcVm\Core\Cluster\NodeRpc::useTransport(static fn(): string => json_encode(['result' => false, 'error' => 'vod_download_failed']));
		VodItemImporter::run(['download' => ['server_id' => 7, 'directory' => '/media/series']] + $this->threadData());
		$this->assertSame(VodImportResultEvent::STATUS_BROKEN_FILE, $this->results[0]->status);
		$this->db->query('SELECT COUNT(*) FROM streams');
		$this->assertSame(0, (int) $this->db->get_col());
	}


	public function testAtomicSourceIdentitySurvivesTitleAndDestinationChanges(): void {
		$payload = ['source_hash' => hash('sha256', 'https://provider.test/original.mkv')] + $this->threadData();
		ob_start();
		try {
			foreach (['s:7:/first/original.mkv', 's:8:/different/renamed.mkv'] as $source) {
				try {
					VodItemImporter::persistImport($payload, 2, $source, null, ['id' => 5], 1, 2, ['type' => 5, 'stream_source' => json_encode([$source]), 'stream_display_name' => $source, 'movie_properties' => '{}'], [], []);
				} catch (\XcVm\Domain\Vod\Import\VodItemImportHalt) {}
			}
		} finally { ob_end_clean(); }
		$this->assertSame([VodImportResultEvent::STATUS_IMPORTED, VodImportResultEvent::STATUS_DUPLICATE], array_map(static fn($event) => $event->status, $this->results));
		$this->db->query('SELECT COUNT(*) FROM streams'); $this->assertSame(1, (int) $this->db->get_col());
		$this->db->query('SELECT COUNT(*) FROM streams_episodes'); $this->assertSame(1, (int) $this->db->get_col());
		$this->assertSame($this->results[0]->streamId, $this->results[1]->streamId);
	}

    /**
     * A watch folder's file on another server is imported like an M3U entry,
     * named by its title (the file's name). With the folder's "fallback title"
     * the folder's name is tried next, as for a file scanned where it lies:
     * the title used to stand in for that try too, which then never matched.
     */
    public function testAnImportFallsBackToItsFoldersName(): void {
        $rData = array('title' => 'lpsy.S01E02', 'file' => 's:2:/mnt/series/Les Psys/lpsy.S01E02.mkv', 'servers' => array(2), 'fallback_title' => true) + $this->threadData();
        $rAsked = array();
        $rTmdb = new FakeTmdbClient(array(
            'searchTVShow' => function ($rTitle) use (&$rAsked) {
                $rAsked[] = $rTitle;
                return $rTitle === 'Les Psys' ? array(new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'first_air_date' => '2026-01-01'))) : array();
            },
            'getTVShow' => fn() => new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'seasons' => array(array('poster_path' => '/s1.jpg')), 'genres' => array(), 'credits' => array('cast' => array(), 'crew' => array()), 'episode_run_time' => array(45))),
            'getSeason' => fn() => new Season(array('episodes' => array(array('episode_number' => 2, 'name' => 'Épisode 2', 'id' => 222, 'air_date' => '2026-01-08', 'overview' => '', 'vote_average' => 7.1, 'still_path' => null)))),
        ));
        $this->expectOutputRegex('/Success!/');

        VodItemImporter::run($rData, 60, $rTmdb);

        $this->assertSame(array('lpsy', 'Les Psys'), $rAsked, 'the title first, then the folder');
        $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
        $this->db->query('SELECT `server_id` FROM `streams_servers` WHERE `stream_id` = ?;', $this->results[0]->streamId);
        $this->assertSame('2', (string) $this->db->get_col());
    }

    /**
     * On a fallback match the episode and whether it is a range are both read
     * from the name the episode came from, the title: the folder's name, parsed
     * last, used to decide the range, so a double episode lost its second half
     * and a single one could take a range from its folder's name.
     *
     * @dataProvider fallbackEpisodes
     */
    public function testAFallbackMatchKeepsTheTitlesEpisodes(array $rParsed, string $rName): void {
        \XcVm\Core\Process\ProcessRunner::useCapturer(static fn(array $rArgv): array => array(0, json_encode($rParsed[basename((string) end($rArgv), '.mkv')] ?? array())));
        $rData = array('title' => 'lpsy 1x02', 'file' => 's:2:/mnt/series/Les Psys/lpsy 1x02.mkv', 'servers' => array(2), 'fallback_title' => true) + $this->threadData();
        $rTmdb = new FakeTmdbClient(array(
            'searchTVShow' => fn($rTitle) => $rTitle === 'Les Psys' ? array(new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'first_air_date' => '2026-01-01'))) : array(),
            'getTVShow' => fn() => new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'seasons' => array(array('poster_path' => '/s1.jpg')), 'genres' => array(), 'credits' => array('cast' => array(), 'crew' => array()), 'episode_run_time' => array(45))),
            'getSeason' => fn() => new Season(array('episodes' => array())),
        ));
        $this->expectOutputRegex('/Success!/');
        try {
            VodItemImporter::run($rData, 60, $rTmdb);
        } finally {
            \XcVm\Core\Process\ProcessRunner::useCapturer(null);
        }

        $this->db->query('SELECT `stream_display_name` FROM `streams` WHERE `id` = ?;', $this->results[0]->streamId);
        $this->assertSame($rName, $this->db->get_col());
    }

    public static function fallbackEpisodes(): array {
        return array(
            'a double episode under a plain folder' => array(array('lpsy 1x02' => array('title' => 'lpsy', 'season' => 1, 'episode' => array(2, 3)), 'Les Psys' => array('title' => 'Les Psys')), 'Les Psys - S01E02-03'),
            'a single episode under a folder named with a range' => array(array('lpsy 1x02' => array('title' => 'lpsy', 'season' => 1, 'episode' => 2), 'Les Psys' => array('title' => 'Les Psys', 'season' => 1, 'episode' => array(1, 10))), 'Les Psys - S01E02'),
        );
    }

    public function testRunPayloadRefusesAnythingButBase64Json(): void {
        $this->expectOutputString("vod_import_item: payload must be base64-encoded JSON object\nvod_import_item: payload must be base64-encoded JSON object\nvod_import_item: unsupported type\n");

        VodItemImporter::runPayload('not base64!');
        VodItemImporter::runPayload(base64_encode('"a string"'));
        VodItemImporter::runPayload(base64_encode(json_encode(array('file' => 'x', 'import' => true, 'type' => 'radio'))));

        $this->assertSame(array(), $this->results);
    }

    public function testQueueBatchWritesOneLinePerItemAndStartsOneProcess(): void {
        $rStarted = array();
        $rItems = array(array('type' => 'series', 'title' => 'A - S01E01'), array('type' => 'series', 'title' => "B's - S01E02"));

        $this->assertTrue(VodItemImporter::queueBatch($rItems, function (string $rFile) use (&$rStarted) {
            $rStarted[] = $rFile;
        }));
        $this->assertFalse(VodItemImporter::queueBatch(array(), function () {
            $this->fail('an empty import starts nothing');
        }));

        $this->assertCount(1, $rStarted);
        $rFile = $rStarted[0];
        $this->assertSame($rFile, \XcVm\Cli\Commands\VodImportBatchCommand::batchFile($rFile), 'the batch command accepts it');
        $rCommands = iterator_to_array(VodItemImporter::batchCommands($rFile, 300), false);
        unlink($rFile);

        $this->assertCount(2, $rCommands);
        $this->assertStringStartsWith('/usr/bin/timeout 300 ', $rCommands[0]);
        preg_match("/vod_import_item '([^']+)'$/", $rCommands[1], $rMatch);
        $this->assertSame($rItems[1], json_decode(base64_decode($rMatch[1]), true));
    }

    public function testTheBatchCommandRefusesFilesItDidNotQueue(): void {
        $rOther = WATCH_TMP_PATH . 'notes.jsonl';
        file_put_contents($rOther, '{}');

        $this->assertNull(\XcVm\Cli\Commands\VodImportBatchCommand::batchFile($rOther));
        $this->assertNull(\XcVm\Cli\Commands\VodImportBatchCommand::batchFile('/etc/passwd'));
        $this->assertNull(\XcVm\Cli\Commands\VodImportBatchCommand::batchFile(WATCH_TMP_PATH . '../watch/import_0123456789abcdef.jsonl'));
        unlink($rOther);
        $this->assertSame(array(), iterator_to_array(VodItemImporter::batchCommands($rOther, 300)), 'a missing file yields nothing');
    }

    public function testImportThreadsFallsBackToFour(): void {
        SettingsManager::set(array('thread_count' => 0));
        $this->assertSame(4, VodItemImporter::importThreads());
        SettingsManager::set(array('thread_count' => '12'));
        $this->assertSame(12, VodItemImporter::importThreads());
    }

    public function testTheCommandRunsOnlyAsXcVm(): void {
        if (posix_getpwuid(posix_geteuid())['name'] === 'xc_vm') {
            $this->markTestSkipped('Running as xc_vm.');
        }
        $this->expectOutputString("Please run as XC_VM!\n");

        $this->assertSame(1, (new \XcVm\Cli\Commands\VodImportItemCommand())->execute(array(base64_encode('{}'))));
    }

    public function testTheBatchCommandRunsOnlyAsXcVm(): void {
        if (posix_getpwuid(posix_geteuid())['name'] === 'xc_vm') {
            $this->markTestSkipped('Running as xc_vm.');
        }
        $this->expectOutputString("Please run as XC_VM!\n");

        $this->assertSame(1, (new \XcVm\Cli\Commands\VodImportBatchCommand())->execute(array('/etc/passwd')));
    }

    /**
     * A name with its season and no episode number ("Les Psys S01 Le Divan"),
     * as guessit reads it, and a TMDb client that counts what it is asked.
     *
     * @param array<int, string> $rTitles Episode number => title of the TMDb season.
     * @param array<string, int> $rAsked  Calls per method.
     */
    private function titledEpisode(array $rTitles, ?array &$rAsked, int $rSeason = 1): array {
        \XcVm\Core\Process\ProcessRunner::useCapturer(static fn(): array => array(0, json_encode(array('title' => 'Les Psys', 'season' => $rSeason, 'episode_title' => 'Le Divan'))));
        $rAsked = array('searchTVShow' => 0, 'getSeason' => 0);
        $rEpisodes = array();
        foreach ($rTitles as $rNumber => $rTitle) {
            $rEpisodes[] = array('episode_number' => $rNumber, 'name' => $rTitle, 'id' => 200 + $rNumber, 'air_date' => '2026-01-08', 'overview' => '', 'vote_average' => 7.1, 'still_path' => null);
        }
        $rTmdb = new FakeTmdbClient(array(
            'searchTVShow' => function () use (&$rAsked) {
                $rAsked['searchTVShow']++;
                return array(new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'first_air_date' => '2026-01-01')));
            },
            'getTVShow' => fn() => new TVShow(array('id' => 1399, 'name' => 'Les Psys', 'seasons' => array(array('poster_path' => '/s1.jpg')), 'genres' => array(), 'credits' => array('cast' => array(), 'crew' => array()), 'episode_run_time' => array(45))),
            'getSeason' => function () use (&$rAsked, $rEpisodes) {
                $rAsked['getSeason']++;
                return new Season(array('episodes' => $rEpisodes));
            },
        ));
        return array(array('title' => 'Les Psys S0' . $rSeason . ' Le Divan') + $this->threadData(), $rTmdb);
    }

    /** Off, as installed: a file with no episode number is No match, and TMDb is not asked. */
    public function testAnEpisodeWithNoNumberIsNoMatchWhileTheTitleMatchIsOff(): void {
        list($rData, $rTmdb) = $this->titledEpisode(array(1 => 'Pilote', 2 => 'Le Divan'), $rAsked);
        $this->expectOutputString("Scanning: Les Psys S01 Le Divan\n");

        VodItemImporter::run($rData, 60, $rTmdb);

        $this->assertCount(1, $this->results);
        $this->assertSame(VodImportResultEvent::STATUS_NO_MATCH, $this->results[0]->status);
        $this->assertSame(array('searchTVShow' => 0, 'getSeason' => 0), $rAsked);
        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams`;');
        $this->assertSame(0, (int) $this->db->get_col());
    }

    /** On: the episode is the one of that title, said so in its notes, and the season is fetched once. */
    public function testAnEpisodeWithNoNumberIsFoundByItsTitle(): void {
        SettingsManager::set(array('tmdb_episode_by_title' => 1) + SettingsManager::getAll());
        list($rData, $rTmdb) = $this->titledEpisode(array(1 => 'Pilote', 2 => 'Le Divan', 3 => 'Le Transfert'), $rAsked);
        $this->expectOutputRegex('~Matched by title: http://provider\.example/series/u/p/377778\.mkv => S01E02 "Le Divan" \(100%\)\n.*Success!~s');

        VodItemImporter::run($rData, 60, $rTmdb);

        $this->assertCount(1, $this->results);
        $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
        $this->db->query('SELECT `stream_display_name`, `series_no`, `notes` FROM `streams` WHERE `id` = ?;', $this->results[0]->streamId);
        $rRow = $this->db->get_row();
        $this->assertSame(array('Les Psys - S01E02 - Le Divan', 5, 'Episode number matched by TMDb title: "Le Divan" (100%)'), array($rRow['stream_display_name'], (int) $rRow['series_no'], $rRow['notes']));
        $this->db->query('SELECT `season_num`, `series_id`, `episode_num` FROM `streams_episodes` WHERE `stream_id` = ?;', $this->results[0]->streamId);
        $this->assertSame(array(1, 5, 2), array_map('intval', array_values($this->db->get_row())));
        $this->assertSame(array('searchTVShow' => 1, 'getSeason' => 1), $rAsked, "the episode's title and still come from the season the match fetched");
    }

    /** A number found by title never replaces the file of an episode already imported, auto-upgrade or not. */
    public function testAnEpisodeFoundByItsTitleNeverUpgradesTheOneAlreadyImported(): void {
        SettingsManager::set(array('tmdb_episode_by_title' => 1) + SettingsManager::getAll());
        list($rData, $rTmdb) = $this->titledEpisode(array(1 => 'Pilote', 2 => 'Le Divan'), $rAsked);
        file_put_contents(WATCH_TMP_PATH . 'series_1399.cache', json_encode(array('1_2' => array('id' => 77, 'source' => 's:1:/vod/old.mkv'))));
        $this->expectOutputRegex('/Upgrade disabled/');

        try {
            VodItemImporter::run(array('auto_upgrade' => true, 'duplicate_tmdb' => false) + $rData, 60, $rTmdb);
        } finally {
            @unlink(WATCH_TMP_PATH . 'series_1399.cache');
        }

        $this->assertSame(array(), $this->results);
        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams`;');
        $this->assertSame(0, (int) $this->db->get_col());
    }

    /**
     * On, and still No match: a title too close to another one, and the
     * specials (season 0), which are never matched nor looked up.
     *
     * @dataProvider refusedTitles
     */
    public function testATitleMatchThatIsNotClearStaysNoMatch(array $rTitles, int $rSeason, array $rExpectedCalls): void {
        SettingsManager::set(array('tmdb_episode_by_title' => 1) + SettingsManager::getAll());
        list($rData, $rTmdb) = $this->titledEpisode($rTitles, $rAsked, $rSeason);
        $this->expectOutputRegex('/^Scanning: /');

        VodItemImporter::run($rData, 60, $rTmdb);

        $this->assertCount(1, $this->results);
        $this->assertSame(VodImportResultEvent::STATUS_NO_MATCH, $this->results[0]->status);
        $this->assertSame($rExpectedCalls, $rAsked);
        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams`;');
        $this->assertSame(0, (int) $this->db->get_col());
    }

    public static function refusedTitles(): array {
        return array(
            'two parts of one title' => array(array(1 => 'Le Divan (1)', 2 => 'Le Divan (2)'), 1, array('searchTVShow' => 1, 'getSeason' => 1)),
            'no title near it' => array(array(1 => 'Pilote', 2 => 'Le Transfert'), 1, array('searchTVShow' => 1, 'getSeason' => 1)),
            'a special' => array(array(1 => 'Le Divan'), 0, array('searchTVShow' => 0, 'getSeason' => 0)),
        );
    }

    public function testReportsNoMatchAndInsertsNothingWhenTmdbFindsNothing(): void {
        $this->expectOutputRegex('/No match!/');

        VodItemImporter::run($this->threadData(), 60, $this->tmdb(array()));

        $this->assertCount(1, $this->results);
        $this->assertSame(VodImportResultEvent::STATUS_NO_MATCH, $this->results[0]->status);
        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams`;');
        $this->assertSame(0, (int) $this->db->get_col());
    }

    /** A provider's entry: tag, title in Turkish without its letters, year, the same title in Arabic. */
    private function providerEpisode(string $rName): array {
        return array('title' => '|TR| ' . $rName . ' - S01E02 - |TR| ' . $rName . ' - S01E02 - Épisode 2', 'duplicate_tmdb' => false) + $this->threadData();
    }

    public function testATwoLanguageProviderNameMatchesTheShowByItsLatinHalf(): void {
        $rAsked = array();
        $rTmdb = new FakeTmdbClient(array(
            'searchTVShow' => function ($rTitle, $rYear) use (&$rAsked) {
                $rAsked[] = $rTitle;
                return $rTitle === 'Alti Ustu Istanbul' ? array(new TVShow(array('id' => 1399, 'name' => 'Altı Üstü İstanbul', 'first_air_date' => '2026-01-01'))) : array();
            },
            'getTVShow' => fn() => new TVShow(array('id' => 1399, 'name' => 'Altı Üstü İstanbul', 'seasons' => array(array('poster_path' => '/s1.jpg')), 'genres' => array(), 'credits' => array('cast' => array(), 'crew' => array()), 'episode_run_time' => array(45))),
            'getSeason' => fn() => new Season(array('episodes' => array())),
        ));
        $this->expectOutputRegex('/Success!/');

        VodItemImporter::run($this->providerEpisode('Alti Ustu Istanbul (2026) اسطنبول راسا على عقب'), 60, $rTmdb);

        $this->assertSame(array('Alti Ustu Istanbul اسطنبول راسا على عقب', 'Alti Ustu Istanbul اسطنبول راسا على عقب', 'Alti Ustu Istanbul'), $rAsked);
        $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
        $this->db->query('SELECT `series_no`, `stream_display_name` FROM `streams` WHERE `id` = ?;', $this->results[0]->streamId);
        $this->assertSame(array('series_no' => '5', 'stream_display_name' => 'Altı Üstü İstanbul - S01E02'), array_map('strval', $this->db->get_row()));
    }

    public function testAnEpisodeTmdbDoesNotKnowGoesIntoTheSeriesMadeInThePanel(): void {
        $this->db->exec("INSERT INTO streams_series (id, title, year, seasons) VALUES (6, 'Başkalarının Hayatı', 2026, '[]');");
        $this->expectOutputRegex('/Series in the panel: Başkalarının Hayatı.*Success!/s');

        VodItemImporter::run($this->providerEpisode('Baskalarinin Hayati (2026) حياة الاخرين'), 60, $this->tmdb(array()));

        $this->assertSame(VodImportResultEvent::STATUS_IMPORTED, $this->results[0]->status);
        $rStreamID = $this->results[0]->streamId;
        $this->db->query('SELECT `series_no`, `stream_display_name` FROM `streams` WHERE `id` = ?;', $rStreamID);
        $this->assertSame(array('series_no' => '6', 'stream_display_name' => 'Başkalarının Hayatı - S01E02'), array_map('strval', $this->db->get_row()));
        $this->db->query('SELECT `season_num`, `series_id`, `episode_num` FROM `streams_episodes` WHERE `stream_id` = ?;', $rStreamID);
        $this->assertSame(array(1, 6, 2), array_map('intval', array_values($this->db->get_row())));
    }

    public function testAnEpisodeTheHandMadeSeriesHasIsADuplicate(): void {
        $this->db->exec("INSERT INTO streams_series (id, title, year, seasons) VALUES (6, 'Başkalarının Hayatı', 2026, '[]');");
        $this->db->exec('INSERT INTO streams_episodes (season_num, series_id, stream_id, episode_num) VALUES (1, 6, 77, 2);');
        $this->expectOutputRegex('/Episode already in the series/');

        VodItemImporter::run($this->providerEpisode('Baskalarinin Hayati (2026) حياة الاخرين'), 60, $this->tmdb(array()));

        $this->assertSame(VodImportResultEvent::STATUS_DUPLICATE, $this->results[0]->status);
        $this->assertSame(77, $this->results[0]->streamId);
        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams`;');
        $this->assertSame(0, (int) $this->db->get_col());
    }
}

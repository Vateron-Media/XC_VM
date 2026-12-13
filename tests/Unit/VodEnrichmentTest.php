<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Vod\Http\VodHttp;
use XcVm\Domain\Vod\Http\VodProviderHttp;
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Domain\Vod\Import\VodItemImporter;
use XcVm\Domain\Vod\Metadata\MetadataResolver;
use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;
use XcVm\Domain\Vod\Subtitles\SubtitleFile;
use XcVm\Domain\Vod\Subtitles\SubtitleProviders;
use XcVm\Tests\Support\InstallSchema;

final class VodEnrichmentTest extends TestCase {
    protected function tearDown(): void {
        VodProviderHttp::useHttpTransport(null);
        SubtitleProviders::useCommandRunner(null);
        VodHttp::useTransport(null);
        VodHttp::useResolver(null);
    }

    public function testSubtitlePayloadValidationAndDecompression(): void {
        $rFile = tempnam(sys_get_temp_dir(), 'watch-sub-');
        try {
            $rText = "1\n00:00:01,000 --> 00:00:03,000\nHello\n";
            $this->assertFalse(SubtitleFile::save('<html>error</html>', $rFile));
            $this->assertTrue(SubtitleFile::save(gzencode($rText), $rFile));
            $this->assertSame($rText, file_get_contents($rFile));
            $this->assertFalse(SubtitleFile::save(str_repeat('x', 8388609), $rFile));
            $this->assertSame($rText, file_get_contents($rFile));
        } finally { unlink($rFile); }
    }

    public function testUtf16SubtitlesAreDecodedBeforeCheckingTimestamps(): void {
        $path = tempnam(sys_get_temp_dir(), 'vod-utf16-');
        $text = "1\n00:00:01,000 --> 00:00:03,000\nПривет!\n";
        try {
            foreach (['UTF-16LE' => "\xff\xfe", 'UTF-16BE' => "\xfe\xff"] as $encoding => $bom) {
                $this->assertTrue(SubtitleFile::save($bom . mb_convert_encoding($text, $encoding, 'UTF-8'), $path));
                $this->assertSame($text, file_get_contents($path));
            }
        } finally { unlink($path); }
    }

    public function testAmbiguousOrWrongEpisodesAreNotSaved(): void {
        $path = tempnam(sys_get_temp_dir(), 'vod-zip-');
        $text = "1\n00:00:01,000 --> 00:00:03,000\nFirst\n";
        $info = ['season' => 1, 'episode' => 2];
        try {
            foreach ([['Show.S01E01.srt'], ['Show.E01.ru.srt'], ['Show.2x02.ru.srt'], ['a.srt', 'b.srt'], ['Show.S01E02.en.srt', 'Show.S01E03.ru.srt']] as $entries) {
                $zip = new ZipArchive();
                $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
                foreach ($entries as $name) {
                    $zip->addFromString($name, $text);
                }
                $zip->close();
                $this->assertFalse(SubtitleFile::save(file_get_contents($path), $path . '.srt', 'ru', $info));
                $this->assertFileDoesNotExist($path . '.srt');
            }
        } finally { unlink($path); @unlink($path . '.srt'); }
    }

    public function testSubdlDownloadUsesMockedNetworkAndPreservesExistingSubtitle(): void {
        $rDir = sys_get_temp_dir() . '/watch-download-' . bin2hex(random_bytes(5));
        mkdir($rDir);
        $rVideo = $rDir . '/Movie.2024.mkv';
        file_put_contents($rVideo, 'fixture');
        $rText = "1\n00:00:01,000 --> 00:00:03,000\nHello\n";
        $rCalls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$rCalls, $rText) {
            $rCalls[] = $url;
            if (str_contains($url, 'api.subdl.com')) return ['status' => 200, 'body' => json_encode(['status' => true, 'subtitles' => [['url' => '/fixture.srt']]]), 'headers' => []];
            return ['status' => 200, 'body' => $rText, 'headers' => []];
        });
        try {
            $rSaved = SubtitleDownloader::downloadForFile($rVideo, 'movie', ['en'], ['subdl'], [], ['subdl_api_key' => 'test']);
            $this->assertSame(['en' => $rDir . '/Movie.2024.en.srt'], $rSaved);
            $this->assertSame($rText, file_get_contents($rSaved['en']));
            $rCount = count($rCalls);
            $this->assertSame([], SubtitleDownloader::downloadForFile($rVideo, 'movie', ['en'], ['subdl'], [], ['subdl_api_key' => 'test']));
            $this->assertCount($rCount, $rCalls);
        } finally {
            foreach (glob($rDir . '/*') as $f) unlink($f);
            rmdir($rDir);
        }
    }

    public function testMigrationIsIdempotentAndNetworkFeaturesDefaultOff(): void {
        $db = new TestDb();
        $db->exec(InstallSchema::table('settings'));
        $db->exec("INSERT INTO settings (id, tmdb_api_key) VALUES (1, 'keep-key');");
        $down = file_get_contents(MAIN_HOME . 'migrations/database/down/112_vod_import_enrichment.sql');
        $db->exec($down);
        $db->exec($down);
        $this->assertSame([], $db->pdo->query("SHOW COLUMNS FROM settings LIKE 'vod_subtitle%'")->fetchAll());
        $sql = file_get_contents(MAIN_HOME . 'migrations/database/up/112_vod_import_enrichment.sql');
        $db->exec($sql);
        $db->exec($sql);
        $row = $db->pdo->query('SELECT * FROM settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(0, $row['vod_imdb_enabled']);
        $this->assertSame(0, $row['vod_subtitles_enabled']);
        $this->assertSame('keep-key', $row['tmdb_api_key']);
        $fresh = InstallSchema::table('settings');
        $this->assertStringContainsString('`vod_imdb_enabled`', $fresh);
        $this->assertStringContainsString('`vod_subtitles_enabled`', $fresh);
    }

    public function testOptionsValidationAndCheckboxRegistration(): void {
        $normalized = VodImportOptions::normalize(['vod_subtitle_languages' => ['pt_br', 'ru', 'ru'], 'vod_subtitle_providers' => ['subdl', 'invalid'], 'vod_metadata_source' => 'imdb']);
        $this->assertSame(['pt-BR', 'ru'], json_decode($normalized['vod_subtitle_languages'], true));
        $this->assertSame(['subdl'], json_decode($normalized['vod_subtitle_providers'], true));
        $this->assertContains('vod_imdb_enabled', \XcVm\Domain\Server\SettingsService::checkboxes());
        $this->assertContains('vod_subtitles_enabled', \XcVm\Domain\Server\SettingsService::checkboxes());
        $this->assertSame('', VodImportOptions::get(['vod_imdb_enabled' => 0, 'vod_omdb_api_key' => 'secret'])['omdb_api_key']);
        $this->expectException(InvalidArgumentException::class);
        VodImportOptions::normalize(['vod_metadata_source' => ['invalid']]);
    }

    public function testImdbSwitchOffPreventsNetworkEvenWhenPayloadRequestsImdb(): void {
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls) {
            $calls[] = $url;
            return ['status' => 500, 'body' => '', 'headers' => []];
        });
        $tmdb = new FakeTmdbClient(['searchMovie' => fn() => []]);
        $payload = ['type' => 'movie', 'metadata_source' => 'imdb', 'alternative_titles' => 0, 'vod_imdb_enabled' => 1];
        $settings = ['vod_imdb_enabled' => 0, 'tmdb_api_key' => 'test', 'percentage_match' => 80, 'vod_title_overrides' => 'Unknown = tt1234567'];
        $this->assertNull(VodItemImporter::findTmdbMatch($tmdb, $payload, $settings, 'Unknown', null, 2024));
        $this->assertSame([], $calls);
        $this->assertNull(MetadataResolver::resolve(['title' => 'Unknown', 'type' => 'movie', 'year' => 2024], 'en', $settings, []));
        $this->assertSame([], $calls);
    }

    public function testImdbOnMatchesMovieAndSeriesByResolvedId(): void {
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls) {
            $calls[] = $url;
            if (str_contains($url, 'suggestion')) return ['status' => 200, 'body' => json_encode(['d' => [['id' => 'tt1234567', 'l' => 'Fixture Title', 'qid' => 'movie', 'y' => 2024], ['id' => 'tt7654321', 'l' => 'Fixture Show', 'qid' => 'tvSeries', 'y' => 2024]]]), 'headers' => []];
            if (str_contains($url, 'tt1234567')) return ['status' => 200, 'body' => '{"movie_results":[{"id":91,"title":"Localized Film"}]}', 'headers' => []];
            return ['status' => 200, 'body' => '{"tv_results":[{"id":92,"name":"Localized Show"}]}', 'headers' => []];
        });
        $tmdb = new FakeTmdbClient(['getMovie' => fn() => new Movie(['id' => 91, 'title' => 'Localized Film']), 'getTVShow' => fn() => new TVShow(['id' => 92, 'name' => 'Localized Show'])]);
        $settings = ['vod_imdb_enabled' => 1, 'tmdb_api_key' => 'test-' . bin2hex(random_bytes(5))];
        foreach (['movie' => ['Fixture Title', 91], 'series' => ['Fixture Show', 92]] as $type => [$title, $id]) {
            $match = VodItemImporter::findTmdbMatch($tmdb, ['type' => $type, 'metadata_source' => 'imdb'], $settings, $title, null, 2024);
            $this->assertSame($id, $match->get('id'));
        }
        $this->assertNotEmpty($calls);
    }

    public function testPlainTitleOverrideWorksWithImdbOffAndNoNetwork(): void {
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();
        VodProviderHttp::useHttpTransport(static function () { throw new RuntimeException('Unexpected network'); });
        $searched = [];
        $tmdb = new FakeTmdbClient(['searchMovie' => static function ($title) use (&$searched) { $searched[] = $title; return [new Movie(['id' => 91, 'title' => 'Correct Title', 'release_date' => '2024-01-01'])]; }]);
        $match = VodItemImporter::findTmdbMatch($tmdb, ['type' => 'movie', 'alternative_titles' => 0], ['vod_imdb_enabled' => 0, 'percentage_match' => 80, 'vod_title_overrides' => 'Wrong = Correct Title'], 'Wrong', null, 2024);
        $this->assertSame(91, $match->get('id'));
        $this->assertContains('Correct Title', $searched);
    }

    public function testProviderFailureFallsBackToTmdb(): void {
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();
        VodProviderHttp::useHttpTransport(static fn() => ['status' => 503, 'body' => '', 'headers' => []]);
        $tmdb = new FakeTmdbClient(['searchMovie' => fn() => [new Movie(['id' => 91, 'title' => 'Offline Fixture', 'release_date' => '2024-01-01'])]]);
        $match = VodItemImporter::findTmdbMatch($tmdb, ['type' => 'movie', 'metadata_source' => 'imdb', 'alternative_titles' => 0], ['vod_imdb_enabled' => 1, 'tmdb_api_key' => 'test', 'percentage_match' => 80], 'Offline Fixture', null, 2024);
        $this->assertSame(91, $match->get('id'));
    }

    public function testRemoteImportsDoNotDownloadOnMainAndLocalSidecarsAreAttached(): void {
        if (!defined('SERVER_ID')) define('SERVER_ID', 1);
        $calls = 0;
        VodProviderHttp::useHttpTransport(static function () use (&$calls) { $calls++; return ['status' => 503]; });
        $this->assertSame([], SubtitleDownloader::forImport(['file' => 's:2:/media/video.mkv', 'type' => 'movie'], ['vod_subtitles_enabled' => 1]));
        $this->assertSame([], SubtitleDownloader::forImport(['file' => 'https://example.test/video.mkv', 'type' => 'movie'], ['vod_subtitles_enabled' => 1]));
        $dir = sys_get_temp_dir() . '/vod-sidecar-' . bin2hex(random_bytes(5)); mkdir($dir);
        file_put_contents($dir . '/Show.S01E02.mkv', 'fixture');
        file_put_contents($dir . '/Show.S01E02.ru.srt', 'subtitle fixture');
        symlink($dir . '/Show.S01E02.mkv', $dir . '/Show.S01E02.fr.srt');
        try {
            $payload = ['file' => $dir . '/Show.S01E02.mkv', 'type' => 'series', 'download_subtitles' => 0];
            $settings = ['vod_subtitles_enabled' => 1];
            $this->assertSame([], SubtitleDownloader::forImport($payload + ['attach_subtitles' => 0], $settings));
            $result = SubtitleDownloader::forImport($payload + ['attach_subtitles' => 1], $settings);
            $this->assertSame(0, $calls);
            $this->assertSame([$dir . '/Show.S01E02.ru.srt'], $result['files']);
        } finally { foreach (glob($dir . '/*') as $f) unlink($f); rmdir($dir); }
    }

    public function testSettingsFragmentEscapesValuesAndRendersSwitchOffByDefault(): void {
        $rSettings = ['vod_title_overrides' => '</textarea><script>alert(1)</script>', 'vod_titlovi_password' => '" onfocus="alert(1)'];
        $language = \XcVm\Core\Localization\Translator::class;
        ob_start();
        try { include MAIN_HOME . 'Public/Views/admin/vod_enrichment_settings.php'; } finally { $html = ob_get_clean(); }
        $this->assertStringContainsString('id="vod_imdb_enabled"', $html);
        $this->assertDoesNotMatchRegularExpression('/id="vod_imdb_enabled"[^>]*checked/', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;/textarea&gt;', $html);
    }
    public function testOmdbSearchIsOptionalAndExplicitIdsDoNotFallBackToAnotherTitle(): void {
        \XcVm\Infrastructure\Tmdb\TmdbApiService::requireLibrary();
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls) {
            $calls[] = $url;
            if (str_contains($url, 'omdbapi')) return ['status' => 200, 'body' => '{"Search":[{"imdbID":"tt1234567","Title":"OMDb Fixture","Type":"movie","Year":"2024"}]}', 'headers' => []];
            if (str_contains($url, '/find/tt1234567')) return ['status' => 200, 'body' => '{"movie_results":[{"id":91,"title":"OMDb Fixture"}]}', 'headers' => []];
            return ['status' => 200, 'body' => '{}', 'headers' => []];
        });
        $tmdb = new FakeTmdbClient(['getMovie' => fn() => new Movie(['id' => 91, 'title' => 'OMDb Fixture']), 'searchMovie' => static function () { throw new RuntimeException('An explicit IMDb ID must not fuzzy-match another film'); }]);
        $settings = ['vod_imdb_enabled' => 1, 'tmdb_api_key' => bin2hex(random_bytes(5)), 'vod_omdb_api_key' => 'omdb-test'];
        $match = VodItemImporter::findTmdbMatch($tmdb, ['type' => 'movie', 'metadata_source' => 'imdb'], $settings, 'OMDb Fixture', null, 2024);
        $this->assertSame(91, $match->get('id'));
        $this->assertTrue((bool) array_filter($calls, static fn($url) => str_contains($url, 'omdbapi')));
        $settings['vod_title_overrides'] = 'OMDb Fixture = tt9999999';
        $this->assertFalse(VodItemImporter::findTmdbMatch($tmdb, ['type' => 'movie'], $settings, 'OMDb Fixture', null, 2024));
    }

    public function testTitleRulesKeepNonLatinNamesDistinctWithoutIntl(): void {
        $code = 'require $argv[1]; echo json_encode([class_exists("Normalizer"), '
            . '\\XcVm\\Domain\\Vod\\Metadata\\MetadataResolver::overrideKey("Москва"), '
            . '\\XcVm\\Domain\\Vod\\Metadata\\MetadataResolver::overrideKey("Južni.Vetar"), '
            . '\\XcVm\\Domain\\Vod\\Metadata\\MetadataResolver::titleOverride("Лондон", ["title_overrides" => "Москва = tt1234567"])]);';
        [$status, $output] = \XcVm\Core\Process\ProcessRunner::capture([PHP_BINARY, '-n', '-d', 'extension=mbstring', '-r', $code, MAIN_HOME . 'vendor/autoload.php']);
        $this->assertSame(0, $status, $output);
        $this->assertSame([false, 'москва', 'juzni vetar', null], json_decode($output, true));
    }

    public function testSubtitleDeadlineStopsProviderFallbacksAndIsResetAfterEachFile(): void {
        $file = tempnam(sys_get_temp_dir(), 'vod-deadline-');
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls): array {
            $calls[] = $url;
            usleep(150000);
            return ['status' => 503, 'body' => ''];
        });
        try {
            $this->assertSame([], SubtitleDownloader::downloadForFile($file, 'movie', ['en', 'ru'], ['podnapisi', 'subsource'], [], [], null, microtime(true) + 0.1));
            $this->assertCount(1, $calls, 'No second provider or language after the shared deadline');
            VodProviderHttp::get('https://fixture.test/after-download');
            $this->assertCount(2, $calls, 'The previous file must not disable later HTTP requests');
        } finally { unlink($file); }
    }

    public function testSubtitleLookupAppliesTitleOverridesWhenNoImportIdentityIsAvailable(): void {
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls): array {
            $calls[] = $url;
            return ['status' => 200, 'body' => '{"movie_results":[{"id":91,"title":"Correct Film","release_date":"2024-01-01"}]}'];
        });
        $info = MetadataResolver::resolveExternalIds(SubtitleDownloader::parseMediaInfo('/media/Wrong.2024.mkv'), 'en', ['vod_imdb_enabled' => 1, 'tmdb_api_key' => 'fixture'], ['title_overrides' => 'Wrong = tt1234567']);
        $this->assertSame(91, $info['tmdb_id']);
        $this->assertSame('tt1234567', $info['imdb_id']);
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('/find/tt1234567', $calls[0]);
    }

    public function testKnownMovieIdDoesNotFallBackToNameSearchWhenExternalIdsFail(): void {
        $calls = [];
        VodProviderHttp::useHttpTransport(static function ($method, $url) use (&$calls): array {
            $calls[] = $url;
            return ['status' => 503, 'body' => ''];
        });
        $info = ['tmdb_id' => 91, 'title' => 'Correct Film', 'imdb_id' => null] + SubtitleDownloader::parseMediaInfo('/media/Wrong.2024.mkv');
        $resolved = MetadataResolver::resolveExternalIds($info, 'en', ['vod_imdb_enabled' => 1, 'tmdb_api_key' => 'fixture'], ['omdb_api_key' => 'fixture']);
        $this->assertSame(91, $resolved['tmdb_id']);
        $this->assertSame('Correct Film', $resolved['title']);
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('/movie/91/external_ids', $calls[0]);
    }

    public function testProviderCredentialsStayOnTheOriginalHost(): void {
        VodHttp::useResolver(static fn() => ['93.184.216.34']);
        $calls = [];
        VodHttp::useTransport(static function ($url, $options) use (&$calls) {
            $calls[] = $url;
            $options[CURLOPT_HEADERFUNCTION](null, "HTTP/1.1 302 Found\r\n");
            $options[CURLOPT_HEADERFUNCTION](null, "Location: https://other.example/file\r\n");
            return true;
        });
        $url = 'https://provider.example/download';
        VodProviderHttp::get($url, ['Api-Key: fixture']);
        VodProviderHttp::request('POST', $url, [], 'fixture');
        $this->assertSame([$url, $url], $calls);
    }

    public function testRealHttpRequestHonoursTheSharedSubtitleDeadline(): void {
        $dir = sys_get_temp_dir() . '/vod-slow-http-' . bin2hex(random_bytes(5));
        mkdir($dir);
        file_put_contents($dir . '/movie.mkv', 'fixture');
        file_put_contents($dir . '/router.php', '<?php usleep(3000000); echo "slow response";');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, $dir . '/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100; $i++) {
                $ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
                if ($ready) { fclose($ready); break; }
                usleep(10000);
            }
            $this->assertNotFalse($ready, 'Local HTTP fixture must start');
            VodHttp::useResolver(static fn() => ['93.184.216.34']);
            $requests = 0;
            VodHttp::useTransport(static function ($url, $options) use ($address, &$requests) {
                $requests++;
                $options[CURLOPT_URL] = 'http://' . $address;
                $curl = curl_init();
                curl_setopt_array($curl, $options);
                return curl_exec($curl);
            });
            $started = microtime(true);
            $this->assertSame([], SubtitleDownloader::downloadForFile($dir . '/movie.mkv', 'movie', ['en'], ['subdl'], [], ['subdl_api_key' => 'fixture'], null, $started + 0.3));
            $this->assertSame(1, $requests);
            $this->assertGreaterThan(0.15, microtime(true) - $started);
            $this->assertLessThan(1.5, microtime(true) - $started, 'The HTTP request must stop before the 3-second response');
        } finally {
            if (is_resource($server)) { proc_terminate($server); proc_close($server); }
            foreach (glob($dir . '/*') as $path) unlink($path);
            rmdir($dir);
        }
    }

    public function testRelinkRejectsChangedSourceAndRollsBackOnServerUpdateFailure(): void {
        $db = new TestDb();
        $db->exec(InstallSchema::table('streams'));
        $source = json_encode(['s:1:/media/old.mkv']);
        $db->query('INSERT INTO streams (id, stream_source) VALUES (9, ?);', $source);
        \XcVm\Domain\Vod\Files\FileRelinker::setDb($db);
        try {
            \XcVm\Domain\Vod\Files\FileRelinker::relink(9, 1, '/media/new.mkv', ['directory' => '/media'], 's:1:/media/changed.mkv');
            $this->fail('A changed source must be rejected');
        } catch (RuntimeException $error) { $this->assertStringContainsString('source changed', $error->getMessage()); }
        $this->assertSame($source, $db->pdo->query('SELECT stream_source FROM streams WHERE id = 9')->fetchColumn());
        try {
            \XcVm\Domain\Vod\Files\FileRelinker::relink(9, 1, '/media/new.mkv', ['directory' => '/media'], 's:1:/media/old.mkv');
            $this->fail('A failed server update must roll back');
        } catch (PDOException $error) { $this->assertStringContainsString('streams_servers', $error->getMessage()); }
        $this->assertSame($source, $db->pdo->query('SELECT stream_source FROM streams WHERE id = 9')->fetchColumn());
    }
}

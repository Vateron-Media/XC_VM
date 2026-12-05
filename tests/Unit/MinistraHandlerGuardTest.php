<?php

use PHPUnit\Framework\TestCase;

final class MinistraHandlerGuardTest extends TestCase {
	private function runHandler(string $body): array {
		$script = 'require ' . var_export(MAIN_HOME . 'vendor/autoload.php', true) . '; ' . $body;
		$process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$this->assertIsResource($process);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$this->assertSame(0, proc_close($process), $error);
		$this->assertSame('', $error);
		return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
	}

	public function testLocalesKeepTheDatabaseRowForEveryOption(): void {
		$answer = $this->runHandler('$db = new class { function query() {} function get_row() { return ["locale" => "en"]; } };'
			. '$ctx = ["device" => ["mag_id" => 1], "locales" => ["get_locales" => ["English" => "en", "French" => "fr"]]];'
			. '\XcVm\Ministra\PortalHandler::handleStbSettings("get_locales", $ctx);');
		$this->assertSame([['label' => 'English', 'value' => 'en', 'selected' => 1], ['label' => 'French', 'value' => 'fr', 'selected' => 0]], $answer['js']);
	}

	public function testMissingSeriesEpisodeDoesNotMintAPlaybackLink(): void {
		$answer = $this->runHandler('$db = new class { function query() {} function num_rows() { return 0; } };'
			. '$rRequest = ["cmd" => base64_encode(json_encode(["type" => "series", "series_id" => 1, "season_num" => 1])), "series" => 1];'
			. '$ctx = ["device" => ["series_ids" => [1]]];'
			. '\XcVm\Ministra\PortalHandler::handleVod("create_link", $ctx);');
		$this->assertSame('', $answer['js']['cmd']);
		$this->assertSame('player_file_missing', $answer['js']['error']);
	}

	public function testMalformedMovieCommandDoesNotMintAPlaybackLink(): void {
		$answer = $this->runHandler('$rRequest = ["cmd" => base64_encode(json_encode(["type" => "movie"]))];'
			. '$ctx = ["device" => ["vod_ids" => [1]]];'
			. '\XcVm\Ministra\PortalHandler::handleVod("create_link", $ctx);');
		$this->assertSame('', $answer['js']['cmd']);
		$this->assertSame('player_access_denied', $answer['js']['error']);
	}

	public function testSeriesWithoutEpisodeNumberDoesNotQueryOrMintALink(): void {
		$answer = $this->runHandler('$db = new class { function query() { throw new RuntimeException("unexpected SQL"); } };'
			. '$rRequest = ["cmd" => base64_encode(json_encode(["type" => "series", "series_id" => 1, "season_num" => 1]))];'
			. '$ctx = ["device" => ["series_ids" => [1]]];'
			. '\XcVm\Ministra\PortalHandler::handleVod("create_link", $ctx);');
		$this->assertSame('', $answer['js']['cmd']);
		$this->assertSame('player_access_denied', $answer['js']['error']);
	}
}

<?php

namespace XcVm\Domain\Vod\Import;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Core\Events\Vod\VodImportResultEvent;
use XcVm\Core\Http\ApiClient;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\AtomicFile;
use XcVm\Core\Util\ImageUtils;
use XcVm\Core\Process\Multithread;
use XcVm\Core\Http\CurlClient;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Stream\CategoryService;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Vod\Files\VodDownload;
use XcVm\Domain\Vod\Metadata\MetadataResolver;
use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;
use XcVm\Infrastructure\Tmdb\TmdbApiService;
use XcVm\Streaming\Codec\FfmpegPaths;

/**
 * VodItemImporter — imports one movie or episode file: parses the release
 * name, matches it on TMDb and writes the stream (and the series, if new).
 *
 * Runs as `console.php vod_import_item`, one process per file, for both the
 * manual Movies/Series import (`import` = true) and the watch module's folder
 * scan. Each file's outcome is dispatched as a VodImportResultEvent.
 *
 * @package XC_VM_Domain_Vod
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class VodItemImporter {
	use \XcVm\Infrastructure\Database\DatabaseAware;

	/** How long to trust the series_*.data cache before re-reading from the DB. */
	private const SERIES_CACHE_TTL_SECONDS = 360;

	/**
	 * How long a season_*.cache (a TMDb season's episodes, seasonEpisodes())
	 * is trusted. The watch module's scan clears every *.cache there as it
	 * starts; a Movies/Series import has this limit only.
	 */
	private const SEASON_CACHE_TTL_SECONDS = 3600;

	/** The least similarity (%) an episode title needs to name a file's episode (matchEpisodeByTitle()). */
	private const EPISODE_TITLE_MIN_SCORE = 65;

	/** By how many points the best episode title must lead the next one: "Part 1" and "Part 2" differ by less. */
	private const EPISODE_TITLE_MIN_LEAD = 10;

	/** What the importer reads of a TMDb episode, and so all a season_*.cache keeps of it. */
	private const EPISODE_FIELDS = ['episode_number' => 0, 'name' => 0, 'id' => 0, 'air_date' => 0, 'overview' => 0, 'vote_average' => 0, 'still_path' => 0];

	/** Script of a letter, for titleCandidates(): kana and kanji are one Japanese run. */
	private const TITLE_SCRIPTS = [
		'Latin' => '\\p{Latin}', 'Arabic' => '\\p{Arabic}', 'Cyrillic' => '\\p{Cyrillic}', 'Greek' => '\\p{Greek}',
		'Hebrew' => '\\p{Hebrew}', 'Cjk' => '[\\p{Han}\\p{Hiragana}\\p{Katakana}]', 'Hangul' => '\\p{Hangul}',
		'Thai' => '\\p{Thai}', 'Devanagari' => '\\p{Devanagari}',
	];

	/**
	 * Add an item to a bouquet (via the DB when importing, otherwise as a file for checkBouquets()).
	 *
	 * @param string $rType
	 * @param int $rBouquetID
	 * @param int $rID
	 * @param bool $rImport
	 * @param string $rSourceFile
	 */
	public static function addToBouquet($rType, $rBouquetID, $rID, $rImport, $rSourceFile) {
		if ($rImport) {
			BouquetService::addItems($rType, $rBouquetID, $rID);
		} else {
			file_put_contents(WATCH_TMP_PATH . hash('sha256', $rSourceFile . '_' . $rType . '_' . $rBouquetID . '_' . $rID) . '.bouquet', json_encode(['type' => $rType, 'bouquet_id' => $rBouquetID, 'id' => $rID]));
		}
	}

	/**
	 * Parse a release name (guessit / ptn).
	 *
	 * @param string $rRelease
	 * @param string $rType
	 * @return array|null
	 */
	public static function parserelease($rRelease, $rType = 'guessit') {
		// IPTV providers tag names "|FHD| Title", "|FR| Title": never part of
		// the title, and "|" is \p{Sm}, which parseTitle() keeps, so a tag left
		// in sinks both the TMDb search and the similarity check (No match).
		$rRelease = trim(preg_replace('/\|[^\s|][^|]{0,10}\|/u', ' ', (string) $rRelease));
		$rResult = $rType == 'guessit' ? AdminHelpers::runReleaseParser('guessit', $rRelease . '.mkv') : AdminHelpers::runReleaseParser('ptn', str_replace('-', '_', $rRelease));
		if (!is_array($rResult)) {
			$rResult = [];
		}
		// Explicit "S01 E01" / "S01E01" pattern: parsers (PTN especially) break
		// on numeric titles like "9-1-1" — they take a digit from the title as
		// the season and produce a garbage title. If the source string has an
		// explicit SxxExx, reliably extract season/episode/title via regex and
		// override.
		if (preg_match('/^(.+?)[\s._-]+[Ss](\d{1,3})[\s._-]*[Ee](\d{1,4})/', $rRelease, $rMatch)) {
			$rCleanTitle = trim(preg_replace('/\s+/', ' ', preg_replace('/[._]+/', ' ', $rMatch[1])));
			[$rCleanTitle, $rTitleYear] = self::splitYear($rCleanTitle);
			if ($rTitleYear !== null) {
				$rResult['year'] = $rTitleYear;
			}
			if ($rCleanTitle !== '') {
				$rResult['title'] = $rCleanTitle;
				// This title came from the SxxExx regex, not the parser's own
				// tokenisation, so the parser's "excess" belongs to that wrong
				// parse (for "Judge Judy - S19E01…" PTN leaves "Judge" in excess).
				// Dropping it stops releaseTitle() stripping a real title word
				// ("Judge Judy" → "Judy").
				unset($rResult['excess']);
				$rResult['season'] = intval($rMatch[2]);
				// A range the parser read from this very episode on (S01E02E03 as
				// [2, 3]) is kept: written over, a double episode was named as one.
				$rRange = $rResult['episode'] ?? null;
				if (!(is_array($rRange) && count($rRange) == 2 && intval($rRange[0]) === intval($rMatch[3]))) {
					$rResult['episode'] = intval($rMatch[3]);
				}
			}
		}
		return $rResult;
	}

	/**
	 * A title without the year it names, and that year: it breaks the TMDb
	 * search, which takes the year on its own. The year may end the title
	 * ("Boston Blue (2025)") or stand in brackets inside it, as in a provider's
	 * two-language name ("Sumud (2026) صمود"). A title that is only a year (the
	 * series "1923") keeps it.
	 *
	 * @return array{0: string, 1: int|null}
	 */
	public static function splitYear(string $rTitle): array {
		if (preg_match('/^(.*?)[\s._-]*\(?((?:19|20)\d{2})\)?$/', $rTitle, $rMatch) && trim($rMatch[1]) !== '') {
			return [trim($rMatch[1]), intval($rMatch[2])];
		}
		if (preg_match('/^(.+?)\s*\(((?:19|20)\d{2})\)\s*(.+)$/u', $rTitle, $rMatch)) {
			return [trim($rMatch[1] . ' ' . $rMatch[3]), intval($rMatch[2])];
		}
		return [$rTitle, null];
	}

	/**
	 * The titles to search TMDb with, best first: the title itself, then each
	 * run of one script in it, as a provider names a show in two languages
	 * ("Sumud صمود") and TMDb knows neither half joined to the other. With
	 * $rWithParts, each " - " part of a run comes after ("Mother - Anne"): a
	 * part alone is as often a common word as a title, so the caller searches
	 * those only with a year. Without it, a run of one word is left out for the
	 * same reason: "Mother - Anne - أمي" searched by "أمي" alone matched a
	 * Saudi series of that name, not the Turkish "Anne".
	 *
	 * @return list<string>
	 */
	public static function titleCandidates(string $rTitle, bool $rWithParts): array {
		$rRuns = [];
		$rScript = null;
		foreach (preg_split('/\s+/u', trim($rTitle), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $rWord) {
			$rWordScript = preg_match('/\p{L}/u', $rWord, $rLetter) ? self::scriptOf($rLetter[0]) : null;
			if ($rRuns === [] || ($rWordScript !== null && $rScript !== null && $rWordScript !== $rScript)) {
				$rRuns[] = [];
			}
			$rRuns[count($rRuns) - 1][] = $rWord;
			$rScript = $rWordScript ?? $rScript;
		}
		$rRuns = array_map(fn(array $rWords): string => trim(implode(' ', $rWords), " \t-–—:|,"), $rRuns);
		$rSearchRuns = $rWithParts ? $rRuns : array_filter($rRuns, fn(string $rRun): bool => preg_match_all('/[\p{L}\p{N}]+/u', $rRun) >= 2);
		$rCandidates = array_merge([trim($rTitle)], count($rRuns) > 1 ? $rSearchRuns : []);
		if ($rWithParts) {
			foreach ($rRuns as $rRun) {
				$rParts = preg_split('/\s+[-–—|]\s+/u', $rRun) ?: [];
				if (count($rParts) > 1) {
					$rCandidates = array_merge($rCandidates, $rParts);
				}
			}
		}
		return array_values(array_unique(array_filter(array_map('trim', $rCandidates), fn(string $rCandidate): bool => mb_strlen($rCandidate, 'UTF-8') >= 3)));
	}

	/** The script of a letter (TITLE_SCRIPTS), 'Other' when none of them. */
	private static function scriptOf(string $rLetter): string {
		foreach (self::TITLE_SCRIPTS as $rName => $rClass) {
			if (preg_match('/' . $rClass . '/u', $rLetter)) {
				return $rName;
			}
		}
		return 'Other';
	}

	/**
	 * A parsed release's title, without its "excess" word (a tag such as
	 * MULTI). The word is taken out whole, never by trim($title, $excess): its
	 * second argument is a list of characters, and trim('Marshals', 'MULTI')
	 * eats the leading 'M'.
	 *
	 * @param array<string, mixed> $rRelease parserelease()'s answer
	 */
	public static function releaseTitle(array $rRelease): ?string {
		$rTitle = $rRelease['title'] ?? null;
		if ($rTitle === null || !isset($rRelease['excess'])) {
			return $rTitle;
		}
		$rExcess = is_array($rRelease['excess']) ? ($rRelease['excess'][0] ?? '') : $rRelease['excess'];
		if ((string) $rExcess === '') {
			return $rTitle;
		}
		$rTitle = preg_replace('/\\b' . preg_quote((string) $rExcess, '/') . '\\b/u', ' ', (string) $rTitle);
		return trim((string) preg_replace('/\\s+/u', ' ', (string) $rTitle));
	}

	/**
	 * The folder name to try as a title fallback for a file. Normally the
	 * file's own folder, but a series episode sits in a season folder
	 * ("Show/Season 19/episode.mkv") that names no show — so when the folder is
	 * a season folder, the series folder above it is used instead.
	 *
	 * @param string $rFile Absolute or relative path to the media file.
	 */
	public static function fallbackFolderName(string $rFile): string {
		$rDir = pathinfo($rFile)['dirname'] ?? '';
		$rFolder = basename($rDir);
		if (preg_match('/^(?:season|saison|staffel|stagione|temporada|s)[\s._-]*\d{1,3}$/iu', $rFolder)) {
			$rParent = basename(dirname($rDir));
			if ($rParent !== '' && $rParent !== '.' && $rParent !== DIRECTORY_SEPARATOR && $rParent !== $rFolder) {
				return $rParent;
			}
		}
		return $rFolder;
	}

	/**
	 * Get a movie from the cache by TMDB ID.
	 *
	 * @param int $rTMDBID
	 * @return array|null
	 */
	public static function getMovie($rTMDBID) {
		if (file_exists(WATCH_TMP_PATH . 'movie_' . $rTMDBID . '.cache')) {
			return json_decode(file_get_contents(WATCH_TMP_PATH . 'movie_' . $rTMDBID . '.cache'), true);
		}
		return null;
	}

	/**
	 * Get an episode from the cache by TMDB ID, season and number.
	 *
	 * @param int $rTMDBID
	 * @param int $rSeason
	 * @param int $rEpisode
	 * @return array|null
	 */
	public static function getEpisode($rTMDBID, $rSeason, $rEpisode) {
		if (file_exists(WATCH_TMP_PATH . 'series_' . $rTMDBID . '.cache')) {
			$rData = json_decode(file_get_contents(WATCH_TMP_PATH . 'series_' . $rTMDBID . '.cache'), true);
			if (isset($rData[$rSeason . '_' . $rEpisode])) {
				return $rData[$rSeason . '_' . $rEpisode];
			}
		}
		return null;
	}

	public static function parseTitle($rTitle) {
		return MetadataResolver::parseTitle($rTitle);
	}

	/**
	 * Probe the source via ffprobe.
	 *
	 * @param string $rFilename
	 * @return array|null
	 */
	public static function checksource($rFilename) {
		$rCommand = 'timeout 10 ' . FfmpegPaths::probe() . ' -show_streams -show_format -v quiet ' . escapeshellarg($rFilename) . ' -of json';
		// The ffprobe path is the bundled binary's; the file is escapeshellarg()'d.
		// nosemgrep: php.lang.security.exec-use.exec-use
		return json_decode(shell_exec($rCommand), true);
	}

	/**
	 * Get a series by TMDB ID.
	 *
	 * @param int $rID
	 * @return array|null
	 */
	public static function getSeriesByTMDB($rID) {
		$db = self::db();
		if (!(file_exists(WATCH_TMP_PATH . 'series_' . intval($rID) . '.data') && time() - filemtime(WATCH_TMP_PATH . 'series_' . intval($rID) . '.data') < self::SERIES_CACHE_TTL_SECONDS)) {
			$db->query('SELECT * FROM `streams_series` WHERE `tmdb_id` = ?;', $rID);
			if ($db->num_rows() == 1) {
				return $db->get_row();
			}
			return null;
		} else {
			return json_decode(file_get_contents(WATCH_TMP_PATH . 'series_' . intval($rID) . '.data'), true);
		}
	}

	/**
	 * The panel's own series that one of $rTitles names, for an episode TMDb
	 * has no show for: a series created by hand (one TMDb does not list yet)
	 * is how such episodes get imported. Only a series without a TMDb id: one
	 * with an id is TMDb's to match, and a search that missed it (TMDb down)
	 * must not hang episodes on it without their metadata. Each title's candidates
	 * (titleCandidates()) are compared with every series title as
	 * parseTitle() leaves them, years cut (splitYear()); a year both sides
	 * give must agree within one. Two series answering is no match.
	 *
	 * @param list<string> $rTitles
	 * @return array{id: int|string, title: string, year: mixed}|null
	 */
	public static function findLocalSeries(array $rTitles, ?int $rYear): ?array {
		$rWanted = [];
		foreach ($rTitles as $rTitle) {
			foreach (self::titleCandidates((string) $rTitle, true) as $rCandidate) {
				$rWanted[self::parseTitle(self::splitYear($rCandidate)[0])] = true;
			}
		}
		unset($rWanted['']);
		if ($rWanted === []) {
			return null;
		}
		// ponytail: reads every series per episode; filter in SQL on a stored normalized title if the table grows large.
		$db = self::db();
		$db->query('SELECT `id`, `title`, `year` FROM `streams_series` WHERE COALESCE(`tmdb_id`, 0) = 0;');
		$rFound = [];
		foreach ($db->get_rows() as $rRow) {
			[$rName, $rNameYear] = self::splitYear((string) $rRow['title']);
			$rRowYear = intval($rRow['year']) ?: $rNameYear;
			if (isset($rWanted[self::parseTitle($rName)]) && !($rYear && $rRowYear && abs($rRowYear - $rYear) > 1)) {
				$rFound[$rRow['id']] = $rRow;
			}
		}
		return count($rFound) === 1 ? reset($rFound) : null;
	}

	/**
	 * The hand-made series (findLocalSeries()) an episode belongs to when TMDb
	 * found no show for it; null for a movie, a TMDb match or a name without
	 * both a season and an episode number.
	 *
	 * @param object|null $rMatch
	 * @param list<string> $rTitles The titles the episode was searched by.
	 */
	private static function localSeriesFor($rMatch, array $rThreadData, array $rTitles, $rYear, $rSeason, $rEpisode): ?array {
		if ($rMatch || $rThreadData['type'] !== 'series' || $rSeason === null || $rEpisode === null) {
			return null;
		}
		$rSeries = self::findLocalSeries($rTitles, $rYear ? intval($rYear) : null);
		if ($rSeries) {
			echo 'Series in the panel: ' . $rSeries['title'] . "\n";
		}
		return $rSeries;
	}

	/**
	 * An episode of a hand-made series that the series already has under its
	 * number is a duplicate, unless the import allows duplicates as it does for
	 * TMDb ones. A TMDb match is checked by applyUpgrade() instead, through the
	 * series cache, which a series without TMDb has none of.
	 *
	 * @param object|null $rMatch
	 * @param array $rSeries
	 * @throws VodItemImportHalt
	 */
	private static function haltOnDuplicateEpisode($rThreadData, $rThreadType, $rFile, $rMatch, array $rSeries, $rSeason, $rEpisode): void {
		if ($rMatch || !empty($rThreadData['duplicate_tmdb'])) {
			return;
		}
		$db = self::db();
		$db->query('SELECT `stream_id` FROM `streams_episodes` WHERE `series_id` = ? AND `season_num` = ? AND `episode_num` = ? LIMIT 1;', $rSeries['id'], $rSeason, $rEpisode);
		if ($db->num_rows() > 0) {
			echo 'Episode already in the series.' . "\n";
			self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_DUPLICATE, (int) $db->get_row()['stream_id']);
			throw new VodItemImportHalt();
		}
	}

	/**
	 * Get a series' trailer URL from TMDB.
	 *
	 * @param int $rTMDBID
	 * @param string|null $rLanguage
	 * @return string
	 */
	public static function getSeriesTrailer($rTMDBID, $rLanguage = null) {
		$rURL = 'https://api.themoviedb.org/3/tv/' . intval($rTMDBID) . '/videos?api_key=' . urlencode(SettingsManager::getAll()['tmdb_api_key']);
		if ($rLanguage) {
			$rURL .= '&language=' . urlencode($rLanguage);
		} else {
			if (strlen(SettingsManager::getAll()['tmdb_language']) > 0) {
				$rURL .= '&language=' . urlencode(SettingsManager::getAll()['tmdb_language']);
			}
		}
		$rJSON = json_decode((string) CurlClient::getURL($rURL), true);
		foreach (($rJSON['results'] ?? []) as $rVideo) {
			if (strtolower($rVideo['type']) == 'trailer' && strtolower($rVideo['site']) == 'youtube') {
				return $rVideo['key'];
			}
		}
		return '';
	}

	/**
	 * Get a series by ID.
	 *
	 * @param int $rID
	 * @return array|null
	 */
	public static function getSerie($rID) {
		$db = self::db();
		$db->query('SELECT * FROM `streams_series` WHERE `id` = ?;', $rID);
		if ($db->num_rows() == 1) {
			return $db->get_row();
		}
		return null;
	}

	/**
	 * Get the next order number for streams.
	 *
	 * @return int
	 */
	public static function getNextOrder() {
		$db = self::db();
		$db->query('SELECT MAX(`order`) AS `order` FROM `streams`;');
		if ($db->num_rows() != 1) {
			return 0;
		}
		return intval($db->get_row()['order']) + 1;
	}

	/**
	 * Report a file's processing outcome.
	 *
	 * @param array $rThreadData Its `title` (an M3U import's entry name) goes in the event.
	 * @param int $rThreadType
	 * @param string $rFile
	 * @param int $rStatus VodImportResultEvent::STATUS_*
	 * @param int $rStreamID
	 */
	private static function reportResult($rThreadData, $rThreadType, $rFile, $rStatus, $rStreamID = 0) {
		$rEvent = new VodImportResultEvent((int) $rThreadType, (int) SERVER_ID, (string) $rFile, (int) $rStatus, (int) $rStreamID, (string) ($rThreadData['title'] ?? ''));
		VodImportLog::record($rEvent, $rThreadData);
		EventDispatcher::dispatch($rEvent);
	}

	/**
	 * Shared "upgrade in place" logic: if the new file isn't better than the already
	 * imported one, leave it alone. Otherwise updates streams/streams_servers, logs the
	 * outcome and hands control to $rWriteCache for the type-specific cache rewrite
	 * (movie_*.cache / series_*.cache), then always throws VodItemImportHalt to stop processing.
	 *
	 * @param array $rUpgradeData
	 * @param array $rThreadData
	 * @param string $rFile
	 * @param array $rImportArray
	 * @param int $rThreadType
	 * @param string $rLabel
	 * @param callable $rWriteCache
	 * @return never
	 */
	public static function applyUpgrade($rUpgradeData, $rThreadData, $rFile, $rImportArray, $rThreadType, $rLabel, callable $rWriteCache) {
		if (!$rThreadData['auto_upgrade']) {
			echo 'Upgrade disabled' . "\n";
			throw new VodItemImportHalt();
		}
		// The new copy's source, as run() stores it: a file of this server, or
		// what an import names (another server's file is `s:<server>:<path>`).
		$rNewSource = !empty($rThreadData['import']) ? (string) $rFile : 's:' . SERVER_ID . ':' . $rFile;
		$rNew = self::located($rNewSource);
		$rOld = self::located((string) $rUpgradeData['source']);
		// The two copies are compared where they are: on the server that holds
		// them both. It was this server's disk whatever the file's server, so a
		// load balancer's folder scanned from MAIN was never upgraded, and said nothing.
		$rBetter = $rNew !== null && $rOld !== null && $rNew[0] === $rOld[0] ? self::betterCopy($rNew[0], $rOld[1], $rNew[1]) : false;
		if ($rBetter !== true) {
			echo ($rNew === null || $rOld === null || $rNew[0] !== $rOld[0]
				? "Old file is not on the new file's server, don't upgrade."
				: ($rBetter === null ? "The two files could not be compared on server {$rNew[0]}, don't upgrade." : "File isn't a better source, don't upgrade.")) . "\n";
			self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_DUPLICATE, (int) $rUpgradeData['id']);
			throw new VodItemImportHalt();
		}
		echo 'Upgrade ' . $rLabel . '!' . "\n";
		$db = self::db();
		$db->query('UPDATE `streams` SET `stream_source` = ?, `target_container` = ? WHERE `id` = ?;', $rImportArray['stream_source'], $rImportArray['target_container'], $rUpgradeData['id']);
		// The server that holds the file, where the copies were compared: its row
		// starts over and it encodes the new file. It was this server's, so an
		// upgrade MAIN made for a load balancer changed the source and left the
		// node serving the old file.
		$rServerID = $rNew[0];
		$db->query('UPDATE `streams_servers` SET `bitrate` = NULL, `current_source` = NULL, `to_analyze` = 0, `pid` = NULL, `stream_started` = NULL, `stream_info` = NULL, `compatible` = 0, `video_codec` = NULL, `audio_codec` = NULL, `resolution` = NULL, `stream_status` = 0 WHERE `stream_id` = ? AND `server_id` = ?', $rUpgradeData['id'], $rServerID);
		EventDispatcher::dispatch(new StreamsChangedEvent([(int) $rUpgradeData['id']]));
		if ($rThreadData['auto_encode']) {
			StreamProcess::queueMovie((int) $rUpgradeData['id'], $rServerID);
		}
		self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_UPGRADED);
		$rWriteCache($rUpgradeData, $rNewSource);
		throw new VodItemImportHalt();
	}

	/**
	 * Where a server's file is: [server id, path] of `s:<server>:<path>`. Null
	 * for any other source (a URL): it is no file of a server.
	 *
	 * @return array{0: int, 1: string}|null
	 */
	private static function located(string $rSource): ?array {
		return preg_match('/^s:(\d+):(.+)$/s', $rSource, $rParts) ? [(int) $rParts[1], $rParts[2]] : null;
	}

	/**
	 * Whether the file at $rNewPath is a better copy than the one at
	 * $rOldPath, both on $rServerID: a bigger one, or the old one is gone.
	 * Another server is asked for the sizes (ApiClient::fileSizes()). Null
	 * when it cannot be told: the server did not answer, refused a path (it
	 * lists only under its Scan Roots), or predates the size of a file.
	 */
	private static function betterCopy(int $rServerID, string $rOldPath, string $rNewPath): ?bool {
		if ($rServerID === (int) SERVER_ID) {
			return !(file_exists($rOldPath) && filesize($rOldPath) >= filesize($rNewPath));
		}
		$rSizes = ApiClient::fileSizes($rServerID, [$rOldPath, $rNewPath]);
		if ($rSizes === null || $rSizes[$rNewPath] === null) {
			return null;
		}
		return $rSizes[$rOldPath] === null || $rSizes[$rOldPath] < $rSizes[$rNewPath];
	}

	/**
	 * Top-N names from TMDB cast/crew (was duplicated for movie and series).
	 *
	 * @param array $rCredits
	 * @param int $rLimit
	 * @return string[]
	 */
	public static function extractTopCast(array $rCredits, $rLimit = 5) {
		$rCast = [];
		foreach (($rCredits['cast'] ?? []) as $rMember) {
			if (count($rCast) >= $rLimit) {
				break;
			}
			$rCast[] = $rMember['name'];
		}
		return $rCast;
	}

	/**
	 * Top-N directors (department/known_for_department == Directing) from TMDB crew.
	 *
	 * @param array $rCredits
	 * @param int $rLimit
	 * @return string[]
	 */
	public static function extractTopDirectors(array $rCredits, $rLimit = 5) {
		$rDirectors = [];
		foreach (($rCredits['crew'] ?? []) as $rMember) {
			if (count($rDirectors) >= $rLimit) {
				break;
			}
			if ((($rMember['department'] ?? null) === 'Directing' || ($rMember['known_for_department'] ?? null) === 'Directing') && !empty($rMember['name']) && !in_array($rMember['name'], $rDirectors, true)) {
				$rDirectors[] = $rMember['name'];
			}
		}
		return $rDirectors;
	}

	/**
	 * Top-N TMDB genre names (the limit is passed through as-is to preserve
	 * the existing movie behavior (fixed at 3) vs. series (max_genres setting)).
	 *
	 * @param array $rGenres
	 * @param int $rLimit
	 * @return string[]
	 */
	public static function extractTopGenreNames(array $rGenres, $rLimit) {
		$rNames = [];
		foreach ($rGenres as $rGenre) {
			if (count($rNames) >= $rLimit) {
				break;
			}
			$rNames[] = $rGenre['name'];
		}
		return $rNames;
	}

	/**
	 * Add to $rCategoryIDs the categories mapped from TMDB genres via watch_categories.
	 *
	 * @param array $rGenres
	 * @param array $rWatchCategoryMap watch_categories for the relevant type, keyed by genre_id
	 * @param int $rMaxGenres
	 * @param array $rCategoryIDs
	 * @return array
	 */
	public static function resolveGenreCategoryIDs(array $rGenres, array $rWatchCategoryMap, $rMaxGenres, array $rCategoryIDs) {
		$rParsed = (0 < $rMaxGenres) ? array_slice($rGenres, 0, (int) $rMaxGenres) : $rGenres;
		foreach ($rParsed as $rGenre) {
			$rGenreId = (int) ($rGenre['id'] ?? 0);
			$rCategoryID = (int) ($rWatchCategoryMap[$rGenreId]['category_id'] ?? 0);
			if ($rCategoryID > 0 && !in_array($rCategoryID, $rCategoryIDs, true)) {
				$rCategoryIDs[] = $rCategoryID;
			}
		}
		return $rCategoryIDs;
	}

	/**
	 * Add to $rBouquetIDs the bouquets mapped from TMDB genres via watch_categories.
	 *
	 * @param array $rGenres
	 * @param array $rWatchCategoryMap watch_categories for the relevant type, keyed by genre_id
	 * @param int $rMaxGenres
	 * @param array $rBouquetIDs
	 * @return array
	 */
	public static function resolveGenreBouquetIDs(array $rGenres, array $rWatchCategoryMap, $rMaxGenres, array $rBouquetIDs) {
		$rParsed = (0 < $rMaxGenres) ? array_slice($rGenres, 0, (int) $rMaxGenres) : $rGenres;
		foreach ($rParsed as $rGenre) {
			$rGenreId = (int) ($rGenre['id'] ?? 0);
			$rBouquets = json_decode($rWatchCategoryMap[$rGenreId]['bouquets'] ?? '[]', true) ?: [];
			foreach ($rBouquets as $rBouquetID) {
				if (!in_array($rBouquetID, $rBouquetIDs)) {
					$rBouquetIDs[] = $rBouquetID;
				}
			}
		}
		return $rBouquetIDs;
	}

	/**
	 * Common $rImportArray fields set in all three run() branches (movie-match,
	 * series-match, no-match). $rSetEnableTranscode=false preserves the existing
	 * series-match behavior, where enable_transcode has historically never been set.
	 *
	 * @param array $rImportArray
	 * @param array $rThreadData
	 * @param bool $rSetEnableTranscode
	 */
	private static function applyCommonStreamSettings(array &$rImportArray, array $rThreadData, $rSetEnableTranscode = true) {
		$rImportArray['read_native'] = $rThreadData['read_native'];
		$rImportArray['movie_symlink'] = $rThreadData['movie_symlink'];
		$rImportArray['remove_subtitles'] = $rThreadData['remove_subtitles'];
		$rImportArray['transcode_profile_id'] = $rThreadData['transcode_profile_id'];
		if (($rSetEnableTranscode || !empty($rThreadData['download'])) && $rThreadData['transcode_profile_id'] > 0) {
			$rImportArray['enable_transcode'] = 1;
		}
		if ($rThreadData['import']) {
			$rImportArray['direct_source'] = $rThreadData['direct_source'];
			$rImportArray['direct_proxy'] = $rThreadData['direct_proxy'];
		}
		$rImportArray['order'] = self::getNextOrder();
	}

	/**
	 * findBestTmdbMatch() over a title's candidates (titleCandidates()), first
	 * match wins. With a year, any candidate but the title itself is searched
	 * only with it, never again without; " - " parts are tried only then.
	 *
	 * @param object $rTMDB TMDB client.
	 * @param int|null $rYear
	 * @return object|null|false False means an explicit IMDb ID failed; do not try other titles.
	 */
	public static function findTmdbMatch($rTMDB, array $rThreadData, array $rSettings, $rTitle, $rAltTitle, $rYear) {
		$options = VodImportOptions::get($rSettings);
		$override = MetadataResolver::titleOverride((string) $rTitle, $options);
		$imdbID = $override !== null && preg_match('/^tt\d{7,9}$/i', $override) ? strtolower($override) : null;
		if ($override === null && !empty($rSettings['vod_imdb_enabled'])) {
			$imdbID = SubtitleDownloader::parseMediaInfo((string) ($rThreadData['file'] ?? ''), (string) $rThreadData['type'])['imdb_id'];
		}
		if ($override !== null && $imdbID === null) {
			$rTitle = $override;
			$rAltTitle = null;
		}
		$mode = $rThreadData['metadata_source'] ?? $options['default_metadata_source'];
		$lookup = static function () use ($rTMDB, $rThreadData, $rSettings, $rTitle, $rYear, $options, $imdbID) {
			if (empty($rSettings['vod_imdb_enabled'])) {
				return null;
			}
			$type = $rThreadData['type'] === 'series' ? 'series' : 'movie';
			$language = (string) ($rThreadData['language'] ?? $rSettings['tmdb_language'] ?? '');
			if ($imdbID !== null) {
				$resolved = MetadataResolver::tmdbFind($imdbID, $type, $language, (string) ($rSettings['tmdb_api_key'] ?? ''));
			} else {
				$resolved = MetadataResolver::resolve(['title' => (string) $rTitle, 'type' => $type, 'year' => $rYear], $language, $rSettings, $options);
				if ($resolved !== null) {
					$resolved['id'] = $resolved['tmdb_id'];
				}
			}
			if (empty($resolved['id'])) {
				return null;
			}
			$match = $type === 'series' ? $rTMDB->getTVShow((int) $resolved['id']) : $rTMDB->getMovie((int) $resolved['id']);
			return is_object($match) && (int) $match->get('id') === (int) $resolved['id'] ? $match : null;
		};
		if ($imdbID !== null && !empty($rSettings['vod_imdb_enabled'])) {
			return $lookup() ?? false;
		}
		if ($mode === 'imdb' && ($match = $lookup())) {
			return $match;
		}
		$match = self::findTmdbByTitle($rTMDB, $rThreadData, $rSettings, $rTitle, $rAltTitle, $rYear);
		if ($match || $mode !== 'tmdb_imdb') {
			return $match;
		}
		return $lookup();
	}

	private static function findTmdbByTitle($rTMDB, array $rThreadData, array $rSettings, $rTitle, $rAltTitle, $rYear) {
		$rYear = $rYear ? intval($rYear) : null;
		foreach (self::titleCandidates((string) $rTitle, $rYear !== null) as $rIndex => $rCandidate) {
			$rMatch = self::findBestTmdbMatch($rTMDB, $rThreadData, $rSettings, $rCandidate, $rIndex === 0 ? $rAltTitle : null, $rYear, $rIndex > 0);
			if ($rMatch) {
				return $rMatch;
			}
		}
		return null;
	}

	/**
	 * Find the best TMDB match for a parsed title/alt title.
	 *
	 * Searches by title (and retries without the year if nothing was found with
	 * it), then picks the candidate with the highest title similarity percentage
	 * (an exact alt-title or main-title match scores an instant 100%). If nothing
	 * matched by direct comparison but alternative_titles is enabled and the year
	 * matches, additionally checks TMDB's alternative titles.
	 *
	 * @param object $rTMDB TMDB client (searchMovie/searchTVShow/getMovieTitles/getSeriesTitles).
	 * @param array $rThreadData
	 * @param array $rSettings
	 * @param string $rTitle
	 * @param string|null $rAltTitle
	 * @param int|null $rYear
	 * @param bool $rYearRequired No retry without the year.
	 * @return object|null The Movie/TVShow object with the highest similarity percentage, or null.
	 */
	public static function findBestTmdbMatch($rTMDB, array $rThreadData, array $rSettings, $rTitle, $rAltTitle, $rYear, bool $rYearRequired = false) {
		$rMatches = [];
		$rSearchYear = $rYear;
		foreach (range(0, 1) as $rIgnoreYear) {
			if ($rIgnoreYear) {
				if ($rSearchYear && !$rYearRequired) {
					$rSearchYear = null;
				} else {
					break;
				}
			}
			if ($rThreadData['type'] == 'movie') {
				print_r('Searching Movie: ' . $rTitle . ' Year: ' . $rSearchYear . "\n");
				$rResults = $rTMDB->searchMovie($rTitle, $rSearchYear);
			} else {
				print_r('Searching TV Show: ' . $rTitle . ' Year: ' . $rSearchYear . "\n");
				$rResults = $rTMDB->searchTVShow($rTitle, $rSearchYear);
			}
			foreach ($rResults as $rResultArr) {
				$tmdbTitles = [];

				if ($rThreadData['type'] === 'movie') {
					$tmdbTitles[] = $rResultArr->get('title');
					$tmdbTitles[] = $rResultArr->get('original_title');
				} else {
					$tmdbTitles[] = $rResultArr->get('name');
					$tmdbTitles[] = $rResultArr->get('original_name');
				}

				$tmdbTitles = array_filter($tmdbTitles);

				$rPercentage = 0;
				$rPercentageAlt = 0;

				foreach ($tmdbTitles as $tmdbTitle) {
					similar_text(self::parseTitle($rTitle), self::parseTitle($tmdbTitle), $p);
					$rPercentage = max($rPercentage, $p);

					if ($rAltTitle) {
						similar_text(self::parseTitle($rAltTitle), self::parseTitle($tmdbTitle), $pAlt);
						$rPercentageAlt = max($rPercentageAlt, $pAlt);
					}
				}

				$rReleaseDate = (string) ($rResultArr->get('release_date') ?: $rResultArr->get('first_air_date'));
				$rReleaseYear = intval(substr($rReleaseDate, 0, 4));
				if ($rSettings['percentage_match'] <= $rPercentage || $rSettings['percentage_match'] <= $rPercentageAlt) {
					if ($rSearchYear && !in_array($rReleaseYear, range(intval($rSearchYear) - 1, intval($rSearchYear) + 1))) {
					} else {
						if ($rAltTitle && self::parseTitle(($rResultArr->get('title') ?: $rResultArr->get('name'))) == self::parseTitle($rAltTitle)) {
							$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
							break;
						}
						foreach ($tmdbTitles as $tmdbTitle) {
							if ($rAltTitle && self::parseTitle($tmdbTitle) === self::parseTitle($rAltTitle)) {
								$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
								break 2;
							}

							if (!$rAltTitle && self::parseTitle($tmdbTitle) === self::parseTitle($rTitle)) {
								$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
								break 2;
							}
						}
						$rMatches[] = ['percentage' => $rPercentage, 'data' => $rResultArr];
					}
				} else {
					if ($rThreadData['alternative_titles'] && in_array($rReleaseYear, range(intval($rSearchYear) - 1, intval($rSearchYear) + 1))) {
						$rPartialMatch = false;

						foreach ($tmdbTitles as $tmdbTitle) {
							if (strpos(self::parseTitle($rTitle), self::parseTitle($tmdbTitle)) === 0) {
								$rPartialMatch = true;
								break;
							}

							if ($rAltTitle && strpos(self::parseTitle($rAltTitle), self::parseTitle($tmdbTitle)) === 0) {
								$rPartialMatch = true;
								break;
							}
						}
						if ($rPartialMatch) {
							if ($rThreadData['type'] == 'movie') {
								$rTitleData = $rTMDB->getMovieTitles($rResultArr->get('id'));
							} else {
								$rTitleData = $rTMDB->getSeriesTitles($rResultArr->get('id'));
							}
							$rAlternativeTitles = (is_array($rTitleData) && isset($rTitleData['titles']) && is_array($rTitleData['titles']) ? $rTitleData['titles'] : []);
							foreach ($rAlternativeTitles as $rAlternativeTitle) {
								if ($rAltTitle && self::parseTitle($rAlternativeTitle['title']) == self::parseTitle($rAltTitle)) {
									$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
									break;
								}
								if (self::parseTitle($rAlternativeTitle['title']) != self::parseTitle($rTitle) || $rAltTitle) {
								} else {
									$rMatches = [['percentage' => 100, 'data' => $rResultArr]];
									break;
								}
							}
						}
					}
				}
			}
			if (count($rMatches) > 0) {
				break;
			}
		}
		if (count($rMatches) > 0) {
			$rMax = max(array_column($rMatches, 'percentage'));
			$rKeys = array_filter(array_map(function ($rMatches) use ($rMax) {
				return ($rMatches['percentage'] == $rMax ? $rMatches['data'] : null);
			}, $rMatches));
			list($rMatch) = array_values($rKeys);
			return $rMatch;
		}
		return null;
	}

	/**
	 * The episode title a release name carries, for a name with a season and
	 * no episode number ("Show - S02 - The Long Night"): the parser's reading
	 * (guessit's `episode_title`, which leaves the quality and release tags
	 * out), else what follows that season in the name. Null when the name has
	 * neither.
	 *
	 * @param array<string, mixed> $rRelease parserelease()'s answer for $rName.
	 * @param string $rName
	 * @param int $rSeason The season parsed from $rName.
	 */
	public static function releaseEpisodeTitle(array $rRelease, $rName, $rSeason): ?string {
		if (is_string($rRelease['episode_title'] ?? null) && $rRelease['episode_title'] !== '') {
			return $rRelease['episode_title'];
		}
		// ponytail: what follows the season is taken whole, release tags
		// included ("… 1080p WEB-DL"): only guessit's reading leaves them out,
		// so such a name scores too low under PTN and stays No match. Cut it
		// at the parser's resolution/codec fields if PTN names need it.
		if (preg_match('/(?<![a-z0-9])(?:s|season[\s._-]*)0*' . intval($rSeason) . '(?!\d)[\s._-]+(.+)$/iu', (string) $rName, $rAfter)) {
			return $rAfter[1];
		}
		return null;
	}

	/**
	 * The episode a file is named after, found by its title among a TMDb
	 * season's. Both sides are compared as parseTitle() leaves them, by
	 * similar_text(). The best title is taken only when it scores at least
	 * EPISODE_TITLE_MIN_SCORE and leads the next one by EPISODE_TITLE_MIN_LEAD:
	 * a title the season has twice ties with itself, and "… (Part 1)" is too
	 * close to "… (Part 2)", so neither is ever matched. Nor is a file that
	 * names a second episode as well ("A and B"). An untitled episode is
	 * skipped. No match is null: a wrongly linked episode is worse than a
	 * file reported as not matched.
	 *
	 * @param string $rFileTitle The file's episode title (releaseEpisodeTitle()).
	 * @param array<int, string|null> $rTitles Episode number => TMDb title.
	 * @param float|null $rScore Set to the accepted title's similarity (%).
	 * @return int|null The episode number.
	 */
	public static function matchEpisodeByTitle($rFileTitle, array $rTitles, &$rScore = null) {
		$rFileTitle = self::parseTitle((string) $rFileTitle);
		$rNames = $rScores = [];
		foreach ($rTitles as $rNumber => $rName) {
			$rName = self::parseTitle((string) $rName);
			if ($rFileTitle !== '' && $rName !== '') {
				similar_text($rFileTitle, $rName, $rPercent);
				$rNames[$rNumber] = $rName;
				$rScores[$rNumber] = $rPercent;
			}
		}
		arsort($rScores);
		$rBest = array_key_first($rScores);
		$rRanked = array_values($rScores);
		if ($rBest === null || $rRanked[0] < self::EPISODE_TITLE_MIN_SCORE || $rRanked[0] - ($rRanked[1] ?? 0) < self::EPISODE_TITLE_MIN_LEAD) {
			return null;
		}
		// Two episodes in one file: another title stands in the name as well,
		// whole, and is no part of the matched one ("Home" in "Coming Home").
		foreach ($rNames as $rNumber => $rName) {
			if ($rNumber !== $rBest && str_contains(' ' . $rFileTitle . ' ', ' ' . $rName . ' ') && !str_contains(' ' . $rNames[$rBest] . ' ', ' ' . $rName . ' ')) {
				return null;
			}
		}
		$rScore = $rRanked[0];
		return (int) $rBest;
	}

	/**
	 * A TMDb season's episodes (EPISODE_FIELDS of each), fetched once per
	 * show, season and language and kept as a season_*.cache under
	 * WATCH_TMP_PATH for SEASON_CACHE_TTL_SECONDS: every file of a season is
	 * imported by a process of its own. A season TMDb gave no episodes of (or
	 * a failed call) is not kept.
	 *
	 * @param object $rTMDB TMDB client (getSeason).
	 * @param int $rShowID TMDb show id.
	 * @param int $rSeason
	 * @param string|null $rLanguage The import's language; the TMDb language setting when empty, as the client is built.
	 * @return array<int, array<string, mixed>>
	 */
	public static function seasonEpisodes($rTMDB, $rShowID, $rSeason, $rLanguage) {
		$rLanguage = (string) ($rLanguage ?: (SettingsManager::getAll()['tmdb_language'] ?? ''));
		$rPath = WATCH_TMP_PATH . 'season_' . intval($rShowID) . '_' . intval($rSeason) . '_' . preg_replace('/[^A-Za-z0-9-]/', '', $rLanguage) . '.cache';
		if (is_file($rPath) && time() - filemtime($rPath) < self::SEASON_CACHE_TTL_SECONDS) {
			$rEpisodes = json_decode((string) file_get_contents($rPath), true);
			if (is_array($rEpisodes)) {
				return $rEpisodes;
			}
		}
		// ponytail: no lock around the fetch, so the files of a season that
		// start together (thread_count) each ask TMDb once, as every file did
		// before; hold the show's lock_<id> here if that ever matters.
		$rEpisodes = [];
		foreach ((json_decode($rTMDB->getSeason($rShowID, intval($rSeason))->getJSON(), true)['episodes'] ?? []) as $rEpisode) {
			if (isset($rEpisode['episode_number'])) {
				$rEpisodes[] = array_intersect_key($rEpisode, self::EPISODE_FIELDS);
			}
		}
		if ($rEpisodes) {
			AtomicFile::write($rPath, (string) json_encode($rEpisodes, JSON_UNESCAPED_UNICODE));
		}
		return $rEpisodes;
	}

	/**
	 * Build $rImportArray for a movie once a TMDB match was found: checks whether
	 * an already-imported copy should be upgraded (may stop processing via
	 * applyUpgrade(), which throws VodItemImportHalt), then fills in
	 * movie_properties/cast/genres/categories.
	 *
	 * @param object $rTMDB
	 * @param object $rMatch The matched TMDB Movie.
	 * @param array $rThreadData
	 * @param array $rSettings
	 * @param array $rWatchCategories watch_categories for both types, keyed by type.
	 * @param string $rFile
	 * @param int $rThreadType
	 * @param array $rImportArray The current (partially filled) array for the INSERT into streams.
	 * @param array $rCategoryIDs
	 * @param array $rBouquetIDs
	 * @param string|null $rLanguage
	 * @return array ['importArray' => array, 'categoryIDs' => array, 'bouquetIDs' => array]
	 */
	public static function buildMovieImportArray($rTMDB, $rMatch, array $rThreadData, array $rSettings, array $rWatchCategories, $rFile, $rThreadType, array $rImportArray, array $rCategoryIDs, array $rBouquetIDs, $rLanguage) {
		if ($rThreadData['duplicate_tmdb']) {
			$rUpgradeData = null;
		} else {
			$rUpgradeData = self::getMovie($rMatch->get('id'));
		}

		if ($rUpgradeData) {
			self::applyUpgrade($rUpgradeData, $rThreadData, $rFile, $rImportArray, $rThreadType, 'movie', function ($rUpgradeData, $rNewSource) use ($rMatch) {
				file_put_contents(WATCH_TMP_PATH . 'movie_' . $rMatch->get('id') . '.cache', json_encode(['id' => $rUpgradeData['id'], 'source' => $rNewSource]));
			});
		}
		$rMovie = $rTMDB->getMovie($rMatch->get('id'));
		$rMovieData = json_decode($rMovie->getJSON(), true);
		$rMovieData['trailer'] = $rMovie->getTrailer();
		$rThumb = !empty($rMovieData['poster_path']) ? 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $rMovieData['poster_path'] : '';
		$rBG = !empty($rMovieData['backdrop_path']) ? 'https://image.tmdb.org/t/p/w1280' . $rMovieData['backdrop_path'] : '';
		if ($rSettings['download_images']) {
			$rThumb = $rThumb !== '' ? ImageUtils::downloadImage($rThumb) : '';
			$rBG = $rBG !== '' ? ImageUtils::downloadImage($rBG) : '';
		}
		$rCredits = is_array($rMovieData['credits'] ?? null) ? $rMovieData['credits'] : [];
		$rCast = self::extractTopCast($rCredits);
		$rDirectors = self::extractTopDirectors($rCredits);
		$rCountry = '';
		if (isset($rMovieData['production_countries'][0]['name'])) {
			$rCountry = $rMovieData['production_countries'][0]['name'];
		}
		$rGenres = self::extractTopGenreNames($rMovieData['genres'], 3);
		$rSeconds = intval($rMovieData['runtime']) * 60;
		$rImportArray['stream_display_name'] = $rMovieData['title'];
		if (strlen($rMovieData['release_date']) > 0) {
			$rImportArray['year'] = intval(substr($rMovieData['release_date'], 0, 4));
		}
		$rImportArray['tmdb_id'] = ($rMovieData['id'] ?: null);
		$rImportArray['movie_properties'] = ['kinopoisk_url' => 'https://www.themoviedb.org/movie/' . $rMovieData['id'], 'tmdb_id' => $rMovieData['id'], 'name' => $rMovieData['title'], 'o_name' => $rMovieData['original_title'], 'cover_big' => $rThumb, 'movie_image' => $rThumb, 'release_date' => $rMovieData['release_date'], 'episode_run_time' => $rMovieData['runtime'], 'youtube_trailer' => $rMovieData['trailer'], 'director' => implode(', ', $rDirectors), 'actors' => implode(', ', $rCast), 'cast' => implode(', ', $rCast), 'description' => $rMovieData['overview'], 'plot' => $rMovieData['overview'], 'age' => '', 'mpaa_rating' => '', 'rating_count_kinopoisk' => 0, 'country' => $rCountry, 'genre' => implode(', ', $rGenres), 'backdrop_path' => $rBG !== '' ? [$rBG] : [], 'duration_secs' => $rSeconds, 'duration' => sprintf('%02d:%02d:%02d', $rSeconds / 3600, ($rSeconds / 60) % 60, $rSeconds % 60), 'video' => [], 'audio' => [], 'bitrate' => 0, 'rating' => $rMovieData['vote_average']];
		$rImportArray['rating'] = ($rImportArray['movie_properties']['rating'] ?: 0);
		self::applyCommonStreamSettings($rImportArray, $rThreadData);
		$rImportArray['tmdb_language'] = $rLanguage;
		if (!empty($rMovieData['genres']) && is_array($rMovieData['genres'])) {
			$rCategoryIDs = self::resolveGenreCategoryIDs($rMovieData['genres'], $rWatchCategories[1], $rThreadData['max_genres'], $rCategoryIDs);
		}
		if (count($rBouquetIDs) == 0) {
			$rBouquetIDs = self::resolveGenreBouquetIDs($rMovieData['genres'] ?? [], $rWatchCategories[1], $rThreadData['max_genres'], $rBouquetIDs);
		}
		return ['importArray' => $rImportArray, 'categoryIDs' => $rCategoryIDs, 'bouquetIDs' => $rBouquetIDs];
	}

	/**
	 * Build $rImportArray for an episode once a TMDB series match was found: checks
	 * whether an already-imported episode should be upgraded (may stop processing
	 * via applyUpgrade(), which throws VodItemImportHalt), creates/updates the series
	 * record under a file lock (one process per TMDB show id at a time), then fills
	 * in the episode title/movie_properties. May also stop processing by throwing
	 * VodItemImportHalt if no category could be resolved for a brand-new series (the
	 * lock is released before that throw).
	 *
	 * @param object $rTMDB
	 * @param object $rMatch The matched TMDB TVShow.
	 * @param array|null $rRelease The parserelease() result $rReleaseEpisode was read from: its `episode` says whether it is a range.
	 * @param array $rThreadData
	 * @param array $rSettings
	 * @param array $rWatchCategories watch_categories for both types, keyed by type.
	 * @param string $rFile
	 * @param int $rThreadType
	 * @param int $rTimeout How long to wait for another process's lock on this series (seconds).
	 * @param int|null $rReleaseSeason
	 * @param int|null $rReleaseEpisode
	 * @param array $rImportArray The current (partially filled) array for the INSERT into streams.
	 * @param array $rCategoryIDs
	 * @param array $rBouquetIDs
	 * @param string|null $rLanguage
	 * @param callable|null $rFetchTrailer (int $rTMDBID, ?string $rLanguage): string. Defaults to
	 *        self::getSeriesTrailer(), a real HTTP call to api.themoviedb.org with no other seam;
	 *        tests for the "brand-new series" branch inject a fake here instead.
	 * @return array ['importArray' => array, 'categoryIDs' => array, 'bouquetIDs' => array, 'series' => array|null]
	 */
	public static function buildSeriesImportArray($rTMDB, $rMatch, $rRelease, array $rThreadData, array $rSettings, array $rWatchCategories, $rFile, $rThreadType, $rTimeout, $rReleaseSeason, $rReleaseEpisode, array $rImportArray, array $rCategoryIDs, array $rBouquetIDs, $rLanguage, ?callable $rFetchTrailer = null) {
		if ($rFetchTrailer === null) {
			$rFetchTrailer = [self::class, 'getSeriesTrailer'];
		}
		$rShow = $rTMDB->getTVShow($rMatch->get('id'));
		if ($rThreadData['duplicate_tmdb']) {
			$rUpgradeData = null;
		} else {
			$rUpgradeData = self::getEpisode($rMatch->get('id'), $rReleaseSeason, $rReleaseEpisode);
		}
		if ($rUpgradeData) {
			self::applyUpgrade($rUpgradeData, $rThreadData, $rFile, $rImportArray, $rThreadType, 'episode', function ($rUpgradeData, $rNewSource) use ($rMatch, $rReleaseSeason, $rReleaseEpisode) {
				$rCacheData = json_decode(file_get_contents(WATCH_TMP_PATH . 'series_' . $rMatch->get('id') . '.cache'), true);
				$rCacheData[$rReleaseSeason . '_' . $rReleaseEpisode] = ['id' => $rUpgradeData['id'], 'source' => $rNewSource];
				file_put_contents(WATCH_TMP_PATH . 'series_' . $rMatch->get('id') . '.cache', json_encode($rCacheData));
			});
		}
		$rShowData = json_decode($rShow->getJSON(), true);
		$rSeries = null;
		if ($rShowData['id']) {
			$db = self::db();
			// Serialize workers importing the same show on an advisory lock. flock
			// alone is the mutex: the kernel releases it when the holder exits or is
			// killed, so there is no stale lock to time out and clear — and no unlink
			// of a file another worker is still holding (which would let two workers
			// update one series at once). 'c' opens without truncating an in-use lock;
			// the empty lock file is kept and reused, never removed. ($rTimeout is no
			// longer consulted: a crashed holder's lock is freed by the kernel.)
			$rFileLock = fopen(WATCH_TMP_PATH . 'lock_' . intval($rShowData['id']), 'c');
			while (!flock($rFileLock, LOCK_EX)) {
				usleep(100000);
			}
			$rSeasonData = [];
			foreach ($rShowData['seasons'] as $rSeason) {
				$rSeason['cover'] = 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $rSeason['poster_path'];
				if ($rSettings['download_images']) {
					$rSeason['cover'] = ImageUtils::downloadImage($rSeason['cover'], 2);
				}
				$rSeason['cover_big'] = $rSeason['cover'];
				unset($rSeason['poster_path']);
				$rSeasonData[] = $rSeason;
			}
			$rSeries = self::getSeriesByTMDB($rShowData['id']);
			if (!$rSeries) {
				$rSeriesArray = ['title' => $rShowData['name'], 'category_id' => [], 'episode_run_time' => 0, 'tmdb_id' => $rShowData['id'], 'cover' => '', 'genre' => '', 'plot' => $rShowData['overview'], 'cast' => '', 'rating' => $rShowData['vote_average'], 'director' => '', 'release_date' => $rShowData['first_air_date'], 'last_modified' => time(), 'seasons' => $rSeasonData, 'backdrop_path' => [], 'youtube_trailer' => '', 'year' => null];
				$rSeriesArray['youtube_trailer'] = $rFetchTrailer($rShowData['id'], (!empty($rThreadData['language']) ? $rThreadData['language'] : $rSettings['tmdb_language']));
				$rSeriesArray['cover'] = 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $rShowData['poster_path'];
				$rSeriesArray['cover_big'] = $rSeriesArray['cover'];
				$rSeriesArray['backdrop_path'] = ['https://image.tmdb.org/t/p/w1280' . $rShowData['backdrop_path']];
				if ($rSettings['download_images']) {
					$rSeriesArray['cover'] = ImageUtils::downloadImage($rSeriesArray['cover'], 2);
					$rSeriesArray['backdrop_path'] = [ImageUtils::downloadImage($rSeriesArray['backdrop_path'][0])];
				}
				$rCredits = is_array($rShowData['credits'] ?? null) ? $rShowData['credits'] : [];
				$rCast = self::extractTopCast($rCredits);
				$rSeriesArray['cast'] = implode(', ', $rCast);
				$rDirectors = self::extractTopDirectors($rCredits);
				$rSeriesArray['director'] = implode(', ', $rDirectors);
				$rGenres = self::extractTopGenreNames($rShowData['genres'], $rThreadData['max_genres']);
				if ($rShowData['first_air_date']) {
					$rSeriesArray['year'] = intval(substr($rShowData['first_air_date'], 0, 4));
				}
				$rSeriesArray['genre'] = implode(', ', $rGenres);
				$rSeriesArray['episode_run_time'] = intval($rShowData['episode_run_time'][0] ?? 0);
				$rCategoryIDs = self::resolveGenreCategoryIDs($rShowData['genres'], $rWatchCategories[2], $rThreadData['max_genres'], $rCategoryIDs);
				if (count($rCategoryIDs) == 0 && !empty($rThreadData['fb_category_id'])) {
					if (is_array($rThreadData['fb_category_id'])) {
						$rCategoryIDs = array_map('intval', $rThreadData['fb_category_id']);
					} else {
						$rCategoryIDs = [intval($rThreadData['fb_category_id'])];
					}
				}
				if (count($rBouquetIDs) == 0) {
					$rBouquetIDs = self::resolveGenreBouquetIDs($rShowData['genres'], $rWatchCategories[2], $rThreadData['max_genres'], $rBouquetIDs);
				}
				if (count($rBouquetIDs) == 0 && !empty($rThreadData['fb_bouquets'])) {
					if (is_array($rThreadData['fb_bouquets'])) {
						$rBouquetIDs = array_map('intval', $rThreadData['fb_bouquets']);
					} else {
						$rBouquetIDs = json_decode($rThreadData['fb_bouquets'], true);
					}
				}
				if (count($rCategoryIDs) != 0) {
					$rSeriesArray['tmdb_language'] = $rLanguage;
					$rSeriesArray['category_id'] = '[' . implode(',', array_map('intval', $rCategoryIDs)) . ']';
					$rPrepare = QueryHelper::prepareArray($rSeriesArray);
					$rQuery = 'INSERT INTO `streams_series`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';
					if ($db->query($rQuery, ...$rPrepare['data'])) {
						$rInsertID = $db->last_insert_id();
						$rSeries = self::getSerie($rInsertID);
						file_put_contents(WATCH_TMP_PATH . 'series_' . intval($rShowData['id']), json_encode($rSeries));
						foreach ($rBouquetIDs as $rBouquet) {
							self::addToBouquet('series', $rBouquet, $rInsertID, $rThreadData['import'], $rFile);
						}
					} else {
						$rSeries = null;
					}
				} else {
					flock($rFileLock, LOCK_UN);
					fclose($rFileLock);
					self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_CATEGORY);
					throw new VodItemImportHalt();
				}
			} else {
				$db->query('UPDATE `streams_series` SET `seasons` = ? WHERE `id` = ?;', json_encode($rSeasonData, JSON_UNESCAPED_UNICODE), $rSeries['id']);
				if (!file_exists(WATCH_TMP_PATH . 'series_' . intval($rShowData['id']))) {
					file_put_contents(WATCH_TMP_PATH . 'series_' . intval($rShowData['id']), json_encode($rSeries));
				}
			}
			flock($rFileLock, LOCK_UN);
			fclose($rFileLock);
			self::applyCommonStreamSettings($rImportArray, $rThreadData, false);
			if ($rReleaseSeason !== null && $rReleaseEpisode !== null) {
				if (is_array($rRelease['episode'] ?? null) && count($rRelease['episode']) == 2) {
					$rImportArray['stream_display_name'] = $rShowData['name'] . ' - S' . sprintf('%02d', intval($rReleaseSeason)) . 'E' . sprintf('%02d', $rRelease['episode'][0]) . '-' . sprintf('%02d', $rRelease['episode'][1]);
				} else {
					$rImportArray['stream_display_name'] = $rShowData['name'] . ' - S' . sprintf('%02d', intval($rReleaseSeason)) . 'E' . sprintf('%02d', $rReleaseEpisode);
				}
				// With the match by episode title on, the season is read through
				// its cache: the match fetched it, and so did the season's other files.
				$rEpisodes = !empty($rSettings['tmdb_episode_by_title'])
					? self::seasonEpisodes($rTMDB, $rShowData['id'], $rReleaseSeason, $rLanguage)
					: (json_decode($rTMDB->getSeason($rShowData['id'], intval($rReleaseSeason))->getJSON(), true)['episodes'] ?? []);
				foreach ($rEpisodes as $rEpisode) {
					if (intval($rEpisode['episode_number']) == $rReleaseEpisode) {
						$rImage = '';
						if (strlen($rEpisode['still_path'] ?? '') > 0) {
							$rImage = 'https://image.tmdb.org/t/p/w1280' . $rEpisode['still_path'];
							if ($rSettings['download_images']) {
								$rImage = ImageUtils::downloadImage($rImage, 5);
							}
						}
						if (strlen($rEpisode['name'] ?? '') > 0) {
							$rImportArray['stream_display_name'] .= ' - ' . $rEpisode['name'];
						}
						$rSeconds = intval($rShowData['episode_run_time'][0] ?? 0) * 60;
						$rImportArray['movie_properties'] = ['tmdb_id' => $rEpisode['id'], 'release_date' => $rEpisode['air_date'], 'plot' => $rEpisode['overview'], 'duration_secs' => $rSeconds, 'duration' => sprintf('%02d:%02d:%02d', $rSeconds / 3600, ($rSeconds / 60) % 60, $rSeconds % 60), 'movie_image' => $rImage, 'video' => [], 'audio' => [], 'bitrate' => 0, 'rating' => $rEpisode['vote_average'], 'season' => $rReleaseSeason];
						if (strlen($rImportArray['movie_properties']['movie_image']) == 0) {
							unset($rImportArray['movie_properties']['movie_image']);
						}
					}
				}
				if (strlen($rImportArray['stream_display_name']) == 0) {
					$rImportArray['stream_display_name'] = 'No Episode Title';
				}
			}
		}
		return ['importArray' => $rImportArray, 'categoryIDs' => $rCategoryIDs, 'bouquetIDs' => $rBouquetIDs, 'series' => $rSeries];
	}

	/**
	 * Resolve fallback category/bouquets (when genre resolution came up empty) and
	 * write the final row into `streams` (+ streams_servers, bouquets/streams_episodes,
	 * auto_encode, result event). Always throws VodItemImportHalt on every path, once the
	 * outcome has already been logged via reportResult() — there's no "return to
	 * run()" path after this call, same as applyUpgrade().
	 *
	 * @param array $rThreadData
	 * @param int $rThreadType
	 * @param string $rFile
	 * @param object|null $rMatch The matched TMDB result (for the movie cache), or null.
	 * @param array|null $rSeries The series record (for series_no/streams_episodes), or null.
	 * @param int|null $rReleaseSeason
	 * @param int|null $rReleaseEpisode
	 * @param array $rImportArray
	 * @param array $rCategoryIDs
	 * @param array $rBouquetIDs
	 * @return never
	 */
	public static function persistImport($rThreadData, $rThreadType, $rFile, $rMatch, $rSeries, $rReleaseSeason, $rReleaseEpisode, array $rImportArray, array $rCategoryIDs, array $rBouquetIDs) {
		$db = self::db();
		if ($rThreadData['type'] == 'movie') {
			if (count($rCategoryIDs) == 0 && !empty($rThreadData['fb_category_id'])) {
				if (is_array($rThreadData['fb_category_id'])) {
					$rCategoryIDs = array_map('intval', $rThreadData['fb_category_id']);
				} else {
					$rCategoryIDs = [intval($rThreadData['fb_category_id'])];
				}
			}
			if (count($rBouquetIDs) == 0 && !empty($rThreadData['fb_bouquets'])) {
				if (is_array($rThreadData['fb_bouquets'])) {
					$rBouquetIDs = array_map('intval', $rThreadData['fb_bouquets']);
				} else {
					$rBouquetIDs = json_decode($rThreadData['fb_bouquets'], true);
				}
			}
			$rImportArray['category_id'] = '[' . implode(',', array_map('intval', $rCategoryIDs)) . ']';
			if (count($rCategoryIDs) == 0) {
				self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_CATEGORY);
				throw new VodItemImportHalt();
			}
		} else {
			if ($rSeries) {
				self::haltOnDuplicateEpisode($rThreadData, $rThreadType, $rFile, $rMatch, $rSeries, $rReleaseSeason, $rReleaseEpisode);
				$rImportArray['series_no'] = $rSeries['id'];
			} else {
				self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_MATCH);
				throw new VodItemImportHalt();
			}
		}
		if (empty($rThreadData['subtitles']) || !empty($rThreadData['download_subtitles'])) {
			$rIdentity = $rMatch || $rSeries ? [
				'tmdb_id' => $rMatch ? (int) $rMatch->get('id') : ((int) ($rSeries['tmdb_id'] ?? 0) ?: null),
				'title' => $rMatch ? (string) $rMatch->get($rThreadData['type'] === 'movie' ? 'title' : 'name') : (string) ($rSeries['title'] ?? ''),
				'imdb_id' => null,
				'year' => $rMatch ? ((int) substr((string) $rMatch->get($rThreadData['type'] === 'movie' ? 'release_date' : 'first_air_date'), 0, 4) ?: null) : ((int) ($rSeries['year'] ?? 0) ?: null),
				'season' => $rReleaseSeason,
				'episode' => $rReleaseEpisode,
			] : null;
			$rSidecars = SubtitleDownloader::forImport($rThreadData, SettingsManager::getAll(), $rIdentity);
			$rThreadData['subtitles'] = $rSidecars ?: ($rThreadData['subtitles'] ?? []);
		}
		if ($rThreadData['subtitles']) {
			$rImportArray['movie_subtitles'] = $rThreadData['subtitles'];
		}
		$rImportArray['added'] = time();
		if (!empty($rThreadData['source_hash'])) {
			$rImportArray['import_source_hash'] = $rThreadData['source_hash'];
		}
		$rPrepare = QueryHelper::prepareArray($rImportArray);
		$rQuery = 'INSERT INTO `streams`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';
		try {
			$rInserted = $db->query($rQuery, ...$rPrepare['data']);
		} catch (\Throwable $rError) {
			if (empty($rThreadData['source_hash']) || self::sourceStream($rThreadData) === 0) {
				throw $rError;
			}
			$rInserted = false;
		}
		if ($rInserted) {
			$rInsertID = $db->last_insert_id();
			if ($rThreadData['import']) {
				foreach ($rThreadData['servers'] as $rServerID) {
					$db->query('INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`) VALUES(?, ?, NULL);', $rInsertID, $rServerID);
				}
			} else {
				$db->query('INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`) VALUES(?, ?, NULL);', $rInsertID, SERVER_ID);
			}
			if ($rThreadData['type'] == 'movie') {
				if ($rMatch && !$rThreadData['import']) {
					file_put_contents(WATCH_TMP_PATH . 'movie_' . $rMatch->get('id') . '.cache', json_encode(['id' => $rInsertID, 'source' => 's:' . SERVER_ID . ':' . $rFile]));
				}
				foreach ($rBouquetIDs as $rBouquet) {
					self::addToBouquet('movie', $rBouquet, $rInsertID, $rThreadData['import'], $rFile);
				}
			} else {
				$db->query('INSERT INTO `streams_episodes`(`season_num`, `series_id`, `stream_id`, `episode_num`) VALUES(?, ?, ?, ?);', $rReleaseSeason, $rSeries['id'], $rInsertID, $rReleaseEpisode);
			}
			EventDispatcher::dispatch(new StreamsChangedEvent([(int) $rInsertID]));
			if ($rThreadData['auto_encode']) {
				if ($rThreadData['import']) {
					foreach ($rThreadData['servers'] as $rServerID) {
						StreamProcess::queueMovie($rInsertID, $rServerID);
					}
				} else {
					StreamProcess::queueMovie($rInsertID);
				}
			}
			echo 'Success!' . "\n";
			self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_IMPORTED, $rInsertID);
			throw new VodItemImportHalt();
		} else {
			if (!empty($rThreadData['source_hash']) && ($rExisting = self::sourceStream($rThreadData)) > 0) {
				self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_DUPLICATE, $rExisting);
				throw new VodItemImportHalt();
			}
			echo 'Insert failed!' . "\n";
			self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_INSERT_FAILED);
			throw new VodItemImportHalt();
		}
	}

	private static function sourceStream(array $rData): int {
		if (!preg_match('/^[a-f0-9]{64}$/D', (string) ($rData['source_hash'] ?? ''))) {
			throw new \InvalidArgumentException('Invalid source identity');
		}
		$db = self::db();
		$db->query('SELECT `id` FROM `streams` WHERE `type` = ? AND `import_source_hash` = ? LIMIT 1;', $rData['type'] === 'movie' ? 2 : 5, $rData['source_hash']);
		return (int) $db->get_col();
	}

	/**
	 * Queue a manual import: write one payload per line to a batch file and
	 * start a single `vod_import_batch` process that works through it, so a
	 * playlist of tens of thousands of items neither spawns that many
	 * processes at once nor holds the web request.
	 *
	 * @param array[]       $rItems Thread data, one per file.
	 * @param callable|null $rStart Starts the batch process for the file (tests pass a fake).
	 * @return bool Whether the batch was written and started.
	 */
	public static function queueBatch(array $rItems, ?callable $rStart = null) {
		if ($rItems === []) {
			return false;
		}
		$rFile = WATCH_TMP_PATH . 'import_' . bin2hex(random_bytes(8)) . '.jsonl';
		$rHandle = fopen($rFile, 'w');
		if ($rHandle === false) {
			return false;
		}
		foreach ($rItems as $rItem) {
			fwrite($rHandle, json_encode($rItem, JSON_UNESCAPED_UNICODE) . "\n");
		}
		fclose($rHandle);
		($rStart ?? static function (string $rFile): void {
			// The node's own PHP_BIN and console.php; the batch file is ours, escapeshellarg()'d.
			// nosemgrep: php.lang.security.exec-use.exec-use
			shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php vod_import_batch ' . escapeshellarg($rFile) . ' > /dev/null 2>&1 &');
		})($rFile);
		return true;
	}

	/**
	 * How many files are imported at once (Settings → VOD Import), for the
	 * Movies/Series import and the watch module's scans alike.
	 *
	 * @return int
	 */
	public static function importThreads() {
		return max(1, intval(SettingsManager::getAll()['thread_count'] ?? 0) ?: 4);
	}

	/**
	 * Import every payload of a batch file, `thread_count` files at a time,
	 * then delete the file.
	 *
	 * @param string $rFile         A batch file queueBatch() wrote.
	 * @param int    $rItemTimeout  Seconds one file may take.
	 * @return int How many files were started.
	 */
	public static function runBatch(string $rFile, int $rItemTimeout = 300) {
		$rStarted = Multithread::pool(self::batchCommands($rFile, $rItemTimeout), self::importThreads());
		@unlink($rFile);
		return $rStarted;
	}

	/**
	 * The `vod_import_item` command for each line of a batch file, read lazily.
	 *
	 * @param string $rFile
	 * @param int    $rItemTimeout
	 * @return \Generator<string>
	 */
	public static function batchCommands(string $rFile, int $rItemTimeout) {
		$rHandle = @fopen($rFile, 'r');
		if ($rHandle === false) {
			return;
		}
		while (($rLine = fgets($rHandle)) !== false) {
			$rLine = trim($rLine);
			if ($rLine !== '') {
				$rItem = json_decode($rLine, true);
				$rTimeout = !empty($rItem['download']) ? max($rItemTimeout, VodDownload::TIMEOUT + 180) : $rItemTimeout;
				yield '/usr/bin/timeout ' . $rTimeout . ' ' . PHP_BIN . ' ' . MAIN_HOME . 'console.php vod_import_item ' . escapeshellarg(base64_encode($rLine));
			}
		}
		fclose($rHandle);
	}

	/**
	 * Import the file a `vod_import_item` payload (base64-encoded JSON thread
	 * data) describes.
	 *
	 * @param string $rPayload
	 * @param int    $rTimeout
	 * @return void
	 */
	public static function runPayload(string $rPayload, int $rTimeout = 60) {
		$rThreadData = json_decode((string) base64_decode(trim($rPayload), true), true);
		if (!is_array($rThreadData)) {
			echo "vod_import_item: payload must be base64-encoded JSON object\n";
			return;
		}
		self::run($rThreadData, $rTimeout);
	}

	/**
	 * Import one file described by $rThreadData; the outcome is dispatched as a
	 * VodImportResultEvent.
	 *
	 * @param array|null  $rThreadData
	 * @param int         $rTimeout How long to wait for another process's series lock (seconds).
	 * @param object|null $rTMDB    TMDB client; built from the settings when null (tests pass a fake).
	 */
	public static function run($rThreadData = null, $rTimeout = 60, $rTMDB = null) {
		if (!is_array($rThreadData)) {
			echo "vod_import_item: invalid thread data\n";
			return;
		}
		// Leave time to persist the import before the worker's external timeout.
		$rThreadData['subtitle_deadline'] = microtime(true) + max(0, $rTimeout - 5);

		$rThreadData['file'] = strval($rThreadData['file'] ?? '');
		$rThreadData['directory'] = strval($rThreadData['directory'] ?? '');
		$rThreadData['import'] = !empty($rThreadData['import']);
		$rThreadData['type'] = strval($rThreadData['type'] ?? '');
		$rThreadData['extract_metadata'] = !empty($rThreadData['extract_metadata']);
		$rThreadData['ffprobe_input'] = !empty($rThreadData['ffprobe_input']);
		$rThreadData['fallback_parser'] = !empty($rThreadData['fallback_parser']);
		$rThreadData['fallback_title'] = !empty($rThreadData['fallback_title']);
		$rThreadData['disable_tmdb'] = !empty($rThreadData['disable_tmdb']);
		$rThreadData['ignore_no_match'] = !empty($rThreadData['ignore_no_match']);
		$rThreadData['alternative_titles'] = !empty($rThreadData['alternative_titles']);

		if (!empty($rThreadData['source_hash'])) {
			$rExisting = self::sourceStream($rThreadData);
			if ($rExisting > 0) {
				self::reportResult($rThreadData, $rThreadData['type'] === 'movie' ? 1 : 2, $rThreadData['file'], VodImportResultEvent::STATUS_DUPLICATE, $rExisting);
				return;
			}
		}
		if ($rThreadData['import'] && !empty($rThreadData['download'])) {
			$rLocalSource = VodDownload::receive($rThreadData);
			if ($rLocalSource === null) {
				self::reportResult($rThreadData, $rThreadData['type'] === 'movie' ? 1 : 2, $rThreadData['file'], VodImportResultEvent::STATUS_BROKEN_FILE);
				return;
			}
			$rThreadData['file'] = $rLocalSource;
			set_time_limit($rTimeout);
		}
		$rSettings = SettingsManager::getAll();

		if (($rThreadData['file'] === '') || (!$rThreadData['import'] && $rThreadData['directory'] === '')) {
			echo "vod_import_item: missing file or directory\n";
			return;
		}

		if (!in_array($rThreadData['type'], ['movie', 'series'], true)) {
			echo "vod_import_item: unsupported type\n";
			return;
		}

		if (strpos($rThreadData['file'], $rThreadData['directory']) === 0 || $rThreadData['import']) {
			// The genre mapping is core's: a payload carries it only to pin it.
			$rWatchCategories = is_array($rThreadData['watch_categories'] ?? null)
				? $rThreadData['watch_categories']
				: [1 => CategoryService::getGenreMap(1), 2 => CategoryService::getGenreMap(2)];
			if (!isset($rWatchCategories[1]) || !is_array($rWatchCategories[1])) {
				$rWatchCategories[1] = [];
			}
			if (!isset($rWatchCategories[2]) || !is_array($rWatchCategories[2])) {
				$rWatchCategories[2] = [];
			}
			$rLanguage = !empty($rThreadData['language']) ? (string) $rThreadData['language'] : null;
			$rReleaseSeason = null;
			$rReleaseEpisode = null;
			$rEpisodeRelease = null;
			$rYear = null;

			$rTMDB ??= TmdbApiService::createClient((string) ($rSettings['tmdb_api_key'] ?? ''), $rLanguage);
			if ($rThreadData['type'] != 'movie') {
				$rThreadData['extract_metadata'] = false;
			}
			$rImportArray = QueryHelper::verifyPostTable('streams');
			if (!is_array($rImportArray)) {
				echo "vod_import_item: failed to prepare import schema\n";
				return;
			}
			$rImportArray['type'] = ['movie' => 2, 'series' => 5][$rThreadData['type']];
			$rThreadType = ['movie' => 1, 'series' => 2][$rThreadData['type']];
			$rFile = $rThreadData['file'];
			if ($rThreadData['import']) {
				$rImportArray['stream_source'] = json_encode([$rFile], JSON_UNESCAPED_UNICODE);
			} else {
				$rImportArray['stream_source'] = json_encode(['s:' . SERVER_ID . ':' . $rFile], JSON_UNESCAPED_UNICODE);
			}
			if ($rThreadData['target_container'] != 'auto' && $rThreadData['target_container']) {
				$rImportArray['target_container'] = $rThreadData['target_container'];
			} else {
				$rImportArray['target_container'] = pathinfo(explode('?', $rFile)[0])['extension'];
			}
			if (empty($rImportArray['target_container'])) {
				$rImportArray['target_container'] = 'mp4';
			}
			$rSourceData = null;
			if ($rThreadData['ffprobe_input'] || $rThreadData['extract_metadata']) {
				$rSourceData = self::checksource($rFile);
			}
			if (!$rThreadData['ffprobe_input'] || isset($rSourceData['streams'])) {
				$rMatch = $rPaths = null;
				$rMetaMatch = false;
				$rTriedTitles = [];
				if ($rThreadData['extract_metadata'] && isset($rSourceData['format']) && !empty($rSourceData['tags']['title'])) {
					if (!empty($rSourceData['tags']['date'])) {
						$rYear = (intval(explode('-', $rSourceData['tags']['date'])[0]));
					}
					$rPaths = [$rSourceData['tags']['title']];
					$rMetaMatch = true;
				}
				if (!$rPaths) {
					if ($rThreadData['fallback_title']) {
						$rPaths = [pathinfo($rFile)['filename'], self::fallbackFolderName($rFile)];
					} else {
						$rPaths = [pathinfo($rFile)['filename']];
					}
					$rMetaMatch = false;
				}
				foreach ($rPaths as $rIndex => $rFilename) {
					// An import is matched on its title (an M3U entry's: its URL names
					// nothing). The fallback, its folder's name, is tried as it is.
					if ($rIndex === 0 && $rThreadData['import']) {
						$rFilename = $rThreadData['title'];
					}
					echo 'Scanning: ' . $rFilename . "\n";
					$rTitle = null;
					$rAltTitle = null;
					if ($rThreadData['fallback_parser'] && !$rThreadData['disable_tmdb'] && !$rMetaMatch) {
						$rParseTypes = [$rSettings['parse_type'], ($rSettings['parse_type'] == 'guessit' ? 'ptn' : 'guessit')];
					} else {
						$rParseTypes = [$rSettings['parse_type']];
					}
					foreach ($rParseTypes as $rParseType) {
						if ($rThreadData['disable_tmdb'] || $rMetaMatch) {
						} else {
							$rRelease = self::parserelease($rFilename, $rParseType);
							$rTitle = self::releaseTitle($rRelease);
							if (isset($rRelease['group'])) {
								$rAltTitle = $rTitle . '-' . $rRelease['group'];
							} else {
								if (isset($rRelease['alternative_title'])) {
									$rAltTitle = $rTitle . ' - ' . $rRelease['alternative_title'];
								}
							}
							if (isset($rRelease['year'])) {
								if (!$rYear) {
									$rYear = intval($rRelease['year']);
								}
							}

							if ($rThreadData['type'] != 'movie') {
								if ($rReleaseSeason == null && isset($rRelease['season'])) {
									$rReleaseSeason = $rRelease['season'];
								}
								if ($rReleaseEpisode == null && isset($rRelease['episode'])) {
									// The name the episode is read from says whether it is a
									// range too: not a name parsed after it (the folder's).
									$rEpisodeRelease = $rRelease;
									if (is_array($rRelease['episode'])) {
										$rReleaseEpisode = $rRelease['episode'][0];
									} else {
										$rReleaseEpisode = $rRelease['episode'];
									}
								}
							}
						}
						if (!($rThreadData['type'] == 'series' && ($rReleaseSeason === null || $rReleaseEpisode === null))) {
							if (!$rTitle) {
								$rTitle = $rFilename;
							}
							echo 'Title: ' . $rTitle . "\n";
							$rTriedTitles[] = $rTitle;
							if (!$rThreadData['disable_tmdb']) {
								$rFoundMatch = self::findTmdbMatch($rTMDB, $rThreadData, $rSettings, $rTitle, $rAltTitle, $rYear);
								if ($rFoundMatch === false) {
									self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_MATCH);
									return;
								}
								if ($rFoundMatch) {
									$rMatch = $rFoundMatch;
								}
							}
							if ($rMatch) {
								break 2;
							}
						} else {
							// No episode number in the name. With its season known, the
							// episode may be found by its title among that TMDb season's
							// (Settings → VOD Import, off by default); never among the
							// specials (season 0). The season is the name's own: one the
							// name does not give is not guessed.
							if (!empty($rSettings['tmdb_episode_by_title']) && !$rThreadData['disable_tmdb'] && isset($rRelease) && $rTitle && is_int($rReleaseSeason) && $rReleaseSeason > 0 && $rReleaseEpisode === null) {
								$rEpisodeTitle = self::releaseEpisodeTitle($rRelease, $rFilename, $rReleaseSeason);
								$rShow = $rEpisodeTitle !== null ? self::findTmdbMatch($rTMDB, $rThreadData, $rSettings, $rTitle, $rAltTitle, $rYear) : null;
								if ($rShow === false) {
									self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_MATCH);
									return;
								}
								if ($rShow) {
									$rEpisodeTitles = array_column(self::seasonEpisodes($rTMDB, $rShow->get('id'), $rReleaseSeason, $rLanguage), 'name', 'episode_number');
									$rReleaseEpisode = self::matchEpisodeByTitle($rEpisodeTitle, $rEpisodeTitles, $rScore);
									if ($rReleaseEpisode !== null) {
										// The import's output is discarded and its result has no field
										// for this, so the episode itself says how it was numbered (Notes).
										$rImportArray['notes'] = sprintf('Episode number matched by TMDb title: "%s" (%d%%)', $rEpisodeTitles[$rReleaseEpisode], $rScore);
										echo 'Matched by title: ' . $rFile . ' => S' . sprintf('%02d', $rReleaseSeason) . 'E' . sprintf('%02d', $rReleaseEpisode) . ' "' . $rEpisodeTitles[$rReleaseEpisode] . '" (' . intval($rScore) . '%)' . "\n";
										// A number found by title adds an episode, it never replaces the
										// file of one already imported: that takes a number the name gives.
										$rThreadData['auto_upgrade'] = false;
										$rMatch = $rShow;
										break 2;
									}
								}
							}
							self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_MATCH);
							return;
						}
					}
				}
				$rSeries = self::localSeriesFor($rMatch, $rThreadData, $rTriedTitles, $rYear, $rReleaseSeason, $rReleaseEpisode);
				if (!$rMatch && !$rSeries && !$rThreadData['ignore_no_match']) {
					echo 'No match!' . "\n";
					self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_NO_MATCH);
					return;
				}
				$rBouquetIDs = [];
				$rCategoryIDs = [];
				if (!empty($rThreadData['category_id'])) {
					if (is_array($rThreadData['category_id'])) {
						$rCategoryIDs = array_map('intval', $rThreadData['category_id']);
					} else {
						$rCategoryIDs = [intval($rThreadData['category_id'])];
					}
				}
				if (!empty($rThreadData['bouquets'])) {
					if (is_array($rThreadData['bouquets'])) {
						$rBouquetIDs = array_map('intval', $rThreadData['bouquets']);
					} else {
						$rBouquetIDs = json_decode($rThreadData['bouquets'], true);
					}
				}
				try {
					if ($rMatch) {
						if ($rThreadData['type'] == 'movie') {
							$rBuilt = self::buildMovieImportArray($rTMDB, $rMatch, $rThreadData, $rSettings, $rWatchCategories, $rFile, $rThreadType, $rImportArray, $rCategoryIDs, $rBouquetIDs, $rLanguage);
							$rImportArray = $rBuilt['importArray'];
							$rCategoryIDs = $rBuilt['categoryIDs'];
							$rBouquetIDs = $rBuilt['bouquetIDs'];
						} else {
							$rBuilt = self::buildSeriesImportArray($rTMDB, $rMatch, $rEpisodeRelease ?? $rRelease ?? null, $rThreadData, $rSettings, $rWatchCategories, $rFile, $rThreadType, $rTimeout, $rReleaseSeason, $rReleaseEpisode, $rImportArray, $rCategoryIDs, $rBouquetIDs, $rLanguage);
							$rImportArray = $rBuilt['importArray'];
							$rCategoryIDs = $rBuilt['categoryIDs'];
							$rBouquetIDs = $rBuilt['bouquetIDs'];
							$rSeries = $rBuilt['series'];
						}
					} else {
						if ($rThreadData['type'] == 'movie') {
							$rImportArray['stream_display_name'] = $rTitle;
							if ($rYear) {
								$rImportArray['year'] = $rYear;
							}
						} else {
							if ($rReleaseSeason !== null && $rReleaseEpisode !== null) {
								$rImportArray['stream_display_name'] = ($rSeries['title'] ?? $rTitle) . ' - S' . sprintf('%02d', intval($rReleaseSeason)) . 'E' . sprintf('%02d', $rReleaseEpisode);
							}
						}
						self::applyCommonStreamSettings($rImportArray, $rThreadData);
						$rImportArray['tmdb_language'] = $rLanguage;
					}
					self::persistImport($rThreadData, $rThreadType, $rFile, $rMatch, $rSeries ?? null, $rReleaseSeason, $rReleaseEpisode, $rImportArray, $rCategoryIDs, $rBouquetIDs);
				} catch (VodItemImportHalt) {
					// applyUpgrade()/buildSeriesImportArray()/persistImport() already
					// logged the outcome via reportResult() before throwing — this
					// mirrors the exit() they used to call (vod_import_item always runs
					// as its own process, so returning here ends it the same way).
					return;
				}
			} else {
				echo 'File is broken!' . "\n";
				self::reportResult($rThreadData, $rThreadType, $rFile, VodImportResultEvent::STATUS_BROKEN_FILE);
				return;
			}
		} else {
			echo 'Incorrect root directory!';
			return;
		}
	}
}

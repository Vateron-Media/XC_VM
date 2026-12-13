<?php

namespace XcVm\Domain\Vod\Subtitles;

use XcVm\Domain\Vod\Http\VodProviderHttp;
use XcVm\Domain\Vod\Import\VodImportOptions;

/** Site-specific requests and the optional local Subliminal command. */
final class SubtitleProviders {
	/** Language codes => Titlovi.com language slug. */
	private const TITLOVI_LANG_MAP = [
		'bs' => 'bosanski',
		'en' => 'english',
		'hr' => 'hrvatski',
		'mk' => 'makedonski',
		'sh' => 'srpski',
		'sl' => 'slovenski',
		'sr' => 'srpski',
	];

	/**
	 * Optional binary runner override for unit tests (used for subliminal CLI).
	 * Signature: fn(string $command): int
	 *
	 * @var callable|null
	 */
	private static $commandRunner = null;

	/** Set a custom command runner (pass null to restore exec()). */
	public static function useCommandRunner(?callable $rRunner): void {
		self::$commandRunner = $rRunner;
	}

	/**
	 * Dispatch to a single subtitle site downloader.
	 *
	 * @param array<string, mixed> $rInfo
	 * @param array<string, mixed> $rModuleSettings
	 * @return string|null Saved subtitle file path on success.
	 */
	public static function download(
		string $rProvider,
		string $rFile,
		string $rDest,
		string $rLang,
		array $rInfo,
		?string $rHash,
		array $rModuleSettings
	): ?string {
		switch ($rProvider) {
			case 'opensubtitles':
				return self::downloadFromOpenSubtitles($rDest, $rLang, $rInfo, $rHash, $rModuleSettings);
			case 'subdl':
				return self::downloadFromSubdl($rDest, $rLang, $rInfo, $rModuleSettings);
			case 'podnapisi':
				return self::downloadFromPodnapisi($rDest, $rLang, $rInfo);
			case 'yifysubtitles':
				return self::downloadFromYifySubtitles($rDest, $rLang, $rInfo);
			case 'subsource':
				return self::downloadFromSubsource($rDest, $rLang, $rInfo);
			case 'titlovi':
				return self::downloadFromTitlovi($rDest, $rLang, $rInfo, $rModuleSettings);
			case 'subdivx':
				return self::downloadFromSubdivx($rDest, $rLang, $rInfo);
			case 'subliminal':
				return self::downloadFromSubliminal($rFile, $rLang);
			default:
				return null;
		}
	}

	/**
	 * Provider 1: OpenSubtitles (REST API v1 when API key provided, else legacy REST API).
	 *
	 * @param array<string, mixed> $rInfo
	 * @param array<string, mixed> $rModuleSettings
	 */
	private static function downloadFromOpenSubtitles(string $rDest, string $rLang, array $rInfo, ?string $rHash, array $rModuleSettings): ?string {
		$rApiKey = trim((string) ($rModuleSettings['opensubtitles_api_key'] ?? ''));

		if ($rApiKey !== '') {
			$rParams = [
				'languages' => strtolower($rLang),
			];
			if (!empty($rInfo['imdb_id'])) {
				$rParams['imdb_id'] = ltrim($rInfo['imdb_id'], 't');
			} elseif (!empty($rInfo['tmdb_id'])) {
				$rParams['tmdb_id'] = (string) $rInfo['tmdb_id'];
			} else {
				$rParams['query'] = $rInfo['title'];
			}
			if ($rHash !== null) {
				$rParams['moviehash'] = $rHash;
			}
			if ($rInfo['type'] === 'series' && $rInfo['season'] !== null && $rInfo['episode'] !== null) {
				$rParams['season_number'] = (string) $rInfo['season'];
				$rParams['episode_number'] = (string) $rInfo['episode'];
			}

			$rHeaders = [
				'Api-Key: ' . $rApiKey,
				'Accept: application/json',
				'User-Agent: XC_VM_Watchfolder v1.1.6',
			];
			$rSearch = VodProviderHttp::request('GET', 'https://api.opensubtitles.com/api/v1/subtitles?' . http_build_query($rParams), $rHeaders);
			if ($rSearch['status'] === 200) {
				$rJson = json_decode($rSearch['body'], true);
				$rFileId = $rJson['data'][0]['attributes']['files'][0]['file_id'] ?? null;
				if ($rFileId) {
					$rDlHeaders = array_merge($rHeaders, ['Content-Type: application/json']);
					$rDlResp = VodProviderHttp::request('POST', 'https://api.opensubtitles.com/api/v1/download', $rDlHeaders, json_encode(['file_id' => intval($rFileId)]));
					if ($rDlResp['status'] === 200) {
						$rDlJson = json_decode($rDlResp['body'], true);
						$rLink = (string) ($rDlJson['link'] ?? '');
						if ($rLink !== '') {
							$rSubResp = VodProviderHttp::request('GET', $rLink, ['User-Agent: XC_VM_Watchfolder v1.1.6']);
							if ($rSubResp['status'] === 200 && SubtitleFile::save($rSubResp['body'], $rDest, $rLang, $rInfo)) {
								return $rDest;
							}
						}
					}
				}
			}
			return null;
		}

		// Legacy OpenSubtitles REST search (keyless fallback).
		$rSegments = [];
		if ($rInfo['type'] === 'series' && $rInfo['episode'] !== null) {
			$rSegments[] = 'episode-' . intval($rInfo['episode']);
		}
		if (!empty($rInfo['imdb_id'])) {
			$rSegments[] = 'imdbid-' . preg_replace('/[^0-9]/', '', $rInfo['imdb_id']);
		} else {
			$rSegments[] = 'query-' . rawurlencode(strtolower($rInfo['title']));
		}
		if ($rInfo['type'] === 'series' && $rInfo['season'] !== null) {
			$rSegments[] = 'season-' . intval($rInfo['season']);
		}
		$rSegments[] = 'sublanguageid-' . rawurlencode(VodImportOptions::toIso6392($rLang));
		sort($rSegments);

		$rUrl = 'https://rest.opensubtitles.org/search/' . implode('/', $rSegments);
		$rResp = VodProviderHttp::request('GET', $rUrl, ['X-User-Agent: TemporaryUserAgent']);
		if ($rResp['status'] !== 200) {
			return null;
		}
		$rItems = json_decode($rResp['body'], true);
		if (!is_array($rItems) || count($rItems) === 0) {
			return null;
		}
		foreach ($rItems as $rItem) {
			$rLink = (string) ($rItem['SubDownloadLink'] ?? '');
			if ($rLink === '') {
				continue;
			}
			$rSubResp = VodProviderHttp::request('GET', $rLink, ['X-User-Agent: TemporaryUserAgent']);
			if ($rSubResp['status'] === 200 && SubtitleFile::save($rSubResp['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 2: SubDL API v1.
	 *
	 * @param array<string, mixed> $rInfo
	 * @param array<string, mixed> $rModuleSettings
	 */
	private static function downloadFromSubdl(string $rDest, string $rLang, array $rInfo, array $rModuleSettings): ?string {
		$rApiKey = trim((string) ($rModuleSettings['subdl_api_key'] ?? ''));
		if ($rApiKey === '') {
			return null;
		}
		$rParams = [
			'api_key'   => $rApiKey,
			'languages' => strtoupper(VodImportOptions::baseLanguage($rLang)),
			'type'      => $rInfo['type'] === 'series' ? 'tv' : 'movie',
			'subs_per_page' => '10',
		];
		if (!empty($rInfo['imdb_id'])) {
			$rParams['imdb_id'] = $rInfo['imdb_id'];
		} elseif (!empty($rInfo['tmdb_id'])) {
			$rParams['tmdb_id'] = (string) $rInfo['tmdb_id'];
		} else {
			$rParams['film_name'] = $rInfo['title'];
			if ($rInfo['year'] !== null) {
				$rParams['year'] = (string) $rInfo['year'];
			}
		}
		if ($rInfo['type'] === 'series' && $rInfo['season'] !== null) {
			$rParams['season_number'] = (string) $rInfo['season'];
		}
		if ($rInfo['type'] === 'series' && $rInfo['episode'] !== null) {
			$rParams['episode_number'] = (string) $rInfo['episode'];
		}

		$rResp = VodProviderHttp::request('GET', 'https://api.subdl.com/api/v1/subtitles?' . http_build_query($rParams), ['Accept: application/json']);
		if ($rResp['status'] !== 200) {
			return null;
		}
		$rJson = json_decode($rResp['body'], true);
		$rSubs = is_array($rJson) && !empty($rJson['status']) && is_array($rJson['subtitles'] ?? null) ? $rJson['subtitles'] : [];
		foreach ($rSubs as $rSub) {
			$rSubUrl = (string) ($rSub['url'] ?? '');
			if ($rSubUrl === '') {
				continue;
			}
			$rFullUrl = str_starts_with($rSubUrl, 'http') ? $rSubUrl : 'https://dl.subdl.com' . (str_starts_with($rSubUrl, '/') ? '' : '/') . $rSubUrl;
			$rDl = VodProviderHttp::request('GET', $rFullUrl);
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 3: Podnapisi.net (free XML search + ZIP download).
	 *
	 * @param array<string, mixed> $rInfo
	 */
	private static function downloadFromPodnapisi(string $rDest, string $rLang, array $rInfo): ?string {
		$rParams = [
			'sXML' => '1',
			'sK'   => $rInfo['title'],
			'sL'   => VodImportOptions::baseLanguage($rLang),
		];
		if ($rInfo['year'] !== null) {
			$rParams['sY'] = (string) $rInfo['year'];
		}
		if ($rInfo['type'] === 'series') {
			if ($rInfo['season'] !== null) {
				$rParams['sTS'] = (string) $rInfo['season'];
			}
			if ($rInfo['episode'] !== null) {
				$rParams['sTE'] = (string) $rInfo['episode'];
			}
		}

		$rResp = VodProviderHttp::request('GET', 'https://www.podnapisi.net/subtitles/search/old?' . http_build_query($rParams));
		if ($rResp['status'] !== 200 || trim($rResp['body']) === '') {
			return null;
		}

		if (preg_match_all('/<pid>([A-Za-z0-9_-]+)<\/pid>/', $rResp['body'], $rMatches) < 1) {
			return null;
		}

		foreach (array_slice($rMatches[1], 0, 3) as $rPid) {
			$rDl = VodProviderHttp::request('GET', 'https://www.podnapisi.net/subtitles/' . rawurlencode($rPid) . '/download');
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 4: YIFY Subtitles (free movie subtitles via IMDb ID or title search).
	 *
	 * @param array<string, mixed> $rInfo
	 */
	private static function downloadFromYifySubtitles(string $rDest, string $rLang, array $rInfo): ?string {
		if ($rInfo['type'] === 'series') {
			return null;
		}
		$rImdbId = $rInfo['imdb_id'] ?? null;
		if ($rImdbId === null) {
			$rSearch = VodProviderHttp::request('GET', 'https://yifysubtitles.ch/search?q=' . rawurlencode($rInfo['title']));
			if ($rSearch['status'] === 200 && preg_match('/href="\/movie-imdb\/(tt\d{7,9})"/i', $rSearch['body'], $rMatch) === 1) {
				$rImdbId = strtolower($rMatch[1]);
			}
		}
		if ($rImdbId === null) {
			return null;
		}

		$rPage = VodProviderHttp::request('GET', 'https://yifysubtitles.ch/movie-imdb/' . rawurlencode($rImdbId));
		if ($rPage['status'] !== 200) {
			return null;
		}

		$rLangName = self::yifyLanguageName($rLang);
		$rPattern = '/<span class="sub-lang">\s*' . preg_quote($rLangName, '/') . '\s*<\/span>.*?href="(\/subtitles\/[^"]+)"/is';
		if (preg_match_all($rPattern, $rPage['body'], $rMatches) < 1) {
			return null;
		}

		foreach (array_slice($rMatches[1], 0, 3) as $rSubPath) {
			$rSlug = basename($rSubPath);
			$rZipUrl = 'https://yifysubtitles.ch/subtitle/' . rawurlencode($rSlug) . '.zip';
			$rDl = VodProviderHttp::request('GET', $rZipUrl);
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 5: Subsource API (movies & TV series).
	 *
	 * @param array<string, mixed> $rInfo
	 */
	private static function downloadFromSubsource(string $rDest, string $rLang, array $rInfo): ?string {
		$rHeaders = ['Content-Type: application/json', 'Accept: application/json'];
		$rSearch = VodProviderHttp::request('POST', 'https://api.subsource.net/api/searchMovie', $rHeaders, json_encode(['query' => $rInfo['title']]));
		if ($rSearch['status'] !== 200) {
			return null;
		}
		$rSearchJson = json_decode($rSearch['body'], true);
		$rResults = is_array($rSearchJson) ? ($rSearchJson['found'] ?? []) : [];
		if (!is_array($rResults) || count($rResults) === 0) {
			return null;
		}

		$rMovieName = null;
		foreach ($rResults as $rCandidate) {
			if (!is_array($rCandidate) || empty($rCandidate['linkName'])) {
				continue;
			}
			$rCandType = strtolower((string) ($rCandidate['type'] ?? ''));
			if ($rInfo['type'] === 'series' && $rCandType !== '' && $rCandType !== 'tvseries') {
				continue;
			}
			if ($rInfo['type'] === 'movie' && $rCandType !== '' && $rCandType !== 'movie') {
				continue;
			}
			$rMovieName = (string) $rCandidate['linkName'];
			break;
		}
		if ($rMovieName === null) {
			$rMovieName = (string) ($rResults[0]['linkName'] ?? '');
		}
		if ($rMovieName === '') {
			return null;
		}

		$rLangName = self::yifyLanguageName($rLang);
		$rPayload = ['movieName' => $rMovieName, 'langs' => [$rLangName]];
		if ($rInfo['type'] === 'series' && $rInfo['season'] !== null) {
			$rPayload['season'] = 'season-' . intval($rInfo['season']);
		}
		$rList = VodProviderHttp::request('POST', 'https://api.subsource.net/api/getMovie', $rHeaders, json_encode($rPayload));
		if ($rList['status'] !== 200) {
			return null;
		}
		$rListJson = json_decode($rList['body'], true);
		$rSubs = is_array($rListJson) ? ($rListJson['subs'] ?? []) : [];
		if (!is_array($rSubs) || count($rSubs) === 0) {
			return null;
		}

		foreach (array_slice($rSubs, 0, 5) as $rSub) {
			if (!is_array($rSub) || empty($rSub['subId'])) {
				continue;
			}
			if ($rInfo['type'] === 'series' && $rInfo['episode'] !== null) {
				$rReleaseName = (string) ($rSub['releaseName'] ?? '');
				$rEpTag = sprintf('E%02d', intval($rInfo['episode']));
				if ($rReleaseName !== '' && stripos($rReleaseName, $rEpTag) === false) {
					continue;
				}
			}
			$rSubDetail = VodProviderHttp::request('POST', 'https://api.subsource.net/api/getSub', $rHeaders, json_encode([
				'movie' => $rMovieName,
				'lang'  => strtolower($rLangName),
				'id'    => (string) $rSub['subId'],
			]));
			if ($rSubDetail['status'] !== 200) {
				continue;
			}
			$rDetailJson = json_decode($rSubDetail['body'], true);
			$rToken = (string) ($rDetailJson['sub']['downloadToken'] ?? '');
			if ($rToken === '') {
				continue;
			}
			$rDl = VodProviderHttp::request('GET', 'https://api.subsource.net/api/downloadSub/' . rawurlencode($rToken));
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 6: Titlovi.com (Serbian/Croatian/Bosnian/Slovenian/Macedonian/English).
	 *
	 * @param array<string, mixed> $rInfo
	 * @param array<string, mixed> $rModuleSettings
	 */
	private static function downloadFromTitlovi(string $rDest, string $rLang, array $rInfo, array $rModuleSettings): ?string {
		$rBase = VodImportOptions::baseLanguage($rLang);
		if (!isset(self::TITLOVI_LANG_MAP[$rBase])) {
			return null;
		}

		$rUser = trim((string) ($rModuleSettings['titlovi_username'] ?? ''));
		$rPass = trim((string) ($rModuleSettings['titlovi_password'] ?? ''));
		if ($rUser !== '' && $rPass !== '') {
			$rTokenResp = VodProviderHttp::request(
				'POST',
				'https://kodi.titlovi.com/api/subtitles/get_token',
				['Content-Type: application/x-www-form-urlencoded'],
				http_build_query(['username' => $rUser, 'password' => $rPass, 'json' => 'true'])
			);
			if ($rTokenResp['status'] === 200) {
				$rTokenJson = json_decode($rTokenResp['body'], true);
				$rToken = (string) ($rTokenJson['Token'] ?? '');
				$rUserId = (string) ($rTokenJson['UserId'] ?? '');
				if ($rToken !== '' && $rUserId !== '') {
					$rQuery = [
						'token'  => $rToken,
						'userid' => $rUserId,
						'lang'   => self::TITLOVI_LANG_MAP[$rBase],
						'json'   => 'true',
					];
					if (!empty($rInfo['imdb_id'])) {
						$rQuery['imdbid'] = $rInfo['imdb_id'];
					} else {
						$rQuery['query'] = $rInfo['title'];
					}
					if ($rInfo['type'] === 'series' && $rInfo['season'] !== null) {
						$rQuery['season'] = (string) $rInfo['season'];
					}
					if ($rInfo['type'] === 'series' && $rInfo['episode'] !== null) {
						$rQuery['episode'] = (string) $rInfo['episode'];
					}
					$rSearchResp = VodProviderHttp::request('GET', 'https://kodi.titlovi.com/api/subtitles/search?' . http_build_query($rQuery));
					if ($rSearchResp['status'] === 200) {
						$rSearchJson = json_decode($rSearchResp['body'], true);
						$rResults = is_array($rSearchJson) ? ($rSearchJson['SubtitleResults'] ?? []) : [];
						foreach (array_slice((array) $rResults, 0, 3) as $rSub) {
							$rLink = (string) ($rSub['Link'] ?? '');
							if ($rLink === '') {
								continue;
							}
							$rDl = VodProviderHttp::request('GET', $rLink);
							if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
								return $rDest;
							}
						}
					}
				}
			}
			return null;
		}

		// Keyless web search fallback on titlovi.com.
		$rParams = [
			'prijevod' => $rInfo['title'],
			'jezik'    => self::TITLOVI_LANG_MAP[$rBase],
		];
		if ($rInfo['type'] === 'series' && $rInfo['season'] !== null) {
			$rParams['s'] = (string) $rInfo['season'];
		}
		if ($rInfo['type'] === 'series' && $rInfo['episode'] !== null) {
			$rParams['e'] = (string) $rInfo['episode'];
		}
		$rResp = VodProviderHttp::request('GET', 'https://titlovi.com/titlovi/?' . http_build_query($rParams));
		if ($rResp['status'] !== 200) {
			return null;
		}
		if (preg_match_all('/href="(\/download\/\?type=1&amp;mediaid=\d+|\/download\/\?type=1&mediaid=\d+)"/i', $rResp['body'], $rMatches) < 1) {
			return null;
		}
		foreach (array_slice($rMatches[1], 0, 3) as $rPath) {
			$rUrl = 'https://titlovi.com' . html_entity_decode($rPath, ENT_QUOTES, 'UTF-8');
			$rDl = VodProviderHttp::request('GET', $rUrl);
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 7: Subdivx (Spanish / Latin American subtitles).
	 *
	 * @param array<string, mixed> $rInfo
	 */
	private static function downloadFromSubdivx(string $rDest, string $rLang, array $rInfo): ?string {
		if (VodImportOptions::baseLanguage($rLang) !== 'es') {
			return null;
		}
		$rQuery = $rInfo['title'];
		if ($rInfo['type'] === 'series' && $rInfo['season'] !== null && $rInfo['episode'] !== null) {
			$rQuery .= sprintf(' S%02dE%02d', intval($rInfo['season']), intval($rInfo['episode']));
		} elseif ($rInfo['year'] !== null) {
			$rQuery .= ' ' . intval($rInfo['year']);
		}
		$rResp = VodProviderHttp::request(
			'POST',
			'https://www.subdivx.com/inc/ajax.php',
			['Content-Type: application/x-www-form-urlencoded', 'X-Requested-With: XMLHttpRequest'],
			http_build_query(['tabla' => 'resultados', 'buscar' => $rQuery])
		);
		if ($rResp['status'] !== 200) {
			return null;
		}
		$rJson = json_decode($rResp['body'], true);
		$rRows = is_array($rJson) ? ($rJson['aaData'] ?? []) : [];
		foreach (array_slice((array) $rRows, 0, 3) as $rRow) {
			$rId = (string) ($rRow['id'] ?? '');
			if ($rId === '' || !ctype_digit($rId)) {
				continue;
			}
			$rDl = VodProviderHttp::request('GET', 'https://www.subdivx.com/sub' . $rId . '.zip');
			if ($rDl['status'] === 200 && SubtitleFile::save($rDl['body'], $rDest, $rLang, $rInfo)) {
				return $rDest;
			}
		}
		return null;
	}

	/**
	 * Provider 8: Optional local `subliminal` CLI fallback.
	 */
	private static function downloadFromSubliminal(string $rFile, string $rLang): ?string {
		$rDir = dirname($rFile);
		$rBase = pathinfo($rFile, PATHINFO_FILENAME);
		$rRemaining = (VodProviderHttp::$deadline ?? microtime(true) + 20) - microtime(true);
		if ($rRemaining <= 0) {
			return null;
		}
		$rTimeout = '/usr/bin/timeout ' . escapeshellarg((string) $rRemaining) . ' ';

		if (self::$commandRunner !== null) {
			$rCmd = $rTimeout . 'subliminal download -d ' . escapeshellarg($rDir) . ' -l ' . escapeshellarg($rLang) . ' ' . escapeshellarg($rFile);
			$rCode = (int) call_user_func(self::$commandRunner, $rCmd);
			if ($rCode === 0) {
				$rExpected = $rDir . '/' . $rBase . '.' . $rLang . '.srt';
				return is_file($rExpected) ? $rExpected : null;
			}
			return null;
		}

		$rWhere = [];
		$rStatus = 1;
		exec('command -v subliminal 2>/dev/null', $rWhere, $rStatus);
		if ($rStatus !== 0 || count($rWhere) === 0) {
			return null;
		}
		$rCmd = $rTimeout . escapeshellarg($rWhere[0]) . ' download -d ' . escapeshellarg($rDir) . ' -l ' . escapeshellarg($rLang) . ' ' . escapeshellarg($rFile) . ' >/dev/null 2>&1';
		// nosemgrep: php.lang.security.exec-use.exec-use
		exec($rCmd);
		foreach ([$rLang, VodImportOptions::baseLanguage($rLang)] as $rCode) {
			$rCandidate = $rDir . '/' . $rBase . '.' . $rCode . '.srt';
			if (is_file($rCandidate)) {
				return $rCandidate;
			}
		}
		return null;
	}

	/** Map language code to YIFY/Subsource English language label. */
	private static function yifyLanguageName(string $rLang): string {
		$rNorm = VodImportOptions::normalizeLanguage($rLang);
		if ($rNorm === 'pt-BR') {
			return 'Brazilian Portuguese';
		}
		$rName = VodImportOptions::languageDisplayName($rNorm);
		// Strip region suffix ("Spanish - Mexico" => "Spanish") for sites using base names.
		if (str_contains($rName, ' - ')) {
			return trim(explode(' - ', $rName, 2)[0]);
		}
		return $rName;
	}
}

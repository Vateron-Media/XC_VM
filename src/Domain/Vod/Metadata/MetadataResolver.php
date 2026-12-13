<?php

namespace XcVm\Domain\Vod\Metadata;

use XcVm\Domain\Vod\Http\VodProviderHttp;
use XcVm\Domain\Vod\Import\VodImportOptions;

/** Shared VOD title overrides and opt-in IMDb/OMDb to TMDb ID resolution. */
class MetadataResolver {
	private const CACHE_SECONDS = 86400;

	/** @var array<string, array|null> */
	private static array $rMemory = [];

	/**
	 * @param array{title: string, year: int|null, type: string} $rParsed
	 * @return array{title: string, tmdb_id: int|null, imdb_id: string|null, via: string}|null the title to search with, or null (leave it to core)
	 */
	public static function resolve(array $rParsed, string $rLanguage, array $rSettings, array $rModuleSettings): ?array {
		if (empty($rSettings['vod_imdb_enabled'])) {
			return null;
		}
		if (trim((string) $rParsed['title']) === '') {
			return null;
		}
		$rTmdbKey = trim((string) ($rSettings['tmdb_api_key'] ?? ''));
		if ($rTmdbKey === '') {
			return null;
		}
		$rType = ($rParsed['type'] ?? 'movie') === 'series' ? 'series' : 'movie';
		$rYear = $rType === 'movie' && !empty($rParsed['year']) ? (int) $rParsed['year'] : null;
		$rCacheKey = md5('imdb|' . $rType . '|' . self::overrideKey((string) $rParsed['title']) . '|' . $rYear . '|' . $rLanguage . '|' . hash('sha256', $rTmdbKey . '|' . ($rModuleSettings['omdb_api_key'] ?? '')));
		if (array_key_exists($rCacheKey, self::$rMemory)) {
			return self::$rMemory[$rCacheKey];
		}
		$rCached = self::readCache($rCacheKey);
		if ($rCached !== false) {
			return self::$rMemory[$rCacheKey] = $rCached;
		}

		$rTitle = (string) $rParsed['title'];
		$rResult = self::viaImdb($rTitle, $rType, $rYear, $rLanguage, $rTmdbKey, $rModuleSettings);

		self::writeCache($rCacheKey, $rResult);
		return self::$rMemory[$rCacheKey] = $rResult;
	}

	/** IMDb by name -> TMDb by the IMDb ID. */
	private static function viaImdb(string $rTitle, string $rType, ?int $rYear, string $rLanguage, string $rTmdbKey, array $rModuleSettings): ?array {
		$rImdb = self::imdbSearch($rTitle, $rType, $rYear, (string) ($rModuleSettings['omdb_api_key'] ?? ''));
		if ($rImdb === null) {
			return null;
		}
		$rTmdb = self::tmdbFind($rImdb, $rType, $rLanguage, $rTmdbKey);
		if ($rTmdb === null) {
			return null; // TMDb has no record for it: core cannot import it either.
		}
		return ['title' => $rTmdb['title'], 'tmdb_id' => $rTmdb['id'], 'imdb_id' => $rImdb, 'via' => 'imdb'];
	}

	/**
	 * Enrich parsed media info with IMDb ID and TMDb ID (and localized title) via TMDb / OMDb APIs.
	 *
	 * @param array{title: string, year: int|null, season: int|null, episode: int|null, imdb_id: string|null, type: string} $rInfo
	 * @param array<string, mixed> $rSettings
	 * @param array<string, mixed> $rModuleSettings
	 * @return array{title: string, localized_title: string|null, year: int|null, season: int|null, episode: int|null, imdb_id: string|null, tmdb_id: int|null, type: string}
	 */
	public static function resolveExternalIds(array $rInfo, string $rLanguage, array $rSettings, array $rModuleSettings): array {
		if (empty($rSettings['vod_imdb_enabled'])) {
			$rInfo['imdb_id'] = null;
		}
		$rInfo += ['tmdb_id' => null, 'localized_title' => null];
		if (!$rInfo['tmdb_id']) {
			$rOverride = self::titleOverride($rInfo['title'], $rModuleSettings);
			if ($rOverride !== null && preg_match('/^tt\d{7,9}$/i', $rOverride)) {
				$rInfo['imdb_id'] = !empty($rSettings['vod_imdb_enabled']) ? strtolower($rOverride) : null;
			} elseif ($rOverride !== null) {
				$rInfo['title'] = $rOverride;
				$rInfo['imdb_id'] = null;
			}
		}

		$rTmdbKey = trim((string) ($rSettings['tmdb_api_key'] ?? ''));
		$rOmdbKey = !empty($rSettings['vod_imdb_enabled']) ? trim((string) ($rModuleSettings['omdb_api_key'] ?? '')) : '';
		$rLangParam = $rLanguage !== '' ? '&language=' . rawurlencode($rLanguage) : '';

		if (!$rInfo['tmdb_id'] && !empty($rInfo['imdb_id']) && $rTmdbKey !== '') {
			$rFound = self::tmdbFind($rInfo['imdb_id'], $rInfo['type'], $rLanguage, $rTmdbKey);
			if ($rFound !== null) {
				$rInfo['tmdb_id'] = $rFound['id'];
				$rInfo['localized_title'] = $rFound['title'];
				$rInfo['year'] ??= $rFound['year'];
			}
		}

		// 1b. An IMDb ID TMDb does not know: its own title from OMDb (by ID, not by name).
		//     A known IMDb ID never falls through to the fuzzy name search below,
		//     which could pick another show of a similar name.
		if (!empty($rInfo['imdb_id']) && $rInfo['tmdb_id'] === null) {
			if ($rOmdbKey !== '') {
				$rResp = VodProviderHttp::get('https://www.omdbapi.com/?apikey=' . rawurlencode($rOmdbKey) . '&i=' . rawurlencode($rInfo['imdb_id']));
				if ($rResp['status'] === 200) {
					$rJson = json_decode($rResp['body'], true);
					if (is_array($rJson) && ($rJson['Response'] ?? '') === 'True' && !empty($rJson['Title'])) {
						$rInfo['localized_title'] = (string) $rJson['Title'];
					}
				}
			}
			return $rInfo;
		}

		// 2. If no TMDb ID yet and we have a TMDb API key, search TMDb and fetch external_ids for IMDb ID.
		if ($rInfo['tmdb_id'] === null && $rTmdbKey !== '' && $rInfo['title'] !== '') {
			$rSearchPath = $rInfo['type'] === 'series' ? 'search/tv' : 'search/movie';
			$rYearParam = '';
			if ($rInfo['year'] !== null) {
				$rYearParam = ($rInfo['type'] === 'series' ? '&first_air_date_year=' : '&year=') . intval($rInfo['year']);
			}
			$rUrl = 'https://api.themoviedb.org/3/' . $rSearchPath . '?api_key=' . rawurlencode($rTmdbKey) . '&query=' . rawurlencode($rInfo['title']) . $rYearParam . $rLangParam;
			$rResp = VodProviderHttp::get($rUrl);
			if ($rResp['status'] === 200) {
				$rJson = json_decode($rResp['body'], true);
				$rFirst = is_array($rJson) ? ($rJson['results'][0] ?? null) : null;
				if (is_array($rFirst) && !empty($rFirst['id'])) {
					$rInfo['tmdb_id'] = intval($rFirst['id']);
					$rLocTitle = (string) ($rFirst['title'] ?? $rFirst['name'] ?? '');
					if ($rLocTitle !== '') {
						$rInfo['localized_title'] = $rLocTitle;
					}
				}
			}
		}

		if ($rInfo['tmdb_id'] && $rInfo['imdb_id'] === null && $rTmdbKey !== '') {
			$rExtPath = ($rInfo['type'] === 'series' ? 'tv/' : 'movie/') . $rInfo['tmdb_id'] . '/external_ids';
			$rExtResp = VodProviderHttp::get('https://api.themoviedb.org/3/' . $rExtPath . '?api_key=' . rawurlencode($rTmdbKey));
			if ($rExtResp['status'] === 200) {
				$rExtJson = json_decode($rExtResp['body'], true);
				if (is_array($rExtJson) && !empty($rExtJson['imdb_id']) && preg_match('/^tt\d{7,9}\z/i', (string) $rExtJson['imdb_id']) === 1) {
					$rInfo['imdb_id'] = strtolower((string) $rExtJson['imdb_id']);
				}
			}
		}

		// 3. Optional OMDb/IMDb lookup fallback when IMDb ID is still missing and OMDb API key is configured.
		if (!$rInfo['tmdb_id'] && $rInfo['imdb_id'] === null && $rOmdbKey !== '' && $rInfo['title'] !== '') {
			$rOmdbType = $rInfo['type'] === 'series' ? 'series' : 'movie';
			$rUrl = 'https://www.omdbapi.com/?apikey=' . rawurlencode($rOmdbKey) . '&t=' . rawurlencode($rInfo['title']) . '&type=' . $rOmdbType;
			if ($rInfo['year'] !== null) {
				$rUrl .= '&y=' . intval($rInfo['year']);
			}
			$rResp = VodProviderHttp::get($rUrl);
			if ($rResp['status'] === 200) {
				$rJson = json_decode($rResp['body'], true);
				if (is_array($rJson) && ($rJson['Response'] ?? '') === 'True' && !empty($rJson['imdbID']) && preg_match('/^tt\d{7,9}\z/i', (string) $rJson['imdbID']) === 1) {
					$rInfo['imdb_id'] = strtolower((string) $rJson['imdbID']);
				}
			}
		}

		return $rInfo;
	}

	/** TMDb record of an IMDb ID: ['id', 'title'] (in $rLanguage) or null. */
	public static function tmdbFind(string $rImdb, string $rType, string $rLanguage, string $rKey): ?array {
		$rUrl = 'https://api.themoviedb.org/3/find/' . rawurlencode($rImdb) . '?api_key=' . rawurlencode($rKey) . '&external_source=imdb_id'
			. ($rLanguage !== '' ? '&language=' . rawurlencode($rLanguage) : '');
		$rJson = self::json(VodProviderHttp::get($rUrl));
		if ($rJson === null) {
			return null;
		}
		$rFirst = $rJson[$rType === 'series' ? 'tv_results' : 'movie_results'][0] ?? null;
		if (!is_array($rFirst) || empty($rFirst['id'])) {
			return null;
		}
		$rName = (string) ($rFirst['name'] ?? $rFirst['title'] ?? $rFirst['original_name'] ?? $rFirst['original_title'] ?? '');
		$rDate = (string) ($rFirst['release_date'] ?? $rFirst['first_air_date'] ?? '');
		return $rName === '' ? null : ['id' => (int) $rFirst['id'], 'title' => $rName, 'year' => strlen($rDate) >= 4 ? (int) substr($rDate, 0, 4) : null];
	}

	/** IMDb ID for a name: IMDb's suggestion service, then OMDb search (with a key). */
	public static function imdbSearch(string $rTitle, string $rType, ?int $rYear, string $rOmdbKey = ''): ?string {
		$rCandidates = [];

		// Plain letters ("južni vetar" -> "juzni vetar"): what IMDb's suggestions match reliably.
		$rQuery = self::overrideKey($rTitle);
		$rJson = self::json(VodProviderHttp::get('https://v3.sg.media-imdb.com/suggestion/x/' . rawurlencode($rQuery) . '.json'));
		foreach ((array) ($rJson['d'] ?? []) as $rItem) {
			if (is_array($rItem) && preg_match('/^tt\d{7,9}$/', (string) ($rItem['id'] ?? '')) === 1) {
				$rCandidates[] = ['id' => (string) $rItem['id'], 'title' => (string) ($rItem['l'] ?? ''), 'kind' => (string) ($rItem['qid'] ?? ''), 'year' => (int) ($rItem['y'] ?? 0)];
			}
		}
		if ($rOmdbKey !== '') {
			$rJson = self::json(VodProviderHttp::get('https://www.omdbapi.com/?apikey=' . rawurlencode($rOmdbKey) . '&s=' . rawurlencode($rTitle) . '&type=' . ($rType === 'series' ? 'series' : 'movie')));
			foreach ((array) ($rJson['Search'] ?? []) as $rItem) {
				if (is_array($rItem) && preg_match('/^tt\d{7,9}$/', (string) ($rItem['imdbID'] ?? '')) === 1) {
					$rCandidates[] = ['id' => (string) $rItem['imdbID'], 'title' => (string) ($rItem['Title'] ?? ''), 'kind' => ($rItem['Type'] ?? '') === 'series' ? 'tvSeries' : 'movie', 'year' => (int) ($rItem['Year'] ?? 0)];
				}
			}
		}
		return self::pick($rCandidates, $rTitle, $rType, $rYear);
	}

	/** Match only the normalized title, media kind and movie year. */
	public static function pick(array $rCandidates, string $rTitle, string $rType, ?int $rYear): ?string {
		$rKinds = $rType === 'series' ? ['tvSeries', 'tvMiniSeries'] : ['movie', 'tvMovie', 'video'];
		$rWant = self::overrideKey($rTitle);
		foreach ($rCandidates as $rIndex => $rCandidate) {
			if (!in_array($rCandidate['kind'], $rKinds, true)) {
				continue;
			}
			if ($rYear !== null && $rCandidate['year'] > 0 && abs($rCandidate['year'] - $rYear) > 1) {
				continue;
			}
			$rHave = self::overrideKey($rCandidate['title']);
			if ($rHave === $rWant) {
				return $rCandidate['id'];
			}
		}
		return null;
	}

	private static function json(array $rResponse): ?array {
		if ((int) ($rResponse['status'] ?? 0) !== 200) {
			return null;
		}
		$rJson = json_decode((string) ($rResponse['body'] ?? ''), true);
		return is_array($rJson) ? $rJson : null;
	}

	private static function cacheFile(string $rKey): ?string {
		return defined('WATCH_TMP_PATH') ? WATCH_TMP_PATH . 'meta_' . $rKey . '.json' : null;
	}

	/** @return array|null|false false: not cached */
	private static function readCache(string $rKey) {
		$rFile = self::cacheFile($rKey);
		if ($rFile === null || !is_file($rFile) || time() - (int) @filemtime($rFile) > self::CACHE_SECONDS) {
			return false;
		}
		$rData = json_decode((string) @file_get_contents($rFile), true);
		return is_array($rData) && array_key_exists('r', $rData) ? $rData['r'] : false;
	}

	private static function writeCache(string $rKey, ?array $rResult): void {
		$rFile = self::cacheFile($rKey);
		if ($rFile !== null) {
			@file_put_contents($rFile, json_encode(['r' => $rResult], JSON_UNESCAPED_UNICODE));
		}
	}

	/** Plain letters => the lowercase Latin letters parseTitle() reads as them. */
	private const LATIN_FOLD = [
		'a' => 'àáâãäåāăąǎ', 'c' => 'çćĉċč', 'd' => 'ďđð', 'e' => 'èéêëēĕėęě', 'g' => 'ĝğġģ', 'h' => 'ĥħ',
		'i' => 'ìíîïĩīĭįıǐ', 'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľŀł', 'n' => 'ñńņňŉ', 'o' => 'òóôõöøōŏőǒ',
		'r' => 'ŕŗř', 's' => 'śŝşšș', 't' => 'ţťŧț', 'u' => 'ùúûüũūŭůűųǔ', 'w' => 'ŵ', 'y' => 'ýÿŷ', 'z' => 'źżž',
		'ae' => 'æ', 'oe' => 'œ', 'ss' => 'ß', 'th' => 'þ',
	];

	/**
	 * Lowercase Latin letters with an accent or a stroke, mapped to their plain
	 * letters, for parseTitle(). A table of its own, not intl's Transliterator,
	 * so a title compares the same whether PHP has intl or not.
	 *
	 * @return array<string, string>
	 */
	private static function latinFold(): array {
		static $rMap = null;
		if ($rMap === null) {
			$rMap = [];
			foreach (self::LATIN_FOLD as $rPlain => $rLetters) {
				foreach (mb_str_split($rLetters, 1, 'UTF-8') as $rLetter) {
					$rMap[$rLetter] = $rPlain;
				}
			}
		}
		return $rMap;
	}

	/**
	 * Normalize a title for comparison.
	 *
	 * @param string $rTitle
	 * @return string
	 */
	public static function parseTitle($rTitle) {
		// Normalize separators: dash, underscore AND dot → space, so titles
		// like "9-1-1" and abbreviations like "S.W.A.T." match regardless of
		// how the parser rendered them: parsers give "S W A T", while TMDb
		// gives "S.W.A.T.". Without dot normalization such titles scored
		// ~53% and got filtered out by the threshold. The dot is also
		// removed from the keep-set of the regex below. The comparison is
		// symmetric on both sides — it doesn't break existing matches.
		$rTitle = str_replace(['-', '_', '.'], ' ', (string) $rTitle);
		$rTitle = mb_strtolower((string) preg_replace("/(?![=\$'€%-])\\p{P}/u", '', $rTitle), 'UTF-8');
		// Letters are compared without their accents: providers write "Altı Üstü
		// İstanbul" as "Alti Ustu Istanbul", which scored 70% against TMDb's name,
		// under the match threshold. mb_strtolower() makes "İ" an "i" plus U+0307,
		// a combining mark, which goes with the others.
		$rTitle = (string) preg_replace('/\\p{Mn}/u', '', strtr($rTitle, self::latinFold()));
		return trim((string) preg_replace('/\\s+/u', ' ', $rTitle));
	}

	/**
	 * A title's comparison form: lower case, accents off (ž -> z, đ -> dj),
	 * dots / underscores / dashes as spaces.
	 */
	public static function overrideKey(string $rTitle): string {
		return self::parseTitle(strtr(mb_strtolower(trim($rTitle), 'UTF-8'), ['đ' => 'dj']));
	}

	/**
	 * VOD Import → IMDb / title overrides: one `Title = tt1234567` or
	 * `Title = Search title` per line (# starts a comment). The value for
	 * $rTitle, or null.
	 *
	 * @param array<string, mixed>|null $rModuleSettings
	 */
	public static function titleOverride(string $rTitle, ?array $rModuleSettings = null): ?string {
		$rText = (string) (($rModuleSettings ?? VodImportOptions::get(\XcVm\Core\Config\SettingsManager::getAll()))['title_overrides'] ?? '');
		if (trim($rText) === '') {
			return null;
		}
		$rKey = self::overrideKey($rTitle);
		foreach (explode("\n", $rText) as $rLine) {
			$rLine = trim($rLine);
			if ($rLine === '' || $rLine[0] === '#' || strpos($rLine, '=') === false) {
				continue;
			}
			list($rFrom, $rTo) = array_map('trim', explode('=', $rLine, 2));
			if ($rFrom !== '' && $rTo !== '' && self::overrideKey($rFrom) === $rKey) {
				return $rTo;
			}
		}
		return null;
	}
}

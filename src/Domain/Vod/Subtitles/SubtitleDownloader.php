<?php

namespace XcVm\Domain\Vod\Subtitles;

use XcVm\Domain\Vod\Http\VodProviderHttp;
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Domain\Vod\Metadata\MetadataResolver;

/** Discover local subtitles and download missing languages within one worker deadline. */
final class SubtitleDownloader {
	public const SUBTITLE_EXTENSIONS = ['srt', 'sub', 'sbv', 'vtt', 'ass'];
	private const DOWNLOAD_SECONDS = 20;

	/**
	 * Extract clean title, year, season, episode, and optional IMDb ID from a media file path.
	 *
	 * @return array{title: string, year: int|null, season: int|null, episode: int|null, imdb_id: string|null, type: string}
	 */
	public static function parseMediaInfo(string $rFile, string $rType = 'movie'): array {
		$rFilename = pathinfo($rFile, PATHINFO_FILENAME);
		$rParent = basename(dirname($rFile));
		$rImdbId = null;

		if (preg_match('/\b(tt\d{7,9})\b/i', $rFilename . ' ' . $rParent, $rImdbMatch) === 1) {
			$rImdbId = strtolower($rImdbMatch[1]);
		}

		$rSeason = null;
		$rEpisode = null;
		$rYear = null;
		$rTitle = $rFilename;

		// Remove IMDb tag / brackets first.
		$rClean = preg_replace('/[\[\(\{]?\s*(?:imdb[-\s:]*)?tt\d{7,9}\s*[\]\)\}]?/i', ' ', $rTitle);

		// Extract SxxExx or 1x02 for series.
		if (preg_match('/^(.*?)[\s._-]+[Ss](\d{1,3})[\s._-]*[Ee](\d{1,4})\b/u', (string) $rClean, $rMatch) === 1) {
			$rClean = $rMatch[1];
			$rSeason = intval($rMatch[2]);
			$rEpisode = intval($rMatch[3]);
			$rType = 'series';
		} elseif (preg_match('/^(.*?)[\s._-]+(\d{1,2})x(\d{1,3})\b/u', (string) $rClean, $rMatch) === 1) {
			$rClean = $rMatch[1];
			$rSeason = intval($rMatch[2]);
			$rEpisode = intval($rMatch[3]);
			$rType = 'series';
		}

		// Extract release year and trim common release tags.
		if (preg_match('/^(.*?)[\s._\-\(\[]+((?:19|20)\d{2})(?:[\s._\-\)\]]|$)/u', (string) $rClean, $rMatch) === 1 && trim($rMatch[1]) !== '') {
			$rClean = $rMatch[1];
			$rYear = intval($rMatch[2]);
		}

		// Strip quality / codec / release tags if still present.
		$rClean = preg_replace('/\b(?:2160p|1080p|720p|480p|4K|UHD|HDR10?\+?|BluRay|BDRip|BRRip|WEB-?DL|WEBRip|HDTV|DVDRip|x264|x265|H\.?264|H\.?265|HEVC|AV1|AAC|AC3|DTS|Atmos|REMUX|PROPER|REPACK|EXTENDED|UNRATED|MULTI)\b.*$/iu', '', (string) $rClean);
		$rClean = trim((string) preg_replace('/[\s._]+/', ' ', (string) $rClean), " \t\n\r\0\x0B-_[]()");

		if ($rClean === '' && $rParent !== '' && $rParent !== '.' && $rParent !== DIRECTORY_SEPARATOR) {
			$rClean = trim((string) preg_replace('/[\s._]+/', ' ', $rParent));
		}

		return [
			'title'   => $rClean !== '' ? $rClean : $rFilename,
			'year'    => $rYear,
			'season'  => $rSeason,
			'episode' => $rEpisode,
			'imdb_id' => $rImdbId,
			'type'    => $rType === 'series' ? 'series' : 'movie',
		];
	}

	/**
	 * Download subtitles for a single local media file in each requested language
	 * by trying the selected providers in order.
	 *
	 * @param string              $rFile           Absolute path to the local media file.
	 * @param string              $rType           'movie' or 'series'.
	 * @param list<string>        $rLanguages      Target language codes (e.g. ['en', 'sr']).
	 * @param list<string>        $rProviders      Selected subtitle site keys in priority order.
	 * @param array<string,mixed> $rSettings       Core XC_VM settings (tmdb_api_key, etc.).
	 * @param array<string,mixed> $rModuleSettings Shared provider settings.
	 * @return array<string, string> Map of language => saved subtitle file path.
	 */
	public static function downloadForFile(
		string $rFile,
		string $rType,
		array $rLanguages,
		array $rProviders,
		array $rSettings = [],
		array $rModuleSettings = [],
		?array $rIdentity = null,
		?float $rDeadline = null
	): array {
		$rLanguages = VodImportOptions::languages($rLanguages);
		if (count($rLanguages) === 0 || !is_file($rFile)) {
			return [];
		}

		$rProviders = VodImportOptions::sanitizeProviders($rProviders);
		if (count($rProviders) === 0) {
			$rProviders = VodImportOptions::DEFAULT_PROVIDERS;
		}

		$rDir = dirname($rFile);
		$rBase = pathinfo($rFile, PATHINFO_FILENAME);

		// Skip languages that already have a sidecar subtitle on disk.
		$rNeeded = [];
		foreach ($rLanguages as $rLang) {
			if (!self::hasExistingSubtitle($rDir, $rBase, $rLang)) {
				$rNeeded[] = $rLang;
			}
		}
		if (count($rNeeded) === 0) {
			return [];
		}

		$rPreviousDeadline = VodProviderHttp::$deadline;
		VodProviderHttp::$deadline = min(microtime(true) + self::DOWNLOAD_SECONDS, $rDeadline ?? INF);
		try {
			if (microtime(true) >= VodProviderHttp::$deadline) {
				return [];
			}
			$rInfo = array_replace(self::parseMediaInfo($rFile, $rType), $rIdentity ?? []);
			$rInfo = MetadataResolver::resolveExternalIds($rInfo, $rNeeded[0], $rSettings, $rModuleSettings);
			$rHash = self::computeOpenSubtitlesHash($rFile);

			$rDownloaded = [];
			foreach ($rNeeded as $rLang) {
				$rDest = $rDir . '/' . $rBase . '.' . $rLang . '.srt';
				foreach ($rProviders as $rProvider) {
					if (microtime(true) >= VodProviderHttp::$deadline) {
						break 2;
					}
					$rSaved = SubtitleProviders::download($rProvider, $rFile, $rDest, $rLang, $rInfo, $rHash, $rModuleSettings);
					if ($rSaved !== null) {
						$rDownloaded[$rLang] = $rSaved;
						break;
					}
				}
			}

			return $rDownloaded;
		} finally {
			VodProviderHttp::$deadline = $rPreviousDeadline;
		}
	}

	/** Check whether a subtitle for $rLang already exists next to the video. */
	public static function hasExistingSubtitle(string $rDir, string $rBase, string $rLang): bool {
		$rCandidates = array_unique([$rLang, VodImportOptions::baseLanguage($rLang), VodImportOptions::toIso6392($rLang)]);
		foreach ($rCandidates as $rCode) {
			if ($rCode === '') {
				continue;
			}
			foreach (self::SUBTITLE_EXTENSIONS as $rExt) {
				if (is_file($rDir . '/' . $rBase . '.' . $rCode . '.' . $rExt)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Compute the standard OpenSubtitles 64-bit moviehash for a local media file.
	 * Returns null if the file is smaller than 128 KiB or unreadable.
	 */
	public static function computeOpenSubtitlesHash(string $rFile): ?string {
		$rSize = @filesize($rFile);
		if (!is_int($rSize) || $rSize < 131072) {
			return null;
		}
		$rHandle = @fopen($rFile, 'rb');
		if ($rHandle === false) {
			return null;
		}
		try {
			$rFirst = fread($rHandle, 65536);
			fseek($rHandle, -65536, SEEK_END);
			$rLast = fread($rHandle, 65536);
		} finally {
			fclose($rHandle);
		}
		if (!is_string($rFirst) || strlen($rFirst) !== 65536 || !is_string($rLast) || strlen($rLast) !== 65536) {
			return null;
		}

		// Accumulate 64-bit unsigned sum modulo 2^64 using two 32-bit halves (works on all PHP builds).
		$rLo = $rSize & 0xFFFFFFFF;
		$rHi = ($rSize >> 32) & 0xFFFFFFFF;
		foreach ([$rFirst, $rLast] as $rChunk) {
			$rWords = unpack('V*', $rChunk);
			$rCount = count($rWords);
			for ($i = 1; $i <= $rCount; $i += 2) {
				$rLo += $rWords[$i];
				$rCarry = ($rLo >> 32) & 0xFFFFFFFF;
				$rLo &= 0xFFFFFFFF;
				$rHi = ($rHi + $rWords[$i + 1] + $rCarry) & 0xFFFFFFFF;
			}
		}
		return sprintf('%08x%08x', $rHi, $rLo);
	}

	/**
	 * Find all sidecar subtitle files matching $rFile (both `<name>.<ext>` and
	 * language-tagged `<name>.<lang>.<ext>`).
	 *
	 * @param array<string, mixed> $rSubtitlesSet flipped list of subtitle paths
	 * @return array<string, mixed> XC_VM `movie_subtitles` structure, or empty array.
	 */
	public static function matchSidecars(string $rFile, array $rSubtitlesSet, int $rServerID): array {
		$rPathInfo = pathinfo($rFile);
		$rDir = (string) ($rPathInfo['dirname'] ?? '');
		$rBase = (string) ($rPathInfo['filename'] ?? '');
		$rPrefix = $rDir . '/' . $rBase . '.';
		$rPrefixLen = strlen($rPrefix);

		$rMatchedFiles = [];
		$rMatchedNames = [];
		$rMatchedCharsets = [];

		// 1. Plain `<basename>.<ext>` first (keeps legacy priority & naming).
		foreach (self::SUBTITLE_EXTENSIONS as $rExt) {
			$rPlain = $rPrefix . $rExt;
			if (isset($rSubtitlesSet[$rPlain])) {
				$rMatchedFiles[] = $rPlain;
				$rMatchedNames[] = 'Subtitles';
				$rMatchedCharsets[] = 'UTF-8';
				break;
			}
		}

		// 2. Language-tagged `<basename>.<lang>.<ext>` (e.g. Movie.en.srt, Movie.pt-BR.srt).
		foreach ($rSubtitlesSet as $rSubPath => $_idx) {
			$rSubPath = (string) $rSubPath;
			if (substr($rSubPath, 0, $rPrefixLen) !== $rPrefix) {
				continue;
			}
			if (in_array($rSubPath, $rMatchedFiles, true)) {
				continue;
			}
			$rSuffix = substr($rSubPath, $rPrefixLen);
			if (preg_match('/^([a-zA-Z]{2,3}(?:-[a-zA-Z]{2})?)\.(' . implode('|', self::SUBTITLE_EXTENSIONS) . ')\z/i', $rSuffix, $rMatch) === 1) {
				$rMatchedFiles[] = $rSubPath;
				$rMatchedNames[] = VodImportOptions::languageDisplayName($rMatch[1]);
				$rMatchedCharsets[] = 'UTF-8';
			}
		}

		if (count($rMatchedFiles) === 0) {
			return [];
		}

		return [
			'files'    => $rMatchedFiles,
			'names'    => $rMatchedNames,
			'charset'  => $rMatchedCharsets,
			'location' => $rServerID,
		];
	}

	/** Attach/download sidecars only for files physically present on this server. */
	public static function forImport(array $payload, array $settings, ?array $identity = null): array {
		if (array_key_exists('attach_subtitles', $payload) && empty($payload['attach_subtitles']) && empty($payload['download_subtitles'])) {
			return [];
		}
		$file = (string) ($payload['file'] ?? '');
		if (preg_match('/^s:(\d+):(.+)$/s', $file, $match)) {
			if ((int) $match[1] !== (int) SERVER_ID) {
				return [];
			}
			$file = $match[2];
		}
		if (!str_starts_with($file, '/') || !is_file($file) || is_link($file)) {
			return [];
		}
		$options = VodImportOptions::get($settings);
		$list = static function ($value): array {
			if (is_string($value)) {
				$value = json_decode($value, true);
			}
			return is_array($value) ? $value : [];
		};
		$languages = VodImportOptions::languages($list($payload['subtitle_languages'] ?? $options['default_subtitle_languages']));
		if (!$languages) {
			$languages = $options['default_subtitle_languages'] ?: [(string) (($payload['language'] ?? '') ?: (($settings['tmdb_language'] ?? '') ?: 'en'))];
		}
		$providers = VodImportOptions::sanitizeProviders($list($payload['subtitle_providers'] ?? $options['default_subtitle_providers']));
		if (!$providers) {
			$providers = $options['default_subtitle_providers'];
		}
		if ($providers && ($payload['download_subtitles'] ?? $settings['vod_subtitles_enabled'] ?? 0)) {
			try {
				self::downloadForFile($file, (string) $payload['type'], $languages, $providers, $settings, $options, $identity, $payload['subtitle_deadline'] ?? null);
			} catch (\Throwable $error) {
				// Optional provider failures must not abort the stream insert or expose credentials.
				error_log('VOD subtitle download failed (' . get_class($error) . ')');
			}
		}
		$files = glob(addcslashes(dirname($file) . '/' . pathinfo($file, PATHINFO_FILENAME) . '.', '*?[]\\') . '*') ?: [];
		$files = array_filter($files, static fn($path) => is_file($path) && !is_link($path));
		$sidecars = self::matchSidecars($file, array_flip($files), (int) SERVER_ID);
		$selected = $payload['subtitles'] ?? [];
		if (!$selected) {
			return $sidecars;
		}
		if ($sidecars && (int) ($selected['location'] ?? 0) === (int) $sidecars['location']) {
			foreach ($sidecars['files'] as $index => $path) {
				if (in_array($path, $selected['files'], true)) {
					continue;
				}
				$selected['files'][] = $path;
				$selected['names'][] = $sidecars['names'][$index];
				$selected['charset'][] = $sidecars['charset'][$index];
			}
		}
		return $selected;
	}
}

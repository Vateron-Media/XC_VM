<?php

namespace XcVm\Domain\Vod\Import;

/** Shared import settings; provider secrets never belong to folder payloads. */
final class VodImportOptions {
	public const METADATA_SOURCES = ['tmdb', 'tmdb_imdb', 'imdb'];

	/** Supported subtitle sites in default priority order. */
	public const PROVIDERS = [
		'opensubtitles' => 'OpenSubtitles',
		'subdl'         => 'SubDL',
		'podnapisi'     => 'Podnapisi.net',
		'yifysubtitles' => 'YIFY Subtitles',
		'subsource'     => 'Subsource',
		'titlovi'       => 'Titlovi.com',
		'subdivx'       => 'Subdivx',
		'subliminal'    => 'Subliminal (Local CLI)',
	];

	/** Default providers used when none are explicitly selected. */
	public const DEFAULT_PROVIDERS = ['podnapisi', 'yifysubtitles', 'subsource', 'opensubtitles'];

	public const FIELDS = [
		'default_metadata_source' => 'vod_metadata_source',
		'default_subtitle_providers' => 'vod_subtitle_providers',
		'default_subtitle_languages' => 'vod_subtitle_languages',
		'title_overrides' => 'vod_title_overrides',
		'omdb_api_key' => 'vod_omdb_api_key',
		'opensubtitles_api_key' => 'vod_opensubtitles_api_key',
		'subdl_api_key' => 'vod_subdl_api_key',
		'titlovi_username' => 'vod_titlovi_username',
		'titlovi_password' => 'vod_titlovi_password',
	];

	/** ISO 639-1 (or base code) => ISO 639-2/B code for OpenSubtitles/Subliminal/Titlovi. */
	private const ISO639_1_TO_2 = [
		'ar' => 'ara', 'bg' => 'bul', 'bn' => 'ben', 'bs' => 'bos', 'ca' => 'cat',
		'cs' => 'cze', 'da' => 'dan', 'de' => 'ger', 'el' => 'gre', 'en' => 'eng',
		'es' => 'spa', 'et' => 'est', 'eu' => 'baq', 'fa' => 'per', 'fi' => 'fin',
		'fr' => 'fre', 'gl' => 'glg', 'he' => 'heb', 'hi' => 'hin', 'hr' => 'hrv',
		'hu' => 'hun', 'hy' => 'arm', 'id' => 'ind', 'is' => 'ice', 'it' => 'ita',
		'ja' => 'jpn', 'ka' => 'geo', 'kk' => 'kaz', 'ko' => 'kor', 'lt' => 'lit',
		'lv' => 'lav', 'mk' => 'mac', 'ml' => 'mal', 'mn' => 'mon', 'ms' => 'may',
		'nb' => 'nor', 'nl' => 'dut', 'nn' => 'nor', 'no' => 'nor', 'pl' => 'pol',
		'pt' => 'por', 'ro' => 'rum', 'ru' => 'rus', 'sh' => 'scc', 'si' => 'sin',
		'sk' => 'slo', 'sl' => 'slv', 'sq' => 'alb', 'sr' => 'scc', 'sv' => 'swe',
		'ta' => 'tam', 'te' => 'tel', 'th' => 'tha', 'tl' => 'tgl', 'tr' => 'tur',
		'uk' => 'ukr', 'ur' => 'urd', 'vi' => 'vie', 'zh' => 'chi',
	];

	/**
	 * Normalize and validate a list of subtitle provider keys.
	 *
	 * @param mixed $rRaw
	 * @return list<string>
	 */
	public static function sanitizeProviders($rRaw): array {
		if (!is_array($rRaw)) {
			return [];
		}
		$rOut = [];
		foreach ($rRaw as $rProvider) {
			if (!is_string($rProvider)) {
				continue;
			}
			$rKey = strtolower(trim((string) $rProvider));
			if (isset(self::PROVIDERS[$rKey]) && !in_array($rKey, $rOut, true)) {
				$rOut[] = $rKey;
			}
		}
		return $rOut;
	}

	/**
	 * Normalize a language code (e.g. "en", "pt-BR", "sr") or return '' if invalid.
	 */
	public static function normalizeLanguage(string $rCode): string {
		$rCode = trim($rCode);
		if ($rCode === '') {
			return '';
		}
		$rCode = str_replace('_', '-', $rCode);
		if (preg_match('/^([a-zA-Z]{2,3})(?:-([a-zA-Z]{2}))?\z/', $rCode, $rMatch) !== 1) {
			return '';
		}
		$rBase = strtolower($rMatch[1]);
		if (isset($rMatch[2])) {
			return $rBase . '-' . strtoupper($rMatch[2]);
		}
		return $rBase;
	}

	/** Base ISO 639-1 two-letter language code (e.g. "pt-BR" => "pt"). */
	public static function baseLanguage(string $rCode): string {
		$rNorm = self::normalizeLanguage($rCode);
		if ($rNorm === '') {
			return '';
		}
		return explode('-', $rNorm, 2)[0];
	}

	/** Convert a language code to ISO 639-2/B (3-letter) code. */
	public static function toIso6392(string $rCode): string {
		$rNorm = self::normalizeLanguage($rCode);
		if ($rNorm === 'pt-BR') {
			return 'pob';
		}
		if ($rNorm === 'zh-TW') {
			return 'zht';
		}
		if ($rNorm === 'zh-CN') {
			return 'zhe';
		}
		$rBase = self::baseLanguage($rNorm);
		return self::ISO639_1_TO_2[$rBase] ?? $rBase;
	}

	/** Human-readable language name (e.g. "es-MX" => "Spanish - Mexico", "eng" => "English"). */
	public static function languageDisplayName(string $rCode): string {
		$rLanguages = \XcVm\Core\Reference\LocaleReference::tmdbLanguages();
		$rNorm = self::normalizeLanguage($rCode);
		if ($rNorm !== '' && isset($rLanguages[$rNorm])) {
			return $rLanguages[$rNorm];
		}
		$rBase = self::baseLanguage($rNorm);
		if ($rBase !== '' && isset($rLanguages[$rBase])) {
			return $rLanguages[$rBase];
		}
		// Reverse ISO 639-2 lookup (e.g. "eng" => "en" => "English").
		$rLower = strtolower(trim($rCode));
		$rIso1 = array_search($rLower, self::ISO639_1_TO_2, true);
		if (is_string($rIso1) && isset($rLanguages[$rIso1])) {
			return $rLanguages[$rIso1];
		}
		return $rNorm !== '' ? $rNorm : 'Subtitles';
	}

	public static function get(array $settings): array {
		$options = [];
		foreach (self::FIELDS as $key => $column) {
			// lb-settings: vod_metadata_source, vod_subtitle_providers, vod_subtitle_languages, vod_title_overrides, vod_omdb_api_key, vod_opensubtitles_api_key, vod_subdl_api_key, vod_titlovi_username, vod_titlovi_password
			$options[$key] = (string) ($settings[$column] ?? '');
		}
		$options['default_metadata_source'] = in_array($options['default_metadata_source'], self::METADATA_SOURCES, true) ? $options['default_metadata_source'] : 'tmdb_imdb';
		$options['default_metadata_language'] = (string) ($settings['tmdb_language'] ?? '');
		$options['default_subtitle_providers'] = self::sanitizeProviders(json_decode($options['default_subtitle_providers'], true) ?? self::DEFAULT_PROVIDERS);
		$options['default_subtitle_languages'] = self::languages((array) json_decode($options['default_subtitle_languages'], true));
		if (empty($settings['vod_imdb_enabled'])) {
			$options['omdb_api_key'] = '';
		}
		return $options;
	}

	public static function languages(array $languages): array {
		$result = [];
		foreach ($languages as $language) {
			if (!is_string($language)) {
				continue;
			}
			$code = self::normalizeLanguage($language);
			if ($code !== '' && !in_array($code, $result, true)) {
				$result[] = $code;
			}
		}
		return $result;
	}

	/** Validate settings before SettingsService performs any writes. */
	public static function normalize(array $data): array {
		$result = [];
		foreach (self::FIELDS as $key => $column) {
			if (!array_key_exists($column, $data)) {
				continue;
			}
			$value = $data[$column];
			if (in_array($key, ['default_subtitle_providers', 'default_subtitle_languages'], true)) {
				if (!is_array($value)) {
					$value = is_string($value) ? json_decode($value, true) : null;
				}
				if (!is_array($value) || array_filter($value, static fn($v) => !is_string($v))) {
					throw new \InvalidArgumentException('Invalid import list');
				}
				$value = json_encode($key === 'default_subtitle_providers' ? self::sanitizeProviders($value) : self::languages($value));
			} else {
				if (!is_string($value)) {
					throw new \InvalidArgumentException('Invalid import setting');
				}
				$value = trim($value);
				if (mb_strlen($value) > ($key === 'title_overrides' ? 20000 : 1024)) {
					throw new \InvalidArgumentException('Import setting too long');
				}
				if ($key === 'default_metadata_source' && !in_array($value, self::METADATA_SOURCES, true)) {
					throw new \InvalidArgumentException('Invalid metadata source');
				}
			}
			$result[$column] = $value;
		}
		return $result;
	}
}

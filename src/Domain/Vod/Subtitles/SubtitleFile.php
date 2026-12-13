<?php

namespace XcVm\Domain\Vod\Subtitles;

use XcVm\Core\Util\AtomicFile;
use XcVm\Domain\Vod\Http\VodProviderHttp;
use XcVm\Domain\Vod\Import\VodImportOptions;

/** Decode a single subtitle, rejecting ambiguous archives before publishing the file. */
final class SubtitleFile {
	/** Supported subtitle extensions accepted when extracting archives. */
	private const EXTRACTABLE_EXTENSIONS = ['srt', 'vtt', 'ass', 'ssa', 'sub'];

	public static function save(string $payload, string $dest, string $language = '', array $info = []): bool {
		if ($payload === '' || strlen($payload) > VodProviderHttp::MAX_BYTES) {
			return false;
		}
		if (str_starts_with($payload, 'PK')) {
			$payload = self::fromZip($payload, $language, $info);
		} elseif (str_starts_with($payload, "\x1f\x8b")) {
			$payload = @gzdecode($payload, VodProviderHttp::MAX_BYTES);
		}
		if (!is_string($payload) || $payload === '') {
			return false;
		}
		$text = self::utf8($payload, $language);
		return strlen($text) <= VodProviderHttp::MAX_BYTES && self::looksLikeSubtitle($text) && AtomicFile::write($dest, $text);
	}

	private static function utf8(string $text, string $language): string {
		if (str_starts_with($text, "\xff\xfe") || str_starts_with($text, "\xfe\xff")) {
			return mb_convert_encoding(substr($text, 2), 'UTF-8', $text[0] === "\xff" ? 'UTF-16LE' : 'UTF-16BE');
		}
		if (mb_check_encoding($text, 'UTF-8')) {
			return str_starts_with($text, "\xef\xbb\xbf") ? substr($text, 3) : $text;
		}

		// Single-byte encodings overlap. Prefer the requested language when there is no BOM.
		$base = VodImportOptions::baseLanguage($language);
		if (in_array($base, ['bs', 'cs', 'hr', 'hu', 'pl', 'ro', 'sk', 'sl', 'sr', 'sh'], true) && function_exists('iconv')) {
			return (string) @iconv('Windows-1250', 'UTF-8', $text);
		}
		$encoding = match ($base) {
			'bg', 'be', 'mk', 'ru', 'rus', 'uk', 'ukr' => 'Windows-1251',
			'' => mb_detect_encoding($text, ['Windows-1251', 'Windows-1252', 'ISO-8859-2', 'ISO-8859-1'], true),
			default => 'Windows-1252',
		};
		return $encoding ? mb_convert_encoding($text, 'UTF-8', $encoding) : '';
	}

	private static function fromZip(string $bytes, string $language, array $info): ?string {
		if (!class_exists(\ZipArchive::class)) {
			return null;
		}
		$tmp = tempnam(sys_get_temp_dir(), 'xcvm_sub_');
		if ($tmp === false) {
			return null;
		}
		$zip = new \ZipArchive();
		try {
			if (file_put_contents($tmp, $bytes) !== strlen($bytes) || $zip->open($tmp) !== true) {
				return null;
			}
			$best = -1;
			$index = null;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				if (!$stat || $stat['size'] > VodProviderHttp::MAX_BYTES || !in_array(strtolower(pathinfo($stat['name'], PATHINFO_EXTENSION)), self::EXTRACTABLE_EXTENSIONS, true)) {
					continue;
				}
				$score = self::score(pathinfo($stat['name'], PATHINFO_FILENAME), $language, $info);
				if ($score > $best) {
					$best = $score;
					$index = $i;
				} elseif ($score === $best) {
					$index = null;
				}
			}
			$text = $index !== null ? $zip->getFromIndex($index, VodProviderHttp::MAX_BYTES) : false;
			$zip->close();
			return is_string($text) ? $text : null;
		} finally {
			@unlink($tmp);
		}
	}

	/** Explicit episode and language tags outrank an unlabelled file. A tie is unsafe. */
	private static function score(string $name, string $language, array $info): int {
		$score = 0;
		if (preg_match('/(?:^|[\s._-])(?:(?:s(\d{1,3})[ ._-]*)?e|(\d{1,2})x)(\d{1,4})(?!\d)/i', $name, $match)) {
			$season = $match[1] !== '' ? $match[1] : $match[2];
			if (!isset($info['episode']) || (int) $match[3] !== (int) $info['episode']) {
				return -1;
			}
			if ($season !== '' && (int) $season !== (int) ($info['season'] ?? -1)) {
				return -1;
			}
			$score += $season === '' ? 2 : 4;
		}
		if ($language !== '' && preg_match('/(?:^|\.)([a-z]{2,3}(?:-[a-z]{2})?)$/i', $name, $match)) {
			$tag = VodImportOptions::normalizeLanguage($match[1]);
			if (in_array($tag, [$language, VodImportOptions::baseLanguage($language), VodImportOptions::toIso6392($language)], true)) {
				$score++;
			} elseif (VodImportOptions::languageDisplayName($tag) !== $tag) {
				return -1;
			}
		}
		return $score;
	}

	/** Heuristic check to ensure payload is real subtitle text (and not an HTML error page). */
	private static function looksLikeSubtitle(string $rText): bool {
		$rTrim = ltrim($rText, "\xEF\xBB\xBF\xFF\xFE\xFE\xFF \t\r\n");
		if (strlen($rTrim) < 16) {
			return false;
		}
		if (preg_match('/^<(?:!DOCTYPE|html|head|body)\b/i', $rTrim) === 1) {
			return false;
		}
		// SRT / VTT timestamps ("00:00:01,000 --> 00:00:03,000" or "00:00:01.000 -->")
		if (preg_match('/\d{1,2}:\d{2}:\d{2}[,.]\d{2,3}\s*-->\s*\d{1,2}:\d{2}:\d{2}[,.]\d{2,3}/', $rText) === 1) {
			return true;
		}
		// WebVTT header
		if (stripos($rTrim, 'WEBVTT') === 0) {
			return true;
		}
		// ASS/SSA dialogue script
		if (stripos($rText, '[Script Info]') !== false && stripos($rText, 'Dialogue:') !== false) {
			return true;
		}
		// MicroDVD .sub format ({123}{456}Text)
		if (preg_match('/^\{\d+\}\{\d+\}/m', $rText) === 1) {
			return true;
		}
		return false;
	}
}

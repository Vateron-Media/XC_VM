<?php

namespace XcVm\Domain\Vod\Files;

use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;

/** Source updates for the explicit watch:relink command. */
class FileRelinker {
	use \XcVm\Infrastructure\Database\DatabaseAware;

	/**
	 * Point stream $rStreamID at $rPath on $rServerID, as core's upgrade does
	 * (VodItemImporter::applyUpgrade): source and container, the server's row
	 * reset, StreamsChangedEvent, and encode queued when the folder auto-encodes.
	 */
	public static function relink(int $rStreamID, int $rServerID, string $rPath, array $rFolder, ?string $rExpectedSource = null, ?array $listing = null): bool {
		$db = self::db();
		$rSource = json_encode(['s:' . $rServerID . ':' . $rPath], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$rContainer = !empty($rFolder['target_container']) && $rFolder['target_container'] !== 'auto' ? (string) $rFolder['target_container'] : strtolower((string) pathinfo($rPath, PATHINFO_EXTENSION));
		$rRoot = rtrim((string) ($rFolder['directory'] ?? ''), '/') . '/';
		if ($rRoot === '/' || !str_starts_with($rPath, $rRoot) || preg_match('~(?:^|/)\.\.(?:/|$)|\x00~', $rPath)) {
			return false;
		}
		$db->transactional(static function ($db) use ($rSource, $rContainer, $rStreamID, $rServerID, $rExpectedSource, $rPath, $listing): void {
			if (!$db->query('SELECT `stream_source`, `movie_subtitles` FROM `streams` WHERE `id` = ? FOR UPDATE;', $rStreamID)) {
				throw new \RuntimeException('Cannot read stream');
			}
			$row = $db->get_row();
			$rCurrent = json_decode((string) ($row['stream_source'] ?? ''), true);
			$prefix = 's:' . $rServerID . ':';
			if (!is_array($rCurrent) || count($rCurrent) !== 1 || !is_string($rCurrent[0] ?? null) || !str_starts_with($rCurrent[0], $prefix) || ($rExpectedSource !== null && $rCurrent[0] !== $rExpectedSource)) {
				throw new \RuntimeException('Stream source changed; run the preview again');
			}
			$subtitles = self::relinkSubtitles($row['movie_subtitles'], substr($rCurrent[0], strlen($prefix)), $rPath, $rServerID, $listing);
			if (!$db->query('UPDATE `streams` SET `stream_source` = ?, `target_container` = ?, `movie_subtitles` = ? WHERE `id` = ?;', $rSource, $rContainer, $subtitles, $rStreamID)) {
				throw new \RuntimeException('Cannot update stream source');
			}
			if (!$db->query('UPDATE `streams_servers` SET `bitrate` = NULL, `current_source` = NULL, `to_analyze` = 0, `pid` = NULL, `stream_started` = NULL, `stream_info` = NULL, `compatible` = 0, `video_codec` = NULL, `audio_codec` = NULL, `resolution` = NULL, `stream_status` = 0 WHERE `stream_id` = ? AND `server_id` = ?;', $rStreamID, $rServerID)) {
				throw new \RuntimeException('Cannot reset stream server');
			}
		});
		try {
			if (class_exists(StreamsChangedEvent::class)) {
				EventDispatcher::dispatch(new StreamsChangedEvent([$rStreamID]));
			}
			if (!empty($rFolder['auto_encode']) && class_exists(StreamProcess::class)) {
				StreamProcess::queueMovie($rStreamID, $rServerID);
			}
		} catch (\Throwable $e) {
			error_log('watchfolder: relinked stream #' . $rStreamID . ', but: ' . $e->getMessage());
		}
		return true;
	}

	/** Only follow a renamed sidecar on the source server when its old path is gone. */
	private static function relinkSubtitles(?string $json, string $old, string $new, int $server, ?array $listing): ?string {
		$selected = json_decode((string) $json, true);
		if ((int) ($selected['location'] ?? 0) !== $server || !is_array($selected['files'] ?? null)) {
			return $json;
		}
		if ($listing === null && $server !== (int) SERVER_ID) {
			return $json;
		}
		$exists = static fn(string $file): bool => $listing !== null ? isset($listing[$file]) : is_file($file);
		$oldBase = dirname($old) . '/' . pathinfo($old, PATHINFO_FILENAME);
		$newBase = dirname($new) . '/' . pathinfo($new, PATHINFO_FILENAME);
		$changed = false;
		foreach ($selected['files'] as $index => $file) {
			if (!is_string($file) || !str_starts_with($file, $oldBase . '.') || $exists($file)) {
				continue;
			}
			$suffix = substr($file, strlen($oldBase));
			if (!preg_match('/^\.(?:[a-z]{2,3}(?:-[a-z]{2})?\.)?(' . implode('|', SubtitleDownloader::SUBTITLE_EXTENSIONS) . ')\z/i', $suffix)) {
				continue;
			}
			if ($exists($newBase . $suffix)) {
				$selected['files'][$index] = $newBase . $suffix;
				$changed = true;
			}
		}
		return $changed ? json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $json;
	}

	/**
	 * The comparison key of a file name: lower case, separators as spaces,
	 * cut after SxxEyy (episode) or after the year (movie).
	 */
	public static function matchKey(string $rName, int $rType): string {
		$rName = mb_strtolower((string) pathinfo($rName, PATHINFO_FILENAME), 'UTF-8');
		if (class_exists(\Normalizer::class)) {
			$rName = (string) \Normalizer::normalize($rName, \Normalizer::FORM_C);
		}
		$rName = trim((string) preg_replace('/[\s._\-\[\]\(\)]+/u', ' ', $rName));
		if ($rType === 2) {
			if (preg_match('/^(.*?)\s*s(\d{1,3})\s*e(\d{1,4})\b/u', $rName, $rMatch)) {
				return trim($rMatch[1]) . '|s' . intval($rMatch[2]) . 'e' . intval($rMatch[3]);
			}
			if (preg_match('/^(.*?)\s*(\d{1,2})x(\d{1,3})\b/u', $rName, $rMatch)) {
				return trim($rMatch[1]) . '|s' . intval($rMatch[2]) . 'e' . intval($rMatch[3]);
			}
			return '';
		}
		if (preg_match('/^(.*?)\s*((?:19|20)\d{2})\b/u', $rName, $rMatch) && trim($rMatch[1]) !== '') {
			return trim($rMatch[1]) . '|' . $rMatch[2];
		}
		return $rName;
	}
}

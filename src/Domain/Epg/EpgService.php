<?php

namespace XcVm\Domain\Epg;

use InvalidArgumentException;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * EpgService — epg service
 *
 * @package XC_VM_Domain_Epg
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class EpgService {
	use DatabaseAware;

	/**
	 * Create or update an EPG source from admin form data.
	 *
	 * @param array $rData Submitted form data (includes `edit` id when updating).
	 * @return array ['status' => STATUS_* constant, 'data' => insert_id or payload].
	 */
	public static function process(array $rData) {
		return EpgConfiguration::locked(static fn() => self::processLocked($rData));
	}

	private static function processLocked(array $rData) {
		$db = self::db();
		unset($rData['merge_config'], $rData['merge_status']);
		if (isset($rData['edit']) && intval($rData['edit']) === CreatedChannelEpg::reservedSourceId()) {
			return ['status' => STATUS_FAILURE, 'data' => $rData];
		}
		if (isset($rData['edit'])) {
			if (!Authorization::check('adv', 'epg_edit')) {
				exit();
			}
			// The edit starts from the EPG source as stored: the row cleaner's
			// escaping would be written back into every field not sent.
			$db->query('SELECT * FROM `epg` WHERE `id` = ?;', intval($rData['edit']));
			$rArray = AdminHelpers::overwriteData($db->get_raw_row(), $rData);
		} else {
			if (!Authorization::check('adv', 'add_epg')) {
				exit();
			}
			$rArray = QueryHelper::verifyPostTable('epg', $rData);
			unset($rArray['id']);
		}

		// The reserved created-channel source is identified by its name, and MySQL
		// matches it case- and trailing-space-insensitively (utf8_unicode_ci). Refuse
		// any create OR rename whose resulting name collides with it — on either path
		// — so it cannot be duplicated, shadowed or unlinked. (The reserved row itself
		// is already blocked from editing above.) strcasecmp+trim mirror the SQL match;
		// exotic unicode-fold collisions remain possible but need the add_epg/epg_edit
		// permission and cannot be reached by an ordinary user.
		if (!empty(EpgMerge::config($rArray)['selection']) || str_starts_with(trim((string) ($rArray['epg_name'] ?? '')), EpgSelectionGuide::PREFIX) || strcasecmp(trim((string) ($rArray['epg_name'] ?? '')), CreatedChannelEpg::SOURCE_NAME) === 0) {
			return ['status' => STATUS_FAILURE, 'data' => $rData];
		}

		if (array_key_exists('merge_enabled', $rData)) {
			$db->query('SELECT * FROM `epg`;');
			$sources = array_column($db->get_raw_rows(), null, 'id');
			$id = (int) ($rData['edit'] ?? 0);
			foreach ($sources as $source) {
				if (in_array($id, EpgMerge::config($source)['sources'] ?? [], true) && (!empty($rData['merge_enabled']) || empty($rArray['epg_file']))) {
					return ['status' => STATUS_FAILURE, 'data' => $rData];
				}
			}
			if ($id && (bool) EpgMerge::config($sources[$id]) !== !empty($rData['merge_enabled'])) {
				$db->query('SELECT `id` FROM `streams` WHERE `epg_id` = ? LIMIT 1;', $id);
				if ($db->num_rows() > 0) {
					return ['status' => STATUS_FAILURE, 'data' => $rData];
				}
			}
			try {
				$rArray['merge_config'] = !empty($rData['merge_enabled']) ? json_encode(EpgMerge::fromForm($rData, $sources, $id)) : null;
			} catch (InvalidArgumentException $e) {
				return ['status' => STATUS_FAILURE, 'data' => $rData];
			}
			if ($rArray['merge_config']) {
				$rArray['epg_file'] = '';
				$rArray['offset'] = 0;
			}
		}

		$rPrepare = QueryHelper::prepareArray($rArray);
		$rQuery = 'REPLACE INTO `epg`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

		if ($db->query($rQuery, ...$rPrepare['data'])) {
			$rInsertID = $db->last_insert_id();
			return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
		}

		return ['status' => STATUS_FAILURE, 'data' => $rData];
	}

	/**
	 * Get EPG programmes for a channel/stream.
	 *
	 * @param array $rStream  Stream row.
	 * @param bool  $rArchive Include archive/catch-up programmes.
	 * @return array EPG programmes.
	 */
	public static function getChannelEpg(array $rStream, bool $rArchive = false) {
		if (!$rStream || !$rStream['channel_id']) {
			return [];
		}

		if ($rArchive) {
			return self::getStreamEpg($rStream['id'], time() - $rStream['tv_archive_duration'] * 86400, time());
		}

		return self::getStreamEpg($rStream['id'], time(), time() + 1209600);
	}

	// ──────────── Из EpgRepository ────────────

	/**
	 * Find an EPG channel by name.
	 *
	 * @param string $rEPGName EPG channel name.
	 * @return mixed Matching EPG channel, or null/false if not found.
	 */
	public static function findByName(string $rEPGName) {
		$db = self::db();
		$db->query('SELECT `id`, `data`, `merge_config` FROM `epg`;');

		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				if (!empty(EpgMerge::config($rRow)['selection'])) {
					continue;
				}
				foreach (json_decode((string) ($rRow['data'] ?? ''), true) ?: [] as $rChannelID => $rChannelData) {
					if ($rChannelID == $rEPGName) {
						if (count($rChannelData['langs']) > 0) {
							$rEPGLang = $rChannelData['langs'][0];
						} else {
							$rEPGLang = '';
						}

						return ['channel_id' => $rChannelID, 'epg_lang' => $rEPGLang, 'epg_id' => intval($rRow['id'])];
					}
				}
			}
		}
		return null;
	}

	/**
	 * Fetch an EPG source by id.
	 *
	 * @param int $rID EPG source id.
	 * @return array|null The EPG source row, or null if not found.
	 */
	public static function getById(int $rID) {
		$db = self::db();
		$db->query('SELECT * FROM `epg` WHERE `id` = ?;', $rID);

		if ($db->num_rows() == 1) {
			return $db->get_row();
		}
		return null;
	}

	/**
	 * Search an array for entries whose key matches a value.
	 *
	 * @param array  $rArray Array to search.
	 * @param string $rKey   Key to compare.
	 * @param mixed  $rValue Value to match.
	 * @return array Matching entries.
	 */
	public static function search(array $rArray, string $rKey, mixed $rValue) {
		$rResults = [];
		self::searchRecursive($rArray, $rKey, $rValue, $rResults);
		return $rResults;
	}

	/**
	 * Recursively collect array entries matching a key/value.
	 *
	 * @param mixed  $rArray   Value to search; recurses into arrays, skips scalars.
	 * @param string $rKey     Key to compare.
	 * @param mixed  $rValue   Value to match.
	 * @param array  $rResults Accumulator (by reference).
	 * @return void
	 */
	private static function searchRecursive(mixed $rArray, string $rKey, mixed $rValue, array &$rResults) {
		if (is_array($rArray)) {
			if (isset($rArray[$rKey]) && $rArray[$rKey] == $rValue) {
				$rResults[] = $rArray;
			}
			foreach ($rArray as $subarray) {
				self::searchRecursive($subarray, $rKey, $rValue, $rResults);
			}
		}
	}

	/**
	 * Get EPG programmes for a stream within a date range.
	 *
	 * @param int       $rStreamID  Stream id.
	 * @param int|null  $rStartDate Range start as a unix timestamp (or null).
	 * @param int|null  $rFinishDate Range end as a unix timestamp (or null).
	 * @param bool      $rByID      Key results by programme id.
	 * @return array EPG programmes.
	 */
	public static function getStreamEpg(int $rStreamID, ?int $rStartDate = null, ?int $rFinishDate = null, bool $rByID = false) {
		$rReturn = [];
		$rData = (file_exists(EPG_PATH . 'stream_' . $rStreamID) ? igbinary_unserialize(file_get_contents(EPG_PATH . 'stream_' . $rStreamID)) : []);

		foreach ($rData as $rItem) {
			if (!$rStartDate || ($rStartDate < $rItem['end'] && $rItem['start'] < $rFinishDate)) {
				if ($rByID) {
					$rReturn[$rItem['id']] = $rItem;
				} else {
					$rReturn[] = $rItem;
				}
			}
		}

		return $rReturn;
	}

	/**
	 * Get EPG programmes for multiple streams within a date range.
	 *
	 * @param int[]      $rStreamIDs  Stream ids.
	 * @param int|null   $rStartDate  Range start as a unix timestamp (or null).
	 * @param int|null   $rFinishDate Range end as a unix timestamp (or null).
	 * @return array EPG programmes keyed by stream.
	 */
	public static function getStreamsEpg(array $rStreamIDs, ?int $rStartDate = null, ?int $rFinishDate = null) {
		$rReturn = [];
		foreach ($rStreamIDs as $rStreamID) {
			$rReturn[$rStreamID] = self::getStreamEpg($rStreamID, $rStartDate, $rFinishDate);
		}
		return $rReturn;
	}

	/**
	 * Fetch a single EPG programme for a stream.
	 *
	 * @param int $rStreamID    Stream id.
	 * @param int $rProgrammeID Programme id.
	 * @return array|null The programme, or null if not found.
	 */
	public static function getProgramme(mixed $rStreamID, mixed $rProgrammeID) {
		if ((!is_int($rStreamID) && !(is_string($rStreamID) && ctype_digit($rStreamID)))
			|| (!is_int($rProgrammeID) && !(is_string($rProgrammeID) && ctype_digit($rProgrammeID)))
		) {
			return null;
		}
		$rStreamID = (int) $rStreamID;
		$rProgrammeID = (int) $rProgrammeID;
		$rData = self::getStreamEpg($rStreamID, null, null, true);
		if (isset($rData[$rProgrammeID])) {
			return $rData[$rProgrammeID];
		}
		return null;
	}

	/**
	 * Fetch all EPG sources.
	 *
	 * @return array EPG source rows.
	 */
	public static function getAll() {
		$db = self::db();
		$rReturn = [];
		// Hide the reserved created-channel source by id — the same identity the
		// edit/delete gates use — so all three stay consistent (id 0 when the row
		// is missing hides nothing, since no real source has id 0).
		$db->query('SELECT * FROM `epg` WHERE `id` <> ? ORDER BY `id` ASC;', CreatedChannelEpg::reservedSourceId());

		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				$rReturn[intval($rRow['id'])] = $rRow;
			}
		}

		return $rReturn;
	}

	/**
	 * Delete an EPG source by id.
	 *
	 * @param int $rID EPG source id.
	 * @return bool True on success.
	 */
	public static function deleteEpgById(int $rID) {
		return EpgConfiguration::locked(static fn() => self::deleteLocked($rID));
	}

	private static function deleteLocked(int $rID) {
		$db = self::db();
		$rEPG = self::getById($rID);

		if (!$rEPG || $rID === CreatedChannelEpg::reservedSourceId()) {
			return false;
		}

		EpgSelectionGuide::cleanupUnused();
		$db->query('SELECT * FROM `epg`;');
		foreach ($db->get_raw_rows() as $source) {
			if (in_array($rID, EpgMerge::config($source)['sources'] ?? [], true)) {
				return false;
			}
		}

		$db->query('SELECT `id` FROM `streams` WHERE `epg_id` = ?;', $rID);
		$rStreamIDs = array_map('intval', array_column($db->get_rows() ?: [], 'id'));
		$db->query('DELETE FROM `epg` WHERE `id` = ?;', $rID);
		$db->query('DELETE FROM `epg_channels` WHERE `epg_id` = ?;', $rID);
		$db->query('UPDATE `streams` SET `epg_id` = null, `channel_id` = null, `epg_lang` = null WHERE `epg_id` = ?;', $rID);
		EventDispatcher::dispatch(new StreamsChangedEvent($rStreamIDs));

		return true;
	}
}

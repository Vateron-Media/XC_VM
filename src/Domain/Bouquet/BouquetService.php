<?php

namespace XcVm\Domain\Bouquet;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Cache\FileCache;
use XcVm\Core\Cluster\ReplicaApply;
use XcVm\Core\Cluster\ReplicaSections;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Events\Bouquet\BouquetDeletedEvent;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\Line\PackageService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * BouquetService — bouquet service
 *
 * @package XC_VM_Domain_Bouquet
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class BouquetService {
	use DatabaseAware;

	/**
	 * Create or update a bouquet from admin form data.
	 *
	 * @param array $rData Submitted form data (includes `edit` id when updating).
	 * @return array ['status' => STATUS_* constant, 'data' => insert_id or payload].
	 */
	public static function process(array $rData) {
		$db = self::db();
		if (isset($rData['edit'])) {
			if (!Authorization::check('adv', 'edit_bouquet')) {
				exit();
			}

			// The edit starts from the bouquet as stored: the row cleaner's
			// escaping would be written back into every field not sent.
			$db->query('SELECT * FROM `bouquets` WHERE `id` = ?;', intval($rData['edit']));
			$rArray = AdminHelpers::overwriteData($db->get_raw_row(), $rData);
		} else {
			if (!Authorization::check('adv', 'add_bouquet')) {
				exit();
			}

			$rArray = QueryHelper::verifyPostTable('bouquets', $rData);
			unset($rArray['id']);
		}

		$rBouquetData = $rData['bouquet_data'] ?? null;
		$rBouquetData = is_string($rBouquetData) ? json_decode($rBouquetData, true) : $rBouquetData;
		if (is_array($rBouquetData)) {
			$rBouquetStreams = $rBouquetData['stream'];
			$rBouquetMovies = $rBouquetData['movies'];
			$rBouquetRadios = $rBouquetData['radios'];
			$rBouquetSeries = AdminHelpers::confirmIDs($rBouquetData['series']);
			$rRequiredIDs = AdminHelpers::confirmIDs(array_merge($rBouquetStreams, $rBouquetMovies, $rBouquetRadios));
			$rStreams = [];

			if (count($rRequiredIDs) > 0) {
				$db->query('SELECT `id`, `type` FROM `streams` WHERE `id` IN (' . implode(',', $rRequiredIDs) . ');');

				foreach ($db->get_rows() as $rRow) {
					if (intval($rRow['type']) == 3) {
						$rRow['type'] = 1;
					}

					$rStreams[intval($rRow['type'])][] = intval($rRow['id']);
				}
			}

			if (count($rBouquetSeries) > 0) {
				$db->query('SELECT `id` FROM `streams_series` WHERE `id` IN (' . implode(',', $rBouquetSeries) . ');');

				foreach ($db->get_rows() as $rRow) {
					$rStreams[5][] = intval($rRow['id']);
				}
			}

			$rArray['bouquet_channels'] = array_intersect(array_map('intval', array_values($rBouquetStreams)), $rStreams[1] ?? []);
			$rArray['bouquet_movies'] = array_intersect(array_map('intval', array_values($rBouquetMovies)), $rStreams[2] ?? []);
			$rArray['bouquet_radios'] = array_intersect(array_map('intval', array_values($rBouquetRadios)), $rStreams[4] ?? []);
			$rArray['bouquet_series'] = array_intersect(array_map('intval', array_values($rBouquetSeries)), $rStreams[5] ?? []);
		} elseif (isset($rData['edit'])) {
			return ['status' => STATUS_FAILURE, 'data' => $rData];
		}

		if (!isset($rData['edit'])) {
			$db->query('SELECT MAX(`bouquet_order`) AS `max` FROM `bouquets`;');
			$rArray['bouquet_order'] = intval($db->get_row()['max']) + 1;
		}

		$rPrepare = QueryHelper::prepareArray($rArray);
		$rQuery = 'REPLACE INTO `bouquets`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

		// An edit replaces the lists another writer may be changing: see lock().
		if (isset($rData['edit'])) {
			self::lock((int) $rData['edit']);
		}

		try {
			if ($db->query($rQuery, ...$rPrepare['data'])) {
				// Read before the bouquet is given back: any later statement resets it.
				$rInsertID = $db->last_insert_id();
				self::scan();

				return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rInsertID]];
			}
		} finally {
			if (isset($rData['edit'])) {
				self::unlock((int) $rData['edit']);
			}
		}

		return ['status' => STATUS_FAILURE, 'data' => $rData];
	}

	/**
	 * Persist the display order of bouquets.
	 *
	 * @param array $rData Ordered bouquet ids.
	 * @return array ['status' => STATUS_* constant].
	 */
	public static function reorder(array $rData) {
		$db = self::db();
		$rOrder = json_decode($rData['stream_order_array'], true);
		$rOrder['stream'] = AdminHelpers::confirmIDs($rOrder['stream']);
		$rOrder['series'] = AdminHelpers::confirmIDs($rOrder['series']);
		$rOrder['movie'] = AdminHelpers::confirmIDs($rOrder['movie']);
		$rOrder['radio'] = AdminHelpers::confirmIDs($rOrder['radio']);
		self::lock((int) $rData['reorder']);

		try {
			$db->query('UPDATE `bouquets` SET `bouquet_channels` = ?, `bouquet_series` = ?, `bouquet_movies` = ?, `bouquet_radios` = ? WHERE `id` = ?;', '[' . implode(',', array_map('intval', $rOrder['stream'])) . ']', '[' . implode(',', array_map('intval', $rOrder['series'])) . ']', '[' . implode(',', array_map('intval', $rOrder['movie'])) . ']', '[' . implode(',', array_map('intval', $rOrder['radio'])) . ']', $rData['reorder']);
		} finally {
			self::unlock((int) $rData['reorder']);
		}

		return ['status' => STATUS_SUCCESS, 'data' => ['insert_id' => $rData['reorder']]];
	}

	/**
	 * Sort the items within a bouquet.
	 *
	 * @param array $rData Bouquet id and desired item order.
	 * @return array ['status' => STATUS_* constant].
	 */
	public static function sort(array $rData) {
		$db = self::db();
		set_time_limit(0);
		ini_set('mysql.connect_timeout', 0);
		ini_set('max_execution_time', 0);
		ini_set('default_socket_timeout', 0);
		$rOrder = json_decode($rData['bouquet_order_array'], true);
		$rSort = 1;

		foreach ($rOrder as $rBouquetID) {
			$db->query('UPDATE `bouquets` SET `bouquet_order` = ? WHERE `id` = ?;', $rSort, $rBouquetID);
			$rSort++;
		}

		if (isset($rData['confirmReplace'])) {
			$rUsers = self::getUserBouquets();

			foreach ($rUsers as $rUser) {
				$rBouquet = json_decode($rUser['bouquet'], true);
				$rBouquet = array_map('intval', AdminHelpers::sortArrayByArray($rBouquet, $rOrder));
				$db->query('UPDATE `lines` SET `bouquet` = ? WHERE `id` = ?;', '[' . implode(',', $rBouquet) . ']', $rUser['id']);
				LineService::updateLineSignal($rUser['id']);
			}

			$rPackages = PackageService::getAll();
			foreach ($rPackages as $rPackage) {
				$rBouquet = json_decode($rPackage['bouquets'], true);
				$rBouquet = array_map('intval', AdminHelpers::sortArrayByArray($rBouquet, $rOrder));
				$db->query('UPDATE `users_packages` SET `bouquets` = ? WHERE `id` = ?;', '[' . implode(',', $rBouquet) . ']', $rPackage['id']);
			}

			return ['status' => STATUS_SUCCESS_REPLACE];
		}

		return ['status' => STATUS_SUCCESS];
	}

	/**
	 * Rebuild the cached item maps for all bouquets.
	 *
	 * @return void
	 */
	public static function scan() {
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php tools bouquets > /dev/null 2>/dev/null &');
	}

	/**
	 * Rebuild the cached item map for a single bouquet.
	 *
	 * @param int $rID Bouquet id.
	 * @return void
	 */
	public static function scanOne(int $rID) {
		$db = self::db();
		$rBouquet = self::getById($rID);
		if (!$rBouquet) {
			return;
		}

		$availableStreams = [];
		$db->query('SELECT `id` FROM `streams`;');
		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				$availableStreams[] = (int) $rRow['id'];
			}
		}

		$availableSeries = [];
		$db->query('SELECT `id` FROM `streams_series`;');
		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				$availableSeries[] = (int) $rRow['id'];
			}
		}

		$updateData = [
			'channels' => AdminHelpers::filterIDs(json_decode($rBouquet['bouquet_channels'] ?? '[]', true), $availableStreams, true),
			'movies' => AdminHelpers::filterIDs(json_decode($rBouquet['bouquet_movies'] ?? '[]', true), $availableStreams, true),
			'radios' => AdminHelpers::filterIDs(json_decode($rBouquet['bouquet_radios'] ?? '[]', true), $availableStreams, true),
			'series' => AdminHelpers::filterIDs(json_decode($rBouquet['bouquet_series'] ?? '[]', true), $availableSeries, false)
		];

		$db->query(
			"UPDATE `bouquets` SET 
            `bouquet_channels` = ?, 
            `bouquet_movies` = ?, 
            `bouquet_radios` = ?, 
            `bouquet_series` = ? 
         WHERE `id` = ?",
			json_encode($updateData['channels']),
			json_encode($updateData['movies']),
			json_encode($updateData['radios']),
			json_encode($updateData['series']),
			$rBouquet['id']
		);
	}

	/**
	 * Entries getMapEntry() has read, and the map file's mtime they came from:
	 * stream auth asks for the same stream twice per request (its bouquet check,
	 * then redirectStream()), and the map file is re-read only when it changed.
	 *
	 * @var array<int, array>
	 */
	private static array $rMapEntries = [];

	private static int $rMapEntriesMtime = 0;

	/** The marker of the bouquet map's shards: its mtime is when the last complete set was written. */
	public const MAP_SHARDS = 'bouquet_map_shards';

	/** A shard holds the ids with the same id >> MAP_SHARD_BITS: 1,024 of them. */
	private const MAP_SHARD_BITS = 10;

	/**
	 * Write the bouquet map again as shards, bouquet_map_<id >> 10>, after the whole
	 * map. A range without a stream loses its file; the marker is written last, and
	 * removed when a shard could not be written, so readers then use the whole map.
	 *
	 * @param array<int, array> $rMap The whole map, as just written.
	 * @return bool Whether every shard and the marker were written
	 */
	public static function writeMapShards(FileCache $rCache, array $rMap): bool {
		$rShards = [];
		foreach ($rMap as $rStreamID => $rEntry) {
			$rShards[intval($rStreamID) >> self::MAP_SHARD_BITS][$rStreamID] = $rEntry;
		}
		$rWritten = true;
		foreach ($rShards as $rShard => $rEntries) {
			$rWritten = $rCache->set('bouquet_map_' . $rShard, $rEntries) && $rWritten;
		}
		foreach (glob(CACHE_TMP_PATH . 'bouquet_map_*') ?: [] as $rFile) {
			if (preg_match('/^bouquet_map_(-?\d+)$/', basename($rFile), $rMatch) && !isset($rShards[(int) $rMatch[1]])) {
				@unlink($rFile);
			}
		}
		if (!$rWritten) {
			@unlink(CACHE_TMP_PATH . self::MAP_SHARDS);
			return false;
		}
		return $rCache->set(self::MAP_SHARDS, time());
	}

	/**
	 * Get the bouquet-map entry for a stream.
	 *
	 * @param int $rStreamID Stream id.
	 * @return array Map entry (ids of the bouquets containing the stream).
	 */
	public static function getMapEntry(int $rStreamID) {
		$rMapPath = CACHE_TMP_PATH . 'bouquet_map';
		clearstatcache(true, $rMapPath);
		$rMtime = (int) @filemtime($rMapPath);
		if ($rMtime !== self::$rMapEntriesMtime) {
			self::$rMapEntries = [];
			self::$rMapEntriesMtime = $rMtime;
		}
		if (array_key_exists($rStreamID, self::$rMapEntries)) {
			return self::$rMapEntries[$rStreamID];
		}

		// The stream's shard, while the shards are at least as new as the whole map
		// (writeMapShards() writes its marker last): one small file instead of all of it.
		$rMarker = CACHE_TMP_PATH . self::MAP_SHARDS;
		clearstatcache(true, $rMarker);
		if (0 < $rMtime && $rMtime <= (int) @filemtime($rMarker)) {
			$rShard = CACHE_TMP_PATH . 'bouquet_map_' . ($rStreamID >> self::MAP_SHARD_BITS);
			if (!file_exists($rShard)) {
				return self::$rMapEntries[$rStreamID] = [];
			}
			$rData = @igbinary_unserialize((string) @file_get_contents($rShard));
			if (is_array($rData)) {
				return self::$rMapEntries[$rStreamID] = ($rData[$rStreamID] ?? []);
			}
		}

		$rBouquetMap = [];

		if (file_exists($rMapPath) && 0 < filesize($rMapPath)) {
			$rData = @igbinary_unserialize(file_get_contents($rMapPath));
			if (is_array($rData)) {
				$rBouquetMap = $rData;
			}
		}

		$rReturn = ($rBouquetMap[$rStreamID] ?? []);
		unset($rBouquetMap);
		return self::$rMapEntries[$rStreamID] = $rReturn;
	}

	/**
	 * Fetch all bouquets (cached unless forced).
	 *
	 * @param bool $rForce Bypass the cache.
	 * @return array Bouquet rows.
	 */
	public static function getAll(bool $rForce = false) {
		// A node whose replica owns the bouquets (CONFIG on, and an apply built
		// them) takes its cache however old, even when forced; a process booted
		// from the replica never reads MAIN's database either.
		$rReplica = ReplicaApply::catalogCache(ReplicaSections::BOUQUETS);
		if ($rReplica !== null) {
			return $rReplica;
		}
		$db = self::db();
		if (!$rForce) {
			$rCache = FileCache::getCache('bouquets', 60);
			if (!empty($rCache)) {
				return $rCache;
			}
		}

		$db->query('SELECT *, IF(`bouquet_order` > 0, `bouquet_order`, 999) AS `order` FROM `bouquets` ORDER BY `order` ASC;');
		$rOutput = self::fromRows($db->get_rows(true, 'id') ?: []);

		FileCache::setCache('bouquets', $rOutput);

		return $rOutput;
	}

	/**
	 * The bouquets cache from `bouquets` rows keyed by id, in their order:
	 * each bouquet's lists decoded (a list that is not JSON is empty). Built
	 * from MAIN's database (getAll) or from the node replica's `bouquets`
	 * section (ReplicaApply), the same way.
	 *
	 * @param array<int|string, array<string, mixed>> $rRows
	 * @return array<int, array<string, mixed>>
	 */
	public static function fromRows(array $rRows): array {
		$rOutput = [];
		foreach ($rRows as $rID => $rChannels) {
			$rChannelsList = json_decode((string) $rChannels['bouquet_channels'], true);
			$rMoviesList = json_decode((string) $rChannels['bouquet_movies'], true);
			$rRadiosList = json_decode((string) $rChannels['bouquet_radios'], true);
			$rSeriesList = json_decode((string) $rChannels['bouquet_series'], true);

			$rChannelsList = is_array($rChannelsList) ? $rChannelsList : [];
			$rMoviesList = is_array($rMoviesList) ? $rMoviesList : [];
			$rRadiosList = is_array($rRadiosList) ? $rRadiosList : [];
			$rSeriesList = is_array($rSeriesList) ? $rSeriesList : [];

			$rOutput[$rID]['id'] = (int) $rID;
			$rOutput[$rID]['bouquet_name'] = $rChannels['bouquet_name'];
			$rOutput[$rID]['bouquet_order'] = $rChannels['bouquet_order'];
			$rOutput[$rID]['streams'] = array_merge($rChannelsList, $rMoviesList, $rRadiosList);
			$rOutput[$rID]['series'] = $rSeriesList;
			$rOutput[$rID]['channels'] = $rChannelsList;
			$rOutput[$rID]['movies'] = $rMoviesList;
			$rOutput[$rID]['radios'] = $rRadiosList;
		}
		return $rOutput;
	}

	/**
	 * Get the bouquets visible to the current user.
	 *
	 * @return array Bouquet rows.
	 */
	public static function getUserBouquets() {
		$db = self::db();
		$rReturn = [];
		$db->query('SELECT `id`, `bouquet` FROM `lines` ORDER BY `id` ASC;');

		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				$rReturn[intval($rRow['id'])] = $rRow;
			}
		}

		return $rReturn;
	}

	/**
	 * Fetch a lightweight list of all bouquets.
	 *
	 * @return array Reduced bouquet rows.
	 */
	public static function getAllSimple() {
		$db = self::db();
		$rReturn = [];
		$db->query('SELECT * FROM `bouquets` ORDER BY `bouquet_order` ASC;');

		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				$rReturn[intval($rRow['id'])] = $rRow;
			}
		}

		return $rReturn;
	}

	/**
	 * Get the configured bouquet display order.
	 *
	 * @return array Ordered bouquet ids.
	 */
	public static function getOrder() {
		return self::getAllSimple();
	}

	/**
	 * Fetch a single bouquet by id.
	 *
	 * @param int $rID Bouquet id.
	 * @return array|null The bouquet row, or null if not found.
	 */
	public static function getById(int $rID) {
		$db = self::db();
		$db->query('SELECT * FROM `bouquets` WHERE `id` = ?;', $rID);

		if ($db->num_rows() != 1) {
			return null;
		}

		return $db->get_row();
	}

	/**
	 * Delete a bouquet by id.
	 *
	 * @param int $rID Bouquet id.
	 * @return bool True on deletion, false if not found.
	 */
	public static function deleteById(int $rID) {
		$db = self::db();
		$rBouquet = self::getById($rID);

		if (!$rBouquet) {
			return false;
		}

		$db->query("SELECT `id`, `bouquet` FROM `lines` WHERE JSON_CONTAINS(`bouquet`, ?, '\$');", $rID);

		foreach ($db->get_rows() as $rRow) {
			$rRow['bouquet'] = json_decode($rRow['bouquet'], true);

			if (($rKey = array_search($rID, $rRow['bouquet'])) !== false) {
				unset($rRow['bouquet'][$rKey]);
			}

			$db->query("UPDATE `lines` SET `bouquet` = ? WHERE `id` = ?;", '[' . implode(',', array_map('intval', $rRow['bouquet'])) . ']', $rRow['id']);
			LineService::updateLineSignal($rRow['id']);
		}
		$db->query("SELECT `id`, `bouquets` FROM `users_packages` WHERE JSON_CONTAINS(`bouquets`, ?, '\$');", $rID);

		foreach ($db->get_rows() as $rRow) {
			$rRow['bouquets'] = json_decode($rRow['bouquets'], true);

			if (($rKey = array_search($rID, $rRow['bouquets'])) !== false) {
				unset($rRow['bouquets'][$rKey]);
			}

			$db->query("UPDATE `users_packages` SET `bouquets` = ? WHERE `id` = ?;", '[' . implode(',', array_map('intval', $rRow['bouquets'])) . ']', $rRow['id']);
		}
		$db->query('DELETE FROM `bouquets` WHERE `id` = ?;', $rID);

		// Notify modules (e.g. watch) so they drop the bouquet from their own
		// data — keeps core bouquet deletion free of module-owned tables.
		EventDispatcher::dispatch(new BouquetDeletedEvent($rID));
		self::scan();

		return true;
	}

	/**
	 * Hold a bouquet for one writer. Changing one of its lists reads the list
	 * and writes it back whole, so of two writers at once (a folder import
	 * runs several) the later write would drop the other's change: each takes
	 * the bouquet before it reads and gives it back with unlock() after it
	 * wrote. A save that replaces the lists (process(), reorder()) takes it
	 * for its write, so that it does not land between another writer's read
	 * and write. A writer waits its turn for ten seconds, then goes on without
	 * it; a connection that ends gives back what it held.
	 *
	 * @param int $rBouquetID Bouquet id.
	 * @return void
	 */
	public static function lock(int $rBouquetID) {
		self::db()->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.bouquet_', ?), 10);", $rBouquetID);
	}

	/**
	 * Give a bouquet taken with lock() back to the other writers.
	 *
	 * @param int $rBouquetID Bouquet id.
	 * @return void
	 */
	public static function unlock(int $rBouquetID) {
		self::db()->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.bouquet_', ?));", $rBouquetID);
	}

	/**
	 * Add items of a given type to a bouquet.
	 *
	 * @param string $rType      Item type (stream/movie/series/radio).
	 * @param int    $rBouquetID Bouquet id.
	 * @param int[]|int|string $rIDs Item ids to add (a single id is wrapped into an array).
	 * @return mixed Result.
	 */
	public static function addItems(string $rType, int $rBouquetID, array|int|string $rIDs) {
		$db = self::db();

		if (!is_array($rIDs)) {
			$rIDs = [$rIDs];
		}

		self::lock($rBouquetID);

		try {
			$rBouquet = self::getById($rBouquetID);

			if (!$rBouquet) {
				return;
			}

			if ($rType == 'stream') {
				$rColumn = 'bouquet_channels';
			} elseif ($rType == 'movie') {
				$rColumn = 'bouquet_movies';
			} elseif ($rType == 'radio') {
				$rColumn = 'bouquet_radios';
			} else {
				$rColumn = 'bouquet_series';
			}

			$rChanged = false;
			// A column that is empty or holds no list is a list with nothing in it.
			$rChannels = json_decode((string) $rBouquet[$rColumn], true);
			$rChannels = AdminHelpers::confirmIDs(is_array($rChannels) ? $rChannels : []);

			foreach ($rIDs as $rID) {
				if (0 < intval($rID) && !in_array($rID, $rChannels)) {
					$rChannels[] = $rID;
					$rChanged = true;
				}
			}

			if ($rChanged) {
				$db->query('UPDATE `bouquets` SET `' . $rColumn . '` = ? WHERE `id` = ?;', '[' . implode(',', array_map('intval', $rChannels)) . ']', $rBouquetID);
			}
		} finally {
			self::unlock($rBouquetID);
		}
	}

	/**
	 * Remove items of a given type from a bouquet.
	 *
	 * @param string $rType      Item type (stream/movie/series/radio).
	 * @param int    $rBouquetID Bouquet id.
	 * @param int[]|int|string $rIDs Item ids to remove (a single id is wrapped into an array).
	 * @return mixed Result.
	 */
	public static function removeItems(string $rType, int $rBouquetID, array|int|string $rIDs) {
		$db = self::db();

		if (!is_array($rIDs)) {
			$rIDs = [$rIDs];
		}

		self::lock($rBouquetID);

		try {
			$rBouquet = self::getById($rBouquetID);

			if (!$rBouquet) {
				return;
			}

			if ($rType == 'stream') {
				$rColumn = 'bouquet_channels';
			} elseif ($rType == 'movie') {
				$rColumn = 'bouquet_movies';
			} elseif ($rType == 'radio') {
				$rColumn = 'bouquet_radios';
			} else {
				$rColumn = 'bouquet_series';
			}

			$rChanged = false;
			// A column that is empty or holds no list is a list with nothing in it.
			$rChannels = json_decode((string) $rBouquet[$rColumn], true);
			$rChannels = AdminHelpers::confirmIDs(is_array($rChannels) ? $rChannels : []);

			foreach ($rIDs as $rID) {
				if (($rKey = array_search($rID, $rChannels)) !== false) {
					unset($rChannels[$rKey]);
					$rChanged = true;
				}
			}

			if ($rChanged) {
				$db->query('UPDATE `bouquets` SET `' . $rColumn . '` = ? WHERE `id` = ?;', '[' . implode(',', array_map('intval', $rChannels)) . ']', $rBouquetID);
			}
		} finally {
			self::unlock($rBouquetID);
		}
	}
}

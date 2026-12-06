<?php

namespace XcVm\Domain\Line;

use XcVm\Core\Util\AdminHelpers;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * LineRepository — line repository
 *
 * @package XC_VM_Domain_Line
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class LineRepository {
	use DatabaseAware;

	/**
	 * Bulk delete lines by id.
	 *
	 * @param int[] $rIDs Line ids.
	 * @return bool True on success.
	 */
	public static function deleteMany(array $rIDs) {
		$db = self::db();
		$rIDs = AdminHelpers::confirmIDs($rIDs);

		if (0 >= count($rIDs)) {
			return false;
		}

		$db->query('DELETE FROM `lines` WHERE `id` IN (' . implode(',', $rIDs) . ');');
		// After the rows are gone, as in LineService::deleteLineById().
		LineService::deleteLinesSignal($rIDs);
		$db->query('DELETE FROM `lines_logs` WHERE `user_id` IN (' . implode(',', $rIDs) . ');');
		$db->query('UPDATE `lines_activity` SET `user_id` = 0 WHERE `user_id` IN (' . implode(',', $rIDs) . ');');

		// A deleted line loses its live sessions, as one deleted on its own does.
		foreach ($rIDs as $rID) {
			LineService::closeLineConnections(intval($rID));
		}

		$rPairIDs = [];
		$db->query('SELECT `id` FROM `lines` WHERE `pair_id` IN (' . implode(',', $rIDs) . ');');

		foreach ($db->get_rows() as $rRow) {
			if ($rRow['id'] > 0 && !in_array($rRow['id'], $rPairIDs)) {
				$rPairIDs[] = $rRow['id'];
			}
		}

		if (count($rPairIDs) > 0) {
			$db->query('UPDATE `lines` SET `pair_id` = null WHERE `id` IN (' . implode(',', array_map('intval', $rPairIDs)) . ');');
			LineService::updateLinesSignal($rPairIDs);
		}

		return true;
	}

	/**
	 * Get the available line output formats.
	 *
	 * @return array Output format definitions.
	 */
	public static function getOutputFormats() {
		$db = self::db();
		$db->query('SELECT * FROM `output_formats` ORDER BY `access_output_id` ASC;');
		return (0 < $db->num_rows() ? $db->get_rows() : []);
	}
}

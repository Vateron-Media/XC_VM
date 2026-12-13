<?php

namespace XcVm\Public\Controllers\Admin;

use XcVm\Core\Http\RequestManager;
use XcVm\Domain\Vod\Catalog\SeriesService;

/**
 * EpisodeListController — список эпизодов.
 *
 * @renders Views/admin/episodes.php
 *
 * @package XC_VM_Public_Controllers_Admin
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class EpisodeListController extends BaseAdminController {
	public function index() {
		$this->requirePermission();

		global $db;

		$rAudioCodecs = $rVideoCodecs = [];

		$db->query('SELECT DISTINCT(`audio_codec`) FROM `streams_servers` LEFT JOIN `streams` ON `streams`.`id` = `streams_servers`.`stream_id` WHERE `audio_codec` IS NOT NULL AND `type` = 5 ORDER BY `audio_codec` ASC;');
		foreach ($db->get_rows() as $rRow) {
			$rAudioCodecs[] = $rRow['audio_codec'];
		}

		$db->query('SELECT DISTINCT(`video_codec`) FROM `streams_servers` LEFT JOIN `streams` ON `streams`.`id` = `streams_servers`.`stream_id` WHERE `video_codec` IS NOT NULL AND `type` = 5 ORDER BY `video_codec` ASC;');
		foreach ($db->get_rows() as $rRow) {
			$rVideoCodecs[] = $rRow['video_codec'];
		}

		// episodes?series=<id> (the series list, an episode's Back, the search):
		// the page opens on that series, shown as the filter's choice.
		$rSeries = (int) RequestManager::get('series') > 0 ? (SeriesService::getById((int) RequestManager::get('series')) ?: null) : null;

		$this->setTitle('Episodes');
		$this->render('episodes', ['rAudioCodecs' => $rAudioCodecs, 'rVideoCodecs' => $rVideoCodecs, 'rSeries' => $rSeries]);
	}
}

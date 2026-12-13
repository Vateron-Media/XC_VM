<?php

namespace XcVm\Cli\CronJobs;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Vod\Catalog\SeriesService;

/**
 * SeriesCronJob — series cron job
 *
 * @package XC_VM_CLI_CronJobs
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class SeriesCronJob implements CommandInterface {
	use CronTrait;

	public function getName(): string {
		return 'cron:series';
	}

	public function getDescription(): string {
		return 'Cron: update series playlists and scan bouquets';
	}

	public function execute(array $rArgs): int {
		if (!$this->assertRunAsXcVm()) {
			return 1;
		}

		$this->setProcessTitle('XC_VM[Series]');
		$this->acquireCronLock();

		$this->loadCron();

		@unlink($this->rIdentifier);

		return 0;
	}

	private function loadCron(): void {
		global $db;

		if (time() - SettingsManager::get('cc_time') < 3600) {
			return;
		}

		$db->query('UPDATE `settings` SET `cc_time` = ?;', time());
		$db->query('SELECT `id`, `stream_display_name`, `series_no`, `stream_source` FROM `streams` WHERE `type` = 3 AND `series_no` <> 0;');

		if ($db->num_rows() > 0) {
			foreach ($db->get_rows() as $rRow) {
				// generatePlaylist() returns a flat list of `vod:<id>` sources (or []),
				// not a ['success' => .., 'sources' => ..] shape.
				$rSources = SeriesService::generatePlaylist(intval($rRow['series_no']));
				$rSourceArray = json_decode($rRow['stream_source'], true);
				if (!is_array($rSourceArray)) {
					$rSourceArray = [];
				}
				// Rewrite whenever the episode list differs in any way — added,
				// removed, or reordered — including when it is now empty, so a created
				// channel never keeps deleted or misordered episodes.
				if ($rSources !== $rSourceArray) {
					// Signal the cluster and report success only once the write lands:
					// a failed write leaves the old sources, so the next run retries.
					if ($db->query('UPDATE `streams` SET `stream_source` = ? WHERE `id` = ?;', json_encode($rSources, JSON_UNESCAPED_UNICODE), $rRow['id'])) {
						// The created channel's sources: the nodes that run it build from them.
						EventDispatcher::dispatch(new StreamsChangedEvent([intval($rRow['id'])]));
						echo 'Updated: ' . $rRow['stream_display_name'] . "\n";
					}
				}
			}
		}

		BouquetService::scan();
	}
}

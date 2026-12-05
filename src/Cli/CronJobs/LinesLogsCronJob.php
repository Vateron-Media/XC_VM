<?php

namespace XcVm\Cli\CronJobs;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\LogSink;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * LinesLogsCronJob — lines logs cron job
 *
 * @package XC_VM_CLI_CronJobs
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class LinesLogsCronJob implements CommandInterface {
	use DatabaseAware;
	use CronTrait;

	/** Most rows per INSERT. */
	private const IMPORT_BATCH = 1000;

	/** Most spool bytes per INSERT: oversized rows still keep it far below max_allowed_packet (16M). */
	private const IMPORT_BYTES = 4194304;

	/** Spool keys, in `lines_logs` column order. */
	private const KEYS = ['stream_id', 'user_id', 'action', 'query_string', 'user_agent', 'user_ip', 'extra_data', 'time'];

	public function getName(): string {
		return 'cron:lines_logs';
	}

	public function getDescription(): string {
		return 'Cron: import client request logs into DB';
	}

	public function execute(array $rArgs): int {
		if (!$this->assertRunAsXcVm()) {
			return 1;
		}

		$this->initCron('XC_VM[Lines Logs]');
		$this->loadCron();

		return 0;
	}

	private function loadCron(): void {
		$this->importFile(LOGS_TMP_PATH . 'client_request.log');
	}

	/**
	 * Import a spool, claimed by renaming it to <spool>.import so rows written
	 * meanwhile start a fresh spool. A claim left by a run that died mid-import
	 * goes first. A failed batch and what follows it stay for the next run.
	 *
	 * @param string $rLog Spool path.
	 * @return int Rows inserted.
	 */
	private function importFile(string $rLog): int {
		$rClaimed = $rLog . '.import';
		$rCount = 0;

		if (file_exists($rClaimed)) {
			$rCount += $this->parseLog($rClaimed);
			clearstatcache(true, $rClaimed);
			if (@stat($rClaimed) !== false) {
				return $rCount;
			}
		}
		if (file_exists($rLog) && rename($rLog, $rClaimed)) {
			$rCount += $this->parseLog($rClaimed);
		}

		return $rCount;
	}

	/** Insert every row of a claimed spool, up to IMPORT_BATCH rows or IMPORT_BYTES per INSERT, then delete it. */
	private function parseLog(string $rLog): int {
		$rRows = [];
		$rCount = $rBytes = $rBatchAt = 0;

		$rFP = fopen($rLog, 'r');
		if ($rFP === false) {
			return 0;
		}
		while (($rRaw = fgets($rFP)) !== false) {
			$rLine = trim($rRaw);
			if (empty($rLine)) {
				continue;
			}
			$rLine = json_decode(base64_decode($rLine), true);
			if (!is_array($rLine)) {
				continue;
			}
			$rRows[] = $rLine;
			$rBytes += strlen($rRaw);
			if (count($rRows) >= self::IMPORT_BATCH || $rBytes >= self::IMPORT_BYTES) {
				$rWritten = $this->insertBatch($rRows);
				if ($rWritten === 0) {
					$this->keepFrom($rFP, $rLog, $rBatchAt);
					return $rCount;
				}
				$rCount += $rWritten;
				$rRows = [];
				$rBytes = 0;
				$rBatchAt = (int) ftell($rFP);
			}
		}

		if ($rRows !== []) {
			$rWritten = $this->insertBatch($rRows);
			if ($rWritten === 0) {
				$this->keepFrom($rFP, $rLog, $rBatchAt);
				return $rCount;
			}
			$rCount += $rWritten;
		}
		fclose($rFP);
		unlink($rLog);

		return $rCount;
	}

	/** Keep only the refused batch and following rows in a claimed spool. */
	private function keepFrom($rFP, string $rLog, int $rFrom): void {
		$rRest = $rLog . '.rest';
		$rOut = @fopen($rRest, 'wb');
		if ($rOut !== false) {
			$rCopied = fseek($rFP, $rFrom) === 0 && stream_copy_to_stream($rFP, $rOut) !== false;
			$rClosed = fclose($rOut);
			if ($rCopied && $rClosed && @rename($rRest, $rLog)) {
				fclose($rFP);
				return;
			}
			@unlink($rRest);
		}
		fclose($rFP);
	}

	/** Insert one batch into `lines_logs`. */
	private function insertBatch(array $rRows): int {
		$rColumns = LogSink::TYPES['client'][1];
		$rMapped = [];
		foreach ($rRows as $rLine) {
			// Spool keys map onto the columns in order (action → client_status,
			// user_ip → ip, time → date); a missing key is written as ''.
			$rMapped[] = array_combine($rColumns, array_map(static fn($rKey) => (string) ($rLine[$rKey] ?? ''), self::KEYS));
		}

		if (!LogSink::write('client', $rMapped, self::db())) {
			return 0;
		}

		return count($rRows);
	}
}

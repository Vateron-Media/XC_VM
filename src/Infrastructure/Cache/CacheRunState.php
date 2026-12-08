<?php

namespace XcVm\Infrastructure\Cache;

/**
 * CacheRunState — whether cron:cache_engine's scheduled runs finish cleanly,
 * told by empty marker files in the cache directory: on a full tmpfs touch and
 * unlink still work where a write does not.
 *
 * A run that starts while the previous one never finished (killed by the next
 * run, a restart, an update) or ended failed leaves STALLED until a run
 * finishes cleanly. Workers use FAILED.<run id>; only the scheduled coordinator
 * publishes their outcome to FAILED, which the dashboard reads.
 *
 * @package XC_VM_Infrastructure_Cache
 */
class CacheRunState {
	public const FAILED = 'cache_engine_failed';

	public const UNFINISHED = 'cache_engine_unfinished';

	public const STALLED = 'cache_engine_stalled';

	/** Give each full run its own worker marker; only scheduled runs change the dashboard's trail. */
	public static function started(string $rDir, bool $rScheduled = true): string {
		$rID = bin2hex(random_bytes(16));
		if ($rScheduled) {
			@touch($rDir . (is_file($rDir . self::UNFINISHED) || is_file($rDir . self::FAILED) ? self::STALLED : self::UNFINISHED));
			@unlink($rDir . self::FAILED);
		}
		return $rID;
	}

	/** A standalone worker without a coordinator keeps the legacy marker. */
	public static function failurePath(string $rDir, ?string $rRunID = null): string {
		return $rDir . self::FAILED . ($rRunID !== null ? '.' . $rRunID : '');
	}

	/** Publish scheduled health and remove only this coordinator's worker marker. */
	public static function finished(string $rDir, bool $rFailed, ?string $rRunID = null, bool $rScheduled = true): void {
		if ($rScheduled) {
			if ($rFailed) {
				@touch($rDir . self::FAILED);
			} else {
				@unlink($rDir . self::FAILED);
				@unlink($rDir . self::UNFINISHED);
				@unlink($rDir . self::STALLED);
			}
		}
		if ($rRunID !== null) {
			@unlink(self::failurePath($rDir, $rRunID));
		}
	}

	/** The cache is off: no run to judge. */
	public static function clear(string $rDir): void {
		foreach ([self::FAILED, self::UNFINISHED, self::STALLED] as $rName) {
			@unlink($rDir . $rName);
		}
	}

	/** @return array{failed: bool, stalled: bool} */
	public static function state(string $rDir): array {
		clearstatcache();
		return ['failed' => is_file($rDir . self::FAILED), 'stalled' => is_file($rDir . self::STALLED)];
	}
}

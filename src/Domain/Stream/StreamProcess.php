<?php

namespace XcVm\Domain\Stream;

use XcVm\Core\Cache\FileCache;
use XcVm\Core\Cluster\DataPlane;
use XcVm\Core\Cluster\NodeFlows;
use XcVm\Core\Cluster\NodeLease;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Core\Cluster\QueueSink;
use XcVm\Core\Cluster\ReplicaStreamCache;
use XcVm\Core\Cluster\SignalDispatcher;
use XcVm\Core\Cluster\StreamRuntime;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Diagnostics\DiagnosticsService;
use XcVm\Core\Http\CurlClient;
use XcVm\Core\License\LicenseGate;
use XcVm\Core\Module\SourceDriverInterface;
use XcVm\Core\Module\SourceDriverRegistry;
use XcVm\Core\Process\ProcessManager;
use XcVm\Core\Util\AtomicFile;
use XcVm\Core\Util\NetworkUtils;
use XcVm\Core\Util\StreamUtils;
use XcVm\Infrastructure\Database\DatabaseAware;
use XcVm\Streaming\Codec\FfmpegPaths;
use XcVm\Streaming\Codec\FFprobeRunner;
use XcVm\Streaming\Fanout\FanoutClient;
use XcVm\Streaming\Fanout\IngestFeeder;
use XcVm\Streaming\Health\ProcessChecker;

/**
 * StreamProcess — stream process
 *
 * @package XC_VM_Domain_Stream
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class StreamProcess {
	use DatabaseAware;

	/**
	 * Write stream action log to file
	 *
	 * Migrated from CoreUtilities::streamLog()
	 *
	 */
	public static function streamLog(int $rStreamID, int $rServerID, string $rAction, string $rSource = '') {
		if (SettingsManager::get('save_restart_logs') != 0) {
			$rData = ['server_id' => $rServerID, 'stream_id' => $rStreamID, 'action' => $rAction, 'source' => $rSource, 'time' => time()];
			file_put_contents(LOGS_TMP_PATH . 'stream_log.log', base64_encode(json_encode($rData)) . "\n", FILE_APPEND);
		}
	}

	/**
	 * Clear cached runtime data for the given stream sources.
	 *
	 * @param array $rSources Source identifiers.
	 * @return void
	 */
	public static function deleteCache(array $rSources) {
		foreach ($rSources as $rSource) {
			if (file_exists(CACHE_TMP_PATH . hash('sha256', $rSource))) {
				unlink(CACHE_TMP_PATH . hash('sha256', $rSource));
			}
		}
	}

	/**
	 * Queue a channel to be started (optionally on a specific server).
	 *
	 * @param int      $rStreamID Stream id.
	 * @param int|null $rServerID Target server id, or null for the default.
	 * @return bool False when the node could not queue it (mode 2 without the CONTENT flow).
	 */
	public static function queueChannel(int $rStreamID, ?int $rServerID = null) {
		return QueueSink::enqueue('channel', [$rStreamID], $rServerID ?: (int) SERVER_ID);
	}

	/**
	 * Create the runtime channel entry for a stream.
	 *
	 * @param int $rStreamID Stream id.
	 * @return mixed Creation result.
	 */
	public static function createChannel(int $rStreamID) {
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php created ' . intval($rStreamID) . ' >/dev/null 2>/dev/null &');
		return true;
	}

	/**
	 * Whether anything is watching this stream on this server: its PHP monitor
	 * (verified by command line, as ever), or the fanout supervisor. For a
	 * supervised stream `monitor_pid` names the daemon, which the PHP check
	 * rightly rejects — so "no PHP monitor" must not be read as "unwatched", or
	 * the caller starts a second watchdog for a stream that already has one.
	 *
	 * @param int $rStreamID  Stream id.
	 * @param mixed $rMonitorPID The stream's recorded monitor pid.
	 */
	public static function isWatched(int $rStreamID, mixed $rMonitorPID): bool {
		if (ProcessManager::isMonitorAlive($rMonitorPID, $rStreamID)) {
			return true;
		}
		return FanoutClient::isSupervised(intval($rStreamID)) === true;
	}

	/**
	 * Take the start of a stopped on-demand stream for this viewer alone.
	 *
	 * Viewers who reach a stopped on-demand stream together each found it
	 * unwatched — a new monitor takes a few hundred milliseconds to show up — and
	 * each started one: the later viewer deleted the pid files the earlier
	 * monitor had just written, both monitors missed each other, and each
	 * launched a producer. Two connections to a source that often allows one, so
	 * they kicked each other off. Held around the check and the start, the others
	 * wait here and then find the stream started. A viewer that dies releases it.
	 *
	 * @param int $rStreamID Stream id.
	 * @return resource|null The held lock, for unlockOnDemandStart(); null when
	 *                       it cannot be taken (the caller goes on unserialised).
	 */
	public static function lockOnDemandStart(int $rStreamID) {
		$rLock = @fopen(STREAMS_PATH . intval($rStreamID) . '_.start', 'c');
		if ($rLock === false) {
			return null;
		}
		if (!flock($rLock, LOCK_EX)) {
			fclose($rLock);
			return null;
		}
		return $rLock;
	}

	/**
	 * Release what lockOnDemandStart() took.
	 *
	 * @param resource|null $rLock The lock, or null.
	 * @return void
	 */
	public static function unlockOnDemandStart($rLock) {
		if (is_resource($rLock)) {
			flock($rLock, LOCK_UN);
			fclose($rLock);
		}
	}

	/** startMonitor(): the stream was handed to the fanout daemon's supervisor. */
	public const MONITOR_FANOUT = 'fanout';
	/** startMonitor(): a PHP watchdog (`console.php monitor`) was started for it. */
	public const MONITOR_PHP = 'php';

	/** startMonitor(): nothing was started, the node is fenced past its drain (NodeLease). */
	public const MONITOR_FENCED = 'fenced';

	/**
	 * Is this node a serve-only LB? It recognises itself by the Part A marker
	 * `CONFIG_PATH/cluster/serve_only` (the same signal RootSignalsCronJob reads),
	 * written by the install as xc_vm. On such a node the Go agent + daemon own
	 * every stream's lifecycle, so PHP starts and monitors none.
	 */
	public static function nodeServeOnly(): bool {
		return defined('CONFIG_PATH') && is_file(CONFIG_PATH . 'cluster/serve_only');
	}

	/**
	 * Start watching a live stream: hand it to the fanout daemon's supervisor
	 * when this server supervises (see superviseStream()), otherwise start the
	 * PHP watchdog for it.
	 *
	 * @param int $rStreamID Stream id.
	 * @param int $rRestart  Truthy to restart what is running rather than take it as it is.
	 * @return string MONITOR_FANOUT or MONITOR_PHP — which one now watches it —
	 *                or MONITOR_FENCED when nothing may start here.
	 */
	public static function startMonitor(int $rStreamID, int $rRestart = 0) {
		// A node fenced past its drain releases its producers (plan, section 9,
		// FENCED; cron:streams) and starts none, whoever asks, until it lifts.
		if (NodeLease::refusesEverything()) {
			return self::MONITOR_FENCED;
		}
		if (NodeRole::refusesConnects() && !StreamSource::local()) {
			return self::MONITOR_FENCED;
		}
		// A serve-only LB relays a loopback stream (parent_id > 0) through its Go
		// agent (which registers the node-local relay URL with the puller), not a
		// PHP LoopbackCommand. Leave it to the agent/daemon before the supervise/PHP
		// paths, or the daemon would be double-fed (PHP push + puller pull). The row
		// is read via StreamSource (the replica on a serve-only LB, which has no
		// MySQL) — never self::db(), which would throw there.
		if (self::nodeServeOnly()) {
			$rOwn = StreamSource::serverRow(intval($rStreamID));
			if ($rOwn !== null && (int) ($rOwn['parent_id'] ?? 0) > 0) {
				return self::MONITOR_FANOUT;
			}
		}
		if (self::superviseStream(intval($rStreamID), (bool) $rRestart)) {
			return self::MONITOR_FANOUT;
		}
		// The PHP monitor takes it. A stream the daemon still supervises — its
		// supervision since turned off, or the daemon refusing it now — is taken
		// back first: otherwise the new monitor would find it supervised and stand
		// down, and a restart would do nothing. This ends its producer; a running
		// encoder cannot be handed back to PHP without a restart.
		FanoutClient::release(intval($rStreamID));
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php monitor ' . intval($rStreamID) . ' ' . intval($rRestart) . ' >/dev/null 2>/dev/null &');
		return self::MONITOR_PHP;
	}

	/**
	 * Start the pre-fanout proxy producer (ProxyCommand) for a proxy stream.
	 * Used by live.php only while fanout is switched off (FanoutMode).
	 *
	 * @param int $rStreamID Stream id.
	 * @return bool Always true (the producer is started in the background).
	 */
	public static function startProxy($rStreamID) {
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php proxy ' . intval($rStreamID) . ' >/dev/null 2>/dev/null &');
		return true;
	}

	/**
	 * Start thumbnail generation for a stream.
	 *
	 * @param int $rStreamID Stream id.
	 * @return mixed Start result.
	 */
	public static function startThumbnail(int $rStreamID) {
		if (NodeLease::refusesEverything()) {
			return false; // fenced: nothing starts here (plan, section 9, FENCED)
		}
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php thumbnail ' . intval($rStreamID) . ' >/dev/null 2>/dev/null &');
		return true;
	}

	/**
	 * Insert a cache-invalidation signal for the main server once — skips the
	 * insert when an identical pending signal already exists. Shared by
	 * updateStream / updateStreams.
	 *
	 * @param array $rCustomData Signal payload (type + id/ids).
	 * @return void
	 */
	private static function insertCacheSignalOnce(array $rCustomData) {
		SignalDispatcher::cache(intval(ConnectionTracker::getMainID()), $rCustomData, true, false, self::db());
	}

	/**
	 * Push a stream's configuration update to its server.
	 *
	 * @param int  $rStreamID Stream id.
	 * @param bool $rForce    Force the update even if unchanged.
	 * @return mixed Update result.
	 */
	public static function updateStream(int $rStreamID, bool $rForce = false) {
		if (!SettingsManager::get('enable_cache')) {
			return false;
		}
		if (NodeFlows::on(NodeFlows::STREAMS)) {
			// The node's state reaches MAIN as events; MAIN refreshes the
			// stream's cache when it applies them (EventIngest), so the node
			// writes no signal into MAIN's database.
			return true;
		}
		self::insertCacheSignalOnce(['type' => 'update_stream', 'id' => $rStreamID]);
		return true;
	}

	/**
	 * Push configuration updates for multiple streams.
	 *
	 * @param int[] $rStreamIDs Stream ids.
	 * @return void
	 */
	public static function updateStreams(array $rStreamIDs) {
		if (!SettingsManager::get('enable_cache')) {
			return;
		}
		if (NodeFlows::on(NodeFlows::STREAMS)) {
			// As updateStream(): MAIN refreshes the streams' cache from the node's events.
			return;
		}
		self::insertCacheSignalOnce(['type' => 'update_streams', 'id' => $rStreamIDs]);
	}

	/**
	 * A stream's own transcode attributes (profile -1): no form writes them,
	 * any POST to a stream saves them, and parseTranscode() puts them in the
	 * shell line as they are. Keep `-option => value` pairs only, the value
	 * re-quoted; the structured ones (gpu, logo) come from a profile.
	 *
	 * @param mixed $rJSON The `transcode_attributes` column.
	 * @return array
	 */
	private static function customTranscodeAttributes(mixed $rJSON): array {
		$rAttributes = [];
		$rDecoded = json_decode((string) $rJSON, true);
		foreach ((is_array($rDecoded) ? $rDecoded : []) as $rKey => $rValue) {
			if (is_string($rValue) && preg_match('/^-[A-Za-z0-9_:.\-]+$/D', (string) $rKey)) {
				$rAttributes[$rKey] = StreamUtils::shellArguments($rValue);
			}
		}
		return $rAttributes;
	}

	/**
	 * Build the `-filter_complex` logo/overlay input from transcode attributes.
	 *
	 * Attribute 16 carries the logo (val/pos), 17 enables deinterlace (yadif) and
	 * 9 an optional scale. Attribute 16 is consumed (unset in place) so it is not
	 * also emitted as a plain ffmpeg flag. Shared by createChannelItem, startMovie
	 * and startStream, which previously inlined this block verbatim.
	 *
	 * Attribute 16 without a logo path is a profile saved by an earlier version
	 * that deinterlaces and scales with no logo: attribute 9 then becomes the one
	 * `-vf` chain of both, as ProfileService stores it now.
	 *
	 * @param array $rTranscodeAttributes Transcode attributes (attr 16 unset in place).
	 * @param bool  $rLoopback            Loopback streams never overlay a logo.
	 * @return string `-i <logo> -filter_complex "..."`, or '' when no logo applies.
	 */
	private static function buildLogoFilterOptions(array &$rTranscodeAttributes, bool $rLoopback) {
		if (!isset($rTranscodeAttributes[16]) || $rLoopback) {
			return '';
		}
		$rAttr = $rTranscodeAttributes;
		$rLogoPath = (string) ($rAttr[16]['val'] ?? '');
		$rPos = (isset($rAttr[16]['pos']) && $rAttr[16]['pos'] !== '10:10') ? $rAttr[16]['pos'] : '10:main_h-overlay_h-10';

		$rChain = [];
		$rBase = '[0:v]';
		$rVideoFilters = [];
		if (isset($rAttr[17])) {
			$rVideoFilters[] = 'yadif';
		}
		if (isset($rAttr[9]['val']) && (string) $rAttr[9]['val'] !== '') {
			$rVideoFilters[] = 'scale=' . $rAttr[9]['val'];
		}

		// A profile saved by an earlier version that deinterlaces and scales
		// without a logo stores attribute 16 too, with no path. There is no
		// second input then: the two filters are one chain on the source, a
		// plain video filter of every output.
		if ($rLogoPath === '') {
			unset($rTranscodeAttributes[16]);
			if ($rVideoFilters !== []) {
				unset($rTranscodeAttributes[17]);
				$rTranscodeAttributes[9] = '-vf "' . addcslashes(implode(',', $rVideoFilters), '"$`\\') . '"';
			}
			return '';
		}

		if ($rVideoFilters !== []) {
			$rChain[] = $rBase . implode(',', $rVideoFilters) . '[bg]';
			$rBase = '[bg]';
		}

		$rChain[] = '[1:v]scale=250:-1[logo]';
		$rChain[] = $rBase . '[logo]overlay=' . $rPos;

		unset($rTranscodeAttributes[16]);
		// The scaling and the position are the profile's own text: escaped for the quotes they sit in.
		return '-i ' . escapeshellarg($rLogoPath) . ' -filter_complex "' . addcslashes(implode('; ', $rChain), '"$`\\') . '"';
	}

	/**
	 * Detect a CUVID hardware decoder for the source when GPU transcoding is on.
	 *
	 * Returns `-c:v <codec>_cuvid` for a known GPU-decodable codec, otherwise ''.
	 * Shared by createChannelItem and startMovie.
	 *
	 * @param string $rGpuOptions GPU command from the profile ('' = CPU path).
	 * @param string $rSourcePath Source URL/path to probe.
	 * @return string CUVID input-codec flag, or ''.
	 */
	private static function resolveGpuInputCodec(string $rGpuOptions, string $rSourcePath) {
		if (empty($rGpuOptions)) {
			return '';
		}
		$rFFProbeOutput = FFprobeRunner::probeStream($rSourcePath);
		if (in_array($rFFProbeOutput['codecs']['video']['codec_name'], ['h264', 'hevc', 'mjpeg', 'mpeg1', 'mpeg2', 'mpeg4', 'vc1', 'vp8', 'vp9'])) {
			return '-c:v ' . $rFFProbeOutput['codecs']['video']['codec_name'] . '_cuvid';
		}
		return '';
	}

	/**
	 * Default audio and video codecs to stream copy when the profile left them unset.
	 * Shared by createChannelItem, startMovie and startStream.
	 *
	 * @param array $rTranscodeAttributes Transcode attributes (modified in place).
	 */
	private static function applyDefaultCopyCodecs(array &$rTranscodeAttributes) {
		if (!array_key_exists('-acodec', $rTranscodeAttributes)) {
			$rTranscodeAttributes['-acodec'] = 'copy';
		}
		if (!array_key_exists('-vcodec', $rTranscodeAttributes)) {
			$rTranscodeAttributes['-vcodec'] = 'copy';
		}
	}

	/**
	 * Build the ffmpeg subtitle import + metadata options for a VOD movie.
	 *
	 * Imports every configured subtitle as an extra input and maps each one into
	 * the output. Inputs are 0 = main source and 1..N = subtitles, so metadata
	 * targets `-map <i+1>`.
	 *
	 * Previously the metadata loop was nested inside the import loop and reused
	 * the same `$i`, which made the import loop run only once (first subtitle) yet
	 * still emit `-map` for every file — so multi-subtitle movies imported one
	 * track but mapped non-existent inputs. The two loops are now siblings.
	 *
	 * @param string|null $rSubtitlesJson `movie_subtitles` JSON from the stream row;
	 *                                    NULL for a movie or episode saved without subtitles.
	 * @param array       $rServers       Server registry (for remote subtitle fetch).
	 * @return array{0:string,1:string} [$rSubtitlesImport, $rSubtitlesMetadata].
	 */
	private static function buildSubtitleImport(?string $rSubtitlesJson, array $rServers) {
		$rSubtitles = json_decode((string) $rSubtitlesJson, true);
		$rSubtitlesImport = '';
		$rSubtitlesMetadata = '';
		if (!empty($rSubtitles) && !empty($rSubtitles['files']) && is_array($rSubtitles['files'])) {
			$rCount = count($rSubtitles['files']);
			for ($i = 0; $i < $rCount; $i++) {
				$rInputCharset = escapeshellarg($rSubtitles['charset'][$i]);
				if ($rSubtitles['location'] == SERVER_ID || self::isLocallyMountedPath((string) $rSubtitles['files'][$i])) {
					$rSubtitlesImport .= '-sub_charenc ' . $rInputCharset . ' -i ' . escapeshellarg($rSubtitles['files'][$i]) . ' ';
				} else {
					// URL-encode the raw path, then quote the whole URL for the shell.
					// (Encoding the already shell-quoted path sent the quotes along,
					// so the remote server looked up a filename that does not exist.)
					$rSubtitlesImport .= '-sub_charenc ' . $rInputCharset . ' -i ' . escapeshellarg(DataPlane::fileUrl($rServers, intval($rSubtitles['location']), (string) $rSubtitles['files'][$i])) . ' ';
				}
			}
			for ($i = 0; $i < $rCount; $i++) {
				// One argument each, whatever the name holds: through escapeshellcmd() a
				// space in it ("English SDH") split it, and ffmpeg read the rest as outputs.
				$rSubtitlesMetadata .= '-map ' . ($i + 1) . ' -metadata:s:s:' . $i . ' ' . escapeshellarg('title=' . $rSubtitles['names'][$i]) . ' -metadata:s:s:' . $i . ' ' . escapeshellarg('language=' . $rSubtitles['names'][$i]) . ' ';
			}
		}
		return [$rSubtitlesImport, $rSubtitlesMetadata];
	}

	/**
	 * Resolve the ffmpeg `-map` selection for a VOD transcode.
	 *
	 * A custom map (when set) wins; otherwise strip subtitles on request, else
	 * copy everything. Extracted from startMovie.
	 *
	 * @param string|null $rCustomMap       Admin custom map, or empty for the default.
	 * @param mixed       $rRemoveSubtitles Truthy (== 1) to drop subtitle streams.
	 * @return string The `-map ...` fragment.
	 */
	private static function resolveOutputMap(?string $rCustomMap, mixed $rRemoveSubtitles) {
		if (!empty($rCustomMap)) {
			return escapeshellcmd($rCustomMap) . ' -copy_unknown ';
		}
		if ($rRemoveSubtitles == 1) {
			return '-map 0:a -map 0:v';
		}
		return '-map 0 -copy_unknown ';
	}

	/**
	 * Pick the subtitle codec for a VOD target container. Extracted from startMovie.
	 *
	 * @param string $rContainer Target container (mp4/mkv/…).
	 * @return string ffmpeg subtitle codec: mov_text (mp4), srt (mkv), else copy.
	 */
	private static function subtitleCodecForContainer(string $rContainer) {
		if ($rContainer == 'mp4') {
			return 'mov_text';
		}
		if ($rContainer == 'mkv') {
			return 'srt';
		}
		return 'copy';
	}

	/**
	 * Whether a path recorded against another server ALSO resolves on this
	 * server's own filesystem — true for shared storage (SAN/NFS/bind-mount)
	 * that is mounted at an identical path on every node (Main + every LB).
	 *
	 * `stream_source` only ever records the server id the path was BROWSED
	 * from at import time (almost always Main, since only Main runs the admin
	 * UI) — it says nothing about whether the underlying storage is actually
	 * server-local or a shared mount. Callers used to treat "not the owning
	 * server id" as "must fetch over HTTP", which forces an LB to download the
	 * whole file via ffmpeg even when the exact same path is already mounted
	 * on it. Checking the real path first lets shared-mount files stay on the
	 * local/symlink path on every node instead of just the recorded owner.
	 *
	 * @param string $rPath Absolute filesystem path recorded in stream_source.
	 * @return bool
	 */
	private static function isLocallyMountedPath(string $rPath) {
		if ($rPath === '') {
			return false;
		}
		$rSharedPrefixes = SettingsManager::get('shared_mount_prefixes', []);
		foreach ($rSharedPrefixes as $rPrefix) {
			if ($rPrefix !== '' && strncmp($rPath, $rPrefix, strlen($rPrefix)) === 0) {
				return file_exists($rPath);
			}
		}
		return false;
	}

	/**
	 * Decide copy vs transcode per playlist item so the concat output is one
	 * uniform HLS variant. Target = $rProfile when the admin set one, else the
	 * most common fingerprint among items. ffmpeg will not flag a mismatch
	 * (mpegts carries mid-stream changes), so this proactive comparison is what
	 * keeps players from breaking on a codec/resolution switch.
	 *
	 * @param array<int, array{v:string,a:string}> $rItems
	 * @param array{v:string,a:string}|null $rProfile
	 * @return array<int, 'copy'|'transcode'>
	 */
	public static function channelItemPlan(array $rItems, ?array $rProfile = null): array {
		$rTarget = $rProfile ?? self::channelItemTarget($rItems);
		$rPlan = [];
		foreach ($rItems as $rI => $rIt) {
			// No valid target (every item unprobeable): nothing to normalize toward.
			$rPlan[$rI] = ($rTarget === null || ($rIt['v'] === $rTarget['v'] && $rIt['a'] === $rTarget['a'])) ? 'copy' : 'transcode';
		}
		return $rPlan;
	}

	/**
	 * Most common fingerprint among items, ignoring unprobeable ones (video part
	 * starts with `?`); ties resolve to first seen. Null when none is valid.
	 *
	 * @param array<int, array{v:string,a:string}> $rItems
	 * @return array{v:string,a:string}|null
	 */
	public static function channelItemTarget(array $rItems): ?array {
		$rCounts = [];
		foreach ($rItems as $rIt) {
			if (strncmp($rIt['v'], '?', 1) !== 0) {
				$rKey = $rIt['v'] . '|' . $rIt['a'];
				$rCounts[$rKey] = ($rCounts[$rKey] ?? 0) + 1;
			}
		}
		$rTarget = null;
		$rBestN = 0;
		foreach ($rItems as $rIt) { // iterate items (not $rCounts) so ties resolve to first-seen
			if (strncmp($rIt['v'], '?', 1) === 0) {
				continue;
			}
			$rN = $rCounts[$rIt['v'] . '|' . $rIt['a']];
			if ($rN > $rBestN) {
				$rBestN = $rN;
				$rTarget = $rIt;
			}
		}
		return $rTarget;
	}

	/**
	 * Real encoder arguments that normalize an item to the canonical target
	 * fingerprint (no-profile channels only). Never a stream copy.
	 *
	 * @param array{v:string,a:string} $rTarget
	 */
	public static function channelTranscodeArgs(array $rTarget): string {
		[$rVC, $rW, $rH, $rPix] = array_pad(explode(',', $rTarget['v']), 4, '');
		[$rAC, $rCh, $rRate] = array_pad(explode(',', $rTarget['a']), 3, '');
		$rVEnc = ['h264' => 'libx264', 'hevc' => 'libx265', 'mpeg2video' => 'mpeg2video', 'vp9' => 'libvpx-vp9', 'vp8' => 'libvpx'][$rVC] ?? 'libx264';
		$rAEnc = ['aac' => 'aac', 'mp2' => 'mp2', 'ac3' => 'ac3'][$rAC] ?? 'aac';
		$rPix = preg_match('/^[a-z0-9_]+$/', $rPix) ? $rPix : 'yuv420p';
		$rArgs = '-c:v ' . $rVEnc . ' -vf scale=' . min(7680, max(2, intval($rW))) . ':' . min(4320, max(2, intval($rH))) . ' -pix_fmt ' . $rPix
			. (in_array($rVEnc, ['libx264', 'libx265'], true) ? ' -preset veryfast -crf 23' : ' -b:v 4000k');
		return $rArgs . ' -c:a ' . $rAEnc . ' -ac ' . min(8, max(1, intval($rCh))) . ' -ar ' . min(192000, max(8000, intval($rRate))) . ' -b:a 128k';
	}

	/**
	 * A/V fingerprint of a FFprobeRunner::probeStream() result, for channelItemPlan().
	 * A failed probe yields a fingerprint no other item shares (so it is transcoded).
	 *
	 * @param array|false|null $rProbe
	 * @return array{v:string,a:string}
	 */
	public static function channelItemFingerprint($rProbe, string $rUnique = ''): array {
		$rV = $rProbe['codecs']['video'] ?? null;
		$rA = $rProbe['codecs']['audio'] ?? null;
		if (!is_array($rV) || !is_array($rA)) {
			return ['v' => '?' . $rUnique, 'a' => '?' . $rUnique];
		}
		return [
			'v' => ($rV['codec_name'] ?? '') . ',' . ($rV['width'] ?? '') . ',' . ($rV['height'] ?? '') . ',' . ($rV['pix_fmt'] ?? ''),
			'a' => ($rA['codec_name'] ?? '') . ',' . ($rA['channels'] ?? '') . ',' . ($rA['sample_rate'] ?? ''),
		];
	}

	/**
	 * Resolve a `vod:<streamId>` playlist entry to that VOD's encoded file on a server.
	 *
	 * @return string|null VOD_PATH.<id>.<container>, or null when the VOD has no
	 *                     encoded (stream_status 0, analysed) copy on $rServerId.
	 */
	public static function resolveVodSource(string $rEntry, int $rServerId): ?string {
		$rVodId = intval(substr($rEntry, 4));
		// Read through StreamSource so a mode-2 (api) node answers from its replica
		// and runtime store, never MAIN's MySQL (which it refuses): serverRow gives
		// this node's stream_status/to_analyze, plainRow gives the target container.
		$rServer = StreamSource::serverRow($rVodId, $rServerId);
		if ($rServer === null || intval($rServer['stream_status'] ?? 1) !== 0 || intval($rServer['to_analyze'] ?? 1) !== 0) {
			return null;
		}
		$rContainer = (string) (StreamSource::plainRow($rVodId)['target_container'] ?? '');
		return VOD_PATH . $rVodId . '.' . ($rContainer !== '' ? $rContainer : 'mp4');
	}

	/**
	 * Resolve a created-channel source string into [serverId, sourcePath].
	 *
	 * A plain string is a local path on this server. An `s:<serverId>:<path>`
	 * string references a file on another server; when that server is known —
	 * and the path is not also reachable locally via a shared mount, see
	 * isLocallyMountedPath() — it is rewritten to its getFile API URL,
	 * otherwise the raw path is kept. Extracted from createChannelItem. The
	 * `explode(':', …, 3)` limit keeps colons in the path intact.
	 *
	 * @param string $rSource  Source string (`path` or `s:<serverId>:<path>`).
	 * @param mixed  $rServers Server registry (array keyed by server id).
	 * @return array{0:int,1:string} [serverId, sourcePath]
	 */
	private static function resolveChannelSource(string $rSource, mixed $rServers) {
		if (strncmp($rSource, 'vod:', 4) === 0) {
			return [SERVER_ID, (string) self::resolveVodSource($rSource, SERVER_ID)];
		}
		if (substr($rSource, 0, 2) == 's:') {
			$rSplit = explode(':', $rSource, 3);
			$rServerID = intval($rSplit[1]);
			$rSourcePath = $rSplit[2];
			if ($rServerID != SERVER_ID && !self::isLocallyMountedPath($rSplit[2])) {
				if (is_array($rServers) && isset($rServers[$rServerID])) {
					$rSourcePath = DataPlane::fileUrl($rServers, $rServerID, $rSplit[2]);
				} else {
					$rSourcePath = $rSplit[2];
				}
			} else {
				// Either already local, or a shared-mount path that resolves
				// here too, report it as local so the symlink gate upstream
				// (createChannelItem's `$rServerID == SERVER_ID` check) fires.
				$rSourcePath = $rSplit[2];
				$rServerID = SERVER_ID;
			}
		} else {
			$rServerID = SERVER_ID;
			$rSourcePath = $rSource;
		}
		return [$rServerID, $rSourcePath];
	}

	/**
	 * Assemble the HLS/mpegts segmenter output arguments for a live stream.
	 *
	 * Pure string builder extracted from startStream. The caller still computes
	 * the conditional $rOptions, $rKeyFrames and $rInitTime and passes them in, so
	 * the control flow is unchanged.
	 *
	 * @param string $rOptions         Leading option placeholders ({MAP} {LLOD}).
	 * @param array  $rSegmentSettings seg_time / seg_list_size / seg_delete_threshold.
	 * @param string $rKeyFrames       Extra hls_flags (e.g. '+split_by_time') or ''.
	 * @param int    $rInitTime        hls_init_time seconds.
	 * @param int    $rStreamID        Stream id (segment/playlist filenames).
	 * @return string The `-f hls …` output fragment.
	 */
	private static function buildHlsMpegtsOutput(string $rOptions, array $rSegmentSettings, string $rKeyFrames, int $rInitTime, int $rStreamID) {
		return $rOptions . ' -individual_header_trailer 0 -f hls -hls_init_time ' . $rInitTime
			. ' -hls_time ' . intval($rSegmentSettings['seg_time'])
			. ' -hls_list_size ' . intval($rSegmentSettings['seg_list_size'])
			. ' -hls_delete_threshold ' . intval($rSegmentSettings['seg_delete_threshold'])
			. ' -hls_flags delete_segments+discont_start+omit_endlist' . $rKeyFrames
			. ' -hls_segment_type mpegts -hls_segment_filename "' . STREAMS_PATH . intval($rStreamID) . '_%d.ts" "'
			. STREAMS_PATH . intval($rStreamID) . '_.m3u8" ';
	}

	/**
	 * Same HLS output as {@see buildHlsMpegtsOutput()} but fanned through the
	 * `tee` muxer so the stream also feeds the xc_fanout daemon (ADR 0003, A2):
	 * slave 1 is the existing on-disk HLS, slave 2 pushes mpegts into the daemon's
	 * ingest socket. `onfail=ignore` on the daemon slave keeps the HLS output
	 * alive if the daemon is down/restarts (verified: ffmpeg "continuing with 1/2
	 * slaves"). Used only when the daemon accepted an ingest registration; a plain
	 * multi-output would abort ffmpeg entirely on a failed daemon output.
	 *
	 * The per-muxer flags move from `-flag value` form into the tee slave's
	 * `:flag=value` form; the leading {MAP}/{LLOD} options stay shared before
	 * `-f tee`.
	 *
	 * @param string $rIngestSock Daemon ingest socket (from FanoutClient::registerIngest()).
	 * @return string The `-f tee …` output fragment.
	 */
	private static function buildHlsTeeOutput($rOptions, $rSegmentSettings, $rKeyFrames, $rInitTime, $rStreamID, string $rIngestSock) {
		$rHls = '[f=hls'
			. ':hls_init_time=' . $rInitTime
			. ':hls_time=' . intval($rSegmentSettings['seg_time'])
			. ':hls_list_size=' . intval($rSegmentSettings['seg_list_size'])
			. ':hls_delete_threshold=' . intval($rSegmentSettings['seg_delete_threshold'])
			. ':hls_flags=delete_segments+discont_start+omit_endlist' . $rKeyFrames
			. ':hls_segment_type=mpegts'
			// NB: the flag-form output has `-individual_header_trailer 0`, but that
			// is a `segment`-muxer option the `hls` muxer ignores (silent no-op in
			// flag form; a FATAL "Unknown option" inside a tee slave). Omitted here.
			. ':hls_segment_filename=' . STREAMS_PATH . intval($rStreamID) . '_%d.ts'
			. ']' . STREAMS_PATH . intval($rStreamID) . '_.m3u8';
		$rDaemon = '[f=mpegts:onfail=ignore:mpegts_flags=+initial_discontinuity]unix:' . $rIngestSock;

		return $rOptions . ' -f tee "' . $rHls . '|' . $rDaemon . '"';
	}

	/**
	 * The output options a live-on-demand (LLOD) start adds for low latency.
	 *
	 * The encoder tune is chosen per encoder: `-tune zerolatency` is an x264/x265
	 * option, which NVENC rejects as an unknown tune value (failing the start) and
	 * a stream copy ignores; NVENC's equivalent is `-zerolatency 1`.
	 *
	 * @param array $rTranscodeAttributes Resolved transcode attributes.
	 * @return string Options for the {LLOD} placeholder.
	 */
	private static function llodOutputOptions(array $rTranscodeAttributes): string {
		$rCodec = $rTranscodeAttributes['-vcodec'] ?? 'copy';
		if (is_array($rCodec)) {
			$rCodec = $rCodec['cmd'] ?? ($rCodec['val'] ?? '');
		}
		$rCodec = strtolower(trim((string) $rCodec));
		$rTune = '';
		if (in_array($rCodec, ['libx264', 'libx265'], true)) {
			$rTune = '-tune zerolatency ';
		} elseif (substr($rCodec, -6) === '_nvenc') {
			$rTune = '-zerolatency 1 ';
		}
		return $rTune . '-strict experimental';
	}

	/**
	 * Wrap an FLV output target (local RTMP relay or external push URL) with the
	 * shared `-f flv -flvflags no_duration_filesize` options. Extracted from the
	 * two identical FLV output lines in startStream.
	 *
	 * @param string $rFLVOptions Leading option placeholders ({MAP} {AAC_FILTER}).
	 * @param string $rTarget     The rtmp:// URL, or the token a push URL takes.
	 * @return string The `… -f flv … <target> ` output fragment.
	 */
	private static function buildFlvOutput(string $rFLVOptions, string $rTarget) {
		return $rFLVOptions . ' -f flv -flvflags no_duration_filesize ' . $rTarget . ' ';
	}

	/**
	 * Resolve ffprobe/analysis timing for a live stream start.
	 *
	 * On-demand streams use the configured analysis window (capped for LLOD)
	 * and a per-stream or global probesize. The read
	 * timeout is derived from the analysis window plus the configured slack.
	 * Extracted from startStream.
	 *
	 * @param mixed $rOnDemand          server_info on_demand flag (== 1 → on-demand).
	 * @param mixed $rProbesizeOndemand Per-stream on-demand probesize (0 → default).
	 * @param bool  $rLLOD              Live-on-demand (shorter analysis window).
	 * @param array $rSettings          Global settings (analyze/probesize/slack).
	 * @return array{0:int,1:int,2:int} [probesize, analyzeDuration, timeout]
	 */
	private static function resolveProbeSettings(mixed $rOnDemand, mixed $rProbesizeOndemand, bool $rLLOD, array $rSettings) {
		if ($rOnDemand == 1) {
			$rProbesize = max(0, intval($rProbesizeOndemand)) ?: (max(0, intval($rSettings['probesize_ondemand'] ?? 0)) ?: 1000000);
			$rConfiguredAnalyze = abs(intval($rSettings['stream_max_analyze'] ?? 0)) ?: 10000000;
			$rAnalyseDuration = $rLLOD ? min(500000, $rConfiguredAnalyze) : $rConfiguredAnalyze;
		} else {
			$rAnalyseDuration = abs(intval($rSettings['stream_max_analyze']));
			$rProbesize = abs(intval($rSettings['probesize']));
		}
		$rTimeout = intval($rAnalyseDuration / 1000000) + $rSettings['probe_extra_wait'];
		return [$rProbesize, $rAnalyseDuration, $rTimeout];
	}

	/**
	 * Failover ordering for a stream's source list.
	 *
	 * Unless priority-backup mode is on, and when the last-used source is still
	 * in the list, rotate every source up to and including it to the end so the
	 * NEXT untried source leads (already-tried sources become fallbacks).
	 * Extracted from startStream.
	 *
	 * @param array  $rSources        Ordered source list.
	 * @param mixed  $rPriorityBackup priority_backup setting (== 1 → keep order).
	 * @param mixed  $rCurrentSource  Last-used source, or empty.
	 * @return array The (possibly) reordered source list, re-indexed.
	 */
	private static function rotateSourcesPastCurrent(array $rSources, mixed $rPriorityBackup, mixed $rCurrentSource) {
		if ($rPriorityBackup == 1 || empty($rCurrentSource)) {
			return $rSources;
		}
		$k = array_search($rCurrentSource, $rSources);
		if ($k === false) {
			return $rSources;
		}
		$i = 0;
		while ($i <= $k) {
			$rTemp = $rSources[$i];
			unset($rSources[$i]);
			$rSources[] = $rTemp;
			$i++;
		}
		return array_values($rSources);
	}

	/**
	 * Append an extra HTTP header line to a stream's ffmpeg argument list.
	 *
	 * If the list already carries a 'headers' entry, the line is appended to it
	 * (CRLF-separated); otherwise a new 'headers' fetch argument is added. Mirrors
	 * the X-XC_VM-* header injection repeated in startStream.
	 *
	 * @param array  $rArguments  Argument list (each entry an assoc array).
	 * @param string $rHeaderLine e.g. 'X-XC_VM-Detect:1'.
	 * @return array The argument list with the header applied.
	 */
	private static function appendHeaderArgument(array $rArguments, string $rHeaderLine) {
		$rApplied = false;
		foreach (array_keys($rArguments) as $rID) {
			if ($rArguments[$rID]['argument_key'] == 'headers') {
				$rArguments[$rID]['value'] .= "\r\n" . $rHeaderLine;
				$rApplied = true;
			}
		}
		if (!$rApplied) {
			$rArguments[] = ['value' => $rHeaderLine, 'argument_key' => 'headers', 'argument_cat' => 'fetch', 'argument_wprotocol' => 'http', 'argument_type' => 'text', 'argument_cmd' => "-headers '%s" . "\r\n" . "'"];
		}
		return $rArguments;
	}

	/**
	 * Derive the codec metadata persisted for a started live stream from its
	 * ffprobe output: player compatibility, audio/video codec names and the
	 * resolution snapped to the nearest standard height. Extracted from startStream.
	 *
	 * @param mixed $rFFProbeOutput ffprobe result (array with a 'codecs' entry) or anything else.
	 * @param mixed $rAllowHevc     player_allow_hevc setting, passed to the compatibility check.
	 * @return array{0:int,1:?string,2:?string,3:mixed} [compatible, audioCodec, videoCodec, resolution]
	 */
	private static function resolveStreamCodecMeta(mixed $rFFProbeOutput, mixed $rAllowHevc) {
		$rCompatible = 0;
		$rAudioCodec = $rVideoCodec = $rResolution = null;

		if (is_array($rFFProbeOutput) && isset($rFFProbeOutput['codecs']) && is_array($rFFProbeOutput['codecs'])) {
			$rCompatible = intval(DiagnosticsService::checkCompatibility($rFFProbeOutput, $rAllowHevc));
			$rAudioCodec = isset($rFFProbeOutput['codecs']['audio']['codec_name']) ? $rFFProbeOutput['codecs']['audio']['codec_name'] : null;
			$rVideoCodec = isset($rFFProbeOutput['codecs']['video']['codec_name']) ? $rFFProbeOutput['codecs']['video']['codec_name'] : null;
			$rResolution = isset($rFFProbeOutput['codecs']['video']['height']) ? $rFFProbeOutput['codecs']['video']['height'] : null;

			if ($rResolution) {
				$rResolution = StreamSorter::getNearest([240, 360, 480, 576, 720, 1080, 1440, 2160], $rResolution);
			}
		}

		return [$rCompatible, $rAudioCodec, $rVideoCodec, $rResolution];
	}

	/**
	 * The AAC ADTS-to-ASC bitstream filter, required when a copied AAC audio
	 * stream is muxed into a non-FLV container. Extracted from startStream.
	 *
	 * @param mixed $rContainer  ffprobe container name.
	 * @param mixed $rAudioCodec ffprobe audio codec name.
	 * @param mixed $rACodec     resolved output -acodec ('' when absent).
	 * @return string '-bsf:a aac_adtstoasc' when applicable, otherwise ''.
	 */
	private static function aacBitstreamFilter(mixed $rContainer, mixed $rAudioCodec, mixed $rACodec) {
		return (!stristr($rContainer, 'flv') && $rAudioCodec === 'aac' && $rACodec === 'copy') ? '-bsf:a aac_adtstoasc' : '';
	}

	/**
	 * Whether the stream's arguments request skipping ffprobe (skip_ffprobe == 1).
	 * Extracted from startStream.
	 *
	 * @param array $rArguments Stream arguments (each an assoc array).
	 * @return bool
	 */
	private static function hasSkipFFProbe(array $rArguments) {
		foreach ($rArguments as $rArg) {
			if ($rArg['argument_key'] == 'skip_ffprobe' && $rArg['value'] == 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The assumed ffprobe result used when ffprobe is skipped: a plain h264/aac
	 * mpegts stream. Extracted from startStream.
	 *
	 * @return array
	 */
	private static function skipFFProbeOutput() {
		return [
			'codecs' => [
				'video' => ['codec_name' => 'h264', 'codec_type' => 'video', 'height' => 1080],
				'audio' => ['codec_name' => 'aac', 'codec_type' => 'audio']
			],
			'container' => 'mpegts'
		];
	}

	/**
	 * Resume segment number for a delayed HLS stream, parsed from the existing
	 * delay playlist lines. Reads the last (or previous) line's "_<n>.ts" index
	 * and returns n+1; 0 when no index is found. Extracted from startStream.
	 *
	 * @param array $rLines    Playlist lines (>= 2, newest last).
	 * @param mixed $rStreamID Stream id; its "<id>_" marks the stream's own segment line.
	 * @return int Next segment number, or 0.
	 */
	private static function resolveDelaySegmentStart(array $rLines, mixed $rStreamID) {
		$rLast = $rLines[count($rLines) - 1];
		$rPrev = $rLines[count($rLines) - 2];
		$rTarget = stristr($rLast, $rStreamID . '_') ? $rLast : $rPrev;
		if (preg_match('/_(.*?)\.ts/', $rTarget, $rMatches)) {
			return intval($rMatches[1]) + 1;
		}
		return 0;
	}

	/**
	 * Delay sleep seconds for a stream: delay_minutes*60, reduced by ~10s per
	 * already-produced segment (never below 0). Extracted from startStream.
	 *
	 * @param mixed $rDelayMinutes Configured delay in minutes.
	 * @param int   $rSegmentStart Resume segment number (0 = fresh).
	 * @return int Seconds to sleep.
	 */
	private static function resolveDelaySleepTime(mixed $rDelayMinutes, int $rSegmentStart) {
		$rSleepTime = $rDelayMinutes * 60;
		if ($rSegmentStart > 0) {
			$rSleepTime -= ($rSegmentStart - 1) * 10;
			if ($rSleepTime <= 0) {
				$rSleepTime = 0;
			}
		}
		return $rSleepTime;
	}

	/**
	 * Generate and persist a fresh AES-128-CBC key + IV for a stream's HLS
	 * encryption (the _.key / _.iv sidecar files). Identical setup used by every
	 * launcher (startStream / startLoopback / startLLOD).
	 *
	 * @param int $rStreamID Stream id.
	 * @return void
	 */
	private static function writeStreamKeyIv(int $rStreamID) {
		$rKey = openssl_random_pseudo_bytes(16);
		file_put_contents(STREAMS_PATH . $rStreamID . '_.key', $rKey);
		$rIVSize = openssl_cipher_iv_length('AES-128-CBC');
		$rIV = openssl_random_pseudo_bytes($rIVSize);
		file_put_contents(STREAMS_PATH . $rStreamID . '_.iv', $rIV);
	}

	/**
	 * Clear a stream's leftover segments and stale PID file before a (re)launch.
	 * Shared preamble of the loopback / LLOD launchers.
	 *
	 * @param int $rStreamID Stream id.
	 * @return void
	 */
	private static function clearStreamPidSegments(int $rStreamID) {
		shell_exec('rm -f ' . STREAMS_PATH . intval($rStreamID) . '_*.ts');
		if (file_exists(STREAMS_PATH . $rStreamID . '_.pid')) {
			unlink(STREAMS_PATH . $rStreamID . '_.pid');
		}
	}

	/**
	 * Read a stream's PID from its sidecar file if present, else fall back to
	 * the named streams_servers column. Used when stopping a stream to locate
	 * the feed and monitor processes.
	 *
	 * @param int    $rStreamID Stream id.
	 * @param string $rColumn   Column to fall back to ('pid' or 'monitor_pid').
	 * @param string $rSuffix   Sidecar suffix ('_.pid' or '_.monitor').
	 * @return int PID, or 0 if none.
	 */
	private static function pidFromFileOrColumn(int $rStreamID, string $rColumn, string $rSuffix) {
		if (file_exists(STREAMS_PATH . $rStreamID . $rSuffix)) {
			$rPid = @file_get_contents(STREAMS_PATH . $rStreamID . $rSuffix);
			if ($rPid !== false) {
				return intval($rPid);
			}
		}
		if (StreamSource::local()) {
			return intval(StreamRuntime::get($rStreamID)[$rColumn] ?? 0);
		}
		$db = self::db();
		$db->query('SELECT `' . $rColumn . '` FROM `streams_servers` WHERE `server_id` = ? AND `stream_id` = ? LIMIT 1;', SERVER_ID, $rStreamID);
		$rStreamServer = $db->get_row();
		return intval($rStreamServer[$rColumn] ?? 0);
	}

	/** A failed background launch has no PID; never publish that stream as running. */
	private static function launchedPid(int $rStreamID): int {
		return max(0, intval(@file_get_contents(STREAMS_PATH . $rStreamID . '_.pid')));
	}

	/**
	 * Reset a stream's per-server runtime row to the stopped state — clear pid,
	 * source, codecs, status and analysis flags. Shared by the stop paths.
	 *
	 * @param int  $rStreamID    Stream id.
	 * @param bool $rWithMonitor Also clear monitor_pid (full stop vs. movie stop).
	 * @param bool $rKeepInfo    Keep stream_info: an idle on-demand stream's last
	 *                           probe is what an adaptive master lists it by (issue #61).
	 * @return void
	 */
	private static function resetStreamServerRow(int $rStreamID, bool $rWithMonitor = false, bool $rKeepInfo = false) {
		$rFields = ['bitrate' => null, 'current_source' => null, 'to_analyze' => 0, 'pid' => null, 'stream_started' => null, 'stream_info' => null, 'audio_codec' => null, 'video_codec' => null, 'resolution' => null, 'compatible' => 0, 'stream_status' => 0];
		if ($rWithMonitor) {
			$rFields['monitor_pid'] = null;
		}
		if ($rKeepInfo) {
			unset($rFields['stream_info']);
		}
		StreamStateWriter::update($rStreamID, intval(SERVER_ID), $rFields, self::db());
	}

	/**
	 * Assemble the live ffmpeg command string from prepared state. PURE: no
	 * probe/DB/shell/file I/O — the single source of truth for the live command,
	 * fed from $data instead of loop-local variables. The delay-playlist I/O and
	 * the segment-start/sleep computation stay in startStream and arrive via
	 * $data['segmentStart']/['delayActive'].
	 *
	 * @param array $data Prepared assembly inputs (see startStream call site).
	 * @return string The full shell command (ffmpeg + outputs + redirects + pid).
	 */
	private static function buildLive(array $data): string {
		$rStream = $data['stream'];
		$rSettings = $data['settings'];
		$rServers = $data['servers'];
		$rStreamID = $data['streamID'];
		$rStreamSource = $data['streamSource'];
		$rFetchOptions = $data['fetchOptions'];
		$rFFProbeOutput = $data['ffprobe'];
		$rProtocol = $data['protocol'];
		$rSource = $data['source'];
		$rSegmentSettings = $data['segmentSettings'];
		$rExternalPush = $data['externalPush'];
		$rProbesize = $data['probesize'];
		$rAnalyseDuration = $data['analyseDuration'];
		$rLLOD = $data['llod'];
		$rLoopback = $data['loopback'];
		$rSegmentStart = $data['segmentStart'];
		$rDelayActive = $data['delayActive'];
		$rFFMPEG_CPU = $data['ffmpegCpu'];
		$rFFMPEG_GPU = $data['ffmpegGpu'];

		$externalPushJson = $rStream['stream_info']['external_push'] ?? '[]';
		$rExternalPush = json_decode($externalPushJson, true);
		// ffmpeg writes progress reports to this local file; StreamsCronJob tails it.
		// (PHP-FPM cannot read ffmpeg's open-ended chunked progress POST, so the HTTP
		// /progress endpoint only ever ran at stream end -> speed was stuck at "1x".)
		$rProgressFile = STREAMS_PATH . intval($rStreamID) . '_.progress';
		// HTTP(S) input resilience: an HTTP source that drops the connection makes
		// ffmpeg exit ("Stream ends prematurely"), which the watchdog then kills and
		// restarts — turning a brief upstream hiccup into a full stream restart and
		// client re-buffering. Reconnecting keeps ffmpeg alive across drops instead
		// of dying. Applied to EVERY non-loopback http(s) live source (not just LLOD):
		// a flaky upstream flaps the watchdog the same way whether or not it is
		// on-demand. Guarded to HTTP(S): these options are http-protocol-only and a
		// fatal "Option not found" error on udp/rtmp/file inputs.
		$rReconnect = (!$rLoopback && is_string($rSource) && preg_match('#^https?://#i', $rSource))
			? '-reconnect 1 -reconnect_streamed 1 -reconnect_delay_max 5 '
			: '';
		// LLOD input flags: +discardcorrupt tolerates corrupt packets from the
		// source, +nobuffer stops the demuxer holding back what it read during
		// stream analysis. Both are demuxer (input) flags — +nobuffer used to sit
		// among the output options, where it does nothing. Scoped to the on-demand
		// (LLOD) path where they shipped.
		$rLLODInputFlags = $rReconnect . (($rLLOD && !$rLoopback) ? '-fflags +discardcorrupt+nobuffer ' : '');

		// Command-template defaults: only the non-custom_ffmpeg branch below
		// assigns these, yet the {MAP}/{GEN_PTS}/{READ_NATIVE} substitution and
		// the delay sleep read them unconditionally. Default them so the
		// custom_ffmpeg path (which skips the branch) stays defined.
		$rMap = '';
		$rGenPTS = '';
		$rReadNative = '';
		if (empty($rStream['stream_info']['custom_ffmpeg'])) {
			if ($rLoopback) {
				$rOptions = '{FETCH_OPTIONS}';
			} else {
				$rOptions = '{GPU} {FETCH_OPTIONS}';
			}

			if ($rStream['stream_info']['stream_all'] == 1) {
				$rMap = '-map 0 -copy_unknown ';
			} else {
				if (!empty($rStream['stream_info']['custom_map'])) {
					$rMap = escapeshellcmd($rStream['stream_info']['custom_map']) . ' -copy_unknown ';
				} else {
					if ($rStream['stream_info']['type_key'] == 'radio_streams') {
						$rMap = '-map 0:a? ';
					} else {
						$rMap = '';
					}
				}
			}

			if (($rStream['stream_info']['gen_timestamps'] == 1 || empty($rProtocol)) && $rStream['stream_info']['type_key'] != 'created_live') {
				$rGenPTS = '-fflags +genpts -async 1';
			} else {
				if (is_array($rFFProbeOutput) && isset($rFFProbeOutput['codecs']['audio']['codec_name']) && in_array($rFFProbeOutput['codecs']['audio']['codec_name'], ['ac3', 'eac3']) && $rSettings['dts_legacy_ffmpeg']) {
					$rFFMPEG_CPU = FfmpegPaths::legacy();
				}

				// Portable: the command keeps the {ffmpeg_cpu} token, so decide
				// -nofix_dts from the real binary of the stream's ffmpeg version
				// (ffmpegReal — the same build the target resolves the token to),
				// never the placeholder. Off-portable, ffmpegReal is null → unchanged.
				$rNoFix = FfmpegPaths::fixDts($data['ffmpegReal'] ?? $rFFMPEG_CPU) ? '-nofix_dts' : '';
				// -max_interleave_delta caps how long the muxer buffers one stream
				// waiting to interleave another. 0 removes the cap: a source with a
				// sparse or stalled audio track makes ffmpeg hold video packets in
				// memory with no bound, so RSS climbs into the gigabytes until the
				// OOM killer fires. 10s (10_000_000 us) keeps A/V sync across normal
				// jitter while bounding the buffer.
				$rGenPTS = $rNoFix . ' -start_at_zero -copyts -vsync 0 -correct_ts_overflow 0 -avoid_negative_ts disabled -max_interleave_delta 10000000';
			}

			$container = (isset($rFFProbeOutput) && is_array($rFFProbeOutput)) ? ($rFFProbeOutput['container'] ?? null) : null;
			if (empty($rStream['server_info']['parent_id']) && (($rStream['stream_info']['read_native'] == 1) || ($container && stristr($container, 'hls') && $rSettings['read_native_hls']) || empty($rProtocol) || ($container && stristr($container, 'mp4')) || ($container && stristr($container, 'matroska')))) {
				$rReadNative = '-re';
			} else {
				$rReadNative = '';
			}

			if (!$rStream['server_info']['parent_id'] && $rStream['stream_info']['enable_transcode'] == 1 && $rStream['stream_info']['type_key'] != 'created_live') {
				if ($rStream['stream_info']['transcode_profile_id'] == -1) {
					$rStream['stream_info']['transcode_attributes'] = array_merge(StreamUtils::getArguments($rStream['stream_arguments'], $rProtocol, 'transcode'), self::customTranscodeAttributes($rStream['stream_info']['transcode_attributes']));
				} else {
					$rStream['stream_info']['transcode_attributes'] = json_decode((string) $rStream['stream_info']['profile_options'], true) ?: [];
				}
			} else {
				$rStream['stream_info']['transcode_attributes'] = [];
			}

			$rFFMPEG = ((isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rFFMPEG_GPU : $rFFMPEG_CPU)) . ' -y -nostdin -hide_banner -loglevel ' . (($rSettings['ffmpeg_warnings'] ? 'warning' : 'error')) . ' -err_detect ignore_err -thread_queue_size 1024 ' . $rOptions . ' {GEN_PTS} {READ_NATIVE} ' . $rLLODInputFlags . '-probesize ' . $rProbesize . ' -analyzeduration ' . $rAnalyseDuration . ' -progress "' . $rProgressFile . '" {CONCAT} -i {STREAM_SOURCE} {LOGO} -max_muxing_queue_size 1024 ';

			self::applyDefaultCopyCodecs($rStream['stream_info']['transcode_attributes']);

			if (!array_key_exists('-scodec', $rStream['stream_info']['transcode_attributes'])) {
				$rStream['stream_info']['transcode_attributes']['-sn'] = '';
			}
		} else {
			$rStream['stream_info']['transcode_attributes'] = [];
			$rFFMPEG = ((stripos($rStream['stream_info']['custom_ffmpeg'], 'nvenc') !== false ? $rFFMPEG_GPU : $rFFMPEG_CPU)) . ' -y -nostdin -hide_banner -loglevel ' . (($rSettings['ffmpeg_warnings'] ? 'warning' : 'error')) . ' -progress "' . $rProgressFile . '" ' . StreamUtils::shellArguments((string) $rStream['stream_info']['custom_ffmpeg']);
		}

		$rLLODOptions = ($rLLOD && !$rLoopback ? self::llodOutputOptions($rStream['stream_info']['transcode_attributes']) : '');
		$rOutputs = [];

		if ($rLoopback) {
			$rOptions = '{MAP}';
			$rFLVOptions = '{MAP}';
			$rMap = '-map 0 -copy_unknown ';
		} else {
			$rOptions = '{MAP} {LLOD}';
			$rFLVOptions = '{MAP} {AAC_FILTER}';
		}

		$rKeyFrames = ($rSettings['ignore_keyframes'] ? '+split_by_time' : '');
		// Fast start: shorten the first segment so players can begin sooner.
		// Capped at seg_time so a small seg_time never produces a longer first segment.
		$rInitTime = min(2, intval($rSegmentSettings['seg_time']));
		// When the xc_fanout daemon accepted an ingest registration (reachable),
		// tee the HLS output to it too (ADR 0003, A2). Never for delay, whose HLS
		// goes to its own directory and whose DelayCommand feeds the daemon the
		// delayed segments. A loopback stream tees too: clients are served only by
		// the daemon, so an ffmpeg loopback that did not feed it could not be
		// watched. If the daemon was unreachable ($data['ingestSock'] is null) the
		// on-disk-only HLS runs.
		if (!$rDelayActive && !empty($data['ingestSock'])) {
			// The tee muxer needs an EXPLICIT -map — plain single outputs use
			// ffmpeg's automatic stream selection, but tee does not ("Output file
			// does not contain any stream" otherwise). Reuse the stream's own map,
			// or -map 0 -copy_unknown when it relies on automatic selection.
			$rTeeMap = ($rMap !== '' ? $rMap : '-map 0 -copy_unknown ');
			$rOutputs['mpegts'][] = self::buildHlsTeeOutput($rTeeMap . '{LLOD}', $rSegmentSettings, $rKeyFrames, $rInitTime, $rStreamID, $data['ingestSock']);
		} else {
			$rOutputs['mpegts'][] = self::buildHlsMpegtsOutput($rOptions, $rSegmentSettings, $rKeyFrames, $rInitTime, $rStreamID);
		}

		if ($rStream['stream_info']['rtmp_output'] == 1) {
			// No password: nginx-rtmp asks rtmp.php, which takes a publish from
			// 127.0.0.1 without one, and it would sit in ffmpeg's command line.
			$rOutputs['flv'][] = self::buildFlvOutput($rFLVOptions, 'rtmp://127.0.0.1:' . intval($rServers[$rStream['server_info']['server_id']]['rtmp_port']) . '/live/' . intval($rStreamID));
		}

		// A push URL is a value, not template text: it takes a token of its own.
		$rPushTargets = [];
		if (defined('SERVER_ID') && !empty($rExternalPush[SERVER_ID])) {
			foreach ($rExternalPush[SERVER_ID] as $rPushURL) {
				$rToken = '{PUSH_' . count($rPushTargets) . '}';
				$rPushTargets[$rToken] = escapeshellarg($rPushURL);
				$rOutputs['flv'][] = self::buildFlvOutput($rFLVOptions, $rToken);
			}
		}

		// The tee output ends at its closing quote, where the plain HLS output
		// ends with a space: the options of an output after it need one. A tee
		// output with nothing after it stays as it is.
		if (isset($rOutputs['flv']) && substr($rOutputs['mpegts'][0], -1) !== ' ') {
			$rOutputs['mpegts'][0] .= ' ';
		}

		$rLogoOptions = self::buildLogoFilterOptions($rStream['stream_info']['transcode_attributes'], $rLoopback);

		$rGPUOptions = (isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rStream['stream_info']['transcode_attributes']['gpu']['cmd'] : '');
		$rInputCodec = '';

		$supportedCodecs = ['h264', 'hevc', 'mjpeg', 'mpeg1', 'mpeg2', 'mpeg4', 'vc1', 'vp8', 'vp9'];
		$videoCodec = null;
		if (isset($rFFProbeOutput) && is_array($rFFProbeOutput)) {
			$videoCodec = $rFFProbeOutput['codecs']['video']['codec_name'] ?? null;
		}

		if (!empty($rGPUOptions) && in_array($videoCodec, $supportedCodecs)) {
			$rInputCodec = '-c:v ' . $rFFProbeOutput['codecs']['video']['codec_name'] . '_cuvid';
		}


		if (!$rDelayActive) {
			foreach ($rOutputs as $rOutputCommands) {
				foreach ($rOutputCommands as $rOutputCommand) {
					if (isset($rStream['stream_info']['transcode_attributes']['gpu'])) {
						$rFFMPEG .= '-gpu ' . intval($rStream['stream_info']['transcode_attributes']['gpu']['device']) . ' ';
					}

					$rFFMPEG .= '{TRANSCODE} ';
					$rFFMPEG .= $rOutputCommand;
				}
			}
		} else {
			$rFFMPEG .= '{TRANSCODE} ';
			$rFFMPEG .= '{MAP} -individual_header_trailer 0 -f hls -hls_time ' . intval($rSegmentSettings['seg_time']) . ' -hls_list_size ' . intval($rStream['stream_info']['delay_minutes']) * 6 . ' -hls_delete_threshold 4 -start_number ' . $rSegmentStart . ' -hls_flags delete_segments+discont_start+omit_endlist -hls_segment_type mpegts -hls_segment_filename "' . DELAY_PATH . intval($rStreamID) . '_%d.ts" "' . DELAY_PATH . intval($rStreamID) . '_.m3u8" ';
		}

		// Launched by the shell here: redirect, background, record the pid. A
		// supervised command is launched by the fanout daemon instead, which has
		// to be its parent to reap it and redirects stderr / writes the pid file
		// itself — so it must arrive without this tail.
		if (empty($data['supervised'])) {
			$rFFMPEG .= ' >/dev/null 2>>' . STREAMS_PATH . intval($rStreamID) . '.errors & echo $! > ' . STREAMS_PATH . intval($rStreamID) . '_.pid';
		}

		$ffprobeContainer = (isset($rFFProbeOutput['container']) && is_string($rFFProbeOutput['container'])) ? $rFFProbeOutput['container'] : '';

		$audioCodec = (isset($rFFProbeOutput['codecs']['audio']['codec_name']) && is_array($rFFProbeOutput['codecs']['audio'])) ? $rFFProbeOutput['codecs']['audio']['codec_name'] : '';

		// One pass over the template: what takes a token's place is a value, and
		// is not read for tokens itself. A profile's GPU options name the place
		// of the input decoder themselves, so that one is filled in them first.
		return strtr($rFFMPEG, [
			'{FETCH_OPTIONS}' => empty($rStream['stream_info']['custom_ffmpeg']) ? $rFetchOptions : '',
			'{GEN_PTS}' => empty($rStream['stream_info']['custom_ffmpeg']) ? $rGenPTS : '',
			'{STREAM_SOURCE}' => escapeshellarg($rStreamSource),
			'{MAP}' => empty($rStream['stream_info']['custom_ffmpeg']) ? $rMap : '',
			'{READ_NATIVE}' => empty($rStream['stream_info']['custom_ffmpeg']) ? $rReadNative : '',
			'{CONCAT}' => ($rStream['stream_info']['type_key'] == 'created_live' && empty($rStream['server_info']['parent_id']) ? '-safe 0 -f concat' : ''),
			'{AAC_FILTER}' => self::aacBitstreamFilter($ffprobeContainer, $audioCodec, $rStream['stream_info']['transcode_attributes']['-acodec'] ?? ''),
			'{GPU}' => strtr((string) $rGPUOptions, ['{INPUT_CODEC}' => $rInputCodec]),
			'{INPUT_CODEC}' => $rInputCodec,
			'{LOGO}' => $rLogoOptions,
			'{LLOD}' => $rLLODOptions,
			'{TRANSCODE}' => implode(' ', StreamUtils::parseTranscode($rStream['stream_info']['transcode_attributes'])),
		] + $rPushTargets);
	}

	// ── Fanout supervision + native remuxer ─────────────────────────────────
	//
	// With `fanout_supervise` on, a live stream is not given a PHP watchdog
	// (`console.php monitor`, MonitorCommand). startMonitor() builds the stream's
	// commands here and hands them to the xc_fanout daemon's supervisor
	// (XC_VM_Fanout ADR 0002), which runs, watches and restarts them. The PHP
	// monitor remains the fallback for a daemon that cannot be reached, and for
	// the stream kinds the supervisor does not take (delay, created channels,
	// sources that need a URL resolver).
	//
	// With `fanout_source_backend` native or auto, a copy-only stream's command is
	// the daemon's native remuxer — `xc_fanout remux`, built by buildNativeLive()
	// exactly as buildLive() builds an ffmpeg one — instead of ffmpeg. native runs
	// only the remuxer; auto gives each source the ffmpeg command as an explicit
	// fallback, which the supervisor switches to when the remuxer reports it
	// cannot read that source.

	/** Exit status of `xc_fanout remux` for "cannot be served natively" (supervisor.ExitUnsupported). */
	public const REMUX_EXIT_UNSUPPORTED = 3;

	/**
	 * Assemble the native remuxer command — `xc_fanout remux` — for one source of
	 * a copy-only live stream: the same source, fetch arguments, segment settings
	 * and ingest socket buildLive() turns into an ffmpeg `-c copy -f tee` line,
	 * producing the same two outputs (the on-disk HLS under this stream's names,
	 * the MPEG-TS feed into the daemon) with no ffmpeg. PURE: no I/O.
	 *
	 * Like a supervised buildLive() line it carries no redirect/background tail:
	 * the daemon runs it, redirects its stderr to <id>.errors and writes the pid.
	 *
	 * @param array $data streamID, source (resolved URL), arguments (rows keyed by
	 *                    argument_key), segmentSettings, ingestSock, settings, binary,
	 *                    and sourceFile: the writeNativeSource() path that carries the
	 *                    source in place of -i and its options (null: argv, as before).
	 * @return string The shell command line.
	 */
	private static function buildNativeLive(array $data): string {
		$rStreamID = intval($data['streamID']);
		$rSeg = $data['segmentSettings'];
		$rSettings = $data['settings'];
		$rSegTime = max(1, intval($rSeg['seg_time']));

		$rCmd = [
			$data['binary'], 'remux',
			'-loglevel', (!empty($rSettings['ffmpeg_warnings']) ? 'warning' : 'error'),
		];
		if (!empty($data['sourceFile'])) {
			$rCmd[] = '-source_file ' . escapeshellarg($data['sourceFile']);
		} else {
			foreach (self::nativeSource($data) as $rFlag => $rValue) {
				if ($rValue !== '') {
					$rCmd[] = '-' . $rFlag . ' ' . escapeshellarg($rValue);
				}
			}
		}
		if (!empty($rSettings['fanout_source_insecure'])) {
			$rCmd[] = '-insecure';
		}
		if (!empty($data['ingestSock'])) {
			$rCmd[] = '-ingest ' . escapeshellarg('unix:' . $data['ingestSock']);
		}
		// quietSourceSeconds(): the same wait supervisorHealth() records as stall_sec.
		$rCmd[] = '-idle_timeout ' . self::quietSourceSeconds($rSegTime);
		$rCmd[] = '-hls_time ' . $rSegTime;
		$rCmd[] = '-hls_init_time ' . min(2, $rSegTime); // buildLive's fast first segment
		$rCmd[] = '-hls_list_size ' . intval($rSeg['seg_list_size']);
		$rCmd[] = '-hls_delete_threshold ' . intval($rSeg['seg_delete_threshold']);
		$rCmd[] = '-progress ' . escapeshellarg(STREAMS_PATH . $rStreamID . '_.progress');
		$rCmd[] = '-hls_segment_filename ' . escapeshellarg(STREAMS_PATH . $rStreamID . '_%d.ts');
		$rCmd[] = escapeshellarg(STREAMS_PATH . $rStreamID . '_.m3u8');

		$rLine = implode(' ', $rCmd);
		// standalone: launched by the PHP monitor (fanout off), not the daemon —
		// so it carries buildLive's non-supervised tail (redirect, background,
		// record the pid). With no -ingest above it writes only the on-disk HLS.
		if (!empty($data['standalone'])) {
			$rLine .= ' >/dev/null 2>>' . STREAMS_PATH . $rStreamID . '.errors & echo $! > ' . STREAMS_PATH . $rStreamID . '_.pid';
		}
		return $rLine;
	}

	/**
	 * One native source's URL and fetch options, keyed by their `xc_fanout remux`
	 * flag: the fetch identity the daemon's own puller uses for this stream
	 * (user_agent / proxy / cookie resolution is shared, not re-derived). Every one
	 * can carry credentials. PURE.
	 *
	 * @param array $data source, arguments (see buildNativeLive()).
	 * @return array{i:string,user_agent:string,cookies:string,http_proxy:string,headers:string}
	 */
	private static function nativeSource(array $data): array {
		$rSource = FanoutClient::buildSource(['stream_source' => json_encode([$data['source']])], $data['arguments']);
		return [
			'i'          => (string) $data['source'],
			'user_agent' => $rSource['ua'],
			'cookies'    => $rSource['cookie'] !== '' ? StreamUtils::fixCookie($rSource['cookie']) : '',
			'http_proxy' => $rSource['proxy'] !== '' ? StreamUtils::proxyURL($rSource['proxy']) : '',
			'headers'    => (string) ($data['arguments']['headers']['value'] ?? ''),
		];
	}

	/**
	 * Write one native source to `<id>_.source_<n>` (0600) for `xc_fanout remux
	 * -source_file`, which keeps the provider's account out of /proc/<pid>/cmdline.
	 * Only for a daemon that offers `remux_source_file` (the caller asks). It
	 * goes with the stream's other `<id>_*` files when the stream stops.
	 *
	 * @param array $data See buildNativeLive().
	 * @return string|null The path, or null when the file cannot be written: the
	 *                     command then carries the source in argv, as before.
	 */
	private static function writeNativeSource(array $data, int $rIndex): ?string {
		$rJson = json_encode(self::nativeSource($data), JSON_UNESCAPED_SLASHES);
		$rPath = STREAMS_PATH . intval($data['streamID']) . '_.source_' . $rIndex;
		return ($rJson !== false && AtomicFile::write($rPath, $rJson, 0600)) ? $rPath : null;
	}

	/**
	 * Why the native remuxer cannot serve this live stream — or null when it can:
	 * one MPEG-TS source passed through, with nothing configured that needs ffmpeg
	 * in the path. PURE. Anything unrecognised falls to ffmpeg — a refusal costs
	 * an ffmpeg process, a wrong acceptance a channel served wrong.
	 *
	 * The reason is a sentence, not a flag, because it is written to the stream's
	 * log: "this channel runs ffmpeg" is the question operators ask of a panel
	 * with the native backend on, and the answer is always one of these settings.
	 *
	 * @param array $rStreamInfo streams ⨝ streams_types row.
	 * @param array $rArgs       Stream arguments keyed by argument_key.
	 */
	private static function nativeRefusal(array $rStreamInfo, array $rArgs): ?string {
		// `live` is the key of the Live Streams type in `streams_types`; the other
		// live ones are `created_live` and `radio_streams`, both ffmpeg's.
		if (($rStreamInfo['type_key'] ?? '') !== 'live') {
			return 'not a live channel (type ' . ($rStreamInfo['type_key'] ?? '?') . ')';
		}
		if (intval($rStreamInfo['enable_transcode'] ?? 0) === 1) {
			return 'transcoding is enabled';
		}
		if (!empty($rStreamInfo['custom_ffmpeg'])) {
			return 'the stream has a custom ffmpeg command';
		}
		if (!empty($rStreamInfo['custom_map'])) {
			return 'the stream maps specific tracks'; // the remuxer copies every PID
		}
		if (intval($rStreamInfo['rtmp_output'] ?? 0) === 1) {
			return 'RTMP (FLV) output is enabled';
		}
		$rPush = json_decode((string) ($rStreamInfo['external_push'] ?? ''), true);
		if (is_array($rPush) && !empty($rPush[SERVER_ID])) {
			return 'the stream is pushed to an external server';
		}
		// `gen_timestamps` (-fflags +genpts -async 1) and `read_native` (-re) are
		// NOT refusals, although the remuxer does neither: both default to 1 for
		// every row in `streams`, so they carry no operator intent — refusing them
		// would mean the native backend never runs at all. -re paces a file-ish
		// input, which a passthrough of a live http/udp/rtp source does by itself
		// (the sender sets the pace), and genpts only synthesises timestamps a
		// source failed to send — a source broken enough for that has no usable
		// video clock either, which ends the run with exit 3 and, in `auto`, hands
		// it to ffmpeg. A channel that genuinely needs the repair belongs on the
		// ffmpeg backend.
		if (!empty($rArgs['force_input_acodec']['value'])) {
			return 'an input audio codec is forced'; // re-interprets the audio
		}
		return null;
	}

	/**
	 * Why this live stream does not run on the native remuxer: its own Always Use
	 * ffmpeg switch (streams.force_ffmpeg), else nativeRefusal(). The switch is not
	 * in nativeRefusal() because a source driver is refused by that too, and ffmpeg
	 * cannot read a driver's URL: the switch would leave such a stream with no
	 * producer at all. PURE.
	 *
	 * @param array $rStreamInfo streams ⨝ streams_types row.
	 * @param array $rArgs       Stream arguments keyed by argument_key.
	 */
	private static function remuxRefusal(array $rStreamInfo, array $rArgs): ?string {
		if (intval($rStreamInfo['force_ffmpeg'] ?? 0) === 1) {
			return 'the stream is set to always use ffmpeg';
		}
		return self::nativeRefusal($rStreamInfo, $rArgs);
	}

	/**
	 * Whether one source URL is one the native remuxer reads (xc_fanout's
	 * nativesrc: MPEG-TS over http(s) — plain or as HLS with TS segments — and
	 * udp/rtp). What it can only discover by connecting (fMP4 or encrypted HLS)
	 * it reports at run time, which is what the auto-mode fallback is for.
	 */
	private static function isNativeSource(string $rURL): bool {
		$rScheme = strtolower((string) parse_url($rURL, PHP_URL_SCHEME));
		return in_array($rScheme, ['http', 'https', 'udp', 'rtp'], true) && !StreamUtils::needsResolver($rURL);
	}

	/**
	 * Who runs one source: a module's source driver, core (null), or nobody —
	 * a refusal sentence for the stream's log. A driver refuses exactly what the
	 * native remuxer refuses (it too replaces ffmpeg, so the stream's ffmpeg-only
	 * settings would silently vanish) plus delay, whose worker owns the output.
	 *
	 * @param array $rStreamInfo streams ⨝ streams_types row.
	 * @param array $rArgsByKey  Stream arguments keyed by argument_key.
	 * @param string $rSource    The source as stored (before parseStreamURL).
	 * @return SourceDriverInterface|string|null
	 */
	private static function sourceDriverFor(array $rStreamInfo, array $rArgsByKey, string $rSource) {
		$rDriver = SourceDriverRegistry::for($rSource);
		if ($rDriver === null) {
			return SourceDriverRegistry::refusal($rSource);
		}
		if (intval($rStreamInfo['delay_minutes'] ?? 0) > 0) {
			return 'a source driver cannot feed a delayed stream';
		}
		return self::nativeRefusal($rStreamInfo, $rArgsByKey) ?? $rDriver;
	}

	/**
	 * The shell line that launches a driver's producer. Core escapes the argv
	 * and adds the stderr/pid tail the PHP monitor path needs (the supervisor
	 * does both itself). The command must name the stream's playlist: stop,
	 * kill and adoption find the producer by it.
	 *
	 * @param array $rCtx See SourceDriverInterface::buildArgv().
	 * @throws \UnexpectedValueException When the driver's argv breaks the contract.
	 */
	private static function driverCommand(SourceDriverInterface $rDriver, array $rCtx): string {
		$rArgv = self::driverArgv($rDriver, $rCtx);
		$rCmd = implode(' ', array_map('escapeshellarg', $rArgv));
		if (empty($rCtx['supervised'])) {
			$rCmd .= ' >/dev/null 2>>' . escapeshellarg($rCtx['errors_path']) . ' & echo $! > ' . escapeshellarg(STREAMS_PATH . intval($rCtx['stream_id']) . '_.pid');
		}
		return $rCmd;
	}

	private static function driverArgv(SourceDriverInterface $rDriver, array $rCtx): array {
		$rArgv = array_map('strval', $rDriver->buildArgv($rCtx));
		$rBinary = $rArgv[0] ?? '';
		if (!str_starts_with($rBinary, '/') || basename($rBinary) !== $rDriver->binary()) {
			throw new \UnexpectedValueException('argv[0] must be the absolute path of ' . $rDriver->binary());
		}
		$rPlaylist = $rCtx['hls']['dir'] . $rCtx['hls']['playlist'];
		if (count(array_filter($rArgv, static fn(string $rArg): bool => str_contains($rArg, $rPlaylist))) === 0) {
			throw new \UnexpectedValueException('the command must name ' . $rPlaylist);
		}
		return $rArgv;
	}

	/** The source index in the LB's own replica, never a URL copied into the process list. */
	public static function lbDriverSource(int $rID, int $rIndex): ?string {
		if ($rID <= 0 || $rIndex < 0) {
			return null;
		}
		$rRow = StreamSource::streamRow($rID, true);
		$rSources = is_array($rRow) ? json_decode((string) ($rRow['stream_source'] ?? ''), true) : null;
		$rSources = is_array($rSources) ? array_values(array_filter(array_map('trim', $rSources), static fn(string $rSource): bool => $rSource !== '')) : [];
		return $rSources[$rIndex] ?? null;
	}

	/** Build an opted-in driver's argv on the LB, after its local module is loaded. */
	public static function lbDriverArgv(int $rID, int $rIndex, string $rIngestSock): array {
		$rSource = self::lbDriverSource($rID, $rIndex);
		if ($rSource === null || !SourceDriverRegistry::supportsLoadBalancer($rSource)) {
			throw new \UnexpectedValueException('LB source driver is unavailable');
		}
		$rDriver = SourceDriverRegistry::for($rSource);
		if ($rDriver === null) {
			throw new \UnexpectedValueException('LB source driver is unavailable');
		}
		$rSegments = [
			'seg_time' => SettingsManager::get('seg_time') ?? 10,
			'seg_list_size' => SettingsManager::get('seg_list_size') ?? 8,
			'seg_delete_threshold' => SettingsManager::get('seg_delete_threshold') ?? 4,
		];
		$rCtx = self::driverContext($rID, $rSource, (string) $rIndex, StreamSource::arguments($rID, true), $rSegments, $rIngestSock, true);
		return self::driverArgv($rDriver, $rCtx);
	}

	/**
	 * A source's supervisor spec entries when a driver runs it: one entry, none
	 * when the source is skipped (reason in the stream's log), or null when core
	 * (ffmpeg / remux) runs it, a loopback's http parent feed included. No
	 * fallback_cmd — ffmpeg can't read a driver URL. The probe_cmd asks the
	 * driver (console.php source:probe); the supervisor only runs it for a
	 * priority return, so it rides along whether priority_backup is on or not.
	 *
	 * @param array $rStreamInfo      streams ⨝ streams_types row.
	 * @param array $rArgsByKey       Stream arguments keyed by argument_key.
	 * @param array $rSegmentSettings seg_time / seg_list_size / seg_delete_threshold.
	 * @return list<array{label: string, cmd: string, probe_cmd: string}>|null
	 */
	private static function driverSpecEntries(int $rStreamID, array $rStreamInfo, array $rArgsByKey, string $rSource, string $rLabel, array $rSegmentSettings, ?string $rIngestSock, bool $rPortable = false): ?array {
		$rDriver = self::sourceDriverFor($rStreamInfo, $rArgsByKey, $rSource);
		if ($rDriver === null) {
			return null;
		}
		if ($rPortable) {
			if (!$rDriver instanceof SourceDriverInterface || !SourceDriverRegistry::supportsLoadBalancer($rSource)) {
				return [];
			}
			$rBase = PHP_BIN . ' ' . MAIN_HOME . 'console.php ';
			return [['label' => $rSource,
				'cmd' => $rBase . 'source:run ' . $rStreamID . ' ' . intval($rLabel) . " '{ingest_sock}'",
				'probe_cmd' => $rBase . 'source:probe ' . $rStreamID . ' @' . intval($rLabel)
			]
			];
		}
		$rCmd = self::driverLaunch($rStreamID, $rDriver, self::driverContext($rStreamID, $rSource, $rLabel, $rArgsByKey, $rSegmentSettings, $rIngestSock, true));
		$rProbe = PHP_BIN . ' ' . MAIN_HOME . 'console.php source:probe ' . $rStreamID . ' ' . escapeshellarg(base64_encode($rSource));
		return $rCmd === '' ? [] : [['label' => $rSource, 'cmd' => $rCmd, 'probe_cmd' => $rProbe]];
	}

	/**
	 * driverCommand() for a driver pick, or '' with the reason in the stream's
	 * log when the pick is a refusal or the driver breaks the contract.
	 *
	 * @param SourceDriverInterface|string $rPick From sourceDriverFor().
	 */
	private static function driverLaunch(int $rStreamID, $rPick, array $rCtx): string {
		try {
			if (is_string($rPick)) {
				throw new \UnexpectedValueException($rPick);
			}
			return self::driverCommand($rPick, $rCtx);
		} catch (\Throwable $e) {
			self::noteProducer($rStreamID, 'source #' . $rCtx['label'] . ' skipped: ' . $e->getMessage());
			return '';
		}
	}

	/**
	 * Whether the PHP monitor may start a driver pick now: not a refusal, and
	 * the driver reports the source reachable (in ffprobe's place).
	 *
	 * @param SourceDriverInterface|string $rPick From sourceDriverFor().
	 */
	private static function driverAvailable(int $rStreamID, $rPick, string $rSource): bool {
		try {
			if (is_string($rPick)) {
				throw new \UnexpectedValueException($rPick);
			}
			if ($rPick->available($rStreamID, $rSource)) {
				return true;
			}
			self::noteProducer($rStreamID, 'source driver reports ' . $rSource . ' unavailable');
		} catch (\Throwable $e) {
			self::noteProducer($rStreamID, 'source ' . $rSource . ' skipped: ' . $e->getMessage());
		}
		return false;
	}

	/**
	 * Whether a source answers right now — the check before the monitor switches
	 * to it (priority return, forced source): its driver's word, or ffprobe.
	 *
	 * @param array $rStreamArguments The stream's argument rows.
	 */
	public static function sourceAnswers(int $rStreamID, string $rSource, array $rStreamArguments): bool {
		$rDriver = SourceDriverRegistry::for($rSource);
		if ($rDriver !== null) {
			return self::driverAvailable($rStreamID, $rDriver, $rSource);
		}
		if (SourceDriverRegistry::refusal($rSource) !== null) {
			return false;
		}
		$rStreamSource = StreamUtils::parseStreamURL($rSource, (string) (array_column($rStreamArguments, 'value', 'argument_key')['proxy'] ?? ''), (int) (array_column($rStreamArguments, 'value', 'argument_key')['max_height'] ?? 0));
		$rProtocol = strtolower(substr($rStreamSource, 0, (int) strpos($rStreamSource, '://')));
		return (bool) FFprobeRunner::probeStream($rStreamSource, implode(' ', StreamUtils::getArguments($rStreamArguments, $rProtocol, 'fetch')));
	}

	/**
	 * The driver the PHP monitor starts this source with, or null: core runs it,
	 * or it is refused / unreachable (reason in the stream's log).
	 *
	 * @param array $rStreamInfo streams ⨝ streams_types row.
	 * @param array $rArgsByKey  Stream arguments keyed by argument_key.
	 */
	private static function monitorDriverPick(int $rStreamID, array $rStreamInfo, array $rArgsByKey, string $rSource): ?SourceDriverInterface {
		$rPick = self::sourceDriverFor($rStreamInfo, $rArgsByKey, $rSource);
		return $rPick !== null && self::driverAvailable($rStreamID, $rPick, $rSource) ? $rPick : null;
	}

	/**
	 * What a source check gets for a driver source in place of ffprobe's JSON:
	 * null when core owns the source (run ffprobe), [] when the driver reports
	 * it down, or an ffprobe-shaped result with no stream details when it is up.
	 */
	public static function driverProbe(int $rStreamID, string $rSource): ?array {
		$rDriver = SourceDriverRegistry::for($rSource);
		if ($rDriver === null) {
			return null;
		}
		return self::driverAvailable($rStreamID, $rDriver, $rSource) ? ['streams' => [], 'format' => ['format_name' => 'mpegts']] : [];
	}

	/** The longest first-output wait the drivers of these sources asked for (0: none). */
	private static function driverStartTimeout(array $rSources): int {
		return max([0, ...array_map(static fn($rSource): int => SourceDriverRegistry::startTimeout((string) $rSource), $rSources)]);
	}

	/**
	 * What a driver gets to build its producer from. The fetch identity carries
	 * only values the operator set: the stream form pre-fills the global default
	 * user agent, which would otherwise override the provider's own.
	 *
	 * @param array $rArgsByKey Stream arguments keyed by argument_key.
	 * @param array $rSegmentSettings seg_time / seg_list_size / seg_delete_threshold.
	 */
	private static function driverContext(int $rStreamID, string $rSource, string $rLabel, array $rArgsByKey, array $rSegmentSettings, ?string $rIngestSock, bool $rSupervised): array {
		$rFetch = [];
		foreach (['user_agent', 'proxy', 'cookie', 'headers'] as $rKey) {
			$rValue = (string) ($rArgsByKey[$rKey]['value'] ?? '');
			if ($rValue !== '' && $rValue !== (string) ($rArgsByKey[$rKey]['argument_default_value'] ?? '')) {
				$rFetch[$rKey] = $rValue;
			}
		}
		return [
			'stream_id'     => $rStreamID,
			'url'           => $rSource,
			'label'         => $rLabel,
			'fetch'         => $rFetch,
			'hls'           => [
				'dir'              => STREAMS_PATH,
				'playlist'         => $rStreamID . '_.m3u8',
				'segment_pattern'  => $rStreamID . '_%d.ts',
				'seg_time'         => max(1, intval($rSegmentSettings['seg_time'])),
				'list_size'        => intval($rSegmentSettings['seg_list_size']),
				'delete_threshold' => intval($rSegmentSettings['seg_delete_threshold']),
			],
			'ingest'        => $rIngestSock,
			'progress_path' => STREAMS_PATH . $rStreamID . '_.progress',
			'errors_path'   => STREAMS_PATH . $rStreamID . '.errors',
			'supervised'    => $rSupervised,
		];
	}

	/**
	 * The supervisor policy for a stream, from the panel settings the PHP monitor
	 * obeyed. PURE.
	 *
	 * @return array The spec's `policy` object.
	 */
	private static function supervisorPolicy(array $rServerInfo, array $rSettings, int $rSourceCount, int $rProbeSeconds): array {
		$rSegTime = max(1, intval($rSettings['seg_time'] ?? 10));
		// The PHP monitor probed (up to the analyse window plus slack) and then
		// waited for the playlist; the daemon confirms a start by bytes arriving,
		// which for ffmpeg comes after its own probe. Same budget.
		$rStartTimeout = $rProbeSeconds + max(20, min($rSegTime * 3, 30));
		return [
			'stop_failures'          => max(0, intval($rSettings['stop_failures'] ?? 0)),
			'stream_fail_sleep'      => max(1, intval($rSettings['stream_fail_sleep'] ?? 10)),
			'on_demand'              => !empty($rServerInfo['on_demand']),
			'on_demand_failure_exit' => !empty($rSettings['on_demand_failure_exit']),
			'start_timeout_sec'      => $rStartTimeout,
			'priority_backup_sec'    => (!empty($rSettings['priority_backup']) && $rSourceCount > 1 && empty($rServerInfo['parent_id'])) ? 300 : 0,
		];
	}

	/**
	 * Seconds a quiet live source is given before either side gives up.
	 * The remuxer closes a silent HTTP MPEG-TS socket after its own 8s default
	 * ("source idle for 8s") and the process exits. The supervisor treats a
	 * playlist as dead after seg_time×6. Both sides use the longer of those, so
	 * a 1s segment (whose stall would be 6s) does not restart the remuxer while
	 * it is still waiting out that default. ffmpeg sets no read timeout, so the
	 * same pause stays inside one process.
	 */
	private static function quietSourceSeconds(int $rSegTime): int {
		return max(8, $rSegTime * 6);
	}

	/**
	 * The supervisor health policy for a stream, from the checks the PHP monitor
	 * made. PURE. Each check is off when its panel setting is.
	 *
	 * @return array The spec's `health` object.
	 */
	private static function supervisorHealth(array $rStreamInfo, array $rSettings): array {
		$rSegTime = max(1, intval($rSettings['seg_time'] ?? 10));
		$rHealth = [
			'stall_sec'      => self::quietSourceSeconds($rSegTime),
			'audio_loss_sec' => !empty($rSettings['audio_restart_loss']) ? 30 : 0,
			'fps_threshold'  => 0,
			'fps_grace_sec'  => max(0, intval($rSettings['fps_delay'] ?? 0)),
		];
		if (intval($rStreamInfo['fps_restart'] ?? 0) === 1) {
			// "FPS Threshold %": restart below this share of the stream's own rate.
			$rPercent = intval($rStreamInfo['fps_threshold'] ?? 0) ?: 90;
			$rHealth['fps_threshold'] = min(100, max(1, $rPercent)) / 100;
		}
		$rAuto = json_decode((string) ($rStreamInfo['auto_restart'] ?? ''), true);
		if (is_array($rAuto) && !empty($rAuto['days']) && !empty($rAuto['at'])) {
			$rHealth['auto_restart'] = ['days' => array_values((array) $rAuto['days']), 'at' => (string) $rAuto['at']];
		}
		return $rHealth;
	}

	/**
	 * Whether live streams on this server are handed to the fanout supervisor.
	 */
	public static function supervisionEnabled(): bool {
		return !empty(SettingsManager::get('fanout_supervise', 1)) && LicenseGate::fanoutUsable();
	}

	/**
	 * Build the supervisor spec for a live stream on this server, or null when it
	 * has to run under the PHP monitor (not found, a kind the supervisor does not
	 * take, or — on-node — no daemon ingest to feed).
	 *
	 * On-node ($rPortable === null): registers the stream's ingest with the local
	 * daemon and writes its HLS key/iv, because both are baked into the commands.
	 *
	 * Portable mode ($rPortable !== null, 4b-i): composes a node-agnostic spec for
	 * a serve-only LB — node-local values become placeholder tokens (the ingest
	 * socket is `{ingest_sock}`), and the side effects above are SKIPPED: the LB's
	 * agent generates+registers the key/iv itself at apply time. See the body.
	 *
	 * @param int $rStreamID Stream id.
	 * @param array|null $rPortable Portable-mode options (`features`, `server_id`),
	 *   or null for the on-node spec.
	 * @return array|null The spec for FanoutClient::supervise(), or null.
	 */
	public static function buildSupervisorSpec(int $rStreamID, ?array $rPortable = null): ?array {
		global $rSettings, $rServers, $rFFMPEG_CPU, $rFFMPEG_GPU, $rFFPROBE;
		// Portable mode (4b-i): compose a node-agnostic Spec for a serve-only LB —
		// node-local values become placeholder tokens the target node resolves, and
		// the on-node side effects (key/IV files, ingest registration) are skipped.
		// The default path ($rPortable === null) is byte-for-byte unchanged. The
		// target node's daemon features come from $rPortable['features'] (a string
		// list); absent → no remux, so the portable command defaults to ffmpeg.
		$rPortableMode = $rPortable !== null;
		$rFeatures = $rPortableMode ? array_values(array_map('strval', (array) ($rPortable['features'] ?? []))) : [];
		// Composing a record for another node (portable) reads the stream through
		// the replica/loader, never this node's DB — so do not require one.
		$db = $rPortableMode ? null : self::db();
		if ($rPortableMode) {
			$rFFMPEGCpu = '{ffmpeg_cpu}';
			$rFFMPEGGpu = '{ffmpeg_gpu}';
			$rFFProbeBin = '{ffprobe}';
		} else {
			$rFFMPEGCpu = $rFFMPEG_CPU ?: FfmpegPaths::cpu();
			$rFFMPEGGpu = $rFFMPEG_GPU ?: FfmpegPaths::gpu();
			$rFFProbeBin = $rFFPROBE ?: FfmpegPaths::probe();
		}

		$rStreamRow = StreamSource::streamRow(intval($rStreamID), true, $db);
		if ($rStreamRow === null) {
			return null;
		}
		$rStream = ['stream_info' => $rStreamRow];
		if ($rPortableMode) {
			// external_push is keyed by SERVER_ID, so composing it here would use
			// MAIN's bucket — wrong destinations and MAIN's push credentials in a
			// replicated Spec. A serve-only LB does not push; strip it so neither
			// buildLive nor the refusal checks compose or branch on it.
			$rStream['stream_info']['external_push'] = '[]';
		}
		// Portable mode composes for the TARGET LB, so its server context
		// (on_demand/parent_id, which drive loopback/LLOD) comes from the target's
		// row, not this node's. The default path reads this node's (null → SERVER_ID).
		$rTargetServerID = $rPortableMode ? intval($rPortable['server_id'] ?? SERVER_ID) : null;
		$rServerRow = StreamSource::serverRow(intval($rStreamID), $rTargetServerID, $db);
		if ($rServerRow === null) {
			return null;
		}
		$rStream['server_info'] = $rServerRow;
		$rStream['stream_arguments'] = StreamSource::arguments(intval($rStreamID), false, $db);

		$rInfo = $rStream['stream_info'];
		$rParentID = intval($rStream['server_info']['parent_id']);
		// Loopback (parent_id > 0) in portable mode: its real source is a relay URL
		// carrying live_streaming_pass, which must never be composed into a
		// replicated Spec. Signal loopback (the parent id only) so the serve-only
		// composer classifies it kind "loopback"; the LB's agent builds its own
		// node-local relay URL from that. The sentinel is distinct from a real Spec
		// (which never carries a top-level `loopback` key) and from null, and is
		// consumed only by StreamReplica::runtimeUpgrade (the sole portable caller).
		if ($rPortableMode && $rParentID > 0) {
			return ['loopback' => $rParentID];
		}
		// Kinds the PHP monitor keeps: a delayed stream runs its own playlist
		// worker off the encoder's, and a created channel resumes at an offset
		// computed at each start.
		if ((intval($rInfo['delay_minutes']) > 0 && $rParentID === 0) || $rInfo['type_key'] === 'created_live') {
			return null;
		}
		// rtmp_output re-publishes to the node's OWN rtmp port, composed from the
		// $rServers global (MAIN's, unset in the cluster process) with no portable
		// token — a replicated Spec would embed a wrong port. A serve-only LB does
		// not re-publish: refuse it portably (the stream stays "other"); a
		// node-rtmp-port token is a later placeholder if one is ever needed.
		if ($rPortableMode && intval($rInfo['rtmp_output'] ?? 0) === 1) {
			return null;
		}

		if ($rParentID > 0) {
			// Through the node's agent with DATAPLANE on (no secret in the command line), else the legacy URL.
			$rSources = [DataPlane::relayUrl($rServers, $rParentID, intval($rStreamID), (string) $rSettings['live_streaming_pass'])];
			$rLabels = ['Loopback: #' . $rParentID];
		} else {
			$rSources = array_values(array_filter(array_map('trim', (array) json_decode((string) $rInfo['stream_source'], true)), static fn(string $source): bool => $source !== ''));
			$rLabels = $rSources;
		}
		if (count($rSources) === 0) {
			return null;
		}
		foreach ($rSources as $rSource) {
			// A platform URL is resolved to a short-lived one at each start; a
			// command built now would carry a URL that expires under it.
			if (StreamUtils::needsResolver($rSource)) {
				return null;
			}
		}

		$rLoopback = $rParentID > 0;
		$rLLOD = !empty($rStream['server_info']['on_demand']) && ($rLoopback || intval($rInfo['llod']) > 0);
		$rSegmentSettings = ['seg_time' => intval($rSettings['seg_time']), 'seg_list_size' => intval($rSettings['seg_list_size']), 'seg_delete_threshold' => intval($rSettings['seg_delete_threshold'])];
		list($rProbesize, $rAnalyseDuration, $rTimeout) = self::resolveProbeSettings($rStream['server_info']['on_demand'], $rInfo['probesize_ondemand'], $rLLOD, $rSettings);

		$rEncrypt = !empty($rSettings['encrypt_hls']);
		if ($rPortableMode) {
			// Side-effect-free: the LB agent generates the key/IV and registers the
			// ingest socket at apply time (4b-ii). Here the socket is a token and no
			// key/IV file is written; the Spec's `encrypt` flag tells the agent when
			// to. The key/IV never appear in the Spec or command (the fanout, not
			// ffmpeg, encrypts — set via the ingest registration).
			$rIngestSock = '{ingest_sock}';
		} else {
			self::writeStreamKeyIv($rStreamID);
			// Loopback included: the playlist declares AES-128 whenever encrypt_hls is
			// on (HLSGenerator::tokenizeDaemonPlaylist), so a daemon fed without the
			// key served plain segments no player could decrypt.
			[$rEncKey, $rEncIV] = $rEncrypt ? IngestFeeder::streamKey($rStreamID) : [null, null];
			$rIngestSock = FanoutClient::registerIngest($rStreamID, $rEncKey, $rEncIV);
			if ($rIngestSock === null) {
				return null; // no daemon to feed: the stream runs the legacy way
			}
		}

		$rArgsByKey = [];
		foreach ($rStream['stream_arguments'] as $rArg) {
			$rArgsByKey[$rArg['argument_key']] = $rArg;
		}
		$rBackend = (string) ($rSettings['fanout_source_backend'] ?? 'auto');
		$rNativeStream = false;
		if ($rBackend !== 'ffmpeg') {
			$rRefusal = self::remuxRefusal($rInfo, $rArgsByKey);
			if ($rRefusal === null && !($rPortableMode ? in_array('remux', $rFeatures, true) : FanoutClient::supportsRemux())) {
				// The node's daemon predates `xc_fanout remux`. Handing it the
				// command would not fail cleanly — it would start a process that
				// tries to be a second daemon — so this stream stays on ffmpeg
				// until the binary is updated.
				$rRefusal = 'this node\'s xc_fanout has no native remuxer (update the daemon binary)';
			}
			$rNativeStream = $rRefusal === null;
			// noteProducer writes to this node's disk — skip in portable mode, which
			// composes for another node and must stay side-effect-free.
			if ($rRefusal !== null && !$rPortableMode) {
				self::noteProducer($rStreamID, 'ffmpeg runs this stream: ' . $rRefusal);
			}
		}
		$rPriority = !empty($rSettings['priority_backup']) && count($rSources) > 1 && !$rLoopback;
		// Asked once, of the daemon the hand-over just asked (supportsRemux() above).
		// Portable: never — writeNativeSource would write a file on MAIN the LB
		// agent never creates, leaving the command's source path dangling. The
		// source goes on the argv instead (tokenized like the rest).
		$rSourceFiles = $rNativeStream && !$rPortableMode && FanoutClient::supportsLive('remux_source_file');

		$rSpecSources = [];
		foreach ($rSources as $i => $rSource) {
			// The LB builds an opted-in driver's command locally; other drivers
			// cannot produce on that node.
			if ($rPortableMode && self::sourceDriverFor($rInfo, $rArgsByKey, (string) $rSource) !== null
				&& !SourceDriverRegistry::supportsLoadBalancer((string) $rSource)
			) {
				return null;
			}
			$rDriverEntries = self::driverSpecEntries($rStreamID, $rInfo, $rArgsByKey, (string) $rSource, (string) $i, $rSegmentSettings, $rIngestSock, $rPortableMode);
			if ($rDriverEntries !== null) {
				array_push($rSpecSources, ...$rDriverEntries);
				continue;
			}
			$rStreamSource = StreamUtils::parseStreamURL($rSource, (string) ($rArgsByKey['proxy']['value'] ?? ''), (int) ($rArgsByKey['max_height']['value'] ?? 0));
			$rProtocol = strtolower(substr($rStreamSource, 0, (int) strpos($rStreamSource, '://')));
			$rArguments = $rStream['stream_arguments'];
			$rIsXC_VM = $rLoopback || StreamUtils::detectXC_VM($rStreamSource);
			if ($rIsXC_VM && !$rLoopback && !empty($rSettings['send_xc_vm_header'])) {
				$rArguments = self::appendHeaderArgument($rArguments, 'X-XC_VM-Detect:1');
			}
			$rProbeArguments = self::appendHeaderArgument($rArguments, 'X-XC_VM-Prebuffer:1');
			if ($rIsXC_VM && !empty($rStream['server_info']['on_demand']) && !empty($rSettings['request_prebuffer'])) {
				$rArguments = self::appendHeaderArgument($rArguments, 'X-XC_VM-Prebuffer:1');
			}
			$rFetchOptions = implode(' ', StreamUtils::getArguments($rArguments, $rProtocol, 'fetch'));

			$rFFMPEG = self::buildLive([
				// Portable: force dts_legacy_ffmpeg off so buildLive does not swap the
				// {ffmpeg_cpu} token for MAIN's legacy binary path (FfmpegPaths::legacy)
				// on AC3/EAC3 — the token must survive; -nofix_dts is the target's call.
				'stream' => $rStream, 'settings' => ($rPortableMode ? ['dts_legacy_ffmpeg' => 0] + $rSettings : $rSettings), 'servers' => $rServers,
				'streamID' => $rStreamID, 'streamSource' => $rStreamSource,
				'fetchOptions' => $rFetchOptions, 'ffprobe' => self::cachedProbe($rSource, $rStreamSource),
				'protocol' => $rProtocol, 'source' => $rSource,
				'segmentSettings' => $rSegmentSettings, 'externalPush' => [],
				'probesize' => $rProbesize, 'analyseDuration' => $rAnalyseDuration,
				'llod' => $rLLOD, 'loopback' => $rLoopback,
				'segmentStart' => 0, 'delayActive' => false,
				'ffmpegCpu' => $rFFMPEGCpu, 'ffmpegGpu' => $rFFMPEGGpu,
				// Portable: the command carries the {ffmpeg_cpu} token, but -nofix_dts
				// is a property of the ffmpeg version/build (cluster-wide), so decide
				// it from MAIN's real binary of that version — the same build the
				// target resolves the token to. Only the boolean flag reaches the
				// command, never this path. null off-portable keeps today's behaviour.
				'ffmpegReal' => $rPortableMode ? ($rFFMPEG_CPU ?: FfmpegPaths::cpu()) : null,
				'ingestSock' => $rIngestSock, 'supervised' => true,
			]);

			$rEntry = ['label' => $rLabels[$i], 'cmd' => $rFFMPEG];
			if ($rNativeStream && self::isNativeSource($rStreamSource)) {
				$rNative = [
					'streamID' => $rStreamID, 'source' => $rStreamSource, 'arguments' => array_column($rArguments, null, 'argument_key'),
					'segmentSettings' => $rSegmentSettings, 'ingestSock' => $rIngestSock,
					'settings' => $rSettings, 'binary' => $rPortableMode ? '{binary}' : FanoutClient::binaryPath(),
				];
				$rNative['sourceFile'] = $rSourceFiles ? self::writeNativeSource($rNative, intval($i)) : null;
				if ($rSourceFiles && $rNative['sourceFile'] === null) {
					// Like every other way this code falls back, said in the stream's log.
					self::noteProducer($rStreamID, 'source #' . $i . ': its source file could not be written, so its URL and fetch options are on the command line');
				}
				$rEntry['cmd'] = self::buildNativeLive($rNative);
				if ($rBackend === 'auto') {
					$rEntry['fallback_cmd'] = $rFFMPEG;
				}
			} elseif ($rNativeStream && !$rPortableMode) {
				self::noteProducer($rStreamID, 'ffmpeg runs source #' . $i . ': ' . strtolower((string) parse_url($rStreamSource, PHP_URL_SCHEME)) . ':// is not a scheme the remuxer reads');
			}
			if ($rPriority) {
				$rProbeOptions = implode(' ', StreamUtils::getArguments($rProbeArguments, $rProtocol, 'fetch'));
				$rEntry['probe_cmd'] = 'timeout ' . intval($rTimeout) . ' ' . $rFFProbeBin . ' ' . $rProbeOptions . ' -probesize ' . intval($rProbesize) . ' -analyzeduration ' . intval($rAnalyseDuration) . ' -i ' . escapeshellarg($rStreamSource) . ' -v quiet -print_format json -show_streams -show_format';
			}
			$rSpecSources[] = $rEntry;
		}
		if ($rSpecSources === []) {
			return null; // every source refused; the PHP monitor refuses them too and fails the stream
		}
		$rPolicy = self::supervisorPolicy($rStream['server_info'], $rSettings, count($rSpecSources), intval($rTimeout));
		$rPolicy['start_timeout_sec'] = max($rPolicy['start_timeout_sec'], self::driverStartTimeout($rSources));

		$rSpec = [
			'sources'     => $rSpecSources,
			'policy'      => $rPolicy,
			'health'      => self::supervisorHealth($rInfo, $rSettings),
			'pid_path'    => STREAMS_PATH . $rStreamID . '_.pid',
			'errors_path' => STREAMS_PATH . $rStreamID . '.errors',
			'log_path'    => (SettingsManager::get('save_restart_logs') != 0 ? LOGS_TMP_PATH . 'stream_log.log' : ''),
			'server_id'   => $rPortableMode ? intval($rTargetServerID) : intval(SERVER_ID),
			// Both producers name this stream's playlist, and nothing else does:
			// an encoder that outlived a daemon restart is recognised by it.
			'adopt_match' => STREAMS_PATH . $rStreamID . '_.m3u8',
		];
		if ($rPortableMode) {
			// The composed commands embed STREAMS_PATH/LOGS_TMP_PATH (via buildLive),
			// as do the Spec's own paths: tokenize them all so the target node
			// resolves them. server_id and the encrypt signal are set explicitly.
			$rSpec = self::tokenizeNodePaths($rSpec);
			$rSpec['server_id'] = '{server_id}';
			$rSpec['encrypt'] = $rEncrypt;
			// Fail closed: a node-local binary or install path surviving in the Spec
			// means a buildLive branch reached past the placeholders (a legacy-ffmpeg
			// swap, a driver, a path we don't tokenize). Emit no directive rather than
			// replicate MAIN's path/binary to the LB — the stream stays "other".
			if (self::portableSpecHasNodeConcrete($rSpec)) {
				return null;
			}
		}
		return $rSpec;
	}

	/**
	 * Whether a composed portable Spec still carries a node-local absolute binary
	 * or install path (which should have been a placeholder token). A backstop for
	 * buildLive branches that resolve a concrete path despite the token inputs.
	 */
	private static function portableSpecHasNodeConcrete(array $rSpec): bool {
		$rJson = (string) json_encode($rSpec, JSON_UNESCAPED_SLASHES);
		// These two CLI entry points are installed at the same fixed path on every LB.
		if (defined('PHP_BIN') && defined('MAIN_HOME')) {
			$rJson = str_replace(PHP_BIN . ' ' . MAIN_HOME . 'console.php source:run ', '{lb_driver_run} ', $rJson);
			$rJson = str_replace(PHP_BIN . ' ' . MAIN_HOME . 'console.php source:probe ', '{lb_driver_probe} ', $rJson);
		}
		$rConcretes = [FfmpegPaths::cpu(), FfmpegPaths::gpu(), FfmpegPaths::probe(), FfmpegPaths::legacy()];
		if (defined('MAIN_HOME')) {
			$rConcretes[] = MAIN_HOME;
		}
		if (defined('PHP_BIN')) {
			$rConcretes[] = PHP_BIN;
		}
		foreach ($rConcretes as $rConcrete) {
			$rConcrete = (string) $rConcrete;
			// Only absolute paths are distinctive enough to match on (a bare
			// "ffmpeg" would false-positive); an absolute MAIN path never belongs.
			if (strpos($rConcrete, '/') !== false && strpos($rJson, $rConcrete) !== false) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace this node's absolute path constants with portable tokens throughout
	 * a supervisor Spec (4b-i): STREAMS_PATH → {streams}, LOGS_TMP_PATH → {logs}.
	 * Walks every string, so a path embedded in a composed command is tokenized
	 * too. The two constants are distinct absolute directories, so strtr replaces
	 * them unambiguously.
	 */
	private static function tokenizeNodePaths(array $rSpec): array {
		$rMap = [STREAMS_PATH => '{streams}', LOGS_TMP_PATH => '{logs}'];
		$rWalk = static function ($rValue) use (&$rWalk, $rMap) {
			if (is_array($rValue)) {
				return array_map($rWalk, $rValue);
			}
			return is_string($rValue) ? strtr($rValue, $rMap) : $rValue;
		};
		return $rWalk($rSpec);
	}

	/**
	 * The last ffprobe result cached for a source, for the codec-dependent parts
	 * of an ffmpeg command. A supervised spec carries a command for EVERY source,
	 * and probing each one on the hand-over path would cost seconds per source,
	 * so a source with nothing cached gets the minimum buildLive() needs.
	 */
	private static function cachedProbe(string $rSource, string $rStreamSource): array {
		$rCache = CACHE_TMP_PATH . hash('sha256', $rSource);
		if (file_exists($rCache)) {
			$rProbe = @igbinary_unserialize((string) @file_get_contents($rCache));
			if (is_array($rProbe) && !isset($rProbe['codecs']) && isset($rProbe['streams'])) {
				$rProbe = FFprobeRunner::parseFFProbe($rProbe);
			}
			if (is_array($rProbe) && isset($rProbe['codecs'])) {
				return $rProbe;
			}
		}
		$rPath = strtolower((string) parse_url($rStreamSource, PHP_URL_PATH));
		return ['container' => (substr($rPath, -5) === '.m3u8' ? 'hls' : 'mpegts'), 'codecs' => []];
	}

	/**
	 * Kill this stream's PHP watchdog, if one is running — only ever a process
	 * whose command line is exactly `XC_VM[<id>]`. Leaves its encoder alone: a
	 * hand-over without a restart adopts it.
	 */
	private static function killPhpMonitor(int $rStreamID): void {
		$rCandidates = [];
		if (file_exists(STREAMS_PATH . $rStreamID . '_.monitor')) {
			$rCandidates[] = intval(@file_get_contents(STREAMS_PATH . $rStreamID . '_.monitor'));
		}
		if (StreamSource::local()) {
			$rCandidates[] = intval(StreamRuntime::get($rStreamID)['monitor_pid'] ?? 0);
		} elseif (!NodeRole::refusesConnects()) {
			self::db()->query('SELECT `monitor_pid` FROM `streams_servers` WHERE `stream_id` = ? AND `server_id` = ?', $rStreamID, SERVER_ID);
			if (self::db()->num_rows() > 0) {
				$rCandidates[] = intval(self::db()->get_row()['monitor_pid']);
			}
		}
		foreach (array_unique($rCandidates) as $rPID) {
			if ($rPID > 0 && ProcessManager::isMonitorAlive($rPID, $rStreamID)) {
				posix_kill($rPID, 9);
			}
		}
		@unlink(STREAMS_PATH . $rStreamID . '_.monitor');
	}

	/**
	 * Hand a live stream to the fanout daemon's supervisor — what startMonitor()
	 * does instead of spawning a PHP watchdog.
	 *
	 * Without a restart, a stream the daemon already supervises is left alone,
	 * and a running encoder is adopted rather than replaced (a PHP-monitored
	 * stream moves over without a blip); nothing is touched unless the daemon can
	 * take the stream. With a restart, whatever is running is ended first — the
	 * PHP monitor's restart semantics.
	 *
	 * @param int  $rStreamID Stream id.
	 * @param bool $rRestart  Restart it (an admin start/restart) rather than take it as it is.
	 * @return bool True when the daemon is now supervising it; false = run the PHP monitor.
	 */
	public static function superviseStream(int $rStreamID, bool $rRestart): bool {
		if (!self::supervisionEnabled()) {
			return false;
		}
		// Asked before anything is touched: a daemon that is down or not taking
		// hand-overs leaves the stream entirely to the PHP monitor.
		$rStates = FanoutClient::monitorStates();
		if ($rStates === null || empty($rStates['accepting'])) {
			return false;
		}
		if (!$rRestart && isset($rStates['streams'][(string) $rStreamID])) {
			return true; // already supervised
		}

		if ($rRestart) {
			// End everything first — the spec below writes the stream's fresh HLS
			// key/iv, which the cleanup would otherwise delete.
			self::killPhpMonitor($rStreamID);
			FanoutClient::release($rStreamID);
			self::killProducer($rStreamID, false);
			shell_exec('rm -f ' . STREAMS_PATH . intval($rStreamID) . '_*');
		}

		// Built before anything of a running stream is touched: a stream the
		// daemon will not take keeps its PHP monitor and its encoder as they are.
		$rSpec = self::buildSupervisorSpec($rStreamID);
		if ($rSpec === null) {
			return false;
		}

		$rAdopting = false;
		if (!$rRestart) {
			// One watchdog at a time: the PHP monitor goes before the daemon takes
			// over, and a producer the daemon cannot adopt goes with it.
			self::killPhpMonitor($rStreamID);
			$rAdopting = self::killProducer($rStreamID, true);
		}

		// The daemon is the monitor now: record its pid where the panel looks for
		// "is anything watching this stream" BEFORE handing over. The reconcile
		// releases any supervised stream whose row reads stopped, and must not
		// catch this one in the moment between the hand-over and this write. A
		// fresh start is marked in progress until the reconcile sees it confirmed;
		// an adopted, already-running one keeps its status and start time.
		$rDaemonPID = intval($rStates['daemon_pid'] ?? 0) ?: null;
		if ($rAdopting) {
			StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['monitor_pid' => $rDaemonPID], self::db());
		} else {
			StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['monitor_pid' => $rDaemonPID, 'pid' => null, 'stream_status' => 2, 'to_analyze' => 0, 'stream_started' => time(), 'current_source' => $rSpec['sources'][0]['label']], self::db());
		}

		if (!FanoutClient::supervise($rStreamID, $rSpec)) {
			// Refused after all. Make sure the daemon holds nothing for this stream
			// before a PHP monitor starts a second producer for it; the PHP
			// monitor records its own pid over the daemon's.
			FanoutClient::release($rStreamID);
			return false;
		}
		self::recordCommand($rStreamID, $rSpec);
		self::updateStream($rStreamID);
		return true;
	}

	/**
	 * Record the command(s) handed to the supervisor beside the stream's files,
	 * the way the self-launched path records its ffmpeg line in `<id>_.ffmpeg`:
	 * the native remuxer's goes to `<id>_.fanout`, ffmpeg's (the command itself,
	 * or the fallback the supervisor switches to in `auto`) to `<id>_.ffmpeg`.
	 * Purely a forensic record — nothing reads these back — but it is the first
	 * thing anyone opens when a channel misbehaves, and a supervised stream used
	 * to leave none. Both are removed with the rest of `<id>_*` when it stops.
	 */
	private static function recordCommand(int $rStreamID, array $rSpec): void {
		$rCmd = (string) ($rSpec['sources'][0]['cmd'] ?? '');
		$rFanout = STREAMS_PATH . $rStreamID . '_.fanout';
		$rFFMPEG = STREAMS_PATH . $rStreamID . '_.ffmpeg';
		if (self::isRemuxCommand($rCmd)) {
			@file_put_contents($rFanout, $rCmd);
			$rFallback = (string) ($rSpec['sources'][0]['fallback_cmd'] ?? '');
			if ($rFallback !== '') {
				@file_put_contents($rFFMPEG, $rFallback);
			} else {
				@unlink($rFFMPEG);
			}
			return;
		}
		@file_put_contents($rFFMPEG, $rCmd);
		@unlink($rFanout);
	}

	/**
	 * Append a panel-side line to the stream's error log — the file the producer's
	 * own stderr goes to, and the one an operator opens. Used for the decisions
	 * that happen before any producer exists, above all "why is this channel on
	 * ffmpeg when the native backend is on".
	 */
	private static function noteProducer(int $rStreamID, string $rLine): void {
		@file_put_contents(STREAMS_PATH . $rStreamID . '.errors', date('Y/m/d H:i:s') . ' [panel] ' . $rLine . "\n", FILE_APPEND);
	}

	/** Whether a supervisor command line is the daemon's native remuxer. */
	private static function isRemuxCommand(string $rCmd): bool {
		return strpos($rCmd, ' remux ') !== false && strpos($rCmd, FanoutClient::binaryPath()) !== false;
	}

	/**
	 * End this stream's running producer, if it has one — or, with $rKeepAdoptable,
	 * only if the daemon could not adopt it: adoption needs the producer's command
	 * line to name this stream's playlist (spec adopt_match), which ffmpeg and the
	 * native remuxer do and the PHP LLOD segmenter and PHP loopback relay do not.
	 * Left running, one of those would share the stream's files with the
	 * replacement the daemon starts.
	 *
	 * @return bool True when an adoptable producer was left running.
	 */
	private static function killProducer(int $rStreamID, bool $rKeepAdoptable): bool {
		$rPID = self::pidFromFileOrColumn($rStreamID, 'pid', '_.pid');
		if ($rPID <= 0 || !ProcessChecker::checkPID($rPID, [$rStreamID . '_.m3u8', $rStreamID . '_%d.ts', 'LLOD[' . $rStreamID . ']', 'Loopback[' . $rStreamID . ']'])) {
			return false;
		}
		if ($rKeepAdoptable && strpos((string) @file_get_contents('/proc/' . $rPID . '/cmdline'), STREAMS_PATH . $rStreamID . '_.m3u8') !== false) {
			return true;
		}
		posix_kill($rPID, 9);
		return false;
	}

	/**
	 * Bring streams_servers in step with what the fanout supervisor reports for
	 * this server's streams — the DB writes the PHP monitor used to make itself.
	 * Called by cron:streams every pass and by the signals daemon every few
	 * seconds, so a start or a failure shows in the panel promptly.
	 *
	 * Streams the daemon supervises but the panel no longer runs here (deleted,
	 * or stopped in a race) are released.
	 *
	 * @param array|null $rStates FanoutClient::monitorStates(), or null to fetch it.
	 * @return int[]|null Ids supervised after the pass; null when the daemon is
	 *                    unreachable or the rows could not be read (unknown —
	 *                    never "none").
	 */
	public static function reconcileSupervised(?array $rStates = null): ?array {
		if ($rStates === null) {
			$rStates = FanoutClient::monitorStates();
		}
		if ($rStates === null) {
			return null;
		}
		$rIDs = array_map('intval', array_keys($rStates['streams']));
		if (count($rIDs) === 0) {
			return [];
		}
		$db = self::db();
		$rColumns = ['stream_id', 'pid', 'monitor_pid', 'stream_status', 'current_source', 'stream_started', 'stream_info', 'audio_codec', 'video_codec', 'resolution', 'bitrate', 'compatible'];
		$rLocal = StreamSource::local();
		$rRows = [];
		if ($rLocal) {
			// This node's rows from its replica, their state from its own store.
			foreach ($rIDs as $rID) {
				$rEntry = ReplicaStreamCache::get($rID);
				$rServer = $rEntry === null ? null : StreamSource::server($rID, $rEntry);
				if ($rServer !== null) {
					$rRows[$rID] = array_intersect_key($rServer, array_flip($rColumns));
				}
			}
		} else {
			// Not read is not none: every stream no row names is released below.
			if (!$db->query('SELECT `' . implode('`, `', $rColumns) . '` FROM `streams_servers` WHERE `server_id` = ? AND `stream_id` IN (' . implode(',', $rIDs) . ')', SERVER_ID)) {
				return null;
			}
			foreach ($db->get_rows() as $rRow) {
				$rRows[intval($rRow['stream_id'])] = $rRow;
			}
		}

		$rKept = [];
		$rChanged = [];
		// On a node whose agent follows the fanout's monitor feed, MAIN derives
		// this state from those events (EventIngest, stream.monitor); the
		// reconcile only releases what nothing should produce, and keeps the
		// state in the node's own store when its readers take it from there.
		$rWrite = !NodeFlows::on(NodeFlows::STREAMS) || !NodeFlows::agentHas('fanout_events');
		foreach ($rStates['streams'] as $rID => $rState) {
			$rID = intval($rID);
			$rRow = $rRows[$rID] ?? null;
			// No row, or a row the panel has marked stopped: nothing should be
			// producing this stream here.
			if ($rRow === null || (is_null($rRow['monitor_pid']) && is_null($rRow['pid']) && intval($rRow['stream_status']) === 0)) {
				FanoutClient::release($rID);
				continue;
			}
			$rKept[] = $rID;
			if (!$rWrite && !$rLocal) {
				continue;
			}
			$rSet = self::supervisedRowUpdate($rRow, $rState, (bool) SettingsManager::get('player_allow_hevc'), time());
			if (count($rSet) > 0 && $rWrite) {
				StreamStateWriter::update($rID, intval(SERVER_ID), $rSet, $db);
				$rChanged[] = $rID;
			} elseif (count($rSet) > 0) {
				// The agent sends MAIN this state (stream.monitor): kept, not sent again.
				StreamRuntime::keep(['stream_id' => $rID], $rSet, static fn (): bool => true);
			}
		}
		if (count($rChanged) > 0) {
			self::updateStreams($rChanged);
		}
		return $rKept;
	}

	/**
	 * The streams_servers changes one supervisor state implies, as column =>
	 * value; only columns whose value differs. PURE. MAIN runs it too, on a
	 * node's `stream.monitor` events (EventIngest).
	 *
	 * Status follows the PHP monitor's meaning: 2 while a start is in progress,
	 * 0 once it is confirmed, 1 when the supervisor has given up or is between
	 * failed starts. Metadata the daemon could not determine is left as it is —
	 * a correct value is never overwritten with a blank.
	 *
	 * @param array $rRow       Current streams_servers columns.
	 * @param array $rState     One stream's supervisor state.
	 * @param bool  $rAllowHevc player_allow_hevc (for `compatible`).
	 * @param int   $rNow       Current time.
	 * @return array Column => new value.
	 */
	public static function supervisedRowUpdate(array $rRow, array $rState, bool $rAllowHevc, int $rNow): array {
		$rRunning = !empty($rState['running']);
		$rConfirmed = $rRunning && !empty($rState['confirmed']);
		if ($rConfirmed) {
			$rStatus = 0;
		} elseif (!empty($rState['gave_up']) || (!$rRunning && intval($rState['failures'] ?? 0) > 0)) {
			$rStatus = 1;
		} else {
			$rStatus = 2;
		}
		$rWant = [
			'stream_status' => $rStatus,
			'pid'           => ($rRunning && intval($rState['pid'] ?? 0) > 0) ? intval($rState['pid']) : null,
		];
		if (intval($rState['daemon_pid'] ?? 0) > 0) {
			$rWant['monitor_pid'] = intval($rState['daemon_pid']);
		}
		if (($rState['source'] ?? '') !== '') {
			$rWant['current_source'] = (string) $rState['source'];
		}
		// stream_started is when the running producer came up.
		if ($rConfirmed && intval($rRow['stream_status']) !== 0) {
			$rWant['stream_started'] = $rNow - intdiv(intval($rState['uptime_ms'] ?? 0), 1000);
		}

		// The daemon reads codecs and picture size off the bytes it is fanning out,
		// so a supervised stream needs no ffprobe. Both shapes the panel keeps are
		// written: the flat columns it filters and sorts on, and the `stream_info`
		// JSON — which is what the streams list renders (resolution, codecs), what
		// the adaptive master playlist takes BANDWIDTH and RESOLUTION from, and
		// where stream/auth.php reads the viewer's video codec. Without it a
		// supervised stream showed "? x ?" and "N/A", and every adaptive variant
		// was dropped for want of a width.
		$rMeta = (isset($rState['meta']) && is_array($rState['meta'])) ? $rState['meta'] : [];
		$rInfo = json_decode((string) ($rRow['stream_info'] ?? ''), true);
		if (!is_array($rInfo)) {
			$rInfo = [];
		}
		$rInfoWas = $rInfo;
		if (!empty($rMeta['video_codec']) || !empty($rMeta['audio_codec'])) {
			$rVideo = (string) ($rMeta['video_codec'] ?? '') ?: $rRow['video_codec'];
			$rAudio = (string) ($rMeta['audio_codec'] ?? '') ?: $rRow['audio_codec'];
			$rWant['video_codec'] = $rVideo;
			$rWant['audio_codec'] = $rAudio;
			$rCodecs = [];
			if ($rVideo) {
				$rCodecs['video'] = ['codec_name' => $rVideo, 'codec_type' => 'video'];
			}
			if ($rAudio) {
				$rCodecs['audio'] = ['codec_name' => $rAudio, 'codec_type' => 'audio'];
			}
			$rWant['compatible'] = intval(DiagnosticsService::checkCompatibility(['codecs' => $rCodecs], $rAllowHevc));
			foreach ($rCodecs as $rKind => $rCodec) {
				$rInfo['codecs'][$rKind] = array_merge(
					is_array($rInfo['codecs'][$rKind] ?? null) ? $rInfo['codecs'][$rKind] : [],
					$rCodec
				);
			}
		}
		if (intval($rMeta['height'] ?? 0) > 0) {
			$rWant['resolution'] = StreamSorter::getNearest([240, 360, 480, 576, 720, 1080, 1440, 2160], intval($rMeta['height']));
			$rInfo['codecs']['video']['height'] = intval($rMeta['height']);
		}
		if (intval($rMeta['width'] ?? 0) > 0) {
			$rInfo['codecs']['video']['width'] = intval($rMeta['width']);
		}
		if (intval($rMeta['bitrate_kbps'] ?? 0) > 0) {
			$rWant['bitrate'] = intval($rMeta['bitrate_kbps']);
			// The column is kbit/s, this JSON field is ffprobe's format.bit_rate —
			// bit/s, which is also what the adaptive playlist's BANDWIDTH wants.
			$rInfo['bitrate'] = intval($rMeta['bitrate_kbps']) * 1000;
		}
		if ($rInfo !== $rInfoWas) {
			$rWant['stream_info'] = json_encode($rInfo);
		}

		$rSet = [];
		foreach ($rWant as $rCol => $rVal) {
			$rHave = $rRow[$rCol] ?? null;
			if ((is_null($rVal) !== is_null($rHave)) || (!is_null($rVal) && (string) $rVal !== (string) $rHave)) {
				$rSet[$rCol] = $rVal;
			}
		}
		return $rSet;
	}

	public static function createChannelItem($rStreamID, $rSource, bool $rCopy = false, ?array $rNormalize = null) {
		global $rSettings, $rServers, $rFFMPEG_CPU, $rFFMPEG_GPU;
		$db = self::db();
		$rStream = [];
		$rLoopback = false;
		// The channel and this node's row: MAIN's database, or its replica and its own store (StreamSource::local).
		$rChannel = StreamSource::channelRow(intval($rStreamID), $db);
		if ($rChannel !== null) {
			$rStream['stream_info'] = $rChannel;
			$rServer = self::ownServerRow(intval($rStreamID), $db);
			if ($rServer !== null) {
				$rStream['server_info'] = $rServer;
				$rMD5 = md5($rSource);
				list($rServerID, $rSourcePath) = self::resolveChannelSource($rSource, $rServers);

				if ($rServerID == SERVER_ID && intval($rStream['stream_info']['movie_symlink']) == 1) {
					$rExtension = pathinfo($rSource)['extension'];
					if (strlen($rExtension) == 0) {
						$rExtension = 'mp4';
					}
					$rCommand = 'ln -sfn ' . escapeshellarg($rSourcePath) . ' "' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.' . escapeshellcmd($rExtension) . '" >/dev/null 2>/dev/null & echo $! > "' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid"';
				} else {
					$rStream['stream_info']['transcode_attributes'] = json_decode($rStream['stream_info']['profile_options'], true);
					if (!is_array($rStream['stream_info']['transcode_attributes'])) {
						$rStream['stream_info']['transcode_attributes'] = [];
					}
					if ($rCopy || $rNormalize !== null) { // channelItemPlan: remux, or (no profile) normalize below
						$rStream['stream_info']['transcode_attributes'] = [];
					}

					$rLogoOptions = self::buildLogoFilterOptions($rStream['stream_info']['transcode_attributes'], $rLoopback);

					$rGPUOptions = (isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rStream['stream_info']['transcode_attributes']['gpu']['cmd'] : '');
					$rInputCodec = self::resolveGpuInputCodec($rGPUOptions, $rSourcePath);

					$rCommand = ((isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rFFMPEG_GPU : $rFFMPEG_CPU)) . ' -y -nostdin -hide_banner -loglevel ' . (($rSettings['ffmpeg_warnings'] ? 'warning' : 'error')) . ' -err_detect ignore_err -progress "' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.progress" {GPU} -fflags +genpts -async 1 -i {STREAM_SOURCE} {LOGO} ';

					if ($rNormalize === null) {
						self::applyDefaultCopyCodecs($rStream['stream_info']['transcode_attributes']);
					}
					if (isset($rStream['stream_info']['transcode_attributes']['gpu'])) {
						$rCommand .= '-gpu ' . intval($rStream['stream_info']['transcode_attributes']['gpu']['device']) . ' ';
					}
					$rCommand .= '{TRANSCODE} ';
					$rCommand .= '-strict -2 -mpegts_flags +initial_discontinuity -f mpegts "' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.ts"';
					$rCommand .= ' >/dev/null 2>"' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.errors" & echo $! > "' . CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid"';
					// One pass, as in buildLive(): a value is not read for tokens itself.
					$rCommand = strtr($rCommand, [
						'{GPU}' => strtr((string) $rGPUOptions, ['{INPUT_CODEC}' => $rInputCodec]),
						'{INPUT_CODEC}' => $rInputCodec,
						'{LOGO}' => $rLogoOptions,
						'{STREAM_SOURCE}' => escapeshellarg($rSourcePath),
						'{TRANSCODE}' => $rNormalize !== null ? self::channelTranscodeArgs($rNormalize) : implode(' ', StreamUtils::parseTranscode($rStream['stream_info']['transcode_attributes'])),
					]);
				}

				shell_exec($rCommand);
				return intval(file_get_contents(CREATED_PATH . intval($rStreamID) . '_' . $rMD5 . '.pid'));
			}
			return false;
		}
		return false;
	}

	/**
	 * Stop a running channel stream.
	 *
	 * @param int  $rStreamID Stream id.
	 * @param bool $rStop     Mark the stream as fully stopped (not just restarting).
	 * @param bool $rIdle     An on-demand stream stopped for having no viewers:
	 *                        its stream_info is kept (see resetStreamServerRow).
	 * @return mixed Stop result.
	 */
	public static function stopStream(int $rStreamID, bool $rStop = false, bool $rIdle = false) {
		// A supervised stream is released FIRST: its producer dying is exactly
		// what the fanout supervisor restarts, so killing it before the release
		// would have the daemon start a replacement and the stream refuse to stop.
		// The release kills the producer itself. A no-op for a stream the daemon
		// does not supervise (or a daemon that is not there).
		FanoutClient::release(intval($rStreamID));

		$rMonitor = self::pidFromFileOrColumn($rStreamID, 'monitor_pid', '_.monitor');

		if (0 < $rMonitor && ProcessChecker::checkPID($rMonitor, ['XC_VM[' . $rStreamID . ']']) && is_numeric($rMonitor)) {
			posix_kill($rMonitor, 9);
		}

		$rPID = self::pidFromFileOrColumn($rStreamID, 'pid', '_.pid');

		if (0 < $rPID && ProcessChecker::checkPID($rPID, [$rStreamID . '_.m3u8', $rStreamID . '_%d.ts', 'LLOD[' . $rStreamID . ']', 'Loopback[' . $rStreamID . ']']) && is_numeric($rPID)) {
			posix_kill($rPID, 9);
		}

		ConnectionTracker::clearQueue(intval($rStreamID));

		// Drop any xc_fanout daemon ingest listener for this stream (ADR 0003, A2).
		// No-op when the daemon isn't reachable.
		FanoutClient::unregister(intval($rStreamID));

		self::streamLog($rStreamID, SERVER_ID, 'STREAM_STOP');
		shell_exec('rm -f ' . STREAMS_PATH . intval($rStreamID) . '_*');

		if ($rStop) {
			shell_exec('rm -f ' . DELAY_PATH . intval($rStreamID) . '_*');
			self::resetStreamServerRow($rStreamID, true, $rIdle);
			self::updateStream($rStreamID);
		}
	}

	/**
	 * Stop a running movie (VOD) stream.
	 *
	 * @param int  $rStreamID Stream id.
	 * @param bool $rForce    Force stop.
	 * @return mixed Stop result.
	 */
	public static function stopMovie(int $rStreamID, bool $rForce = false) {
		$db = self::db();
		self::killMovieEncodes($rStreamID);
		if ($rForce) {
			self::deleteMovieFiles($rStreamID);
		} else {
			SignalDispatcher::cache(intval(SERVER_ID), ['type' => 'delete_vod', 'id' => $rStreamID], false, false, $db);
		}
		self::resetStreamServerRow($rStreamID);
		self::updateStream($rStreamID);
	}

	/**
	 * Kill the processes writing this movie's output (VOD_PATH/<id>.<ext>).
	 *
	 * Matches the path as a fixed substring of each command line in /proc, with
	 * no shell. The trailing dot keeps movie 5 from matching movie 50; an older
	 * `ps | grep '/5.'` treated the dot as a regex wildcard and killed both.
	 *
	 * @param int $rStreamID Stream id.
	 * @return array<int> PIDs that were sent SIGKILL.
	 */
	private static function killMovieEncodes(int $rStreamID): array {
		$rKilled = [];
		foreach (ProcessManager::findProcessPIDs([VOD_PATH . $rStreamID . '.']) as $rPID) {
			if (ProcessManager::kill($rPID)) {
				$rKilled[] = $rPID;
			}
		}
		return $rKilled;
	}

	/**
	 * Delete this movie's output files (VOD_PATH/<id>.*) without a shell.
	 *
	 * @param int $rStreamID Stream id.
	 */
	private static function deleteMovieFiles(int $rStreamID): void {
		foreach (glob(VOD_PATH . $rStreamID . '.*') ?: [] as $rFile) {
			if (is_file($rFile) || is_link($rFile)) {
				unlink($rFile);
			}
		}
	}

	/**
	 * Queue a movie (VOD) to be started.
	 *
	 * @param int      $rStreamID Stream id.
	 * @param int|null $rServerID Target server id, or null for the default.
	 * @return bool False when the node could not queue it (mode 2 without the CONTENT flow).
	 */
	public static function queueMovie(int $rStreamID, ?int $rServerID = null) {
		return QueueSink::enqueue('movie', [$rStreamID], $rServerID ?: (int) SERVER_ID);
	}

	/**
	 * Queue multiple movies to be started.
	 *
	 * @param int[]    $rStreamIDs Stream ids.
	 * @param int|null $rServerID  Target server id, or null for the default.
	 * @return void
	 */
	public static function queueMovies(array $rStreamIDs, ?int $rServerID = null) {
		QueueSink::enqueue('movie', $rStreamIDs, $rServerID ?: (int) SERVER_ID);
	}

	/**
	 * Refresh movie metadata/processing for the given ids.
	 *
	 * @param int[] $rIDs  Stream ids.
	 * @param int   $rType Refresh type.
	 * @return void
	 */
	public static function refreshMovies(array $rIDs, int $rType = 1) {
		$db = self::db();
		if (0 < count($rIDs)) {
			$db->query('DELETE FROM `watch_refresh` WHERE `type` = ? AND `stream_id` IN (' . implode(',', array_map('intval', $rIDs)) . ');', $rType);
			$rQuery = '';
			foreach ($rIDs as $rID) {
				if (0 < $rID) {
					$rQuery .= '(' . intval($rType) . ', ' . intval($rID) . ', 0),';
				}
			}
			if (!empty($rQuery)) {
				$rQuery = rtrim($rQuery, ',');
				$db->query('INSERT INTO `watch_refresh`(`type`, `stream_id`, `status`) VALUES ' . $rQuery . ';');
			}
		}
	}

	/**
	 * Start a movie (VOD) stream.
	 *
	 * @param int $rStreamID Stream id.
	 * @return int|false The encoder's pid, or false when it did not start.
	 */
	public static function startMovie(int $rStreamID): int|false {
		global $rSettings, $rServers, $rFFMPEG_CPU, $rFFMPEG_GPU;
		$db = self::db();
		$rStream = [];
		$rLoopback = false;
		$rStreamRow = StreamSource::streamRow(intval($rStreamID), false, $db);
		if ($rStreamRow !== null) {
			$rStream['stream_info'] = $rStreamRow;
			$rServerRow = StreamSource::serverRow(intval($rStreamID), null, $db);
			if ($rServerRow !== null) {
				$rStream['server_info'] = $rServerRow;
				$rStream['stream_arguments'] = StreamSource::arguments(intval($rStreamID), false, $db);

				list($rStreamSource) = json_decode($rStream['stream_info']['stream_source'], true);
				if (substr($rStreamSource, 0, 2) == 's:') {
					$rMovieSource = explode(':', $rStreamSource, 3);
					$rMovieServerID = $rMovieSource[1];
					if ($rMovieServerID != SERVER_ID && !self::isLocallyMountedPath($rMovieSource[2])) {
						$rMoviePath = DataPlane::fileUrl($rServers, intval($rMovieServerID), $rMovieSource[2]);
					} else {
						// Recorded owner is a different server, but the path also
						// resolves on THIS server's filesystem (shared mount) use
						// it directly and report ourselves as the owner so the
						// `ln -s` branch below fires instead of the ffmpeg fallback.
						$rMoviePath = $rMovieSource[2];
						$rMovieServerID = SERVER_ID;
					}
					$rProtocol = null;
				} else {
					if (substr($rStreamSource, 0, 1) == '/') {
						$rMovieServerID = SERVER_ID;
						$rMoviePath = $rStreamSource;
						$rProtocol = null;
					} else {
						$rProtocol = substr($rStreamSource, 0, strpos($rStreamSource, '://'));
						$rMoviePath = str_replace(' ', '%20', $rStreamSource);
						$rFetchOptions = implode(' ', StreamUtils::getArguments($rStream['stream_arguments'], $rProtocol, 'fetch'));
					}
				}

				if ((isset($rMovieServerID) && $rMovieServerID == SERVER_ID || file_exists($rMoviePath)) && $rStream['stream_info']['movie_symlink'] == 1) {
					$rFFMPEG = 'ln -sfn ' . escapeshellarg($rMoviePath) . ' ' . VOD_PATH . intval($rStreamID) . '.' . escapeshellcmd(pathinfo($rMoviePath)['extension']) . ' >/dev/null 2>/dev/null & echo $! > ' . VOD_PATH . intval($rStreamID) . '_.pid';
				} else {
					list($rSubtitlesImport, $rSubtitlesMetadata) = self::buildSubtitleImport($rStream['stream_info']['movie_subtitles'], $rServers);

					$rReadNative = ($rStream['stream_info']['read_native'] == 1 ? '-re' : '');
					if ($rStream['stream_info']['enable_transcode'] == 1) {
						if ($rStream['stream_info']['transcode_profile_id'] == -1) {
							$rStream['stream_info']['transcode_attributes'] = array_merge(StreamUtils::getArguments($rStream['stream_arguments'], $rProtocol, 'transcode'), self::customTranscodeAttributes($rStream['stream_info']['transcode_attributes']));
						} else {
							$rDecoded = json_decode($rStream['stream_info']['profile_options'], true);
							$rStream['stream_info']['transcode_attributes'] = (is_array($rDecoded) ? $rDecoded : []);
						}
					} else {
						$rStream['stream_info']['transcode_attributes'] = [];
					}

					$rLogoOptions = self::buildLogoFilterOptions($rStream['stream_info']['transcode_attributes'], $rLoopback);
					$rGPUOptions = (isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rStream['stream_info']['transcode_attributes']['gpu']['cmd'] : '');
					$rInputCodec = self::resolveGpuInputCodec($rGPUOptions, $rMoviePath);
					$rFFMPEG = ((isset($rStream['stream_info']['transcode_attributes']['gpu']) ? $rFFMPEG_GPU : $rFFMPEG_CPU)) . ' -y -nostdin -hide_banner -loglevel ' . (($rSettings['ffmpeg_warnings'] ? 'warning' : 'error')) . ' -err_detect ignore_err {GPU} {FETCH_OPTIONS} -fflags +genpts -async 1 {READ_NATIVE} -i {STREAM_SOURCE} {LOGO} {SUBTITLES}';
					$rMap = self::resolveOutputMap($rStream['stream_info']['custom_map'], $rStream['stream_info']['remove_subtitles']);
					self::applyDefaultCopyCodecs($rStream['stream_info']['transcode_attributes']);
					$rStream['stream_info']['transcode_attributes']['-scodec'] = self::subtitleCodecForContainer($rStream['stream_info']['target_container']);
					$rOutputs = [];
					$rOutputs[$rStream['stream_info']['target_container']] = '-movflags +faststart -dn ' . $rMap . ' -ignore_unknown ' . $rSubtitlesMetadata . ' ' . VOD_PATH . intval($rStreamID) . '.' . escapeshellcmd($rStream['stream_info']['target_container']);
					foreach ($rOutputs as $rOutputCommand) {
						$rFFMPEG .= '{TRANSCODE} ';
						$rFFMPEG .= $rOutputCommand;
					}
					$rFFMPEG .= ' >/dev/null 2>' . VOD_PATH . intval($rStreamID) . '.errors & echo $! > ' . VOD_PATH . intval($rStreamID) . '_.pid';
					// One pass, as in buildLive(): a value is not read for tokens itself.
					$rFFMPEG = strtr($rFFMPEG, [
						'{GPU}' => strtr((string) $rGPUOptions, ['{INPUT_CODEC}' => $rInputCodec]),
						'{INPUT_CODEC}' => $rInputCodec,
						'{LOGO}' => $rLogoOptions,
						'{FETCH_OPTIONS}' => (empty($rFetchOptions) ? '' : $rFetchOptions),
						'{STREAM_SOURCE}' => escapeshellarg($rMoviePath),
						'{READ_NATIVE}' => (empty($rStream['stream_info']['custom_ffmpeg']) ? $rReadNative : ''),
						'{SUBTITLES}' => $rSubtitlesImport,
						'{TRANSCODE}' => implode(' ', StreamUtils::parseTranscode($rStream['stream_info']['transcode_attributes'])),
					]);
				}

				shell_exec($rFFMPEG);
				file_put_contents(VOD_PATH . $rStreamID . '_.ffmpeg', $rFFMPEG);
				$rPID = intval(file_get_contents(VOD_PATH . $rStreamID . '_.pid'));
				StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['to_analyze' => 1, 'stream_started' => time(), 'stream_status' => 0, 'pid' => $rPID], $db);
				self::updateStream($rStreamID);
				return $rPID;
			}
			return false;
		}
		return false;
	}

	/**
	 * This node's `streams_servers` row for a stream (startLoopback,
	 * createChannelItem): with its runtime state from its own store once its
	 * replica answers (StreamSource::local), else MAIN's row as before.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function ownServerRow(int $rStreamID, object $db): ?array {
		if (StreamSource::local()) {
			return StreamSource::serverRow($rStreamID, null, $db);
		}
		$db->query('SELECT * FROM `streams_servers` WHERE stream_id  = ? AND `server_id` = ?', $rStreamID, SERVER_ID);
		return $db->num_rows() > 0 ? $db->get_row() : null;
	}

	/**
	 * Start a loopback stream.
	 *
	 * @param int $rStreamID Stream id.
	 * @return mixed Start result.
	 */
	public static function startLoopback(int $rStreamID) {
		global $rSettings, $rServers;
		$db = self::db();
		self::clearStreamPidSegments($rStreamID);
		$rStream = [];
		// The stream and this node's row: MAIN's database, or its replica and its own store (StreamSource::local).
		$rPlain = StreamSource::plainRow($rStreamID, $db);
		if ($rPlain !== null) {
			$rStream['stream_info'] = $rPlain;
			$rServer = self::ownServerRow($rStreamID, $db);
			if ($rServer !== null) {
				$rStream['server_info'] = $rServer;
				if ($rStream['server_info']['parent_id'] != 0) {
					// The key first: the relay hands it to the daemon when it
					// registers its ingest, moments after it starts.
					self::writeStreamKeyIv($rStreamID);
					shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php loopback ' . intval($rStreamID) . ' ' . intval($rStream['server_info']['parent_id']) . ' >/dev/null 2>/dev/null & echo $! > ' . STREAMS_PATH . intval($rStreamID) . '_.pid');
					$rPID = self::launchedPid($rStreamID);
					if ($rPID === 0) {
						return false;
					}
					$rCurrentSource = DataPlane::relayUrl($rServers, intval($rStream['server_info']['parent_id']), intval($rStreamID), (string) $rSettings['live_streaming_pass']);
					StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['delay_available_at' => null, 'to_analyze' => 0, 'stream_started' => time(), 'stream_info' => null, 'stream_status' => 2, 'pid' => $rPID, 'progress_info' => json_encode([]), 'current_source' => $rCurrentSource], $db);
					self::updateStream($rStreamID);
					return ['main_pid' => $rPID, 'stream_source' => $rCurrentSource, 'delay_enabled' => false, 'parent_id' => 0, 'delay_start_at' => null, 'playlist' => STREAMS_PATH . $rStreamID . '_.m3u8', 'transcode' => false, 'offset' => 0];
				}
				return 0;
			}
			return false;
		}
		return false;
	}

	/**
	 * Start a live-on-demand (LLOD) stream.
	 *
	 * @param int         $rStreamID        Stream id.
	 * @param array       $rStreamInfo      Stream metadata.
	 * @param array       $rStreamArguments ffmpeg/stream arguments.
	 * @param string|null $rForceSource     Force a specific source URL.
	 * @return mixed Start result.
	 */
	public static function startLLOD(int $rStreamID, array $rStreamInfo, array $rStreamArguments, ?string $rForceSource = null) {
		$rSources = ($rForceSource ? [$rForceSource] : json_decode((string) ($rStreamInfo['stream_source'] ?? ''), true));
		if (!is_array($rSources) || !is_string($rSources[0] ?? null) || trim($rSources[0]) === '') {
			echo "LLOD stream $rStreamID: no source configured\n";
			return false;
		}
		$db = self::db();
		self::clearStreamPidSegments($rStreamID);
		$rArgumentMap = [];
		foreach ($rStreamArguments as $rStreamArgument) {
			$rArgumentMap[$rStreamArgument['argument_key']] = ['value' => $rStreamArgument['value'], 'argument_default_value' => $rStreamArgument['argument_default_value']];
		}
		// The key first: the segmenter hands it to the daemon when it registers
		// its ingest, moments after it starts.
		self::writeStreamKeyIv($rStreamID);
		shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php llod ' . intval($rStreamID) . ' "' . base64_encode(json_encode($rSources)) . '" "' . base64_encode(json_encode($rArgumentMap)) . '" >/dev/null 2>/dev/null & echo $! > ' . STREAMS_PATH . intval($rStreamID) . '_.pid');
		$rPID = self::launchedPid($rStreamID);
		if ($rPID === 0) {
			return false;
		}
		StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['delay_available_at' => null, 'to_analyze' => 0, 'stream_started' => time(), 'stream_info' => null, 'stream_status' => 2, 'pid' => $rPID, 'progress_info' => json_encode([]), 'current_source' => $rSources[0]], $db);
		self::updateStream($rStreamID);
		return ['main_pid' => $rPID, 'stream_source' => $rSources[0], 'delay_enabled' => false, 'parent_id' => 0, 'delay_start_at' => null, 'playlist' => STREAMS_PATH . $rStreamID . '_.m3u8', 'transcode' => false, 'offset' => 0];
	}

	/**
	 * Start a live stream (main entry point for channel start-up).
	 *
	 * Selects a source, builds the ffmpeg command and launches the process.
	 *
	 * @param int         $rStreamID    Stream id.
	 * @param bool        $rFromCache   Use cached stream info.
	 * @param string|null $rForceSource Force a specific source URL.
	 * @param bool        $rLLOD        Treat as live-on-demand.
	 * @param int         $rStartPos    Start position/offset.
	 * @return mixed Start result.
	 */
	public static function startStream(int $rStreamID, bool $rFromCache = false, ?string $rForceSource = null, bool $rLLOD = false, int $rStartPos = 0) {
		global $rSettings, $rServers, $rFFMPEG_CPU, $rFFMPEG_GPU, $rFFPROBE;
		$db = self::db();
		$rSegmentSettings = ['seg_time' => intval($rSettings['seg_time']), 'seg_list_size' => intval($rSettings['seg_list_size']), 'seg_delete_threshold' => intval($rSettings['seg_delete_threshold'])];
		@unlink(STREAMS_PATH . $rStreamID . '_.pid');

		$rStream = [];
		$rStreamRow = StreamSource::streamRow(intval($rStreamID), true, $db);

		if ($rStreamRow !== null) {
			$rStream['stream_info'] = $rStreamRow;
			$rServerRow = StreamSource::serverRow(intval($rStreamID), null, $db);

			if ($rServerRow !== null) {
				$rStream['server_info'] = $rServerRow;
				$rStream['stream_arguments'] = StreamSource::arguments(intval($rStreamID), false, $db);

				list($rProbesize, $rAnalyseDuration, $rTimeout) = self::resolveProbeSettings($rStream['server_info']['on_demand'], $rStream['stream_info']['probesize_ondemand'], $rLLOD, $rSettings);
				$rFFProbee = 'timeout ' . $rTimeout . ' ' . $rFFPROBE . ' {FETCH_OPTIONS} -probesize ' . $rProbesize . ' -analyzeduration ' . $rAnalyseDuration . ' {CONCAT} -i {STREAM_SOURCE} -v quiet -print_format json -show_streams -show_format';
				$rFetchOptions = '';
				$rLoopback = false;
				$rOffset = 0;

				if (!$rStream['server_info']['parent_id']) {
					if ($rStream['stream_info']['type_key'] == 'created_live') {
						$rSources = [CREATED_PATH . $rStreamID . '_.list'];

						if ($rStartPos > 0) {
							$rCCOutput = [];
							$rCCDuration = [];
							$rCCInfo = json_decode($rStream['server_info']['cc_info'], true) ?: [];

							foreach ($rCCInfo as $rItem) {
								$rCCDuration[$rItem['path']] = intval(explode('.', $rItem['seconds'])[0]);
							}
							$rTimer = 0;
							$rValid = true;

							foreach (explode("\n", file_get_contents(CREATED_PATH . $rStreamID . '_.list')) as $rItem) {
								$rItemParts = explode("file '", $rItem);
								if (!isset($rItemParts[1])) {
									continue;
								}
								list($rPath) = explode("'", $rItemParts[1]);

								if ($rPath) {
									if (!empty($rCCDuration[$rPath])) {
										$rDuration = $rCCDuration[$rPath];

										if ($rTimer <= $rStartPos && $rStartPos < $rTimer + $rDuration) {
											$rOffset = $rTimer;
											$rCCOutput[] = $rPath;
										} else {
											if ($rStartPos < $rTimer + $rDuration) {
												$rCCOutput[] = $rPath;
											}
										}

										$rTimer += $rDuration;
									} else {
										$rValid = false;
									}
								}
							}

							if ($rValid) {
								$rSources = [CREATED_PATH . $rStreamID . '_.tlist'];
								$rTList = '';

								foreach ($rCCOutput as $rItem) {
									$rTList .= "file '" . $rItem . "'" . "\n";
								}
								file_put_contents(CREATED_PATH . $rStreamID . '_.tlist', $rTList);
							}
						}
					} else {
						$rSources = json_decode($rStream['stream_info']['stream_source'], true);
					}

					if (count($rSources) > 0) {
						if (!empty($rForceSource)) {
							$rSources = [$rForceSource];
						} else {
							$rSources = self::rotateSourcesPastCurrent($rSources, $rSettings['priority_backup'], $rStream['server_info']['current_source']);
						}
					}
				} else {
					$rLoopback = true;

					if ($rStream['server_info']['on_demand']) {
						$rLLOD = true;
					}

					$rSources = [DataPlane::relayUrl($rServers, intval($rStream['server_info']['parent_id']), intval($rStreamID), (string) $rSettings['live_streaming_pass'])];
				}

				if ($rStream['stream_info']['type_key'] == 'created_live' && file_exists(CREATED_PATH . $rStreamID . '_.info')) {
					StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['cc_info' => file_get_contents(CREATED_PATH . $rStreamID . '_.info')], $db);
				}

				if (!$rFromCache) {
					self::deleteCache($rSources);
				}

				// Loop-scoped state read again after the loop (final DB update,
				// command substitution). Default it so an empty $rSources list can
				// never surface an undefined variable downstream.
				$rSource = '';
				$rRealSource = '';
				$rStreamSource = '';
				$rProtocol = '';
				$rFFProbeOutput = [];
				$rProbeCacheHit = false;
				$rDriver = null;
				$rArgsByKey = array_column($rStream['stream_arguments'], null, 'argument_key');
				foreach ($rSources as $rSource) {
					$rRealSource = $rSource;
					// The driver answers in ffprobe's place; the codecs show once the cron reads the output.
					// A refused or unreachable driver source falls through to ffprobe, which fails on it.
					$rDriver = self::monitorDriverPick($rStreamID, $rStream['stream_info'], $rArgsByKey, (string) $rSource);
					if ($rDriver !== null) {
						$rFFProbeOutput = self::skipFFProbeOutput();
						break;
					}
					$rStreamSource = StreamUtils::parseStreamURL($rSource, (string) ($rArgsByKey['proxy']['value'] ?? ''), (int) ($rArgsByKey['max_height']['value'] ?? 0));
					echo 'Checking source: ' . $rSource . "\n";
					$rURLInfo = parse_url($rStreamSource);
					$rIsXC_VM = ($rLoopback ? true : StreamUtils::detectXC_VM($rStreamSource));

					if ($rIsXC_VM && !$rLoopback && $rSettings['send_xc_vm_header']) {
						$rStream['stream_arguments'] = self::appendHeaderArgument($rStream['stream_arguments'], 'X-XC_VM-Detect:1');
					}

					$rProbeArguments = $rStream['stream_arguments'];

					if ($rIsXC_VM && $rStream['server_info']['on_demand'] == 1 && $rSettings['request_prebuffer'] == 1) {
						$rStream['stream_arguments'] = self::appendHeaderArgument($rStream['stream_arguments'], 'X-XC_VM-Prebuffer:1');
					}

					$rProbeArguments = self::appendHeaderArgument($rProbeArguments, 'X-XC_VM-Prebuffer:1');

					$rProtocol = strtolower(substr($rStreamSource, 0, strpos($rStreamSource, '://')));
					$rProbeOptions = implode(' ', StreamUtils::getArguments($rProbeArguments, $rProtocol, 'fetch'));
					$rFetchOptions = implode(' ', StreamUtils::getArguments($rStream['stream_arguments'], $rProtocol, 'fetch'));

					$rSkipFFProbe = self::hasSkipFFProbe($rStream['stream_arguments']);

					if ($rSkipFFProbe) {
						$rFFProbeOutput = self::skipFFProbeOutput();
						error_log('[XC_VM] Stream ' . $rStreamID . ': FFProbe skipped');
						echo 'Got stream information via skip_ffprobe (assumed h264/aac)' . "\n";

						if (empty($rSource)) {
							$rSource = is_array($rSources) && count($rSources) > 0 ? $rSources[0] : $rStreamSource;
						}
						break;
					}

					// A concurrent cache cleanup is a miss; probe the source and replace the cache.
					$rCachedProbe = $rFromCache ? FileCache::getCache(hash('sha256', $rSource), 300) : false;
					if (is_array($rCachedProbe) && (isset($rCachedProbe['streams']) || isset($rCachedProbe['codecs']))) {
						$rFFProbeOutput = $rCachedProbe;
						$rProbeCacheHit = true;
						echo 'Got stream information via cache' . "\n";
						break;
					}

					if (!$rStream['server_info']['on_demand'] || !$rLLOD) {
						if ($rIsXC_VM && $rSettings['api_probe']) {
							$rProbeURL = $rURLInfo['scheme'] . '://' . $rURLInfo['host'] . (isset($rURLInfo['port']) ? ':' . $rURLInfo['port'] : '') . '/probe/' . base64_encode($rURLInfo['path'] ?? '');
							// A loopback parent is this node: asking itself for codecs it is
							// this very moment working out answers nothing, and /probe/ is
							// unauthenticated. ffprobe below reads the source instead.
							$rFFProbeOutput = NetworkUtils::probeTargetAllowed($rProbeURL) ? json_decode(CurlClient::getURL($rProbeURL), true) : null;

							if ($rFFProbeOutput && isset($rFFProbeOutput['codecs'])) {
								echo 'Got stream information via API' . "\n";

								break;
							}
						}

						// One pass, as in buildLive(): a value is not read for tokens itself.
						$rProbeCmd = strtr($rFFProbee, ['{FETCH_OPTIONS}' => $rProbeOptions, '{CONCAT}' => ($rStream['stream_info']['type_key'] == 'created_live' && !$rStream['server_info']['parent_id'] ? '-safe 0 -f concat' : ''), '{STREAM_SOURCE}' => escapeshellarg($rStreamSource)]);
						$rFFProbeOutput = json_decode(shell_exec($rProbeCmd), true);

						if ($rFFProbeOutput && isset($rFFProbeOutput['streams'])) {
							echo 'Got stream information via ffprobe' . "\n";

							break;
						}
					} else {
						// LLOD skips the probe, so nothing above can pick a source:
						// start on the first one rather than falling through to the last.
						break;
					}
				}
				if (!$rStream['server_info']['on_demand'] || !$rLLOD) {
					if (!isset($rFFProbeOutput['codecs'])) {
						$rFFProbeOutput = FFprobeRunner::parseFFProbe($rFFProbeOutput);
					}

					if (empty($rFFProbeOutput)) {
						StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['progress_info' => '', 'to_analyze' => 0, 'pid' => -1, 'stream_status' => 1], $db);

						return 0;
					}

					if (!$rProbeCacheHit) {
						FileCache::writeAtomic(CACHE_TMP_PATH . hash('sha256', $rSource), igbinary_serialize($rFFProbeOutput));
					}
				}

					// Delay-mode playlist bookkeeping (segment start + sleep window). Must run
					// before buildLive(), which consumes segmentStart / delayActive.
					$rSleepTime = 0;
				$rSegmentStart = 0;
				$rDelayActive = 0 < $rStream['stream_info']['delay_minutes'] && !$rStream['server_info']['parent_id'];
				if ($rDelayActive) {
					$m3u8File = DELAY_PATH . $rStreamID . '_.m3u8';
					$oldM3u8File = DELAY_PATH . intval($rStreamID) . '_.m3u8_old';

					if (file_exists($m3u8File)) {
						$rFile = file($m3u8File, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

						if (!is_array($rFile) || count($rFile) < 2) {
							return null;
						}

						$rSegmentStart = self::resolveDelaySegmentStart($rFile, $rStreamID);

						if (file_exists($oldM3u8File)) {
							file_put_contents($oldM3u8File, file_get_contents($oldM3u8File) . file_get_contents($m3u8File));
							shell_exec("sed -i '/EXTINF\\|.ts/!d' " . escapeshellarg($oldM3u8File));
						} else {
							copy($m3u8File, $oldM3u8File);
						}
					}
					$rSleepTime = self::resolveDelaySleepTime($rStream['stream_info']['delay_minutes'], $rSegmentStart);
				}

					// Assemble the live ffmpeg command (pure). buildLive() does all the
					// transcode-attribute resolution and {TEMPLATE} substitution internally, so
					// it is fed the raw stream row.
					// Register a daemon ingest (ADR 0003, A2). The daemon starts
					// listening on the returned socket, then buildLive tees the HLS
					// output into it. Null when the daemon is unreachable →
					// buildLive emits the on-disk-only HLS. Loopback streams tee too
					// (clients are served only by the daemon); a delayed stream does
					// not — its encoder output is the undelayed one, and DelayCommand
					// feeds the daemon the delayed segments instead.
					// The stream's HLS key/iv are generated up-front so, when
					// encrypt_hls is on, the daemon gets them at registration and
					// encrypts the HLS segments it serves (ADR 0003, Phase B) —
					// matching the panel's #EXT-X-KEY.
					self::writeStreamKeyIv($rStreamID);
					[$rEncKey, $rEncIV] = (!empty($rSettings['encrypt_hls']) && !$rDelayActive) ? IngestFeeder::streamKey(intval($rStreamID)) : [null, null];
					$rIngestSock = !$rDelayActive ? FanoutClient::registerIngest(intval($rStreamID), $rEncKey, $rEncIV) : null;

					$rFFMPEG = $rDriver !== null
						? self::driverLaunch($rStreamID, $rDriver, self::driverContext($rStreamID, (string) $rSource, (string) $rSource, $rArgsByKey, $rSegmentSettings, $rIngestSock, false))
						: self::buildLive([
							'stream' => $rStream, 'settings' => $rSettings, 'servers' => $rServers,
							'streamID' => $rStreamID, 'streamSource' => $rStreamSource,
							'fetchOptions' => $rFetchOptions, 'ffprobe' => $rFFProbeOutput,
							'protocol' => $rProtocol, 'source' => $rSource,
							'segmentSettings' => $rSegmentSettings, 'externalPush' => [],
							'probesize' => $rProbesize, 'analyseDuration' => $rAnalyseDuration,
							'llod' => $rLLOD, 'loopback' => $rLoopback,
							'segmentStart' => $rSegmentStart, 'delayActive' => $rDelayActive,
							'ffmpegCpu' => $rFFMPEG_CPU, 'ffmpegGpu' => $rFFMPEG_GPU,
							'ingestSock' => $rIngestSock,
						]);
				if ($rFFMPEG === '') {
					return 0; // the driver broke the contract; the reason is in the stream's log
				}

				// Native remuxer in place of ffmpeg when the admin explicitly chose it
				// (fanout_source_backend = native) for a copy-only stream whose source the
				// remuxer reads, and not a delayed one (delay needs ffmpeg's DELAY_PATH
				// buffering). With no daemon (fanout off) it writes the on-disk HLS the
				// legacy paths serve; with one reachable it tees to it too. Only `native`
				// here, never `auto`: this unsupervised launcher has no fallback, and it is
				// the daemon (fanout on, supervised) that gives `auto` its connect-time
				// ffmpeg fallback. Running `auto` natively here left a failed native start
				// (a cold on-demand, fMP4 or encrypted source) with no HLS, so the stream
				// never opened; `auto` therefore stays on ffmpeg off-fanout, as in 2.6.6.
				$rBackend = (string) ($rSettings['fanout_source_backend'] ?? 'auto');
				if ($rDriver === null && !$rDelayActive && $rBackend === 'native' && FanoutClient::supportsRemux() && self::remuxRefusal($rStream['stream_info'], $rArgsByKey) === null && self::isNativeSource($rStreamSource)) {
					$rFFMPEG = self::buildNativeLive([
						'streamID' => $rStreamID, 'source' => $rStreamSource,
						'arguments' => $rArgsByKey, 'segmentSettings' => $rSegmentSettings,
						'ingestSock' => $rIngestSock, 'settings' => $rSettings,
						'binary' => FanoutClient::binaryPath(), 'standalone' => true,
					]);
					self::noteProducer($rStreamID, 'the native remuxer runs this stream');
				}

				shell_exec($rFFMPEG);
				file_put_contents(STREAMS_PATH . $rStreamID . '_.ffmpeg', $rFFMPEG);

				// Wait briefly for PID file to be written, with retry
				$rPID = 0;
				$rPIDRetries = 0;
				while ($rPIDRetries < 10) {
					usleep(50000); // 50ms
					$rPID = self::launchedPid($rStreamID);
					if ($rPID > 0) {
						break;
					}
					$rPIDRetries++;
				}

				if ($rStream['stream_info']['tv_archive_server_id'] == SERVER_ID) {
					shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php archive ' . intval($rStreamID) . ' >/dev/null 2>/dev/null & echo $!');
				}

				if ($rStream['stream_info']['vframes_server_id'] == SERVER_ID) {
					self::startThumbnail($rStreamID);
				}

				$rDelayEnabled = $rDelayActive;
				$rDelayStartAt = ($rDelayEnabled ? time() + $rSleepTime : 0);

				if ($rStream['stream_info']['enable_transcode']) {
					$rFFProbeOutput = [];
				}

				list($rCompatible, $rAudioCodec, $rVideoCodec, $rResolution) = self::resolveStreamCodecMeta($rFFProbeOutput, SettingsManager::get('player_allow_hevc'));

				$rFFProbeOutputSafe = is_array($rFFProbeOutput) ? $rFFProbeOutput : [];
				StreamStateWriter::update(intval($rStreamID), intval(SERVER_ID), ['delay_available_at' => $rDelayStartAt, 'to_analyze' => 0, 'stream_started' => time(), 'stream_info' => json_encode($rFFProbeOutputSafe), 'audio_codec' => $rAudioCodec, 'video_codec' => $rVideoCodec, 'resolution' => $rResolution, 'compatible' => $rCompatible, 'stream_status' => 2, 'pid' => $rPID, 'progress_info' => json_encode([]), 'current_source' => $rSource], $db);
				self::updateStream($rStreamID);
				$rPlaylist = (!$rDelayEnabled ? STREAMS_PATH . $rStreamID . '_.m3u8' : DELAY_PATH . $rStreamID . '_.m3u8');

				return ['main_pid' => $rPID, 'stream_source' => $rRealSource, 'delay_enabled' => $rDelayEnabled, 'parent_id' => $rStream['server_info']['parent_id'], 'delay_start_at' => $rDelayStartAt, 'playlist' => $rPlaylist, 'transcode' => $rStream['stream_info']['enable_transcode'], 'offset' => $rOffset, 'start_timeout' => SourceDriverRegistry::startTimeout((string) $rSource)];
			}
			return false;
		}
		return false;
	}
}

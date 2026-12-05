<?php

namespace XcVm\Core\Util;

/**
 * GeoIP Utilities
 *
 * MaxMind GeoIP2/GeoLite2 database lookups for IP geolocation
 * and ISP detection with file-based caching.
 *
 * Dependencies:
 *
 *   - GEOISP_BIN constant    — path to GeoIP2-ISP.mmdb
 *   - GEOLITE2_BIN constant  — path to GeoLite2-City.mmdb
 *   - CONS_TMP_PATH constant — path for file cache
 *   - MaxMind\Db\Reader class (Composer package maxmind-db/reader, pure PHP — no maxminddb extension required)
 *
 * @package XC_VM_Core_Util
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class GeoIP {
	/** Cache directory for GeoIP lookups. */
	protected static ?string $cachePath = null;

	/**
	 * Get ISP information for an IP address
	 *
	 * Results are cached in CONS_TMP_PATH/{md5(ip)}_isp
	 *
	 * @param string $ip IP address
	 * @return array|false ISP data array or false
	 */
	public static function getISP(string $ip) {
		if (empty($ip)) {
			return false;
		}

		$cachePath = self::getCachePath();
		$cacheFile = $cachePath . md5($ip) . '_isp';

		if (file_exists($cacheFile)) {
			return json_decode(file_get_contents($cacheFile), true);
		}

		if (!defined('GEOISP_BIN') || !file_exists(GEOISP_BIN)) {
			return false;
		}

		try {
			$reader = new \MaxMind\Db\Reader(GEOISP_BIN);
			$response = $reader->get($ip);
			$reader->close();

			if ($response) {
				file_put_contents($cacheFile, json_encode($response));
			}

			return $response;
		} catch (\Exception $e) {
			return false;
		}
	}

	/**
	 * Get country/city information for an IP address
	 *
	 * Results are cached in CONS_TMP_PATH/{md5(ip)}_geo2
	 *
	 * @param string $ip IP address
	 * @return array|false GeoIP data array or false
	 */
	public static function getCountry(string $ip) {
		if (empty($ip)) {
			return false;
		}

		$cachePath = self::getCachePath();
		$cacheFile = $cachePath . md5($ip) . '_geo2';

		if (file_exists($cacheFile)) {
			return json_decode(file_get_contents($cacheFile), true);
		}

		if (!defined('GEOLITE2_BIN') || !file_exists(GEOLITE2_BIN)) {
			return false;
		}

		try {
			$reader = new \MaxMind\Db\Reader(GEOLITE2_BIN);
			$response = $reader->get($ip);
			$reader->close();

			if ($response) {
				file_put_contents($cacheFile, json_encode($response));
			}

			return $response;
		} catch (\Exception $e) {
			return false;
		}
	}

	/**
	 * Check if an ISP name is in the blocked list
	 *
	 * @param string $ispName ISP name to check
	 * @param array|false $blockedISPs Array of blocked ISP entries, or false when the read failed.
	 * @return int 0 = not blocked, 1+ = blocked type
	 */
	public static function isISPBlocked(string $ispName, array|false $blockedISPs) {
		if ($blockedISPs === false) {
			return 1; // Keep ISP blocking fail closed when its list cannot be read.
		}
		foreach ($blockedISPs as $entry) {
			if (strtolower($ispName) === strtolower($entry['isp'])) {
				return (int) $entry['blocked'];
			}
		}
		return 0;
	}

	/**
	 * Check if an ASN is in the blocked servers list
	 *
	 * @param string|int $asn ASN to check
	 * @param array $blockedServers Array of blocked ASNs
	 * @return bool
	 */
	public static function isASNBlocked(string|int $asn, array $blockedServers) {
		return in_array($asn, $blockedServers);
	}

	/**
	 * Get the cache directory path
	 *
	 * @return string
	 */
	protected static function getCachePath() {
		self::$cachePath ??= defined('CONS_TMP_PATH') ? CONS_TMP_PATH : (defined('TMP_PATH') ? TMP_PATH : '/tmp/') . 'connections/';
		if (!is_dir(self::$cachePath)) {
			@mkdir(self::$cachePath, 0755, true);
		}

		return self::$cachePath;
	}
}

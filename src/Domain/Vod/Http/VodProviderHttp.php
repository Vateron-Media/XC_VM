<?php

namespace XcVm\Domain\Vod\Http;

/** HTTP shared by metadata and subtitle providers within one import worker. */
final class VodProviderHttp {
	public const MAX_BYTES = 8388608;

	public static ?float $deadline = null;

	/**
	 * Optional HTTP client override for unit tests.
	 * Signature: fn(string $method, string $url, array $headers, ?string $body): array{status: int, body: string, headers: array<string, string>}
	 *
	 * @var callable|null
	 */
	private static $httpTransport = null;

	/** Set a custom HTTP transport (pass null to restore cURL). */
	public static function useHttpTransport(?callable $rTransport): void {
		self::$httpTransport = $rTransport;
	}

	public static function get(string $rUrl, array $rHeaders = []): array {
		return self::request('GET', $rUrl, $rHeaders);
	}

	/**
	 * Perform an HTTP request (or invoke the injected test transport).
	 *
	 * @param list<string> $rHeaders
	 * @return array{status: int, body: string, headers: array<string, string>}
	 */
	public static function request(string $rMethod, string $rUrl, array $rHeaders = [], ?string $rBody = null): array {
		$deadline = self::$deadline ?? microtime(true) + 20;
		$rRemaining = $deadline - microtime(true);
		if ($rRemaining <= 0) {
			return ['status' => 0, 'body' => '', 'headers' => []];
		}
		if (self::$httpTransport !== null) {
			$rResult = call_user_func(self::$httpTransport, $rMethod, $rUrl, $rHeaders, $rBody);
			return [
				'status'  => intval($rResult['status'] ?? 0),
				'body'    => (string) ($rResult['body'] ?? ''),
				'headers' => is_array($rResult['headers'] ?? null) ? $rResult['headers'] : [],
			];
		}

		if (!function_exists('curl_init')) {
			return ['status' => 0, 'body' => '', 'headers' => []];
		}

		$options = [
			CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) ceil(min(8, $rRemaining) * 1000)),
			CURLOPT_ENCODING => '',
			CURLOPT_HTTPHEADER => $rHeaders,
			CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; XC_VM)',
		];
		if ($rMethod === 'POST') {
			$options[CURLOPT_POST] = true;
			$options[CURLOPT_POSTFIELDS] = (string) $rBody;
		}

		// Never forward a provider key or POST body to a redirect target.
		$follow = $rMethod === 'GET' && !preg_grep('/^(?:Api-Key|Authorization):/i', $rHeaders);
		$response = '';
		$write = static function (string $chunk) use (&$response): int {
			if (strlen($response) + strlen($chunk) > self::MAX_BYTES) {
				return 0;
			}
			$response .= $chunk;
			return strlen($chunk);
		};
		try {
			$result = VodHttp::request($rUrl, $options, $write, $deadline, $follow);
		} catch (\InvalidArgumentException $error) {
			return ['status' => 0, 'body' => '', 'headers' => []];
		}
		return ['status' => $result['code'], 'body' => $result['ok'] ? $response : '', 'headers' => []];
	}
}

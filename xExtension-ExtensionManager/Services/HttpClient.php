<?php

declare(strict_types=1);

final class ExtensionManager_HttpClient {
	public const MAX_ARCHIVE_BYTES = 16 * 1024 * 1024;

	public static function isHttpsUrl(string $url): bool {
		$parts = parse_url($url);
		return is_array($parts) && ($parts['scheme'] ?? '') === 'https' &&
			!empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) &&
			filter_var($url, FILTER_VALIDATE_URL) !== false;
	}

	/** @return array<mixed>|null */
	public static function getJson(string $url, int $timeout = 5): ?array {
		$content = self::get($url, 'json', $timeout, 2 * 1024 * 1024);
		$data = $content === null ? null : json_decode($content, true);
		return is_array($data) ? $data : null;
	}

	public static function getArchive(string $url): string {
		return self::get($url, 'binary', 60, self::MAX_ARCHIVE_BYTES)
			?? throw new RuntimeException('Could not download the pinned archive within the network and size limits');
	}

	private static function get(string $url, string $type, int $timeout, int $limit): ?string {
		if (!self::isHttpsUrl($url) || !method_exists(FreshRSS_http_Util::class, 'httpGet')) {
			return null;
		}
		// Keep FreshRSS's destination policy. Use canonical archive URLs so no redirect is needed.
		$response = FreshRSS_http_Util::httpGet($url, null, $type, [
			'timeout' => $timeout,
			'ssl_verify' => true,
		], [
			CURLOPT_MAXREDIRS => 0,
			CURLOPT_MAXFILESIZE => $limit,
			CURLOPT_HTTP_CONTENT_DECODING => false,
			CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
			CURLOPT_NOPROGRESS => false,
			CURLOPT_XFERINFOFUNCTION => static fn ($handle, $total, $received): int =>
				$total > $limit || $received > $limit ? 1 : 0,
		]);
		$body = $response['body'];
		return !$response['fail'] && $response['status'] === 200 &&
			is_string($body) && strlen($body) <= $limit ? $body : null;
	}
}

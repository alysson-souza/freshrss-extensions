<?php

declare(strict_types=1);

final class ExtensionManager_HttpClient {

	/** @return array<mixed>|null */
	public static function getJson(string $url, int $timeout = 5): ?array {
		// FreshRSS unregisters PHP's network stream wrappers during web requests.
		if (method_exists(FreshRSS_http_Util::class, 'httpGet')) {
			$response = FreshRSS_http_Util::httpGet($url, null, 'json', [
				'timeout' => $timeout,
				'ssl_verify' => true,
			]);
			if ($response['fail']) {
				return null;
			}
			$content = $response['body'];
		} else {
			$context = stream_context_create([
				'http' => [
					'header' => [
						'User-Agent: FreshRSS-ExtensionManager/1.0',
						'Accept: application/json',
					],
					'timeout' => $timeout,
				],
				'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
			]);
			$content = @file_get_contents($url, false, $context);
			if ($content === false) {
				return null;
			}
		}

		$data = json_decode($content, true);
		return is_array($data) ? $data : null;
	}
}

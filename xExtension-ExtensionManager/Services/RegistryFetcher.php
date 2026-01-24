<?php

declare(strict_types=1);

class ExtensionManager_RegistryFetcher {

	private const OFFICIAL_REGISTRY = 'https://raw.githubusercontent.com/FreshRSS/Extensions/refs/heads/main/extensions.json';
	private const CACHE_DURATION = 3600;

	/**
	 * Fetch all extensions from official and custom registries.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fetchAll(): array {
		$extensions = [];

		$official = $this->fetchRegistry(self::OFFICIAL_REGISTRY);
		foreach ($official as $ext) {
			if (isset($ext['entrypoint'])) {
				$extensions[$ext['entrypoint']] = $ext;
			}
		}

		$customRegistries = $this->getCustomRegistries();
		foreach ($customRegistries as $registryUrl) {
			try {
				$custom = $this->fetchRegistry($registryUrl);
				foreach ($custom as $ext) {
					if (isset($ext['entrypoint']) && !isset($extensions[$ext['entrypoint']])) {
						$extensions[$ext['entrypoint']] = $ext;
					}
				}
			} catch (Exception $e) {
				Minz_Log::warning('Extension Manager: Failed to fetch registry: ' . $registryUrl . ' - ' . $e->getMessage());
			}
		}

		return $extensions;
	}

	/**
	 * Get a specific extension by entrypoint.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getExtension(string $entrypoint): ?array {
		$all = $this->fetchAll();
		return $all[$entrypoint] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchRegistry(string $url): array {
		$cacheFile = ExtensionManagerExtension::CACHE_PATH . '/registry_' . md5($url) . '.json';

		if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < self::CACHE_DURATION) {
			$cached = file_get_contents($cacheFile);
			if ($cached !== false) {
				$data = json_decode($cached, true);
				if (is_array($data)) {
					return $data;
				}
			}
		}

		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'header' => [
					'User-Agent: FreshRSS-ExtensionManager/1.0',
					'Accept: application/json',
				],
				'timeout' => 10,
			],
			'ssl' => [
				'verify_peer' => true,
				'verify_peer_name' => true,
			],
		]);

		$content = @file_get_contents($url, false, $context);
		if ($content === false) {
			throw new RuntimeException('Failed to fetch registry');
		}

		$json = json_decode($content, true);
		if (!is_array($json)) {
			throw new RuntimeException('Invalid registry format');
		}

		$extensions = [];
		$extensionList = $json['extensions'] ?? $json;
		if (is_array($extensionList)) {
			foreach ($extensionList as $ext) {
				if (is_array($ext) && !empty($ext['entrypoint'])) {
					$extensions[] = $ext;
				}
			}
		}

		$cacheDir = dirname($cacheFile);
		if (!is_dir($cacheDir)) {
			mkdir($cacheDir, 0755, true);
		}
		file_put_contents($cacheFile, json_encode($extensions, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

		return $extensions;
	}

	/**
	 * @return array<int, string>
	 */
	private function getCustomRegistries(): array {
		$ext = Minz_ExtensionManager::findExtension('ExtensionManager');
		if ($ext === null) {
			return [];
		}
		$registries = $ext->getSystemConfigurationValue('custom_registries', []);
		return is_array($registries) ? $registries : [];
	}
}

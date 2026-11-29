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

		foreach ([self::OFFICIAL_REGISTRY, ...$this->getCustomRegistries()] as $registryUrl) {
			foreach ($this->fetchRegistry($registryUrl) as $ext) {
				$entrypoint = $ext['entrypoint'] ?? null;
				if (is_string($entrypoint) && ExtensionManager_ExtensionValidator::isEntrypoint($entrypoint) &&
					!isset($extensions[$entrypoint])) {
					foreach (['name', 'author', 'description', 'version', 'url', 'directory', 'branch'] as $key) {
						if (isset($ext[$key]) && !is_scalar($ext[$key])) {
							unset($ext[$key]);
						} elseif (isset($ext[$key])) {
							$ext[$key] = (string)$ext[$key];
						}
					}
					$extensions[$entrypoint] = $ext;
				}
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

		$cached = @file_get_contents($cacheFile);
		$cachedExtensions = $cached === false ? null : json_decode($cached, true);
		if (is_array($cachedExtensions) && (time() - (int) @filemtime($cacheFile)) < self::CACHE_DURATION) {
			return $cachedExtensions;
		}

		try {
			$extensions = $this->downloadRegistry($url);
		} catch (RuntimeException $e) {
			$source = parse_url($url, PHP_URL_HOST) ?: 'configured registry';
			Minz_Log::warning('Extension Manager: ' . $e->getMessage() . ': ' . $source);
			return is_array($cachedExtensions) ? $cachedExtensions : [];
		}

		$cacheDir = dirname($cacheFile);
		if (!is_dir($cacheDir)) {
			mkdir($cacheDir, 0755, true);
		}
		file_put_contents($cacheFile, json_encode($extensions, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

		return $extensions;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function downloadRegistry(string $url): array {
		$json = ExtensionManager_HttpClient::getJson($url, 10);
		if ($json === null) {
			throw new RuntimeException('Failed to fetch registry');
		}
		$extensionList = $json['extensions'] ?? $json;
		if (!is_array($extensionList)) {
			throw new RuntimeException('Invalid registry format');
		}

		$extensions = [];
		foreach ($extensionList as $ext) {
			if (is_array($ext) && !empty($ext['entrypoint'])) {
				$extensions[] = $ext;
			}
		}

		return $extensions;
	}

	/**
	 * @return array<int, string>
	 */
	private function getCustomRegistries(): array {
		$ext = Minz_ExtensionManager::findExtension('Extension Manager');
		if ($ext === null) {
			return [];
		}
		$registries = $ext->getSystemConfigurationValue('custom_registries', []);
		return is_array($registries) ? array_filter($registries,
			static fn ($url): bool => is_string($url) && ExtensionManager_HttpClient::isHttpsUrl($url)) : [];
	}
}

<?php

declare(strict_types=1);

class ExtensionManager_UpdateChecker {

	private ExtensionManager_InstallationTracker $tracker;
	private ExtensionManager_RegistryFetcher $registryFetcher;
	private ExtensionManager_GitHubInstaller $githubInstaller;

	public function __construct() {
		$this->tracker = ExtensionManager_InstallationTracker::getInstance();
		$this->registryFetcher = new ExtensionManager_RegistryFetcher();
		$this->githubInstaller = new ExtensionManager_GitHubInstaller();
	}

	/**
	 * Check all installed extensions for updates.
	 *
	 * @return array<string, array{has_update: bool, current: string, available: string, source: string}>
	 */
	public function checkAll(): array {
		$installed = $this->tracker->getAll();
		$registry = $this->registryFetcher->fetchAll();
		$updates = [];

		foreach ($installed as $entrypoint => $record) {
			$update = $this->checkExtension($record, $registry[$entrypoint] ?? null);
			if ($update !== null) {
				$updates[$entrypoint] = $update;
			}
		}

		return $updates;
	}

	/**
	 * @param array<string, mixed> $record
	 * @param array<string, mixed>|null $registryEntry
	 * @return array{has_update: bool, current: string, available: string, source: string}|null
	 */
	private function checkExtension(array $record, ?array $registryEntry): ?array {
		$sourceType = $record['source_type'] ?? '';
		if (!in_array($sourceType, ['github', 'gitlab', 'generic'], true)) {
			return null;
		}

		$currentVersion = $record['installed_version'] ?? '0.0.0';

		// Check registry version first
		if ($registryEntry !== null) {
			$registryVersion = $registryEntry['version'] ?? '0.0.0';
			if ($this->isNewerVersion($registryVersion, $currentVersion)) {
				return [
					'has_update' => true,
					'current' => $currentVersion,
					'available' => $registryVersion,
					'source' => 'registry',
				];
			}
		}

		// Check repository for version bump (GitHub only for now)
		if (!empty($record['source_url']) && $sourceType === 'github') {
			$latestVersion = $this->checkGitHubVersion($record);
			if ($latestVersion !== null && $this->isNewerVersion($latestVersion, $currentVersion)) {
				return [
					'has_update' => true,
					'current' => $currentVersion,
					'available' => $latestVersion,
					'source' => $sourceType,
				];
			}

			// Fallback: check commit SHA even if version unchanged
			$currentSha = $record['last_commit_sha'] ?? null;
			if ($currentSha !== null) {
				$latestSha = $this->getLatestCommitSha($record);
				if ($latestSha !== null && $latestSha !== $currentSha) {
					return [
						'has_update' => true,
						'current' => $currentVersion . ' (' . substr($currentSha, 0, 7) . ')',
						'available' => ($latestVersion ?? $currentVersion) . ' (' . substr($latestSha, 0, 7) . ')',
						'source' => $sourceType,
						'new_sha' => $latestSha,
					];
				}
			}
		}

		return null;
	}

	private function isNewerVersion(mixed $new, mixed $current): bool {
		$new = ltrim((string)$new, 'v');
		$current = ltrim((string)$current, 'v');
		return version_compare($new, $current, '>');
	}

	/**
	 * @param array<string, mixed> $record
	 */
	private function checkGitHubVersion(array $record): ?string {
		try {
			$parsed = $this->parseGitHubUrl($record['source_url'] ?? '');
			if ($parsed === null) {
				return null;
			}

			$path = $record['source_path'] ?? '.';
			$ref = $record['source_ref'] ?? 'main';

			$pathPrefix = $path === '.' ? '' : trim($path, '/') . '/';
			$metadataUrl = sprintf(
				'https://raw.githubusercontent.com/%s/%s/%s/%smetadata.json',
				$parsed['owner'],
				$parsed['repo'],
				$ref,
				$pathPrefix
			);

			$context = stream_context_create([
				'http' => [
					'method' => 'GET',
					'header' => [
						'User-Agent: FreshRSS-ExtensionManager/1.0',
						'Accept: application/json',
					],
					'timeout' => 5,
				],
				'ssl' => [
					'verify_peer' => true,
					'verify_peer_name' => true,
				],
			]);

			$content = @file_get_contents($metadataUrl, false, $context);
			if ($content === false) {
				return null;
			}

			$metadata = json_decode($content, true);
			$version = $metadata['version'] ?? null;
			return $version !== null ? (string)$version : null;
		} catch (Exception $e) {
			Minz_Log::warning('Extension Manager: Failed to check GitHub version - ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * @return array{owner: string, repo: string}|null
	 */
	private function parseGitHubUrl(string $url): ?array {
		if (preg_match('/github\.com\/([^\/]+)\/([^\/\.]+)/', $url, $matches)) {
			return ['owner' => $matches[1], 'repo' => $matches[2]];
		}
		return null;
	}

	/**
	 * Get the latest commit SHA for a repository/branch.
	 *
	 * @param array<string, mixed> $record
	 */
	private function getLatestCommitSha(array $record): ?string {
		try {
			$parsed = $this->parseGitHubUrl($record['source_url'] ?? '');
			if ($parsed === null) {
				return null;
			}

			$ref = $record['source_ref'] ?? 'main';
			$apiUrl = sprintf(
				'https://api.github.com/repos/%s/%s/commits/%s',
				$parsed['owner'],
				$parsed['repo'],
				$ref
			);

			$context = stream_context_create([
				'http' => [
					'method' => 'GET',
					'header' => [
						'User-Agent: FreshRSS-ExtensionManager/1.0',
						'Accept: application/vnd.github.v3+json',
					],
					'timeout' => 5,
				],
			]);

			$content = @file_get_contents($apiUrl, false, $context);
			if ($content === false) {
				return null;
			}

			$data = json_decode($content, true);
			return $data['sha'] ?? null;
		} catch (Exception $e) {
			Minz_Log::warning('Extension Manager: Failed to get commit SHA - ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * Update a specific extension.
	 *
	 * @return array{name: string, version: string, entrypoint: string}
	 */
	public function updateExtension(string $entrypoint): array {
		$record = $this->tracker->get($entrypoint);
		if ($record === null) {
			throw new RuntimeException('Extension not found in installation records');
		}

		$sourceType = $record['source_type'] ?? '';
		if (!in_array($sourceType, ['github', 'gitlab', 'generic'], true)) {
			throw new RuntimeException('Only git-sourced extensions can be updated');
		}

		return $this->githubInstaller->install(
			$record['source_url'] ?? '',
			$record['source_path'] ?? '.',
			$record['source_ref'] ?? 'main'
		);
	}

	/**
	 * Update all extensions with available updates.
	 *
	 * @return array<string, array{success: bool, result?: array<string, string>, error?: string}>
	 */
	public function updateAll(): array {
		$updates = $this->checkAll();
		$results = [];

		foreach ($updates as $entrypoint => $update) {
			if ($update['has_update']) {
				try {
					$result = $this->updateExtension($entrypoint);
					$results[$entrypoint] = ['success' => true, 'result' => $result];
				} catch (Exception $e) {
					$results[$entrypoint] = ['success' => false, 'error' => $e->getMessage()];
				}
			}
		}

		return $results;
	}
}

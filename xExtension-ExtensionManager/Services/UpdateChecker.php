<?php

declare(strict_types=1);

final class ExtensionManager_UpdateChecker {

	/**
	 * Look only at packages discovered by FreshRSS. Check metadata on the same pinned
	 * source that would be installed, even if another registry advertises this entrypoint.
	 * @param array<string, array<string,mixed>> $installed
	 * @return array{updates: array<string,array<string,mixed>>, statuses: array<string,string>}
	 */
	public function checkAll(array $installed): array {
		$installer = new ExtensionManager_GitHubInstaller();
		$tracker = ExtensionManager_InstallationTracker::getInstance();
		$statuses = [];
		try {
			$records = $tracker->getAll();
		} catch (RuntimeException $e) {
			Minz_Log::warning($e->getMessage());
			foreach ($installed as $entrypoint => $record) {
				if (in_array($record['source_type'] ?? '', ['github', 'gitlab', 'generic'], true)) {
					$statuses[$entrypoint] = 'failed';
				}
			}
			return ['updates' => [], 'statuses' => $statuses];
		}
		$updates = [];
		foreach ($installed as $entrypoint => $record) {
			if (!in_array($record['source_type'] ?? '', ['github', 'gitlab', 'generic'], true)) {
				continue;
			}
			try {
				if (!isset($records[$entrypoint]) || !is_string($record['source_url'] ?? null)) {
					throw new RuntimeException('The recorded update source is unavailable');
				}
				$source = $installer->prepare(
					$record['source_url'],
					is_string($record['source_path'] ?? null) ? $record['source_path'] : '.',
					is_string($record['source_ref'] ?? null) ? $record['source_ref'] : '',
				);
				$metadata = $installer->metadata($source);
				$version = $metadata['version'] ?? null;
				if (($metadata['entrypoint'] ?? null) !== $entrypoint ||
					(!is_string($version) && !is_int($version) && !is_float($version)) ||
					trim((string)$version) === '') {
					throw new RuntimeException('The repository returned no matching extension version');
				}
				$statuses[$entrypoint] = 'current';
				$current = $record['installed_version'];
				$comparison = version_compare(ltrim((string)$version, 'v'), ltrim($current, 'v'));
				$previousSha = $record['last_commit_sha'] ?? null;
				if ($comparison > 0 || ($comparison === 0 && is_string($previousSha) && $previousSha !== $source['sha'])) {
					$statuses[$entrypoint] = 'update';
					$updates[$entrypoint] = [
						'current' => $current, 'available' => (string)$version, 'source' => $source,
						'entrypoint' => $entrypoint, 'previous' => $records[$entrypoint],
					];
				}
			} catch (Exception $e) {
				$statuses[$entrypoint] = 'failed';
				Minz_Log::warning('Extension Manager: Could not check an extension update: ' . $e->getMessage());
			}
		}
		return ['updates' => $updates, 'statuses' => $statuses];
	}
}

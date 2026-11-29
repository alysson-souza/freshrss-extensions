<?php

declare(strict_types=1);

final class ExtensionManager_UpdateChecker {

	/**
	 * Look only at packages discovered by FreshRSS. Check metadata on the same pinned
	 * source that would be installed, even if another registry advertises this entrypoint.
	 * @param array<string, array<string,mixed>> $installed
	 * @return array<string, array<string,mixed>>
	 */
	public function checkAll(array $installed): array {
		$installer = new ExtensionManager_GitHubInstaller();
		$tracker = ExtensionManager_InstallationTracker::getInstance();
		try {
			$records = $tracker->getAll();
		} catch (RuntimeException $e) {
			Minz_Log::warning($e->getMessage());
			return [];
		}
		$updates = [];
		foreach ($installed as $entrypoint => $record) {
			if (!in_array($record['source_type'] ?? '', ['github', 'gitlab', 'generic'], true) ||
				!is_string($record['source_url'] ?? null)) {
				continue;
			}
			try {
				$source = $installer->prepare(
					$record['source_url'],
					is_string($record['source_path'] ?? null) ? $record['source_path'] : '.',
					is_string($record['source_ref'] ?? null) ? $record['source_ref'] : '',
				);
				$metadata = $installer->metadata($source);
				$version = $metadata['version'] ?? null;
				if (($metadata['entrypoint'] ?? null) !== $entrypoint || !is_scalar($version)) {
					continue;
				}
				$current = $record['installed_version'];
				$comparison = version_compare(ltrim((string)$version, 'v'), ltrim($current, 'v'));
				$previousSha = $record['last_commit_sha'] ?? null;
				if ($comparison > 0 || ($comparison === 0 && is_string($previousSha) && $previousSha !== $source['sha'])) {
					$updates[$entrypoint] = [
						'current' => $current, 'available' => (string)$version, 'source' => $source,
						'entrypoint' => $entrypoint, 'previous' => $records[$entrypoint],
					];
				}
			} catch (Exception $e) {
				Minz_Log::warning('Extension Manager: Could not check an extension update: ' . $e->getMessage());
			}
		}
		return $updates;
	}
}

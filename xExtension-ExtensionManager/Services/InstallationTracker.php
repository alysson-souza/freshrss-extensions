<?php

declare(strict_types=1);

final class ExtensionManager_InstallationTracker {
	private static ?self $instance = null;

	public static function getInstance(): self {
		return self::$instance ??= new self();
	}

	/** @return array<string, array<string, mixed>> */
	public function getAll(): array {
		$file = ExtensionManagerExtension::INSTALLED_FILE;
		if (is_link($file) || (file_exists($file) && !is_file($file))) {
			throw new RuntimeException('Installation records must be a regular file');
		}
		if (!is_file($file)) {
			return [];
		}
		$content = file_get_contents($file);
		$data = $content === false ? null : json_decode($content, true);
		if (!is_array($data['extensions'] ?? null)) {
			throw new RuntimeException('Could not read extension installation records');
		}
		return array_filter($data['extensions'], 'is_array');
	}

	/** @return array<string, array<string, mixed>> */
	public function inventory(): array {
		try {
			$records = $this->getAll();
		} catch (RuntimeException $e) {
			Minz_Log::warning($e->getMessage());
			$records = [];
		}
		$installed = [];
		foreach (Minz_ExtensionManager::listExtensions() as $extension) {
			if (!str_starts_with($extension->getPath(), THIRDPARTY_EXTENSIONS_PATH . '/')) {
				continue;
			}
			$name = $extension->getEntrypoint();
			$installed[$name] = strcasecmp($name, 'ExtensionManager') === 0
				? ['source_type' => 'manual']
				: ($records[$name] ?? ['source_type' => 'manual']);
			if ((string) ($installed[$name]['installed_version'] ?? '') !== $extension->getVersion()) {
				unset($installed[$name]['last_commit_sha']);
			}
			$installed[$name]['installed_version'] = $extension->getVersion();
			foreach (['source_type', 'source_url', 'source_path', 'source_ref', 'installed_at'] as $field) {
				if (!is_string($installed[$name][$field] ?? null)) {
					unset($installed[$name][$field]);
				}
			}
		}
		ksort($installed, SORT_NATURAL | SORT_FLAG_CASE);
		return $installed;
	}

	/** Call while holding the installation lock. @param array<string, mixed> $record */
	public function record(array $record): void {
		$extensions = $this->getAll();
		$extensions[$record['entrypoint']] = $record + ['installed_at' => date('c')];
		$content = json_encode(['version' => '1.0', 'extensions' => $extensions],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$file = ExtensionManagerExtension::INSTALLED_FILE;
		$temp = tempnam(dirname($file), '.installed-');
		if ($temp === false) {
			throw new RuntimeException('Could not stage extension installation records');
		}
		try {
			if (realpath(dirname($temp)) !== realpath(dirname($file))) {
				throw new RuntimeException('Could not stage the tracker beside its destination');
			}
			if (file_put_contents($temp, $content) !== strlen($content) || !rename($temp, $file)) {
				throw new RuntimeException('Could not save extension installation records');
			}
		} finally {
			if (is_file($temp)) {
				unlink($temp);
			}
		}
	}
}

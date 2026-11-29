<?php

declare(strict_types=1);

final class ExtensionManager_ZipInstaller {
	private ExtensionManager_ExtensionValidator $validator;
	private ExtensionManager_InstallationTracker $tracker;

	public function __construct() {
		$this->validator = new ExtensionManager_ExtensionValidator();
		$this->tracker = ExtensionManager_InstallationTracker::getInstance();
	}

	/**
	 * Install approved archive bytes. Only an update with a matching record can replace an extension.
	 * @param array<string, mixed> $source
	 * @param array<string, mixed>|null $previous
	 * @return array{name: string, version: string, entrypoint: string}
	 */
	public function install(
		string $archive,
		string $sha256,
		string $path = '.',
		array $source = ['source_type' => 'zip'],
		?string $expected = null,
		?array $previous = null,
		?string $expectedVersion = null,
	): array {
		$size = filesize($archive);
		if (!extension_loaded('zip') || $size === false || $size > ExtensionManager_HttpClient::MAX_ARCHIVE_BYTES ||
			hash_file('sha256', $archive) !== $sha256) {
			throw new RuntimeException('ZIP support is unavailable or the archive checksum does not match');
		}
		$zip = new ZipArchive();
		if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
			throw new RuntimeException('Failed to open ZIP archive');
		}
		try {
			$this->validator->validateZipArchive($zip);
			$prefix = $this->findPrefix($zip, $path);
			$metadata = $zip->getFromName($prefix . 'metadata.json');
			$data = $metadata === false ? null : json_decode($metadata, true);
			if (!is_array($data)) {
				throw new RuntimeException('Invalid extension metadata');
			}
			$this->validator->validateMetadata($data);
			$entrypoint = $data['entrypoint'];
			if ($expected !== null && $expected !== $entrypoint) {
				throw new RuntimeException('The archive does not contain the selected extension');
			}
			$version = $data['version'] ?? null;
			$version = is_scalar($version) ? (string)$version : '0.0.0';
			if ($expectedVersion !== null && $expectedVersion !== $version) {
				throw new RuntimeException('The archive version does not match the approved package');
			}
			$extension = [
				'name' => $data['name'],
				'version' => $version,
				'entrypoint' => $entrypoint,
			];

			$directory = 'xExtension-' . $entrypoint;
			$root = realpath(THIRDPARTY_EXTENSIONS_PATH);
			if ($root === false || !is_dir($root)) {
				throw new RuntimeException('Extension directory is unavailable');
			}
			$stage = $root . '/.extension-manager-' . bin2hex(random_bytes(12));
			if (!mkdir($stage, 0700)) {
				throw new RuntimeException('Could not create an extension staging directory');
			}

			try {
				$this->extract($zip, $prefix, $stage . '/new');
				$entryClass = preg_quote($entrypoint . 'Extension', '/');
				$entryCode = file_get_contents($stage . '/new/extension.php');
				if ($entryCode === false || !preg_match('/\bclass\s+' . $entryClass . '\s+extends\s+[\x5c]?Minz_Extension\b/i', $entryCode)) {
					throw new RuntimeException('Archive entry point does not match its extension class');
				}
				$this->activate($stage, $root . '/' . $directory, $previous, [
					'entrypoint' => $entrypoint,
					'installed_version' => $extension['version'],
					'archive_sha256' => $sha256,
					'directory' => $directory,
				] + $source);
			} finally {
				// A backup that could not be restored stays on disk for recovery.
				if (!file_exists($stage . '/old')) {
					$this->removeTree($stage);
				}
			}
			return $extension;
		} finally {
			$zip->close();
		}
	}

	private function findPrefix(ZipArchive $zip, string $path): string {
		$inner = $path === '.' ? '' : $path . '/';
		if ($path !== '.') {
			$this->validator->validatePath($path);
		}
		if ($zip->locateName($inner . 'metadata.json') !== false) {
			return $inner;
		}
		$prefixes = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if (is_string($name) && str_contains($name, '/')) {
				$root = explode('/', $name, 2)[0];
				if ($name === $root . '/' . $inner . 'metadata.json') {
					$prefixes[] = $root . '/' . $inner;
				}
			}
		}
		if (count($prefixes) !== 1) {
			throw new RuntimeException('Select the path to one extension in the archive');
		}
		return $prefixes[0];
	}

	private function extract(ZipArchive $zip, string $prefix, string $target): void {
		if (!mkdir($target, 0755)) {
			throw new RuntimeException('Could not create the staged extension');
		}
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false || !str_starts_with($name, $prefix) || $name === $prefix) {
				continue;
			}

			$relative = substr($name, strlen($prefix));
			$this->validator->validatePath(rtrim($relative, '/'));
			$file = $target . '/' . rtrim($relative, '/');
			$isDirectory = str_ends_with($name, '/');
			$parent = $isDirectory ? $file : dirname($file);
			if (!is_dir($parent) && !mkdir($parent, 0755, true)) {
				throw new RuntimeException('Could not create an archive directory');
			}
			if ($isDirectory) {
				continue;
			}

			$content = $zip->getFromIndex($i);
			if ($content === false || file_exists($file)) {
				throw new RuntimeException('Duplicate or unreadable archive file');
			}
			if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['php', 'phtml'], true)) {
				try {
					token_get_all($content, TOKEN_PARSE);
				} catch (ParseError $e) {
					throw new RuntimeException('Archive contains invalid PHP syntax', 0, $e);
				}
			}
			if (file_put_contents($file, $content) !== strlen($content)) {
				throw new RuntimeException('Could not write an archive file');
			}
		}
		if (!is_file($target . '/extension.php')) {
			throw new RuntimeException('Archive is missing extension.php');
		}
	}

	/** @param array<string, mixed>|null $previous @param array<string, mixed> $record */
	private function activate(string $stage, string $target, ?array $previous, array $record): void {
		$lockPath = ExtensionManagerExtension::DATA_PATH . '/install.lock';
		$lock = fopen($lockPath, 'c');
		if ($lock === false) {
			throw new RuntimeException('Could not open the installation lock');
		}
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new RuntimeException('Could not lock extension installs');
			}
			clearstatcache();
			$this->replaceAndRecord($stage, $target, $previous, $record);
		} finally {
			fclose($lock);
		}
	}

	/** @param array<string, mixed>|null $previous @param array<string, mixed> $record */
	private function replaceAndRecord(string $stage, string $target, ?array $previous, array $record): void {
		if (is_link($target) || (file_exists($target) && !is_dir($target))) {
			throw new RuntimeException('Extension target must be a regular directory');
		}
		$backup = $stage . '/old';
		if ($previous !== null) {
			$current = $this->tracker->getAll()[$record['entrypoint']] ?? null;
			if ($current !== $previous || !is_dir($target)) {
				throw new RuntimeException('The installed extension changed after approval');
			}
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file) {
				if ($file->isLink()) {
					throw new RuntimeException('The installed extension contains a symlink');
				}
			}
			if (!rename($target, $backup)) {
				throw new RuntimeException('Could not back up the installed extension');
			}
		} elseif (file_exists($target)) {
			throw new RuntimeException('An extension with that entrypoint is already installed');
		}

		try {
			if (!rename($stage . '/new', $target)) {
				throw new RuntimeException('Could not activate the staged extension');
			}
			try {
				$this->tracker->record($record);
			} catch (Throwable $e) {
				if (!rename($target, $stage . '/new')) {
					throw new RuntimeException('Could not remove the unrecorded replacement. Backup: ' . $backup, 0, $e);
				}
				throw $e;
			}
		} catch (Throwable $e) {
			if (is_dir($backup) && (file_exists($target) || !rename($backup, $target))) {
				throw new RuntimeException('Could not restore the previous extension. Backup: ' . $backup, 0, $e);
			}
			throw $e;
		}
		$this->removeTree($backup);
	}

	private function removeTree(string $path): void {
		if (is_link($path) || is_file($path)) {
			unlink($path);
		} elseif (is_dir($path)) {
			foreach (new FilesystemIterator($path) as $file) {
				$this->removeTree($file->getPathname());
			}
			rmdir($path);
		}
	}
}

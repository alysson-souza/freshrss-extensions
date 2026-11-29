<?php

declare(strict_types=1);

final class ExtensionManager_ZipInstaller {
	private const JOURNAL = ExtensionManagerExtension::DATA_PATH . '/activation.json';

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
			$metadata = $zip->getFromName($prefix . 'metadata.json', ExtensionManager_ExtensionValidator::MAX_METADATA_BYTES + 1);
			if (is_string($metadata) && strlen($metadata) > ExtensionManager_ExtensionValidator::MAX_METADATA_BYTES) {
				throw new RuntimeException('Extension metadata is too large');
			}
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
				// Recovery owns all staged files once an activation journal exists.
				if (!file_exists(self::JOURNAL) && !file_exists($stage . '/old')) {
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

	/** Complete or roll back the outstanding activation before showing the inventory. */
	public function recoverInterruptedInstall(): bool {
		if (!file_exists(self::JOURNAL) && !is_link(self::JOURNAL)) {
			return false;
		}
		$root = realpath(THIRDPARTY_EXTENSIONS_PATH);
		if ($root === false) {
			throw new RuntimeException('Extension directory is unavailable');
		}
		return $this->withInstallLock(fn (): bool => $this->recoverLocked($root));
	}

	private function withInstallLock(callable $operation): mixed {
		$lockPath = ExtensionManagerExtension::DATA_PATH . '/install.lock';
		if (is_link($lockPath)) {
			throw new RuntimeException('Installation lock must be a regular file');
		}
		$lock = fopen($lockPath, 'c');
		if ($lock === false) {
			throw new RuntimeException('Could not open the installation lock');
		}
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new RuntimeException('Could not lock extension installs');
			}
			clearstatcache();
			return $operation();
		} finally {
			fclose($lock);
		}
	}

	/**
	 * @param array<string, mixed>|null $previous
	 * @param array<string, mixed> $record
	 */
	private function activate(string $stage, string $target, ?array $previous, array $record): void {
		$root = dirname($target);
		$this->withInstallLock(function () use ($root, $stage, $target, $previous, $record): void {
			$this->recoverLocked($root);
			$records = $this->tracker->getAll();
			$entrypoint = $record['entrypoint'];
			if (strcasecmp($entrypoint, 'ExtensionManager') === 0) {
				throw new RuntimeException('Deploy the Extension Manager externally so it can recover interrupted updates');
			}
			$this->rejectDuplicateIdentity($root, $target, $entrypoint);
			$oldInode = $this->directoryInode($target);
			$stageInode = $this->directoryInode($stage);
			$newInode = $this->directoryInode($stage . '/new');
			if ($stageInode === null || $newInode === null) {
				throw new RuntimeException('Staged extension is missing');
			}
			if ($previous !== null) {
				$current = $records[$entrypoint] ?? null;
				if ($current !== $previous || $oldInode === null) {
					throw new RuntimeException('The installed extension changed after approval');
				}
				$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
				foreach ($files as $file) {
					if ($file->isLink()) {
						throw new RuntimeException('The installed extension contains a symlink');
					}
				}
			} elseif ($oldInode !== null) {
				throw new RuntimeException('An extension with that entrypoint is already installed');
			}

			$id = basename($stage);
			$this->writeJournal([
				'entrypoint' => $entrypoint, 'stage' => $id, 'stage_inode' => $stageInode,
				'old_inode' => $oldInode, 'new_inode' => $newInode,
			]);
			try {
				if ($oldInode !== null && !rename($target, $stage . '/old')) {
					throw new RuntimeException('Could not back up the installed extension');
				}
				if (!rename($stage . '/new', $target)) {
					throw new RuntimeException('Could not activate the staged extension');
				}
				$record['activation_id'] = $id;
				$this->tracker->record($record);
			} catch (Throwable $e) {
				$this->recoverLocked($root);
				throw $e;
			}
			$this->recoverLocked($root);
		});
	}

	private function rejectDuplicateIdentity(string $root, string $target, string $entrypoint): void {
		foreach (Minz_ExtensionManager::listExtensions() as $extension) {
			if (strcasecmp($extension->getEntrypoint(), $entrypoint) === 0 &&
				($extension->getPath() !== $target && realpath($extension->getPath()) !== $target)) {
				throw new RuntimeException('That extension identity is already installed in another directory');
			}
		}

		// Also inspect on-disk metadata since FreshRSS may have loaded its inventory before another install finished.
		foreach (new FilesystemIterator($root) as $candidate) {
			if (!$candidate->isDir() || $candidate->getPathname() === $target) {
				continue;
			}
			$path = $candidate->getPathname() . '/metadata.json';
			if (!file_exists($path) && !is_link($path)) {
				continue;
			}
			$resolved = realpath($path);
			if ($resolved === false || !str_starts_with($resolved, $root . '/') || !is_file($resolved)) {
				throw new RuntimeException('Could not verify installed extension metadata');
			}
			$limit = ExtensionManager_ExtensionValidator::MAX_METADATA_BYTES;
			$content = @file_get_contents($resolved, false, null, 0, $limit + 1);
			if (!is_string($content) || strlen($content) > $limit) {
				throw new RuntimeException('Could not verify installed extension metadata');
			}
			$metadata = json_decode($content, true);
			$name = $metadata['entrypoint'] ?? null;
			if (is_string($name) && strcasecmp($name, $entrypoint) === 0) {
				throw new RuntimeException('That extension identity is already installed in another directory');
			}
		}
	}

	/** @param array{entrypoint:string,stage:string,stage_inode:int,old_inode:?int,new_inode:int} $journal */
	private function writeJournal(array $journal): void {
		$contents = json_encode($journal, JSON_THROW_ON_ERROR);
		$temp = tempnam(dirname(self::JOURNAL), '.activation-');
		if ($temp === false) {
			throw new RuntimeException('Could not stage the activation journal');
		}
		try {
			if (realpath(dirname($temp)) !== realpath(dirname(self::JOURNAL))) {
				throw new RuntimeException('Could not stage the journal beside its destination');
			}
			if (file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, self::JOURNAL)) {
				throw new RuntimeException('Could not save the activation journal');
			}
		} finally {
			if (is_file($temp)) {
				unlink($temp);
			}
		}
	}

	private function directoryInode(string $path): ?int {
		clearstatcache(true, $path);
		if (is_link($path) || (file_exists($path) && !is_dir($path))) {
			throw new RuntimeException('Extension activation path must be a regular directory');
		}
		if (!is_dir($path)) {
			return null;
		}
		$inode = fileinode($path);
		if ($inode === false) {
			throw new RuntimeException('Could not identify an activation directory');
		}
		return $inode;
	}

	private function recoverLocked(string $root): bool {
		clearstatcache(true, self::JOURNAL);
		if (!file_exists(self::JOURNAL) && !is_link(self::JOURNAL)) {
			return false;
		}
		if (is_link(self::JOURNAL) || !is_file(self::JOURNAL)) {
			throw new RuntimeException('Activation journal must be a regular file');
		}
		$contents = file_get_contents(self::JOURNAL, false, null, 0, 4096);
		$journal = is_string($contents) ? json_decode($contents, true) : null;
		$entrypoint = $journal['entrypoint'] ?? null;
		$id = $journal['stage'] ?? null;
		$stageInode = $journal['stage_inode'] ?? null;
		$old = $journal['old_inode'] ?? null;
		$new = $journal['new_inode'] ?? null;
		if (!is_string($entrypoint) || !ExtensionManager_ExtensionValidator::isEntrypoint($entrypoint) ||
			!is_string($id) || !preg_match('/^\.extension-manager-[a-f0-9]{24}$/D', $id) ||
			!is_int($stageInode) || !array_key_exists('old_inode', $journal) || ($old !== null && !is_int($old)) || !is_int($new)) {
			throw new RuntimeException('Invalid extension activation journal');
		}

		$stage = $root . '/' . $id;
		$target = $root . '/xExtension-' . $entrypoint;
		$actualStage = $this->directoryInode($stage);
		if ($actualStage !== null && $actualStage !== $stageInode) {
			throw new RuntimeException('Extension staging directory was replaced. Recovery stopped.');
		}
		$active = $this->directoryInode($target);
		$backup = $this->directoryInode($stage . '/old');
		$record = $this->tracker->getAll()[$entrypoint] ?? null;
		$committed = ($record['activation_id'] ?? null) === $id;

		if (($backup !== null && $backup !== $old) ||
			($committed && $active !== $new) ||
			($active !== null && $active !== $old && $active !== $new) ||
			(!$committed && $old !== null && $active !== $old && $backup !== $old)) {
			throw new RuntimeException('Activation directories changed. The backup has been kept for recovery.');
		}
		if (!$committed) {
			if ($active === $new && ($this->directoryInode($stage . '/new') !== null || !rename($target, $stage . '/new'))) {
				throw new RuntimeException('Could not move the incomplete replacement back into staging');
			}
			if ($backup !== null && ($this->directoryInode($target) !== null || !rename($stage . '/old', $target))) {
				throw new RuntimeException('Could not restore the previous extension');
			}
		}
		$this->removeTree($stage);
		if (file_exists($stage) || !unlink(self::JOURNAL)) {
			throw new RuntimeException('Could not clean up the extension activation');
		}
		return true;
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

<?php

declare(strict_types=1);

class ExtensionManager_ZipInstaller {

	private ExtensionManager_ExtensionValidator $validator;
	private ExtensionManager_InstallationTracker $tracker;

	public function __construct() {
		$this->validator = new ExtensionManager_ExtensionValidator();
		$this->tracker = ExtensionManager_InstallationTracker::getInstance();
	}

	/**
	 * Install extension from uploaded ZIP file.
	 *
	 * @return array{name: string, version: string, entrypoint: string}
	 * @throws RuntimeException on failure
	 */
	public function install(string $tempPath, string $originalName): array {
		if (!extension_loaded('zip')) {
			throw new RuntimeException('ZIP extension is not available');
		}

		$zip = new ZipArchive();
		if ($zip->open($tempPath) !== true) {
			throw new RuntimeException('Failed to open ZIP archive');
		}

		try {
			// Validate against zip bombs before extracting
			$this->validator->validateZipArchive($zip);

			$extensionPath = $this->findExtensionRoot($zip);
			$metadata = $this->validateExtension($zip, $extensionPath);

			$targetDir = 'xExtension-' . $metadata['entrypoint'];
			$targetPath = THIRDPARTY_EXTENSIONS_PATH . '/' . $targetDir;

			if (is_dir($targetPath)) {
				$this->recursiveDelete($targetPath);
			}

			$this->extractExtension($zip, $extensionPath, $targetPath);

			$this->tracker->record([
				'entrypoint' => $metadata['entrypoint'],
				'source_type' => 'zip',
				'source_url' => null,
				'source_path' => null,
				'source_ref' => null,
				'installed_version' => $metadata['version'] ?? '0.0.0',
				'directory' => $targetDir,
			]);

			return [
				'name' => $metadata['name'],
				'version' => $metadata['version'] ?? '0.0.0',
				'entrypoint' => $metadata['entrypoint'],
			];
		} finally {
			$zip->close();
		}
	}

	private function findExtensionRoot(ZipArchive $zip): string {
		if ($zip->locateName('metadata.json') !== false) {
			return '';
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name !== false && preg_match('/^([^\/]+)\/metadata\.json$/', $name, $matches)) {
				return $matches[1];
			}
		}

		throw new RuntimeException('No valid extension found in ZIP (missing metadata.json)');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validateExtension(ZipArchive $zip, string $path): array {
		$prefix = $path === '' ? '' : rtrim($path, '/') . '/';

		$metadataContent = $zip->getFromName($prefix . 'metadata.json');
		if ($metadataContent === false) {
			throw new RuntimeException('Failed to read metadata.json');
		}

		$metadata = json_decode($metadataContent, true);
		if (!is_array($metadata)) {
			throw new RuntimeException('Invalid metadata.json format');
		}

		$this->validator->validateMetadata($metadata);

		if ($zip->locateName($prefix . 'extension.php') === false) {
			throw new RuntimeException('extension.php not found');
		}

		$extensionContent = $zip->getFromName($prefix . 'extension.php');
		if ($extensionContent !== false) {
			$this->validator->validatePhpCode($extensionContent);
		}

		return $metadata;
	}

	private function extractExtension(ZipArchive $zip, string $sourcePath, string $targetPath): void {
		$prefix = $sourcePath === '' ? '' : rtrim($sourcePath, '/') . '/';
		$prefixLen = strlen($prefix);

		if (!mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
			throw new RuntimeException('Failed to create extension directory');
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false) {
				continue;
			}

			if ($prefix !== '' && !str_starts_with($name, $prefix)) {
				continue;
			}

			$relativePath = substr($name, $prefixLen);
			if ($relativePath === '' || $relativePath === false) {
				continue;
			}

			$this->validator->validatePath($relativePath);

			$targetFile = $targetPath . '/' . $relativePath;

			if (str_ends_with($name, '/')) {
				if (!is_dir($targetFile)) {
					mkdir($targetFile, 0755, true);
				}
			} else {
				$dir = dirname($targetFile);
				if (!is_dir($dir)) {
					mkdir($dir, 0755, true);
				}
				$content = $zip->getFromIndex($i);
				if ($content !== false) {
					file_put_contents($targetFile, $content);
					// Verify file ended up in the right place
					$this->validator->verifyPathWithinTarget($targetFile, $targetPath);
				}
			}
		}
	}

	private function recursiveDelete(string $path): void {
		if (is_dir($path)) {
			$items = scandir($path);
			if ($items !== false) {
				foreach ($items as $item) {
					if ($item !== '.' && $item !== '..') {
						$this->recursiveDelete($path . '/' . $item);
					}
				}
			}
			rmdir($path);
		} elseif (is_file($path)) {
			unlink($path);
		}
	}
}

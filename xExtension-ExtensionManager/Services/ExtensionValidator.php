<?php

declare(strict_types=1);

class ExtensionManager_ExtensionValidator {

	private const MAX_UNCOMPRESSED_SIZE = 50 * 1024 * 1024;
	private const MAX_FILES = 500;
	private const MAX_COMPRESSION_RATIO = 100;

	public function validateZipArchive(ZipArchive $zip): void {
		$numFiles = $zip->numFiles;
		if ($numFiles > self::MAX_FILES) {
			throw new RuntimeException(
				sprintf('ZIP contains too many files (%d). Maximum allowed: %d', $numFiles, self::MAX_FILES)
			);
		}

		$totalUncompressed = 0;
		$compressedSize = filesize($zip->filename) ?: 0;

		for ($i = 0; $i < $numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat === false) {
				continue;
			}

			$totalUncompressed += $stat['size'];

			if ($totalUncompressed > self::MAX_UNCOMPRESSED_SIZE) {
				throw new RuntimeException(
					sprintf('ZIP uncompressed size exceeds limit (%d MB). Maximum allowed: %d MB',
						(int)($totalUncompressed / 1024 / 1024),
						(int)(self::MAX_UNCOMPRESSED_SIZE / 1024 / 1024)
					)
				);
			}
		}

		if ($compressedSize > 0) {
			$ratio = $totalUncompressed / $compressedSize;
			if ($ratio > self::MAX_COMPRESSION_RATIO) {
				throw new RuntimeException(
					sprintf('ZIP compression ratio too high (%.1f:1). Maximum allowed: %d:1. Possible zip bomb.',
						$ratio,
						self::MAX_COMPRESSION_RATIO
					)
				);
			}
		}
	}

	public function validatePhpCode(string $code): void {
		$dangerous = [
			'/\beval\s*\(/i' => 'eval()',
			'/\bexec\s*\(/i' => 'exec()',
			'/\bsystem\s*\(/i' => 'system()',
			'/\bpassthru\s*\(/i' => 'passthru()',
			'/\bshell_exec\s*\(/i' => 'shell_exec()',
			'/\bpopen\s*\(/i' => 'popen()',
			'/\bproc_open\s*\(/i' => 'proc_open()',
			'/\bcreate_function\s*\(/i' => 'create_function()',
		];

		foreach ($dangerous as $pattern => $name) {
			if (preg_match($pattern, $code)) {
				throw new RuntimeException("Security violation: $name is not allowed");
			}
		}

		if (!preg_match('/class\s+\w+Extension\s+extends\s+Minz_Extension/i', $code)) {
			throw new RuntimeException('Extension class must extend Minz_Extension');
		}
	}

	public function validatePath(string $path): void {
		$normalized = str_replace('\\', '/', $path);

		if (str_contains($normalized, '..')) {
			throw new RuntimeException('Path traversal detected');
		}

		if (str_starts_with($normalized, '/')) {
			throw new RuntimeException('Absolute paths not allowed');
		}

		$decoded = urldecode($path);
		if ($decoded !== $path && str_contains($decoded, '..')) {
			throw new RuntimeException('Encoded path traversal detected');
		}

		if (str_contains($path, "\0")) {
			throw new RuntimeException('Null bytes not allowed');
		}
	}

	public function verifyPathWithinTarget(string $filePath, string $targetDir): void {
		$realTarget = realpath($targetDir);
		if ($realTarget === false) {
			return;
		}

		$realFile = realpath(dirname($filePath));
		if ($realFile === false) {
			return;
		}

		if (!str_starts_with($realFile . '/', $realTarget . '/') && $realFile !== $realTarget) {
			if (file_exists($filePath)) {
				@unlink($filePath);
			}
			throw new RuntimeException('File extracted outside target directory');
		}

		if (is_link($filePath)) {
			$linkTarget = readlink($filePath);
			if ($linkTarget !== false) {
				$resolvedLink = realpath(dirname($filePath) . '/' . $linkTarget);
				if ($resolvedLink !== false && !str_starts_with($resolvedLink, $realTarget)) {
					@unlink($filePath);
					throw new RuntimeException('Symlink points outside target directory');
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $metadata
	 */
	public function validateMetadata(array $metadata): void {
		if (empty($metadata['name'])) {
			throw new RuntimeException('metadata.json missing required field: name');
		}

		if (empty($metadata['entrypoint'])) {
			throw new RuntimeException('metadata.json missing required field: entrypoint');
		}

		if (!ctype_alnum(str_replace('_', '', $metadata['entrypoint']))) {
			throw new RuntimeException('Invalid entrypoint format');
		}
	}
}

<?php

declare(strict_types=1);

final class ExtensionManager_ExtensionValidator {
	public const MAX_METADATA_BYTES = 65536;
	private const MAX_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;
	private const MAX_FILES = 500;
	private const MAX_COMPRESSION_RATIO = 100;

	public function validateZipArchive(ZipArchive $zip): void {
		$compressed = filesize($zip->filename);
		if ($compressed === false || $compressed === 0 || $compressed > ExtensionManager_HttpClient::MAX_ARCHIVE_BYTES) {
			throw new RuntimeException('Invalid or oversized ZIP archive');
		}
		if ($zip->numFiles > self::MAX_FILES) {
			throw new RuntimeException('ZIP contains too many files');
		}

		$total = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat === false || !$zip->getExternalAttributesIndex($i, $system, $attributes)) {
				throw new RuntimeException('Could not inspect ZIP entry');
			}
			$this->validatePath(rtrim($stat['name'], '/'));
			$mode = ($attributes >> 16) & 0170000;
			if ($system === ZipArchive::OPSYS_UNIX && !in_array($mode, [0, 0100000, 0040000], true)) {
				throw new RuntimeException('ZIP contains a link or special file');
			}
			$total += $stat['size'];
			if ($total > self::MAX_UNCOMPRESSED_BYTES || $total > $compressed * self::MAX_COMPRESSION_RATIO) {
				throw new RuntimeException('ZIP exceeds extraction limits');
			}
		}
	}

	public function validatePath(string $path): void {
		if ($path === '' || preg_match('/[\\\\:\x00-\x1f\x7f]/', $path) === 1) {
			throw new RuntimeException('Invalid extension path');
		}
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.' || $part === '..' ||
				in_array(strtolower($part), ['.htaccess', '.user.ini', 'web.config'], true)) {
				throw new RuntimeException('Invalid extension path');
			}
		}
	}

	public static function isEntrypoint(string $name): bool {
		return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,79}$/D', $name) === 1;
	}

	/** @param array<mixed> $metadata */
	public function validateMetadata(array $metadata): void {
		if (!is_string($metadata['name'] ?? null) || trim($metadata['name']) === '' ||
			!is_string($metadata['entrypoint'] ?? null) || !self::isEntrypoint($metadata['entrypoint'])) {
			throw new RuntimeException('Extension metadata has an invalid name or entrypoint');
		}
	}
}

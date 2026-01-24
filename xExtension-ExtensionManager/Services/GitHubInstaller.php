<?php

declare(strict_types=1);

class ExtensionManager_GitHubInstaller {

	private ExtensionManager_ExtensionValidator $validator;
	private ExtensionManager_InstallationTracker $tracker;

	public function __construct() {
		$this->validator = new ExtensionManager_ExtensionValidator();
		$this->tracker = ExtensionManager_InstallationTracker::getInstance();
	}

	/**
	 * Install extension from a GitHub repository.
	 *
	 * @param string $repoUrl Full GitHub URL (e.g., https://github.com/user/repo)
	 * @param string $path Path within repo (e.g., 'xExtension-Name' or '.')
	 * @param string $ref Branch or tag name
	 * @return array{name: string, version: string, entrypoint: string}
	 * @throws InvalidArgumentException|RuntimeException on failure
	 */
	public function install(string $repoUrl, string $path = '.', string $ref = ''): array {
		$parsed = $this->parseGitUrl($repoUrl);
		if ($parsed === null) {
			throw new InvalidArgumentException('Invalid Git URL');
		}

		// If no ref specified, try to detect default branch or try common ones
		$branches = $ref !== '' ? [$ref] : $this->getBranchesToTry($parsed);
		$lastError = null;

		foreach ($branches as $branch) {
			$zipUrl = $this->buildArchiveUrl($parsed, $branch);

			try {
				$tempZip = $this->downloadFile($zipUrl);
				try {
					return $this->extractAndInstall($tempZip, $path, $parsed, $branch);
				} finally {
					@unlink($tempZip);
				}
			} catch (RuntimeException $e) {
				$lastError = $e;
				// Try next branch
				continue;
			}
		}

		throw $lastError ?? new RuntimeException('Failed to download extension');
	}

	/**
	 * Get list of branches to try for download.
	 *
	 * @param array{owner: string, repo: string, host: string, type: string} $parsed
	 * @return array<int, string>
	 */
	private function getBranchesToTry(array $parsed): array {
		// Try to get default branch from API (only for GitHub currently)
		if ($parsed['type'] === 'github') {
			$defaultBranch = $this->getDefaultBranch($parsed);
			if ($defaultBranch !== null) {
				return [$defaultBranch];
			}
		}

		// Fallback: try common branch names
		return ['main', 'master'];
	}

	/**
	 * Build archive download URL for different git hosting platforms.
	 *
	 * @param array{owner: string, repo: string, host: string, type: string} $parsed
	 */
	private function buildArchiveUrl(array $parsed, string $branch): string {
		return match ($parsed['type']) {
			'github' => sprintf(
				'https://github.com/%s/%s/archive/refs/heads/%s.zip',
				$parsed['owner'],
				$parsed['repo'],
				$branch
			),
			'gitlab' => sprintf(
				'https://gitlab.com/%s/%s/-/archive/%s/%s-%s.zip',
				$parsed['owner'],
				$parsed['repo'],
				$branch,
				$parsed['repo'],
				$branch
			),
			default => sprintf(
				'https://%s/%s/%s/archive/%s.zip',
				$parsed['host'],
				$parsed['owner'],
				$parsed['repo'],
				$branch
			),
		};
	}

	/**
	 * Get the default branch from GitHub API.
	 *
	 * @param array{owner: string, repo: string, host: string, type: string} $parsed
	 */
	private function getDefaultBranch(array $parsed): ?string {
		$apiUrl = sprintf('https://api.github.com/repos/%s/%s', $parsed['owner'], $parsed['repo']);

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
		return $data['default_branch'] ?? null;
	}

	/**
	 * Install from registry entry (pre-configured metadata).
	 *
	 * @param array<string, mixed> $extension Registry entry
	 * @return array{name: string, version: string, entrypoint: string}
	 */
	public function installFromRegistry(array $extension): array {
		$repoUrl = $extension['url'] ?? '';
		$path = $extension['directory'] ?? '.';
		$ref = $extension['branch'] ?? '';  // Empty = auto-detect

		return $this->install($repoUrl, $path, $ref);
	}

	/**
	 * @return array{owner: string, repo: string, host: string, type: string}|null
	 */
	private function parseGitUrl(string $url): ?array {
		$patterns = [
			'/^https?:\/\/(github\.com)\/([^\/]+)\/([^\/\.]+)(?:\.git)?(?:\/.*)?$/' => 'github',
			'/^git@(github\.com):([^\/]+)\/([^\/\.]+)(?:\.git)?$/' => 'github',
			'/^https?:\/\/(gitlab\.com)\/([^\/]+)\/([^\/\.]+)(?:\.git)?(?:\/.*)?$/' => 'gitlab',
			'/^https?:\/\/([^\/]+)\/([^\/]+)\/([^\/\.]+)(?:\.git)?(?:\/.*)?$/' => 'generic',
		];

		foreach ($patterns as $pattern => $type) {
			if (preg_match($pattern, $url, $matches)) {
				return [
					'host' => $matches[1],
					'owner' => $matches[2],
					'repo' => $matches[3],
					'type' => $type,
				];
			}
		}

		return null;
	}

	private function downloadFile(string $url): string {
		$tempFile = tempnam(sys_get_temp_dir(), 'freshrss_ext_');
		if ($tempFile === false) {
			throw new RuntimeException('Failed to create temporary file');
		}

		// Use cURL if available (handles redirects better)
		if (function_exists('curl_init')) {
			$ch = curl_init();
			$fp = fopen($tempFile, 'w');
			if ($fp === false) {
				@unlink($tempFile);
				throw new RuntimeException('Failed to open temporary file for writing');
			}

			curl_setopt_array($ch, [
				CURLOPT_URL => $url,
				CURLOPT_FILE => $fp,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS => 5,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT => 60,
				CURLOPT_USERAGENT => 'FreshRSS-ExtensionManager/1.0',
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
			]);

			$success = curl_exec($ch);
			$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$error = curl_error($ch);
			curl_close($ch);
			fclose($fp);

			if (!$success || $httpCode !== 200) {
				@unlink($tempFile);
				throw new RuntimeException("Failed to download from: $url (HTTP $httpCode" . ($error ? ", $error" : '') . ')');
			}

			return $tempFile;
		}

		// Fallback to file_get_contents
		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'header' => [
					'User-Agent: FreshRSS-ExtensionManager/1.0',
					'Accept: application/octet-stream',
				],
				'follow_location' => true,
				'max_redirects' => 5,
				'timeout' => 30,
			],
			'ssl' => [
				'verify_peer' => true,
				'verify_peer_name' => true,
			],
		]);

		$content = @file_get_contents($url, false, $context);
		if ($content === false) {
			@unlink($tempFile);
			throw new RuntimeException("Failed to download from: $url");
		}

		if (file_put_contents($tempFile, $content) === false) {
			@unlink($tempFile);
			throw new RuntimeException('Failed to save downloaded file');
		}

		return $tempFile;
	}

	/**
	 * @param array{owner: string, repo: string, host: string, type: string} $source
	 * @return array{name: string, version: string, entrypoint: string}
	 */
	private function extractAndInstall(string $zipPath, string $subPath, array $source, string $ref): array {
		if (!extension_loaded('zip')) {
			throw new RuntimeException('ZIP extension is not available');
		}

		$zip = new ZipArchive();
		if ($zip->open($zipPath) !== true) {
			throw new RuntimeException('Failed to open ZIP archive');
		}

		try {
			// Validate against zip bombs before extracting
			$this->validator->validateZipArchive($zip);

			$rootFolder = $this->findRootFolder($zip);
			$extensionPath = $subPath === '.' ? $rootFolder : $rootFolder . '/' . ltrim($subPath, '/');

			$metadata = $this->validateExtensionInZip($zip, $extensionPath);

			$targetDir = 'xExtension-' . $metadata['entrypoint'];
			$targetPath = THIRDPARTY_EXTENSIONS_PATH . '/' . $targetDir;

			if (is_dir($targetPath)) {
				$this->recursiveDelete($targetPath);
			}

			$this->extractExtension($zip, $extensionPath, $targetPath);

			// Get current commit SHA for update tracking
			$commitSha = $this->getLatestCommitSha($source, $ref);

			$this->tracker->record([
				'entrypoint' => $metadata['entrypoint'],
				'source_type' => $source['type'],
				'source_url' => sprintf('https://%s/%s/%s', $source['host'], $source['owner'], $source['repo']),
				'source_path' => $subPath,
				'source_ref' => $ref,
				'installed_version' => $metadata['version'] ?? '0.0.0',
				'last_commit_sha' => $commitSha,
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

	private function findRootFolder(ZipArchive $zip): string {
		$firstEntry = $zip->getNameIndex(0);
		if ($firstEntry === false) {
			throw new RuntimeException('Empty ZIP archive');
		}
		$parts = explode('/', $firstEntry);
		return $parts[0];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validateExtensionInZip(ZipArchive $zip, string $path): array {
		$metadataPath = rtrim($path, '/') . '/metadata.json';
		$extensionPath = rtrim($path, '/') . '/extension.php';

		if ($zip->locateName($metadataPath) === false) {
			throw new RuntimeException('metadata.json not found in extension');
		}
		if ($zip->locateName($extensionPath) === false) {
			throw new RuntimeException('extension.php not found in extension');
		}

		$metadataContent = $zip->getFromName($metadataPath);
		if ($metadataContent === false) {
			throw new RuntimeException('Failed to read metadata.json');
		}

		$metadata = json_decode($metadataContent, true);
		if (!is_array($metadata)) {
			throw new RuntimeException('Invalid metadata.json format');
		}

		$this->validator->validateMetadata($metadata);

		$extensionContent = $zip->getFromName($extensionPath);
		if ($extensionContent !== false) {
			$this->validator->validatePhpCode($extensionContent);
		}

		return $metadata;
	}

	private function extractExtension(ZipArchive $zip, string $sourcePath, string $targetPath): void {
		$sourcePath = rtrim($sourcePath, '/') . '/';
		$sourceLen = strlen($sourcePath);

		if (!mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
			throw new RuntimeException('Failed to create extension directory');
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false) {
				continue;
			}

			if (!str_starts_with($name, $sourcePath)) {
				continue;
			}

			$relativePath = substr($name, $sourceLen);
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
				$parentDir = dirname($targetFile);
				if (!is_dir($parentDir)) {
					mkdir($parentDir, 0755, true);
				}

				$content = $zip->getFromIndex($i);
				if ($content === false) {
					throw new RuntimeException("Failed to extract: $relativePath");
				}
				file_put_contents($targetFile, $content);
				// Verify file ended up in the right place
				$this->validator->verifyPathWithinTarget($targetFile, $targetPath);
			}
		}
	}

	/**
	 * Get the latest commit SHA for a repository/branch.
	 *
	 * @param array{owner: string, repo: string, host: string, type: string} $source
	 */
	private function getLatestCommitSha(array $source, string $ref): ?string {
		// Only GitHub API is supported for now
		if ($source['type'] !== 'github') {
			return null;
		}

		try {
			$apiUrl = sprintf(
				'https://api.github.com/repos/%s/%s/commits/%s',
				$source['owner'],
				$source['repo'],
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
			return null;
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

<?php

declare(strict_types=1);

final class ExtensionManager_GitHubInstaller {

	/**
	 * Resolve a branch, tag, or default branch to the commit shown for approval.
	 * @return array{url: string, host: string, repo: string, type: string, ref: string, sha: string, path: string}
	 */
	public function prepare(string $url, string $path, string $ref): array {
		$source = $this->parseUrl($url);
		$path = trim($path, '/');
		if ($path !== '.') {
			(new ExtensionManager_ExtensionValidator())->validatePath($path);
		}
		if ($ref === '') {
			$info = ExtensionManager_HttpClient::getJson($this->apiUrl($source));
			$ref = $info['default_branch'] ?? '';
		}
		if (!is_string($ref) || $ref === '' || strlen($ref) > 255 || preg_match('/[\x00-\x20\x7f]/', $ref)) {
			throw new RuntimeException('Specify a branch, tag or full commit SHA');
		}

		$sha = $ref;
		if (!self::isCommit($sha)) {
			$commits = match ($source['type']) {
				'github' => '/commits/',
				'gitlab' => '/repository/commits/',
				default => '/git/commits/',
			};
			$commit = ExtensionManager_HttpClient::getJson($this->apiUrl($source) . $commits . rawurlencode($ref));
			$sha = $commit[$source['type'] === 'gitlab' ? 'id' : 'sha'] ?? '';
		}
		if (!is_string($sha) || !self::isCommit($sha)) {
			throw new RuntimeException('Could not resolve the requested ref to a commit');
		}
		return $source + ['ref' => $ref, 'sha' => strtolower($sha), 'path' => $path];
	}

	/** @param array{url:string, host:string, repo:string, type:string, ref:string, sha:string, path:string} $source */
	public function metadata(array $source): ?array {
		$file = $source['path'] === '.' ? 'metadata.json' : $source['path'] . '/metadata.json';
		$encoded = implode('/', array_map('rawurlencode', explode('/', $file)));
		$url = match ($source['type']) {
			'github' => 'https://raw.githubusercontent.com/' . $source['repo'] . '/' . $source['sha'] . '/' . $encoded,
			'gitlab' => $this->apiUrl($source) . '/repository/files/' . rawurlencode($file) . '/raw?ref=' . $source['sha'],
			default => $source['url'] . '/raw/commit/' . $source['sha'] . '/' . $encoded,
		};
		return ExtensionManager_HttpClient::getJson($url);
	}

	/**
	 * Fetch the commit that was approved, never resolve the mutable ref again.
	 * @param array{url:string, host:string, repo:string, type:string, ref:string, sha:string, path:string} $source
	 * @param array<string,mixed>|null $previous
	 * @return array{name:string, version:string, entrypoint:string}
	 */
	public function install(array $source, string $expected, ?array $previous, string $version): array {
		$archiveUrl = match ($source['type']) {
			'github' => 'https://codeload.github.com/' . $source['repo'] . '/zip/' . $source['sha'],
			'gitlab' => $source['url'] . '/-/archive/' . $source['sha'] . '/' . basename($source['repo']) . '-' . $source['sha'] . '.zip',
			default => $source['url'] . '/archive/' . $source['sha'] . '.zip',
		};
		$content = ExtensionManager_HttpClient::getArchive($archiveUrl);
		$temp = tempnam(sys_get_temp_dir(), 'freshrss_ext_');
		if ($temp === false) {
			throw new RuntimeException('Could not stage the downloaded archive');
		}
		try {
			$digest = hash('sha256', $content);
			if (file_put_contents($temp, $content) !== strlen($content)) {
				throw new RuntimeException('Could not write the downloaded archive');
			}
			unset($content);
			return (new ExtensionManager_ZipInstaller())->install($temp, $digest, $source['path'], [
				'source_type' => $source['type'],
				'source_url' => $source['url'],
				'source_path' => $source['path'],
				'source_ref' => $source['ref'],
				'last_commit_sha' => $source['sha'],
			], $expected, $previous, $version);
		} finally {
			unlink($temp);
		}
	}

	/** @return array{url:string, host:string, repo:string, type:string} */
	private function parseUrl(string $url): array {
		$parts = parse_url($url);
		if (!ExtensionManager_HttpClient::isHttpsUrl($url) ||
			isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
			throw new RuntimeException('Enter an HTTPS repository URL without credentials, query or fragment');
		}
		$host = strtolower($parts['host']);
		$path = preg_replace('/\.git$/', '', trim($parts['path'] ?? '', '/'));
		if (!preg_match('~^[a-zA-Z0-9_][a-zA-Z0-9_.-]*/[a-zA-Z0-9_][a-zA-Z0-9_.-]*$~D', $path)) {
			throw new RuntimeException('Enter the repository URL, with its owner and repository name');
		}
		$type = match ($host) {
			'github.com' => 'github',
			'gitlab.com' => 'gitlab',
			default => 'generic',
		};
		return ['url' => 'https://' . $host . '/' . $path, 'host' => $host, 'repo' => $path, 'type' => $type];
	}

	/** @param array{host:string, repo:string, type:string} $source */
	private function apiUrl(array $source): string {
		return match ($source['type']) {
			'github' => 'https://api.github.com/repos/' . $source['repo'],
			'gitlab' => 'https://gitlab.com/api/v4/projects/' . rawurlencode($source['repo']),
			default => 'https://' . $source['host'] . '/api/v1/repos/' . $source['repo'],
		};
	}

	private static function isCommit(string $sha): bool {
		return preg_match('/^[a-fA-F0-9]{40}$/D', $sha) === 1;
	}
}

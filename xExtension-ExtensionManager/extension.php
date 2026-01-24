<?php

declare(strict_types=1);

final class ExtensionManagerExtension extends Minz_Extension {

	public const DATA_PATH = DATA_PATH . '/extension_manager';
	public const INSTALLED_FILE = self::DATA_PATH . '/installed.json';
	public const CACHE_PATH = CACHE_PATH . '/extension_manager';

	// Source repository for self-updates
	public const SELF_REPO_URL = 'https://github.com/alysson-souza/freshrss-extensions';
	public const SELF_REPO_PATH = 'xExtension-ExtensionManager';

	#[\Override]
	public function init(): void {
		parent::init();

		$this->registerController('extensionManager');
		$this->registerViews();
		$this->registerTranslates();

		$this->registerHook('menu_admin_entry', [$this, 'menuAdminEntry']);

		// Load CSS and JS on Extension Manager pages
		if (Minz_Request::controllerName() === 'extensionManager') {
			Minz_View::appendStyle($this->getFileUrl('style.css', 'css'));
			Minz_View::appendScript($this->getFileUrl('script.js', 'js'));
		}
	}

	public function menuAdminEntry(): string {
		$active = Minz_Request::controllerName() === 'extensionManager' ? ' active' : '';
		return '<li class="item' . $active . '"><a href="'
			. _url('extensionManager', 'index')
			. '">' . _t('ext.extension_manager.menu') . '</a></li>';
	}

	#[\Override]
	public function install(): bool|string {
		if (!is_dir(self::DATA_PATH)) {
			if (!mkdir(self::DATA_PATH, 0755, true)) {
				return 'Failed to create data directory';
			}
		}
		if (!is_dir(self::CACHE_PATH)) {
			if (!mkdir(self::CACHE_PATH, 0755, true)) {
				return 'Failed to create cache directory';
			}
		}

		// Register self for updates
		$this->registerSelf();

		return true;
	}

	/**
	 * Register this extension in the installation tracker so it can update itself.
	 */
	private function registerSelf(): void {
		// Load tracker directly to avoid autoload issues during install
		$trackerFile = self::INSTALLED_FILE;
		$data = ['version' => '1.0', 'extensions' => []];

		if (file_exists($trackerFile)) {
			$content = file_get_contents($trackerFile);
			if ($content !== false) {
				$data = json_decode($content, true) ?? $data;
			}
		}

		// Only register if not already tracked
		if (!isset($data['extensions']['ExtensionManager'])) {
			$metadata = $this->getMetadata();
			$commitSha = $this->fetchLatestCommitSha();

			$data['extensions']['ExtensionManager'] = [
				'entrypoint' => 'ExtensionManager',
				'source_type' => 'github',
				'source_url' => self::SELF_REPO_URL,
				'source_path' => self::SELF_REPO_PATH,
				'source_ref' => 'main',
				'installed_version' => $metadata['version'] ?? '1.0.0',
				'last_commit_sha' => $commitSha,
				'installed_at' => date('c'),
				'directory' => 'xExtension-ExtensionManager',
			];

			file_put_contents($trackerFile, json_encode($data, JSON_PRETTY_PRINT));
		}
	}

	/**
	 * Fetch the latest commit SHA from GitHub.
	 */
	private function fetchLatestCommitSha(): ?string {
		try {
			$apiUrl = 'https://api.github.com/repos/alysson-souza/freshrss-extensions/commits/main';
			$context = stream_context_create([
				'http' => [
					'method' => 'GET',
					'header' => [
						'User-Agent: FreshRSS-ExtensionManager/1.0',
						'Accept: application/vnd.github.v3+json',
					],
					'timeout' => 10,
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

	/**
	 * Get extension metadata from metadata.json.
	 *
	 * @return array<string, mixed>
	 */
	private function getMetadata(): array {
		$metadataFile = $this->getPath() . '/metadata.json';
		if (file_exists($metadataFile)) {
			$content = file_get_contents($metadataFile);
			if ($content !== false) {
				return json_decode($content, true) ?? [];
			}
		}
		return [];
	}

	#[\Override]
	public function uninstall(): bool|string {
		return true;
	}

	#[\Override]
	public function handleConfigureAction(): void {
		if (Minz_Request::isPost()) {
			$config = [
				'check_updates_interval' => Minz_Request::paramInt('check_updates_interval'),
				'auto_update' => Minz_Request::paramBoolean('auto_update'),
				'custom_registries' => Minz_Request::paramTextToArray('custom_registries'),
			];
			$this->setSystemConfiguration($config);
		}
	}
}

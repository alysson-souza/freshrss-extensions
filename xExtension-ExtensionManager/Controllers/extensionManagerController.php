<?php

declare(strict_types=1);

class FreshExtension_extensionManager_Controller extends FreshRSS_ActionController {

	private ExtensionManager_RegistryFetcher $registryFetcher;
	private ExtensionManager_GitHubInstaller $githubInstaller;
	private ExtensionManager_ZipInstaller $zipInstaller;
	private ExtensionManager_UpdateChecker $updateChecker;

	#[\Override]
	public function firstAction(): void {
		if (!FreshRSS_Auth::hasAccess('admin')) {
			Minz_Error::error(403);
			return;
		}

		$extPath = THIRDPARTY_EXTENSIONS_PATH . '/xExtension-ExtensionManager/Services';
		require_once $extPath . '/InstallationTracker.php';
		require_once $extPath . '/ExtensionValidator.php';
		require_once $extPath . '/ZipInstaller.php';
		require_once $extPath . '/GitHubInstaller.php';
		require_once $extPath . '/RegistryFetcher.php';
		require_once $extPath . '/UpdateChecker.php';

		$this->registryFetcher = new ExtensionManager_RegistryFetcher();
		$this->githubInstaller = new ExtensionManager_GitHubInstaller();
		$this->zipInstaller = new ExtensionManager_ZipInstaller();
		$this->updateChecker = new ExtensionManager_UpdateChecker();
	}

	/**
	 * Main browse page - shows registry extensions.
	 */
	public function indexAction(): void {
		FreshRSS_View::prependTitle(_t('ext.extension_manager.title') . ' · ');

		$registry = $this->registryFetcher->fetchAll();
		$this->view->registryExtensions = $registry;
		$installed = ExtensionManager_InstallationTracker::getInstance()->getAll();
		foreach (Minz_ExtensionManager::listExtensions() as $extension) {
			if (str_starts_with($extension->getPath(), THIRDPARTY_EXTENSIONS_PATH . '/')) {
				$installed[$extension->getEntrypoint()] ??= [
					'installed_version' => $extension->getVersion(),
					'source_type' => 'manual',
				];
			}
		}
		$this->view->installedExtensions = $installed;
		$this->view->availableUpdates = $this->updateChecker->checkAll($registry);
	}

	/**
	 * Install from GitHub repository.
	 */
	public function installGithubAction(): void {
		if (!Minz_Request::isPost()) {
			Minz_Request::forward(['c' => 'extensionManager', 'a' => 'index'], true);
			return;
		}

		$repoUrl = Minz_Request::paramString('repo_url');
		$path = Minz_Request::paramString('path') ?: '.';
		$ref = Minz_Request::paramString('ref') ?: 'main';

		if (empty($repoUrl)) {
			Minz_Request::bad(
				_t('ext.extension_manager.error_missing_url'),
				['c' => 'extensionManager', 'a' => 'index']
			);
			return;
		}

		try {
			$result = $this->githubInstaller->install($repoUrl, $path, $ref);
			Minz_Request::good(
				_t('ext.extension_manager.installed', $result['name']),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} catch (Exception $e) {
			Minz_Log::error('Extension Manager: Install failed - ' . $e->getMessage());
			Minz_Request::bad(
				_t('ext.extension_manager.install_failed', $e->getMessage()),
				['c' => 'extensionManager', 'a' => 'index']
			);
		}
	}

	/**
	 * Install from registry (pre-configured).
	 */
	public function installRegistryAction(): void {
		if (!Minz_Request::isPost()) {
			Minz_Request::forward(['c' => 'extensionManager', 'a' => 'index'], true);
			return;
		}

		$entrypoint = Minz_Request::paramString('entrypoint');

		if (empty($entrypoint)) {
			Minz_Request::bad(
				_t('ext.extension_manager.not_found'),
				['c' => 'extensionManager', 'a' => 'index']
			);
			return;
		}

		$extension = $this->registryFetcher->getExtension($entrypoint);
		if ($extension === null) {
			Minz_Request::bad(
				_t('ext.extension_manager.not_found'),
				['c' => 'extensionManager', 'a' => 'index']
			);
			return;
		}

		try {
			$result = $this->githubInstaller->installFromRegistry($extension);
			Minz_Request::good(
				_t('ext.extension_manager.installed', $result['name']),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} catch (Exception $e) {
			Minz_Log::error('Extension Manager: Registry install failed - ' . $e->getMessage());
			Minz_Request::bad(
				_t('ext.extension_manager.install_failed', $e->getMessage()),
				['c' => 'extensionManager', 'a' => 'index']
			);
		}
	}

	/**
	 * Upload and install ZIP file.
	 */
	public function uploadAction(): void {
		if (!Minz_Request::isPost()) {
			Minz_Request::forward(['c' => 'extensionManager', 'a' => 'index'], true);
			return;
		}

		$file = $_FILES['extension_zip'] ?? null;
		if (!is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK) {
			$errorCode = $file['error'] ?? -1;
			$errorMsg = $this->getUploadErrorMessage($errorCode);
			Minz_Request::bad(
				_t('ext.extension_manager.upload_failed') . ': ' . $errorMsg,
				['c' => 'extensionManager', 'a' => 'index']
			);
			return;
		}

		try {
			$result = $this->zipInstaller->install($file['tmp_name'], $file['name']);
			Minz_Request::good(
				_t('ext.extension_manager.installed', $result['name']),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} catch (Exception $e) {
			Minz_Log::error('Extension Manager: ZIP install failed - ' . $e->getMessage());
			Minz_Request::bad(
				_t('ext.extension_manager.install_failed', $e->getMessage()),
				['c' => 'extensionManager', 'a' => 'index']
			);
		}
	}

	/**
	 * Update a single extension.
	 */
	public function updateAction(): void {
		if (!Minz_Request::isPost()) {
			Minz_Request::forward(['c' => 'extensionManager', 'a' => 'index'], true);
			return;
		}

		$entrypoint = Minz_Request::paramString('entrypoint');

		if (empty($entrypoint)) {
			Minz_Request::bad(
				_t('ext.extension_manager.not_found'),
				['c' => 'extensionManager', 'a' => 'index']
			);
			return;
		}

		try {
			$result = $this->updateChecker->updateExtension($entrypoint);
			Minz_Request::good(
				_t('ext.extension_manager.updated', $result['name'], $result['version']),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} catch (Exception $e) {
			Minz_Log::error('Extension Manager: Update failed - ' . $e->getMessage());
			Minz_Request::bad(
				_t('ext.extension_manager.update_failed', $e->getMessage()),
				['c' => 'extensionManager', 'a' => 'index']
			);
		}
	}

	/**
	 * Update all extensions with available updates.
	 */
	public function updateAllAction(): void {
		if (!Minz_Request::isPost()) {
			Minz_Request::forward(['c' => 'extensionManager', 'a' => 'index'], true);
			return;
		}

		$results = $this->updateChecker->updateAll();

		$successCount = count(array_filter($results, fn($r) => $r['success']));
		$failCount = count($results) - $successCount;

		if ($failCount === 0 && $successCount > 0) {
			Minz_Request::good(
				_t('ext.extension_manager.all_updated', $successCount),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} elseif ($successCount > 0) {
			Minz_Request::bad(
				_t('ext.extension_manager.some_failed', $successCount, $failCount),
				['c' => 'extensionManager', 'a' => 'index']
			);
		} else {
			Minz_Request::bad(
				_t('ext.extension_manager.no_updates'),
				['c' => 'extensionManager', 'a' => 'index']
			);
		}
	}

	/**
	 * Check for updates (AJAX endpoint).
	 */
	public function checkUpdatesAction(): void {
		$this->view->_layout(null);
		header('Content-Type: application/json');

		$updates = $this->updateChecker->checkAll();
		echo json_encode(['updates' => $updates], JSON_UNESCAPED_SLASHES);
		exit;
	}

	private function getUploadErrorMessage(int $code): string {
		return match ($code) {
			UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize',
			UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE',
			UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
			UPLOAD_ERR_NO_FILE => 'No file was uploaded',
			UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
			UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
			UPLOAD_ERR_EXTENSION => 'Upload stopped by extension',
			default => 'Unknown error',
		};
	}
}

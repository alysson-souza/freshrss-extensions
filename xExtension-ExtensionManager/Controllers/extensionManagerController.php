<?php

declare(strict_types=1);

class FreshExtension_extensionManager_Controller extends FreshRSS_ActionController {
	private const CHECKED = 'extension_manager_checked';
	private const PENDING = 'extension_manager_pending';
	private const APPROVAL_TIMEOUT = 900;

	private ExtensionManager_InstallationTracker $tracker;
	private ExtensionManager_RegistryFetcher $registryFetcher;
	private ExtensionManager_GitHubInstaller $gitInstaller;

	#[\Override]
	public function firstAction(): void {
		if (!FreshRSS_Auth::hasAccess('admin')) {
			Minz_Error::error(403);
			return;
		}

		$services = dirname(__DIR__) . '/Services';
		require_once $services . '/InstallationTracker.php';
		require_once $services . '/ExtensionValidator.php';
		require_once $services . '/ZipInstaller.php';
		require_once $services . '/GitHubInstaller.php';
		require_once $services . '/RegistryFetcher.php';
		require_once $services . '/UpdateChecker.php';

		$this->tracker = ExtensionManager_InstallationTracker::getInstance();
		$this->registryFetcher = new ExtensionManager_RegistryFetcher();
		$this->gitInstaller = new ExtensionManager_GitHubInstaller();
	}

	public function indexAction(): void {
		FreshRSS_View::prependTitle(_t('ext.extension_manager.title') . ' · ');
		$this->view->recoveryError = '';
		try {
			if ((new ExtensionManager_ZipInstaller())->recoverInterruptedInstall()) {
				// FreshRSS scans installed extensions before the action runs.
				Minz_Request::forward($this->index(), true);
				return;
			}
		} catch (RuntimeException $e) {
			Minz_Log::warning('Extension Manager recovery: ' . $e->getMessage());
			$this->view->recoveryError = _t('ext.extension_manager.recovery_failed');
		}
		$pending = $this->snapshot(self::PENDING);
		$this->view->pending = ($pending['expires'] ?? 0) >= time() ? $pending : [];
		if ($this->view->pending !== []) {
			return;
		}
		$installed = $this->tracker->inventory();
		$checked = $this->checked();
		if (Minz_Request::paramBoolean('check_updates')) {
			$checked = $this->check($installed);
		}
		$this->view->registryExtensions = $this->registryFetcher->fetchAll();
		$this->view->installedExtensions = $installed;
		$this->view->availableUpdates = $checked['updates'] ?? [];
		$this->view->updateStatuses = $checked['statuses'] ?? [];
	}

	public function installGithubAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		try {
			$this->prepareInstall(
				Minz_Request::paramString('repo_url', true),
				Minz_Request::paramString('path', true) ?: '.',
				Minz_Request::paramString('ref', true),
			);
		} catch (Exception $e) {
			$this->failure($e);
		}
	}

	public function installRegistryAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		try {
			$entrypoint = Minz_Request::paramString('entrypoint', true);
			$extension = $this->registryFetcher->getExtension($entrypoint);
			if (!is_string($extension['url'] ?? null)) {
				throw new RuntimeException('No repository is listed for the selected extension');
			}
			$this->prepareInstall(
				$extension['url'],
				is_string($extension['directory'] ?? null) ? $extension['directory'] : '.',
				is_string($extension['branch'] ?? null) ? $extension['branch'] : '',
				$entrypoint,
			);
		} catch (Exception $e) {
			$this->failure($e);
		}
	}

	private function prepareInstall(string $url, string $path, string $ref, ?string $expected = null): void {
		$source = $this->gitInstaller->prepare($url, $path, $ref);
		$metadata = $this->gitInstaller->metadata($source);
		if ($metadata === null) {
			throw new RuntimeException('Could not read metadata from the resolved commit');
		}
		(new ExtensionManager_ExtensionValidator())->validateMetadata($metadata);
		$entrypoint = $metadata['entrypoint'];
		if ($expected !== null && $entrypoint !== $expected) {
			throw new RuntimeException('The resolved package is not the selected registry extension');
		}
		if (isset($this->tracker->inventory()[$entrypoint])) {
			throw new RuntimeException('This extension is already installed. Use its tracked update or deploy manually.');
		}
		$version = $metadata['version'] ?? '0.0.0';
		$this->requestApproval([[
			'entrypoint' => $entrypoint, 'available' => is_scalar($version) ? (string)$version : '0.0.0',
			'source' => $source, 'previous' => null,
		]]);
	}

	public function uploadAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		try {
			$file = $_FILES['extension_zip'] ?? null;
			$archive = $file['tmp_name'] ?? null;
			if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($archive) || !is_uploaded_file($archive)) {
				throw new RuntimeException('Choose a ZIP file to upload');
			}
			$digest = strtolower(Minz_Request::paramString('archive_sha256', true));
			if (!Minz_Request::paramBoolean('trust_source') || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
				throw new RuntimeException('Confirm that you trust the publisher and provide the ZIP checksum');
			}
			$result = (new ExtensionManager_ZipInstaller())->install($archive, $digest);
			$this->success(_t('ext.extension_manager.installed', htmlspecialchars($result['name'])));
		} catch (Exception $e) {
			$this->failure($e);
		}
	}

	public function updateAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		$entrypoint = Minz_Request::paramString('entrypoint', true);
		$update = $this->checked()['updates'][$entrypoint] ?? null;
		if ($update === null) {
			$this->failure(new RuntimeException('Check for updates before selecting an extension'));
			return;
		}
		$this->requestApproval([$update]);
	}

	public function updateAllAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		$updates = $this->checked()['updates'] ?? [];
		if ($updates === []) {
			$this->failure(new RuntimeException('Check for updates first'));
			return;
		}
		$this->requestApproval(array_values($updates));
	}

	public function cancelApprovalAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		$this->consumeApproval(false);
		Minz_Request::forward($this->index(), true);
	}

	public function approveAction(): void {
		if (!$this->requirePost()) {
			return;
		}
		$pending = Minz_Request::paramBoolean('trust_source') ? $this->consumeApproval(true) : [];
		if ($pending === []) {
			$this->failure(new RuntimeException('Approval is missing or expired. Review the package again.'));
			return;
		}

		$failed = 0;
		$lastError = null;
		$installed = $this->tracker->inventory();
		foreach ($pending['packages'] as $package) {
			try {
				if ($package['previous'] !== null &&
					($installed[$package['entrypoint']]['installed_version'] ?? null) !== $package['current']) {
					throw new RuntimeException('The installed version changed after the update was checked');
				}
				$result = $this->gitInstaller->install(
					$package['source'], $package['entrypoint'], $package['previous'], $package['available']
				);
			} catch (Exception $e) {
				$lastError = $e;
				$failed++;
				Minz_Log::warning('Extension Manager: ' . $e->getMessage());
			}
		}
		$count = count($pending['packages']);
		if ($count === 1 && $lastError !== null) {
			$this->failure($lastError);
		} elseif ($failed > 0) {
			Minz_Request::bad(_t('ext.extension_manager.some_failed', $count - $failed, $failed), $this->index());
		} elseif ($count === 1) {
			$this->success(_t('ext.extension_manager.installed', htmlspecialchars($result['name'])));
		} else {
			$this->success(_t('ext.extension_manager.all_updated', $count));
		}
	}

	public function checkUpdatesAction(): void {
		$this->view->_layout(null);
		header('Content-Type: application/json');
		$checked = $this->check($this->tracker->inventory());
		$updates = array_map(static fn (array $update): array => [
			'has_update' => true,
			'current' => $update['current'],
			'available' => $update['available'],
			'source' => $update['source']['type'],
		], $checked['updates']);
		echo json_encode(['updates' => $updates, 'statuses' => $checked['statuses']], JSON_UNESCAPED_SLASHES);
		exit;
	}

	/** @param array<string, array<string,mixed>> $installed */
	private function check(array $installed): array {
		$checked = (new ExtensionManager_UpdateChecker())->checkAll($installed) + [
			'expires' => time() + self::APPROVAL_TIMEOUT,
		];
		Minz_Session::_param(self::CHECKED, ['snapshot' => $checked]);
		return $checked;
	}

	private function checked(): array {
		$checked = $this->snapshot(self::CHECKED);
		return ($checked['expires'] ?? 0) >= time() ? $checked : [];
	}

	/** @param list<array<string,mixed>> $packages */
	private function requestApproval(array $packages): void {
		Minz_Session::_param(self::PENDING, ['snapshot' => [
			'packages' => $packages,
			'expires' => time() + self::APPROVAL_TIMEOUT,
			'token' => bin2hex(random_bytes(32)),
		]]);
		Minz_Request::forward($this->index(), true);
	}

	private function consumeApproval(bool $install): array {
		$token = Minz_Request::paramString('approval', true);
		if (!Minz_Session::lock()) {
			return [];
		}
		try {
			$pending = $this->snapshot(self::PENDING);
			if (!isset($pending['token']) || !hash_equals($pending['token'], $token) ||
				($install && ($pending['expires'] ?? 0) < time())) {
				return [];
			}
			Minz_Session::_param(self::PENDING);
			if ($install) {
				Minz_Session::_param(self::CHECKED);
			}
			return $pending;
		} finally {
			Minz_Session::unlock();
		}
	}

	private function snapshot(string $key): array {
		return Minz_Session::paramArray($key)['snapshot'] ?? [];
	}

	private function requirePost(): bool {
		if (Minz_Request::isPost()) {
			return true;
		}
		Minz_Request::forward($this->index(), true);
		return false;
	}

	private function index(): array {
		return ['c' => 'extensionManager', 'a' => 'index'];
	}

	private function success(string $message): void {
		Minz_Request::good($message, $this->index());
	}

	private function failure(Exception $e): void {
		Minz_Log::warning('Extension Manager: ' . $e->getMessage());
		Minz_Request::bad(_t('ext.extension_manager.install_failed', htmlspecialchars($e->getMessage())), $this->index());
	}
}

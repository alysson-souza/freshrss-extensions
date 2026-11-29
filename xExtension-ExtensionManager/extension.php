<?php

declare(strict_types=1);

require_once __DIR__ . '/Services/HttpClient.php';

final class ExtensionManagerExtension extends Minz_Extension {

	public const DATA_PATH = DATA_PATH . '/extension_manager';
	public const INSTALLED_FILE = self::DATA_PATH . '/installed.json';
	public const CACHE_PATH = CACHE_PATH . '/extension_manager';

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
		if (version_compare(FRESHRSS_VERSION, '1.31.0', '<')) {
			return 'Extension Manager requires FreshRSS 1.31.0 or later';
		}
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

		return true;
	}

	#[\Override]
	public function uninstall(): bool|string {
		return true;
	}

	#[\Override]
	public function handleConfigureAction(): void {
		if (Minz_Request::isPost()) {
			$registries = array_filter(array_map('trim', Minz_Request::paramTextToArray('custom_registries', true)),
				static fn (string $url): bool => $url !== '');
			foreach ($registries as $url) {
				if (!ExtensionManager_HttpClient::isHttpsUrl($url)) {
					Minz_Request::bad(_t('ext.extension_manager.invalid_registry_url'),
						['c' => 'extension', 'a' => 'configure', 'e' => $this->getName()]);
					return;
				}
			}
			$this->setSystemConfiguration(['custom_registries' => array_values(array_unique($registries))]);
		}
	}
}

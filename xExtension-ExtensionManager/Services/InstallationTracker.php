<?php

declare(strict_types=1);

class ExtensionManager_InstallationTracker {

	private static ?self $instance = null;

	/** @var array{version: string, extensions: array<string, array<string, mixed>>} */
	private array $data;

	private function __construct() {
		$this->load();
	}

	public static function getInstance(): self {
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function load(): void {
		$file = ExtensionManagerExtension::INSTALLED_FILE;
		if (file_exists($file)) {
			$content = file_get_contents($file);
			if ($content !== false) {
				$decoded = json_decode($content, true);
				if (is_array($decoded)) {
					$this->data = $decoded;
					return;
				}
			}
		}
		$this->data = ['version' => '1.0', 'extensions' => []];
	}

	private function save(): void {
		$file = ExtensionManagerExtension::INSTALLED_FILE;
		$dir = dirname($file);
		if (!is_dir($dir)) {
			mkdir($dir, 0755, true);
		}
		file_put_contents($file, json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	}

	/**
	 * @param array<string, mixed> $record
	 */
	public function record(array $record): void {
		$entrypoint = $record['entrypoint'];
		$this->data['extensions'][$entrypoint] = array_merge($record, [
			'installed_at' => date('c'),
			'last_checked' => date('c'),
		]);
		$this->save();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get(string $entrypoint): ?array {
		return $this->data['extensions'][$entrypoint] ?? null;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function getAll(): array {
		return $this->data['extensions'] ?? [];
	}

	public function remove(string $entrypoint): void {
		unset($this->data['extensions'][$entrypoint]);
		$this->save();
	}

	public function updateLastChecked(string $entrypoint): void {
		if (isset($this->data['extensions'][$entrypoint])) {
			$this->data['extensions'][$entrypoint]['last_checked'] = date('c');
			$this->save();
		}
	}
}

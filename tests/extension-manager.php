<?php

declare(strict_types=1);

// Run with php tests/extension-manager.php. All HTTP responses and installs use fixtures.
$root = sys_get_temp_dir() . '/extension-manager-test-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
define('TEST_ROOT', $root);
define('THIRDPARTY_EXTENSIONS_PATH', $root . '/extensions');
mkdir(THIRDPARTY_EXTENSIONS_PATH);
mkdir($root . '/data');
mkdir($root . '/cache');

final class ExtensionManagerExtension {
	public const DATA_PATH = TEST_ROOT . '/data';
	public const INSTALLED_FILE = self::DATA_PATH . '/installed.json';
	public const CACHE_PATH = TEST_ROOT . '/cache';
}

final class FreshRSS_http_Util {
	public static array $responses = [];
	public static array $requests = [];

	public static function httpGet(string $url, ?string $cache, string $type, array $attributes, array $options): array {
		self::$requests[] = [$url, $type];
		check($cache === null && $attributes['ssl_verify'] && $options[CURLOPT_MAXREDIRS] === 0, 'guarded transport');
		$limit = $options[CURLOPT_MAXFILESIZE];
		$progress = $options[CURLOPT_XFERINFOFUNCTION];
		check($progress(null, 0, $limit) === 0 && $progress(null, 0, $limit + 1) === 1, 'transfer byte cap');
		$body = self::$responses[$url] ?? null;
		return ['status' => $body === null ? 503 : 200, 'body' => $body ?? '', 'fail' => $body === null];
	}
}

final class TestExtension {
	public function __construct(private string $name, private string $version, private string $path) {}
	public function getEntrypoint(): string { return $this->name; }
	public function getVersion(): string { return $this->version; }
	public function getPath(): string { return $this->path; }
}

final class Minz_ExtensionManager {
	public static array $installed = [];

	public static function findExtension(string $name): ?self {
		return $name === 'Extension Manager' ? new self() : null;
	}
	public static function listExtensions(): array { return self::$installed; }
	public function getSystemConfigurationValue(string $key, array $default): array {
		return ['https://registry.example.invalid/list?format=json&sort=name'];
	}
}

final class Minz_Log {
	public static function warning(string $message): void {}
}

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function rejects(callable $run, string $message): void {
	try {
		$run();
	} catch (RuntimeException $e) {
		return;
	}
	throw new RuntimeException($message);
}

function archive(string $entrypoint, string $version, ?string $script = null): array {
	$file = tempnam(TEST_ROOT, 'zip-');
	$zip = new ZipArchive();
	check($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'open fixture ZIP');
	$zip->addFromString('package/metadata.json', json_encode([
		'name' => $entrypoint, 'entrypoint' => $entrypoint, 'version' => $version,
	], JSON_THROW_ON_ERROR));
	$zip->addFromString('package/extension.php', $script ?? ('<?php class ' . $entrypoint . 'Extension extends Minz_Extension {}'));
	check($zip->close(), 'save fixture ZIP');
	return [$file, hash_file('sha256', $file)];
}

function removeFixture(string $path): void {
	if (is_dir($path) && !is_link($path)) {
		foreach (new FilesystemIterator($path) as $file) {
			removeFixture($file->getPathname());
		}
		rmdir($path);
	} else {
		unlink($path);
	}
}

$services = dirname(__DIR__) . '/xExtension-ExtensionManager/Services';
foreach (['HttpClient', 'ExtensionValidator', 'InstallationTracker', 'ZipInstaller', 'GitHubInstaller', 'UpdateChecker', 'RegistryFetcher'] as $class) {
	require $services . '/' . $class . '.php';
}

try {
	$repo = 'https://github.com/example/extension';
	$api = 'https://api.github.com/repos/example/extension';
	$currentSha = str_repeat('a', 40);
	$nextSha = str_repeat('b', 40);
	$followingSha = str_repeat('c', 40);
	$target = THIRDPARTY_EXTENSIONS_PATH . '/xExtension-Sample';
	$origin = ['source_type' => 'github', 'source_url' => $repo,
		'source_path' => '.', 'source_ref' => 'release', 'last_commit_sha' => $currentSha];

	$zip = new ExtensionManager_ZipInstaller();
	[$baseline, $digest] = archive('Sample', '1.0.0');
	rejects(fn () => $zip->install($baseline, str_repeat('0', 64)), 'incorrect checksum accepted');
	$zip->install($baseline, $digest, '.', $origin, 'Sample');
	$tracker = ExtensionManager_InstallationTracker::getInstance();
	$previous = $tracker->getAll()['Sample'];
	rejects(fn () => $zip->install($baseline, $digest), 'an untracked install overwrote a working extension');
	$alias = THIRDPARTY_EXTENSIONS_PATH . '/installed-under-another-name';
	check(rename($target, $alias), 'rename fixture extension');
	rejects(fn () => $zip->install($baseline, $digest), 'duplicate identity in a noncanonical directory was accepted');
	check(rename($alias, $target), 'restore fixture extension folder');
	$unverifiable = THIRDPARTY_EXTENSIONS_PATH . '/oversized-manifest';
	mkdir($unverifiable);
	file_put_contents($unverifiable . '/metadata.json', json_encode([
		'name' => 'Oversized', 'entrypoint' => 'Oversized', 'description' => str_repeat('x', 65536),
	], JSON_THROW_ON_ERROR));
	[$oversized, $oversizedDigest] = archive('Oversized', '1.0.0');
	rejects(fn () => $zip->install($oversized, $oversizedDigest), 'unverifiable installed identity was ignored');
	removeFixture($unverifiable);

	$trackingFile = ExtensionManagerExtension::INSTALLED_FILE;
	$trackingContents = file_get_contents($trackingFile);
	file_put_contents($trackingFile, '{invalid');
	[$other, $otherDigest] = archive('Unrelated', '1.0.0');
	rejects(fn () => $zip->install($other, $otherDigest), 'unreadable tracker allowed activation');
	check(!file_exists(THIRDPARTY_EXTENSIONS_PATH . '/xExtension-Unrelated'), 'failed activation exposed a fresh extension');
	check(!file_exists(ExtensionManagerExtension::DATA_PATH . '/activation.json'), 'tracker failure wrote an activation journal');
	file_put_contents($trackingFile, $trackingContents);
	[$invalid, $badDigest] = archive('Sample', '2.0.0', '<?php function incomplete(');
	rejects(fn () => $zip->install($invalid, $badDigest, '.', $origin, 'Sample', $previous), 'invalid PHP accepted');
	check(str_contains(file_get_contents($target . '/metadata.json'), '1.0.0'), 'failed update changed live files');
	check($tracker->getAll()['Sample'] === $previous, 'failed update changed tracking');

	[$next, $nextDigest] = archive('Sample', '2.0.0');
	rejects(fn () => $zip->install($next, $nextDigest, '.', $origin, 'Other', $previous), 'wrong extension accepted');
	rejects(fn () => $zip->install($next, $nextDigest, '.', $origin, 'Sample', $previous, '3.0.0'), 'wrong version accepted');
	Minz_ExtensionManager::$installed = [
		new TestExtension('Sample', '1.5.0', $target),
		new TestExtension('Manual', '3.0.0', THIRDPARTY_EXTENSIONS_PATH . '/xExtension-Manual'),
		new TestExtension('Bundled', '1.0.0', TEST_ROOT . '/builtin/Bundled'),
	];
	$inventory = $tracker->inventory();
	check(array_keys($inventory) === ['Manual', 'Sample'], 'third-party inventory omitted entries or included core');
	check($inventory['Sample']['installed_version'] === '1.5.0', 'inventory used stale tracker version');

	FreshRSS_http_Util::$responses = [
		$api => '{"default_branch":"release"}',
		$api . '/commits/release' => json_encode(['sha' => $nextSha], JSON_THROW_ON_ERROR),
		$api . '/commits/v2.0.0' => json_encode(['sha' => $nextSha], JSON_THROW_ON_ERROR),
		'https://raw.githubusercontent.com/example/extension/' . $nextSha . '/metadata.json' =>
			'{"entrypoint":"Sample","name":"Sample","version":"2.0.0"}',
		'https://codeload.github.com/example/extension/zip/' . $nextSha => file_get_contents($next),
		'https://registry.example.invalid/list?format=json&sort=name' =>
			'{"extensions":[{"entrypoint":"Custom","version":1.5}]}',
	];
	$registry = (new ExtensionManager_RegistryFetcher())->fetchAll();
	check($registry['Custom']['version'] === '1.5', 'custom registry settings were not honored');

	$git = new ExtensionManager_GitHubInstaller();
	check($git->prepare($repo, '.', '')['ref'] === 'release', 'repository default branch was ignored');
	check($git->prepare($repo, '.', 'v2.0.0')['sha'] === $nextSha, 'release tag did not resolve');
	$checker = new ExtensionManager_UpdateChecker();
	$checked = $checker->checkAll($inventory);
	$update = $checked['updates']['Sample'];
	$metadataUrl = 'https://raw.githubusercontent.com/example/extension/' . $nextSha . '/metadata.json';
	$metadata = FreshRSS_http_Util::$responses[$metadataUrl];
	unset(FreshRSS_http_Util::$responses[$metadataUrl]);
	check($checker->checkAll($inventory)['statuses']['Sample'] === 'failed', 'unavailable metadata was treated as no update');
	FreshRSS_http_Util::$responses[$metadataUrl] = $metadata;
	check($update['available'] === '2.0.0' && $update['source']['sha'] === $nextSha, 'wrong candidate selected');
	FreshRSS_http_Util::$responses[$api . '/commits/release'] = json_encode(['sha' => $followingSha], JSON_THROW_ON_ERROR);

	$result = $git->install($update['source'], 'Sample', $update['previous'], $update['available']);
	check($result['version'] === '2.0.0', 'changed branch tip replaced the approved archive');
	check($tracker->getAll()['Sample']['last_commit_sha'] === $nextSha, 'wrong commit saved');
	rejects(fn () => $git->install($update['source'], 'Sample', $update['previous'], $update['available']), 'stale approval accepted');
	// Model process interruption by stopping after different completed filesystem operations.
	$journalPath = ExtensionManagerExtension::DATA_PATH . '/activation.json';
	foreach (['backup-moved', 'replacement-moved', 'tracker-committed'] as $state) {
		$id = '.extension-manager-' . bin2hex(random_bytes(12));
		$stage = THIRDPARTY_EXTENSIONS_PATH . '/' . $id;
		mkdir($stage . '/new', 0700, true);
		file_put_contents($stage . '/new/metadata.json', '{"name":"Sample","entrypoint":"Sample","version":"3.0.0"}');
		file_put_contents($stage . '/new/extension.php', '<?php class SampleExtension extends Minz_Extension {}');
		$oldInode = fileinode($target);
		$newInode = fileinode($stage . '/new');
		file_put_contents($journalPath, json_encode([
			'entrypoint' => 'Sample', 'stage' => $id, 'stage_inode' => fileinode($stage),
			'old_inode' => $oldInode, 'new_inode' => $newInode,
		], JSON_THROW_ON_ERROR));
		check(rename($target, $stage . '/old'), 'move old extension into backup');
		if ($state !== 'backup-moved') {
			check(rename($stage . '/new', $target), 'expose candidate for recovery fixture');
		}
		if ($state === 'tracker-committed') {
			$tracker->record(array_replace($tracker->getAll()['Sample'], [
				'activation_id' => $id, 'installed_version' => '3.0.0',
			]));
		}
		check($zip->recoverInterruptedInstall(), 'interrupted install was not detected');
		clearstatcache();
		check(fileinode($target) === ($state === 'tracker-committed' ? $newInode : $oldInode), 'recovery chose the wrong directory');
		check(!file_exists($stage) && !file_exists($journalPath), 'recovery left the transaction behind');
		check(!$zip->recoverInterruptedInstall(), 'recovery was not idempotent');
	}
	Minz_ExtensionManager::$installed = [];
	check($tracker->inventory() === [], 'removed extension remained in inventory');

	echo "Extension Manager checks passed\n";
} finally {
	removeFixture(TEST_ROOT);
}

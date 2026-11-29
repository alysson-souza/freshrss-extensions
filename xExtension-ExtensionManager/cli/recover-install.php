<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Load FreshRSS constants and autoloading only. Extension discovery can fail if
// a replacement was exposed before its installation record was committed.
require dirname(__DIR__, 3) . '/constants.php';
require LIB_PATH . '/lib_rss.php';
require dirname(__DIR__) . '/extension.php';
foreach (['ExtensionValidator', 'InstallationTracker', 'ZipInstaller'] as $service) {
	require dirname(__DIR__) . '/Services/' . $service . '.php';
}

try {
	$recovered = (new ExtensionManager_ZipInstaller())->recoverInterruptedInstall();
	echo $recovered ? "Recovered the interrupted extension installation.\n" : "No installation needs recovery.\n";
} catch (Throwable $e) {
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
}

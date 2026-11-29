<?php

return [
	'extension_manager' => [
		'menu' => 'Extension Manager',
		'title' => 'Extension Manager',

		// Actions
		'update' => 'Update',
		'update_all' => 'Update All',
		'upload' => 'Upload',
		'open_manager' => 'Open Extension Manager',

		// GitHub install
		'install_github' => 'Install from a repository',
		'repo_url' => 'Repository URL',
		'path' => 'Path within repository',
		'path_help' => 'Leave empty or use "." for root. For multi-extension repos, specify the extension folder (e.g., "xExtension-Name")',
		'branch' => 'Branch, tag, or commit',
		'default_branch' => 'Default branch',
		'review_package' => 'Review package',
		'review_packages' => 'Review packages',
		'approve_package' => 'Install package',
		'approve_packages' => 'Install packages',
		'repository' => 'Repository',
		'commit' => 'Commit',
		'trust_source' => 'I trust these publishers to run code with FreshRSS’s permissions.',
		'archive_checksum' => 'ZIP SHA-256 checksum',

		// ZIP upload
		'upload_zip' => 'Upload ZIP File',
		'select_file' => 'Select extension ZIP file',

		// Registry
		'browse_registry' => 'Browse Available Extensions',
		'no_extensions' => 'No extensions available in registry',

		// Managed extensions
		'installed_extensions' => 'Installed Extensions',
		'source' => 'Source',
		'installed_at' => 'Installed',
		'installed_label' => 'Installed',
		'manual' => 'Manual',

		// Updates
		'updates_available' => '%d update(s) available',
		'update_to' => 'Update to %s',
		'check_updates' => 'Check for updates',
		'no_update_found' => 'No update found',
		'update_check_failed' => 'Could not check',
		'recovery_failed' => 'Could not recover an interrupted installation. The backup is still on disk. Check the FreshRSS logs.',
		'not_checked' => 'Not checked',

		// Custom registries
		'custom_registries' => 'Custom registries',
		'custom_registries_help' => 'One HTTPS JSON registry URL per line. Use URLs without credentials.',
		'invalid_registry_url' => 'Enter HTTPS registry URLs without credentials.',

		// Feedback
		'installed' => 'Extension "%s" installed successfully',
		'all_updated' => '%d extension(s) updated successfully',
		'some_failed' => '%d updated, %d failed',
		'install_failed' => 'Installation failed: %s',
	],
];

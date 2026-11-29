<?php

return [
	'extension_manager' => [
		'menu' => 'Extension Manager',
		'title' => 'Extension Manager',

		// Actions
		'install' => 'Install',
		'update' => 'Update',
		'update_all' => 'Update All',
		'upload' => 'Upload',
		'open_manager' => 'Open Extension Manager',

		// GitHub install
		'install_github' => 'Install from GitHub',
		'repo_url' => 'Repository URL',
		'path' => 'Path within repository',
		'path_help' => 'Leave empty or use "." for root. For multi-extension repos, specify the extension folder (e.g., "xExtension-Name")',
		'branch' => 'Branch or tag',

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
		'up_to_date' => 'Up to date',
		'manual' => 'Manual',

		// Updates
		'updates_available' => '%d update(s) available',
		'update_to' => 'Update to %s',
		'check_interval' => 'Check for updates',
		'manual_only' => 'Manual only',
		'daily' => 'Daily',
		'weekly' => 'Weekly',
		'auto_update' => 'Auto-update extensions',
		'auto_update_help' => 'Automatically update extensions when new versions are available',

		// Custom registries
		'custom_registries' => 'Custom registries',
		'custom_registries_help' => 'One URL per line. Must point to a JSON file following the FreshRSS extension registry format.',

		// Feedback
		'installed' => 'Extension "%s" installed successfully',
		'updated' => 'Extension "%s" updated to version %s',
		'all_updated' => '%d extension(s) updated successfully',
		'some_failed' => '%d updated, %d failed',
		'no_updates' => 'No extensions to update',
		'install_failed' => 'Installation failed: %s',
		'update_failed' => 'Update failed: %s',
		'upload_failed' => 'File upload failed',
		'not_found' => 'Extension not found',
		'config_saved' => 'Configuration saved',
		'error_missing_url' => 'Repository URL is required',
	],
];

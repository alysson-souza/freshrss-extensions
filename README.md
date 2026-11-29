# FreshRSS Extensions

Custom extensions for [FreshRSS](https://freshrss.org/), a free, self-hostable RSS aggregator.

## Available Extensions

| Extension                                         | Description                                                                              | Version |
| ------------------------------------------------- | ---------------------------------------------------------------------------------------- | ------- |
| [Extension Manager](xExtension-ExtensionManager/) | Install, update, and manage extensions from GitHub, ZIP files, or the official registry  | 2.0.0   |

## Installation

### Manual Installation

1. Download or clone this repository
2. Copy the desired `xExtension-*` folder to your FreshRSS `extensions/` directory
3. Enable the extension in FreshRSS: Administration → Extensions → Enable

### Using Extension Manager (for other extensions)

Once Extension Manager is installed, you can use it to install extensions from any GitHub repository:

1. Go to Administration → Extension Manager
2. Enter the repository URL (e.g., `https://github.com/FreshRSS/Extensions`)
3. Specify the extension path if needed (e.g., `xExtension-YouTube`)
4. Click Install

### Updates

Use **Check for updates** and review the pinned commit before approving. Installed extensions without a tracked repository remain visible for manual maintenance. New installs never replace an existing extension.

Uploaded ZIPs require the publisher's SHA-256 checksum. Install only packages whose publishers you trust to run PHP with FreshRSS's permissions.

## Requirements

- FreshRSS 1.31.0 or later
- PHP 8.2 or later with cURL and ZIP

## License

GNU AGPL 3.0

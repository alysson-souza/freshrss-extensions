# FreshRSS Extensions

Custom extensions for [FreshRSS](https://freshrss.org/), a free, self-hostable RSS aggregator.

## Available Extensions

| Extension                                         | Description                                                                              | Version |
| ------------------------------------------------- | ---------------------------------------------------------------------------------------- | ------- |
| [Extension Manager](xExtension-ExtensionManager/) | Install, update, and manage extensions from GitHub, ZIP files, or the official registry  | 1.0.1   |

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

### Self-Updates

Extension Manager automatically registers itself for updates when installed. It will check for new versions from this repository and can update itself through the UI.

## Requirements

- FreshRSS 1.20.0 or later
- PHP 8.1 or later

## License

GNU AGPL 3.0

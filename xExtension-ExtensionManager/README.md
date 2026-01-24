# FreshRSS Extension Manager

A FreshRSS extension that provides a GUI for installing, updating, and managing other extensions.

## Installation

1. Download or clone this repository
2. Copy the `xExtension-ExtensionManager` folder to your FreshRSS `extensions/` directory
3. Enable the extension in FreshRSS: Administration → Extensions → Extension Manager → Enable
4. Access it via Administration → Extension Manager

## Features

Once installed, the Extension Manager allows you to:

### Install Extensions from GitHub

Enter a repository URL to install extensions directly from GitHub. Supports:
- Simple repos: `https://github.com/user/xExtension-Name`
- Multi-extension repos: specify the path within the repo (e.g., `xExtension-ColorfulList`)
- Custom branches or tags

### Upload ZIP Files

Upload extension ZIP files directly through the web interface.

### Browse the Registry

Browse and one-click install extensions from the official FreshRSS extension registry.

### Automatic Updates

- Detects when installed extensions have updates available
- Update individual extensions or all at once
- Tracks updates via version numbers and commit SHAs

## Configuration

Access settings via Administration → Extensions → Extension Manager → Configure:

- **Check for updates**: Set frequency (manual, daily, weekly)
- **Auto-update**: Automatically install updates when available
- **Custom registries**: Add additional extension registry URLs

## Security

- Path traversal prevention
- PHP code scanning for dangerous functions
- HTTPS-only downloads
- Admin-only access

## Requirements

- FreshRSS 1.20.0+
- PHP 8.1+
- PHP ZIP extension

## License

GNU AGPL 3

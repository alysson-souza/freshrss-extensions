# FreshRSS Extension Manager

A FreshRSS extension that provides a GUI for installing, updating, and managing other extensions.

## Installation

1. Download or clone this repository
2. Copy the `xExtension-ExtensionManager` folder to your FreshRSS `extensions/` directory
3. Enable the extension in FreshRSS: Administration → Extensions → Extension Manager → Enable
4. Access it via Administration → Extension Manager

## Features

Once installed, the Extension Manager allows you to:

### Install from a repository

Enter a repository URL and review the commit before installing. Supports:
- Simple repos: `https://github.com/user/xExtension-Name`
- Multi-extension repos: specify the path within the repo (e.g., `xExtension-ColorfulList`)
- The default branch, a branch or tag you enter, or a full commit SHA

### Upload ZIP Files

Upload extension ZIP files directly through the web interface.

### Browse the Registry

Browse the official FreshRSS registry and review the selected package before installing.

### Updates

Use **Check for updates** to look up the recorded repositories and review the exact Git commits before installing. A new package with the same entrypoint cannot overwrite an installed extension. Existing records remain compatible, and manually installed extensions appear in the inventory.

## Configuration

In Administration → Extensions → Extension Manager → Configure, enter custom HTTPS JSON registry URLs, one per line. Use URLs without credentials.

## Package trust

FreshRSS executes installed PHP with the web application's permissions, including when discovering an extension. Review the resolved commit and confirm trust before installing. For uploaded ZIPs, enter the publisher's SHA-256 checksum and confirm trust before upload. Use the deploy helper or another trusted manual process for updates to untracked extensions.

The manager uses FreshRSS's outbound network policy, caps downloads, and stages archive contents before replacing a tracked installation.

## Requirements

- FreshRSS 1.31.0+
- PHP 8.2+
- PHP cURL and ZIP extensions

## License

GNU AGPL 3

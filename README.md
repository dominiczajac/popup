# Tickloom Popups

WordPress lightboxes with formatted text and Media Library images and support for manual opening, a timed delay, or exit intent. See [the plugin readme](readme.txt) for installation and setup.

## Development

- Requires WordPress 6.4 and PHP 8.1 or later and MySQL or MariaDB advisory locks for editing.
- Build the installer with **python3 scripts/build.py**. The ZIP and its file manifest are written to dist/.
- Run **python3 scripts/verify.py --cache --multisite** with Docker and Playwright installed. Use **--minimum** for WordPress 6.4 and PHP 8.1. Use **--engine webkit** for the second browser. The runner installs the built ZIP on a fresh WordPress site and writes evidence to dist/.
- For WordPress.org review, build with **python3 scripts/build.py --directory** and verify with **python3 scripts/verify.py --installer dist/tickloom-popups-directory.zip**. This package uses WordPress language packs.
- See [the design and integration decision](docs/architecture.md).

## License

GPL-3.0-only. The GPL text is included in LICENSE.

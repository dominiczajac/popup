#!/usr/bin/env python3
"""Build a reproducible installation ZIP from the runtime allowlist."""
import argparse
import gettext
import hashlib
import json
from pathlib import Path
import re
import struct
import subprocess
import sys
import zipfile
import zlib

ROOT = Path(__file__).resolve().parents[1]
SLUG = 'tickloom-popups'
FILES = {
    'includes/admin-design-preview.php', 'assets/admin-preview.css', 'assets/admin-preview.js',
    'LICENSE', 'readme.txt', 'tickloom-popups.php', 'uninstall.php',
    'includes/admin.php', 'includes/admin-suite.php', 'includes/admin-review-state.php', 'includes/url-rules.php', 'includes/config.php', 'includes/countdown.php', 'includes/shared-campaign.php', 'includes/forms.php', 'assets/form-host.js', 'assets/form-frame.js', 'assets/form-frame.css', 'includes/frontend.php', 'includes/repository.php',
    'includes/presets.php', 'includes/schedule.php', 'includes/targeting.php', 'includes/cart-trigger.php', 'includes/woo-coupon.php', 'assets/woo-coupon.js', 'includes/custom-css.php', 'includes/public-events.php', 'includes/leads.php', 'includes/statistics.php', 'includes/troubleshooting.php',
    'assets/admin.css', 'assets/admin-presets.js', 'assets/admin-review.js', 'assets/admin-review.css', 'assets/admin.js', 'assets/admin-tabs.js',
    'assets/companions/tickloom-signups.webp', 'assets/companions/tickloom-countdown-timers.webp', 'assets/companions/tickloom-notification-promo-bars.webp', 'assets/block.js', 'assets/popup.css', 'assets/popup.js', 'assets/cart-trigger.js', 'assets/datalayer.js', 'blocks/popup-button/block.json',
    'languages/tickloom-popups-pl_PL.po', 'languages/tickloom-popups-pl_PL.mo',
    'languages/tickloom-popups-pl_PL-tickloom-popups-button.json',
}


def digest(data):
    return hashlib.sha256(data).hexdigest()


def check_catalog(path):
    payload = path.read_bytes()
    if len(payload) < 28:
        raise ValueError('Polish MO catalog is truncated')
    magic, revision, count, originals, translations, hash_count, hash_offset = struct.unpack_from('<7I', payload)
    if (magic != 0x950412de or revision != 0 or count == 0 or originals != 28
            or translations != originals + count * 8 or hash_offset != translations + count * 8
            or hash_offset + hash_count * 4 > len(payload)):
        raise ValueError('Polish MO catalog has an invalid GNU index header')
    with path.open('rb') as handle:
        catalog = gettext.GNUTranslations(handle)
    if catalog.gettext('Popup name') != 'Nazwa popupa':
        raise ValueError('Polish MO catalog does not contain the expected popup name translation')


def build(path, directory=False):
    check_catalog(ROOT / f'languages/{SLUG}-pl_PL.mo')
    runtime_dirs = ('includes', 'assets', 'blocks', 'languages')
    actual = {file.relative_to(ROOT).as_posix() for directory in runtime_dirs
              for file in (ROOT / directory).rglob('*') if file.is_file() or file.is_symlink()}
    actual.update(file.name for file in ROOT.glob('*.php'))
    actual.update(name for name in ('LICENSE', 'readme.txt') if (ROOT / name).is_file())
    if actual != FILES:
        raise ValueError(f'Unexpected or missing runtime files {sorted(actual ^ FILES)}')
    files = {}
    for name in sorted(FILES):
        if directory and name.startswith('languages/'):
            continue
        item = ROOT / name
        if not item.is_file() or any(parent.is_symlink() for parent in (item, *item.parents) if parent.is_relative_to(ROOT)):
            raise ValueError(f'Unsafe runtime path {name}')
        files[name] = item.read_bytes()
    php = files[f'{SLUG}.php'].decode()
    readme = files['readme.txt'].decode()
    version = re.search(r'(?m)^ \* Version: ([0-9.]+)$', php).group(1)
    if (f"const VERSION = '{version}';" not in php or f'Stable tag: {version}\n' not in readme
            or f' * Text Domain: {SLUG}\n' not in php or f' * Plugin Name: Tickloom Popups\n' not in php
            or not readme.startswith('=== Tickloom Popups ===\n')):
        raise ValueError('Plugin and package metadata are inconsistent.')
    for field in ('Requires at least', 'Requires PHP', 'License'):
        if re.search(rf'(?m)^ \* {field}: (.+)$', php).group(1) != re.search(rf'(?m)^{field}: (.+)$', readme).group(1):
            raise ValueError(f'Inconsistent readme header {field}')
    if path.suffix != '.zip' or (path.is_relative_to(ROOT) and not path.is_relative_to(ROOT / 'dist')):
        raise ValueError('Choose a ZIP under dist or outside the source tree.')
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix('.partial')
    with zipfile.ZipFile(temporary, 'w') as archive:
        for name, body in files.items():
            entry = zipfile.ZipInfo(f'{SLUG}/{name}', (2020, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, body, zipfile.ZIP_DEFLATED, compresslevel=9)
    with zipfile.ZipFile(temporary) as archive:
        if archive.testzip() is not None:
            raise ValueError('The archive did not pass its integrity check.')
    temporary.replace(path)
    report = {
        'slug': SLUG, 'version': version, 'commit': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
        'dirty_source': bool(subprocess.check_output(['git', 'status', '--porcelain'], cwd=ROOT)),
        'profile': 'directory' if directory else 'standalone',
        'python': sys.version.split()[0], 'zlib': zlib.ZLIB_RUNTIME_VERSION, 'zip_sha256': digest(path.read_bytes()),
        'files': {name: digest(body) for name, body in files.items()},
        'frontend_gzip_bytes': sum(len(zlib.compress(files[name], 9, wbits=31)) for name in ('assets/popup.js', 'assets/popup.css')),
    }
    path.with_suffix('.json').write_text(json.dumps(report, indent=2) + '\n')
    print(f'{path} | {len(files)} files | {report["zip_sha256"]} | {report["frontend_gzip_bytes"]} B gzip frontend', flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path)
    parser.add_argument('--directory', action='store_true', help='Build a WordPress.org ZIP for standard language packs')
    args = parser.parse_args()
    suffix = '-directory' if args.directory else ''
    output = args.output or ROOT / 'dist' / f'{SLUG}{suffix}.zip'
    build(output.resolve(), directory=args.directory)

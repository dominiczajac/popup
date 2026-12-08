#!/usr/bin/env python3
"""Verify the exact ZIP on disposable, loopback-only WordPress installations."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[1]
SLUG = 'tickloom-popups'
DOCKER = ['docker', '--host=unix:///var/run/docker.sock']
MYSQL = 'mysql@sha256:a81d043930e51745522bd5c430961cf8286f0a23f0a9a2a6e0108f7ea71b0902'
CURRENT = os.environ.get( 'TICKLOOM_TEST_WORDPRESS_IMAGE',
                         'wordpress@sha256:2bf7573f4d7fc3b5ba7ed97d27bdeb0c0fa94c1a46c7700fcb0086fbaf70f003' )
PHP81 = 'wordpress@sha256:4c64df591c9a52a22eb14893ad0e842f43406dd67ce3b012ff433ab930f10695'
TOOLS = (
    ('wp-cli.phar', 'https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar',
     'ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c'),
    ('plugin-check.zip', 'https://downloads.wordpress.org/plugin/plugin-check.2.1.0.zip',
     '6ff4bd2145f3befcf907df158cc466b1649dafed5686de8369907403c3013fc4'),
)
MINIMUM = ('wordpress-6.4.zip', 'https://wordpress.org/wordpress-6.4.zip',
           '91b2ea1843541e58baca15fa0545f098c8cc5496572e1fa08c0b5f2a630a59ed')
CACHE = ('wp-super-cache.zip', 'https://downloads.wordpress.org/plugin/wp-super-cache.3.1.3.zip',
         'e2773f2146be15c088d5fa4e6280d433b6c08c4d155257be5580b0d69dfcf270')
WOOCOMMERCE = ('woocommerce-11.3.1.zip', 'https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip',
               '1502600c738840f7f9ebfa2f11e1aaff087221a5fc5a2006c51be2d874ae2a09')
LOCAL_CORE = ('wordpress-7.2.zip', 'https://wordpress.org/wordpress-7.2.zip',
              '1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7')


def docker(*args, check=True):
    result = subprocess.run(DOCKER + list(args), capture_output=True, text=True, timeout=180)
    if check and result.returncode:
        raise RuntimeError(result.stderr[-1400:])
    return result


def ready(test, name):
    for _ in range(75):
        if test().returncode == 0:
            return
        time.sleep(1)
    raise RuntimeError(f'{name} did not become ready')


def prepare(lab, args):
    downloads = list(TOOLS)
    if args.minimum:
        downloads.append(MINIMUM)
    if args.cache:
        downloads.append(CACHE)
    if args.woocommerce:
        downloads.append(WOOCOMMERCE)
    if os.environ.get( 'TICKLOOM_TEST_WORDPRESS_IMAGE' ) and not args.minimum:
        downloads.append(LOCAL_CORE)
    for name, url, expected in downloads:
        path = lab / name
        if args.tools:
            shutil.copyfile(args.tools / name, path)
        else:
            with urlopen(url, timeout=45) as response, path.open('wb') as handle:
                shutil.copyfileobj(response, handle)
        if hashlib.sha256(path.read_bytes()).hexdigest() != expected:
            raise RuntimeError(f'Checksum failed for {name}')
    shutil.copyfile(args.installer, lab / f'{SLUG}.zip')
    shutil.copyfile(args.installer.with_suffix('.json'), lab / f'{SLUG}.json')
    if args.directory:
        languages = ROOT / 'languages'
        shutil.copyfile(languages / f'{SLUG}-pl_PL.mo', lab / f'{SLUG}-pl_PL.mo')
        shutil.copyfile(languages / f'{SLUG}-pl_PL-{SLUG}-button.json', lab / f'{SLUG}-pl_PL-button.json')
    for argument, slug in ((args.bars, 'tickloom-notification-promo-bars'), (args.countdown, 'tickloom-countdown-timers')):
        if argument:
            shutil.copyfile(argument, lab / f'{slug}.zip')


def verify(lab, args):
    namespace = 'tickloom-popup-test-' + secrets.token_hex(4)
    db, web = namespace + '-db', namespace + '-web'
    password = secrets.token_hex(24)
    auth = {'username': 'fixture-admin', 'password': secrets.token_hex(24)}

    def wp(*cli, check=True):
        return docker('exec', web, 'php', '/opt/popups-lab/wp-cli.phar', '--allow-root', '--path=/var/www/html', *cli, check=check)

    docker('network', 'create', namespace)
    try:
        docker('run', '-d', '--name', db, '--network', namespace, '--network-alias', 'popups-db', '--memory', '640m',
               '-e', 'MYSQL_DATABASE=popups_lab', '-e', 'MYSQL_USER=popups_lab',
               '-e', 'MYSQL_PASSWORD=' + password, '-e', 'MYSQL_ROOT_PASSWORD=' + password, MYSQL)
        ready(lambda: docker('exec', db, 'mysqladmin', 'ping', '-h', '127.0.0.1', '--silent', check=False), 'MySQL')
        config = ("define('WP_ENVIRONMENT_TYPE','local'); define('DISABLE_WP_CRON',true); "
                  "define('WP_DEBUG_LOG',true); define('WP_DEBUG_DISPLAY',false);")
        docker('run', '-d', '--name', web, '--network', namespace, '--memory', '950m', '-p', '127.0.0.1::80',
               '--mount', f'type=bind,src={lab},dst=/opt/popups-lab,readonly',
               '-e', 'WORDPRESS_DB_HOST=popups-db:3306', '-e', 'WORDPRESS_DB_USER=popups_lab',
               '-e', 'WORDPRESS_DB_PASSWORD=' + password, '-e', 'WORDPRESS_DB_NAME=popups_lab',
               '-e', 'WORDPRESS_DEBUG=1', '-e', 'WORDPRESS_CONFIG_EXTRA=' + config, PHP81 if args.minimum else CURRENT)
        ready(lambda: docker('exec', web, 'test', '-f', '/var/www/html/wp-config.php', check=False), 'WordPress')
        address = docker('port', web, '80/tcp').stdout.strip()
        assert address.startswith('127.0.0.1:')
        base = 'http://' + address
        wp('core', 'install', '--url=' + base, '--title=Popups fixture', '--admin_user=' + auth['username'],
           '--admin_password=' + auth['password'], '--admin_email=fixture@example.invalid', '--skip-email')
        if args.minimum:
            wp('core', 'update', '/opt/popups-lab/wordpress-6.4.zip', '--force')
            wp('core', 'update-db')
        else:
            if os.environ.get( 'TICKLOOM_TEST_WORDPRESS_IMAGE' ):
                wp('core', 'update', '/opt/popups-lab/wordpress-7.2.zip', '--force')
            else:
                wp('core', 'update', '--version=7.2', '--force')
            wp('core', 'update-db')
        wp('option', 'update', 'show_avatars', '0')
        state = {'web': web, 'base': base, 'wordpress': wp('core', 'version').stdout.strip(),
                 'php': wp('eval', 'echo PHP_VERSION;').stdout.strip()}
        if args.minimum:
            assert state['wordpress'] == '6.4' and state['php'].startswith('8.1.')
        else:
            assert state['wordpress'].startswith('7.2'), 'The current profile requires WordPress 7.2.'
        (lab / 'state.json').write_text(json.dumps(state))
        auth_path = lab / 'auth.json'
        auth_path.touch(mode=0o600)
        auth_path.write_text(json.dumps(auth))
        print(f'{args.engine} | WordPress {state["wordpress"]} | PHP {state["php"]}', flush=True)
        suffix = 'minimum' if args.minimum else 'current'
        profile = 'directory-' if args.directory else ''
        output = ROOT / 'dist' / f'{profile}{suffix}-{args.engine}'
        if args.woocommerce_only:
            wp('plugin', 'install', '/opt/popups-lab/tickloom-popups.zip', '--activate')
        else:
            subprocess.run([sys.executable, '-u', str(ROOT / 'tests/wordpress.py'), str(lab), args.engine], check=True, timeout=240)
            shutil.copyfile(lab / 'verification.json', output.with_suffix('.json'))
            if args.cache:
                subprocess.run([sys.executable, '-u', str(ROOT / 'tests/cache.py'), str(lab), args.engine], check=True, timeout=150)
                shutil.copyfile(lab / 'cache.json', ROOT / 'dist' / f'{profile}cache.json')
        if args.woocommerce:
            wp('plugin', 'install', '/opt/popups-lab/woocommerce-11.3.1.zip', '--activate')
            subprocess.run([sys.executable, '-u', str(ROOT / 'tests/woocommerce.py'), str(lab), args.engine], check=True, timeout=210)
            shutil.copyfile(lab / 'woocommerce.json', ROOT / 'dist' / f'{profile}woocommerce.json')
        if not args.woocommerce_only:
            wp('plugin', 'install', '/opt/popups-lab/plugin-check.zip', '--activate')
            wp('plugin', 'deactivate', SLUG)
            check = wp('--require=/var/www/html/wp-content/plugins/plugin-check/cli.php', '--no-color', 'plugin', 'check',
                       SLUG, '--format=strict-json', check=False)
            output.with_suffix('.pcp.txt').write_text(check.stdout + check.stderr)
            if check.returncode or check.stderr or check.stdout.strip() not in ('Success: Checks complete. No errors found.', '[]'):
                raise RuntimeError(f'Plugin Check reported a finding or invalid report. Inspect {output.with_suffix(".pcp.txt")}.')
            print('PASS Plugin Check 2.1.0', flush=True)
        if args.multisite:
            subprocess.run([sys.executable, '-u', str(ROOT / 'tests/multisite.py'), str(lab)], check=True, timeout=160)
            shutil.copyfile(lab / 'multisite.json', ROOT / 'dist' / f'{profile}multisite.json')
    finally:
        docker('rm', '-f', '-v', web, db, check=False)
        docker('network', 'rm', namespace, check=False)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--engine', choices=('chromium', 'firefox', 'webkit'), default='chromium')
    parser.add_argument('--minimum', action='store_true')
    parser.add_argument('--cache', action='store_true')
    parser.add_argument('--woocommerce', action='store_true')
    parser.add_argument('--woocommerce-only', action='store_true')
    parser.add_argument('--multisite', action='store_true')
    parser.add_argument('--installer', type=Path, default=ROOT / 'dist' / f'{SLUG}.zip',
                        help='Verify this installer and its adjacent JSON build manifest')
    parser.add_argument('--tools', type=Path)
    parser.add_argument('--bars', type=Path)
    parser.add_argument('--countdown', type=Path)
    args = parser.parse_args()
    args.directory = json.loads(args.installer.with_suffix('.json').read_text()).get('profile') == 'directory'
    with tempfile.TemporaryDirectory(prefix='tickloom-popups-site-') as name:
        lab = Path(name)
        prepare(lab, args)
        verify(lab, args)


if __name__ == '__main__':
    main()

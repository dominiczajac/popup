"""Check the exact installer with WP Super Cache and a repeated resolver URL."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

lab = Path(sys.argv[1])
state = json.loads((lab / 'state.json').read_text())
report = json.loads((lab / 'verification.json').read_text())
base = state['base']
assert urlsplit(base).hostname == '127.0.0.1'
docker = ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web']]


def wp(*args):
    return subprocess.check_output(docker + ['php', '/opt/popups-lab/wp-cli.phar', '--allow-root', '--path=/var/www/html', *args],
                                   text=True, timeout=60).strip()


assert wp('eval', 'echo wp_get_environment_type() . "|" . DB_NAME;') == 'local|popups_lab'
popup = int(wp('eval', r'''echo \Tickloom\Popups\Repository::save(0,0,'Cache fixture','draft',['message_html'=>'<h2>Cache offer</h2>']);'''))
page_id = int(wp('post','create','--post_type=page','--post_status=publish','--post_title=Cached offer page',
                 f'--post_content=[tickloom_popup_button id="{popup}" label="Cached trigger" fallback_url="/"]','--porcelain'))
wp('option', 'update', 'show_on_front', 'page')
wp('option', 'update', 'page_on_front', str(page_id))
wp('rewrite', 'structure', '/%postname%/', '--hard')
wp('plugin', 'install', '/opt/popups-lab/wp-super-cache.zip', '--activate')
wp('config', 'set', 'WP_CACHE', 'true', '--raw')
wp('config', 'set', 'WPCACHEHOME', '/var/www/html/wp-content/plugins/wp-super-cache/')
wp('eval', '''if (!wp_cache_verify_cache_dir() || !wpsc_check_advanced_cache() || !wp_cache_verify_config_file()) {
    WP_CLI::error('Cache fixture could not configure the drop-in.');
}
wp_cache_enable();
wp_super_cache_enable();
wp_cache_setting('wp_cache_slash_check',0);''')
for path in ('/var/www/html/wp-content/cache','/var/www/html/wp-content/wp-cache-config.php'):
    subprocess.run(docker + ['chown','-R','www-data:www-data',path], timeout=30, check=True)

endpoint = wp('eval', f'echo rest_url("tickloom-popups/v1/popups/{popup}/resolve");')
assert '/wp-json/' in endpoint
home = base + '/'
checks = []


def change(title, revision, inactive='', **rules):
    source = r"\Tickloom\Popups\Repository::save(%d,%d,'Cache fixture','publish'," % (popup,revision)
    fields = json.dumps({'message_html':f'<h2>{title}</h2>', 'paused':'1' if inactive=='paused' else '',
                         'schedule':'range' if inactive=='ended' else 'always',
                         'end':'2000-01-01T00:00' if inactive=='ended' else '', **rules})
    wp('eval', source + 'json_decode(' + repr(fields) + ',true));')


with sync_playwright() as playwright:
    browser_type = getattr(playwright, sys.argv[2])
    executable = Path('/usr/bin/chromium')
    options = {'executable_path':str(executable)} if sys.argv[2]=='chromium' and executable.exists() else {}
    browser = browser_type.launch(**options)
    context = browser.new_context()
    context.request.get(home)
    initial = context.request.get(home).body()
    assert b'<!-- super cache -->' in initial and b'Cached trigger' in initial
    assert b'Cache offer' not in initial
    test = context.new_page()

    def confirm(heading, label):
        response = context.request.get(endpoint, params={'request_token':'c'*32, 'view':'lightbox'})
        assert response.ok and response.headers['cache-control']=='private, no-store, max-age=0'
        payload = response.json()
        assert payload.get('presentation',{}).get('message') == (f'<h2>{heading}</h2>' if heading else None), (label,payload['state'])
        assert initial == context.request.get(home).body(), 'The real cached HTML must remain the same'
        test.goto(home)
        test.get_by_role('link', name='Cached trigger').click()
        expect(test.get_by_role('dialog', name=heading or 'This popup is currently unavailable.')).to_be_visible()
        test.keyboard.press('Escape')
        checks.append(label)
        print('PASS', label, flush=True)

    confirm(None, 'A verified HTML HIT does not expose a draft')
    change('Cache offer',1)
    confirm('Cache offer','Publication works with the same cached HTML and identical resolver URL')
    change('Updated cache offer',2)
    confirm('Updated cache offer','A fresh projection is sent after editing the popup')
    change('Updated cache offer',3,'paused')
    confirm(None,'Pausing removes the offer from a repeat request to the identical URL')
    change('Updated cache offer',4,'ended')
    confirm(None,'A shortened, elapsed schedule remains unavailable behind the real HTML cache')
    change('Cached homepage offer', 5, targeting_controls='1', display_scope='homepage', device_desktop='1')
    test.goto(home + f'#tickloom-popup-{popup}')
    expect(test.get_by_role('dialog', name='Cached homepage offer')).to_be_visible()
    test.keyboard.press('Escape')
    assert initial == context.request.get(home).body()
    checks.append('New homepage targeting works on the original cached HTML')
    change('Cached homepage offer', 6, targeting_controls='1', display_scope='homepage', exclude_rules='exact /')
    test.goto(home)
    with test.expect_response(lambda response: '/resolve' in response.url) as reply:
        test.goto(home + f'#tickloom-popup-{popup}')
    assert reply.value.json().get('dismiss') is True
    expect(test.locator('dialog[open]')).to_have_count(0)
    assert initial == context.request.get(home).body()
    checks.append('An exact path exclusion wins on the original cached HTML')
    browser.close()

assert wp('plugin','get','wp-super-cache','--field=version')=='3.1.3'
wp('plugin','deactivate','wp-super-cache')
(lab/'cache.json').write_text(json.dumps({'commit':report['commit'],'zip_sha256':report['zip_sha256'],'cache':'WP Super Cache 3.1.3',
    'checks':checks,'cached_html_sha256':hashlib.sha256(initial).hexdigest(),
},indent=2)+'\n')

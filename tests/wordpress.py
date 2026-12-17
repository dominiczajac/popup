"""Browser and native WordPress checks for the exact installer."""
import gzip
import hashlib
import json
from pathlib import Path
import math
import os
import re
import secrets
import subprocess
import sys
import time
from urllib.parse import parse_qs, urlencode, urlsplit

from playwright.sync_api import Error, expect, sync_playwright

lab = Path(sys.argv[1])
engine = sys.argv[2]
state = json.loads((lab / 'state.json').read_text())
auth = json.loads((lab / 'auth.json').read_text())
root = Path(__file__).resolve().parents[1]
manifest = json.loads((lab / 'tickloom-popups.json').read_text())
base = state['base']
slug = manifest['slug']
assert urlsplit(base).hostname == '127.0.0.1'
assert hashlib.sha256((lab / (slug + '.zip')).read_bytes()).hexdigest() == manifest['zip_sha256']
checks = []
namespace = secrets.token_hex(4)
password = secrets.token_hex(22)
edit_user = 'popup-editor-' + namespace
read_user = 'popup-reader-' + namespace
resolve_glob = '**/*resolve*'


def wp(*args):
    cmd = ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web'], 'php', '/opt/popups-lab/wp-cli.phar',
           '--allow-root', '--path=/var/www/html', *args]
    result = subprocess.run(cmd, capture_output=True, text=True, timeout=85)
    if result.returncode:
        raise RuntimeError(result.stderr.replace(auth['password'], '[REDACTED]').replace(password, '[REDACTED]')[-2500:])
    return result.stdout.strip()


def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS', label, flush=True)


def login(page, username, secret):
    page.goto(base + '/wp-login.php')
    expect(page.locator('#user_login')).to_be_focused()
    page.locator('#user_login').fill(username)
    page.locator('#user_pass').fill(secret)
    page.locator('#wp-submit').click()
    page.wait_for_url('**/wp-admin/**')


def endpoint(id):
    return wp('eval', f'echo rest_url("tickloom-popups/v1/popups/{int(id)}/resolve");')


def api(context, url, token='b' * 32):
    return context.request.get(url, params={'request_token': token, 'view': 'lightbox'})


def record_page(title, content):
    return int(wp('post', 'create', '--post_type=page', '--post_status=publish', '--post_title=' + title,
                  '--post_content=' + content, '--porcelain'))


def post_url(id):
    return wp('eval', f'echo get_permalink({int(id)});')


def count_scripts(html):
    return len(re.findall(r'<(?:script|link)[^>]+tickloom-popups/assets/popup\.(?:js|css)', html))


assert wp('eval', 'echo wp_get_environment_type() . "|" . DB_NAME;') == 'local|popups_lab'
wp('option', 'update', 'timezone_string', 'Europe/Warsaw')
wp('plugin', 'install', f'/opt/popups-lab/{slug}.zip', '--activate')
names = json.dumps(list(manifest['files']))
installed = wp('eval', 'echo wp_json_encode(array_map(static fn($f) => hash_file("sha256", dirname(\\Tickloom\\Popups\\FILE)."/".$f), json_decode(' + repr(names) + ')));')
check(json.loads(installed) == list(manifest['files'].values()), 'Exactly the files from the verified ZIP are installed')
if manifest.get('profile') == 'directory':
    check(wp('eval', 'echo is_dir(dirname(\\Tickloom\\Popups\\FILE)."/languages") ? "yes" : "no";') == 'no',
          'The directory installer has no bundled translation files')
    wp('eval', r'''
        $directory = WP_LANG_DIR . '/plugins';
        wp_mkdir_p( $directory );
        $fixture = '/opt/popups-lab/tickloom-popups-pl_PL';
        if ( ! copy( $fixture . '.mo', $directory . '/tickloom-popups-pl_PL.mo' )
            || ! copy( $fixture . '-button.json', $directory . '/tickloom-popups-pl_PL-' . md5( 'assets/block.js' ) . '.json' ) ) {
            WP_CLI::error( 'The language pack fixture could not be installed.' );
        }
    ''')
    block_catalog = wp('eval', '''add_filter("pre_determine_locale", static fn() => "pl_PL");
        echo load_script_textdomain("tickloom-popups-button", "tickloom-popups");''')
    check(json.loads(block_catalog)['locale_data']['messages']['Button label'][0] == 'Etykieta przycisku',
          'WordPress loads the block translations from the standard language pack path')
# WP-CLI booted in English; WordPress 6.4 needs a direct load after the late switch.
polish_menu = wp('eval', r'''add_filter("locale", static fn() => "pl_PL");
    add_filter("pre_determine_locale", static fn() => "pl_PL");
    unload_textdomain("tickloom-popups", true);
    if (version_compare(get_bloginfo("version"), "6.5", "<")) {
        $catalog = WP_LANG_DIR . "/plugins/tickloom-popups-pl_PL.mo";
        if (!is_file($catalog)) $catalog = dirname(\Tickloom\Popups\FILE) . "/languages/tickloom-popups-pl_PL.mo";
        load_textdomain("tickloom-popups", $catalog);
    }
    echo get_locale()."|".determine_locale()."|".__("Tickloom Popups", "tickloom-popups")
        ."|".__("Popup name", "tickloom-popups");''')
check(polish_menu == 'pl_PL|pl_PL|Tickloom Popups|Nazwa popupa',
      f'The Polish catalog keeps the brand and translates the popup name field (got {polish_menu!r})')

php_source = (root / 'tests/integration.php').read_text().removeprefix('<?php')
native = json.loads(wp('eval', php_source))
for label in native['checks']:
    check(True, label)
role = 'popup_editor_' + namespace
wp('role', 'create', role, 'Fixture popup editor')
wp('cap', 'add', role, 'read', 'manage_tickloom_popups')
wp('user', 'create', edit_user, edit_user + '@example.invalid', '--role=' + role, '--user_pass=' + password)
wp('user', 'create', read_user, read_user + '@example.invalid', '--role=subscriber', '--user_pass=' + password)
check(wp('eval', 'wp_set_current_user(get_user_by("login",' + repr(edit_user) + ')->ID); echo current_user_can("manage_tickloom_popups") && !current_user_can("unfiltered_html") ? "yes":"no";') == 'yes',
      'The test editor has the plugin capability without unfiltered HTML')

image_id = int(wp('eval', '''
    $image=imagecreatetruecolor(400,200);
    imagefill($image,0,0,imagecolorallocate($image,40,80,150));
    ob_start(); imagepng($image); $blob=ob_get_clean();
    $file=wp_upload_bits('synthetic-popup-media.png', null, $blob);
    $id=wp_insert_attachment(array('post_title'=>'Fixture photo','post_mime_type'=>'image/png','post_status'=>'inherit'),$file['file']);
    require_once ABSPATH.'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file['file']));
    update_post_meta($id,'_wp_attachment_image_alt','Synthetic blue swatch');
    echo $id;
'''))
legacy_image = wp('eval', r'''
    $config = \Tickloom\Popups\Config::stored([
        'schema_version'=>1, 'config_revision'=>1, 'paused'=>false, 'public_heading'=>'Existing popup',
        'schedule'=>\Tickloom\Popups\Schedule::from_form([], 'UTC'), 'media_id'=>''' + str(image_id) + r''',
    ]);
    echo \Tickloom\Popups\Config::presentation($config)['message'];
''')
check('<h2>Existing popup</h2>' in legacy_image and 'alt="Synthetic blue swatch"' in legacy_image,
      'A saved image in an older popup is available in the migrated content')
timings = []

with sync_playwright() as playwright:
    browser_type = getattr(playwright, engine)
    executable = '/usr/bin/chromium'
    options = {'executable_path': executable} if engine == 'chromium' and os.path.isfile(executable) else {}
    browser = browser_type.launch(**options)
    admin = browser.new_context(viewport={'width': 1280, 'height': 850}).new_page()
    admin.add_init_script("if (!location.hash && new URLSearchParams(location.search).get('page') === 'tickloom-popups') history.replaceState(null, '', location.href + '#tickloom-all');")
    login(admin, edit_user, password)
    tabbed = admin.context.new_page()
    tabbed.goto(base + '/wp-admin/admin.php?page=' + slug + '&edit=0')
    general = tabbed.get_by_role('tab', name='General', exact=True)
    appearance = tabbed.get_by_role('tab', name='Appearance', exact=True)
    expect(general).to_have_attribute('aria-selected', 'true')
    expect(tabbed.locator('#tickloom-panel-appearance')).to_be_hidden()
    expect(tabbed.get_by_role('tab', name='A/B Test', exact=True)).to_be_visible()
    woo_tab = tabbed.get_by_role('tab', name='WooCommerce', exact=True)
    woo_tab.click()
    woo_panel = tabbed.get_by_role('tabpanel', name='WooCommerce', exact=True)
    expect(woo_panel.get_by_text('Activate WooCommerce to use cart rules, geolocation and discount buttons.')).to_be_visible()
    expect(tabbed.locator('#tickloom-panel-integrations')).to_be_hidden()
    general.click()
    companion = tabbed.get_by_role('region', name='Other Tickloom plugins')
    expect(companion.get_by_role('link')).to_have_count(3)
    expect(companion.locator('img')).to_have_count(3)
    signup = companion.get_by_role('link', name='View Tickloom Signups on WordPress.org', exact=True)
    expect(signup.locator('img[src*="/companions/tickloom-signups.webp"]')).to_have_count(1)
    expect(signup).to_have_attribute('href', 'https://wordpress.org/plugins/tickloom-signups/')
    companion.scroll_into_view_if_needed()
    assert companion.locator('img').evaluate_all('images => Promise.all(images.map(image => image.decode())).then(() => images.every(image => image.naturalWidth === 640 && image.naturalHeight === 640))')
    assert all(link.startswith('https://wordpress.org/plugins/')
               for link in companion.get_by_role('link').evaluate_all('links => links.map(link => link.href)'))
    expect(companion.get_by_role('link').locator('img')).to_have_count(3)
    expect(companion.locator('.tickloom-companion-status--inactive')).to_have_count(3)
    expect(companion.get_by_text('Inactive', exact=True)).to_have_count(3)
    expect(tabbed.get_by_role('region', name='Share your experience with Tickloom Popups')).to_have_count(0)
    general.focus()
    general.press('ArrowRight')
    expect(appearance).to_be_focused()
    expect(tabbed.locator('#tickloom-panel-general')).to_be_hidden()
    expect(companion).to_be_visible()
    tabbed.get_by_role('button', name='Show all sections').click()
    expect(tabbed.locator('#tickloom-panel-general')).to_be_visible()
    expect(tabbed.locator('#tickloom-panel-appearance')).to_be_visible()
    section_name = 'Tickloom Popups sections'
    help_url = base + '/wp-admin/admin.php?page=' + slug + '-troubleshooting'
    editor_nav = tabbed.get_by_role('navigation', name=section_name)
    editor_help_link = editor_nav.get_by_role('link', name='Troubleshooting')
    expect(editor_help_link).to_be_visible()
    expect(editor_help_link).to_have_attribute('href', help_url)
    expect(editor_nav.get_by_role('link', name='Popups')).to_have_attribute('aria-current', 'page')
    preset_name = 'Browser offer ' + namespace
    editor_selector = 'tickloom_popup_message'
    image_url = wp('eval', f'echo wp_get_attachment_url({image_id});')
    fixture_message = (f'<h2>Offer preview</h2><p><a href="{base}/shop/">Shop now</a> [tickloom_timer id="123"]</p>'
                       f'<p><img class="wp-image-{image_id}" src="{image_url}" alt="Preset media"></p>')
    tabbed.wait_for_function(f'window.tinymce?.get("{editor_selector}")?.initialized')
    tabbed.locator('[name="name"]').fill('Unsaved popup name')
    tabbed.locator('[name="open_after"]').fill('27')
    tabbed.locator('[name="background"]').fill('#fedca0')
    tabbed.evaluate('(html) => tinymce.get("tickloom_popup_message").setContent(html)', fixture_message)
    status = tabbed.locator('#tickloom-popup-preset-status')
    picker = tabbed.locator('[data-tickloom-popup-presets]')
    preset_endpoint = picker.get_attribute('data-endpoint')
    response = tabbed.request.post(preset_endpoint, form={'action': 'tickloom_popups_presets', 'preset_operation': 'save',
                                                         'preset_name': 'Invalid nonce', 'nonce': 'wrong'})
    assert response.status == 403
    tabbed.locator('#tickloom-popup-preset-name').fill(preset_name)
    tabbed.locator('#tickloom-popup-preset-name').press('Enter')
    expect(status).to_have_text('Preset saved.')
    assert 'edit=0' in tabbed.url
    expect(tabbed.locator('[name="name"]')).to_have_value('Unsaved popup name')
    expect(tabbed.locator('[name="open_after"]')).to_have_value('27')
    tabbed.locator('#tickloom-popup-preset-name').fill(preset_name.upper())
    tabbed.locator('#tickloom-popup-save-preset').click()
    expect(status).to_have_text('A preset with this name already exists.')
    tabbed.reload()
    tabbed.wait_for_function(f'window.tinymce?.get("{editor_selector}")?.initialized')
    tabbed.locator('#tickloom-popup-preset').select_option(label=preset_name)
    tabbed.locator('[name="name"]').fill('Different popup name')
    tabbed.locator('[name="open_after"]').fill('38')
    tabbed.locator('#tickloom-popup-apply-preset').click()
    expect(status).to_have_text('Preset applied.')
    expect(tabbed.locator('[name="name"]')).to_have_value('Different popup name')
    expect(tabbed.locator('[name="open_after"]')).to_have_value('38')
    expect(tabbed.locator('[name="background"]')).to_have_value('#fedca0')
    visual_content = tabbed.evaluate(f'tinymce.get("{editor_selector}").getContent()')
    assert all(value in visual_content for value in ('Offer preview', 'Preset media', 'synthetic-popup-media', '/shop/'))
    assert 'tickloom_timer' not in visual_content
    tabbed.once('dialog', lambda dialog: dialog.accept())
    tabbed.locator('#tickloom-popup-remove-preset').click()
    expect(status).to_have_text('Preset removed.')
    expect(tabbed.locator('#tickloom-popup-preset option')).to_have_count(1)
    assert 'edit=0' in tabbed.url
    editor_help_link.click()
    expect(tabbed).to_have_url(help_url)
    expect(editor_nav.get_by_role('link', name='Troubleshooting')).to_have_attribute('aria-current', 'page')
    tabbed.close()
    check(True, 'Editor tabs support the keyboard and preserve the independent companion sidebar')
    check(True, 'Named presets read and restore TinyMCE content, preserve unsaved campaign controls, and reject duplicates and invalid nonces')

    help_context = browser.new_context(java_script_enabled=False, storage_state=admin.context.storage_state())
    help_page = help_context.new_page()
    help_page.goto(base + '/wp-admin/admin.php?page=' + slug)
    help_nav = help_page.get_by_role('navigation', name=section_name)
    expect(help_nav.get_by_role('link', name='Popups')).to_have_attribute('aria-current', 'page')
    help_nav.get_by_role('link', name='Settings').click()
    expect(help_nav.get_by_role('link', name='Settings')).to_have_attribute('aria-current', 'page')
    settings_help_link = help_nav.get_by_role('link', name='Troubleshooting')
    expect(settings_help_link).to_be_visible()
    expect(settings_help_link).to_have_attribute('href', help_url)
    # On some core admin layouts the visible Settings tab link fails pointer hit testing with JS disabled.
    # The editor click above tests pointer navigation; here follow the real server-rendered URL without JS.
    help_page.goto(settings_help_link.get_attribute('href'))
    expect(help_page).to_have_url(help_url)
    expect(help_nav.get_by_role('link', name='Troubleshooting')).to_have_attribute('aria-current', 'page')
    expect(help_page.locator('#adminmenu').get_by_role('link', name='Troubleshooting')).to_be_visible()
    expect(help_page.get_by_role('heading', name='Troubleshooting', exact=True)).to_be_visible()
    guide = help_page.locator('.tickloom-popup-help')
    for heading in ('Start here', 'Server and WordPress', 'WP Rocket, FlyingPress and LiteSpeed Cache', 'Cloudflare'):
        expect(guide.get_by_role('heading', name=heading, exact=True)).to_be_visible()
    for action in ('resolve', 'subscribe', 'measure'):
        real_format = wp('eval', f'echo rest_url("tickloom-popups/v1/popups/123/{action}");')
        expect(guide.get_by_text(real_format, exact=True)).to_be_visible()
    expect(guide.locator('form, button, script')).to_have_count(0)
    help_context.close()
    check(True, 'Troubleshooting is linked from all popup screens, works without JavaScript and uses the installed REST URL format')
    reviewer = browser.new_context(java_script_enabled=False)
    review_page = reviewer.new_page()
    review_page.goto(base + '/wp-login.php')
    review_page.locator('#user_login').fill(auth['username'])
    review_page.locator('#user_pass').fill(auth['password'])
    review_page.locator('#wp-submit').press('Enter')
    review_page.wait_for_url('**/wp-admin/**')
    review_screen = base + '/wp-admin/admin.php?page=' + slug
    review_key = 'tickloom_popups_review_prompt_v2'
    review_name = 'Tickloom Popups'
    review_page.goto(base + '/wp-admin/options-general.php')
    expect(review_page.locator('[data-tickloom-review-card], #tickloom-review-links')).to_have_count(0)
    review_page.goto(review_screen)
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    expect(review_page.locator('#tickloom-review-links')).to_be_visible()
    review_page.goto(review_screen + '&edit=0')
    live_popup = review_page.locator('#tickloom-popup-editor')
    live_popup.get_by_label('Popup name').fill('Review specimen')
    live_popup.locator('textarea[name="message_html"]').evaluate("field => { field.value = '<p>Synthetic popup offer</p>'; }")
    live_popup.get_by_role('button', name='Save popup', exact=True).press('Enter')
    review_page.wait_for_url('**&saved=1')
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    review_post = int(parse_qs(urlsplit(review_page.url).query)['edit'][0])
    review_user = '--user=' + auth['username']
    assert wp(review_user, 'eval', f'echo (int) (get_user_option("{review_key}")["candidate"] ?? 0);') == str(review_post)
    review_page.goto(review_screen)
    expect(review_page.locator('[data-tickloom-review-card]')).to_have_count(0)
    wp(review_user, 'eval', f'if (empty(get_user_option("{review_key}")["used_at"])) {{ WP_CLI::error("A return after publication must qualify"); }} '
       f'update_user_option(get_current_user_id(), "{review_key}", ["used_at" => time()-7*DAY_IN_SECONDS]);')
    review_page.reload()
    prompt = review_page.get_by_role('region', name=f'Have you used {review_name} on your site?')
    expect(prompt).to_be_visible()
    expect(prompt.get_by_role('button', name='Remind me later')).to_be_visible()
    expect(prompt.locator('.tickloom-review-stars')).to_have_count(0)
    prompt.get_by_role('button', name='Already reviewed').press('Enter')
    expect(review_page.locator('#tickloom-review-links').get_by_role('status')).to_have_text('Review preference saved.')
    review_page.goto(review_screen)
    expect(prompt).to_have_count(0)
    reviewer.close()
    wp('post', 'delete', str(review_post), '--force')
    check(True, 'The review card is limited to ready campaigns and their main screen, with a seven-day wait and native confirmation')
    admin.goto(base + '/wp-admin/admin.php?page=' + slug)
    admin.get_by_role('link', name='Add popup').click()
    editor = admin.locator('#tickloom-popup-editor')
    expect(editor.locator('select[name="status"]')).to_have_count(0)
    pause_popup = editor.get_by_label('Pause this popup')
    expect(pause_popup).not_to_be_checked()
    pause_popup.check()
    fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    action = editor.get_attribute('action')
    for removed in ('kind', 'public_heading', 'media_id', 'coupon_code', 'cta_label', 'cta_url', 'new_tab', 'preset'):
        expect(editor.locator(f'[name="{removed}"]')).to_have_count(0)
    expect(editor.get_by_label('Popup name')).to_be_visible()
    expect(editor.get_by_role('button', name='Add image')).to_have_count(0)
    expect(editor.get_by_role('heading', name='Appearance')).to_be_visible()
    hex_field = editor.locator('[name="background"]')
    picker = editor.locator('[data-tickloom-color]:has(input[name="background"]) input[type="color"]')
    hex_field.fill('abc')
    expect(picker).to_have_value('#aabbcc')
    picker.fill('#123456')
    expect(hex_field).to_have_value('#123456')
    size_mode = editor.get_by_label('Size mode')
    expect(editor.get_by_label('Width (px)', exact=True)).to_be_hidden()
    size_mode.select_option('fixed')
    expect(editor.get_by_label('Width (px)', exact=True)).to_be_visible()
    size_mode.select_option('auto')
    check(True, 'The editor uses the lightbox fields and synchronizes the HEX input, picker and size controls')
    close_settings = editor.get_by_role('group', name='Close button', exact=True)
    for label in ('Close button background HEX', 'Close button text color HEX',
                  'Close button border color HEX', 'Close button background opacity (%)', 'Close button border width (px)'):
        expect(close_settings.get_by_label(label, exact=True)).to_be_visible()
    check(True, 'All close button color, opacity and border controls are grouped with its settings')
    message_html = ('<h2>Łódź offer</h2><p>Świetna <strong>oferta</strong> <a href="/terms/">Terms</a>. [synthetic_text]</p>'
                    f'<p><img class="wp-image-{image_id}"></p>')
    fields.update(name='PRIVATE-LÓDŹ-001', message_html=message_html, size_mode='auto', padding='24',
                  background='#123456', backdrop='#543210', backdrop_opacity='53', border='#234567',
                  close_background='#345678', close_color='#f0f1f2', close_background_opacity='40',
                  close_border_width='3', close_border_color='#789abc')
    save = admin.request.post(action, form=fields, max_redirects=0)
    assert save.status == 302, save.text()[-350:]
    popup_id = int(parse_qs(urlsplit(save.headers['location']).query)['edit'][0])
    resolve_url = endpoint(popup_id)
    visitor = browser.new_context(viewport={'width': 320, 'height': 700})
    check(api(visitor, resolve_url).json()['state'] == 'unavailable', 'A new popup saved with Pause checked is unavailable anonymously')
    check(visitor.request.get(resolve_url).status == 400 and api(visitor, resolve_url, 'bad').status == 400, 'The resolver requires the exact token format')

    admin.goto(save.headers['location'])
    expect(pause_popup).to_be_checked()
    expect(close_settings.get_by_label('Close button background opacity (%)')).to_have_value('40')
    expect(close_settings.get_by_label('Close button border width (px)')).to_have_value('3')
    expect(close_settings.get_by_label('Close button border color HEX')).to_have_value('#789abc')
    fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    action = editor.get_attribute('action')
    preview_url = base + '/wp-admin/admin-post.php'
    forbidden = browser.new_page()
    login(forbidden, read_user, password)
    check(forbidden.request.get(help_url, max_redirects=0).status == 403,
          'Troubleshooting uses the popup administration capability')
    unauthorized = forbidden.request.post(preview_url, form=dict(fields, action='tickloom_popups_preview'), max_redirects=0)
    check(unauthorized.status == 403, 'A logged-in subscriber cannot preview private content even when given an editor nonce')
    check(forbidden.request.post(action, form=dict(fields, paused=''), max_redirects=0).status == 403,
          'A logged-in subscriber cannot publish using the editor form')
    check(admin.request.post(preview_url, form=dict(fields, action='tickloom_popups_preview', _wpnonce='')).status == 403, 'The preview requires its nonce')
    check(admin.request.post(action, form=dict(fields, _wpnonce='')).status == 403, 'The editor rejects a missing nonce')
    forbidden.close()

    bad = admin.request.post(action, form=dict(fields, paused='', background='wrong'), max_redirects=0)
    check(bad.status == 422 and api(visitor, resolve_url).json()['state'] == 'unavailable', 'An invalid save leaves the popup paused')
    admin.locator('#tickloom_popup_message-html').click()
    admin.locator('#tickloom_popup_message').fill('<h2>Unsaved preview offer</h2>')
    editor.get_by_label('Corner radius (px)').fill('27')
    css_editor = editor.locator('#tickloom-popup-css + .CodeMirror')
    expect(css_editor).to_be_visible()
    expect(editor.get_by_text('Custom CSS overrides the corresponding appearance settings for this popup.')).to_be_visible()
    css_editor.evaluate("(node, css) => node.CodeMirror.setValue(css)", 'border-radius: 18px;\nbackground-color: #222;')
    close_settings.get_by_label('Close button background opacity (%)').fill('0')
    close_settings.get_by_label('Close button border width (px)').fill('0')
    with admin.context.expect_page() as opened:
        admin.get_by_role('button', name='Preview unsaved popup (new tab)').click()
    preview = opened.value
    preview.get_by_role('button', name='Open preview').click()
    expect(preview.get_by_role('dialog', name='Unsaved preview offer')).to_be_visible()
    expect(preview.get_by_role('dialog')).to_have_css('border-radius', '18px')
    expect(preview.get_by_role('dialog')).to_have_css('background-color', 'rgb(34, 34, 34)')
    check(True, 'The WordPress code editor sends unsaved CSS overrides to the popup preview')
    preview_close = preview.get_by_role('dialog').get_by_role('button', name='Close')
    expect(preview_close).to_have_css('background-color', re.compile(r'^rgba\(\d+, \d+, \d+, 0\)$'))
    expect(preview_close).to_have_css('border-top-width', '0px')
    expect(preview_close).to_have_css('color', 'rgb(240, 241, 242)')
    expect(preview_close).to_have_css('opacity', '1')
    check(True, 'The preview can show a transparent close button without dimming its label or drawing a border')
    check(api(visitor, resolve_url).json()['state'] == 'unavailable', 'The authorized preview uses the unsaved form without publishing it')
    preview.close()

    safe_fields = dict(fields, paused='', message_html=message_html)
    save = admin.request.post(action, form=safe_fields, max_redirects=0)
    assert save.status == 302, save.text()[-350:]
    public_response = api(visitor, resolve_url)
    offer = public_response.json()
    check('private' in public_response.headers['cache-control'] and 'no-store' in public_response.headers['cache-control']
          and public_response.headers['x-content-type-options'] == 'nosniff', 'Resolver sends explicit no-store and nosniff headers')
    projection = offer['presentation']
    check(offer['state'] == 'active' and '<h2>Łódź offer</h2>' in projection['message']
          and '<strong>oferta</strong>' in projection['message'] and 'PRIVATE' not in public_response.text()
          and 'alt="Synthetic blue swatch"' in projection['message']
          and not {'coupon', 'ctaLabel', 'ctaUrl'} & projection.keys(),
          'Text and a Media Library image round-trip without exposing the private name or retired fields')
    check(wp('eval', 'echo !empty(((array)get_option("tickloom_popups_settings",array()))["datalayer"]) ? "on" : "off";') == 'off',
          'Analytics data layer is disabled by default')
    wp('eval', '$s=(array)get_option("tickloom_popups_settings",array()); $s["datalayer"]=true; update_option("tickloom_popups_settings",$s,false);')
    try:
        tracked = visitor.new_page()
        tracked.goto(base + f'/#tickloom-popup-{popup_id}')
        expect(tracked.get_by_role('dialog', name='Łódź offer')).to_be_visible()
        tracked.wait_for_function("window.dataLayer?.some(item => item.event === 'tickloom_popup_view')")
        tracked.get_by_role('dialog').get_by_role('button', name='Close').click()
        events = tracked.evaluate("window.dataLayer.filter(item => item.tickloom_plugin === 'popups')")
        check([item['event'] for item in events] == ['tickloom_popup_view', 'tickloom_popup_close']
              and all(item['tickloom_id'] == popup_id for item in events),
              'Opt-in dataLayer reports one opened popup and an actual close without visitor data')
        tracked.close()
    finally:
        wp('eval', '$s=(array)get_option("tickloom_popups_settings",array()); unset($s["datalayer"]); update_option("tickloom_popups_settings",$s,false);')
    old_client = visitor.request.get(resolve_url, params={'request_token': 'a' * 32}).json()['presentation']
    check(old_client['heading'] == 'Popup' and old_client['coupon'] == old_client['ctaLabel'] == ''
          and old_client['message'] == projection['message'], 'Old cached clients receive compatible lightbox content without retired UI')
    check(admin.request.post(action, form=safe_fields, max_redirects=0).status == 422, 'The real editor rejects a stale revision')
    message = '<p><a href="/terms/">Terms</a>' + 'x' * 9966 + '</p>'
    assert len(message) <= 10000
    oversized = dict(safe_fields, revision=str(offer['revision']), message_html=message)
    refused = admin.request.post(action, form=oversized, max_redirects=0)
    current_offer = api(visitor, resolve_url).json()
    check(refused.status == 422 and current_offer['presentation'] == projection and current_offer['revision'] == offer['revision'],
          'A message that exceeds the limit after URL expansion is rejected without changing the saved offer')
    admin.goto(save.headers['location'])
    expect(editor.locator('[name="background"]')).to_have_value('#123456')
    expect(editor.get_by_label('Padding (px)')).to_have_value('24')
    uploader = browser.new_page(viewport={'width': 1280, 'height': 850})
    uploader.add_init_script("if (!location.hash && new URLSearchParams(location.search).get('page') === 'tickloom-popups') history.replaceState(null, '', location.href + '#tickloom-all');")
    login(uploader, auth['username'], auth['password'])
    uploader.goto(base + '/wp-admin/admin.php?page=' + slug + '&edit=0')
    expect(uploader.locator('#wp-tickloom_popup_message-media-buttons')).to_have_count(0)
    visual_button = uploader.locator('#wp-tickloom_popup_message-editor-container .mce-toolbar').get_by_role('button', name='Add image')
    code_button = uploader.locator('#qt_tickloom_popup_message_toolbar').get_by_role('button', name='Add image')
    expect(visual_button).to_be_visible()
    expect(code_button).to_be_hidden()

    def choose_popup_image():
        uploader.get_by_role('tab', name='Media Library').click()
        item = uploader.locator(f'.attachment[data-id="{image_id}"]')
        if item.get_attribute('aria-checked') != 'true':
            item.click()
        uploader.get_by_role('button', name='Insert image', exact=True).click()

    uploader.evaluate("""() => {
        const content = tinymce.get('tickloom_popup_message');
        content.focus();
        content.setContent('<p>Before after</p>');
        content.selection.setCursorLocation(content.getBody().firstChild.firstChild, 7);
    }""")
    visual_button.click()
    choose_popup_image()
    editor_image = uploader.frame_locator('#tickloom_popup_message_ifr').locator(f'img.wp-image-{image_id}')
    expect(editor_image).to_be_visible()
    check(editor_image.evaluate("img => img.previousSibling.textContent.trim() === 'Before' && img.nextSibling.textContent.trim() === 'after'"),
          'The Visual formatting toolbar inserts an image at the caret')

    uploader.locator('#tickloom_popup_message-html').click()
    expect(code_button).to_be_visible()
    expect(visual_button).to_be_hidden()
    code_content = uploader.locator('#tickloom_popup_message')
    code_content.fill('Before after')
    code_content.evaluate('textarea => textarea.setSelectionRange(7, 7)')
    code_button.click()
    choose_popup_image()
    expect(code_content).to_have_value(re.compile(r'^Before <img[^>]*>after$'))
    code_image = code_content.input_value().removeprefix('Before ').removesuffix('after')
    check(f'wp-image-{image_id}' in code_image, 'The Code formatting toolbar inserts an image at the caret')
    code_content.fill(code_image)
    uploader.locator('#tickloom_popup_message-tmce').click()
    expect(editor_image).to_be_visible()
    uploader.get_by_label('Popup name').fill('Image-only fixture')
    expect(uploader.get_by_label('Pause this popup')).not_to_be_checked()
    uploader.get_by_role('button', name='Save popup').click()
    expect(uploader.get_by_text('Popup saved.', exact=True)).to_be_visible()
    expect(uploader.get_by_label('Pause this popup')).not_to_be_checked()
    image_popup_id = int(parse_qs(urlsplit(uploader.url).query)['edit'][0])
    image_only = visitor.new_page()
    image_only.set_viewport_size({'width': 1280, 'height': 720})
    image_only.goto(base + f'/#tickloom-popup-{image_popup_id}')
    expect(image_only.get_by_role('dialog', name='Popup').get_by_role('img', name='Synthetic blue swatch')).to_be_visible()
    check(True, 'Save popup activates a new image-only lightbox with the default unchecked pause')
    image_only.close()
    uploader.close()

    carrier = record_page('Offer destination', '\n'.join((
        f'<!-- wp:tickloom/popup-button {json.dumps({"popupId": str(popup_id), "label": "Block offer", "fallbackUrl": "/"})} /-->',
        f'[tickloom_popup_button id="{popup_id}" label="Shortcode offer" fallback_url="/"]',
        f'<!-- wp:html --><p><a href="/" data-tickloom-popup="{popup_id}">Existing offer link</a></p><!-- /wp:html -->',
        f'<!-- wp:html --><p><a href="#tickloom-popup-{popup_id}">Fragment offer link</a></p><!-- /wp:html -->',
    )))
    destination = post_url(carrier)
    outside_id = record_page('Outside loader scope', 'Public fallback page')
    outside = post_url(outside_id)
    page = visitor.new_page()
    resolver_calls = []
    page.on('request', lambda request: resolver_calls.append(request) if 'resolve' in request.url and slug in request.url else None)
    response = page.goto(destination)
    html = response.text()
    expect(page.get_by_role('link', name='Block offer')).to_be_visible()
    expect(page.get_by_role('link', name='Shortcode offer')).to_be_visible()
    expect(page.get_by_role('link', name='Existing offer link')).to_be_visible()
    check(count_scripts(html) == 2 and 'Świetna' not in html and 'PRIVATE-LÓDŹ-001' not in html and not resolver_calls,
          'Block, shortcode and existing links emit a lightweight loader without public data or idle resolver requests')
    page.evaluate('''() => {
        let captured = null;
        const listener = event => { captured = event.defaultPrevented; event.preventDefault(); };
        document.addEventListener('click', listener, { once: true });
        document.querySelector('[data-tickloom-popup]').dispatchEvent(new MouseEvent('click', {
            bubbles: true, cancelable: true, button: 0, ctrlKey: true
        }));
        window.fixtureModified = captured;
    }''')
    check(page.evaluate('window.fixtureModified === false') and not resolver_calls, 'Modified clicks keep the browser link behavior')
    trigger = page.get_by_role('link', name='Block offer')
    trigger.focus()
    trigger.press('Enter')
    dialog = page.get_by_role('dialog', name='Łódź offer')
    expect(dialog).to_be_visible()
    expect(dialog.get_by_role('heading', name='Łódź offer')).to_be_focused()
    page.keyboard.press('Shift+Tab')
    expect(dialog.get_by_role('button', name='Close')).to_be_focused()
    page.keyboard.press('Tab')
    check(dialog.evaluate('node => node.contains(document.activeElement) || document.activeElement === document.body'),
          'Keyboard movement in the native modal does not focus underlying links')
    check(len(resolver_calls) == 1 and 'cookie' not in resolver_calls[0].all_headers() and 'referer' not in resolver_calls[0].all_headers(),
          'One explicit activation resolves the popup without cookies or a referrer')
    check(dialog.locator('img').get_attribute('alt') == 'Synthetic blue swatch'
          and dialog.get_by_role('link', name='Terms').get_attribute('href') == base + '/terms/',
          'The image and the editor link render inside the dialog')
    expect(dialog.locator('img')).to_have_js_property('complete', True)
    check(dialog.locator('img').evaluate('image => image.naturalWidth === 400'), 'The original library image loads correctly')
    page.set_viewport_size({'width': 1280, 'height': 720})
    check(dialog.evaluate('node => Math.round(node.getBoundingClientRect().width) === 450'),
          'Auto sizing uses the 400 px image plus two 24 px padding edges and a 1 px border')
    check(dialog.locator('.tickloom-popup-controls').bounding_box()['height'] >= 44,
          'The close control has its own row when an image is accompanied by text')
    check(dialog.evaluate('''node => {
        const color = (element, prop, pseudo) => getComputedStyle(element, pseudo)[prop];
        const close = node.querySelector('.tickloom-popup-close');
        return color(node, 'backgroundColor') === 'rgb(18, 52, 86)'
            && color(node, 'borderTopColor') === 'rgb(35, 69, 103)'
            && color(node, 'backgroundColor', '::backdrop') === 'rgb(84, 50, 16)'
            && color(node, 'opacity', '::backdrop') === '0.53'
            && color(close, 'backgroundColor') === 'rgba(52, 86, 120, 0.4)'
            && color(close, 'color') === 'rgb(240, 241, 242)'
            && color(close, 'opacity') === '1'
            && color(close, 'borderTopWidth') === '3px'
            && color(close, 'borderTopColor') === 'rgb(120, 154, 188)';
    }'''), 'Stored HEX values and opacity are applied to the live dialog, backdrop, border and close button')
    for width in (320, 768, 1280):
        page.set_viewport_size({'width': width, 'height': 650})
        page.evaluate("document.documentElement.dir='rtl'")
        check(dialog.evaluate('(node) => node.scrollWidth <= node.clientWidth + 1 && node.getBoundingClientRect().width <= innerWidth'),
              f'The RTL dialog fits at {width} CSS pixels')
    page.keyboard.press('Escape')
    expect(dialog).to_have_count(0)
    expect(trigger).to_be_focused()
    check(True, 'Escape closes the modal and restores the trigger focus')
    page.get_by_role('link', name='Existing offer link').click()
    expect(dialog).to_be_visible()
    dialog.get_by_role('button', name='Close').click()
    expect(dialog).to_have_count(0)
    check(len(resolver_calls) == 2, 'A data attribute trigger works and reopening checks the current state')
    fragment_link = page.get_by_role('link', name='Fragment offer link')
    for _ in range(2):
        fragment_link.click()
        expect(dialog).to_be_visible()
        dialog.get_by_role('button', name='Close').click()
        expect(dialog).to_have_count(0)
    expect(fragment_link).to_be_focused()
    check(len(resolver_calls) == 4, 'Clicking an unchanged fragment reopens the popup and restores the link focus')

    fallback = browser.new_context(java_script_enabled=False).new_page()
    fallback.goto(destination)
    fallback.get_by_role('link', name='Shortcode offer').click()
    fallback.wait_for_url(base + '/')
    check(fallback.get_by_role('dialog').count() == 0, 'A genuine fallback link works without JavaScript')
    fallback.context.close()

    blocked = visitor.new_page()
    blocked.add_init_script('HTMLDialogElement.prototype.showModal = undefined;')
    blocked.goto(destination)
    blocked.get_by_role('link', name='Block offer').click()
    blocked.wait_for_url(base + '/')
    check(blocked.locator('.tickloom-popup-dialog').count() == 0, 'Missing dialog support keeps real navigation')
    blocked.close()

    deep = visitor.new_page()
    deep.goto(destination + f'#tickloom-popup-{popup_id}')
    expect(deep.get_by_role('dialog', name='Łódź offer')).to_be_visible()
    deep.keyboard.press('Escape')
    deep.evaluate("dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))")
    expect(deep.locator('dialog[open]')).to_have_count(0)
    check(True, 'The fragment opens once and a restored page does not reopen a dismissed popup')
    deep.close()

    lifecycle = visitor.new_page()
    lifecycle.goto(destination)
    lifecycle.get_by_role('link', name='Block offer').click()
    expect(lifecycle.get_by_role('dialog', name='Łódź offer')).to_be_visible()
    lifecycle.evaluate("""() => {
        Object.defineProperty(document, 'hidden', { value: true, configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    }""")
    expect(lifecycle.get_by_role('dialog', name='Loading popup…')).to_be_visible()
    check(lifecycle.get_by_text('ŁÓDŹ-25', exact=True).count() == 0, 'A hidden tab removes the active presentation')
    with lifecycle.expect_response(lambda reply: '/resolve' in reply.url or 'resolve' in reply.url and 'rest_route' in reply.url):
        lifecycle.evaluate("""() => {
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        }""")
    expect(lifecycle.get_by_role('dialog', name='Łódź offer')).to_be_visible()
    lifecycle.evaluate("dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))")
    expect(lifecycle.locator('dialog[open]')).to_have_count(0)
    check(True, 'Returning to an open dialog checks the offer again and pagehide closes it')
    lifecycle.close()

    stale = visitor.new_page()
    stale.route(resolve_glob, lambda route: route.fulfill(json=dict(offer, requestToken='c' * 32)))
    stale.goto(destination)
    stale.get_by_role('link', name='Shortcode offer').click()
    expect(stale.get_by_role('button', name='Try again')).to_be_visible()
    check(stale.get_by_text('Łódź offer', exact=True).count() == 0, 'A stale response with the wrong token never renders popup content')
    stale.close()

    held = visitor.new_page()
    pending = []
    held.route(resolve_glob, lambda route: pending.append(route))
    held.goto(destination)
    held.get_by_role('link', name='Block offer').click()
    expect(held.get_by_role('status').filter(has_text='Loading popup…')).to_be_visible()
    expect(held.locator('dialog[open]')).to_have_count(0)
    held.keyboard.press('Escape')
    if pending:
        request = pending[0]
        token = parse_qs(urlsplit(request.request.url).query)['request_token'][0]
        try:
            request.fulfill(json=dict(offer, requestToken=token))
        except Error:
            # Aborting may already have torn down the intercepted request.
            pass
    expect(held.locator('dialog[open]')).to_have_count(0)
    check(True, 'Escape cancels an initial lookup and a late response cannot open a dialog')
    held.close()

    second_popup = int(wp('eval', r"echo \Tickloom\Popups\Repository::save(0,0,'Second fixture','publish',['message_html'=>'<h2>Second fixture offer</h2>']);"))
    switched = visitor.new_page()
    first_request = []

    def switch_resolution(route):
        path = parse_qs(urlsplit(route.request.url).query).get('rest_route', [urlsplit(route.request.url).path])[0]
        if f'/popups/{popup_id}/resolve' in path:
            first_request.append(route)
        else:
            route.continue_()

    switched.route(resolve_glob, switch_resolution)
    switched.goto(destination)
    switched.get_by_role('link', name='Block offer').click()
    expect(switched.get_by_role('status').filter(has_text='Loading popup…')).to_be_visible()
    switched.evaluate('id => { location.hash = "tickloom-popup-" + id; }', second_popup)
    expect(switched.get_by_role('dialog', name='Second fixture offer')).to_be_visible()
    if first_request:
        request = first_request[0]
        token = parse_qs(urlsplit(request.request.url).query)['request_token'][0]
        try:
            request.fulfill(json=dict(offer, requestToken=token))
        except Error:
            pass
    expect(switched.get_by_role('dialog', name='Second fixture offer')).to_be_visible()
    check(switched.get_by_text('ŁÓDŹ-25', exact=True).count() == 0, 'Switching popup IDs cannot show the superseded offer')
    switched.close()

    expires = visitor.new_page()

    def short_response(route):
        token = parse_qs(urlsplit(route.request.url).query)['request_token'][0]
        route.fulfill(json=dict(offer, requestToken=token, serverNow=200000, validUntil=200003))

    expires.route(resolve_glob, short_response)
    expires.goto(destination)
    expires.get_by_role('link', name='Block offer').click()
    expect(expires.get_by_role('dialog', name='Łódź offer')).to_be_visible()
    expect(expires.get_by_role('dialog', name='This popup is currently unavailable.')).to_be_visible(timeout=5000)
    check(expires.get_by_text('Łódź offer', exact=True).count() == 0 and expires.get_by_role('button', name='Close').is_visible(),
          'Expiry removes the offer and action without closing the dialog')
    expires.close()

    delayed = visitor.new_page()

    def delayed_countdown(route):
        token = parse_qs(urlsplit(route.request.url).query)['request_token'][0]
        time.sleep(1.2)
        route.fulfill(json=dict(offer, requestToken=token, serverNow=200000, validUntil=200060,
                                serverNowMs=200000000, countdownEndsAt=200001000))

    delayed.route(resolve_glob, delayed_countdown)
    delayed.goto(destination)
    with delayed.expect_response(resolve_glob):
        delayed.get_by_role('link', name='Block offer').click()
    expect(delayed.locator('.tickloom-popup-progress')).to_be_hidden()
    expect(delayed.locator('dialog[open]')).to_have_count(0)
    check(True, 'A response delivered after the linked deadline cannot reopen an expired offer')
    delayed.close()

    page.bring_to_front()
    for _ in range(10):
        measurement = page.evaluate('''() => {
            const trigger = document.querySelector('[data-tickloom-popup]');
            const start = performance.now();
            trigger.click();
            if (document.querySelector('.tickloom-popup-progress')?.hidden !== false) return null;
            const loading = performance.now() - start;
            return new Promise(resolve => {
                const observer = new MutationObserver(() => {
                    const heading = document.querySelector('dialog[open] .tickloom-popup-message h2');
                    if (heading?.textContent !== 'Łódź offer') return;
                    observer.disconnect();
                    clearTimeout(timeout);
                    resolve({loading, offer: performance.now() - start});
                });
                observer.observe(document.querySelector('dialog'), {attributes:true, childList:true, characterData:true, subtree:true});
                const timeout = setTimeout(() => { observer.disconnect(); resolve(null); }, 8000);
            });
        }''')
        assert measurement, 'The fixture opener did not get an offer'
        timings.append(measurement)
        page.get_by_role('button', name='Close').click()
    check(page.locator('.tickloom-popup-dialog').count() == 1 and not page.locator('dialog[open]').count(),
          'Ten repeat openings reuse a single dialog')

    admin.get_by_role('link', name='Back to popups').click()
    admin.get_by_role('link', name='Add popup').click()
    fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    action = editor.get_attribute('action')
    fields.update(name='Targeted popup', message_html='<h2>Targeted offer</h2>', close_label='Dismiss offer',
                  size_mode='fixed', width='520', height='280', padding='0',
                  custom_css='background-color: #345;\nborder-radius: 18px;\npadding-inline: 8px;',
                  close_x='left', close_y='bottom', backdrop_effect='blur', backdrop_blur='11',
                  device_tablet='1', device_desktop='1', include_rules=f'{carrier}\n{outside_id}',
                  exclude_rules=str(outside_id))
    fields.pop('device_mobile')
    created = admin.request.post(action, form=fields, max_redirects=0)
    assert created.status == 302, 'The real popup editor did not save its display rules'
    targeted_id = int(parse_qs(urlsplit(created.headers['location']).query)['edit'][0])
    target_hash = f'#tickloom-popup-{targeted_id}'
    targeted = visitor.new_page()
    for location, width in ((destination, 767), (outside, 1024)):
        targeted.set_viewport_size({'width': width, 'height': 750})
        with targeted.expect_response(resolve_glob) as reply:
            targeted.goto(location + target_hash)
        assert reply.value.json().get('dismiss') is True
        expect(targeted.locator('.tickloom-popup-progress')).to_be_hidden()
        expect(targeted.locator('dialog[open]')).to_have_count(0)
    check(True, 'The actual post context and viewport suppress a popup before a dialog opens')
    targeted.set_viewport_size({'width': 768, 'height': 750})
    targeted.goto(destination + target_hash)
    expect(targeted.get_by_role('button', name='Dismiss offer')).to_be_visible()
    check(targeted.get_by_role('dialog').evaluate('''node => {
        const { width, height } = node.getBoundingClientRect();
        const padding = getComputedStyle(node.querySelector('.tickloom-popup-body'));
        return width === 520 && height === 280 && padding.paddingBlockStart === '0px';
    }'''), 'Custom width, height and padding apply at the exact pixel dimensions')
    expect(targeted.get_by_role('dialog')).to_have_css('background-color', 'rgb(51, 68, 85)')
    expect(targeted.get_by_role('dialog')).to_have_css('border-radius', '18px')
    expect(targeted.locator('.tickloom-popup-body')).to_have_css('padding-inline-start', '8px')
    check(True, 'Saved custom CSS overrides background, radius and padding on the public popup')
    check(targeted.get_by_role('dialog').evaluate("""node => {
        const dialog = node.getBoundingClientRect();
        const close = node.querySelector('.tickloom-popup-close').getBoundingClientRect();
        const backdrop = getComputedStyle(node, '::backdrop');
        return close.left - dialog.left < 25 && dialog.bottom - close.bottom < 25
            && (backdrop.backdropFilter || backdrop.webkitBackdropFilter) === 'blur(11px)';
    }"""), 'The popup applies bottom-left close placement and a blurred backdrop')
    targeted.set_viewport_size({'width': 767, 'height': 750})
    expect(targeted.locator('dialog[open]')).to_have_count(0)
    check(True, 'A custom close label is visible and a resize into an excluded viewport closes the popup')
    admin.goto(created.headers['location'])
    expect(editor.get_by_label('Backdrop effect')).to_have_value('blur')
    expect(editor.get_by_label('Backdrop blur (px)')).to_have_value('11')
    expect(editor.get_by_label('Backdrop color HEX')).to_be_hidden()
    fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    action = editor.get_attribute('action')
    saved_target = admin.request.post(action, form=dict(fields, hide_close='1', close_after='2', custom_css=''), max_redirects=0)
    assert saved_target.status == 302
    targeted.set_viewport_size({'width': 1024, 'height': 750})
    for method in ('escape', 'backdrop', 'delay'):
        targeted.goto(destination)
        targeted.goto(destination + target_hash)
        expect(targeted.get_by_role('dialog', name='Targeted offer')).to_be_visible()
        expect(targeted.get_by_role('dialog')).to_have_css('background-color', 'rgb(255, 255, 255)')
        expect(targeted.get_by_role('button', name='Dismiss offer')).to_have_count(0)
        if method == 'escape':
            targeted.keyboard.press('Escape')
        elif method == 'backdrop':
            targeted.mouse.click(1, 1)
        expect(targeted.locator('dialog[open]')).to_have_count(0, timeout=4500)
    check(True, 'A hidden button leaves Escape, backdrop and the configured automatic closing available')
    targeted.close()

    wp('option', 'update', 'tickloom_popups_settings', json.dumps({'scope': 'selected', 'ids': [carrier], 'cleanup': False}), '--format=json')
    legacy_scope_id = int(wp('eval', r'''
        $id = \Tickloom\Popups\Repository::save(0, 0, 'Legacy global scope', 'publish', ['message_html'=>'<h2>Old global scope</h2>']);
        $config = get_post_meta($id, '_tickloom_popups_config', true);
        unset($config['targeting']['legacy_page_ids'], $config['scroll_after'], $config['border_radius']);
        update_post_meta($id, '_tickloom_popups_config', $config);
        echo $id;
    '''))
    legacy_hash = f'#tickloom-popup-{legacy_scope_id}'
    legacy_page = visitor.new_page()
    legacy_page.goto(destination + legacy_hash)
    expect(legacy_page.get_by_role('dialog', name='Old global scope')).to_have_css('border-radius', '12px')
    with legacy_page.expect_response(resolve_glob) as reply:
        legacy_page.goto(outside + legacy_hash)
    assert reply.value.json().get('dismiss') is True
    settings_admin = browser.new_page()
    login(settings_admin, auth['username'], auth['password'])
    settings_admin.goto(base + f'/wp-admin/admin.php?page={slug}-settings')
    expect(settings_admin.get_by_text('Set display rules in each popup editor.')).to_be_visible()
    expect(settings_admin.locator('[name="scope"], [name="ids"]')).to_have_count(0)
    settings_form = settings_admin.locator('form:has(input[name="action"][value="tickloom_popups_settings"])')
    stale_settings = settings_form.evaluate('form => Object.fromEntries(new FormData(form))')
    settings_admin.get_by_role('checkbox', name='Push popup views, link clicks, closes and successful subscriptions to dataLayer').check()
    settings_admin.get_by_role('button', name='Save Changes').click()
    assert json.loads(wp('option', 'get', 'tickloom_popups_settings', '--format=json'))['ids'] == [carrier]
    stale_reply = settings_admin.request.post(base + '/wp-admin/admin-post.php', form=stale_settings, max_redirects=0)
    check(stale_reply.status == 409 and json.loads(wp('option', 'get', 'tickloom_popups_settings', '--format=json'))['datalayer'] is True,
          'A stale settings form cannot disable a newer analytics opt-in')
    settings_admin.close()
    admin.goto(base + f'/wp-admin/admin.php?page={slug}&edit={legacy_scope_id}')
    remove_legacy = editor.get_by_label('Use only the display rules above')
    expect(remove_legacy).not_to_be_checked()
    remove_legacy.check()
    legacy_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    saved_legacy = admin.request.post(editor.get_attribute('action'), form=legacy_fields, max_redirects=0)
    assert saved_legacy.status == 302, saved_legacy.text()[-300:]
    legacy_page.goto(outside)
    legacy_page.goto(outside + legacy_hash)
    expect(legacy_page.get_by_role('dialog', name='Old global scope')).to_be_visible()
    check(True, 'Global display settings are removed and existing popup restrictions can be cleared per popup')
    legacy_page.close()
    wp('option', 'delete', 'tickloom_popups_settings')

    # Preserve the HTML while changing the real published decision.
    admin.goto(save.headers['location'])
    new_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    pause = admin.request.post(editor.get_attribute('action'), form=dict(new_fields, paused='1'), max_redirects=0)
    assert pause.status == 302, pause.text()[-300:]
    cached = visitor.new_page()
    cached.route(destination, lambda route: route.fulfill(content_type='text/html', body=html))
    cached.goto(destination)
    cached.get_by_role('link', name='Block offer').click()
    expect(cached.get_by_role('dialog', name='This popup is currently unavailable.')).to_be_visible()
    check(True, 'An already cached trigger respects a later real pause')
    cached.close()
    admin.goto(pause.headers['location'])
    new_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    new_fields['paused'] = ''
    resume = admin.request.post(editor.get_attribute('action'), form=new_fields, max_redirects=0)
    assert resume.status == 302, resume.text()[-300:]

    companions = []
    clock_archive = lab / 'tickloom-countdown-timers.zip'
    if clock_archive.is_file():
        wp('plugin', 'install', '/opt/popups-lab/tickloom-countdown-timers.zip', '--activate')
        wp('eval', '''$c=Email_Countdown_Timer_Config::normalize(['deadline'=>'2035-12-31T23:59:59','tz'=>'UTC','alt'=>'Adjacent fixture countdown','bg'=>'#f6dce1']);
                      update_option('easy_countdown_timers',['popups-fixture-clock'=>$c],false);''')
        clock = record_page('Adjacent countdown', '[tickloom_timer id="popups-fixture-clock"]\n\n' +
                            f'[tickloom_popup_button id="{popup_id}" label="Offer by timer" fallback_url="/"]')
        page.goto(post_url(clock))
        expect(page.get_by_alt_text('Adjacent fixture countdown')).to_be_visible()
        page.get_by_role('link', name='Offer by timer').click()
        expect(page.get_by_role('dialog', name='Łódź offer')).to_be_visible()
        page.keyboard.press('Escape')
        companions.append({'plugin': 'Tickloom Countdown Timers', 'version': wp('plugin','get','tickloom-countdown-timers','--field=version')})
        check(True, 'A real Countdown shortcode and the popup button work side by side')
        admin.goto(base + '/wp-admin/admin.php?page=' + slug + '&edit=0')
        timer_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
        timer_fields.update(name='Timer content fixture',
                            message_html='<h2>Embedded countdown</h2><p>[tickloom_timer id="popups-fixture-clock"]</p>')
        embedded_save = admin.request.post(editor.get_attribute('action'), form=timer_fields, max_redirects=0)
        assert embedded_save.status == 302
        inline_id = int(parse_qs(urlsplit(embedded_save.headers['location']).query)['edit'][0])
        inline = visitor.new_page()
        inline.goto(destination + f'#tickloom-popup-{inline_id}')
        live_timer = inline.frame_locator('dialog[open] iframe.tickloom-popup-timer').locator('#ect-frame-canvas')
        expect(live_timer).to_be_visible()
        before = live_timer.evaluate('canvas => canvas.toDataURL()')
        deadline = time.monotonic() + 4
        while live_timer.evaluate('canvas => canvas.toDataURL()') == before and time.monotonic() < deadline:
            inline.wait_for_timeout(250)
        check(live_timer.evaluate('canvas => canvas.toDataURL()') != before,
              'A Tickloom shortcode inside the actual popup renders a ticking countdown')
        inline.close()

        reduced_browser = browser.new_context(viewport={'width': 320, 'height': 700}, reduced_motion='reduce')
        reduced_popup = reduced_browser.new_page()
        reduced_popup.goto(destination + f'#tickloom-popup-{inline_id}')
        reduced_timer = reduced_popup.frame_locator('dialog[open] iframe.tickloom-popup-timer').locator('#ect-frame-canvas')
        expect(reduced_timer).to_be_visible()
        first_reading = reduced_timer.get_attribute('data-remaining')
        expect(reduced_timer).not_to_have_attribute('data-remaining', first_reading, timeout=4500)
        next_reading = reduced_timer.get_attribute('data-remaining')
        check(int(next_reading) < int(first_reading), 'An embedded countdown keeps ticking with reduced motion enabled')
        expect(reduced_popup.locator('dialog[open] iframe.tickloom-popup-timer')).to_have_css('background-color', 'rgb(246, 220, 225)')
        expect(reduced_popup.locator('dialog[open] iframe.tickloom-popup-timer')).to_have_css('border-top-width', '0px')
        timer_body = reduced_popup.locator('dialog[open] .tickloom-popup-body')
        timer_body.focus()
        expect(timer_body).to_have_css('outline-style', 'none')
        check(True, 'The embedded timer and its focused container have no decorative outline')
        reduced_browser.close()

        admin.goto(embedded_save.headers['location'])
        admin.locator('#tickloom_popup_message-html').click()
        admin.locator('#tickloom_popup_message').fill('<h2>Timer preview</h2><p>[ecd_timer id="popups-fixture-clock"]</p>')
        clock = admin.frame_locator('[data-preview-stage] > iframe:not(.tickloom-preview-pending)').frame_locator('iframe.tickloom-popup-timer').locator('#ect-frame-canvas')
        expect(clock).to_be_visible(timeout=15000)
        expect(clock).not_to_have_attribute('data-remaining', clock.get_attribute('data-remaining'), timeout=5000)
        with admin.context.expect_page() as timer_preview:
            admin.get_by_role('button', name='Preview unsaved popup (new tab)').click()
        draft_timer = timer_preview.value
        draft_timer.get_by_role('button', name='Open preview').click()
        expect(draft_timer.frame_locator('dialog[open] iframe.tickloom-popup-timer').locator('#ect-frame-canvas')).to_be_visible()
        draft_timer.close()
        check(True, 'The authenticated preview renders the legacy Tickloom shortcode under its frame policy')

        admin.goto(saved_target.headers['location'])
        expect(admin.locator('select[name=countdown_id] option[value=popups-fixture-clock]')).to_have_count(1)
        fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
        action = editor.get_attribute('action')
        fields.pop('background_close')
        fields.pop('esc_close')
        linked = admin.request.post(action, form=dict(fields, countdown_id='popups-fixture-clock', close_after='0'), max_redirects=0)
        assert linked.status == 302
        admin.goto(linked.headers['location'])
        expect(editor.get_by_label('Background close')).not_to_be_checked()
        expect(editor.get_by_label('Esc close')).not_to_be_checked()
        wp('eval', '''$timers = get_option('easy_countdown_timers');
              $timers['popups-fixture-clock']['deadline'] = gmdate('Y-m-d\\TH:i:s', time() + 8);
              update_option('easy_countdown_timers', $timers, false);''')
        page.set_viewport_size({'width': 1280, 'height': 750})
        page.goto(destination + target_hash)
        locked_popup = page.get_by_role('dialog', name='Targeted offer')
        expect(locked_popup).to_be_visible()
        expect(locked_popup).to_have_attribute('closedby', 'none')
        expect(page.get_by_role('button', name='Dismiss offer')).to_have_count(0)
        for _ in range(3):
            page.keyboard.press('Escape')
        expect(locked_popup).to_be_visible()
        locked_popup.evaluate("""dialog => {
            dialog.removeAttribute('closedby');
            dialog.nativeCancelRequests = 0;
            dialog.addEventListener('cancel', () => dialog.nativeCancelRequests++);
        }""")
        for _ in range(3):
            page.keyboard.press('Escape')
        check(locked_popup.evaluate('dialog => dialog.nativeCancelRequests') == 0,
              'Repeated Escape is blocked before the native close request even without closedby')
        page.mouse.click(1, 1)
        expect(locked_popup).to_be_visible()
        check(True, 'A linked popup can ignore Escape and backdrop clicks until its timer expires')
        expect(page.locator('dialog[open]')).to_have_count(0, timeout=13000)
        page.goto(destination)
        with page.expect_response(resolve_glob) as reply:
            page.goto(destination + target_hash)
        assert reply.value.json().get('dismiss') is True
        expect(page.locator('dialog[open]')).to_have_count(0)
        check(True, 'Editing the real Tickloom timer closes an open popup at its deadline and blocks reopening')
        wp('plugin', 'deactivate', 'tickloom-countdown-timers')
        page.goto(destination)
        page.goto(destination + target_hash)
        expect(page.get_by_role('button', name='Dismiss offer')).to_be_visible()
        page.get_by_role('button', name='Dismiss offer').click()
        expect(page.locator('dialog[open]')).to_have_count(0)
        check(True, 'An unavailable linked timer leaves a keyboard-accessible close button')

    bars_archive = lab / 'tickloom-notification-promo-bars.zip'
    if bars_archive.is_file():
        wp('plugin', 'install', '/opt/popups-lab/tickloom-notification-promo-bars.zip', '--activate')
        bars_input = repr(destination + f'#tickloom-popup-{popup_id}')
        wp('eval', r"\Tickloom\PromoBars\Repository::save(0,0,'Popup integration','publish',['cta_label'=>'Offer from promo bar','cta_url'=>" + bars_input + "]);")
        page.goto(outside)
        page.get_by_role('link', name='Offer from promo bar').click()
        expect(page.get_by_role('dialog', name='Łódź offer')).to_be_visible()
        companions.append({'plugin': 'Tickloom Notification & Promo Bars', 'version': wp('plugin','get','tickloom-notification-promo-bars','--field=version')})
        check(True, 'A real Promo Bars CTA preserves the fragment and opens the destination popup')
        page.keyboard.press('Escape')
        page.get_by_role('link', name='Offer from promo bar').click()
        expect(page.get_by_role('dialog', name='Łódź offer')).to_be_visible()
        check(True, 'The real Promo Bars CTA reopens the popup on its destination page')
        wp('plugin', 'deactivate', 'tickloom-notification-promo-bars')
        page.keyboard.press('Escape')

    automatic_page_id = record_page('Automatic opening destination', 'Automatic opening fixture')
    automatic_url = post_url(automatic_page_id)
    admin.get_by_role('link', name='Add popup').click()
    expect(editor.get_by_role('heading', name='Opening')).to_be_visible()
    expect(editor.get_by_label('Open after (seconds)')).to_have_value('0')
    expect(editor.get_by_label('Open on exit intent')).not_to_be_checked()
    open_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    automatic_message = '<h2>Automatic opening</h2>'
    open_fields.update(name='Automatic popup fixture', message_html=automatic_message,
                       open_after='3', exit_intent='1', include_rules=str(automatic_page_id))
    automatic_save = admin.request.post(editor.get_attribute('action'), form=open_fields, max_redirects=0)
    assert automatic_save.status == 302, automatic_save.text()[-350:]
    automatic_id = int(parse_qs(urlsplit(automatic_save.headers['location']).query)['edit'][0])
    admin.goto(automatic_save.headers['location'])
    expect(editor.get_by_label('Open after (seconds)')).to_have_value('3')
    expect(editor.get_by_label('Open on exit intent')).to_be_checked()
    cached_automatic_html = visitor.request.get(automatic_url).body()
    check(b'data-automatic=""' in visitor.request.get(outside).body()
          and b'data-automatic=""' not in cached_automatic_html
          and automatic_message.encode() not in cached_automatic_html,
          'Only matching pages receive automatic hints and cached HTML contains no popup content')

    def triggered(request, source):
        return 'resolve' in request.url and parse_qs(urlsplit(request.url).query).get('trigger') == [source]

    scroll_page_id = record_page('Scroll destination', '<p>Room to scroll down this test page.</p>' * 90)
    scroll_url = post_url(scroll_page_id)
    admin.get_by_role('link', name='Add popup').click()
    scroll_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    scroll_fields.update(name='Scroll fixture', message_html='<h2>Scroll offer</h2>', scroll_after='650',
                         border_radius='33', include_rules=str(scroll_page_id))
    scroll_save = admin.request.post(editor.get_attribute('action'), form=scroll_fields, max_redirects=0)
    assert scroll_save.status == 302, scroll_save.text()[-350:]
    admin.goto(scroll_save.headers['location'])
    expect(editor.get_by_label('Open after scrolling (px)')).to_have_value('650')
    expect(editor.get_by_label('Corner radius (px)')).to_have_value('33')
    scrolling = visitor.new_page()
    scrolling.goto(scroll_url)
    scroll_requests = []
    scrolling.on('request', lambda request: scroll_requests.append(request) if triggered(request, 'scroll') else None)
    scrolling.evaluate('window.scrollTo({top: 649, behavior: "instant"})')
    scrolling.evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))')
    assert not scroll_requests
    expect(scrolling.locator('dialog[open]')).to_have_count(0)
    with scrolling.expect_request(lambda request: triggered(request, 'scroll')) as scroll_request:
        scrolling.evaluate('window.scrollTo({top: 650, behavior: "instant"})')
    assert parse_qs(urlsplit(scroll_request.value.url).query)['distance'] == ['650']
    expect(scrolling.get_by_role('dialog', name='Scroll offer')).to_have_css('border-radius', '33px')
    scrolling.keyboard.press('Escape')
    scrolling.evaluate('window.scrollTo({top: 1000, behavior: "instant"})')
    scrolling.evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))')
    expect(scrolling.locator('dialog[open]')).to_have_count(0)
    check(len(scroll_requests) == 1, 'Scrolling opens once at the saved pixel threshold with the chosen corner radius')
    scrolling.close()

    timed = visitor.new_page()
    with timed.expect_request(lambda request: triggered(request, 'delay')) as timed_request:
        timed.goto(automatic_url)
        expect(timed.get_by_role('dialog', name='Automatic opening')).to_be_visible(timeout=9000)
    query = parse_qs(urlsplit(timed_request.value.url).query)
    check(int(query['elapsed'][0]) >= 3, 'Timed opening waits for the configured seconds on mobile')
    timed.close()

    desktop_exit = visitor.new_page()
    desktop_exit.set_viewport_size({'width': 1280, 'height': 750})
    auto_requests = []
    desktop_exit.on('request', lambda request: auto_requests.append(request) if 'resolve' in request.url else None)
    desktop_exit.goto(automatic_url)
    desktop_exit.evaluate("""() => {
        for (const pointer of [
            {pointerType:'touch', clientX:250, clientY:1},
            {pointerType:'mouse', clientX:0, clientY:2},
            {pointerType:'mouse', clientX:250, clientY:1, relatedTarget:document.body},
        ]) {
            document.documentElement.dispatchEvent(new PointerEvent('pointerout', {bubbles:true, ...pointer}));
        }
    }""")
    check(not auto_requests, 'Touch, side exits and movement between elements do not trigger exit intent')
    top_exit = """() => document.documentElement.dispatchEvent(new PointerEvent('pointerout', {
        bubbles:true, pointerType:'mouse', clientX:250, clientY:1,
    }))"""
    with desktop_exit.expect_request(lambda request: triggered(request, 'exit')):
        if engine == 'chromium':
            desktop_exit.mouse.move(250, 50)
            desktop_exit.mouse.move(250, -3)
        else:
            desktop_exit.evaluate(top_exit)
    expect(desktop_exit.get_by_role('dialog', name='Automatic opening')).to_be_visible()
    desktop_exit.keyboard.press('Escape')
    desktop_exit.evaluate(top_exit)
    desktop_exit.wait_for_timeout(3200)
    check(len(auto_requests) == 1 and not desktop_exit.locator('dialog[open]').count(),
          'Exit intent wins before the timer and the popup opens automatically only once')
    desktop_exit.close()

    wp('eval', r"\Tickloom\Popups\Repository::save(" + str(automatic_id)
       + r",1,'Automatic popup fixture','publish',['paused'=>'1']);")
    stale_automatic = visitor.new_page()
    stale_automatic.route(automatic_url, lambda route: route.fulfill(content_type='text/html', body=cached_automatic_html))
    with stale_automatic.expect_response(lambda reply: triggered(reply.request, 'delay')) as auto_reply:
        stale_automatic.goto(automatic_url)
    check(auto_reply.value.json()['state'] == 'unavailable', 'Cached automatic hints still consult the latest campaign state')
    expect(stale_automatic.locator('dialog[open]')).to_have_count(0)
    expect(stale_automatic.locator('.tickloom-popup-progress')).to_be_hidden()
    stale_automatic.close()

    second_exit = int(wp('eval', r"echo \Tickloom\Popups\Repository::save(0,0,'Second exit fixture','publish',"
                         r"['exit_intent'=>'1','message_html'=>'<h2>Next exit candidate</h2>',"
                         "'targeting_controls'=>'1','include_rules'=>'" + str(automatic_page_id) + "']);"))
    wp('eval', r"\Tickloom\Popups\Repository::save(" + str(automatic_id)
       + r",2,'Automatic popup fixture','publish',['exit_intent'=>'1','open_after'=>'0','message_html'=>'<h2>First exit candidate</h2>']);")
    exit_fallback = visitor.new_page()

    def resolves_popup(request, candidate_id):
        url = urlsplit(request.url)
        path = parse_qs(url.query).get('rest_route', [url.path])[0]
        return path.endswith(f'/popups/{candidate_id}/resolve')

    def expire_first_exit(route):
        if not triggered(route.request, 'exit') or not resolves_popup(route.request, automatic_id):
            route.continue_()
            return
        response = route.fetch()
        data = response.json()
        now_ms = data['serverNow'] * 1000
        data.update(serverNowMs=now_ms, countdownEndsAt=now_ms + 1)
        time.sleep(0.1)
        route.fulfill(response=response, json=data)

    exit_fallback.route(resolve_glob, expire_first_exit)
    exit_fallback.goto(automatic_url)
    with exit_fallback.expect_request(lambda request: triggered(request, 'exit') and resolves_popup(request, second_exit)):
        exit_fallback.evaluate(top_exit)
    expect(exit_fallback.get_by_role('dialog', name='Next exit candidate')).to_be_visible()
    exit_fallback.close()
    check(True, 'An exit candidate that expires in transit falls through to the next active popup')

    legacy_id = int(wp('eval', r"echo \Tickloom\Popups\Repository::save(0,0,'Old draft fixture','draft',['message_html'=>'<h2>Old draft</h2>']);"))
    admin.goto(base + f'/wp-admin/admin.php?page={slug}&edit={legacy_id}')
    expect(pause_popup).to_be_checked()
    old_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    old_fields.pop('paused')
    old_fields.update(status='publish', background='wrong')
    old_error = admin.request.post(editor.get_attribute('action'), form=old_fields, max_redirects=0)
    pause_markup = re.search(r'<input type="checkbox" name="paused"[^>]*>', old_error.text())
    check(old_error.status == 422 and pause_markup and 'checked=' not in pause_markup.group(),
          'An invalid save from an old editor keeps its explicit request to activate the draft')
    with admin.expect_navigation(wait_until='domcontentloaded'):
        admin.get_by_role('button', name='Save popup').click()
    expect(admin.get_by_text('Popup saved.', exact=True)).to_be_visible()
    legacy_url = endpoint(legacy_id)
    check(api(visitor, legacy_url).json()['state'] == 'unavailable', 'Saving an old draft preserves its visibility through Pause')
    pause_popup.uncheck()
    with admin.expect_navigation(wait_until='domcontentloaded'):
        admin.get_by_role('button', name='Save popup').click()
    expect(admin.get_by_text('Popup saved.', exact=True)).to_be_visible()
    check(api(visitor, legacy_url).json()['state'] == 'active', 'Unchecking Pause activates an old draft with the same popup ID')

    capped_page_id = record_page('Frequency limit destination', 'Frequency limit fixture')
    capped_url = post_url(capped_page_id)
    admin.get_by_role('link', name='Add popup').click()
    expect(editor.get_by_label('Automatic display limit')).to_have_value('0')
    capped_fields = editor.evaluate('form => Object.fromEntries(new FormData(form))')
    capped_fields.update(name='Capped popup fixture', message_html='<h2>Capped popup</h2>', open_after='1',
                         view_limit='2', view_period='week', include_rules=str(capped_page_id))
    capped_save = admin.request.post(editor.get_attribute('action'), form=capped_fields, max_redirects=0)
    assert capped_save.status == 302, capped_save.text()[-350:]
    capped_id = int(parse_qs(urlsplit(capped_save.headers['location']).query)['edit'][0])
    admin.goto(capped_save.headers['location'])
    expect(editor.get_by_label('Automatic display limit')).to_have_value('2')
    expect(editor.get_by_label('Limit period')).to_have_value('week')

    capped_browser = browser.new_context()
    for _ in range(2):
        capped = capped_browser.new_page()
        capped.goto(capped_url)
        expect(capped.get_by_role('dialog', name='Capped popup')).to_be_visible(timeout=5000)
        capped.close()

    capped = capped_browser.new_page()
    with capped.expect_response(lambda reply: triggered(reply.request, 'delay')):
        capped.goto(capped_url)
    capped.wait_for_load_state('networkidle')
    expect(capped.locator('dialog[open]')).to_have_count(0)
    key = capped.evaluate("""() => 'tickloom-popups:views:' + document.getElementById('tickloom-popup-root').dataset.frequencyScope""")
    history = capped.evaluate('key => JSON.parse(localStorage.getItem(key))', key)
    check(list(history) == [str(capped_id)] and len(history[str(capped_id)]) == 2,
          'The limit persists across pages and counts only the automatic dialogs that opened')

    capped.goto(capped_url + f'#tickloom-popup-{capped_id}')
    expect(capped.get_by_role('dialog', name='Capped popup')).to_be_visible()
    check(capped.evaluate('key => JSON.parse(localStorage.getItem(key))', key) == history,
          'Manual links can open at the limit and do not spend an automatic view')
    capped.evaluate("""([key, id]) => localStorage.setItem(key,
        JSON.stringify({[id]: [Date.now() - 604801000, Date.now() - 604801000]}))""", [key, str(capped_id)])
    capped.close()
    capped = capped_browser.new_page()
    capped.goto(capped_url)
    expect(capped.get_by_role('dialog', name='Capped popup')).to_be_visible(timeout=5000)
    check(True, 'Openings older than the rolling week no longer count toward the limit')
    capped_browser.close()

    blocked_storage = browser.new_context()
    blocked_storage.add_init_script("""(() => {
        const save = Storage.prototype.setItem;
        window.frequencyWritesBlocked = 0;
        Storage.prototype.setItem = function (key, value) {
            if (key.startsWith('tickloom-popups:views:')) {
                window.frequencyWritesBlocked++;
                throw new DOMException('Test quota exceeded', 'QuotaExceededError');
            }
            return save.call(this, key, value);
        };
    })();""")
    capped = blocked_storage.new_page()
    with capped.expect_response(lambda reply: triggered(reply.request, 'delay')):
        capped.goto(capped_url)
    capped.wait_for_load_state('networkidle')
    expect(capped.locator('dialog[open]')).to_have_count(0)
    capped.goto(capped_url + f'#tickloom-popup-{capped_id}')
    expect(capped.get_by_role('dialog', name='Capped popup')).to_be_visible()
    check(capped.evaluate('window.frequencyWritesBlocked') == 1,
          'Unavailable local storage suppresses capped automatic displays and manual links remain usable')
    blocked_storage.close()

    no_locks = browser.new_context()
    no_locks.add_init_script("Object.defineProperty(navigator, 'locks', { value: undefined })")
    capped = no_locks.new_page()
    with capped.expect_response(lambda reply: triggered(reply.request, 'delay')):
        capped.goto(capped_url)
    capped.wait_for_load_state('networkidle')
    expect(capped.locator('dialog[open]')).to_have_count(0)
    check(capped.evaluate('key => localStorage.getItem(key)', key) is None,
          'A browser without Web Locks skips capped automatic displays and does not record an opening')
    no_locks.close()

    wp('plugin', 'deactivate', slug)
    disabled = visitor.request.get(destination)
    check(count_scripts(disabled.text()) == 0, 'With the plugin disabled the page has no popup assets')
    wp('plugin', 'activate', slug)
    check(api(visitor, resolve_url).json()['state'] == 'active', 'Reactivation retains the published popup')
    browser_version = browser.version
    browser.close()

debug = wp('eval', 'echo is_file(WP_CONTENT_DIR."/debug.log") ? file_get_contents(WP_CONTENT_DIR."/debug.log") : "";')
check('/plugins/tickloom-popups/' not in debug, 'The WordPress debug log has no popup plugin warnings')
metrics = {}
for key in ('loading', 'offer'):
    values = sorted(round(item[key], 2) for item in timings)
    metrics[key] = {'p50_ms': values[len(values)//2], 'p95_ms': values[math.ceil(0.95 * len(values)) - 1]}
check(metrics['loading']['p95_ms'] <= 100, 'The loader appears within the 100 ms fixture budget')
check(manifest['frontend_gzip_bytes'] <= 12000, 'Default frontend JS and CSS stay below 11.8 KiB gzip')
check(len(gzip.compress((root / 'assets/cart-trigger.js').read_bytes(), compresslevel=9)) <= 1200,
      'WooCommerce cart listener stays in a small optional module')
(lab / 'verification.json').write_text(json.dumps({
    'wordpress': state['wordpress'], 'php': state['php'], 'browser': {'engine': engine, 'version': browser_version},
    'commit': manifest['commit'], 'zip_sha256': manifest['zip_sha256'], 'checks': checks, 'companions': companions,
    'resolver_in_process': native['resolver_in_process'], 'browser_opening': {'samples': len(timings), **metrics},
    'frontend_gzip_bytes': manifest['frontend_gzip_bytes'],
}, indent=2) + '\n')

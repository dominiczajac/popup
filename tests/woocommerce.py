"""Real WooCommerce add-to-cart checks with classic navigation and Store API events."""
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import unquote, urlsplit

from playwright.sync_api import expect, sync_playwright

lab = Path(sys.argv[1])
state = json.loads((lab / 'state.json').read_text())
base = state['base']
assert urlsplit(base).hostname == '127.0.0.1'
docker = ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web']]
checks = []


def wp(*args):
    return subprocess.check_output(docker + ['php', '/opt/popups-lab/wp-cli.phar', '--allow-root',
                                             '--path=/var/www/html', *args], text=True, timeout=70).strip()


def passed(value, label):
    assert value, label
    checks.append(label)
    print('PASS', label, flush=True)


product = int(wp('eval', '''$p = new WC_Product_Simple(); $p->set_name('Main lamp');
    $p->set_status('publish'); $p->set_regular_price('25'); $p->set_catalog_visibility('visible');
    echo $p->save();'''))
other = int(wp('eval', '''$p = new WC_Product_Simple(); $p->set_name('Accessory shade');
    $p->set_status('publish'); $p->set_regular_price('26'); $p->set_catalog_visibility('visible');
    echo $p->save();'''))
popup = int(wp('eval', r'''echo \Tickloom\Popups\Repository::save(0,0,'Accessory after add','publish',[
    'message_html'=>'<h2>Accessory offer</h2><p><a href="'.get_permalink(''' + str(other) + r'''). '">See accessory</a></p>',
    'cart_add_product'=>''' + repr(str(product)) + r''', 'view_limit'=>'1', 'view_period'=>'day']);'''))
product_url = wp('eval', f'echo get_permalink({product});')
accessory_url = wp('eval', f'echo get_permalink({other});')
landing_id = int(wp('post', 'create', '--post_type=page', '--post_status=publish',
                    '--post_title=Accessory landing', '--post_content=Shop accessories', '--porcelain'))
landing = wp('eval', f'echo get_permalink({landing_id});')
catalog_id = int(wp('post', 'create', '--post_type=page', '--post_status=publish',
                    '--post_title=AJAX catalog', f'--post_content=[products ids="{product}" columns="1"]', '--porcelain'))
catalog = wp('eval', f'echo get_permalink({catalog_id});')
cart_url = wp('eval', 'echo rest_url("wc/store/v1/cart");')
add_url = wp('eval', 'echo rest_url("wc/store/v1/cart/add-item");')


def no_popup(page, label):
    page.wait_for_timeout(800)
    passed(page.locator('dialog[open]').count() == 0, label)


def block_add(page, id, should_succeed=True):
    result = page.evaluate('''async ({id, cartUrl, addUrl}) => {
        const cart = await fetch(cartUrl, {credentials: 'same-origin'});
        const nonce = cart.headers.get('Nonce');
        const add = await fetch(addUrl, {
            method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'Nonce': nonce},
            body: JSON.stringify({id, quantity: 1})
        });
        const body = await add.text();
        document.body.dispatchEvent(new CustomEvent('wc-blocks_added_to_cart',
            {bubbles: true, detail: {preserveCartData: true}}));
        return {ok: add.ok, status: add.status, body: body.slice(0, 500)};
    }''', {'id': id, 'cartUrl': cart_url, 'addUrl': add_url})
    assert result['ok'] is should_succeed, result
    return result


with sync_playwright() as playwright:
    executable = Path('/usr/bin/chromium')
    options = {'executable_path': str(executable)} if executable.exists() else {}
    browser = playwright.chromium.launch(**options)

    classic = browser.new_context()
    page = classic.new_page()
    page.goto(product_url)
    no_popup(page, 'Loading a product page without an add does not open the popup')
    page.locator('form.cart button.single_add_to_cart_button').click()
    expect(page.get_by_role('dialog')).to_be_visible(timeout=15000)
    passed('Accessory offer' in page.get_by_role('dialog').inner_text(),
           'A confirmed classic WooCommerce form add opens the accessory popup')
    passed(page.get_by_role('dialog').get_by_role('link', name='See accessory').get_attribute('href') == accessory_url,
           'The offer links to the actual complementary product')
    page.keyboard.press('Escape')
    page.reload()
    no_popup(page, 'Reloading with the product still in the cart does not reopen the consumed operation')
    page.goto(landing)
    block_add(page, product)
    no_popup(page, 'A new successful add stays capped after the configured display limit')
    classic.close()

    ajax = browser.new_context()
    page = ajax.new_page()
    page.goto(catalog)
    no_popup(page, 'Loading a classic AJAX product listing does not open the popup')
    page.locator('a.ajax_add_to_cart').click()
    expect(page.get_by_role('dialog')).to_be_visible(timeout=15000)
    passed('Accessory offer' in page.get_by_role('dialog').inner_text(),
           'A confirmed classic WooCommerce AJAX add opens the accessory popup')
    ajax.close()

    different = browser.new_context()
    page = different.new_page()
    page.goto(landing)
    block_add(page, other)
    no_popup(page, 'Adding another product cannot open the selected-product popup')
    different.close()

    invalid = browser.new_context()
    page = invalid.new_page()
    page.goto(landing)
    block_add(page, 0, False)
    no_popup(page, 'A failed Store API add cannot open the popup even if a block event is fired')
    invalid.close()

    blocks = browser.new_context()
    page = blocks.new_page()
    page.goto(landing)
    no_popup(page, 'Opening a landing page with an empty cart does not open the popup')
    with page.expect_response(lambda response: '/resolve' in unquote(response.url) and 'cart_claim=1' in response.url,
                              timeout=15000) as initial_resolution:
        block_add(page, product)
    initial = initial_resolution.value
    expect(page.get_by_role('dialog')).to_be_visible(timeout=15000)
    passed('Accessory offer' in page.get_by_role('dialog').inner_text(),
           'A confirmed Store API add followed by the Woo blocks event opens the popup')
    proof = initial.json().get('cartRefresh', '')
    passed(bool(proof), 'The opened cart popup receives a signed refresh proof')
    replay = page.evaluate('''async ({url, proof}) => {
        const viewerUrl = document.querySelector('#tickloom-popup-root').dataset.viewer;
        const viewer = await (await fetch(viewerUrl, {credentials: 'same-origin'})).json();
        const request = async (refresh) => {
            const target = new URL(url);
            if (refresh) target.searchParams.set('cart_refresh', refresh);
            const response = await fetch(target, {credentials: 'same-origin', headers: {'X-WP-Nonce': viewer.nonce}});
            return response.json();
        };
        return {bare: await request(''), signed: await request(proof)};
    }''', {'url': initial.url, 'proof': proof})
    passed(replay['bare']['state'] == 'unavailable' and replay['signed']['state'] == 'active',
           'A consumed receipt cannot reopen the popup, but its signed proof can revalidate an open popup')
    page.evaluate('''() => document.body.dispatchEvent(new CustomEvent('wc-blocks_added_to_cart', {bubbles:true}))''')
    page.evaluate('''() => window.jQuery?.(document.body).trigger('added_to_cart')''')
    passed(page.locator('dialog[open]').count() == 1, 'Duplicate classic and blocks signals keep one popup open')
    blocks.close()

    second_popup = int(wp('eval', r'''echo \Tickloom\Popups\Repository::save(0,0,'Alternative accessory','publish',[
        'message_html'=>'<h2>Second accessory offer</h2>',
        'cart_add_product'=>''' + repr(str(product)) + r''']);'''))
    alternative = browser.new_context()
    page = alternative.new_page()
    page.goto(landing)
    page.evaluate('''id => {
        const scope = document.querySelector('#tickloom-popup-root').dataset.frequencyScope || '/';
        localStorage.setItem('tickloom-popups:views:' + scope, JSON.stringify({[id]: [Date.now()]}));
    }''', str(popup))
    block_add(page, product)
    expect(page.get_by_role('dialog')).to_be_visible(timeout=15000)
    passed('Second accessory offer' in page.get_by_role('dialog').inner_text(),
           'A capped first candidate leaves the receipt for a second eligible accessory popup')
    alternative.close()
    wp('post', 'update', str(second_popup), '--post_status=draft')

    wp('option', 'update', 'show_on_front', 'page')
    wp('option', 'update', 'page_on_front', str(landing_id))
    wp('plugin', 'install', '/opt/popups-lab/wp-super-cache.zip', '--activate')
    wp('config', 'set', 'WP_CACHE', 'true', '--raw')
    wp('config', 'set', 'WPCACHEHOME', '/var/www/html/wp-content/plugins/wp-super-cache/')
    wp('eval', '''if (!wp_cache_verify_cache_dir() || !wpsc_check_advanced_cache() || !wp_cache_verify_config_file()) {
        WP_CLI::error('Cache fixture could not configure the drop-in.');
    }
    wp_cache_enable(); wp_super_cache_enable(); wp_cache_setting('wp_cache_slash_check',0);''')
    for location in ('/var/www/html/wp-content/cache', '/var/www/html/wp-content/wp-cache-config.php'):
        subprocess.run(docker + ['chown', '-R', 'www-data:www-data', location], check=True, timeout=30)
    cache = browser.new_context()
    home = base + '/'
    cache.request.get(home)
    cached = cache.request.get(home).body()
    passed(b'<!-- super cache -->' in cached, 'WP Super Cache serves the campaign page from a cached HTML hit')
    page = cache.new_page()
    page.goto(home)
    block_add(page, product)
    expect(page.get_by_role('dialog')).to_be_visible(timeout=15000)
    passed('Accessory offer' in page.get_by_role('dialog').inner_text(),
           'The Store API add still opens the popup from cached HTML')
    cache.close()

    wp('eval', r'''\Tickloom\Popups\Repository::save(''' + str(popup) + r''',1,'Accessory after add','publish',[
        'message_html'=>'<h2>Accessory offer</h2>', 'paused'=>'1',
        'cart_add_product'=>''' + repr(str(product)) + r''']);''')
    paused = browser.new_context()
    page = paused.new_page()
    page.goto(home)
    block_add(page, product)
    no_popup(page, 'A paused popup does not open after a confirmed add on cached HTML')
    paused.close()

    wp('eval', r'''\Tickloom\Popups\Repository::save(''' + str(popup) + r''',2,'Accessory after add','publish',[
        'message_html'=>'<h2>Accessory offer</h2>', 'schedule'=>'range',
        'end'=>'2000-01-01T00:00', 'cart_add_product'=>''' + repr(str(product)) + r''']);''')
    expired = browser.new_context()
    page = expired.new_page()
    page.goto(home)
    block_add(page, product)
    no_popup(page, 'An expired popup does not open after a confirmed add on cached HTML')
    expired.close()
    browser.close()

wp('plugin', 'deactivate', 'wp-super-cache')
(lab / 'woocommerce.json').write_text(json.dumps({'product': product, 'popup': popup, 'checks': checks}, indent=2) + '\n')

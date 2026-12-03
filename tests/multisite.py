"""Check actual per-site activation, ID isolation and mixed uninstall choices."""
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlsplit

lab = Path(sys.argv[1])
state = json.loads((lab / 'state.json').read_text())
report = json.loads((lab / 'verification.json').read_text())
base = state['base']
assert urlsplit(base).hostname == '127.0.0.1'
cmd = ['docker', '--host=unix:///var/run/docker.sock', 'exec', state['web'],
       'php', '/opt/popups-lab/wp-cli.phar', '--allow-root', '--path=/var/www/html']


def wp(*args, check=True):
    result = subprocess.run(cmd + list(args), capture_output=True, text=True, timeout=100)
    if check and result.returncode:
        raise RuntimeError(result.stderr[-2000:])
    return result.stdout.strip() if check else result


assert wp('eval', 'echo wp_get_environment_type()."|".DB_NAME;') == 'local|popups_lab'
wp('core', 'multisite-convert', '--title=Popups site isolation')
secondary = int(wp('site', 'create', '--slug=second', '--title=Secondary popup site', '--email=fixture@example.invalid', '--porcelain'))
sites = json.loads(wp('site', 'list', '--fields=blog_id,url', '--format=json'))
second_url = next(site['url'] for site in sites if int(site['blog_id']) == secondary)
assert urlsplit(second_url).hostname == '127.0.0.1'
reject = wp('plugin', 'activate','tickloom-popups','--network',check=False)
assert reject.returncode and 'separately on each site' in reject.stdout + reject.stderr
assert wp('eval', 'require_once ABSPATH."wp-admin/includes/plugin.php"; echo is_plugin_active_for_network("tickloom-popups/tickloom-popups.php")?"yes":"no";') == 'no'
assert wp('--url='+second_url,'eval','echo get_role("administrator")->has_cap("manage_tickloom_popups")?"yes":"no";') == 'no'
print('PASS Network activation fails before enabling the plugin or granting capabilities', flush=True)
wp('plugin', 'activate', 'tickloom-popups')
wp('--url='+second_url,'plugin','activate','tickloom-popups')
second = str(secondary)
id = 600001
fixtures = r"""
    foreach ([1,'SECOND'] as $site) {
        switch_to_blog((int)$site);
        try {
            $id = wp_insert_post(['import_id'=>NUMBER,'post_type'=>'tickloom_popup','post_status'=>'draft','post_title'=>'fixture'],true);
            if ($id !== NUMBER) { WP_CLI::error('Fixture ID differs.'); }
            \Tickloom\Popups\Repository::save($id,0,'Fixture','publish',['message_html'=>'<h2>Site '.$site.'</h2>']);
            update_option('tickloom_popups_settings',['cleanup'=>(int)$site !== 1],false);
            update_option('tickloom_unrelated_fixture','retained',false);
        } finally { restore_current_blog(); }
    }
    foreach ([1,'SECOND'] as $site) {
        switch_to_blog((int)$site);
        try {
            $req = new WP_REST_Request('GET','/tickloom-popups/v1/popups/NUMBER/resolve');
            $req->set_url_params(['id'=>'NUMBER']);
            $req->set_query_params(['request_token'=>str_repeat('a',32),'view'=>'lightbox']);
            $reply=\Tickloom\Popups\Frontend::resolve($req)->get_data();
            if (($reply['presentation']['message'] ?? '') !== '<h2>Site '.$site.'</h2>') { WP_CLI::error('Site data crossed blog boundaries.'); }
        } finally { restore_current_blog(); }
    }
""".replace('SECOND', second).replace('NUMBER', str(id))
wp('eval', fixtures)
print('PASS The same numeric popup ID resolves different data on separately activated sites', flush=True)
wp('--url='+second_url, 'plugin','deactivate','tickloom-popups')
wp('plugin','deactivate','tickloom-popups')
cleanup = """
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    uninstall_plugin('tickloom-popups/tickloom-popups.php');
    foreach ([1,'SECOND'] as $site) {
        switch_to_blog((int)$site);
        try {
            $retained=(int)$site===1;
            if ((bool)get_post(NUMBER)!==$retained ||
                (bool)get_option('tickloom_popups_settings',false)!==$retained ||
                get_role('administrator')->has_cap('manage_tickloom_popups')!==$retained ||
                get_option('tickloom_unrelated_fixture')!=='retained') {
                WP_CLI::error('The per-site uninstall outcome was incorrect.');
            }
        } finally { restore_current_blog(); }
    }
    if (get_current_blog_id()!==1) { WP_CLI::error('Original blog context was not restored.'); }
""".replace('SECOND', second).replace('NUMBER', str(id))
wp('eval', cleanup)
print('PASS Uninstall removes only opted-in site records, settings and capabilities', flush=True)
(lab/'multisite.json').write_text(json.dumps({'commit':report['commit'],'zip_sha256':report['zip_sha256'],
    'checks':['Network activation rejected','Identical ID isolated across sites','Mixed clean uninstall preserves non-opted-in and unrelated data']},indent=2)+'\n')

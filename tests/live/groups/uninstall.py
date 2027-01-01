"""Delete of the plugin, redirects, a deploy with no index, and two screens.

The account has one Worker name. So this group is LAST: run.py starts it when
the other groups are done, and check A then reads the requests of the whole run.
"""
import copy
import html
import json
import os
import re
import urllib.parse
import zipfile

import api
from api import CNM, check, cnm, guard, head, poll, run as sh, say, tail, worker_exists
from wpsite import Site, changes, short

DEFAULT = True
LAST = True
CHECKS = [
    'B.deploy with no index: WP-CLI and the button name the embedding sync, Cloudflare accepts no change, no Worker',
    'G.the settings screen shows the Worker limits, the titles text and the sentence below Remove',
    'G.the Plugins screen shows the notice row only while a Worker is saved, with all its columns',
    'C.uninstall of one site removes the Worker, shows no warning and leaves no option, event or token',
    'D.network uninstall cleans three sites, keeps other rows and names the Worker of the other site',
    'D.a site with another active copy keeps its data',
    'E.a refused removal: uninstall ends well, the warning names the Worker with no token, the Worker stays',
    'F.with a final base class the first uninstall fails but deletes the token, the second completes',
    'H.Reset and uninstall delete the lead rows and keep a near name',
    'A.control: replies were read from workers.dev and from page 2 of the model list',
    'A.no request of the plugin got a redirect',
]

WORKER = 'skyphusion-ai'
TOKEN_ROW = 'connectors_ai_skyphusion_ai_api_key'
# The shape of an API token, which Cloudflare refuses.
REFUSED = 'x' * 40
# The refused removal: this sentence of the warning, with the script name and the reason.
REFUSED_TEXT = 'the removal of the Worker skyphusion-ai is not confirmed. It can still be running. Cloudflare refused a request, or the removal ended with an error.'
# A Worker record of no account, for the site with the other copy.
DUMMY_ACCOUNT = 'b' * 32
DUMMY_HOST = 'skyphusion-ai.live-dummy.workers.dev'
HOOK = 'skyphusion_ai_embed_hidden_event'
NO_INDEX = 'The Worker was not deployed. The index does not exist.'

# Each call of the WordPress HTTP functions, and of the AI Client transporter,
# in one file. One line for each: the function that holds it.
SCAN = r'''$t=array_values(array_filter(PhpToken::tokenize(stream_get_contents(STDIN)),fn($x)=>!$x->isIgnorable()));
$in='';foreach($t as $i=>$x){if($x->is(T_FUNCTION)&&isset($t[$i+1])&&$t[$i+1]->is(T_STRING)){$in=$t[$i+1]->text;continue;}
$n=ltrim($x->text,'\\');if(!$i||!isset($t[$i+1])||'('!==$t[$i+1]->text||$t[$i-1]->is(T_FUNCTION))continue;
if(preg_match('/^wp_(safe_)?remote_(get|post|head|request)$/',$n)||('send'===$n&&$t[$i-1]->is(T_OBJECT_OPERATOR)))echo $in,"\n";}'''


def full(site, *args):
    """The exit code of one WP-CLI command, with its output and its warnings."""
    r = sh([site.w.wp_bin, '--path=' + site.dir, '--url=' + site.url] + list(args))
    return r.returncode, r.stdout + r.stderr


def save_token(site, value):
    """Save a token where the Connectors screen saves it. It is not an argument."""
    site.wp('option', 'update', TOKEN_ROW, stdin=value)


def public_assistant(site):
    site.php("$c=get_option(skyphusion_ai_assistant_option_name(),array());$c=is_array($c)?$c:array();$c['enabled']=1;$c['audience']='public';update_option(skyphusion_ai_assistant_option_name(),$c);")


def add_event(site):
    """Add the event only when the plugin has not made it: WordPress refuses a second one near it."""
    if site.wp('cron', 'event', 'list', '--hook=' + HOOK, '--format=count').strip() == '0':
        site.wp('cron', 'event', 'schedule', HOOK, '+1 hour')


def rows(site, table='wp_options'):
    """The names of the option rows of the plugin. No value is read."""
    return site.w.sql("SELECT option_name FROM %s.%s WHERE option_name LIKE '%%skyphusion%%' OR option_name LIKE 'cloudflare\\_ai\\_search%%' OR option_name LIKE '\\_transient%%cfais\\_lead\\_%%'" % (site.db, table)).split()


def events(site, table='wp_options'):
    return site.w.sql("SELECT LOCATE('skyphusion', option_value) FROM %s.%s WHERE option_name='cron'" % (site.db, table)).strip() not in ('', '0')


def uninstall(site):
    site.wp('plugin', 'deactivate', 'skyphusion-ai')
    return full(site, 'plugin', 'uninstall', 'skyphusion-ai')


def saved_address(site):
    return site.php("echo skyphusion_ai_worker_saved()['url'] ?? '';").strip()


def deploy(site):
    out = full(site, 'skyphusion-ai', 'worker', 'deploy')[1]
    if not poll(lambda: worker_exists(WORKER), 120, 5) or not saved_address(site):
        raise CNM('%s: the Worker was not deployed: %s' % (site.name, tail(out, 300)))


def worker_gone():
    return bool(poll(lambda: not worker_exists(WORKER), 120, 5))


def delete_worker():
    """Only this run can have made the Worker: a run is refused when one exists."""
    if worker_exists(WORKER):
        api.cf('DELETE', '/workers/scripts/%s?force=true' % WORKER)
        if not worker_gone():
            raise CNM('the Worker of the run was not deleted')


def new_site(w, name, suffix=None):
    """A site that gets its token only from the Connectors option."""
    s = Site(w, name, token_constant=False)
    s.install(embed_index='%s-%s' % (w.prefix, suffix) if suffix else None, posts=2 if suffix else 0)
    return s


# ---------------------------------------------------------------- B, G and C: one site

def notice_row(site):
    """The colspan of the notice row and the number of columns, from the Plugins screen."""
    code, page = site.http('/wp-admin/plugins.php')
    head = re.search(r'<thead>.*?<tr>(.*?)</tr>', page, re.S)
    if code != 200 or not head:
        raise CNM('%s: Plugins screen gave %s' % (site.name, code))
    columns = [c for c in re.findall(r'<t[hd]\b[^>]*>', head.group(1)) if 'hidden' not in c]
    span = None
    if 'The assistant Worker can stay on your Cloudflare account' in page:
        m = re.search(r'colspan="(\d+)"[^>]*>(?:(?!</tr>).)*The assistant Worker can stay', page, re.S)
        span = int(m.group(1)) if m else 0
    return span, len(columns)


def deploy_button(site):
    """Press the button and give the screen that it goes back to."""
    nonce = site.http('/wp-admin/admin-ajax.php?action=live_nonce&a=skyphusion_ai_worker_deploy')[1]
    page = site.http('/wp-admin/admin-post.php', {'action': 'skyphusion_ai_worker_deploy', '_wpnonce': nonce.strip()})[1]
    return html.unescape(page)


def check_no_index(site):
    m = site.mark()
    cli = full(site, 'skyphusion-ai', 'worker', 'deploy')[1]
    page = deploy_button(site)
    got = [r for r in site.rows(m) if r['ev'] == 'got' and r['method'] != 'GET' and 'api.cloudflare.com' in r['url']]
    accepted = [(r['method'], r.get('status')) for r in got if r.get('status', 0) < 400]
    sent = changes(site.rows(m))
    uploads = [r for r in sent if r['method'] == 'PUT' and r['url'].split('?')[0].endswith('/workers/scripts/' + WORKER)]
    say('B: %d requests that can change the account, %d of them a Worker upload, which Cloudflare refuses' % (len(sent), len(uploads)))
    there = worker_exists(WORKER)
    ok = NO_INDEX in cli and NO_INDEX in page and sent == uploads and not accepted and not there
    check(CHECKS[0], ok, (NO_INDEX in cli, NO_INDEX in page, short(sent), accepted, there, tail(cli, 200)))


def missing_texts(site, limits):
    """The texts that the settings screen does not show."""
    page = html.unescape(site.screen())
    want = (limits, 'It does not get the text of the pages.', 'Remove the Worker before you delete the plugin. It can keep running after the plugin is gone.')
    return [t for t in want if t not in page]


def check_site(w):
    c = new_site(w, 'unone', 'uc')
    public_assistant(c)
    save_token(c, api.token())
    c.serve()
    c.login()
    guard(CHECKS[0], check_no_index, c)
    c.fill()
    before = notice_row(c)
    missing_before = missing_texts(c, 'A deployed Worker does not apply these settings of this site:')
    deploy(c)
    missing = missing_texts(c, 'The Worker does not apply these settings of this site:')
    check(CHECKS[1], not missing and not missing_before, (missing_before, missing))
    span, columns = notice_row(c)
    check(CHECKS[2], before[0] is None and columns > 1 and span == columns, (before, span, columns))
    # For check A: page 2 of the model list, and a call to the Worker address.
    c.php("delete_transient('skyphusion_ai_models');skyphusion_ai_account_models_refresh();")
    say('C: retrieve from the Worker: ' + c.php("$r=skyphusion_ai_worker_retrieve('lighthouse');echo isset($r['state'])?$r['state']:'rows';").strip())
    add_event(c)
    had = (TOKEN_ROW in rows(c), len(rows(c)), events(c))
    code, out = uninstall(c)
    gone = worker_gone()
    left = (rows(c), events(c))
    ok = had[0] and had[1] > 3 and had[2] and code == 0 and gone and 'Warning:' not in out and left == ([], False)
    check(CHECKS[3], ok, (had, code, gone, left, tail(out, 300)))


# ---------------------------------------------------------------- D: a network

def to_network(site):
    site.wp('plugin', 'deactivate', 'skyphusion-ai')
    site.wp('core', 'multisite-convert', '--title=live', '--skip-config')
    host = urllib.parse.urlsplit(site.url).netloc
    lines = "define('WP_ALLOW_MULTISITE',true);define('MULTISITE',true);define('SUBDOMAIN_INSTALL',false);define('DOMAIN_CURRENT_SITE','%s');define('PATH_CURRENT_SITE','/');define('SITE_ID_CURRENT_SITE',1);define('BLOG_ID_CURRENT_SITE',1);\n" % host
    path = site.dir + '/wp-config.php'
    with open(path) as f:
        text = f.read()
    with open(path, 'w') as f:
        f.write(text.replace("$table_prefix=", lines + "$table_prefix=", 1))
    site.wp('plugin', 'activate', 'skyphusion-ai', '--network')


def sub_site(site, slug):
    """The same install, as seen by one more site of the network."""
    number = site.wp('site', 'create', '--slug=' + slug, '--porcelain').strip()
    s = copy.copy(site)
    s.url = '%s/%s' % (site.url, slug)
    return s, 'wp_%s_options' % number, number


def keep_rows(site, table):
    return sorted(site.w.sql("SELECT option_name FROM %s.%s WHERE option_name IN ('otherplugin_keep','connectors_ai_other_api_key')" % (site.db, table)).split())


def check_network(w):
    one = new_site(w, 'unet')
    to_network(one)
    sites = [(one, 'wp_options', '1')] + [sub_site(one, slug) for slug in ('two', 'three', 'four')]
    two, _, number = sites[1]
    for s, _, n in sites:
        s.settings({'account_id': api.ACCOUNT[0]})
        # Site 2 has the real Worker. The others keep a token that Cloudflare refuses.
        save_token(s, api.token() if n == number else REFUSED)
        add_event(s)
        s.wp('option', 'update', 'otherplugin_keep', '1')
        s.wp('option', 'update', 'connectors_ai_other_api_key', REFUSED)
    public_assistant(two)
    two.php("$c=get_option(skyphusion_ai_embed_option_name(),array());$c=is_array($c)?$c:array();update_option(skyphusion_ai_embed_option_name(),array_merge($c,array('index'=>'%s-ud','enabled'=>1)));" % w.prefix)
    for i in (1, 2):
        two.wp('post', 'create', '--post_title=live post %d' % i, '--post_content=The keeper counts the gulls.', '--post_status=publish', '--user=admin')
    two.fill()
    deploy(two)
    address = saved_address(two)
    # Another copy of the plugin, in a second folder, is on the list of site 4 only.
    plugins = one.dir + '/wp-content/plugins'
    sh(['cp', '-R', plugins + '/skyphusion-ai', plugins + '/skyphusion-ai-copy'], check=True)
    four, copy_table, copy_number = sites[3]
    four.php("update_option(skyphusion_ai_worker_option_name(),array('account_id'=>'%s','url'=>'https://%s'));" % (DUMMY_ACCOUNT, DUMMY_HOST))
    other = 'skyphusion-ai-copy/skyphusion-ai.php'
    w.sql("UPDATE %s.%s SET option_value='a:1:{i:0;s:%d:\"%s\";}' WHERE option_name='active_plugins'" % (one.db, copy_table, len(other), other))
    kept = rows(one, copy_table)
    had = [(TOKEN_ROW in rows(one, t), events(one, t)) for _, t, _ in sites]
    one.wp('plugin', 'deactivate', 'skyphusion-ai', '--network')
    code, out = full(one, 'plugin', 'uninstall', 'skyphusion-ai')
    left = [(rows(one, t), events(one, t)) for _, t, _ in sites[:3]]
    network = w.sql("SELECT meta_key FROM %s.wp_sitemeta WHERE meta_key LIKE '%%skyphusion%%'" % one.db).split()
    others = [keep_rows(one, t) for _, t, _ in sites]
    names = ('site %s of this network had a saved Worker' % number in out, api.ACCOUNT[0] in out, address in out)
    still = worker_exists(WORKER)
    ok = (all(t and e for t, e in had) and code == 0 and left == [([], False)] * 3 and not network
          and others == [['connectors_ai_other_api_key', 'otherplugin_keep']] * 4 and all(names) and still
          and api.token() not in out and REFUSED not in out)
    check(CHECKS[4], ok, (had, code, left, network, others, names, still, tail(out, 300)))
    now = rows(one, copy_table)
    named = [t for t in ('site %s of this network' % copy_number, DUMMY_ACCOUNT, DUMMY_HOST) if t in out]
    ok = TOKEN_ROW in kept and 'skyphusion_ai_worker' in kept and now == kept and events(one, copy_table) and not named
    check(CHECKS[5], ok, (kept, now, len(named)))


# ---------------------------------------------------------------- E: a refused removal

def check_refused(w):
    delete_worker()
    e = new_site(w, 'uref', 'ue')
    public_assistant(e)
    save_token(e, api.token())
    e.fill()
    deploy(e)
    address = saved_address(e)
    save_token(e, REFUSED)
    add_event(e)
    e.wp('plugin', 'deactivate', 'skyphusion-ai')
    m = e.mark()
    code, out = full(e, 'plugin', 'uninstall', 'skyphusion-ai')
    replies = [(shape(r['method'], r['url']), r.get('status')) for r in e.rows(m) if r['ev'] == 'got' and 'api.cloudflare.com' in r['url']]
    say('E: replies to the uninstall: %s' % (replies,))
    refused = [s for what, s in replies if '/workers/scripts/{script}' in what and s in (401, 403)]
    left = (rows(e), events(e))
    reason = REFUSED_TEXT in out
    names = (api.ACCOUNT[0] in out, address in out)
    clean = REFUSED not in out
    still = worker_exists(WORKER)
    ok = code == 0 and left == ([], False) and bool(refused) and reason and all(names) and clean and still
    check(CHECKS[6], ok, (code, left, replies, reason, names, clean, still, tail(out, 300)))
    delete_worker()


# ---------------------------------------------------------------- F: a final base class

def check_final_base(w):
    f = new_site(w, 'ufin')
    save_token(f, REFUSED)
    f.wp('plugin', 'deactivate', 'skyphusion-ai')
    # Declared before the autoloader of WordPress can load the real one (issue #467).
    with open(f.dir + '/wp-content/mu-plugins/final-base.php', 'w') as out:
        out.write('<?php\nnamespace WordPress\\AiClient\\Providers\\ApiBasedImplementation;\nfinal class AbstractApiBasedModel {}\n')
    had = TOKEN_ROW in rows(f)
    starts = full(f, 'option', 'get', 'siteurl')[0]
    first, text = full(f, 'plugin', 'uninstall', 'skyphusion-ai')
    fatal = first != 0 and 'final class' in text
    token_left = TOKEN_ROW in rows(f)
    second, again = full(f, 'plugin', 'uninstall', 'skyphusion-ai')
    left = rows(f)
    gone = not os.path.exists(f.dir + '/wp-content/plugins/skyphusion-ai')
    ok = had and starts == 0 and fatal and not token_left and second == 0 and gone and left == []
    check(CHECKS[7], ok, (had, starts, first, tail(text, 200), token_left, second, tail(again, 200), gone, left))


# ---------------------------------------------------------------- H: real SQL

LEAD = ['_transient_cfais_lead_0123', '_transient_timeout_cfais_lead_0123']
NEAR = ['_transient_cfaisXlead_a', '_transient_timeout_cfaisXlead_a']


def lead_rows(site, names):
    for name in names:
        value = '2000000000' if 'timeout' in name else '1'
        site.w.sql("REPLACE INTO %s.wp_options (option_name, option_value, autoload) VALUES ('%s', '%s', 'no')" % (site.db, name, value))


def found(site):
    names = "','".join(LEAD + NEAR)
    return sorted(site.w.sql("SELECT option_name FROM %s.wp_options WHERE option_name IN ('%s')" % (site.db, names)).split())


def check_sql(w):
    h = new_site(w, 'usql')
    h.serve()
    h.login()
    both = sorted(LEAD + NEAR)
    lead_rows(h, both)
    seeded = found(h)
    accepted = h.post_admin('skyphusion_ai_reset', {'skyphusion_ai_reset_confirm': '1', 'confirm': '1'})
    after_reset = found(h)
    lead_rows(h, LEAD)
    again = found(h)
    code, _ = uninstall(h)
    after_uninstall = found(h)
    ok = seeded == both and accepted and after_reset == sorted(NEAR) and again == both and code == 0 and after_uninstall == sorted(NEAR)
    check(CHECKS[8], ok, (seeded, accepted, after_reset, code, after_uninstall))


# ---------------------------------------------------------------- A: the requests of the whole run

def shape(method, url):
    """One request as a method and a path, with no id or name in it."""
    u = urllib.parse.urlsplit(url)
    host = re.sub(r'^.+\.workers\.dev$', '{worker}.{subdomain}.workers.dev', u.netloc)
    parts = u.path.split('/')
    names = {'accounts': '{account}', 'indexes': '{index}', 'gateways': '{gateway}', 'scripts': '{script}', 'logs': '{log}'}
    for i in range(1, len(parts)):
        if parts[i] and parts[i - 1] in names:
            parts[i] = names[parts[i - 1]]
    path = re.sub(r'/run/.+$', '/run/{model}', '/'.join(parts))
    if host == 'gateway.ai.cloudflare.com':
        path = re.sub(r'^/v1/[^/]+/[^/]+', '/v1/{account}/{gateway}', path)
    path = re.sub(r'[0-9a-f]{32}|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}', '{id}', path)
    keys = sorted(k for k, _ in urllib.parse.parse_qsl(u.query, keep_blank_values=True))
    return '%s %s%s%s' % (method, host, path, '?' + '&'.join(keys) if keys else '')


def call_sites(w):
    """file:function of each call that sends a request, in the release zip of this run."""
    sites = []
    with zipfile.ZipFile(w.work + '/new.zip') as z:
        for name in sorted(z.namelist()):
            if name.endswith('.php'):
                r = sh(['php', '-r', SCAN], input=z.read(name).decode(), check=True)
                sites += ['%s:%s' % (name.split('/', 1)[1], f) for f in r.stdout.split()]
    return sites


def check_redirects(w):
    got = []
    for log in w.logs():
        with open(log) as f:
            got += [r for r in map(json.loads, filter(str.strip, f)) if r['ev'] == 'got' and 'status' in r]
    for line in sorted({shape(r['method'], r['url']) for r in got}):
        say('A: ' + line)
    sites = call_sites(w)
    reached = {r.get('at') for r in got}
    say('A: %d replies. The plugin has %d calls that send a request. Not reached by this run: %s' % (len(got), len(sites), ', '.join(s for s in sites if s not in reached) or 'none'))
    worker = any(urllib.parse.urlsplit(r['url']).netloc.endswith('.workers.dev') for r in got)
    page2 = any('/ai/models/search' in r['url'] and r['url'].endswith('page=2') for r in got)
    if worker and page2:
        check(CHECKS[9], True)
    else:
        cnm(CHECKS[9], 'read from workers.dev %s, page 2 %s' % (worker, page2))
    moved = [(shape(r['method'], r['url']), r['status']) for r in got if 300 <= r['status'] < 400]
    check(CHECKS[10], got and not moved, moved[:10] or 'no reply was read')


def run(w):
    # The Worker of an earlier group can still be there. That group is done.
    delete_worker()
    guard('C.one site', check_site, w)
    guard('delete the Worker', delete_worker)
    guard('D.network', check_network, w)
    guard('E.refused removal', check_refused, w)
    guard('F.final base class', check_final_base, w)
    guard('H.lead rows', check_sql, w)
    guard('A.redirects', check_redirects, w)

"""Checks 1 to 5: a site, a held copy, a copy answer and a moved copy."""
import hashlib
import html
import json
import re
import time
import urllib.error
import urllib.request

from api import CNM, by_ids, check, cnm, guard, inventory, poll, say, vector_ids
from wpsite import Site, changes, settled, short, snapshot, status_value

DEFAULT = True
CHECKS = [
    '1.each published post of A has a vector after the run',
    '1.index A has the vectors of at least 250 posts',
    '1.Worker of A deployed',
    '1.one delete of more than 100 ids, at most 100 in a request',
    '2.control: the recorder sees each class of change from A',
    '2.B is on hold before an answer',
    '2.all four plugin events ran on B by wp-cron',
    '2.all four plugin events ran on B by cli',
    '2.each embed command on B says that the site is on hold',
    '2.control: the settings form with the AI Search address was saved on B',
    '2.control: each admin POST on B got past the nonce',
    '2.control: the REST step route of B was called',
    '2.B sends no request that changes an index or a Worker',
    '2.control: uninstall ran on the further copy',
    '2.reset and uninstall on the further copy send no change',
    '2.vectors and Worker of A are equal before and after',
    '2.control: the recorder sees a Worker remove and an index delete',
    '3.the copy answer sends no change',
    '3.the state of B is clean',
    '3.B has a new index name',
    '3.B cannot take the index name of A again',
    '3.B makes its own index and fills it',
    '3.B works normally: a new post is stored and search answers',
    '3.no request of B names the index of A',
    '3.A is unchanged, its Worker too after a deploy try on B',
    '4.a removal waits on C before the answer, with no request',
    '4.the waiting removal is sent to the index of A',
    '4.a changed post is updated in the index of A',
    '5.the copy answer through the admin form, with its nonce',
    '5.the address changed answer through WP-CLI',
]


def status_text(site):
    return site.embed('status')


# ---------------------------------------------------------------- checks 1 to 5

def check1(w):
    ia = w.prefix + '-a'
    a = Site(w, 'a')
    a.install(embed_index=ia, posts=250, long_passages=150)
    a.serve()
    a.login()
    a.php("$c=get_option(skyphusion_ai_assistant_option_name(),array());$c=is_array($c)?$c:array();$c['enabled']=1;$c['audience']='public';update_option(skyphusion_ai_assistant_option_name(),$c);")
    a.fill()
    ids = settled(w, ia)
    want = a.wp('post', 'list', '--post_type=post', '--post_status=publish', '--posts_per_page=-1', '--field=ID').split()
    def lacking():
        return sorted(int(p) for p in want if not any(i == 'p' + p or i.startswith('p%s-' % p) for i in ids))

    for _ in range(5):
        if not lacking():
            break
        time.sleep(30)
        ids = settled(w, ia)
    missing = lacking()
    check('1.each published post of A has a vector after the run', not missing, (len(want), len(missing), missing[:20]))
    check('1.index A has the vectors of at least 250 posts', len(ids) >= 390, len(ids))
    out = a.wp('skyphusion-ai', 'worker', 'deploy', ok=False)
    check('1.Worker of A deployed', 'skyphusion-ai' in inventory()['workers'], out[-300:])
    a.wp('post', 'create', '--post_title=live extra', '--post_content=A heron stands by the sluice.', '--post_status=publish', '--porcelain', '--user=admin').strip()
    a.cron_due()
    longid = a.wp('post', 'list', '--s=live long', '--field=ID').split()[0]
    before = settled(w, ia)
    m = a.mark()
    a.wp('post', 'delete', longid, '--force', '--user=admin')
    poll(lambda: a.cron_due() or sum(r.get('ids', 0) for r in a.rows(m) if r['ev'] == 'send') > 100, 420, 30)
    sent = [r['ids'] for r in a.rows(m) if r['ev'] == 'send' and 'ids' in r]
    after = settled(w, ia)
    check('1.one delete of more than 100 ids, at most 100 in a request', sum(sent) > 100 and max(sent or [0]) <= 100 and len(before) - len(after) > 100, (sent, len(before), len(after)))
    seen = {(r['method'], r['url'].split('?')[0].rsplit('/', 1)[-1]) for r in changes(a.rows())}
    kinds = {
        'index create': any(r['method'] == 'POST' and r['url'].endswith('/vectorize/v2/indexes') for r in changes(a.rows())),
        'upsert': any(r['url'].split('?')[0].endswith(('/upsert', '/insert')) for r in changes(a.rows())),
        'delete_by_ids': any('delete_by_ids' in r['url'] for r in changes(a.rows())),
        'Worker upload': any(r['method'] == 'PUT' and r['url'].endswith('/workers/scripts/skyphusion-ai') for r in changes(a.rows())),
    }
    check('2.control: the recorder sees each class of change from A', all(kinds.values()), (kinds, seen))
    return a, all(kinds.values())


def held_actions(w, b):
    """Each way in on a held site. Returns notes on actions that did not run."""
    bad = []
    pids = b.wp('post', 'list', '--post_status=publish', '--posts_per_page=8', '--orderby=ID', '--order=ASC', '--field=ID').split()
    b.wp('post', 'update', pids[0], '--post_content=Saved on the copy.', '--user=admin')
    b.wp('post', 'create', '--post_title=new on B', '--post_content=Only on the copy.', '--post_status=publish', '--user=admin')
    b.wp('post', 'delete', pids[1], '--user=admin')
    b.wp('post', 'delete', pids[2], '--force', '--user=admin')
    b.wp('post', 'update', pids[3], '--post_status=draft', '--user=admin')
    hooks = ('skyphusion_ai_backfill_hourly', 'skyphusion_ai_embed_step_event', 'skyphusion_ai_embed_removal_event', 'skyphusion_ai_embed_hidden_event')
    for via in ('wp-cron', 'cli'):
        m = b.mark()
        for h in hooks:
            b.wp('cron', 'event', 'delete', h, ok=False)
            b.wp('cron', 'event', 'schedule', h, 'now')
        if via == 'wp-cron':
            b.wp('transient', 'delete', 'doing_cron', ok=False)
            b.http('/wp-cron.php')
            poll(lambda: len({r['hook'] for r in b.rows(m) if r['ev'] == 'hook' and r['via'] == via}) == 4, 90, 3)
        else:
            b.cron_due()
        fired = {r['hook'] for r in b.rows(m) if r['ev'] == 'hook' and r['via'] == via}
        check('2.all four plugin events ran on B by ' + via, fired == set(hooks), sorted(fired))
    outs = {}
    for args in (('run',), ('run', '--yes'), ('reconcile',), ('rebuild',), ('retry',), ('purge',), ('delete-index', '--yes'), ('move', '--index=%s-bmove' % w.prefix)):
        outs[' '.join(args)] = b.embed(*args)
    wrong = [k for k, v in outs.items() if 'embed_hold=' not in v]
    check('2.each embed command on B says that the site is on hold', not wrong, wrong)
    for args in (('worker', 'deploy'), ('worker', 'remove'), ('worker', 'forget')):
        b.wp('skyphusion-ai', *args, ok=False)
    values = json.loads(b.php("echo json_encode(skyphusion_ai_settings());"))
    page = b.screen()
    nonce = re.search(r'name=.option_page. value=.cloudflare_ai_search.[^>]*>.*?name=.?_wpnonce.? value=.([0-9a-f]+)', page, re.S)
    saved = False
    if nonce:
        data = {'option_page': 'cloudflare_ai_search', 'action': 'update', '_wpnonce': nonce.group(1)}
        for k, v in values.items():
            if isinstance(v, (str, int, float)) and v is not False:
                data['skyphusion_ai_settings[%s]' % k] = '1' if v is True else str(v)
        data['skyphusion_ai_settings[endpoint]'] = 'https://live-test.search.ai.cloudflare.com/'
        code, out = b.http('/wp-admin/options.php', data)
        saved = code == 200 and 'link you followed has expired' not in out
    check('2.control: the settings form with the AI Search address was saved on B', saved, bool(nonce))
    forms = {
        'skyphusion_ai_embed_run': {}, 'skyphusion_ai_embed_rebuild': {},
        'skyphusion_ai_embed_delete': {'skyphusion_ai_embed_delete_confirm': '1'},
        'skyphusion_ai_embed_save': {'skyphusion_ai_embed_index': w.prefix + '-bconnect', 'skyphusion_ai_related': '1'},
        'skyphusion_ai_worker_deploy': {}, 'skyphusion_ai_worker_replace': {'skyphusion_ai_worker_replace': w_url[0]},
        'skyphusion_ai_worker_remove': {}, 'skyphusion_ai_worker_forget': {}, 'skyphusion_ai_test': {},
    }
    for action, fields in forms.items():
        own = None
        if action == 'skyphusion_ai_worker_replace':
            own = action + '_' + hashlib.sha256(w_url[0].encode()).hexdigest()
        if not b.post_admin(action, fields, own):
            bad.append(action)
    check('2.control: each admin POST on B got past the nonce', not bad, bad)
    code, nonce = b.http('/wp-admin/admin-ajax.php?action=live_nonce&a=wp_rest')
    req = urllib.request.Request(b.url + '/?rest_route=/', headers={'X-WP-Nonce': nonce.strip()})
    routes = [r for r in json.load(b.opener.open(req))['routes'] if r.startswith('/skyphusion') and ('embed' in r or 'step' in r)]
    for route in routes:
        req = urllib.request.Request(b.url + '/?rest_route=' + route, data=b'{}', method='POST', headers={'X-WP-Nonce': nonce.strip(), 'Content-Type': 'application/json'})
        try:
            b.opener.open(req, timeout=300).read()
        except urllib.error.HTTPError:
            pass
    check('2.control: the REST step route of B was called', len(routes) > 0, routes)


w_url = ['']


def check2(w, a, control):
    ia = w.prefix + '-a'
    before = snapshot(w, ia)
    a.stop()
    w_url[0] = a.url
    b = a.copy('b')
    b.serve()
    b.login()
    st = status_text(b)
    check('2.B is on hold before an answer', status_value(st, 'embed_hold') == 'address', st[-200:])
    held_actions(w, b)
    rows = b.rows()
    bad = changes(rows)
    if not control:
        cnm('2.B sends no request that changes an index or a Worker', 'the positive control failed')
    else:
        check('2.B sends no request that changes an index or a Worker', not bad, short(bad))
    # Uninstall on a further copy, with the Reset button first.
    u = a.copy('u')
    u.serve()
    u.login()
    accepted = u.post_admin('skyphusion_ai_reset', {'skyphusion_ai_reset_confirm': '1', 'confirm': '1'})
    u.wp('plugin', 'deactivate', 'skyphusion-ai')
    u.wp('plugin', 'uninstall', 'skyphusion-ai')
    u.stop()
    left = w.sql("SELECT COUNT(*) FROM %s.wp_options WHERE option_name IN ('skyphusion_ai_vectorize','skyphusion_ai_worker','skyphusion_ai_embed_confirmed_site')" % u.db).strip()
    check('2.control: uninstall ran on the further copy', left == '0' and accepted, (left, accepted))
    check('2.reset and uninstall on the further copy send no change', not changes(u.rows()), short(changes(u.rows())))
    after = snapshot(w, ia)
    diff = [k for k in before if before[k] != after[k]]
    check('2.vectors and Worker of A are equal before and after', before['count'] > 0 and before['etag'] and not diff, diff)
    return b, before


def hold_form(site):
    page = site.screen()
    m = re.search(r'<form[^>]*>(?:(?!</form>).)*value="skyphusion_ai_embed_hold"(?:(?!</form>).)*</form>', page, re.S)
    if not m:
        raise CNM(site.name + ': no answer form on the settings screen')
    return {k: html.unescape(v) for k, v in re.findall(r'<input type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', m.group(0))}


def check3(w, b, before):
    ia = w.prefix + '-a'
    fields = hold_form(b)
    fields['skyphusion_ai_embed_hold_answer'] = 'copy'
    m = b.mark()
    for _ in range(10):
        code, page = b.http('/wp-admin/admin-post.php', fields)
        if status_value(status_text(b), 'embed_hold') is None:
            break
    st = status_text(b)
    check('5.the copy answer through the admin form, with its nonce', code == 200 and status_value(st, 'embed_hold') is None, (code, st[-200:]))
    check('3.the copy answer sends no change', not changes(b.rows(m)), short(changes(b.rows(m))))
    meta = w.sql("SELECT COUNT(*) FROM %s.wp_postmeta WHERE meta_key LIKE '\\_skyphusion\\_ai\\_embed%%'" % b.db).strip()
    opts = w.sql("SELECT GROUP_CONCAT(option_name) FROM %s.wp_options WHERE option_name LIKE 'skyphusion\\_ai\\_embed\\_unremoved%%' OR option_name LIKE 'skyphusion\\_ai\\_embed\\_sent%%' OR option_name IN ('skyphusion_ai_worker','skyphusion_ai_worker_pending','skyphusion_ai_embed_copy_clearing','skyphusion_ai_embed_pin')" % b.db).strip()
    check('3.the state of B is clean', meta == '0' and opts == 'NULL', (meta, opts))
    index = b.php("echo skyphusion_ai_embed_config()['index'];").strip()
    check('3.B has a new index name', index not in (ia, '') and index.startswith('skyphusion-ai-'), index)
    say('the new index of B is ' + index)
    b.post_admin('skyphusion_ai_embed_save', {'skyphusion_ai_embed_index': ia})
    now = b.php("echo skyphusion_ai_embed_config()['index'];").strip()
    check('3.B cannot take the index name of A again', now == index, now)
    m = b.mark()
    b.fill()
    made = index in inventory()['vectorize']
    check('3.B makes its own index and fills it', made and len(settled(w, index)) > 200, (made,))
    pid = b.wp('post', 'create', '--post_title=B after copy', '--post_content=The bell of the copy rings twice.', '--post_status=publish', '--porcelain', '--user=admin').strip()
    b.cron_due()
    found = poll(lambda: (lambda t: t if re.search(r'^p%s ' % pid, t, re.M) else None)(b.embed('search', 'bell', 'rings', 'twice')), 420, 15) or b.embed('search', 'bell', 'rings', 'twice')
    ups = [r for r in changes(b.rows(m))]
    check('3.B works normally: a new post is stored and search answers', any('/%s/upsert' % index in r['url'] or '/%s/insert' % index in r['url'] for r in ups) and bool(re.search(r'^p%s ' % pid, found, re.M)), (pid, found[:200]))
    check('3.no request of B names the index of A', not [r for r in changes(b.rows(m)) if '/%s/' % ia in r['url'] or r['url'].endswith('/' + ia)], '')
    out = b.wp('skyphusion-ai', 'worker', 'deploy', ok=False)
    after = snapshot(w, ia)
    diff = [k for k in before if before[k] != after[k]]
    check('3.A is unchanged, its Worker too after a deploy try on B', not diff, (diff, out[-200:]))


def check4(w, a):
    ia = w.prefix + '-a'
    c = a.copy('c')
    st = status_text(c)
    shown = (status_value(st, 'embed_site_confirmed'), status_value(st, 'embed_site_now'))
    pid = c.wp('post', 'list', '--post_status=publish', '--s=live post 7', '--field=ID').split()[-1]
    gone = c.wp('post', 'list', '--post_status=publish', '--s=live post 9', '--field=ID').split()[-1]
    before = settled(w, ia)
    m = c.mark()
    c.wp('post', 'delete', gone, '--user=admin')
    c.cron_due()
    check('4.a removal waits on C before the answer, with no request', not changes(c.rows(m)), short(changes(c.rows(m))))
    out = c.embed('site', 'moved', '--confirmed=%s' % shown[0], '--now=%s' % shown[1])
    st = status_text(c)
    check('5.the address changed answer through WP-CLI', status_value(st, 'embed_hold') is None and 'Success' in out, (out[-200:],))
    m2 = c.mark()
    poll(lambda: c.cron_due() or any('delete_by_ids' in r['url'] for r in changes(c.rows(m))), 420, 30)
    after = poll(lambda: (lambda ids: ids if len(ids) < len(before) else None)(vector_ids(ia)), 300, 10)
    check('4.the waiting removal is sent to the index of A', after is not None and any('/%s/delete_by_ids' % ia in r['url'] for r in changes(c.rows(m))), short(changes(c.rows(m))))
    c.wp('post', 'update', pid, '--post_title=live moved title', '--post_content=The keeper moved to the new pier.', '--user=admin')
    c.cron_due()

    def updated():
        ids = [i for i in vector_ids(ia)]
        for start in range(0, len(ids), 20):
            for v in by_ids(ia, ids[start:start + 20]):
                if 'live moved title' in json.dumps(v.get('metadata')):
                    return v
        return None

    found = poll(updated, 300, 20)
    check('4.a changed post is updated in the index of A', found is not None and any('/%s/upsert' % ia in r['url'] for r in changes(c.rows(m2))), short(changes(c.rows(m2))))
    return c


def run(w):
    got = guard('1.setup of A', check1, w)
    if not got:
        return
    a, control = got
    got = guard('2.held copy B', check2, w, a, control)
    if got:
        b, before = got
        guard('3.copy answer of B', check3, w, b, before)
        b.stop()
    c = guard('4.moved copy C', check4, w, a)
    if c:
        # Positive control for the remove classes: the same actions from a site with no hold.
        m = c.mark()
        c.serve()
        c.login()
        def deploy():
            out = c.wp('skyphusion-ai', 'worker', 'deploy', '--replace=' + a.url.split('//')[1], ok=False).strip()
            say('C deploy: ' + out[:200])
            return 'Wait five minutes' not in out

        poll(deploy, 420, 60)
        say('C remove: ' + c.wp('skyphusion-ai', 'worker', 'remove', ok=False).strip()[:200])
        c.embed('delete-index', '--yes')
        seen = [r for r in changes(c.rows(m)) if r['method'] == 'DELETE']
        check('2.control: the recorder sees a Worker remove and an index delete', any('/workers/' in r['url'] for r in seen) and any('/vectorize/' in r['url'] for r in seen), short(seen))
        c.stop()

"""A temporary database server and throwaway WordPress sites."""
import glob
import hashlib
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import signal
import socket
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import api
import safety
from api import CNM, by_ids, get, poll, run, vector_ids

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(os.path.dirname(HERE))


class World:
    """One run: the work folder, the database server, the WordPress files."""

    def __init__(self, work, sha, prefix):
        self.work, self.sha, self.prefix = work, sha, prefix
        self.sock = work + '/s.sock'
        self.wp_bin = os.environ.get('SKYPHUSION_LIVE_WP') or shutil.which('wp')
        # wp() changes the folder, so a relative path must not stay.
        if self.wp_bin and os.sep in self.wp_bin:
            self.wp_bin = os.path.abspath(self.wp_bin)
        self.wp_version = os.environ.get('SKYPHUSION_LIVE_WORDPRESS', '7.2')
        self.mysqld = None
        self.sites = []

    def wp(self, args, **kw):
        """Run WP-CLI in the work folder.

        WP-CLI looks for wp-cli.local.yml and wp-cli.yml from its folder upward,
        and stops at the first one. The empty file here is that one.
        """
        with open(self.work + '/wp-cli.yml', 'w'):
            pass
        return run([self.wp_bin] + list(args), cwd=self.work, **kw)

    def archive(self, name, ref):
        """The release zip of a ref, as work/<name>.zip."""
        run(['git', '-C', REPO, 'archive', '--format=zip', '--prefix=skyphusion-ai/', '-o', '%s/%s.zip' % (self.work, name), ref], check=True)

    def start(self):
        run(['mysqld', '--no-defaults', '--initialize-insecure', '--datadir=%s/data' % self.work], check=True)
        with open(self.work + '/mysqld.log', 'w') as log:
            self.mysqld = subprocess.Popen(['mysqld', '--no-defaults', '--datadir=%s/data' % self.work, '--socket=' + self.sock, '--skip-networking', '--mysqlx=OFF'], stdout=log, stderr=subprocess.STDOUT, env=safety.child_env(), start_new_session=True)
        if not poll(lambda: run(['mysqladmin', '--no-defaults', '--socket=' + self.sock, '-uroot', 'ping']).returncode == 0, 90, 1):
            raise CNM('mysqld did not start')
        self.wp(['core', 'download', '--version=' + self.wp_version, '--path=%s/wordpress' % self.work], check=True)
        self.archive('new', self.sha)

    def sql(self, q):
        r = run(['mysql', '--no-defaults', '--socket=' + self.sock, '-uroot', '-N', '-e', q])
        if r.returncode:
            raise CNM('mysql: ' + r.stderr)
        return r.stdout

    def stop(self):
        """Stop the servers and remove the sites and the database. The logs stay."""
        for site in self.sites:
            site.stop()
        if self.mysqld:
            self.mysqld.terminate()
            self.mysqld.wait(timeout=120)
            self.mysqld = None
        for name in os.listdir(self.work):
            path = os.path.join(self.work, name)
            if os.path.isdir(path):
                shutil.rmtree(path)

    def logs(self):
        """The request logs of the sites."""
        return [f for f in glob.glob(self.work + '/*.log') if not f.endswith('mysqld.log')]


class Site:
    def __init__(self, world, name, token_constant=True):
        """token_constant False: the site gets no token from wp-config.php."""
        self.w, self.name = world, name
        self.token_constant = token_constant
        self.dir = '%s/%s' % (world.work, name)
        self.log = '%s/%s.log' % (world.work, name)
        self.db = 'live_' + name
        s = socket.socket()
        s.bind(('127.0.0.1', 0))
        self.port = s.getsockname()[1]
        s.close()
        self.url = 'http://127.0.0.1:%d' % self.port
        self.server = None
        self.opener = None
        self.password = secrets.token_hex(12)
        world.sites.append(self)

    def config(self):
        with open(self.dir + '/wp-config.php', 'w') as f:
            f.write("<?php\ndefine('DB_NAME','%s');define('DB_USER','root');define('DB_PASSWORD','');define('DB_HOST','localhost:%s');\n" % (self.db, self.w.sock))
            if self.token_constant:
                f.write("define('CLOUDFLARE_API_KEY', trim(file_get_contents('%s')));\n" % api.TOKEN_FILE[0])
            f.write("define('SKYPHUSION_LIVE_LOG','%s');\n" % self.log)
            f.write("define('DISABLE_WP_CRON',true);define('AUTOMATIC_UPDATER_DISABLED',true);define('WP_DEBUG',true);define('WP_DEBUG_DISPLAY',false);define('WP_DEBUG_LOG',true);\n")
            # Fixtures, equal in a copy of a site.
            for k in ('AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'):
                f.write("define('%s','fixture-%s-%s');\n" % (k, k, self.w.prefix))
            f.write("$table_prefix='wp_';\nif(!defined('ABSPATH'))define('ABSPATH',__DIR__.'/');\nrequire_once ABSPATH.'wp-settings.php';\n")

    def wp(self, *args, ok=True, stdin=None):
        r = self.w.wp(['--path=' + self.dir, '--url=' + self.url] + list(args), input=stdin)
        if ok and r.returncode:
            raise CNM('%s: wp %s: %s %s' % (self.name, api.head(' '.join(args), 80), api.tail(r.stdout, 300), api.tail(r.stderr, 300)))
        return r.stdout + (r.stderr if r.returncode else '')

    def post_id(self, title):
        """The id of the one published post with this title.

        Not a search: a search also reads pages, and it can match the port
        number in a link of the sample page.
        """
        found = self.w.sql("SELECT ID FROM %s.wp_posts WHERE post_type='post' AND post_status='publish' AND post_title='%s'" % (self.db, title)).split()
        if len(found) != 1:
            raise CNM('%s: %d posts with the title %s' % (self.name, len(found), title))
        return found[0]

    def php(self, code, **kw):
        return self.wp('--user=admin', 'eval', code, **kw)

    def install(self, zipname='new', settings=None, embed_index=None, posts=0, long_passages=0):
        shutil.copytree(self.w.work + '/wordpress', self.dir)
        self.w.sql('CREATE DATABASE ' + self.db)
        self.config()
        self.wp('core', 'install', '--title=live', '--admin_user=admin', '--admin_email=admin@example.invalid', '--skip-email', '--prompt=admin_password', stdin=self.password + '\n')
        os.makedirs(self.dir + '/wp-content/mu-plugins', exist_ok=True)
        shutil.copy(HERE + '/mu.php', self.dir + '/wp-content/mu-plugins/live.php')
        self.wp('plugin', 'install', '%s/%s.zip' % (self.w.work, zipname), '--activate')
        if posts or long_passages:
            self.php("for($i=1;$i<=%d;$i++){wp_insert_post(array('post_title'=>'live post '.$i,'post_content'=>'The lighthouse keeper number '.$i.' counts the gulls and writes the weather in a green book.','post_status'=>'publish'));}" % posts)
            if long_passages:
                self.php("$t='';for($i=0;$i<%d;$i++){$t.='Chapter '.$i.'. '.str_repeat('The ferry crosses the grey water with a load of salt and timber. ',6).\"\\n\\n\";}wp_insert_post(array('post_title'=>'live long','post_content'=>$t,'post_status'=>'publish'));" % long_passages)
        self.settings(dict({'account_id': api.ACCOUNT[0]}, **(settings or {})))
        if embed_index:
            self.php("$c=get_option(skyphusion_ai_embed_option_name(),array());$c=is_array($c)?$c:array();update_option(skyphusion_ai_embed_option_name(),array_merge($c,array('index'=>'%s','enabled'=>1)));" % embed_index)

    def settings(self, values):
        j = json.dumps(values)
        self.php("$v=json_decode('%s',true);$_POST['skyphusion_ai_settings']=$v;update_option('skyphusion_ai_settings',array_merge(skyphusion_ai_settings(),$v));" % j)

    def copy(self, name):
        c = Site(self.w, name, self.token_constant)
        shutil.copytree(self.dir, c.dir)
        self.w.sql('CREATE DATABASE ' + c.db)
        d = run(['mysqldump', '--no-defaults', '--socket=' + self.w.sock, '-uroot', self.db], text=False, check=True)
        run(['mysql', '--no-defaults', '--socket=' + self.w.sock, '-uroot', c.db], text=False, input=d.stdout, check=True)
        c.password = self.password
        c.config()
        self.w.sql("UPDATE %s.wp_options SET option_value='%s' WHERE option_name IN ('home','siteurl')" % (c.db, c.url))
        return c

    def serve(self):
        env = safety.child_env(PHP_CLI_SERVER_WORKERS='4')
        with open(self.log + '.server', 'w') as log:
            self.server = subprocess.Popen(['php', '-S', '127.0.0.1:%d' % self.port, '-t', self.dir], stdout=log, stderr=subprocess.STDOUT, env=env, start_new_session=True)
        if not poll(lambda: self.alive(), 30, 0.5):
            raise CNM(self.name + ': the web server did not start')

    def alive(self):
        try:
            socket.create_connection(('127.0.0.1', self.port), 1).close()
            return True
        except OSError:
            return False

    def stop(self):
        if self.server:
            try:
                os.killpg(self.server.pid, signal.SIGTERM)
            except ProcessLookupError:
                pass
            self.server.wait(timeout=30)
            self.server = None

    def http(self, path, data=None):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            with self.opener.open(self.url + path, body, timeout=600) as r:
                return r.status, r.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode('utf-8', 'replace')

    def login(self):
        jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
        self.http('/wp-login.php')
        self.http('/wp-login.php', {'log': 'admin', 'pwd': self.password, 'wp-submit': 'Log In', 'testcookie': '1', 'redirect_to': self.url + '/wp-admin/'})
        if not any(c.name.startswith('wordpress_logged_in') for c in jar):
            raise CNM(self.name + ': login failed')

    def screen(self):
        code, page = self.http('/wp-admin/options-general.php?page=cloudflare-ai-search')
        if code != 200 or 'skyphusion' not in page:
            raise CNM('%s: settings screen gave %s' % (self.name, code))
        return page

    def post_admin(self, action, fields=None, nonce_action=None):
        """POST to admin-post.php with a nonce of this session. True when it was accepted."""
        code, nonce = self.http('/wp-admin/admin-ajax.php?action=live_nonce&a=' + (nonce_action or action))
        if code != 200:
            raise CNM('%s: no nonce (%s)' % (self.name, code))
        data = dict({'action': action, '_wpnonce': nonce.strip()}, **(fields or {}))
        code, page = self.http('/wp-admin/admin-post.php', data)
        return code == 200 and 'link you followed has expired' not in page

    def rows(self, since=0):
        if not os.path.exists(self.log):
            return []
        with open(self.log) as f:
            return [json.loads(line) for line in f if line.strip()][since:]

    def mark(self):
        return len(self.rows())

    def embed(self, *args, ok=False):
        return self.wp('skyphusion-ai', 'embed', *args, ok=ok)

    def fill(self):
        out = ''
        for _ in range(40):
            api.stopped()
            out = self.embed('run', '--batch=200')
            if 'embed_state=ran' in out:
                return out
            if 'embed_state=wait' in out:
                time.sleep(15)
            elif 'embed_step=' not in out:
                break
        raise CNM(self.name + ': the run did not finish: ' + api.tail(out, 300))

    def cron_due(self):
        self.wp('cron', 'event', 'run', '--due-now', ok=False)


# ---------------------------------------------------------------- reads of the logs and the index

def last_mutation(world, index):
    """The newest mutation id the plugin got for this index, from every site log."""
    best = (0, None)
    for f in world.logs():
        with open(f) as fh:
            for line in fh:
                r = json.loads(line) if line.startswith('{') else {}
                if r.get('mutation') and '/indexes/%s/' % index in r['url'] and r['t'] > best[0]:
                    best = (r['t'], r['mutation'])
    return best[1]


def settled(world, index, seconds=600):
    """Wait until Vectorize has processed the last mutation the plugin was given."""
    want = last_mutation(world, index)
    if want and not poll(lambda: get('/vectorize/v2/indexes/%s/info' % index).get('processedUpToMutation') == want, seconds, 5):
        raise CNM('index %s did not process mutation %s' % (index, want))
    # The list can be behind processedUpToMutation: want three equal reads in 40 s.
    seen = []

    def stable():
        ids = vector_ids(index)
        seen.append(ids if len(ids) == get('/vectorize/v2/indexes/%s/info' % index).get('vectorCount') else None)
        return len(seen) > 2 and seen[-1] is not None and seen[-1] == seen[-2] == seen[-3]

    if not poll(stable, seconds, 20):
        raise CNM('index %s did not settle' % index)
    return seen[-1]


def snapshot(world, index, worker='skyphusion-ai'):
    ids = settled(world, index)
    sample = ids[::max(1, len(ids) // 20)][:20]
    info = get('/vectorize/v2/indexes/%s/info' % index)
    scripts = [s for s in get('/workers/scripts') if s['id'] == worker]
    return {
        'count': len(ids),
        'ids': hashlib.sha256('\n'.join(ids).encode()).hexdigest(),
        'sample': hashlib.sha256(json.dumps(by_ids(index, sample), sort_keys=True).encode()).hexdigest(),
        'mutation': info.get('processedUpToMutation'),
        'etag': scripts[0].get('etag') if scripts else None,
        'modified': scripts[0].get('modified_on') if scripts else None,
        'bindings': json.dumps(sorted(get('/workers/scripts/%s/settings' % worker).get('bindings', []), key=lambda b: b['name']), sort_keys=True) if scripts else None,
        'schedules': json.dumps(get('/workers/scripts/%s/schedules' % worker), sort_keys=True) if scripts else None,
    }


def mutating(row):
    # A row of a cron event has no URL, so look at the kind of row first.
    if row['ev'] != 'send':
        return False
    u, m = row['url'], row['method']
    if m == 'GET' or 'api.cloudflare.com' not in u:
        return False
    if '/vectorize/' in u:
        return not u.split('?')[0].endswith(('/query', '/get_by_ids'))
    return '/workers/' in u


def changes(rows):
    return [r for r in rows if mutating(r)]


def ai_calls(rows):
    return [r for r in rows if r['ev'] == 'send' and ('/ai/run' in r['url'] or '/workers-ai/' in r['url'] or '/chat/completions' in r['url'])]


def short(rows):
    return [(r['method'], r['url'].split('/accounts/%s' % api.ACCOUNT[0])[-1]) for r in rows][:6]


def status_value(text, key):
    m = re.search(r'^%s=(.*)$' % key, text, re.M)
    v = m.group(1).strip() if m else None
    return None if v == 'none' else v

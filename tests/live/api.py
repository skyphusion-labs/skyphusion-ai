"""Output, results, and the Cloudflare API of the one test account."""
import json
import re
import subprocess
import threading
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request

import safety

RESULTS = []
LOCK = threading.Lock()
# Set on a signal. run() and poll() then stop the groups, so that the teardown
# does not race them.
STOP = threading.Event()
SHA = ['']
ACCOUNT = ['']
TOKEN_FILE = ['']
# Resources that a run made, so that the teardown can delete them.
MADE = {'vectorize': set(), 'gateways': set()}


class CNM(Exception):
    """A check could not measure."""


def configure(account, token_file):
    ACCOUNT[0], TOKEN_FILE[0] = account, token_file


def token():
    with open(TOKEN_FILE[0]) as f:
        return f.read().strip()


def redact(text):
    """No token, account id or workers.dev subdomain in the output."""
    text = str(text)
    if TOKEN_FILE[0]:
        text = text.replace(token(), '[token]')
    if ACCOUNT[0]:
        text = text.replace(ACCOUNT[0], '[account]')
    return re.sub(r'\.[a-z0-9-]+\.workers\.dev', '.[subdomain].workers.dev', text)


def head(text, n):
    """The first n characters. Redact first: redact() does not find a part of a value."""
    return redact(text)[:n]


def tail(text, n):
    """The last n characters. Redact first: redact() does not find a part of a value."""
    return redact(text)[-n:]


def say(msg):
    with LOCK:
        print(redact('%s %s' % (time.strftime('%H:%M:%S'), msg)), flush=True)


def result(state, name, detail=''):
    detail = redact(detail)
    with LOCK:
        RESULTS.append((state, name, detail))
    say('%s %s [%s] %s' % (state, name, SHA[0], detail))


def check(name, ok, detail=''):
    result('PASS' if ok else 'FAIL', name, '' if ok else head(detail, 400))
    return ok


def cnm(name, why):
    result('CNM', name, 'could not measure: ' + head(why, 400))


def stopped():
    if STOP.is_set():
        raise CNM('the run was interrupted')


def url(path):
    return 'https://api.cloudflare.com/client/v4/accounts/' + ACCOUNT[0] + path


def cf(method, path, body=None, raw=False, content_type='application/json'):
    req = urllib.request.Request(url(path), method=method)
    req.add_header('Authorization', 'Bearer ' + token())
    data = None
    if body is not None:
        data = body if isinstance(body, bytes) else json.dumps(body).encode()
        req.add_header('Content-Type', content_type)
    for attempt in range(4):
        try:
            with urllib.request.urlopen(req, data, timeout=60) as r:
                code, out = r.status, r.read()
        except urllib.error.HTTPError as e:
            code, out = e.code, e.read()
        except OSError as e:
            code, out = 0, str(e).encode()
        except ValueError:
            # The message of this error can hold a header value, so drop it.
            raise CNM('the request was not sent: a value in it is not valid') from None
        if method == 'GET' and (code == 0 or code >= 500 or code == 429):
            time.sleep(2 ** attempt)
            continue
        break
    if raw:
        return code, out
    try:
        return code, json.loads(out)
    except ValueError:
        return code, {'success': False, 'raw': head(out.decode('utf-8', 'replace'), 200)}


def get(path):
    code, d = cf('GET', path)
    if code != 200:
        raise CNM('GET %s gave %s' % (path, code))
    return d['result']


def gateways():
    found = []
    for page in range(1, 21):
        rows = get('/ai-gateway/gateways?per_page=50&page=%d' % page) or []
        found += [x['id'] for x in rows]
        if len(rows) < 50:
            return sorted(found)
    raise CNM('more gateways than the list can read')


def inventory():
    return {
        'vectorize': sorted(x['name'] for x in (get('/vectorize/v2/indexes') or [])),
        'workers': sorted(x['id'] for x in (get('/workers/scripts') or [])),
        'gateways': gateways(),
    }


def worker_exists(name):
    """Read one Worker by name. Only a clear "not found" reply is a no."""
    code, d = cf('GET', '/workers/scripts/%s/settings' % name)
    if code == 200:
        return True
    errors = d.get('errors') if isinstance(d, dict) else None
    first = errors[0] if isinstance(errors, list) and errors else None
    # 10007 is the Cloudflare code for a script that is not on the account.
    if code == 404 and isinstance(first, dict) and first.get('code') == 10007:
        return False
    raise CNM('the read of the Worker %s gave %s' % (name, code))


def create_index(name, dimensions, metric='cosine'):
    MADE['vectorize'].add(name)
    return cf('POST', '/vectorize/v2/indexes', {'name': name, 'config': {'dimensions': dimensions, 'metric': metric}})


def create_gateway(name, **settings):
    """An authenticated gateway that collects logs."""
    body = {'id': name, 'authentication': True, 'collect_logs': True, 'cache_invalidate_on_update': False, 'cache_ttl': 0, 'rate_limiting_interval': 0, 'rate_limiting_limit': 0, 'rate_limiting_technique': 'fixed'}
    body.update(settings)
    MADE['gateways'].add(name)
    code, d = cf('POST', '/ai-gateway/gateways', body)
    if code not in (200, 201):
        raise CNM('the gateway was not made: %s %s' % (code, head(json.dumps(d), 300)))


def poll(fn, seconds=300, step=3):
    end = time.time() + seconds
    while True:
        stopped()
        v = fn()
        if v:
            return v
        if time.time() > end:
            return v
        time.sleep(step)


def vector_ids(index):
    ids, cursor = [], ''
    while True:
        r = get('/vectorize/v2/indexes/%s/list?count=1000%s' % (index, '&cursor=' + urllib.parse.quote(cursor) if cursor else ''))
        ids += [v['id'] for v in r.get('vectors', [])]
        cursor = r.get('nextCursor') or ''
        if not r.get('isTruncated') or not cursor:
            return sorted(ids)


def by_ids(index, ids):
    code, d = cf('POST', '/vectorize/v2/indexes/%s/get_by_ids' % index, {'ids': ids})
    if code != 200:
        raise CNM('get_by_ids gave %s' % code)
    return sorted(d['result'], key=lambda v: v['id'])


def run(cmd, **kw):
    stopped()
    kw.setdefault('capture_output', True)
    kw.setdefault('text', True)
    kw.setdefault('timeout', 900)
    kw['env'] = safety.child_env(kw.get('env'))
    return subprocess.run(cmd, **kw)


def guard(name, fn, *a):
    """Run one step. A step that raises gives "could not measure", and None."""
    try:
        return fn(*a)
    except CNM as e:
        cnm(name, e)
    except Exception as e:
        cnm(name, '%s: %s %s' % (type(e).__name__, e, traceback.format_exc().strip().splitlines()[-3:]))

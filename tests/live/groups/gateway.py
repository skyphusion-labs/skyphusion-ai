"""Checks 6 to 8: calls through an authenticated AI Gateway that the run makes."""
import json
import secrets
import time

from api import CNM, cf, check, cnm, create_gateway, guard, head, poll, say, tail
from wpsite import Site, ai_calls, settled, short

DEFAULT = True
SETTLE = 200
CHECKS = [
    '6.the first embedding calls go through on the first try',
    '6.embedding call with Log prompts off goes through on the first try',
    '6.embedding call with Log prompts off has a log entry with metadata',
    '6.embedding call with Log prompts off keeps no body',
    '6.text tool call with Log prompts off goes through on the first try',
    '6.text tool call with Log prompts off has a log entry with metadata',
    '6.text tool call with Log prompts off keeps no body',
    '6.chat call with Log prompts off goes through on the first try',
    '6.chat call with Log prompts off has a log entry with metadata',
    '6.chat call with Log prompts off keeps no body',
    '6.embedding call with Log prompts on goes through on the first try',
    '6.embedding call with Log prompts on has a log entry with metadata',
    '6.embedding call with Log prompts on keeps no body',
    '6.text tool call with Log prompts on goes through on the first try',
    '6.text tool call with Log prompts on has a log entry with metadata',
    '6.text tool call with Log prompts on keeps a request and response body',
    '6.chat call with Log prompts on goes through on the first try',
    '6.chat call with Log prompts on has a log entry with metadata',
    '6.chat call with Log prompts on keeps a request and response body',
    '7.cache on the run route: MISS then HIT',
    '7.the retry headers go on the run route and the call passes',
    '7.cache skip is sent and the answer is not from the cache',
    '8.the run call to a gateway that does not exist gives 400 with 2001',
    '8.the run fallback starts and the chat fallback does not',
    '8.the notice names route, code and end time',
    '8.the next run call goes direct with no gateway header',
]


def one_call(site, code):
    m = site.mark()
    out = site.php(code, ok=False)
    rows = site.rows(m)
    sent = ai_calls(rows)
    got = [r for r in rows if r['ev'] == 'got' and any(r['url'] == s['url'] for s in sent)]
    return sent, got, out, rows


def log_bodies(gw, log_id):
    entry = poll(lambda: (lambda x: x[1].get('result') if x[0] == 200 else None)(cf('GET', '/ai-gateway/gateways/%s/logs/%s' % (gw, log_id))), 240, 10)
    if not entry:
        raise CNM('no log entry ' + log_id)
    time.sleep(5)
    codes = tuple(cf('GET', '/ai-gateway/gateways/%s/logs/%s/%s' % (gw, log_id, part), raw=True)[0] for part in ('request', 'response'))
    return entry, codes


def text_calls(tag):
    return {
        'embedding': "$r=skyphusion_ai_embed_cli_search(array('search','lighthouse','%s'));" % tag,
        'text tool': "$r=skyphusion_ai_translate('The gull sits on the post %s.','fr','en',true);var_export($r);" % tag,
        'chat': "$r=skyphusion_ai_assistant_ask('What does the lighthouse keeper count? %s',false);var_export($r);" % tag,
    }


def run(w):
    gw, ig = w.prefix + '-gw', w.prefix + '-g'
    if not guard('6.setup of the gateway', lambda: (create_gateway(gw), True)[-1]):
        return
    # A new or changed gateway setting can take some minutes to apply.
    say('the gateway %s is made, waiting %d s' % (gw, SETTLE))
    end = time.time() + SETTLE
    poll(lambda: time.time() >= end, SETTLE + 10, 5)
    g = Site(w, 'g')
    ready = guard('6.setup of the gateway site', lambda: (g.install(embed_index=ig, posts=3, settings={'gateway_id': gw}), g.settings({'chat': True}), g.php("$c=get_option(skyphusion_ai_assistant_option_name(),array());$c=is_array($c)?$c:array();$c['enabled']=1;update_option(skyphusion_ai_assistant_option_name(),$c);"), True)[-1])
    if not ready:
        return
    m = g.mark()
    g.fill()
    first = ai_calls(g.rows(m))
    got = [r for r in g.rows(m) if r['ev'] == 'got' and '/ai/run' in r['url']]
    check('6.the first embedding calls go through on the first try', len(first) > 0 and len(first) == len(got) and all(r.get('status') == 200 and r['h'].get('cf-aig-log-id') for r in got) and all(s['h'].get('cf-aig-gateway-id') == gw for s in first), (short(first), [r.get('status') for r in got]))
    settled(w, ig)
    for log_on in ('0', '1'):
        label = 'on' if log_on == '1' else 'off'
        g.settings({'log_prompts': log_on})
        for name, code in text_calls('log ' + label).items():
            title = '6.%s call with Log prompts %s' % (name, label)
            try:
                sent, got, out, rows = one_call(g, code)
                wanted = [(s, r) for s, r in zip(sent, got) if (name == 'chat') == ('/chat/completions' in s['url'])]
                if not wanted:
                    raise CNM('no call was sent: ' + tail(out, 200))
                s, r = wanted[-1]
                once = len([x for x in sent if x['url'] == s['url']]) == 1 and r.get('status') == 200
                if not check(title + ' goes through on the first try', once, (short(sent), [x.get('status') for x in got], r.get('body'))):
                    continue
                entry, codes = log_bodies(gw, r['h']['cf-aig-log-id'])
                check(title + ' has a log entry with metadata', bool(entry.get('metadata')), list(entry))
                body = log_on == '1' and name != 'embedding'
                check(title + (' keeps a request and response body' if body else ' keeps no body'), codes == ((200, 200) if body else (404, 404)), codes)
            except CNM as e:
                cnm(title, e)
    g.settings({'log_prompts': '0'})
    guard('7.cache and retry headers', check7, g)
    guard('8.gateway that does not exist', check8, g, w.prefix + '-none')


def check7(g):
    g.settings({'cache': '1', 'gateway_timeout': '8000', 'gateway_attempts': '2', 'gateway_delay': '1000', 'gateway_backoff': 'constant'})
    tag = secrets.token_hex(4)
    code = "$r=skyphusion_ai_translate('A red boat waits at quay %s.','fr','en',true);var_export($r);" % tag
    s1, r1, out, _ = one_call(g, code)
    if not s1 or not r1:
        raise CNM('no call: ' + tail(out, 200))
    time.sleep(3)
    s2, r2, _, _ = one_call(g, code)
    states = (r1[-1]['h'].get('cf-aig-cache-status'), r2[-1]['h'].get('cf-aig-cache-status'))
    check('7.cache on the run route: MISS then HIT', states == ('MISS', 'HIT'), (states, s1[-1]['h'].get('cf-aig-cache-ttl')))
    h = s1[-1]['h']
    want = {'cf-aig-request-timeout': '8000', 'cf-aig-max-attempts': '2', 'cf-aig-retry-delay': '1000', 'cf-aig-backoff': 'constant'}
    check('7.the retry headers go on the run route and the call passes', all(h.get(k) == v for k, v in want.items()) and r1[-1].get('status') == 200 and '/ai/run' in s1[-1]['url'], (h, r1[-1].get('status')))
    g.settings({'cache': '0'})
    s3, r3, _, _ = one_call(g, code)
    states = (s3[-1]['h'].get('cf-aig-skip-cache'), r3[-1].get('status'), r3[-1]['h'].get('cf-aig-cache-status'))
    check('7.cache skip is sent and the answer is not from the cache', states[0] == 'true' and states[1] == 200 and states[2] != 'HIT', states)


def check8(g, none):
    g.settings({'gateway_id': none, 'cache': '0'})
    s, r, out, _ = one_call(g, "$r=skyphusion_ai_translate('The tide turns at noon.','fr','en',true);var_export($r);")
    first = [x for x in r if x.get('status') != 200]
    body = first[0].get('body', '') if first else ''
    check('8.the run call to a gateway that does not exist gives 400 with 2001', bool(first) and first[0]['status'] == 400 and '2001' in body, ([x.get('status') for x in r], head(body, 200)))
    state = json.loads(g.php("echo json_encode(array(skyphusion_ai_gateway_fallback_active('run'),skyphusion_ai_gateway_fallback_active('chat'),skyphusion_ai_gateway_fallback_until('run'),skyphusion_ai_gateway_notice_text(),time()));"))
    check('8.the run fallback starts and the chat fallback does not', state[0] is True and state[1] is False, state[:2])
    until = time.strftime('%Y-%m-%d %H:%M', time.gmtime(state[2]))
    text = state[3]
    check('8.the notice names route, code and end time', 'Embedding, text tool' in text and 'code 2001' in text and until + ' UTC' in text and 3400 < state[2] - state[4] <= 3600, (text, state[2] - state[4]))
    s, r, out, _ = one_call(g, "$r=skyphusion_ai_translate('The tide turns at dusk.','fr','en',true);var_export($r);")
    check('8.the next run call goes direct with no gateway header', bool(s) and not s[-1]['h'].get('cf-aig-gateway-id') and r[-1].get('status') == 200, (short(s), [x.get('status') for x in r]))

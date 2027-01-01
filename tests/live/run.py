#!/usr/bin/env python3
"""Live tests of the plugin against a Cloudflare test account.

usage: python3 tests/live/run.py [--ref REF] [--list] [group ...]

Exit 0: each check passed. Exit 1: a check failed. Exit 2: the run was refused,
or a check could not measure. See AGENTS.md for the settings.
"""
import argparse
import importlib
import os
import pkgutil
import re
import secrets
import shutil
import signal
import sys
import tempfile
import threading
import time

sys.dont_write_bytecode = True
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import api  # noqa: E402
import safety  # noqa: E402
from api import CNM, check, cnm, guard, say  # noqa: E402
from wpsite import REPO, World  # noqa: E402

WORKER = 'skyphusion-ai'


def load_groups():
    names = sorted(m.name for m in pkgutil.iter_modules([HERE + '/groups']))
    return {name: importlib.import_module('groups.' + name) for name in names}


def in_turn(wanted, groups):
    """The groups that start together, then each LAST group alone."""
    last = [n for n in wanted if getattr(groups[n], 'LAST', False)]
    first = [n for n in wanted if n not in last]
    return [batch for batch in [first] + [[n] for n in last] if batch]


def missing_tools():
    tools = ['git', 'php', 'mysqld', 'mysql', 'mysqladmin', 'mysqldump', os.environ.get('SKYPHUSION_LIVE_WP') or 'wp']
    return [t for t in tools if not shutil.which(t)]


def teardown(w, base):
    """Delete what this run made. A thing that was there before the run stays."""
    made = set(api.MADE['vectorize'])
    for path in w.logs():
        made |= indexes_named(path)
    now = api.inventory()

    def new(kind):
        return sorted(set(now[kind]) - set(base[kind]))

    def delete(what, path):
        say('delete %s: %s' % (what, api.cf('DELETE', path)[0]))

    for script in new('workers'):
        # The run was refused if this Worker was there at the start.
        if script == WORKER:
            guard('R.delete the Worker', delete, 'Worker ' + script, '/workers/scripts/%s?force=true' % script)
    for index in new('vectorize'):
        if index in made or index.startswith(w.prefix + '-'):
            guard('R.delete an index', delete, 'index ' + index, '/vectorize/v2/indexes/' + index)
    for gateway in new('gateways'):
        if gateway in api.MADE['gateways'] or gateway.startswith(w.prefix + '-'):
            guard('R.delete a gateway', delete, 'gateway ' + gateway, '/ai-gateway/gateways/' + gateway)


def indexes_named(path):
    """The index names in the requests of one site."""
    found = set()
    with open(path) as f:
        for line in f:
            found.update(re.findall(r'/vectorize/v2/indexes/([A-Za-z0-9_-]+)', line.replace('\\/', '/')))
    return found


def read_back(base):
    """Say what is left on the account."""
    api.poll(lambda: api.inventory() == base, 120, 5)
    now = api.inventory()
    for kind in sorted(base):
        left = sorted(set(now[kind]) - set(base[kind]))
        gone = sorted(set(base[kind]) - set(now[kind]))
        say('account read-back, %s: %d now, %d before; left by the run %s; missing %s' % (kind, len(now[kind]), len(base[kind]), left or 'none', gone or 'none'))
    check('R.the account is back to the list taken before the run', now == base, 'see the read-back lines')


def report(work, sha):
    states = [r[0] for r in api.RESULTS]
    with open(work + '/results.txt', 'w') as f:
        f.write('sha %s\n' % sha + ''.join('%s %s %s\n' % r for r in api.RESULTS))
    say('PASS %d FAIL %d "could not measure" %d, results %s/results.txt' % (states.count('PASS'), states.count('FAIL'), states.count('CNM'), work))
    if 'FAIL' in states:
        return 1
    return 2 if 'CNM' in states or 'PASS' not in states else 0


def main(argv=None):
    parser = argparse.ArgumentParser(description='Live tests against a Cloudflare test account.')
    parser.add_argument('--ref', default='HEAD', help='the commit whose release zip is tested')
    parser.add_argument('--list', action='store_true', help='print the groups and their checks')
    parser.add_argument('group', nargs='*', help='the groups to run; the default ones when none is named')
    args = parser.parse_args(argv)
    groups = load_groups()
    if args.list:
        for name, module in groups.items():
            print('%s%s\n  %s' % (name, '' if module.DEFAULT else ' (only when named)', '\n  '.join(module.CHECKS)))
        return 0
    wanted = args.group or [n for n, m in groups.items() if m.DEFAULT]
    unknown = [n for n in wanted if n not in groups]
    if unknown:
        parser.error('no group ' + ', '.join(unknown))

    # The account gate comes first: nothing above or in it uses the network.
    try:
        account, token_file = safety.load(os.environ)
    except safety.Refused as e:
        print('refused: %s' % e)
        return 2
    missing = missing_tools()
    if missing:
        print('could not measure: not found: ' + ', '.join(missing))
        return 2
    rev = api.run(['git', '-C', REPO, 'rev-parse', '--verify', '--quiet', args.ref + '^{commit}'])
    if rev.returncode:
        print('could not measure: no commit ' + args.ref)
        return 2
    sha = rev.stdout.strip()
    api.SHA[0] = sha[:7]
    api.configure(account, token_file)
    try:
        base = api.inventory()
        # The list can be in pages, so also read the Worker by its name.
        there = api.worker_exists(WORKER)
    except CNM as e:
        print(api.redact('could not measure: the account cannot be read: %s' % e))
        return 2
    if there or WORKER in base['workers']:
        print('refused: the account has a Worker named %s. The run would replace it.' % WORKER)
        return 2

    parent = os.environ.get('SKYPHUSION_LIVE_WORK') or None
    if parent:
        os.makedirs(parent, exist_ok=True)
    work = os.path.abspath(tempfile.mkdtemp(prefix='sai-live-', dir=parent))
    w = World(work, sha, 'live-' + secrets.token_hex(3))
    if len(w.sock) > 103:
        os.rmdir(work)
        print('could not measure: the work folder path is too long for a database socket. Set SKYPHUSION_LIVE_WORK.')
        return 2
    for number in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(number, lambda *a: api.STOP.set())
    started = time.time()
    say('commit %s, groups %s, work folder %s' % (sha, ' '.join(wanted), work))
    say('account before the run: %s' % ', '.join('%d %s' % (len(v), k) for k, v in sorted(base.items())))
    threads = []
    try:
        w.start()
        for batch in in_turn(wanted, groups):
            api.stopped()
            threads = [threading.Thread(target=guard, args=(name + ' group', groups[name].run, w)) for name in batch]
            for t in threads:
                t.start()
            while any(t.is_alive() for t in threads):
                time.sleep(1)
    except Exception as e:
        cnm('setup', '%s: %s' % (type(e).__name__, e))
    finally:
        for number in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
            signal.signal(number, signal.SIG_IGN)
        for t in threads:
            t.join()
        api.STOP.clear()
        for site in w.sites:
            guard('R.stop a web server', site.stop)
        guard('R.delete what the run made', teardown, w, base)
        guard('R.the account is back to the list taken before the run', read_back, base)
        guard('R.remove the sites and the database', w.stop)
        done = {name for _, name, _ in api.RESULTS}
        for group in wanted:
            for title in groups[group].CHECKS:
                if title not in done:
                    cnm(title, 'the check did not run')
    say('%d s' % (time.time() - started))
    return report(work, sha)


if __name__ == '__main__':
    sys.exit(main())

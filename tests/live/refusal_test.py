#!/usr/bin/env python3
"""The live runner refuses an account that is not a test account, with no network.

usage: python3 tests/live/refusal_test.py
"""
import contextlib
import io
import os
import socket
import subprocess
import sys
import tempfile
import traceback
import unittest
import urllib.request
from unittest import mock

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import api  # noqa: E402
import run  # noqa: E402
import safety  # noqa: E402
import wpsite  # noqa: E402

LISTED = '0' * 31 + '1'
OTHER = '0' * 31 + '2'
# The names that choose a token or an account. Written here a second time, so
# that a name that is removed from safety.py makes the tests fail.
CHOOSERS = ('CLOUDFLARE_API_KEY', 'CLOUDFLARE_ACCOUNT_ID', 'SKYPHUSION_AI_API_KEY')
REAL_URLOPEN = urllib.request.urlopen


class Network(BaseException):
    """Not an Exception, so that the runner cannot catch it."""


class Started(BaseException):
    """A stub saw the start of a server. It holds the environment."""

    def __init__(self, env):
        super().__init__()
        self.env = env


def started(*args, **kwargs):
    raise Started(kwargs.get('env'))


def no_network(*args, **kwargs):
    raise Network()


class RefusalTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.token = os.path.join(self.dir.name, 'token')
        with open(self.token, 'w') as f:
            f.write('not-a-real-token\n')
        self.missing = os.path.join(self.dir.name, 'no-such-list')
        for target, name in ((urllib.request, 'urlopen'), (socket.socket, 'connect'), (socket, 'create_connection'), (subprocess, 'Popen')):
            patcher = mock.patch.object(target, name, no_network)
            patcher.start()
            self.addCleanup(patcher.stop)

    def env(self, account=LISTED, **more):
        env = {safety.ACCOUNT_VAR: account, safety.TOKEN_FILE_VAR: self.token, safety.LIST_FILE_VAR: self.missing}
        env.update(more)
        return env

    def main(self, env):
        out = io.StringIO()
        with mock.patch.dict(os.environ, env, clear=True), contextlib.redirect_stdout(out):
            code = run.main([])
        return code, out.getvalue()

    def assertRefused(self, env, words):
        code, out = self.main(env)
        self.assertEqual(code, 2, out)
        self.assertIn('refused: ', out)
        self.assertIn(words, out)
        self.assertNotIn('not-a-real-token', out)

    def test_no_list(self):
        self.assertRefused(self.env(), 'there is no list of test accounts')

    def test_empty_variable(self):
        self.assertRefused(self.env(**{safety.LIST_VAR: ''}), 'is empty')

    def test_file_with_comments_only(self):
        path = os.path.join(self.dir.name, 'list')
        with open(path, 'w') as f:
            f.write('# %s\n\n' % LISTED)
        self.assertRefused(self.env(**{safety.LIST_FILE_VAR: path}), 'is empty')

    def test_account_not_in_the_list(self):
        self.assertRefused(self.env(OTHER, **{safety.LIST_VAR: LISTED}), 'is not in the list')

    def test_no_account(self):
        self.assertRefused(self.env('', **{safety.LIST_VAR: LISTED}), 'is not set to an account id')

    def test_control_a_listed_account_reaches_the_guarded_calls(self):
        # Proves that the stubs can see a run that goes on.
        with self.assertRaises(Network):
            with mock.patch.object(run, 'missing_tools', return_value=[]):
                self.main(self.env(**{safety.LIST_VAR: '%s, %s' % (OTHER, LISTED)}))

    def token_file(self, text):
        with open(self.token, 'w') as f:
            f.write(text)
        return self.env(**{safety.LIST_VAR: LISTED})

    def test_token_with_an_account(self):
        env = self.token_file('%s:not-a-real-token\n' % OTHER)
        with self.assertRaisesRegex(safety.Refused, 'holds a colon'):
            safety.load(env)

    def test_token_with_two_lines(self):
        env = self.token_file('not-a-real\ntoken\n')
        with self.assertRaisesRegex(safety.Refused, 'white space'):
            safety.load(env)

    def test_request_error_holds_no_header_value(self):
        self.token_file('not-a-real\ntoken\n')
        self.configure()
        with mock.patch.object(urllib.request, 'urlopen', REAL_URLOPEN):
            with self.assertRaises(api.CNM) as caught:
                api.cf('GET', '/workers/scripts')
        shown = ''.join(traceback.format_exception(caught.exception))
        self.assertNotIn('not-a-real', shown)

    def configure(self):
        before = api.ACCOUNT[0], api.TOKEN_FILE[0]
        self.addCleanup(api.configure, *before)
        api.configure(LISTED, self.token)

    def choosers(self):
        """An operator shell that has each name set."""
        return mock.patch.dict(os.environ, {name: OTHER + ':not-a-real-token' for name in CHOOSERS})

    def assertClean(self, env):
        self.assertIsNotNone(env, 'the child inherits the environment')
        self.assertIn('PATH', env)
        self.assertEqual([n for n in CHOOSERS if n in env], [])

    def test_child_environment_of_a_command(self):
        with self.choosers(), mock.patch.object(subprocess, 'run', started):
            for kw in ({}, {'env': dict(os.environ)}):
                with self.assertRaises(Started) as caught:
                    api.run(['wp'], **kw)
                self.assertClean(caught.exception.env)

    def test_child_environment_of_the_database_server(self):
        world = wpsite.World(self.dir.name, 'HEAD', 'live-x')
        with self.choosers(), mock.patch.object(wpsite, 'run'), mock.patch.object(subprocess, 'Popen', started):
            with self.assertRaises(Started) as caught:
                world.start()
        self.assertClean(caught.exception.env)

    def test_child_environment_of_the_web_server(self):
        site = wpsite.Site(wpsite.World(self.dir.name, 'HEAD', 'live-x'), 'a')
        with self.choosers(), mock.patch.object(subprocess, 'Popen', started):
            with self.assertRaises(Started) as caught:
                site.serve()
        self.assertClean(caught.exception.env)
        self.assertEqual(caught.exception.env['PHP_CLI_SERVER_WORKERS'], '4')

    def worker_read(self, code, reply):
        """The run up to the read of the Worker, with an account that lists none."""
        self.configure()
        empty = {'vectorize': [], 'workers': [], 'gateways': []}
        rev = subprocess.CompletedProcess([], 0, 'a' * 40 + '\n', '')
        with mock.patch.object(run, 'missing_tools', return_value=[]), mock.patch.object(api, 'run', return_value=rev), mock.patch.object(api, 'inventory', return_value=empty), mock.patch.object(api, 'cf', return_value=(code, reply)), mock.patch.object(run.tempfile, 'mkdtemp', no_network):
            return self.main(self.env(**{safety.LIST_VAR: LISTED}))

    def test_worker_found_by_name(self):
        code, out = self.worker_read(200, {'success': True})
        self.assertEqual(code, 2, out)
        self.assertIn('has a Worker named', out)

    def test_worker_read_not_clear(self):
        for status, reply in ((403, {'errors': [{'code': 10000}]}), (404, {'success': False}), (0, {})):
            code, out = self.worker_read(status, reply)
            self.assertEqual(code, 2, out)
            self.assertIn('could not measure', out)

    def test_control_worker_not_found_goes_on(self):
        with self.assertRaises(Network):
            self.worker_read(404, {'errors': [{'code': 10007}]})

    def assertNoPart(self, text, *values):
        parts = [v[i:i + 8] for v in values for i in range(len(v) - 7)]
        self.assertEqual([p for p in parts if p in text], [])

    def test_cut_across_the_account_and_the_token(self):
        account = '0123456789abcdef' * 2
        token = 'Tk9-' * 10
        with open(self.token, 'w') as f:
            f.write(token)
        self.addCleanup(api.configure, api.ACCOUNT[0], api.TOKEN_FILE[0])
        api.configure(account, self.token)
        self.addCleanup(api.RESULTS.clear)
        pad = 'y' * 500
        # The first cut of check() and cnm() is in the value. So is the cut of Site.wp().
        front = [pad[:390] + v + pad for v in (account, token)]
        back = [pad + v + pad[:290] for v in (account, token)]
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            for text in front:
                api.check('c', False, text)
                api.cnm('c', text)
        seen = out.getvalue() + str(api.RESULTS)
        seen += ''.join(api.head(t, 400) for t in front) + ''.join(api.tail(t, 300) for t in back)
        site = wpsite.Site(wpsite.World(self.dir.name, 'HEAD', 'live-x'), 'a')
        for text in back:
            done = subprocess.CompletedProcess([], 1, text, text)
            with mock.patch.object(wpsite, 'run', return_value=done):
                with self.assertRaises(api.CNM) as caught:
                    site.wp('option', 'get', 'x')
            seen += str(caught.exception)
        self.assertNoPart(seen, account, token)

    def test_list_file(self):
        path = os.path.join(self.dir.name, 'list')
        with open(path, 'w') as f:
            f.write('# test accounts\n%s  # one\n' % LISTED)
        self.assertEqual(safety.load(self.env(**{safety.LIST_FILE_VAR: path}))[0], LISTED)


if __name__ == '__main__':
    unittest.main()

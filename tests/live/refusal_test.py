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
import unittest
import urllib.request
from unittest import mock

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import run  # noqa: E402
import safety  # noqa: E402

LISTED = '0' * 31 + '1'
OTHER = '0' * 31 + '2'


class Network(BaseException):
    """Not an Exception, so that the runner cannot catch it."""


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

    def test_list_file(self):
        path = os.path.join(self.dir.name, 'list')
        with open(path, 'w') as f:
            f.write('# test accounts\n%s  # one\n' % LISTED)
        self.assertEqual(safety.load(self.env(**{safety.LIST_FILE_VAR: path}))[0], LISTED)


if __name__ == '__main__':
    unittest.main()

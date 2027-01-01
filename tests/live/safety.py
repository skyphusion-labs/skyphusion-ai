"""Read the configuration, and refuse an account that is not a test account.

This module makes no network request. The runner calls load() before it does
anything else.
"""
import os
import re

ACCOUNT_VAR = 'SKYPHUSION_LIVE_ACCOUNT_ID'
TOKEN_FILE_VAR = 'SKYPHUSION_LIVE_TOKEN_FILE'
LIST_VAR = 'SKYPHUSION_LIVE_TEST_ACCOUNTS'
LIST_FILE_VAR = 'SKYPHUSION_LIVE_TEST_ACCOUNTS_FILE'
# In .gitignore. The list is never committed.
DEFAULT_LIST_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'test-accounts.local')

ID = re.compile(r'\A[0-9a-f]{32}\Z')
TOKEN = re.compile(r'\A[A-Za-z0-9_-]+\Z')
# The names that the plugin or the WordPress AI Client reads from the
# environment to choose a token or an account. No child process gets them.
CHILD_DROPS = ('CLOUDFLARE_API_KEY', 'CLOUDFLARE_ACCOUNT_ID', 'SKYPHUSION_AI_API_KEY')


class Refused(Exception):
    pass


def child_env(base=None, **more):
    """The environment of a child process. base is os.environ when not given."""
    env = dict(os.environ if base is None else base, **more)
    for name in CHILD_DROPS:
        env.pop(name, None)
    return env


def test_accounts(env, default_file=DEFAULT_LIST_FILE):
    """The account ids that a run may change. The variable wins over the file."""
    if LIST_VAR in env:
        text = env[LIST_VAR]
    else:
        path = env.get(LIST_FILE_VAR) or default_file
        try:
            with open(path) as f:
                text = f.read()
        except OSError:
            raise Refused('there is no list of test accounts. Set %s or %s.' % (LIST_VAR, LIST_FILE_VAR))
    words = re.split(r'[\s,]+', re.sub(r'#[^\n]*', '', text))
    return [w for w in words if w]


def load(env, default_file=DEFAULT_LIST_FILE):
    """Return (account id, token file path). Raise Refused before any request."""
    account = env.get(ACCOUNT_VAR, '')
    if not ID.match(account):
        raise Refused('%s is not set to an account id.' % ACCOUNT_VAR)
    allowed = test_accounts(env, default_file)
    if not allowed:
        raise Refused('the list of test accounts is empty.')
    if account not in allowed:
        raise Refused('the account in %s is not in the list of test accounts.' % ACCOUNT_VAR)
    path = env.get(TOKEN_FILE_VAR, '')
    if not path:
        raise Refused('%s is not set. It is the path of a file that holds the API token.' % TOKEN_FILE_VAR)
    path = os.path.abspath(os.path.expanduser(path))
    # The path goes into a quoted PHP string in the config of each test site.
    if "'" in path or '\\' in path:
        raise Refused('the token file path must not hold a quote or a backslash.')
    try:
        with open(path) as f:
            token = f.read().strip()
    except (OSError, UnicodeError):
        raise Refused('the token file cannot be read.')
    if not token:
        raise Refused('the token file is empty.')
    # The plugin reads account-id:token as a second account.
    if ':' in token:
        raise Refused('the token file holds a colon. It must hold only the API token.')
    if not TOKEN.match(token):
        raise Refused('the token file holds white space, a control character, or another character that a token does not have.')
    return account, path

# Skyphusion AI

This file is the guide for any coding agent and any contributor. Follow it.

## What this project is

Skyphusion AI is a WordPress plugin. The license is GPL-2.0-or-later. It connects WordPress and WooCommerce to Cloudflare Workers AI, AI Gateway, and AI Search. The visitor page does not hold an API token. Read [README.md](README.md) and `readme.txt`.

The release names use `skyphusion-ai` and `skyphusion_ai_`. That covers the zip directory, the main file, the function prefix, the option key, and the WP-CLI command. `includes/deprecated.php` keeps the old `cloudflare_ai_search_*` and `cloudflare_ai_provider_*` names for one release. No other shipped file calls an old function name. Leave that file until the storefront has moved. Do not change the shipped prefix as a side effect.

The optional assistant Worker script name is `skyphusion-ai`. The source file is `worker/index.js`. This repo has no Wrangler config. `wp skyphusion-ai worker deploy` uses the same deploy as the settings button.

The version of record is the plugin header and the latest `v*` tag.

## Gates

Run these before a pull request:

```bash
php tests/endpoint-test.php
bash tests/phpcs.sh
bash tests/php-lint.sh
bash tests/plugin-check.sh
bash tests/assistant-a11y.sh
```

CI job `ci` runs the endpoint test, the assistant accessibility page, and the coding-standards gate. See [`.github/workflows/ci.yml`](.github/workflows/ci.yml). CI job `coverage` runs `php -l` on tracked PHP files. Do not rename the `coverage` job. That name is the required status check.

Before each release, also run the [live tests](#live-tests).

`tests/phpcs.sh` checks shipped PHP only. `tests/phpcs-baseline.txt` is the owed list. A new pair fails the gate. A higher count fails the gate. Do not raise a count to get a green run.

`bash tests/php-lint.sh` lints every tracked PHP file. It can install `tests/hooks/pre-push` as `.git/hooks/pre-push`. Do not set `core.hooksPath` to `tests/hooks`. That setting would replace another local hook. Exit 0 means the files parse. Exit 1 means a file does not parse. Exit 2 means the script could not measure. Treat exit 2 as a failed run.

Prove the lint can fail:

```bash
PHP_LINT_PLANT='uninstall.php:this is not php {' bash tests/php-lint.sh
```

That command must exit 1 and name `uninstall.php`. Without the variable, the script must exit 0.

## Assistant accessibility page

`tests/assistant-a11y.sh` opens `tests/assistant-a11y.html` in headless Chrome. The page checks the assistant live region, the duplicate-submit guard, focus retention, and the search modal focus restore. The script serves a temp copy of the repo files over http on 127.0.0.1. It needs Chrome or Chromium and `python3`. Set `ASSISTANT_A11Y_CHROME` to choose the binary. CI sets `ASSISTANT_A11Y_NO_SANDBOX=1`.

Exit 0 means `#result` starts with `PASS`. Exit 1 means the page reports `FAIL`. Exit 2 means the script could not measure. Treat exit 2 as a failed run. Do not weaken an assertion in the page to get a green run.

Prove the gate can fail:

```bash
ASSISTANT_A11Y_PLANT='assets/js/assistant-stream.js:if (sending) {=>if (false) {' bash tests/assistant-a11y.sh
```

That command must exit 1 and print `FAIL A duplicate submission sent a request.` Without the variable, the script must exit 0.

## WordPress runtime test

`tests/wp-runtime-smoke.sh` installs WordPress and WooCommerce in a temporary directory, installs the plugin from a commit, and runs the runtime checks. CI runs it in [`.github/workflows/ci.yml`](.github/workflows/ci.yml). You can run it on your computer.

`tests/wp-runtime-smoke.sh` checks a sha256 for each downloaded archive (WordPress, WooCommerce, themes, and the published plugin). The table is `pinned_sha256` in that script. A version with no entry exits 2. A hash mismatch exits 1. Add a hash only from a file you downloaded yourself.

You need:

- PHP 8 with `mysqli`, plus `bash`, `curl`, `git`, and `unzip`.
- A MySQL server. CI uses MySQL 8.4. The steps below start a temporary server from the `mysqld` program, so you do not need a server that runs all the time.
- An internet connection for the downloads.

The test reads the commit `HEAD`, not your working tree. Commit your change first, or set `SKYPHUSION_RUNTIME_REF`. The test uses port 8091. Set `SKYPHUSION_RUNTIME_PORT` to use another port. Set `SKYPHUSION_RUNTIME_PHP` to choose the PHP program.

Run these commands from the root of the repository, in one shell.

1. Get the WP-CLI version that CI uses, and check it.

```bash
work="$(mktemp -d /tmp/skyphusion-db.XXXXXX)"
curl --fail --location https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar -o "$work/wp-cli.phar"
echo "9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161  $work/wp-cli.phar" | shasum -a 256 -c -
```

2. Start a temporary database server with an empty database. The server listens on a socket only. The password is a test value.

```bash
mysqld --no-defaults --initialize-insecure --datadir="$work/data"
mysqld --no-defaults --datadir="$work/data" --socket="$work/s.sock" --skip-networking --mysqlx=OFF >"$work/server.log" 2>&1 &
for _ in $(seq 60); do mysqladmin --no-defaults --socket="$work/s.sock" -uroot ping >/dev/null 2>&1 && break; sleep 1; done
mysql --no-defaults --socket="$work/s.sock" -uroot -e "CREATE DATABASE skyphusion_smoke; CREATE USER smoke@localhost IDENTIFIED BY 'fixture-db-password'; GRANT ALL ON skyphusion_smoke.* TO smoke@localhost;"
```

3. Run the test.

```bash
SKYPHUSION_RUNTIME_WORDPRESS=7.2 \
SKYPHUSION_RUNTIME_WOOCOMMERCE=11.4.1 \
SKYPHUSION_RUNTIME_CLIENT=ready \
SKYPHUSION_RUNTIME_DB_NAME=skyphusion_smoke \
SKYPHUSION_RUNTIME_DB_HOST="localhost:$work/s.sock" \
SKYPHUSION_RUNTIME_DB_USER=smoke \
SKYPHUSION_RUNTIME_DB_PASSWORD=fixture-db-password \
SKYPHUSION_RUNTIME_WP_CLI="$work/wp-cli.phar" \
bash tests/wp-runtime-smoke.sh
```

The other CI pair is `SKYPHUSION_RUNTIME_WORDPRESS=6.4`, `SKYPHUSION_RUNTIME_WOOCOMMERCE=8.5.2`, and `SKYPHUSION_RUNTIME_CLIENT=ai_client_missing`. CI runs that pair with PHP 8.0.

The database must be empty at the start of each run. Drop and create it again before a second run.

4. Stop the server and remove the files. Run this step also after a failed test. If a command of step 3 fails, the server stays on.

```bash
mysqladmin --no-defaults --socket="$work/s.sock" -uroot shutdown
rm -r -- "$work"
```

## Plugin Check

`tests/plugin-check.sh` checks the release archive. `.gitattributes` strips `tests/` and dotfiles from that archive with `export-ignore`. The script builds the archive with `git archive`. The prefix is `skyphusion-ai/`. It reads a committed ref. The default ref is `HEAD`. Commit before you run it.

Exit 0 means no error past the baseline. Exit 1 means a new error. Exit 2 means the script could not measure. Treat exit 2 as a failed run.

`tests/plugin-check-baseline.txt` is the owed list. Each line is a file, a code, and a count. A new pair fails. A higher count fails. Do not add a line to get a green run. When a listed error is fixed, the script prints `FIXED`. Delete that line in the same pull request. Warnings print. Warnings do not fail the run.

Prove the gate can fail:

```bash
PLUGIN_CHECK_PLANT='includes/frontend.php:function x() { return strip_tags($_GET["a"]); }' tests/plugin-check.sh
```

That command must exit 1 and name the planted error. Without the variable, the script must exit 0.

`wp-cli` on PHP 8.5 may print a deprecation from a bundled library. That line is noise. The script uses the wordpress.org `latest.zip` file. Do not use `wp core download` for this gate.

## Live tests

`tests/live/` runs the plugin on temporary WordPress sites against a real Cloudflare account. Run it before each release. CI does not run it. CI runs only `tests/live/refusal_test.py`, which uses no network.

The run changes the account. Use an account that holds nothing that you need. The run costs Workers AI, Vectorize, and Workers usage on that account.

You need `git`, PHP, a MySQL server (`mysqld`, `mysql`, `mysqladmin`, `mysqldump`), WP-CLI, and Python 3. The account needs a `workers.dev` subdomain and no Worker with the name `skyphusion-ai`.

The API token needs these account permissions: AI Gateway Read, Edit, and Run; Vectorize Read and Write; Workers AI Read and Write; Workers Scripts Read and Write; Account Settings Read.

Set these variables:

| Variable | Value |
|---|---|
| `SKYPHUSION_LIVE_ACCOUNT_ID` | The id of the test account. |
| `SKYPHUSION_LIVE_TOKEN_FILE` | The path of a file that holds only the API token. Give the file mode 600. |
| `SKYPHUSION_LIVE_TEST_ACCOUNTS` | The ids of the accounts that a run may change. |

You can put the list in the file `tests/live/test-accounts.local` in place of the variable. Git ignores that file. `SKYPHUSION_LIVE_TEST_ACCOUNTS_FILE` names a different file. The run refuses an account that is not in the list. It also refuses when there is no list. Do not commit an account id.

The token file holds the API token and no other text. The run refuses a colon, white space, or a control character in it. The run does not give `CLOUDFLARE_API_KEY`, `CLOUDFLARE_ACCOUNT_ID`, or `SKYPHUSION_AI_API_KEY` to the programs that it starts. Thus these variables in your shell do not change the token or the account of the run. WP-CLI in the run also reads no configuration file or package of yours, and no `wp-cli.yml` or `wp-cli.local.yml` above the work folder.

```bash
python3 tests/live/run.py
```

The run tests the release zip of `HEAD`. `--ref` names a different commit. `--list` prints each group and its checks. To run some groups only, name them. A full run takes about 35 minutes.

Exit 0 means that each check passed. Exit 1 means that a check failed. Exit 2 means that the run was refused, or that a check could not measure. Treat exit 2 as a failed run. Do not weaken a check that fails on a plugin defect. Report the defect.

The run deletes the gateway, the indexes, and the Worker that it made, also when a check fails. At the end it reads the account again and prints what is left. A run that you stop with a signal also does this. A run that you kill with `SIGKILL` does not. Then delete its resources by hand.

These variables are optional: `SKYPHUSION_LIVE_WORK` (the parent of the work folder; keep the path short), `SKYPHUSION_LIVE_WORDPRESS` (the WordPress version, default 7.2), `SKYPHUSION_LIVE_OLD_REF` (the release for the upgrade check, default `v0.9.6`), `SKYPHUSION_LIVE_WP` (the path of WP-CLI). The work folder keeps the results and the request logs. The logs hold the account id and the `workers.dev` address of the account. For a reply with a status of 300 or more, they hold the whole reply, also a reply of the Worker. Do not publish them.

The tests do not use a browser. The `uninstall` group saves a token in the option of the Connectors screen, as WordPress does. No group uses that screen.

The `uninstall` group checks the removal of the plugin: a deploy with no index, the screens, one site, a network, a refused Worker removal, a class that ends the request, the lead rows, and redirects. An account has one Worker name, so this group runs alone after the other groups (`LAST = True`). It deletes a Worker that an earlier group left. Its redirect check reads the requests of all the groups in the run, so run the full set for that check.

To add a job, add a module to `tests/live/groups/`. The module needs `DEFAULT`, `CHECKS` (the title of each check), and `run(world)`. A title in `CHECKS` with no result counts as "could not measure". Set `LAST = True` for a job that cannot run at the same time as another job. Set `DEFAULT = False` for a job that must run only when you name it. `Site(..., token_constant=False)` makes a site with no token in `wp-config.php`.

## Docs

Write `README.md` and `readme.txt` in Simplified Technical English. Use short sentences. Use one idea per sentence. Use the active present tense. Use plain words. Use the same word every time.

Do not use an em dash (U+2014). Do not use an en dash (U+2013). Use a comma, a semicolon, parentheses, or two hyphens (`--`).

State the limit next to the capability. The plugin fee is $0. Cloudflare plan limits still apply. See the cost section of the README. Do not turn a measured result into a promise.

## Safety

Do not put a secret in a tracked file, a log, a test trace, or an issue. Do not print a Cloudflare API token.

Each HTTP call of the plugin sets `'redirection' => 0` as a literal. The AI Client request sets `setMaxRedirects( 0 )`. `tests/redirect-test.php` checks this.

## Release

A published GitHub Release deploys that tag to WordPress.org. The workflow is [`.github/workflows/wporg-deploy.yml`](.github/workflows/wporg-deploy.yml). A version moves only in a release pull request. Feature work does not bump the version. Fix work does not bump the version.

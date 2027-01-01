#!/usr/bin/env bash
# Use an empty test database. This test installs WordPress in a temporary directory.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
ref="${SKYPHUSION_RUNTIME_REF:-HEAD}"
wordpress="${SKYPHUSION_RUNTIME_WORDPRESS:?WordPress version is required}"
woocommerce="${SKYPHUSION_RUNTIME_WOOCOMMERCE:?WooCommerce version is required}"
client="${SKYPHUSION_RUNTIME_CLIENT:?Expected AI Client state is required}"
php_bin="${SKYPHUSION_RUNTIME_PHP:-php}"
wp_cli="${SKYPHUSION_RUNTIME_WP_CLI:?WP-CLI phar path is required}"
port="${SKYPHUSION_RUNTIME_PORT:-8091}"
address="http://127.0.0.1:$port"
scratch="$(mktemp -d "${TMPDIR:-/tmp}/skyphusion-runtime.XXXXXX")"
server=""
# The logs hold only fixture values. This filter is a second guard: it removes a
# bearer value and the value of a secret in a query before a line is printed.
redact() {
	sed -E -e 's/([Bb]earer )[^[:space:]"]+/\1[redacted]/g' \
		-e 's/((token|key|nonce|password|pwd)=)[^&[:space:]"]+/\1[redacted]/g'
}
print_logs() {
	local log
	for log in "$scratch/server.log" "$scratch/wordpress/wp-content/debug.log"; do
		if [[ -f "$log" ]]; then
			printf -- '--- last lines of %s ---\n' "${log##*/}" >&2
			tail -n 40 "$log" | redact >&2
		fi
	done
}
cleanup() {
	local status=$?
	if [[ -n "$server" ]]; then
		kill "$server" 2>/dev/null || true
		wait "$server" 2>/dev/null || true
	fi
	# Each failed run shows the logs, also a check that stops with exit.
	if [[ "$status" != 0 ]]; then
		print_logs || true
	fi
	rm -r -- "$scratch"
}
trap cleanup EXIT

fetch() {
	curl --fail --silent --show-error --location --retry 2 --max-time 90 "$1" -o "$2"
}

# Every downloaded archive is pinned by sha256, the same way CI pins WP-CLI.
# The table is keyed by archive name, which carries the exact version. An
# unknown version exits 2 (could not measure): add its hash here on purpose.
# Bump a version only with its new hash, computed from a file you downloaded.
pinned_sha256() {
	case "$1" in
		wordpress-6.4.zip) echo 91b2ea1843541e58baca15fa0545f098c8cc5496572e1fa08c0b5f2a630a59ed ;;
		wordpress-7.2.zip) echo 1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7 ;;
		woocommerce.8.5.2.zip) echo 263067cd011103c707a33a57b53b9f9382baed9d8762fa70163722e88b8acffa ;;
		woocommerce.11.4.1.zip) echo 6070f03b539574e8f74e1fecbe46f310f8319bdc5b75e67f2c080c1f0834b478 ;;
		twentytwentyone.2.5.zip) echo ea4b8ae91acbf1835819d7e36af260c29a6a6554346b3982828476024766128b ;;
		twentytwentyfour.1.4.zip) echo f384b1dff3ef31fa0aeb88ce2b4a96a603e3b02ea37ad495c94d399d5117f85a ;;
		skyphusion-ai.0.7.1.zip) echo 3a75fedd11e9d6f003f75d0bb0d4b86434d0dedd8c71af265ae1b42cd640f850 ;;
		*) return 1 ;;
	esac
}

sha256_of() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | cut -d' ' -f1
	else
		shasum -a 256 "$1" | cut -d' ' -f1
	fi
}

# fetch_pinned <url> <destination> <archive name>
fetch_pinned() {
	local expected actual
	if ! expected="$(pinned_sha256 "$3")"; then
		echo "No pinned sha256 for $3. Add it to pinned_sha256 in tests/wp-runtime-smoke.sh." >&2
		exit 2
	fi
	# A connection that fails once must not fail the job. curl retries that only
	# with --retry-all-errors. Local page reads use fetch() and do not get this:
	# a retry there could hide a fault in the plugin.
	curl --fail --silent --show-error --location --max-time 90 \
		--retry 5 --retry-all-errors --retry-delay 5 --retry-max-time 180 "$1" -o "$2" || {
		local status=$?
		echo "Download failed for $3 from $1 (curl exit $status)." >&2
		exit "$status"
	}
	actual="$(sha256_of "$2")"
	if [[ "$actual" != "$expected" ]]; then
		echo "sha256 mismatch for $3: expected $expected, got $actual" >&2
		exit 1
	fi
}

fetch_pinned "https://wordpress.org/wordpress-$wordpress.zip" "$scratch/wordpress.zip" "wordpress-$wordpress.zip"
unzip -q "$scratch/wordpress.zip" -d "$scratch"
site="$scratch/wordpress"
wp_flags=(--path="$site")
if [[ "$(id -u)" == 0 ]]; then
	wp_flags+=(--allow-root)
fi
wp() {
	"$php_bin" -d memory_limit=512M "$wp_cli" "${wp_flags[@]}" "$@"
}

version="$(git -C "$root" rev-parse "$ref^{commit}")"
git -C "$root" archive --format=zip --prefix=skyphusion-ai/ -o "$scratch/skyphusion-ai.zip" "$version"
printf 'Plugin %s, PHP %s, WordPress %s, WooCommerce %s\n' "$version" "$("$php_bin" -r 'echo PHP_VERSION;')" "$wordpress" "$woocommerce"
wp config create --skip-check \
	--dbname="${SKYPHUSION_RUNTIME_DB_NAME:?Empty test database is required}" \
	--dbuser="${SKYPHUSION_RUNTIME_DB_USER:?Test DB user is required}" \
	--dbpass="${SKYPHUSION_RUNTIME_DB_PASSWORD-}" \
	--dbhost="${SKYPHUSION_RUNTIME_DB_HOST:?Test database host is required}" \
	--dbprefix=skyphusion_smoke_
wp config set WP_HTTP_BLOCK_EXTERNAL true --raw
wp config set WP_DEBUG true --raw
wp config set WP_DEBUG_DISPLAY false --raw
wp config set WP_DEBUG_LOG true --raw
wp core install --url="$address" --title='Skyphusion Smoke' --admin_user=smoke \
	--admin_email=smoke@example.test --admin_password=fixture-local-only-123 --skip-email

wp plugin install "$scratch/skyphusion-ai.zip" --activate
smoke="$(wp skyphusion-ai smoke 2>"$scratch/smoke-stderr")"
printf '%s\n' "$smoke"
cat "$scratch/smoke-stderr" >&2
# A command that declares a global flag of WP-CLI warns on each run (issue #403).
if grep -q 'conflicts with a global argument' "$scratch/smoke-stderr"; then
	printf 'A command of the plugin declares a global argument of WP-CLI.\n' >&2
	exit 1
fi
grep -qx 'network=0' <<<"$smoke"
grep -qx "state=$client" <<<"$smoke"
test "$(wp core version)" = "$wordpress"

# WP-CLI can read the synopsis of every command of the plugin.
synopsis="$(wp eval-file "$root/tests/runtime-cli-synopsis.php")" || { printf '%s\n' "$synopsis"; exit 1; }
printf '%s\n' "$synopsis"
grep -qx 'synopsis cases done' <<<"$synopsis"

# Image events against a stand-in for Cloudflare. No request leaves the machine.
mkdir -p "$site/wp-content/mu-plugins"
cp "$root/tests/runtime-fake-cloudflare.php" "$site/wp-content/mu-plugins/"
images="$(wp eval-file "$root/tests/runtime-images.php" --user=smoke)" || { printf '%s\n' "$images"; exit 1; }
printf '%s\n' "$images"
# The last line shows that no case ended the run early.
grep -qx 'image cases done' <<<"$images"
# Terms that core did not read do not change the index.
terms="$(wp eval-file "$root/tests/runtime-terms.php" --user=smoke)" || { printf '%s\n' "$terms"; exit 1; }
printf '%s\n' "$terms"
grep -qx 'term cases done' <<<"$terms"
# Only core shows when it passes a Connectors key to the AI Client.
if [[ "$client" == ready ]]; then
	wp eval-file "$root/tests/runtime-connectors.php" set
	noted="$(wp eval-file "$root/tests/runtime-connectors.php" check)" || { printf '%s\n' "$noted"; exit 1; }
	printf '%s\n' "$noted"
	grep -qx 'connectors case done' <<<"$noted"
	# The AI Client sends its own request. It is checked with the others below.
	# Issue #494. The stand-in defines CLOUDFLARE_API_KEY. First with no other
	# token, then with a different key of the AI Client.
	for client_key in '' fixture-client-key; do
		asked="$(env ${client_key:+SKYPHUSION_AI_API_KEY="$client_key"} "$php_bin" -d memory_limit=512M "$wp_cli" "${wp_flags[@]}" eval-file "$root/tests/runtime-client.php" --user=smoke)" || { printf '%s\n' "$asked"; exit 1; }
		printf '%s\n' "$asked"
		grep -qx 'client case done' <<<"$asked"
	done
fi
# No request to Cloudflare can follow a redirect (issue #451).
followed="$(wp eval 'echo implode( ", ", (array) get_option( "smoke_redirected", array() ) );')"
if [[ -n "$followed" ]]; then
	printf 'These requests can follow a redirect: %s\n' "$followed" >&2
	exit 1
fi
# The check above is empty if the stand-in saw nothing.
test "$(wp eval 'echo (int) get_option( "smoke_limited", 0 );')" -gt 0
rm -- "$site/wp-content/mu-plugins/runtime-fake-cloudflare.php"

fetch_pinned "https://downloads.wordpress.org/plugin/woocommerce.$woocommerce.zip" "$scratch/woocommerce.zip" "woocommerce.$woocommerce.zip"
unzip -q "$scratch/woocommerce.zip" -d "$site/wp-content/plugins"
wp plugin activate woocommerce
wp option update woocommerce_coming_soon no
installed_woocommerce="$(wp --skip-plugins plugin get woocommerce --field=version)"
if [[ "$installed_woocommerce" != "$woocommerce" ]]; then
	echo "Expected WooCommerce $woocommerce, installed $installed_woocommerce" >&2
	exit 1
fi

# shellcheck disable=SC2016
wp eval '
	$product = new WC_Product_Simple();
	$product->set_name( "Runtime Fixture T-Shirt" );
	$product->set_slug( "runtime-fixture-shirt" );
	$product->set_status( "publish" );
	$product->set_sku( "RUNTIME-FIXTURE-1" );
	$product->set_regular_price( "25" );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 7 );
	$product->save();

	$variable = new WC_Product_Variable();
	$variable->set_name( "Runtime Variable Fixture" );
	$variable->set_status( "publish" );
	$color = new WC_Product_Attribute();
	$color->set_name( "Color" );
	$color->set_options( array( "Blue" ) );
	$color->set_visible( true );
	$color->set_variation( true );
	$variable->set_attributes( array( $color ) );
	$parent_id = $variable->save();

	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $parent_id );
	$variation->set_status( "publish" );
	$variation->set_attributes( array( "color" => "Blue" ) );
	$variation->set_sku( "RUNTIME-FIXTURE-BLUE" );
	$variation->set_regular_price( "25" );
	$variation->set_stock_status( "instock" );
	$variation->save();
	WC_Product_Variable::sync( $parent_id );
'
product_id="$(wp eval 'echo wc_get_product_id_by_sku( "RUNTIME-FIXTURE-1" );')"
[[ "$product_id" =~ ^[1-9][0-9]*$ ]]

# Another program can use the port. PHP needs a moment to find that and to stop,
# so kill -0 right after the start proves nothing. A file with a random name
# does: only the server of this run can give it (issue #441).
proof="smoke-$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n').txt"
printf '%s' "$proof" >"$site/$proof"
"$php_bin" -d memory_limit=512M -S "127.0.0.1:$port" -t "$site" >"$scratch/server.log" 2>&1 &
server=$!
answer=""
for _ in $(seq 50); do
	kill -0 "$server" 2>/dev/null || break
	answer="$(curl --silent --max-time 5 "$address/$proof")" && break
	sleep 0.2
done
if [[ "$answer" != "$proof" ]]; then
	# Give PHP time to write the cause to its log.
	sleep 1
	printf 'Could not measure: the server of this run does not answer on port %s. Set SKYPHUSION_RUNTIME_PORT to a free port.\n' "$port" >&2
	exit 2
fi
rm -- "$site/$proof"
curl --fail --silent --show-error "$address/" -o /dev/null

for bundle in twentytwentyone.2.5 twentytwentyfour.1.4; do
	theme="${bundle%.*.*}"
	fetch_pinned "https://downloads.wordpress.org/theme/$bundle.zip" "$scratch/theme.zip" "$bundle.zip"
	unzip -qo "$scratch/theme.zip" -d "$site/wp-content/themes"
	wp theme activate "$theme"
	wp skyphusion-ai set --stock-mode=off
	fetch "$address/?product=runtime-fixture-shirt" "$scratch/product.html"
	grep -q 'Runtime Fixture T-Shirt' "$scratch/product.html"
	if grep -q 'class="cloudflare-ai-search-stock"' "$scratch/product.html"; then
		echo "$theme published inventory with the setting off" >&2
		exit 1
	fi

	wp skyphusion-ai set --stock-mode=visible --endpoint=https://audit-fixture.search.ai.cloudflare.com
	fetch "$address/?product=runtime-fixture-shirt" "$scratch/product.html"
	grep -q '<meta name="stock_quantity" content="7"' "$scratch/product.html" || { echo "$theme product stock metadata missing" >&2; exit 1; }
	if ! grep -q 'class="cloudflare-ai-search-stock"' "$scratch/product.html"; then
		grep -oE 'class="[^"]*(single-product|product_title|wp-block-woocommerce-add-to-cart|woocommerce-product-details|entry-summary)[^"]*"' "$scratch/product.html" | head -8 >&2 || true
		echo "$theme product stock section missing" >&2
		exit 1
	fi
	fetch "$address/" "$scratch/home.html"
	grep -q '<search-bar-snippet' "$scratch/home.html" || { echo "$theme search box missing from the home page" >&2; exit 1; }

	cookies="$scratch/$theme.cookies"
	curl --fail --silent --show-error --location --max-time 25 --cookie-jar "$cookies" \
		"$address/?add-to-cart=$product_id" -o /dev/null
	for page in cart checkout; do
		page_url="$(wp eval "echo wc_get_page_permalink( '$page' );")"
		[[ "$page_url" == "$address/"* && "$page_url" != "$address/" ]]
		effective_url="$(curl --fail --silent --show-error --location --max-time 25 --cookie "$cookies" --cookie-jar "$cookies" \
			"$page_url" -o "$scratch/$page.html" --write-out '%{url_effective}')"
		test "$effective_url" = "$page_url" || { echo "$theme $page redirected to $effective_url" >&2; exit 1; }
		grep -Eq 'class="[^"]*woocommerce-(cart|checkout)' "$scratch/$page.html" || { echo "$theme $page marker missing" >&2; exit 1; }
		if grep -Eq '<(search-bar-snippet|chat-bubble-snippet)' "$scratch/$page.html"; then
			echo "$theme rendered AI Search on $page" >&2
			exit 1
		fi
	done
	fetch "$address/?s=RUNTIME-FIXTURE-1&post_type=product" "$scratch/sku.html"
	if ! grep -q 'Runtime Fixture T-Shirt' "$scratch/sku.html" || ! grep -q 'product=runtime-fixture-shirt' "$scratch/sku.html"; then
		grep -oE '.{0,40}(Runtime Fixture|No products|Search results).{0,120}' "$scratch/sku.html" | head -8 >&2 || true
		echo "$theme exact SKU result missing" >&2
		exit 1
	fi
	fetch "$address/?s=RUNTIME-FIXTURE-BLUE&post_type=product" "$scratch/variation.html"
	grep -q 'attribute_color=Blue' "$scratch/variation.html" || { echo "$theme variation SKU link missing" >&2; exit 1; }
	printf '%s passed product, SKU, cart, and checkout smoke checks\n' "$theme"
done

# Upgrade from a published plugin with settings saved under the old release.
fetch_pinned https://downloads.wordpress.org/plugin/skyphusion-ai.0.7.1.zip "$scratch/old.zip" skyphusion-ai.0.7.1.zip
wp plugin install "$scratch/old.zip" --force
wp option update skyphusion_ai_settings '{"endpoint":"https://audit-fixture.search.ai.cloudflare.com"}' --format=json
wp option update skyphusion_ai_db_version 0.7.1
wp plugin install "$scratch/skyphusion-ai.zip" --force
# shellcheck disable=SC2016
wp eval '
	$settings = skyphusion_ai_settings();
	if ( "https://audit-fixture.search.ai.cloudflare.com" !== $settings["endpoint"] || "legacy" !== $settings["stock_mode"] ) {
		WP_CLI::error( "The upgrade did not preserve the existing search setup." );
	}
	WP_CLI::success( "The upgrade preserved search settings." );
'
# The plugin is deleted with the token saved on the Connectors screen only, and
# with a saved Worker. Only WordPress 7.0 and later have that screen (issue #461).
cp "$root/tests/runtime-uninstall-worker.php" "$site/wp-content/mu-plugins/"
worker_log="$site/wp-content/worker-requests.log"
save_worker() {
	local account=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
	wp option update skyphusion_ai_settings "{\"account_id\":\"$account\"}" --format=json >/dev/null
	wp option update skyphusion_ai_worker "{\"url\":\"https://skyphusion-ai.fixture.workers.dev\",\"account_id\":\"$account\"}" --format=json >/dev/null
	wp option update connectors_ai_skyphusion_ai_api_key fixture-saved-token >/dev/null
	: >"$worker_log"
}
# check_worker_requests <how the plugin was deleted> [name of the token]
check_worker_requests() {
	local script=/client/v4/accounts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/workers/scripts/skyphusion-ai
	local expected="" token="${2:-saved-token}"
	if [[ "$client" == ready ]]; then
		expected="GET $script/settings $token redirection=0"$'\n'"DELETE $script $token redirection=0"
	fi
	if [[ "$(cat "$worker_log")" != "$expected" ]]; then
		printf '%s did not remove the Worker as expected. Expected:\n%s\nSent:\n%s\n' "$1" "$expected" "$(cat "$worker_log")" >&2
		exit 1
	fi
	printf '%s: Worker requests as expected\n' "$1"
}
# check_token_deleted <how the plugin was deleted>
check_token_deleted() {
	wp eval '
		if ( false !== get_option( "connectors_ai_skyphusion_ai_api_key" ) || "fixture-other-token" !== get_option( "connectors_ai_other_api_key" ) ) {
			WP_CLI::error( "Uninstall must delete the saved token of this plugin only." );
		}
	'
	printf '%s: saved token deleted\n' "$1"
}
save_worker
wp option update connectors_ai_other_api_key fixture-other-token >/dev/null
wp plugin deactivate skyphusion-ai
wp plugin uninstall skyphusion-ai
check_worker_requests Uninstall
wp eval '
	if ( false !== get_option( "connectors_ai_skyphusion_ai_api_key" ) || "fixture-other-token" !== get_option( "connectors_ai_other_api_key" ) ) {
		WP_CLI::error( "Uninstall must delete the saved token of this plugin and keep the token of another provider." );
	}
	if ( false !== get_option( "skyphusion_ai_settings" ) || ! wc_get_product_id_by_sku( "RUNTIME-FIXTURE-1" ) ) {
		WP_CLI::error( "Uninstall did not preserve the WooCommerce fixture and clear the plugin option." );
	}
	WP_CLI::success( "Uninstall cleared the plugin option and kept the product." );
'

# One process deactivates and uninstalls, so the plugin is still loaded.
wp plugin install "$scratch/skyphusion-ai.zip" --activate
save_worker
wp plugin uninstall skyphusion-ai --deactivate
check_worker_requests 'Uninstall with --deactivate'
wp eval '
	if ( false !== get_option( "connectors_ai_skyphusion_ai_api_key" ) || "fixture-other-token" !== get_option( "connectors_ai_other_api_key" ) ) {
		WP_CLI::error( "Uninstall with --deactivate must delete the saved token of this plugin only." );
	}
	WP_CLI::success( "Uninstall with --deactivate deleted the saved token." );
'

# The key in the environment wins over the saved one, as it does on a page load
# (issue #466). The plugin is not loaded when WordPress deletes it here.
wp plugin install "$scratch/skyphusion-ai.zip" --activate
save_worker
wp plugin deactivate skyphusion-ai
SKYPHUSION_AI_API_KEY=fixture-env-token wp plugin uninstall skyphusion-ai
check_worker_requests 'Uninstall with a key in the environment' env-token
check_token_deleted 'Uninstall with a key in the environment'

# A key in a constant wins over the saved one too (issue #470). The plugin is not
# loaded here. The constant is removed after this case.
wp plugin install "$scratch/skyphusion-ai.zip" --activate
save_worker
wp plugin deactivate skyphusion-ai
wp config set SKYPHUSION_AI_API_KEY fixture-constant-token
wp plugin uninstall skyphusion-ai
wp config delete SKYPHUSION_AI_API_KEY
check_worker_requests 'Uninstall with a key in a constant' constant-token
check_token_deleted 'Uninstall with a key in a constant'

# One process deactivates and uninstalls with the key in the environment. The
# plugin is loaded, so WordPress gives that key to the provider at the start.
wp plugin install "$scratch/skyphusion-ai.zip" --activate
save_worker
SKYPHUSION_AI_API_KEY=fixture-env-token wp plugin uninstall skyphusion-ai --deactivate
check_worker_requests 'Uninstall with --deactivate and a key in the environment' env-token
check_token_deleted 'Uninstall with --deactivate and a key in the environment'

# Another copy of the plugin is active in a second folder. The first delete has that copy
# loaded. In the second one it is only in the list of active plugins. Each delete must
# keep all data of the site (issues #485 and #502). The delete of the last copy removes it.
# check_site_kept <how the plugin was deleted>
check_site_kept() {
	if [[ "$(grep -c 'another copy of this plugin is active on this site' "$scratch/kept.txt")" != 1 ]]; then
		printf '%s showed no warning about the data that stays:\n%s\n' "$1" "$(cat "$scratch/kept.txt")" >&2
		exit 1
	fi
	# shellcheck disable=SC2016
	wp --skip-plugins eval '
		$worker = get_option( "skyphusion_ai_worker" );
		if ( "fixture-saved-token" !== get_option( "connectors_ai_skyphusion_ai_api_key" ) || ! is_array( get_option( "skyphusion_ai_settings" ) ) || empty( $worker["account_id"] ) || ! wp_next_scheduled( "skyphusion_ai_embed_hidden_event" ) ) {
			WP_CLI::error( "Uninstall must keep the data of a site where another copy is active." );
		}
	'
	if [[ -s "$worker_log" ]]; then
		printf '%s sent a request for the Worker of another copy:\n%s\n' "$1" "$(cat "$worker_log")" >&2
		exit 1
	fi
	printf '%s: the site kept its data\n' "$1"
}
wp plugin install "$scratch/skyphusion-ai.zip"
cp -R "$site/wp-content/plugins/skyphusion-ai" "$site/wp-content/plugins/skyphusion-ai-copy"
wp plugin activate skyphusion-ai-copy
save_worker
wp eval 'wp_schedule_single_event( time() + 86400, "skyphusion_ai_embed_hidden_event" );'
wp plugin uninstall skyphusion-ai 2>"$scratch/kept.txt"
check_site_kept 'Uninstall with another copy loaded'
wp --skip-plugins plugin install "$scratch/skyphusion-ai.zip"
wp --skip-plugins plugin uninstall skyphusion-ai 2>"$scratch/kept.txt"
check_site_kept 'Uninstall with another copy in the list only'
wp plugin deactivate skyphusion-ai-copy
wp plugin uninstall skyphusion-ai-copy
check_worker_requests 'Uninstall of the last copy'
check_token_deleted 'Uninstall of the last copy'

# An uninstall can end with a PHP error that no catch can stop. WP-CLI then exits
# in the error handler of WordPress. The saved token must be gone after that
# first uninstall, and the second one must complete (issue #467). Before
# WordPress 7.0 there are no connector functions. Uninstall then loads no AI
# Client and it completes the first time, as the first case above shows.
late_failures=""
# failed_uninstall <case> <exit status> <marker, yes or no> <site URL,...> [argument...]
# Status 1 is WP-CLI in the error handler. WP-CLI runs its plugin commands as an admin
# page, and there the handler ends in wp_die() also after output. With --context=cli
# it does not after output, so status 255 comes from PHP. The marker shows that the
# load of the classes ended the command.
failed_uninstall() {
	local name="$1" expected="$2" marker="$3" sites="$4" status=0 url left seen=no
	shift 4
	wp plugin uninstall skyphusion-ai "$@" >"$scratch/uninstall.log" 2>&1 || status=$?
	redact <"$scratch/uninstall.log"
	if grep -q 'cannot extend final class' "$scratch/uninstall.log"; then
		seen=yes
	fi
	# shellcheck disable=SC2016
	left="$(wp eval 'echo false === get_option( "skyphusion_ai_uninstall_load" ) ? "no" : "yes";')"
	if [[ "$status $seen $left" != "$expected yes $marker" ]]; then
		printf '%s: could not measure. Exit status, planted error and marker: %s %s %s\n' "$name" "$status" "$seen" "$left" >&2
		exit 2
	fi
	wp plugin is-installed skyphusion-ai
	for url in ${sites//,/ }; do
		# shellcheck disable=SC2016
		left="$(wp eval 'echo false === get_option( "connectors_ai_skyphusion_ai_api_key" ) ? "deleted" : "saved", " ", get_option( "connectors_ai_other_api_key" );' --url="$url")"
		printf '%s: first uninstall, %s, token and other token: %s\n' "$name" "$url" "$left"
		if [[ "$left" == 'saved fixture-other-token' && -n "${SMOKE_TOKEN_CAN_STAY:-}" ]]; then
			printf '%s: known limit, the saved token stays until the second uninstall\n' "$name"
		elif [[ "$left" != 'deleted fixture-other-token' ]]; then
			late_failures+="$name, $url"$'\n'
		fi
	done
}
# second_uninstall <case> <site URL,...>
second_uninstall() {
	local url left
	wp plugin uninstall skyphusion-ai
	if wp plugin is-installed skyphusion-ai; then
		printf '%s: the second uninstall did not complete\n' "$1" >&2
		exit 1
	fi
	for url in ${2//,/ }; do
		# shellcheck disable=SC2016
		left="$(wp eval 'echo wp_json_encode( array( get_option( "connectors_ai_skyphusion_ai_api_key" ), get_option( "skyphusion_ai_settings" ), get_option( "skyphusion_ai_uninstall_load" ), get_option( "connectors_ai_other_api_key" ) ) );' --url="$url")"
		test "$left" = '[false,false,false,"fixture-other-token"]' || { printf '%s: %s after the second uninstall: %s\n' "$1" "$url" "$left" >&2; exit 1; }
	done
	printf '%s: the second uninstall completed\n' "$1"
}
if [[ "$client" == ready ]]; then
	# The AI Client of WordPress, with a final base class for the models.
	base="$site/wp-includes/php-ai-client/src/Providers/ApiBasedImplementation/AbstractApiBasedModel.php"
	cp "$base" "$scratch/base.php"
	final_base() {
		sed 's/^abstract class AbstractApiBasedModel/final class AbstractApiBasedModel/' "$scratch/base.php" >"$base"
		grep -q '^final class AbstractApiBasedModel' "$base"
	}

	wp plugin install "$scratch/skyphusion-ai.zip"
	save_worker
	final_base
	SMOKE_UNINSTALL_PRINTS=1 failed_uninstall 'Failed uninstall with no message' 255 yes "$address" --context=cli
	second_uninstall 'Failed uninstall with no message' "$address"

	wp plugin install "$scratch/skyphusion-ai.zip"
	save_worker
	SMOKE_UNINSTALL_PRINTS=1 failed_uninstall 'Failed uninstall after output' 1 yes "$address"
	second_uninstall 'Failed uninstall after output' "$address"

	wp plugin install "$scratch/skyphusion-ai.zip"
	save_worker
	failed_uninstall 'Failed uninstall' 1 yes "$address"
	second_uninstall 'Failed uninstall' "$address"

	# A known limit. In a terminal WP-CLI 3.0.1 asks to run the command again before the
	# error handler of WordPress starts. The answer no exits there, so no code of the plugin
	# runs and the saved token can stay. The second uninstall must delete it.
	wp plugin install "$scratch/skyphusion-ai.zip"
	save_worker
	SMOKE_TOKEN_CAN_STAY=1 WP_CLI_ERROR_RERUN=prompt failed_uninstall 'Failed uninstall with a question' 255 yes "$address" <<<n
	second_uninstall 'Failed uninstall with a question' "$address"
	cp "$scratch/base.php" "$base"

	# The plugin is loaded here, so its classes are too. The removal of the Worker ends the request.
	wp plugin install "$scratch/skyphusion-ai.zip" --activate
	save_worker
	SMOKE_UNINSTALL_DIES=1 failed_uninstall 'Failed uninstall with --deactivate' 1 no "$address" --deactivate
	second_uninstall 'Failed uninstall with --deactivate' "$address"

	# A network does not take a port in its address. No page is read after this.
	network=http://smoke.example.test
	wp option update home "$network"
	wp option update siteurl "$network"
	wp core multisite-convert --title='Skyphusion Smoke Network'
	wp site create --slug=second
	wp plugin install "$scratch/skyphusion-ai.zip"
	save_worker
	wp option update connectors_ai_skyphusion_ai_api_key fixture-saved-token --url="$network/second" >/dev/null
	wp option update connectors_ai_other_api_key fixture-other-token --url="$network/second" >/dev/null
	final_base
	failed_uninstall 'Failed uninstall on a network' 1 yes "$network,$network/second"
	second_uninstall 'Failed uninstall on a network' "$network,$network/second"

	if [[ -n "$late_failures" ]]; then
		printf 'The first uninstall must delete the saved token of this plugin only. It did not in these cases:\n%s' "$late_failures" >&2
		exit 1
	fi
fi

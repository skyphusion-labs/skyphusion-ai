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
cleanup() {
	if [[ -n "$server" ]]; then
		kill "$server" 2>/dev/null || true
		wait "$server" 2>/dev/null || true
	fi
	rm -r -- "$scratch"
}
trap cleanup EXIT
trap 'tail -40 "$scratch/server.log" "$scratch/wordpress/wp-content/debug.log" 2>/dev/null || true' ERR

fetch() {
	curl --fail --silent --show-error --location --retry 2 --max-time 90 "$1" -o "$2"
}

fetch "https://wordpress.org/wordpress-$wordpress.zip" "$scratch/wordpress.zip"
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
smoke="$(wp skyphusion-ai smoke)"
printf '%s\n' "$smoke"
grep -qx 'network=0' <<<"$smoke"
grep -qx "state=$client" <<<"$smoke"
test "$(wp core version)" = "$wordpress"

fetch "https://downloads.wordpress.org/plugin/woocommerce.$woocommerce.zip" "$scratch/woocommerce.zip"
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

"$php_bin" -d memory_limit=512M -S "127.0.0.1:$port" -t "$site" >"$scratch/server.log" 2>&1 &
server=$!
kill -0 "$server"
curl --fail --silent --show-error --retry 5 --retry-connrefused --retry-delay 1 "$address/" -o /dev/null

for bundle in twentytwentyone.2.5 twentytwentyfour.1.4; do
	theme="${bundle%.*.*}"
	fetch "https://downloads.wordpress.org/theme/$bundle.zip" "$scratch/theme.zip"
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
fetch https://downloads.wordpress.org/plugin/skyphusion-ai.0.7.1.zip "$scratch/old.zip"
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
wp plugin deactivate skyphusion-ai
wp plugin uninstall skyphusion-ai
wp eval '
	if ( false !== get_option( "skyphusion_ai_settings" ) || ! wc_get_product_id_by_sku( "RUNTIME-FIXTURE-1" ) ) {
		WP_CLI::error( "Uninstall did not preserve the WooCommerce fixture and clear the plugin option." );
	}
	WP_CLI::success( "Uninstall cleared the plugin option and kept the product." );
'

<?php
/**
 * Another plugin owns some of the old names (issue #288).
 *
 * The child process declares stand-ins for two old credential names and one
 * old hook callback, then loads the plugin. The plugin must load, must not
 * call a stand-in, must not give it the token, and must not hook it.
 *
 * The parent process also reads every shipped PHP file. Only
 * includes/deprecated.php can name an old function.
 */

if (getenv('SKYPHUSION_AI_OLD_NAME_CHILD') !== '1') {
    $on_cmd = 'SKYPHUSION_AI_OLD_NAME_CHILD=1 CLOUDFLARE_API_KEY=old-name-test-token '
        . 'CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa '
        . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
    $on_lines = array();
    $on_code = 1;
    exec($on_cmd . ' 2>&1', $on_lines, $on_code);
    $on_text = implode("\n", $on_lines);
    expect('old names: child with another owner exits 0', $on_code, 0);
    if ($on_code !== 0) {
        fwrite(STDERR, $on_text . "\n");
    }
    expect('old names: child ran to the end', strpos($on_text, 'old-name child done') !== false, true);

    $on_root = dirname(__DIR__);
    preg_match_all('/^\s*function (cloudflare_ai_\w+)\(/m', (string) file_get_contents($on_root . '/includes/deprecated.php'), $on_found);
    $on_names = array_fill_keys(array_map('strtolower', $on_found[1]), true);

    // Old strings that are option keys or filter names, not function names.
    $on_data = array(
        'includes/reset.php cloudflare_ai_search_settings' => 1,
        'includes/routes.php cloudflare_ai_search_lead_max_length' => 1,
        'includes/routes.php cloudflare_ai_search_lead_cache_ttl' => 1,
        'includes/routes.php cloudflare_ai_search_lead_ceiling' => 1,
        'includes/settings.php cloudflare_ai_search_settings' => 1,
        'includes/stock.php cloudflare_ai_search_stock_max_variations' => 1,
        'includes/upgrade.php cloudflare_ai_search_settings' => 1,
        'skyphusion-ai.php cloudflare_ai_search_settings' => 1,
        'uninstall.php cloudflare_ai_search_settings' => 1,
    );

    $on_files = array_merge(glob($on_root . '/*.php'), glob($on_root . '/includes/*.php'));
    $on_uses = array();
    foreach ($on_files as $on_file) {
        $on_rel = substr($on_file, strlen($on_root) + 1);
        if ($on_rel === 'includes/deprecated.php') {
            continue;
        }
        $on_previous = null;
        foreach (token_get_all((string) file_get_contents($on_file)) as $on_token) {
            $on_id = is_array($on_token) ? $on_token[0] : $on_token;
            if (in_array($on_id, array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
                continue;
            }
            $on_word = is_array($on_token) ? strtolower(trim($on_token[1], "\\'\"")) : '';
            $on_member = in_array($on_previous, array(T_OBJECT_OPERATOR, T_DOUBLE_COLON), true);
            if (isset($on_names[$on_word]) && !$on_member) {
                $on_key = $on_rel . ' ' . $on_word;
                $on_uses[$on_key] = ($on_uses[$on_key] ?? 0) + 1;
            }
            $on_previous = $on_id;
        }
    }
    ksort($on_uses);
    ksort($on_data);
    expect('old names: the shim declares 113 wrappers', count($on_names), 113);
    expect('old names: no shipped file outside deprecated.php names an old function', $on_uses, $on_data);
    return;
}

define('ABSPATH', __DIR__ . '/');

$GLOBALS['on_calls'] = array();
$GLOBALS['on_hooks'] = array();

// Inside a block, so PHP does not declare these in the parent run.
if (true) {
    // Stand-ins: the other plugin, loaded first.
    function cloudflare_ai_provider_connector_key()
    {
        $GLOBALS['on_calls'][] = func_get_args();
        return 'foreign-key';
    }
    function cloudflare_ai_provider_resolve_credentials($key, $account)
    {
        $GLOBALS['on_calls'][] = func_get_args();
        return array('account_id' => 'foreign', 'token' => 'foreign-token');
    }
    function cloudflare_ai_search_render_lead()
    {
        $GLOBALS['on_calls'][] = func_get_args();
    }

    // WordPress stand-ins.
    function add_action($hook, $callback, $priority = 10, $args = 1)
    {
        if (is_string($callback)) {
            $GLOBALS['on_hooks'][$hook][$callback] = true;
        }
    }
    function add_filter($hook, $callback, $priority = 10, $args = 1)
    {
        add_action($hook, $callback, $priority, $args);
    }
    function remove_action($hook, $callback, $priority = 10)
    {
        unset($GLOBALS['on_hooks'][$hook][$callback]);
    }
    function remove_filter($hook, $callback, $priority = 10)
    {
        remove_action($hook, $callback, $priority);
    }
    function add_shortcode($tag, $callback)
    {
    }
    function register_activation_hook($file, $callback)
    {
    }
    function register_deactivation_hook($file, $callback)
    {
    }
    function plugin_basename($file)
    {
        return basename((string) $file);
    }
    function get_option($name, $default = false)
    {
        return $default;
    }
}

$on_failures = 0;
function on_expect($label, $actual, $expected)
{
    global $on_failures;
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}\n  actual: " . var_export($actual, true) . "\n  expected: " . var_export($expected, true) . "\n");
        $on_failures++;
    }
}

require dirname(__DIR__) . '/skyphusion-ai.php';

$on_ours = array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'token' => 'old-name-test-token');
on_expect('embed credentials are ours', skyphusion_ai_embed_credentials(), $on_ours);
on_expect('model credentials are ours', skyphusion_ai_model_credentials(), $on_ours);
on_expect('no stand-in was called, so none got the token', $GLOBALS['on_calls'], array());

$on_hooked = array();
foreach ($GLOBALS['on_hooks'] as $on_callbacks) {
    $on_hooked += $on_callbacks;
}
foreach (array('cloudflare_ai_provider_connector_key', 'cloudflare_ai_provider_resolve_credentials', 'cloudflare_ai_search_render_lead') as $on_name) {
    on_expect("stand-in {$on_name} is not hooked", isset($on_hooked[$on_name]), false);
}
on_expect('our lead renderer stays on loop_start', isset($GLOBALS['on_hooks']['loop_start']['skyphusion_ai_render_lead']), true);
on_expect('our lead renderer stays on the shop loop', isset($GLOBALS['on_hooks']['woocommerce_before_shop_loop']['skyphusion_ai_render_lead']), true);
// The other old name is free here, so this plugin declares it and hooks it.
on_expect('the free old block filter is hooked', isset($GLOBALS['on_hooks']['render_block']['cloudflare_ai_search_lead_block']), true);
on_expect('a free old provider name still calls the new one', cloudflare_ai_provider_gateway_id('my-gateway'), skyphusion_ai_provider_gateway_id('my-gateway'));

if ($on_failures === 0) {
    fwrite(STDOUT, "old-name child done\n");
}
exit($on_failures > 0 ? 1 : 0);

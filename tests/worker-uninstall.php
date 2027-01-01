<?php
/**
 * Run uninstall.php as WordPress does: no plugin loaded, only core functions.
 * Issue #294. The first argument names the case. The result is one JSON line.
 */

$case = $argv[1] ?? 'ours';
define('ABSPATH', sys_get_temp_dir() . '/');
define('WP_UNINSTALL_PLUGIN', 'skyphusion-ai/uninstall.php');
define('WP_CLI', true);
// Issue 467. The token is on the Connectors screen only, and the AI Client is a stand-in.
$loads = str_contains($case, 'load_');
if ($loads) {
    putenv('CLOUDFLARE_API_KEY');
    putenv('CLOUDFLARE_ACCOUNT_ID' . ('load_account_env' === $case ? '=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' : ''));
} elseif ('no_credentials' !== $case) {
    putenv('CLOUDFLARE_API_KEY=uninstall-stand-in-token');
    putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
} else {
    putenv('CLOUDFLARE_API_KEY');
    putenv('CLOUDFLARE_ACCOUNT_ID');
}

$GLOBALS['calls'] = array();
$GLOBALS['commands'] = array();
$GLOBALS['warnings'] = array();
$GLOBALS['cleared'] = array();
$GLOBALS['transients'] = array();
$GLOBALS['options'] = array(
    'skyphusion_ai_settings' => array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'),
    'skyphusion_ai_worker' => array('url' => 'https://skyphusion-ai.example-sub.workers.dev', 'account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'),
    'skyphusion_ai_worker_deploy.lock' => 1,
    'skyphusion_ai_worker_pending' => 1700000000,
    'skyphusion_ai_embed_removed_at' => 1,
    'skyphusion_ai_embed_site' => 'shop.example',
    'skyphusion_ai_embed_unremoved_5_abc' => array('count' => 1),
    // The hold (issue 426). The confirmed address is another one in the case "held" only.
    'skyphusion_ai_embed_confirmed_site' => in_array($case, array('held', 'network_held'), true) ? 'original.example' : 'shop.example',
    'skyphusion_ai_embed_moved_from' => 'older.example',
    'skyphusion_ai_embed_copied_indexes' => array('x'),
    // The token that Settings, then Connectors saved for this plugin.
    'connectors_ai_skyphusion_ai_api_key' => 'uninstall-saved-token',
);
if (in_array($case, array('load_account_env', 'load_account_in_key', 'load_no_account'), true)) {
    $GLOBALS['options']['skyphusion_ai_settings'] = array('account_id' => '');
}
if ('load_account_in_key' === $case) {
    $GLOBALS['options']['connectors_ai_skyphusion_ai_api_key'] = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa:uninstall-saved-token';
}
if ('load_no_account' === $case) {
    unset($GLOBALS['options']['skyphusion_ai_worker'], $GLOBALS['options']['skyphusion_ai_worker_pending']);
}
$markers = array('load_second_try' => (string) (time() - 3600), 'load_old_marker' => (string) (time() - 2 * 86400), 'old_marker_load_dies' => (string) (time() - 2 * 86400), 'load_damaged_marker' => 'x', 'load_future_marker' => (string) (time() + 86400));
if (isset($markers[$case])) {
    $GLOBALS['options']['skyphusion_ai_uninstall_load'] = $markers[$case];
}
// Issue #478. What the site saved about its Worker.
if (in_array($case, array('no_worker', 'flag_only', 'unconfirmed', 'flag_missing', 'flag_ours', 'no_worker_missing'), true)) {
    unset($GLOBALS['options']['skyphusion_ai_worker']);
    if (!str_starts_with($case, 'flag_')) {
        unset($GLOBALS['options']['skyphusion_ai_worker_pending']);
    }
}
if ('other_account' === $case) {
    $GLOBALS['options']['skyphusion_ai_worker']['account_id'] = str_repeat('b', 32);
}
// Issue #505. A record with no account id, with and without an address.
if ('old_record_missing' === $case) {
    unset($GLOBALS['options']['skyphusion_ai_worker']['account_id']);
}
if ('empty_record_missing' === $case) {
    $GLOBALS['options']['skyphusion_ai_worker'] = array('revision' => 1);
}
// Issue #504. Other text in the saved address.
$addresses = array('address_path' => 'https://skyphusion-ai.a.workers.dev/. Error: text', 'address_host' => 'https://some text here.workers.dev', 'address_percent' => 'https://a%20text.workers.dev', 'address_plain_path' => 'https://skyphusion-ai.a.workers.dev/path');
// Issue #531. Hosts that no deploy saves.
$addresses += array('address_words' => 'https://error-all-data-is-lost.run-this-now.workers.dev', 'address_dots' => 'https://a..b.workers.dev', 'address_port' => 'https://skyphusion-ai.a.workers.dev:8443');
if (isset($addresses[$case])) {
    $GLOBALS['options']['skyphusion_ai_worker']['url'] = $addresses[$case];
}
if ('bad_record' === $case) {
    $GLOBALS['options']['skyphusion_ai_worker'] = array('url' => 'https://evil.example/x', 'account_id' => 'uninstall-saved-token');
}
// There is no wait between the two reads after a lost reply.
$GLOBALS['skyphusion_ai_worker_pause'] = static function () {
};
if ('other_connector' === $case) {
    $GLOBALS['options']['connectors_ai_cloudflare_api_key'] = 'token-of-another-plugin';
}
if ('clearing' === $case) {
    $GLOBALS['options']['skyphusion_ai_embed_copy_clearing'] = 'skyphusion-ai-00000000';
}

class WP_Error
{
    public function __construct(private string $code = '', public string $message = '')
    {
    }
    public function get_error_code()
    {
        return $this->code;
    }
    public function get_error_message()
    {
        return $this->message;
    }
}
if ('old_cli' === $case) {
    class WP_CLI
    {
        public static function add_command($name, $callback)
        {
            $GLOBALS['commands'][] = $name;
        }
    }
} else {
    class WP_CLI
    {
        public static function add_command($name, $callback)
        {
            $GLOBALS['commands'][] = $name;
        }
        public static function warning($text)
        {
            // The state at the time of the warning, which must be after the delete.
            $GLOBALS['left_at_warning'] = array_keys($GLOBALS['options']);
            $GLOBALS['warnings'][] = $text;
        }
    }
}
class WP_Upgrader
{
    public static function create_lock($name, $timeout = null)
    {
        return 'busy' !== $GLOBALS['case'];
    }
    public static function release_lock($name)
    {
        return true;
    }
}
class Uninstall_Wpdb
{
    public $options = 'wp_options';
    public function esc_like($text)
    {
        return $text;
    }
    private $args = array();
    public function prepare($query, ...$args)
    {
        $this->args = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        return $query;
    }
    public $last_error = '';
    public $postmeta = 'wp_postmeta';
    public function get_results($query)
    {
        $rows = array((object) array('option_name' => 'siteurl', 'option_value' => 'https://shop.example'));
        foreach (array_intersect($this->args, array_keys($GLOBALS['options'])) as $name) {
            $rows[] = (object) array('option_name' => $name, 'option_value' => $GLOBALS['options'][$name]);
        }
        return $rows;
    }
    public function get_col($query)
    {
        $found = array();
        foreach (array_keys($GLOBALS['options']) as $name) {
            foreach ($this->args as $like) {
                if (str_starts_with($name, rtrim($like, '%'))) {
                    $found[] = $name;
                }
            }
        }
        return $found;
    }
}
$GLOBALS['wpdb'] = new Uninstall_Wpdb();

foreach (array('add_action', 'add_filter', 'remove_action', 'remove_filter', 'add_shortcode', 'register_activation_hook', 'register_deactivation_hook') as $name) {
    $body = 'add_action' === $name ? '$GLOBALS["hooks"][] = func_get_arg(0); return true;' : 'return true;';
    if ('add_action' === $name && (str_ends_with($case, 'require_dies') || 'network_other_copy_dies' === $case)) {
        $body = 'a_function_that_is_not_there();';
    }
    if ('add_filter' === $name) {
        $body = '$GLOBALS["filters"][func_get_arg(0)][] = func_get_arg(1); return true;';
    }
    eval('function ' . $name . '() { ' . $body . ' }');
}
// Each call is kept with the site that is the current one.
function wp_clear_scheduled_hook($hook)
{
    $GLOBALS['cleared'][$GLOBALS['blog'] ?? 1][] = $hook;
}
function delete_transient($name)
{
    $GLOBALS['transients'][$GLOBALS['blog'] ?? 1][] = $name;
}
function plugin_basename($file)
{
    return basename(dirname($file)) . '/' . basename($file);
}
function wp_normalize_path($path)
{
    return str_replace('\\', '/', $path);
}
function __($text, $domain = '')
{
    return $text;
}
function maybe_unserialize($value)
{
    return $value;
}
function get_option($name, $default = false)
{
    // WordPress always has the saved Site Address. The uninstall keeps it.
    if ('home' === $name) {
        global $own;
        return $own;
    }
    if ('connectors_ai_skyphusion_ai_api_key' === $name) {
        $GLOBALS['token_reads']++;
    }
    if ('credentials_throw' === $GLOBALS['case'] && in_array('skyphusion_ai_worker_uninstall', array_column(debug_backtrace(), 'function'), true)) {
        throw new RuntimeException('database');
    }
    return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default;
}
$GLOBALS['token_reads'] = 0;
$GLOBALS['token_deletes'] = 0;
$GLOBALS['marker_saves'] = array();
function delete_option($name)
{
    if ('connectors_ai_skyphusion_ai_api_key' === $name) {
        $GLOBALS['token_deletes']++;
        if (str_contains($GLOBALS['case'], 'handler_retry') && 1 === $GLOBALS['token_deletes']) {
            throw new Error('database');
        }
    }
    unset($GLOBALS['options'][$name]);
    return true;
}
// The nointl cases run with idn_to_ascii disabled, on a host that is not ASCII.
$own = str_starts_with($case, 'nointl') ? "https://b\xc3\xbccher.example" : 'https://shop.example';

function home_url($path = '')
{
    global $own;
    return $own . $path;
}
function wp_parse_url($url, $component = -1)
{
    return parse_url($url, $component);
}
function is_wp_error($value)
{
    return $value instanceof WP_Error;
}
function wp_remote_request($url, $args = array())
{
    global $case, $own;
    $GLOBALS['calls'][] = array(
        'method' => $args['method'],
        'url' => $url,
        'timeout' => $args['timeout'],
        'settings_saved' => isset($GLOBALS['options']['skyphusion_ai_settings']),
        'token_saved' => isset($GLOBALS['options']['connectors_ai_skyphusion_ai_api_key']),
    );
    if (in_array($case, array('unreachable', 'old_cli', 'no_worker', 'flag_only'), true) || str_starts_with($case, 'address_') || ('unconfirmed' === $case && 1 < count($GLOBALS['calls']))) {
        return new WP_Error('http_request_failed', 'timed out');
    }
    if (str_ends_with($url, '/workers/subdomain')) {
        return array('body' => '{"success":true,"result":{"subdomain":"example-sub"}}');
    }
    if (str_ends_with($case, '_missing')) {
        return array('status' => 404, 'body' => '{"success":false,"errors":[{"code":10007,"message":"text of Cloudflare"}]}');
    }
    if ('refused' === $case && 'DELETE' === $args['method']) {
        return array('body' => '{"success":false,"errors":[{"code":10000,"message":"text of Cloudflare"}]}');
    }
    if ('removal_dies' === $case) {
        exit(1);
    }
    if ('throws' === $case) {
        throw new RuntimeException('transport');
    }
    $site = 'other_site' === $case ? 'https://other.example' : $own;
    if ('nointl_other' === $case) {
        $site = "https://k\xc3\xb6ln.example";
    }
    return array('body' => json_encode(array(
        'success' => true,
        'result' => array('bindings' => array(array('type' => 'plain_text', 'name' => 'SITE_URL', 'text' => $site))),
    )));
}
function wp_remote_retrieve_body($response)
{
    return $response['body'];
}
function wp_remote_retrieve_response_code($response)
{
    return $response['status'] ?? 200;
}

if ($loads) {
    require __DIR__ . '/worker-uninstall-client.php';
} else {
    function update_option($name, $value, $autoload = null)
    {
        $GLOBALS['option_saves'][$GLOBALS['blog'] ?? 1][] = $name;
        $GLOBALS['options'][$name] = $value;
        return true;
    }
}

// Another copy is loaded, and no list of active plugins names it, as with a must-use plugin.
if (in_array($case, array('loaded', 'loaded_dies'), true) || str_contains($case, 'must_use')) {
    function skyphusion_ai_settings()
    {
        return array();
    }
}
// The folder of plugins, with another copy in it.
$plugins = sys_get_temp_dir() . '/skyphusion-ai-uninstall-' . getmypid();
define('WP_PLUGIN_DIR', $plugins);
if (str_contains($case, 'other_copy')) {
    mkdir($plugins . '/second/includes', 0700, true);
    touch($plugins . '/second/skyphusion-ai.php');
    file_put_contents($plugins . '/second/includes/settings.php', '<?php function skyphusion_ai_settings() { return array(); }');
    if ('network_other_copy_loaded' === $case) {
        require $plugins . '/second/includes/settings.php';
    }
    // It runs after the late delete of the plugin, which looks for the file.
    register_shutdown_function(static function () use ($plugins) {
        register_shutdown_function(static function () use ($plugins) {
            unlink($plugins . '/second/includes/settings.php');
            unlink($plugins . '/second/skyphusion-ai.php');
            rmdir($plugins . '/second/includes');
            rmdir($plugins . '/second');
            rmdir($plugins);
        });
    });
}
// The list of the site where uninstall runs names the other copy. It is not loaded in the cases "listed".
if (str_contains($case, 'listed') || in_array($case, array('network_other_copy_loaded', 'network_must_use_other_copy'), true)) {
    $GLOBALS['options']['active_plugins'] = array('other/other.php', 'second/skyphusion-ai.php');
}

// Issue 430: a network. Each site has its own option table.
if (str_starts_with($case, 'network')) {
    // Issue #534. Five other sites, so that the late delete reaches its limit of time.
    $GLOBALS['sites'] = 'network_late_slow_require_dies' === $case ? range(1, 6) : ('network_large' === $case ? range(1, 1005) : ('network_workers' === $case ? range(1, 26) : array(1, 2, 3)));
    $GLOBALS['blog'] = 1;
    $GLOBALS['tables'] = array();
    $GLOBALS['stack'] = array();
    $GLOBALS['options']['skyphusion_ai_embed_sent_abc_9'] = '1';
    $GLOBALS['options']['skyphusion_ai_embed_count_1'] = array('n' => 1);
    foreach ($GLOBALS['sites'] as $site) {
        if (1 !== $site) {
            $GLOBALS['tables'][$site] = array(
                'skyphusion_ai_embed_sent_abc_9' => '1',
                'skyphusion_ai_embed_count_1' => array('n' => 1),
                'skyphusion_ai_embed_unremoved_5_abc' => array('count' => 1),
                'connectors_ai_skyphusion_ai_api_key' => 'uninstall-saved-token',
                'other_plugin_row' => 1,
            );
        }
    }
    if ('network_workers' === $case) {
        // Site 2 has the flag only. Site 3 has a record that is not one.
        foreach (range(3, 26) as $site) {
            $GLOBALS['tables'][$site]['skyphusion_ai_worker'] = array('url' => 'https://skyphusion-ai.site-' . $site . '.workers.dev', 'account_id' => str_repeat('c', 32));
        }
        // Issue #504.
        $GLOBALS['tables'][5]['skyphusion_ai_worker']['url'] = 'https://skyphusion-ai.a.workers.dev/. Error: text';
        $GLOBALS['tables'][6]['skyphusion_ai_worker']['url'] = 'https://some text here.workers.dev';
        // Issue #531.
        $GLOBALS['tables'][7]['skyphusion_ai_worker']['url'] = 'https://error-all-data-is-lost.run-this-now.workers.dev';
        $GLOBALS['tables'][8]['skyphusion_ai_worker']['url'] = 'https://skyphusion-ai.a.workers.dev:8443';
        $GLOBALS['tables'][2]['skyphusion_ai_worker_pending'] = 1700000000;
        $GLOBALS['tables'][3]['skyphusion_ai_worker'] = array('url' => array('x'), 'account_id' => 'uninstall-saved-token');
    }
    if ('network_site_held' === $case) {
        $GLOBALS['tables'][2]['skyphusion_ai_embed_confirmed_site'] = 'original.example';
    }
    // Issue #442. Each site has all data. Site 3 is in another network of the same installation.
    $GLOBALS['network_active'] = array(1 => array(), 7 => array());
    $full = array(
        'skyphusion_ai_settings' => array('account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'),
        'skyphusion_ai_worker' => array('url' => 'https://skyphusion-ai.example-sub.workers.dev'),
        'skyphusion_ai_activity' => array(1),
        'skyphusion_ai_embed_confirmed_site' => 'original.example',
        '_transient_cfais_lead_calls' => 1,
        '_transient_timeout_cfais_lead_calls' => 2,
        '_transient_cfais_lead_abc' => 'text',
        '_transient_cfais_other' => 1,
        'active_plugins' => array('skyphusion-ai/uninstall.php', basename(dirname(__DIR__)) . '/skyphusion-ai.php', 'gone\\skyphusion-ai.php', 'other/other.php'),
        'wpai_connector_approvals' => array(
            basename(dirname(__DIR__)) . '/skyphusion-ai.php' => array('skyphusion-ai' => true),
            'other/other.php' => array('skyphusion-ai' => true),
        ),
    );
    if (in_array($case, array('network_full', 'network_slow', 'network_other_copy', 'network_other_copy_wide', 'network_other_copy_dies', 'network_other_copy_step_dies', 'network_other_copy_loaded', 'network_other_copy_listed', 'network_must_use', 'network_must_use_other_copy'), true)) {
        $GLOBALS['tables'][2] += $full;
        $GLOBALS['tables'][3] += $full;
        $GLOBALS['tables'][3]['wpai_connector_approvals'] = array(basename(dirname(__DIR__)) . '/skyphusion-ai.php' => array('skyphusion-ai' => true, 'other' => false));
    }
    if (str_contains($case, 'other_copy')) {
        if ('network_other_copy_wide' === $case) {
            $GLOBALS['network_active'][7] = array('second/skyphusion-ai.php' => 1700000000);
        } else {
            $GLOBALS['tables'][2]['active_plugins'][] = 'second\\skyphusion-ai.php';
        }
    }
    function get_site($site)
    {
        return (object) array('network_id' => 3 === $site ? '7' : '1');
    }
    function get_network_option($network, $name, $default = false)
    {
        $GLOBALS['clock'] = ($GLOBALS['clock'] ?? 1000) + 8;
        // The limit of time of PHP ends the request while site 2 is the current one.
        if ('network_other_copy_step_dies' === $GLOBALS['case'] && 2 === $GLOBALS['blog'] && !isset($GLOBALS['step_died'])) {
            $GLOBALS['step_died'] = true;
            exit(1);
        }
        return 'active_sitewide_plugins' === $name ? $GLOBALS['network_active'][$network] : $default;
    }
    if (!function_exists('microtime')) {
        // PHP runs with the built-in one turned off. Each site takes eight seconds.
        function microtime($as_float = false)
        {
            return $GLOBALS['clock'] ?? 1000;
        }
    }
    function is_multisite()
    {
        return true;
    }
    function get_current_blog_id()
    {
        return $GLOBALS['blog'];
    }
    function get_sites($args)
    {
        return empty($args['count']) ? array_slice($GLOBALS['sites'], $args['offset'], $args['number']) : count($GLOBALS['sites']);
    }
    function switch_to_blog($site)
    {
        $GLOBALS['stack'][] = array($GLOBALS['blog'], $GLOBALS['options']);
        $GLOBALS['tables'][$GLOBALS['blog']] = $GLOBALS['options'];
        $GLOBALS['blog'] = $site;
        $GLOBALS['options'] = $GLOBALS['tables'][$site];
    }
    function ms_is_switched()
    {
        return array() !== $GLOBALS['stack'];
    }
    function restore_current_blog()
    {
        $GLOBALS['tables'][$GLOBALS['blog']] = $GLOBALS['options'];
        list($GLOBALS['blog'], $GLOBALS['options']) = array_pop($GLOBALS['stack']);
    }
}

if (!in_array($case, array('held', 'clearing', 'confirmed', 'network_held', 'network_site_held'), true)) {
    require __DIR__ . '/hold-off.php';
}

// WP-CLI with --deactivate: this copy is still loaded in the process.
if ('loaded_self' === $case) {
    require_once dirname(__DIR__) . '/skyphusion-ai.php';
}

// Issue #467. WordPress registers its error handler first, so it runs before the function of
// the plugin. It applies one filter. Then WP-CLI exits, and a page load does not.
if (str_contains($case, 'handler_')) {
    register_shutdown_function(static function () {
        $message = 'the first error';
        foreach ($GLOBALS['filters']['wp_php_error_message'] ?? array() as $callback) {
            $message = $callback($message);
        }
        $GLOBALS['error_message'] = $message;
        if (str_contains($GLOBALS['case'], 'handler_exit')) {
            echo "\n" . json_encode(uninstall_result($GLOBALS['case']));
            exit(1);
        }
    });
}

// In these cases the request ends early, or the state of interest is that of its end. A
// shutdown function that a shutdown function adds runs last, so after the one of the plugin.
if (str_ends_with($case, '_dies') || str_ends_with($case, 'once')) {
    register_shutdown_function(static function () {
        register_shutdown_function(static function () {
            echo "\n" . json_encode(uninstall_result($GLOBALS['case']));
        });
    });
}
require dirname(__DIR__) . '/uninstall.php';
if (str_ends_with($case, 'once')) {
    exit(0);
}
if ('loaded_dies' === $case) {
    exit(1);
}

function uninstall_result($case)
{
    $result = array(
        'calls' => $GLOBALS['calls'],
        'commands' => $GLOBALS['commands'],
        'options' => array_keys($GLOBALS['options']),
        'token_reads' => $GLOBALS['token_reads'],
        'token_deletes' => $GLOBALS['token_deletes'],
        'error_message' => $GLOBALS['error_message'] ?? null,
        'marker_saves' => $GLOBALS['marker_saves'],
        'warnings' => $GLOBALS['warnings'],
        'left_at_warning' => $GLOBALS['left_at_warning'] ?? null,
        'hooks' => $GLOBALS['hooks'] ?? array(),
        'cleared' => $GLOBALS['cleared'],
        'transients' => $GLOBALS['transients'],
        'option_saves' => $GLOBALS['option_saves'] ?? array(),
        'provider' => class_exists('Cloudflare_AI_Provider', false),
    );
    if (str_starts_with($case, 'network')) {
        $result['blog'] = $GLOBALS['blog'];
        $result['left'] = array();
        $result['tokens'] = array();
        foreach ($GLOBALS['tables'] as $site => $rows) {
            if ($site !== $GLOBALS['blog'] && 1 < count($rows)) {
                $result['left'][] = $site;
            }
            if (isset($rows['connectors_ai_skyphusion_ai_api_key'])) {
                $result['tokens'][] = $site;
            }
        }
        $result['other'] = array_keys($GLOBALS['tables'][2]);
        $result['third'] = array_keys($GLOBALS['tables'][3]);
        $result['approvals'] = array($GLOBALS['tables'][2]['wpai_connector_approvals'] ?? null, $GLOBALS['tables'][3]['wpai_connector_approvals'] ?? null);
    }
    return $result;
}
$result = uninstall_result($case);
if (str_starts_with($case, 'nointl')) {
    $result['has_idn'] = function_exists('idn_to_ascii');
    $result['rows'] = array(
        'stored_key' => array_key_exists('site', skyphusion_ai_embed_metadata(array('ID' => 5, 'post_title' => 't', 'post_type' => 'post'))),
        'own_address' => skyphusion_ai_embed_row_is_ours(array('site' => 'xn--bcher-kva.example', 'url' => $own . '/x')),
        'other_address' => skyphusion_ai_embed_row_is_ours(array('site' => 'xn--bcher-kva.example', 'url' => 'https://other.example/x')),
    );
    $live = skyphusion_ai_worker_live('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'uninstall-stand-in-token');
    $result['state'] = $live['state'];
    $GLOBALS['calls'] = array();
    $deploy = skyphusion_ai_worker_deploy();
    $result['origin'] = skyphusion_ai_worker_origin(skyphusion_ai_worker_site_url());
    $result['deploy'] = array(is_wp_error($deploy) ? $deploy->get_error_message() : 'deployed', array_column($GLOBALS['calls'], 'method'));
    $result['keys'] = array(
        'ascii' => skyphusion_ai_worker_site_key('https://a.example/x'),
        'solidus' => bin2hex(skyphusion_ai_worker_site_key("https://a.example\xef\xbc\x8fx")),
        'colon' => skyphusion_ai_worker_site_key("https://a.example\xef\xbc\x9a8443") === skyphusion_ai_worker_site_key('https://a.example:8443'),
        'port' => bin2hex(skyphusion_ai_worker_site_key("https://b\xc3\xbccher.example:8443/blog/")),
        'space' => skyphusion_ai_worker_site_key("https://b\xc3\xbc cher.example"),
        'zero_port' => skyphusion_ai_worker_site_key("https://b\xc3\xbccher.example:0"),
    );
}
echo json_encode($result);

<?php
/**
 * Run uninstall.php as WordPress does: no plugin loaded, only core functions.
 * Issue #294. The first argument names the case. The result is one JSON line.
 */

$case = $argv[1] ?? 'ours';
define('ABSPATH', sys_get_temp_dir() . '/');
define('WP_UNINSTALL_PLUGIN', 'skyphusion-ai/uninstall.php');
define('WP_CLI', true);
if ('no_credentials' !== $case) {
    putenv('CLOUDFLARE_API_KEY=uninstall-stand-in-token');
    putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
} else {
    putenv('CLOUDFLARE_API_KEY');
    putenv('CLOUDFLARE_ACCOUNT_ID');
}

$GLOBALS['calls'] = array();
$GLOBALS['commands'] = array();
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
class WP_CLI
{
    public static function add_command($name, $callback)
    {
        $GLOBALS['commands'][] = $name;
    }
}
class WP_Upgrader
{
    public static function create_lock($name, $timeout = null)
    {
        return true;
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

foreach (array('add_action', 'add_filter', 'remove_action', 'remove_filter', 'add_shortcode', 'register_activation_hook', 'register_deactivation_hook', 'wp_clear_scheduled_hook', 'delete_transient') as $name) {
    eval('function ' . $name . '() { return true; }');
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
    return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default;
}
function delete_option($name)
{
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
    if ('unreachable' === $case) {
        return new WP_Error('http_request_failed', 'timed out');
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
    return 200;
}

if ('loaded' === $case) {
    function skyphusion_ai_settings()
    {
        return array();
    }
}

// Issue 430: a network. Each site has its own option table.
if (str_starts_with($case, 'network')) {
    $GLOBALS['sites'] = 'network_large' === $case ? range(1, 1005) : array(1, 2, 3);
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
    if ('network_site_held' === $case) {
        $GLOBALS['tables'][2]['skyphusion_ai_embed_confirmed_site'] = 'original.example';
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
        return array_slice($GLOBALS['sites'], $args['offset'], $args['number']);
    }
    function switch_to_blog($site)
    {
        $GLOBALS['stack'][] = array($GLOBALS['blog'], $GLOBALS['options']);
        $GLOBALS['tables'][$GLOBALS['blog']] = $GLOBALS['options'];
        $GLOBALS['blog'] = $site;
        $GLOBALS['options'] = $GLOBALS['tables'][$site];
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

require dirname(__DIR__) . '/uninstall.php';

$result = array(
    'calls' => $GLOBALS['calls'],
    'commands' => $GLOBALS['commands'],
    'options' => array_keys($GLOBALS['options']),
);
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
if (str_starts_with($case, 'network')) {
    $result['blog'] = $GLOBALS['blog'];
    $result['left'] = array();
    foreach ($GLOBALS['tables'] as $site => $rows) {
        if ($site !== $GLOBALS['blog'] && 1 < count($rows)) {
            $result['left'][] = $site;
        }
    }
    $result['other'] = array_keys($GLOBALS['tables'][2]);
}
echo json_encode($result);

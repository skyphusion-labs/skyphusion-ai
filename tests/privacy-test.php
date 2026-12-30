<?php
/**
 * Suggested privacy policy text for the assistant Worker. Issue #293.
 *
 * The suite's add_action stand-in records nothing and its get_option stand-in
 * reads one fixture, so this file runs in its own process. The assertions go
 * through the hook that the plugin really registers.
 */

if (getenv('SKYPHUSION_AI_PRIVACY_CHILD') !== '1') {
    $privacy_cmd = 'SKYPHUSION_AI_PRIVACY_CHILD=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
    $privacy_lines = array();
    $privacy_code = 1;
    exec($privacy_cmd . ' 2>&1', $privacy_lines, $privacy_code);
    $privacy_text = implode("\n", $privacy_lines);
    expect('privacy child exits 0', $privacy_code, 0);
    if ($privacy_code !== 0) {
        fwrite(STDERR, $privacy_text . "\n");
    }
    expect('privacy child ran to its last assertion', strpos($privacy_text, 'ok privacy: end') !== false, true);
    return;
}

// Functions below sit inside this block so they are declared only in the child.
// PHP hoists a top-level function even after an early return.
if (true) {
$privacy_failures = 0;

function privacy_expect($label, $actual, $expected)
{
    global $privacy_failures;
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}\n  actual: " . var_export($actual, true) . "\n  expected: " . var_export($expected, true) . "\n");
        $privacy_failures++;
        return;
    }
    fwrite(STDOUT, "ok {$label}\n");
}

define('ABSPATH', __DIR__ . '/');

$GLOBALS['privacy_hooks'] = array();
$GLOBALS['privacy_options'] = array();
$GLOBALS['privacy_added'] = array();

function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
{
    $GLOBALS['privacy_hooks'][$hook][] = array($callback, $priority);
}
function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['privacy_options']) ? $GLOBALS['privacy_options'][$name] : $default;
}
function wp_parse_url($url)
{
    return parse_url($url);
}
function esc_html__($text, $domain = 'default')
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

require dirname(__DIR__) . '/includes/worker.php';
require dirname(__DIR__) . '/includes/privacy.php';

/** Fire admin_init the way WordPress does, for the privacy callback only. */
function privacy_admin_init()
{
    $GLOBALS['privacy_added'] = array();
    foreach ($GLOBALS['privacy_hooks']['admin_init'] as $row) {
        if ($row[0] === 'skyphusion_ai_privacy_register') {
            call_user_func($row[0]);
        }
    }
    return $GLOBALS['privacy_added'];
}

/** The visitor text: every paragraph that the copy button keeps. */
function privacy_public($html)
{
    return (string) preg_replace('#<p class="privacy-policy-tutorial">.*?</p>#s', '', $html);
}

/** Added text for one saved Worker record. */
function privacy_for(array $record)
{
    $GLOBALS['privacy_options']['skyphusion_ai_worker'] = $record + array('url' => 'https://skyphusion-ai.example.workers.dev');
    $added = privacy_admin_init();
    return isset($added[0]) ? privacy_public($added[0][1]) : '';
}

$privacy_registered = array();
foreach ((array) ($GLOBALS['privacy_hooks']['admin_init'] ?? array()) as $row) {
    if ($row[0] === 'skyphusion_ai_privacy_register') {
        $privacy_registered[] = $row[1];
    }
}
// WordPress compares the suggested texts on admin_init at priority 100.
privacy_expect('privacy: one admin_init hook, before the WordPress compare', count($privacy_registered) === 1 && $privacy_registered[0] < 100, true);

// Without the WordPress function the hook does nothing and does not stop.
$GLOBALS['privacy_options']['skyphusion_ai_worker'] = array('url' => 'https://skyphusion-ai.example.workers.dev');
privacy_expect('privacy: no WordPress function, nothing added', privacy_admin_init(), array());

// Declared here, not at the top, so the check above runs without it.
function wp_add_privacy_policy_content($name, $text)
{
    $GLOBALS['privacy_added'][] = array($name, $text);
}

$GLOBALS['privacy_options'] = array();
privacy_expect('privacy: no saved Worker, nothing added', privacy_admin_init(), array());

$GLOBALS['privacy_options']['skyphusion_ai_worker'] = array('account_id' => str_repeat('a', 32));
privacy_expect('privacy: a record with no address adds nothing', privacy_admin_init(), array());

$plain = privacy_for(array('gateway_id' => ''));
privacy_expect('privacy: a saved Worker adds one text', count($GLOBALS['privacy_added']), 1);
privacy_expect('privacy: the text is under the plugin name', $GLOBALS['privacy_added'][0][0], 'Skyphusion AI for Cloudflare');
privacy_expect('privacy: the owner note is marked and is not in the visitor text', strpos($GLOBALS['privacy_added'][0][1], 'privacy-policy-tutorial') !== false && strpos($plain, 'suggested text') === false, true);

// The text must follow the script. When the script reads the address, the text
// says so, with the limiter and the counter time.
$script = (string) file_get_contents(dirname(__DIR__) . '/worker/index.js');
privacy_expect('privacy: the Worker script reads CF-Connecting-IP', strpos($script, 'CF-Connecting-IP') !== false, true);
foreach (array(
    'reads your IP address',
    'first 64 bits',
    'Cloudflare Workers rate limiting',
    'The counter covers ' . SKYPHUSION_AI_WORKER_RATE_PERIOD . ' seconds.',
    'does not write your IP address to storage or to a log',
    'to Skyphusion',
    'limit the number of requests',
    'Worker logs',
    'Cloudflare receives your IP address',
) as $needed) {
    privacy_expect('privacy: the text says: ' . $needed, strpos($plain, $needed) !== false, true);
}

// Issue #328. The form sends nothing when the script does not run.
privacy_expect('privacy: without the script the question is not sent', strpos($plain, 'If that script does not run, your question does not leave your browser.') !== false, true);
privacy_expect('privacy: the text does not put the question in the page address', strpos($plain, 'page address'), false);

// The browser script holds no store. The text says so.
$edge = (string) file_get_contents(dirname(__DIR__) . '/assets/js/assistant-edge.js');
privacy_expect('privacy: the browser script uses no cookie or storage', preg_match('/cookie|localStorage|sessionStorage|indexedDB/i', $edge), 0);

privacy_expect('privacy: no gateway, no gateway sentence', strpos($plain, 'go through Cloudflare AI Gateway'), false);

$on = privacy_for(array('gateway_id' => 'gw', 'gateway_collect' => 'true', 'gateway_cache' => '3600', 'gateway_route' => ''));
privacy_expect('privacy: log collection on is said', strpos($on, 'Log collection is on') !== false, true);
privacy_expect('privacy: log collection on does not also say off', strpos($on, 'not to collect a log'), false);
privacy_expect('privacy: the cache time is said', strpos($on, 'for one hour') !== false, true);
privacy_expect('privacy: no route, no other provider sentence', strpos($on, 'another AI provider'), false);

$off = privacy_for(array('gateway_id' => 'gw', 'gateway_collect' => 'false', 'gateway_cache' => 'skip', 'gateway_route' => 'r1'));
privacy_expect('privacy: log collection off is said', strpos($off, 'not to collect a log') !== false, true);
privacy_expect('privacy: log collection off does not say on', strpos($off, 'Log collection is on'), false);
privacy_expect('privacy: a skipped cache is said', strpos($off, 'not to use its cache') !== false, true);
privacy_expect('privacy: a route names another provider', strpos($off, 'another AI provider') !== false, true);

// Issues #402 and #407. A log choice does not stop a billing entry or a Logpush job.
foreach (array('on' => $on, 'off' => $off) as $privacy_choice => $privacy_said) {
    foreach (array(
        'For some paid calls, Cloudflare can still keep a log entry when the Worker asked for none. That entry does not hold your question or the answer.',
        'The site owner can also set Cloudflare to export AI Gateway logs. The export can hold your question, earlier questions and answers in an encrypted copy that the site owner can open, also for calls that the Worker asked AI Gateway not to log.',
    ) as $needed) {
        privacy_expect('privacy: log collection ' . $privacy_choice . ' says: ' . $needed, strpos($privacy_said, htmlspecialchars($needed, ENT_QUOTES, 'UTF-8')) !== false, true);
    }
}
privacy_expect('privacy: no gateway, no export sentence', strpos($plain, 'export'), false);
privacy_for(array('gateway_id' => 'gw', 'gateway_collect' => 'false'));
$privacy_whole = $GLOBALS['privacy_added'][0][1];
privacy_expect('privacy: the owner note names the Logpush job', strpos($privacy_whole, 'Check if your gateway has a Logpush job.') !== false, true);
privacy_expect('privacy: the owner note names the host of each call', strpos($privacy_whole, 'chat calls go to the host of Cloudflare AI Gateway. Embedding, text tool, image and speech calls go to api.cloudflare.com and name the gateway.') !== false, true);
$privacy_zero = privacy_for(array('gateway_id' => '0', 'gateway_collect' => 'false'));
privacy_expect('privacy: a gateway id of 0 is a gateway', strpos($privacy_zero, 'go through Cloudflare AI Gateway') !== false, true);
privacy_for(array('gateway_id' => 'gw', 'gateway_collect' => 'false'));
privacy_expect('privacy: Logpush is for the owner only', strpos(privacy_public($privacy_whole), 'Logpush'), false);

// The readmes cover the plugin calls and the Worker calls.
$privacy_readme = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');
privacy_expect('privacy: readme.txt does not say that only the gateway setting logs prompts', strpos($privacy_readme, 'Prompts are logged only when'), false);
privacy_expect('privacy: readme.txt names Logpush', strpos($privacy_readme, 'A Logpush job on your gateway exports the encrypted prompts and responses whatever you choose.') !== false, true);
foreach (array(
    'For the calls of the plugin, your gateway settings decide if there is a log entry, except for the paid calls named below.',
    'The assistant Worker uses the Log prompts choice from its last deploy. With that choice on, it asks for a log of its text calls also when logging is off in your gateway. With that choice off, it asks for no log entry.',
    'A call paid through Unified Billing is logged even when logging is off in your gateway or the Worker asks for no log. Cloudflare says that such an entry holds no prompt and no response.',
) as $needed) {
    privacy_expect('privacy: readme.txt says: ' . $needed, strpos($privacy_readme, $needed) !== false, true);
}
$privacy_readme_md = (string) file_get_contents(dirname(__DIR__) . '/README.md');
privacy_expect('privacy: README.md does not say that embedding calls log no prompts', strpos($privacy_readme_md, 'Embedding calls do not log prompts.'), false);
privacy_expect('privacy: README.md names Logpush', strpos($privacy_readme_md, 'A Logpush job on the gateway exports the encrypted text of the model calls that go through it, whatever the choice is.') !== false, true);

$default = privacy_for(array('gateway_id' => 'gw', 'gateway_cache' => ''));
privacy_expect('privacy: an unset cache names the gateway settings', strpos($default, 'cache settings of the gateway apply') !== false, true);

// A setting that changed after the deploy does not change the live Worker.
$GLOBALS['privacy_options']['skyphusion_ai_settings'] = array('gateway_id' => 'new', 'log_prompts' => '1');
privacy_expect('privacy: the text follows the deploy record, not the settings', strpos(privacy_for(array('gateway_id' => '')), 'AI Gateway, in the account'), false);

$main = (string) file_get_contents(dirname(__DIR__) . '/skyphusion-ai.php');
privacy_expect('privacy: the plugin loads the file', strpos($main, "require_once __DIR__ . '/includes/privacy.php';") !== false, true);

if ($privacy_failures > 0) {
    exit(1);
}
fwrite(STDOUT, "ok privacy: end\n");
exit(0);
}

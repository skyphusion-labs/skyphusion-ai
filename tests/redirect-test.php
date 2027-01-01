<?php
/**
 * Calls do not follow redirects (issue 451).
 * Loaded after assistant-stream-test.php, which leaves the saved index, the
 * assistant settings and stream_clear() in place.
 *
 * Part A reads the source. Every shipped HTTP call must pass redirection 0,
 * as a literal, so a new call without it fails here.
 * Part B drives the code with a redirect status.
 */

/**
 * The code tokens of one PHP source, without space and comments.
 *
 * @return array<int, array{0: int|string, 1: string, 2: int}>
 */
function redirect_tokens($source)
{
    $tokens = array();
    $line = 1;
    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            $line = $token[2];
            if (T_WHITESPACE === $token[0] || T_COMMENT === $token[0] || T_DOC_COMMENT === $token[0]) {
                continue;
            }
            $tokens[] = array($token[0], $token[1], $line);
            continue;
        }
        $tokens[] = array($token, $token, $line);
    }
    return $tokens;
}

/**
 * The index of the bracket that closes the one at $open.
 */
function redirect_close(array $tokens, $open)
{
    $depth = 0;
    for ($i = $open, $n = count($tokens); $i < $n; $i++) {
        $text = $tokens[$i][1];
        if ('(' === $text || '[' === $text || '{' === $text || '${' === $text) {
            $depth++;
        } elseif (')' === $text || ']' === $text || '}' === $text) {
            $depth--;
            if (0 === $depth) {
                return $i;
            }
        }
    }
    return $n - 1;
}

/**
 * The parts of a bracket, split at its own commas.
 *
 * @return array<int, array{0: int, 1: int}> First and last index of each part.
 */
function redirect_parts(array $tokens, $open)
{
    $close = redirect_close($tokens, $open);
    $parts = array();
    $start = $open + 1;
    for ($i = $open + 1; $i < $close; $i++) {
        $text = $tokens[$i][1];
        if ('(' === $text || '[' === $text || '{' === $text) {
            $i = redirect_close($tokens, $i);
        } elseif (',' === $text) {
            $parts[] = array($start, $i - 1);
            $start = $i + 1;
        }
    }
    if ($start < $close) {
        $parts[] = array($start, $close - 1);
    }
    return $parts;
}

/**
 * Why the array literal from $first to $last is not safe. Empty when it is.
 */
function redirect_literal_problem(array $tokens, $first, $last)
{
    $open = $first;
    if (T_ARRAY === $tokens[$first][0]) {
        $open = $first + 1;
    } elseif ('[' !== $tokens[$first][1]) {
        return 'the arguments are not an array literal';
    }
    if (redirect_close($tokens, $open) !== $last) {
        return 'the arguments are more than one array literal';
    }
    $found = array();
    foreach (redirect_parts($tokens, $open) as $part) {
        if (T_ELLIPSIS === $tokens[$part[0]][0]) {
            return 'the arguments spread another array';
        }
        if ($part[1] - $part[0] < 2 || T_DOUBLE_ARROW !== $tokens[$part[0] + 1][0]) {
            continue;
        }
        if ('redirection' === trim($tokens[$part[0]][1], '\'"')) {
            $found[] = $part[1] - $part[0] === 2 ? $tokens[$part[1]][1] : 'not a literal';
        }
    }
    if (array('0') !== $found) {
        return "the arguments do not set 'redirection' => 0";
    }
    return '';
}

/**
 * Read one source.
 *
 * @return array{calls: int, sends: int, reads: array<int, string>, problems: array<int, string>}
 */
function redirect_scan($source, $file)
{
    $tokens = redirect_tokens($source);
    $calls = 0;
    $sends = 0;
    $reads = array();
    $problems = array();
    $function = '';
    $from = 0;
    // PHP names of functions, classes and methods are not case-sensitive.
    $senders = '/^(wp_(safe_)?remote_(get|post|request|head))$/i';
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $id = $tokens[$i][0];
        $text = ltrim($tokens[$i][1], '\\');
        $at = $file . ':' . $tokens[$i][2] . ' ' . $function . ': ';
        $previous = $i > 0 ? $tokens[$i - 1][0] : '';
        $next = $i + 1 < $n ? $tokens[$i + 1][1] : '';
        if (T_FUNCTION === $id && $i + 1 < $n && T_STRING === $tokens[$i + 1][0]) {
            $function = $tokens[$i + 1][1];
            $from = $i;
            $i++;
            continue;
        }
        if (T_ENCAPSED_AND_WHITESPACE === $id && preg_match('/^wp_(safe_)?remote_$/i', $text)) {
            $problems[] = $at . 'a sender name is made at run time';
            continue;
        }
        if (T_CONSTANT_ENCAPSED_STRING === $id) {
            // A sender named in a string is a call that this scan cannot read.
            $value = trim($text, '\'"');
            if (preg_match($senders, $value) && ($i < 2 || 'function_exists' !== strtolower($tokens[$i - 2][1]))) {
                $problems[] = $at . 'a sender is named in a string';
            }
            // The start of a sender name, or literal parts that join to one.
            $joined = $value;
            for ($j = $i; $j + 2 < $n && '.' === $tokens[$j + 1][1] && T_CONSTANT_ENCAPSED_STRING === $tokens[$j + 2][0]; $j += 2) {
                $joined .= trim($tokens[$j + 2][1], '\'"');
            }
            if (preg_match('/^wp_(safe_)?remote_$/i', $value) || ($joined !== $value && preg_match($senders, $joined))) {
                $problems[] = $at . 'a sender name is made at run time';
            }
            // These filters can change the limit after the call set it.
            if (preg_match('/^http_request_(args|redirection_count)$/i', $value)) {
                $problems[] = $at . 'a filter can change the redirect limit: ' . $value;
            }
            continue;
        }
        // A model base class of the AI Client can have its own send method,
        // which sets no limit. AbstractApiBasedModel has none.
        if (T_EXTENDS === $previous && preg_match('/Model$/i', $text) && !preg_match('/(^|\\\\)AbstractApiBasedModel$/i', $text)) {
            $problems[] = $at . 'a model base class that can send by itself: ' . $text;
            continue;
        }
        // A local file is fine. Each such call is listed and compared below.
        if ('(' === $next && preg_match('/^(file_get_contents|fopen|copy)$/i', $text)
            && T_OBJECT_OPERATOR !== $previous && T_DOUBLE_COLON !== $previous && T_FUNCTION !== $previous) {
            $parts = redirect_parts($tokens, $i + 1);
            $argument = '';
            for ($j = $parts ? $parts[0][0] : 0; $parts && $j <= $parts[0][1]; $j++) {
                $argument .= $tokens[$j][1];
            }
            $reads[] = $file . ' ' . $function . ': ' . strtolower($text) . '(' . $argument . ')';
            continue;
        }
        if (preg_match('/(^|\\\\)(WP_Http|Requests)$/i', $text)) {
            $problems[] = $at . 'another HTTP class: ' . $text;
            continue;
        }
        if ('(' === $next && preg_match('/^(curl_(exec|multi_exec)|fsockopen|pfsockopen|stream_socket_client|download_url|wp_get_http_headers|_wp_http_get_object|wp_remote_fopen)$/i', $text)) {
            $problems[] = $at . 'another HTTP sender: ' . $text;
            continue;
        }
        if (0 === strcasecmp('getHttpTransporter', $text)) {
            // Only the direct form getHttpTransporter()->send( $request, $options ).
            $open = $i + 5;
            $direct = $open < $n && 0 === strcasecmp('send', $tokens[$i + 4][1]) && '(' === $tokens[$open][1];
            $parts = $direct ? redirect_parts($tokens, $open) : array();
            if (2 !== count($parts) || $parts[1][0] !== $parts[1][1] || T_VARIABLE !== $tokens[$parts[1][0]][0]) {
                $problems[] = $at . 'the transporter is not sent with one options variable';
                continue;
            }
            $sends++;
            $options = $tokens[$parts[1][0]][1];
            $closed = false;
            for ($j = $from; $j < $i; $j++) {
                if ($options !== $tokens[$j][1]) {
                    continue;
                }
                if ('=' === $tokens[$j + 1][1]) {
                    $closed = false;
                } elseif (0 === strcasecmp('setMaxRedirects', $tokens[$j + 2][1])) {
                    $closed = '0' === $tokens[$j + 4][1] && ')' === $tokens[$j + 5][1];
                }
            }
            if (!$closed) {
                $problems[] = $at . 'the options do not call setMaxRedirects( 0 )';
            }
            continue;
        }
        if (!preg_match($senders, $text) || '(' !== $next || T_OBJECT_OPERATOR === $previous || T_DOUBLE_COLON === $previous) {
            continue;
        }
        $calls++;
        $parts = redirect_parts($tokens, $i + 1);
        if (count($parts) < 2) {
            $problems[] = $at . $text . ' has no arguments array';
            continue;
        }
        list($first, $last) = $parts[1];
        if ($first === $last && T_VARIABLE === $tokens[$first][0]) {
            // Before the call, each use of the variable in the function is an
            // assignment of a safe array. So no branch can give another array.
            $name = $tokens[$first][1];
            $assigned = 0;
            $problem = '';
            for ($j = $from; $j < $i && '' === $problem; $j++) {
                if ($name !== $tokens[$j][1] || $j === $first) {
                    continue;
                }
                if ('=' !== $tokens[$j + 1][1]) {
                    $problem = $name . ' is not only assigned before the call';
                    break;
                }
                $start = $j + 2;
                $stop = $start;
                while ($stop + 1 < $i && ';' !== $tokens[$stop + 1][1]) {
                    $stop++;
                    if ('(' === $tokens[$stop][1] || '[' === $tokens[$stop][1]) {
                        $stop = redirect_close($tokens, $stop);
                    }
                }
                $assigned++;
                $problem = redirect_literal_problem($tokens, $start, $stop);
            }
            if (0 === $assigned && '' === $problem) {
                $problem = $name . ' is not assigned before the call';
            }
        } else {
            $problem = redirect_literal_problem($tokens, $first, $last);
        }
        if ('' !== $problem) {
            $problems[] = $at . $text . ': ' . $problem;
        }
    }
    return array('calls' => $calls, 'sends' => $sends, 'reads' => $reads, 'problems' => $problems);
}

$redirect_root = dirname(__DIR__);
$redirect_calls = 0;
$redirect_sends = 0;
$redirect_problems = array();
$redirect_files = (array) glob($redirect_root . '/*.php');
// With the subfolders of includes.
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($redirect_root . '/includes', FilesystemIterator::SKIP_DOTS)) as $redirect_file) {
    if ('php' === strtolower($redirect_file->getExtension())) {
        $redirect_files[] = $redirect_file->getPathname();
    }
}
sort($redirect_files);
$redirect_reads = array();
foreach ($redirect_files as $redirect_file) {
    $redirect_found = redirect_scan((string) file_get_contents($redirect_file), substr($redirect_file, strlen($redirect_root) + 1));
    $redirect_reads = array_merge($redirect_reads, $redirect_found['reads']);
    $redirect_calls += $redirect_found['calls'];
    $redirect_sends += $redirect_found['sends'];
    $redirect_problems = array_merge($redirect_problems, $redirect_found['problems']);
}
expect('#451 every shipped HTTP call passes redirection 0', $redirect_problems, array());
// A new shipped file changes this number.
expect('#493 the scan read every shipped file', count($redirect_files), 47);
// Each of these reads a local file. A new call must not take a URL.
expect('#493 the file calls are the known local reads', $redirect_reads, array(
    'includes/backfill.php skyphusion_ai_backfill_image_file: file_get_contents($path)',
    'includes/worker.php skyphusion_ai_worker_deploy_locked: file_get_contents($path)',
));
// A new call changes this number. Check its status handling, then raise it.
expect('#451 the scan saw every HTTP call', $redirect_calls, 17);
expect('#451 the scan saw the one transporter call', $redirect_sends, 1);

// The scan must report each of these.
$redirect_planted = array(
    'no key' => "wp_remote_get( \$u, array( 'timeout' => 1 ) );",
    'value 5' => "wp_remote_post( \$u, array( 'redirection' => 5 ) );",
    'key only inside headers' => "wp_remote_request( \$u, array( 'headers' => array( 'redirection' => 0 ) ) );",
    'variable without the key' => "\$a = array( 'timeout' => 1 ); wp_remote_request( \$u, \$a );",
    'variable changed after the array' => "\$a = array( 'redirection' => 0 ); \$a['redirection'] = 5; wp_remote_request( \$u, \$a );",
    'added array' => "wp_remote_head( \$u, array( 'redirection' => 0 ) + \$more );",
    'no arguments' => "wp_safe_remote_get( \$u );",
    'named in a string' => "call_user_func( 'wp_remote_get', \$u );",
    'curl' => "curl_exec( \$handle );",
    'transporter without the limit' => "\$m->getHttpTransporter()->send( \$r, \$o );",
    'transporter with 5' => "\$o->setMaxRedirects( 5 ); \$m->getHttpTransporter()->send( \$r, \$o );",
    'wp_remote_fopen' => "wp_remote_fopen( \$u );",
    'capital letters' => "WP_Remote_Get( \$u );",
    'transporter in capital letters' => "\$m->GETHTTPTRANSPORTER()->send( \$r, \$o );",
    'joined name' => "\$f = 'wp_remote_' . 'get'; \$f( \$u );",
    'joined from other parts' => "\$f = 'wp_' . 'remote_get'; \$f( \$u );",
    'name from a variable' => "\$f = 'wp_remote_' . \$verb; \$f( \$u );",
    'name inside a string' => "\$f = \"wp_remote_{\$verb}\"; \$f( \$u );",
    'two branches, one without the key' => "if ( \$x ) { \$a = array( 'timeout' => 1 ); } else { \$a = array( 'redirection' => 0 ); } wp_remote_get( \$u, \$a );",
    'changed in one branch' => "if ( \$x ) { \$a = array( 'redirection' => 0 ); \$a['redirection'] = 5; } else { \$a = array( 'redirection' => 0 ); } wp_remote_get( \$u, \$a );",
    'AI Client base class with a send method' => "class M extends AbstractOpenAiCompatibleTextGenerationModel {}",
    'request filter' => "add_filter( 'http_request_args', 'f' );",
    'redirect count filter' => "add_filter( 'http_request_redirection_count', 'f' );",
);
foreach ($redirect_planted as $redirect_name => $redirect_code) {
    $redirect_found = redirect_scan('<?php function planted() { ' . $redirect_code . ' }', 'planted.php');
    expect('#451 the scan reports: ' . $redirect_name, count($redirect_found['problems']) > 0, true);
}

// The scan lists each of these, so the comparison with the known reads fails.
foreach (array('file_get_contents', 'FOpen', 'copy') as $redirect_name) {
    $redirect_found = redirect_scan('<?php function planted() { ' . $redirect_name . "( 'https://example.com/', 'r' ); }", 'planted.php');
    expect('#493 the scan lists: ' . $redirect_name, count($redirect_found['reads']), 1);
}

// Part B.
if (!function_exists('skyphusion_ai_health_store_fetch')) {
    require_once $redirect_root . '/includes/health.php';
}
$redirect_keys = array('cfais_status', 'cfais_settings', 'cfais_stored', 'cfais_options', 'cfais_store', 'cfais_bodies', 'cfais_body', 'cfais_calls', 'cfais_last_post', 'cfais_last_request', 'cfais_request_urls', 'cfais_user_id', 'cfais_can', 'cfais_on_post');
$redirect_kept = array();
foreach ($redirect_keys as $redirect_key) {
    if (array_key_exists($redirect_key, $GLOBALS)) {
        $redirect_kept[$redirect_key] = $GLOBALS[$redirect_key];
    }
}
$redirect_env = array('CLOUDFLARE_API_KEY' => getenv('CLOUDFLARE_API_KEY'), 'CLOUDFLARE_ACCOUNT_ID' => getenv('CLOUDFLARE_ACCOUNT_ID'));
$redirect_token = 'sentinel-token-' . str_repeat('c', 30);
putenv('CLOUDFLARE_API_KEY=' . $redirect_token);
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_user_id'] = 4;
$GLOBALS['cfais_can']['read'] = true;
$GLOBALS['cfais_settings']['gateway_id'] = '';
$GLOBALS['cfais_stored']['gateway_id'] = '';
unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['cfais_options']['skyphusion_ai_neurons']);
unset($GLOBALS['cfais_options']['skyphusion_ai_gateway_down']);
skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'roles'));

/**
 * One streamed answer whose chat call gets $status.
 * With $progress, the body arrives through the progress callback.
 *
 * @return array{text: string, printed: string, cached: string|null}
 */
function redirect_stream($prompt, $status, $body, $progress)
{
    stream_clear();
    $GLOBALS['cfais_status'] = $status;
    if ($progress) {
        $GLOBALS['cfais_on_post'] = function () use ($body) {
            skyphusion_ai_assistant_stream_chunk($body);
        };
    } else {
        $GLOBALS['cfais_bodies'] = array($body);
    }
    ob_start();
    $text = skyphusion_ai_assistant_stream_live($prompt);
    $printed = (string) ob_get_clean();
    unset($GLOBALS['cfais_on_post']);
    return array(
        'text' => $text,
        'printed' => $printed,
        'cached' => skyphusion_ai_prompt_cache_read('assistant', skyphusion_ai_assistant_model(), $prompt, '', false),
    );
}

// No final newline, so no line is complete before the status is read.
$redirect_event = 'data: {"text":"The shirt"}';
foreach (array('whole body' => false, 'progress callback' => true) as $redirect_name => $redirect_progress) {
    // The control. The same case with 200 answers, so the redirect case below is not empty by accident.
    $redirect_got = redirect_stream('linen ok ' . $redirect_name, 200, $redirect_event, $redirect_progress);
    expect('#451 control, ' . $redirect_name . ': a 200 stream answers', array($redirect_got['text'], $redirect_got['cached']), array('The shirt', 'The shirt'));
    expect('#451 control, ' . $redirect_name . ': a 200 stream prints the text', strpos($redirect_got['printed'], 'The shirt') !== false, true);
    $redirect_got = redirect_stream('linen moved ' . $redirect_name, 302, $redirect_event, $redirect_progress);
    expect('#451 ' . $redirect_name . ': a redirected stream is no answer', $redirect_got['text'], '');
    expect('#451 ' . $redirect_name . ': a redirected stream prints nothing', $redirect_got['printed'], '');
    expect('#451 ' . $redirect_name . ': a redirected stream is not kept', $redirect_got['cached'], null);
}

update_option('skyphusion_ai_worker', array('url' => 'https://skyphusion-ai.example.workers.dev', 'revision' => 4, 'site_key' => skyphusion_ai_embed_site_key(), 'site_url' => skyphusion_ai_worker_saved_home()), false);
$redirect_pages = '{"pages":[{"title":"Linen shirt","url":"https://shop.example/linen"}]}';
stream_clear();
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_bodies'] = array($redirect_pages);
$redirect_got = skyphusion_ai_worker_retrieve('linen');
expect('#451 control: the member search reads a 200 page list', isset($redirect_got[0]['title']) ? $redirect_got[0]['title'] : '', 'Linen shirt');
$GLOBALS['cfais_status'] = 302;
$GLOBALS['cfais_bodies'] = array($redirect_pages);
expect('#451 a redirected member search is blocked', skyphusion_ai_worker_retrieve('linen'), array('state' => 'blocked'));
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);

// Guards. These paths already fail on any status outside 2xx; they stay so.
$GLOBALS['cfais_status'] = 302;
$redirect_account = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$redirect_script = 'https://api.cloudflare.com/client/v4/accounts/' . $redirect_account . '/workers/scripts/skyphusion-ai';
$redirect_reply = '{"success":true,"result":{}}';
foreach (array('Worker upload' => 'PUT', 'Worker removal' => 'DELETE') as $redirect_name => $redirect_method) {
    $GLOBALS['cfais_bodies'] = array($redirect_reply);
    $redirect_got = skyphusion_ai_worker_api($redirect_method, $redirect_script, $redirect_token, '', 'application/json');
    expect('#451 ' . $redirect_name . ': a redirect is an error', is_wp_error($redirect_got) ? $redirect_got->get_error_code() : 'no error', 'skyphusion_ai_worker');
    expect('#451 ' . $redirect_name . ': the error does not hold the token', is_wp_error($redirect_got) && false === strpos($redirect_got->get_error_message(), $redirect_token), true);
}
$GLOBALS['cfais_bodies'] = array($redirect_reply);
$redirect_got = skyphusion_ai_vectorize_request('GET', skyphusion_ai_vectorize_url($redirect_account, 'skyphusion-ai', 'info'), $redirect_token, '', 'application/json');
expect('#451 Vectorize: a redirect is an error', is_wp_error($redirect_got) ? $redirect_got->get_error_code() : 'no error', 'skyphusion_ai_embed');
$GLOBALS['cfais_bodies'] = array($redirect_reply);
$redirect_got = skyphusion_ai_health_store_fetch($redirect_account, 'skyphusion-ai', $redirect_token);
expect('#451 health: a redirect is unreachable', $redirect_got['state'], 'unreachable');
expect('#451 the AI Client error text is not empty for a redirect', skyphusion_ai_provider_error_message(302, array()), 'Cloudflare returned HTTP 302.');

$GLOBALS['cfais_settings']['gateway_id'] = 'shop-gw';
$GLOBALS['cfais_stored']['gateway_id'] = 'shop-gw';
// The stand-in for the reply body is the same for both calls, so only the status differs.
$GLOBALS['cfais_body'] = '{"errors":[{"code":2009}]}';
// The control. A 401 starts the hour, so the check below can fail.
redirect_stream('linen refused', 401, $redirect_event, true);
expect('#451 control: a refused gateway call starts the fallback', skyphusion_ai_gateway_fallback_active('chat'), true);
unset($GLOBALS['cfais_options']['skyphusion_ai_gateway_down']);
redirect_stream('linen gateway', 302, $redirect_event, true);
expect('#451 the redirected call went to the gateway', strpos((string) $GLOBALS['cfais_last_post']['url'], 'gateway.ai.cloudflare.com') !== false, true);
expect('#451 a redirect starts no gateway fallback', skyphusion_ai_gateway_fallback_active('chat'), false);

foreach ($redirect_keys as $redirect_key) {
    if (array_key_exists($redirect_key, $redirect_kept)) {
        $GLOBALS[$redirect_key] = $redirect_kept[$redirect_key];
    } else {
        unset($GLOBALS[$redirect_key]);
    }
}
foreach ($redirect_env as $redirect_name => $redirect_value) {
    putenv(false === $redirect_value ? $redirect_name : $redirect_name . '=' . $redirect_value);
}

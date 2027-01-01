<?php
/**
 * Uninstall deletes each option and each transient that the plugin writes (issue #442).
 *
 * The names come from the code. The uninstall list and the Reset list are written by hand.
 */

/**
 * The names that the source text writes. A name that cannot be read is file:argument.
 *
 * @param array $sources File name => PHP text without comments.
 * @return string[]
 */
function uninstall_written_names($sources)
{
    $own = '(?:skyphusion_ai|cloudflare_ai|cfais)_[a-z_]+';
    $bodies = array();
    foreach ($sources as $text) {
        foreach (array_slice(preg_split('/\bfunction (?=\w+\()/', $text), 1) as $part) {
            $bodies[strstr($part, '(', true)] = $part;
        }
    }
    // A call gives the name in the body of that function. A variable gives its last value.
    $read = static function ($value, $body, $depth = 0) use (&$read, $bodies, $own) {
        if (preg_match("/^'($own)'/", $value, $found)) {
            return $found[1];
        }
        if (4 < $depth) {
            return '';
        }
        if (preg_match('/^(\w+)\(/', $value, $found) && isset($bodies[$found[1]])) {
            return preg_match('/\breturn ([^;]+);(?!.*\breturn )/s', $bodies[$found[1]], $back) ? $read($back[1], $bodies[$found[1]], $depth + 1) : '';
        }
        if (preg_match('/^\$\w+/', $value, $found) && preg_match_all('/' . preg_quote($found[0], '/') . '\s*=\s*([^=;][^;]*);/', $body, $set)) {
            return $read(end($set[1]), $body, $depth + 1);
        }
        return '';
    };
    $names = array();
    foreach ($sources as $file => $text) {
        foreach (preg_split('/\bfunction (?=\w+\()/', $text) as $part) {
            preg_match_all('/\b(update_option|add_option|set_transient|create_lock)\(\s*([^,;]+)/', $part, $calls, PREG_SET_ORDER);
            foreach ($calls as $call) {
                if (str_starts_with(ltrim($call[2]), "'wpai_connector_approvals'")) {
                    continue;
                }
                $name = $read($call[2], $part);
                $names[] = '' === $name ? $file . ':' . trim($call[2]) : ('create_lock' === $call[1] ? $name . '.lock' : ('set_transient' === $call[1] ? '_transient_' : '') . $name);
            }
        }
    }
    $names = array_values(array_unique($names));
    sort($names);
    return $names;
}

/** The names that uninstall does not delete. */
function uninstall_names_missed($names, $uninstall)
{
    preg_match_all("/delete_option\( '([^']+)' \)/", $uninstall, $options);
    preg_match_all("/delete_transient\( '([^']+)' \)/", $uninstall, $transients);
    preg_match_all("/esc_like\( '([^']+)' \)/", $uninstall, $prefixes);
    $exact = array_merge($options[1], preg_replace('/^/', '_transient_', $transients[1]));
    return array_values(array_filter($names, static function ($name) use ($exact, $prefixes) {
        foreach ($prefixes[1] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return false;
            }
        }
        return !in_array($name, $exact, true);
    }));
}

$names_root = dirname(__DIR__);
$names_sources = array();
foreach (array_merge(array($names_root . '/skyphusion-ai.php'), glob($names_root . '/includes/*.php')) as $names_file) {
    $names_sources[basename($names_file)] = php_strip_whitespace($names_file);
}
$names_uninstall = (string) file_get_contents($names_root . '/uninstall.php');
$names_written = uninstall_written_names($names_sources);

// These lines take the name from a caller or from a choice. Read the names by hand.
$names_by_hand = array(
    'assistant.php:$key' => array('_transient_skyphusion_ai_assistant_last_'),
    'embed.php:$name' => array('skyphusion_ai_embed_unremoved_', 'skyphusion_ai_embed_sent_'),
    "gateway.php:skyphusion_ai_gateway_down_option( \$route['kind'] )" => array('skyphusion_ai_gateway_down', 'skyphusion_ai_gateway_down_run'),
    // An SQL statement in embed-step.php adds these two.
    'locks' => array('skyphusion_ai_embed_step_lock', 'skyphusion_ai_embed_removal_lock'),
);
$names_known = array_diff($names_written, array_keys($names_by_hand));
expect('#442 the names come from the code', array(40 < count($names_known), in_array('skyphusion_ai_worker', $names_known, true), in_array('_transient_cfais_lead_', $names_known, true)), array(true, true, true));
expect('#442 uninstall deletes each option and transient that the plugin writes', uninstall_names_missed(array_merge($names_known, ...array_values($names_by_hand)), $names_uninstall), array());
$names_made_up = uninstall_written_names(array('a.php' => "<?php function f() { update_option( 'skyphusion_ai_made_up', 1 ); set_transient( g(), 1 ); } function g() { return 'cfais_made_up_' . 1; }"));
expect('#442 the check finds an option and a transient that uninstall does not name', uninstall_names_missed($names_made_up, $names_uninstall), array('_transient_cfais_made_up_', 'skyphusion_ai_made_up'));
expect('#442 uninstall deletes each name that Reset deletes', uninstall_names_missed(array_merge(skyphusion_ai_reset_option_names(), preg_replace('/^/', '_transient_', skyphusion_ai_reset_transient_names())), $names_uninstall), array());

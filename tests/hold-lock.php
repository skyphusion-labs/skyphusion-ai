<?php
/**
 * The Worker lock of a copy answer when the request ends hard. Issue #454.
 *
 * exit() skips a finally block and runs the shutdown functions, as a fatal
 * error does. tests/embed-hold-test.php runs this file in its own process:
 * php tests/hold-lock.php die|busy|done
 */

define('ABSPATH', __DIR__ . '/');
$hl_mode = $argv[1] ?? '';

function __($text)
{
    return $text;
}
function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}
class WP_Error
{
    public function __construct($code = '', $message = '')
    {
    }
}
function maybe_unserialize($value)
{
    return $value;
}
function add_action()
{
}
function add_filter()
{
}
function get_option($name, $fallback = false)
{
    return $fallback;
}
function skyphusion_ai_embed_site_key()
{
    return 'copy.example';
}
function skyphusion_ai_embed_index_name($name)
{
    return (string) $name;
}
function skyphusion_ai_embed_lock_take()
{
    return 'held';
}
function skyphusion_ai_embed_lock_release()
{
}
function skyphusion_ai_embed_removal_lock_name()
{
    return 'removal';
}
function skyphusion_ai_worker_lock()
{
    return 'busy' !== $GLOBALS['hl_mode'];
}
class WP_Upgrader
{
    public static function release_lock($name)
    {
        echo "released\n";
    }
}

/** A site on hold. The read inside the copy answer ends the request or fails. */
class Hl_Db
{
    public $options = 'wp_options';
    public $last_error = '';
    private $given = array();
    public function prepare($query, $args)
    {
        $this->given = (array) $args;
        return $query;
    }
    public function get_results($query)
    {
        $rows = array((object) array('option_name' => 'siteurl', 'option_value' => 'x'));
        if (in_array('skyphusion_ai_embed_confirmed_site', $this->given, true)) {
            $rows[] = (object) array('option_name' => 'skyphusion_ai_embed_confirmed_site', 'option_value' => 'shop.example');
            return $rows;
        }
        // Only the marker is asked for: this is the copy answer, under the lock.
        if ('die' === $GLOBALS['hl_mode']) {
            exit(0);
        }
        $this->last_error = 'the read failed';
        return array();
    }
}
$GLOBALS['wpdb'] = new Hl_Db();

require dirname(__DIR__) . '/includes/embed-hold.php';

skyphusion_ai_embed_hold_answer('copy', 'shop.example', 'copy.example');
if ('busy' === $hl_mode) {
    exit(0);
}

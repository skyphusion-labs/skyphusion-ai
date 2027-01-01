<?php
/**
 * The hold of a site whose address is not the confirmed one. Issues #426 and #346.
 *
 * The other tests start with a kept read, so they have no hold. These tests
 * read the options and the post records from a stand-in of the database.
 */

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id()
    {
        return $GLOBALS['ho_blog'] ?? 1;
    }
}

/** The tables of one site, with a switch for each read that must fail. */
class Ho_Db extends Pl_Record_Db
{
    private $given = array();
    /** The reads that fail: options, records, meta, names, nosite, second. */
    public $broken = '';
    public $meta_batches = 0;
    /** What another request does after this number of batches of post records. */
    public $after_batch = null;
    /** What another request does after a lock row is written. */
    public $on_insert = null;
    /** What another request does at the read-back of the install id. */
    public $on_install_read = null;
    public function prepare($query, ...$args)
    {
        $this->given = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        return parent::prepare($query, ...$args);
    }
    private function rows_of_meta()
    {
        $rows = array();
        foreach ($GLOBALS['cfais_embed_meta'] as $post => $meta) {
            foreach ($meta as $key => $value) {
                $rows[] = (object) array('meta_id' => sprintf('%u', crc32($post . '|' . $key)), 'post_id' => (string) $post, 'meta_key' => $key, 'meta_value' => is_array($value) ? serialize($value) : $value);
            }
        }
        return $rows;
    }
    private function broke()
    {
        $this->last_error = 'the read failed';
        return array();
    }
    public function get_results($query)
    {
        if (strpos($query, 'SELECT option_name, option_value') === 0) {
            // The second of the two option reads of the first value.
            if ('options' === $this->broken || ('second' === $this->broken && in_array('skyphusion_ai_embed_site', $this->given, true))) {
                return $this->broke();
            }
            // No error, and no row of the site address.
            if ('nosite' === $this->broken) {
                return array();
            }
            if (null !== $this->on_install_read && in_array('skyphusion_ai_embed_install', $this->given, true)) {
                $other = $this->on_install_read;
                $this->on_install_read = null;
                $given = $this->given;
                $other();
                // The writes of the other request prepare their own statements.
                $this->given = $given;
            }
            $rows = array((object) array('option_name' => 'siteurl', 'option_value' => 'https://any.example'));
            foreach (array_intersect($this->given, array_keys($GLOBALS['cfais_options'])) as $name) {
                $value = $GLOBALS['cfais_options'][$name];
                $rows[] = (object) array('option_name' => $name, 'option_value' => is_array($value) ? serialize($value) : $value);
            }
            return $rows;
        }
        if (strpos($query, 'SELECT option_name FROM') === 0) {
            if ('names' === $this->broken) {
                return $this->broke();
            }
            $rows = array();
            foreach (array_keys($GLOBALS['cfais_options']) as $name) {
                foreach (array_slice($this->given, 0, 3) as $like) {
                    if (count($rows) < $this->given[3] && strpos($name, rtrim($like, '%')) === 0) {
                        $rows[] = (object) array('option_name' => $name);
                    }
                }
            }
            return $rows;
        }
        if (strpos($query, 'SELECT meta_value') === 0) {
            if ('records' === $this->broken) {
                return $this->broke();
            }
            $rows = array_values(array_filter($this->rows_of_meta(), function ($row) {
                return $row->meta_key === $this->given[0];
            }));
            usort($rows, static function ($a, $b) {
                return (int) $a->post_id - (int) $b->post_id;
            });
            return array_slice(strpos($query, ' DESC ') !== false ? array_reverse($rows) : $rows, 0, $this->given[1]);
        }
        if (strpos($query, 'SELECT meta_id') === 0) {
            if ('meta' === $this->broken) {
                return $this->broke();
            }
            return array_slice(array_values(array_filter($this->rows_of_meta(), function ($row) {
                return in_array($row->meta_key, array_slice($this->given, 0, -1), true);
            })), 0, end($this->given));
        }
        return parent::get_results($query);
    }
    public function query($query)
    {
        if (strpos($query, 'INSERT IGNORE') === 0 && null !== $this->on_insert) {
            $added = parent::query($query);
            ($this->on_insert)($this->given[0]);
            return $added;
        }
        if (strpos($query, 'DELETE FROM wp_postmeta WHERE meta_id') !== 0) {
            return parent::query($query);
        }
        $ids = array_flip(array_map('strval', $this->given));
        foreach ($this->rows_of_meta() as $row) {
            if (isset($ids[$row->meta_id])) {
                unset($GLOBALS['cfais_embed_meta'][$row->post_id][$row->meta_key]);
            }
        }
        ++$this->meta_batches;
        if (null !== $this->after_batch) {
            ($this->after_batch)($this->meta_batches);
        }
        return count($ids);
    }
}

/** Read the saved values again, as the next request does. */
function ho_next_request()
{
    unset($GLOBALS['skyphusion_ai_embed_hold_kept'], $GLOBALS['skyphusion_ai_embed_posts']);
    $GLOBALS['skyphusion_ai_embed_proof'] = array();
}

/** A site with an index and a Worker on https://shop.example. */
function ho_fresh()
{
    hold_off();
    pl_fresh();
    $GLOBALS['cfais_options']['home'] = 'https://shop.example';
    unset($GLOBALS['cfais_options']['skyphusion_ai_worker'], $GLOBALS['cfais_options']['skyphusion_ai_worker_pending'], $GLOBALS['ho_blog']);
    $GLOBALS['wpdb'] = new Ho_Db();
    ho_next_request();
}

/** The confirmed site is now on another address, as a copy is. */
function ho_moved($home = 'https://copy.example')
{
    skyphusion_ai_embed_site_hold();
    $GLOBALS['cfais_options']['home'] = $home;
    ho_next_request();
    $GLOBALS['pl_log'] = array();
    $GLOBALS['cfais_calls'] = 0;
}

/** A create whose reply is lost. The index is there and is empty. */
function ho_lost_create()
{
    pl_index_name('new-index');
    $config = get_option(skyphusion_ai_embed_option_name(), array());
    update_option(skyphusion_ai_embed_option_name(), array_merge($config, array('created' => 0, 'account' => '')), false);
    delete_option(skyphusion_ai_embed_schema_option());
    $GLOBALS['pl_missing'] = array('a:new-index' => true);
    $GLOBALS['pl_on'] = array('POST a:' => static function () {
        unset($GLOBALS['pl_missing']['a:new-index']);
    });
    $GLOBALS['pl_count'] = 0;
    $state = skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'];
    unset($GLOBALS['pl_missing'], $GLOBALS['pl_on'], $GLOBALS['pl_count']);
    return $state;
}

/** Make a stored post hold this number of entries. */
function ho_grow($id, $count)
{
    for ($part = 1; $part < $count; $part++) {
        $GLOBALS['pl_index']['a:skyphusion-ai']['p' . $id . '-' . $part] = array('id' => 'p' . $id . '-' . $part, 'values' => array(0.25, 0.5));
    }
    $text = skyphusion_ai_embed_text($GLOBALS['cfais_posts_by_id'][$id], array('title', 'content', 'excerpt'));
    skyphusion_ai_embed_place_accepted($id, str_repeat('a', 32), 'skyphusion-ai', $count, hash('sha256', $text));
    skyphusion_ai_embed_part_set($id, $count);
}

/** The rows with this start in the option table. */
function ho_rows($start)
{
    return array_filter($GLOBALS['cfais_options'], static function ($name) use ($start) {
        return strpos($name, $start) === 0;
    }, ARRAY_FILTER_USE_KEY);
}

function ho_waiting()
{
    $rows = array();
    foreach (skyphusion_ai_embed_pending_removals() as $row) {
        $rows[$row['post_id']] = $row['tried'] ?? 0;
    }
    ksort($rows);
    return $rows;
}

/** One command: the requests, the lines, and whether it failed. */
function ho_embed($args, $flags = array())
{
    $GLOBALS['cfais_calls'] = 0;
    $GLOBALS['cfais_cli_log'] = array();
    unset($GLOBALS['cfais_cli_error']);
    skyphusion_ai_embed_cli($args, $flags);
    return array($GLOBALS['cfais_calls'], $GLOBALS['cfais_cli_log'], isset($GLOBALS['cfais_cli_error']));
}

/** Answer as the form does. */
function ho_post($answer, $saved = null, $now = null)
{
    $keys = skyphusion_ai_embed_hold_keys();
    $_POST = array(
        'skyphusion_ai_embed_hold_answer' => $answer,
        'skyphusion_ai_embed_hold_saved' => $saved ?? $keys['saved'],
        'skyphusion_ai_embed_hold_now' => $now ?? $keys['now'],
    );
    $stopped = '';
    try {
        skyphusion_ai_embed_handle_hold();
    } catch (Throwable $error) {
        $stopped = $error->getMessage();
    }
    $_POST = array();
    return $stopped;
}

function ho_answer($answer)
{
    $keys = skyphusion_ai_embed_hold_keys();
    $result = skyphusion_ai_embed_hold_answer($answer, $keys['saved'], $keys['now']);
    return is_wp_error($result) ? $result->get_error_code() : $result['state'];
}

function ho_code($result)
{
    return is_wp_error($result) ? $result->get_error_code() : 'sent';
}

if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = '', $name = '_wpnonce')
    {
        echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '" />';
    }
}

function ho_print($function, ...$args)
{
    ob_start();
    $function(...$args);
    return (string) ob_get_clean();
}

$ho_db = $GLOBALS['wpdb'];
$ho_options = $GLOBALS['cfais_options'];
$ho_meta = $GLOBALS['cfais_embed_meta'];
$ho_posts = $GLOBALS['cfais_posts_by_id'];
$ho_can = $GLOBALS['cfais_can'];
$ho_code = 'skyphusion_ai_embed_site_hold';

// N28. The hold is worked out on each request.
ho_fresh();
expect('N28 a site on its own address has no hold', array(skyphusion_ai_embed_hold_reason(), $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']), array('', 'shop.example'));
$GLOBALS['cfais_options']['home'] = 'http://shop.example/';
ho_next_request();
expect('N28 http and https are the same address', skyphusion_ai_embed_hold_reason(), '');
$ho_reasons = array();
foreach (array('https://www.shop.example', 'https://shop.example:8443', 'https://shop.example/new', 'https://copy.example', '') as $ho_home) {
    $GLOBALS['cfais_options']['home'] = $ho_home;
    ho_next_request();
    $ho_reasons[] = skyphusion_ai_embed_hold_reason();
}
expect('N28 another host, port or path is a hold, and so is no address', $ho_reasons, array('address', 'address', 'address', 'address', 'no_address'));
$GLOBALS['cfais_options']['home'] = 'https://shop.example';
ho_next_request();
$GLOBALS['wpdb']->broken = 'options';
expect('N28 a read that fails is a hold', array(skyphusion_ai_embed_hold_reason(), skyphusion_ai_embed_site_hold()), array('unread', true));
$GLOBALS['wpdb']->broken = '';
expect('N28 and the next good read ends it', skyphusion_ai_embed_site_hold(), false);
$GLOBALS['cfais_options']['skyphusion_ai_embed_copy_clearing'] = 'skyphusion-ai-1';
ho_next_request();
expect('N28 the clearing marker is a hold', skyphusion_ai_embed_hold_reason(), 'clearing');
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_copy_clearing']);
ho_next_request();
$ho_network = array(skyphusion_ai_embed_site_hold());
$ho_first_site = $GLOBALS['cfais_options'];
// Site 2 has its own confirmed address. Site 3 is a copy with the address of site 1.
foreach (array(2 => array('https://two.example', 'two.example'), 3 => array('https://shop.example', 'three.example')) as $ho_id => $ho_site) {
    $GLOBALS['ho_blog'] = $ho_id;
    $GLOBALS['cfais_options']['home'] = $ho_site[0];
    $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'] = $ho_site[1];
    $ho_network[] = skyphusion_ai_embed_site_hold();
}
$GLOBALS['ho_blog'] = 1;
$GLOBALS['cfais_options'] = $ho_first_site;
$ho_network[] = skyphusion_ai_embed_site_hold();
expect('N28 after switch_to_blog the answer is the one of that site', $ho_network, array(false, false, true, false));

// N29. The three functions that send.
$ho_after = $GLOBALS['cfais_after_request'];
ho_fresh();
$ho_url = skyphusion_ai_vectorize_url(str_repeat('a', 32), 'skyphusion-ai', '');
$ho_tries = static function () use ($ho_url) {
    // The stand-in of the index reads a full body. Here each reply is empty.
    $GLOBALS['cfais_body_from_request'] = null;
    $GLOBALS['cfais_after_request'] = null;
    $codes = array();
    foreach (array('POST upsert', 'POST insert', 'POST delete_by_ids', 'POST query/more', 'POST metadata_index/create', 'DELETE ', 'PUT ', 'POST query', 'POST get_by_ids', 'GET info') as $try) {
        list($method, $path) = explode(' ', $try);
        $codes[$try] = ho_code(skyphusion_ai_vectorize_request($method, $ho_url . ('' === $path ? '' : '/' . $path), 't', '{}', 'application/json'));
    }
    foreach (array('PUT', 'POST', 'DELETE', 'PATCH', 'GET') as $method) {
        $codes['worker ' . $method] = ho_code(skyphusion_ai_worker_api($method, 'https://api.cloudflare.com/client/v4/accounts/' . str_repeat('a', 32) . '/workers/scripts/x', 't', '', ''));
    }
    return array_keys($codes, 'skyphusion_ai_embed_site_hold', true);
};
expect('N29 with no hold no call is stopped', $ho_tries(), array());
ho_moved();
expect('N29 under a hold only reads are sent', $ho_tries(), array('POST upsert', 'POST insert', 'POST delete_by_ids', 'POST query/more', 'POST metadata_index/create', 'DELETE ', 'PUT ', 'worker PUT', 'worker POST', 'worker DELETE', 'worker PATCH'));
expect('N29 the reads were sent', $GLOBALS['cfais_calls'], 4);
$GLOBALS['cfais_after_request'] = $ho_after;
$ho_stop = skyphusion_ai_embed_hold_error();
$ho_lists = array();
foreach (array_keys(skyphusion_ai_embed_error_codes()) as $ho_list) {
    if (skyphusion_ai_embed_error_is($ho_stop, $ho_list)) {
        $ho_lists[] = $ho_list;
    }
}
expect('N29 the code of the hold is in no list of the errors', $ho_lists, array());

// N29. Each entry, with a stand-in that notes each request that is not a read.
$ho_entries = static function () {
    $actions = array();
    foreach (glob(dirname(__DIR__) . '/includes/*.php') as $file) {
        preg_match_all("/add_action\\( 'admin_post_(?:nopriv_)?skyphusion_ai_[a-z_]+', '([a-z_]+)' \\)/", (string) file_get_contents($file), $found);
        $actions = array_merge($actions, $found[1]);
    }
    $entries = array();
    foreach (array_unique($actions) as $action) {
        // The answer itself has its own tests.
        if ('skyphusion_ai_embed_handle_hold' !== $action && function_exists($action)) {
            $entries[$action] = $action;
        }
    }
    foreach (array('run', 'rebuild', 'reconcile', 'retry', 'purge', 'delete-index') as $command) {
        $entries['embed ' . $command] = static function () use ($command) {
            skyphusion_ai_embed_cli(array($command), array('yes' => true));
        };
    }
    $entries['embed --yes'] = static function () {
        skyphusion_ai_embed_cli(array(), array('yes' => true));
    };
    $entries['embed move'] = static function () {
        skyphusion_ai_embed_cli(array('move'), array('index' => 'another-index'));
    };
    foreach (array('cli_deploy', 'cli_remove', 'cli_forget', 'uninstall') as $worker) {
        $entries['worker ' . $worker] = 'skyphusion_ai_worker_' . $worker;
    }
    $entries['REST step'] = static function () {
        skyphusion_ai_embed_rest_step(new Step_Request());
    };
    foreach (array('on_step_event', 'on_removal_event', 'hidden_event', 'check_run', 'step_now', 'removal_ensure', 'take_update_check', 'take_account_note', 'remove_hidden', 'delete_index', 'reconcile_all', 'retry_all') as $event) {
        $entries[$event] = 'skyphusion_ai_embed_' . $event;
    }
    $entries['save'] = static function () {
        pl_store(1, 2, 'B');
        pl_store(9, 2);
        pl_hide(2);
    };
    $entries['delete'] = static function () {
        skyphusion_ai_embed_on_delete(3);
        skyphusion_ai_embed_after_delete(3);
    };
    $entries['reset'] = 'skyphusion_ai_reset_apply';
    // Issue 417: a record with no post row.
    $entries['reconcile of a post that is gone'] = static function () {
        unset($GLOBALS['cfais_posts_by_id'][3]);
        $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
        $GLOBALS['wpdb']->ids = array_keys($GLOBALS['cfais_posts_by_id']);
        skyphusion_ai_embed_reconcile_all();
    };
    // Issue 405: the reply to the create was lost, and the index has no entry.
    $entries['ensure after a lost create'] = 'ho_lost_create';
    // Issue 428: a removal in more than one group.
    $entries['a large removal'] = static function () {
        ho_grow(3, 250);
        pl_hide(3);
        skyphusion_ai_embed_on_removal_event();
    };
    return $entries;
};
$ho_drive = static function ($held) use ($ho_entries) {
    $sent = array();
    foreach ($ho_entries() as $name => $entry) {
        ho_fresh();
        foreach (array(1, 2, 3) as $id) {
            pl_store($id, 2);
        }
        $GLOBALS['cfais_can'] = array('manage_options' => true);
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://skyphusion-ai.example-sub.workers.dev', 'secret' => 'x', 'account_id' => str_repeat('a', 32), 'site_key' => 'shop.example');
        if ($held) {
            ho_moved();
        }
        // A post that waits to be stored, and an assistant that a deploy needs.
        pl_write(4, 2);
        $GLOBALS['skyphusion_ai_embed_posts'] = array_values($GLOBALS['cfais_posts_by_id']);
        $GLOBALS['wpdb']->ids = array_keys($GLOBALS['cfais_posts_by_id']);
        skyphusion_ai_assistant_apply(array('enabled' => '1', 'audience' => 'public'));
        $GLOBALS['cfais_calls'] = 0;
        $GLOBALS['ho_sent'] = array();
        ob_start();
        try {
            $entry();
        } catch (Throwable $stop) {
            unset($stop);
        }
        ob_end_clean();
        if (array() !== $GLOBALS['ho_sent']) {
            $sent[] = $name;
        }
    }
    return $sent;
};
$GLOBALS['cfais_after_request'] = static function ($url, $args) use ($ho_after) {
    if (1 === preg_match('#/(vectorize|workers)/#', $url) && 'GET' !== $args['method'] && 1 !== preg_match('#/(query|get_by_ids)$#', $url)) {
        $GLOBALS['ho_sent'][] = $args['method'] . ' ' . $url;
    }
    // The Worker at Cloudflare names the address of now, so only the hold can refuse.
    if (strpos($url, '/workers/') !== false) {
        return array('cf_status' => 200, 'body' => json_encode(array('success' => true, 'result' => array(
            'subdomain' => 'example-sub',
            'enabled' => true,
            'bindings' => array(array('type' => 'plain_text', 'name' => 'SITE_URL', 'text' => $GLOBALS['cfais_options']['home'])),
        ))));
    }
    return $ho_after($url, $args);
};
$ho_open = $ho_drive(false);
$ho_must = array('reconcile of a post that is gone', 'ensure after a lost create', 'a large removal', 'skyphusion_ai_embed_handle_run', 'skyphusion_ai_worker_handle_deploy', 'embed delete-index', 'embed move', 'worker cli_deploy', 'save', 'delete');
expect('N29 with no hold these entries send a change', array_values(array_diff($ho_must, $ho_open)), array());
expect('N29 under a hold no entry sends a change', $ho_drive(true), array());
$GLOBALS['cfais_after_request'] = $ho_after;

// N29. No other code sends to an index or a Worker.
$ho_senders = array();
$ho_plain = array();
foreach (array_merge(glob(dirname(__DIR__) . '/*.php'), glob(dirname(__DIR__) . '/includes/*.php')) as $ho_file) {
    $ho_in = '';
    $ho_prior = null;
    foreach (token_get_all((string) file_get_contents($ho_file)) as $ho_token) {
        if (!is_array($ho_token) || in_array($ho_token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            continue;
        }
        if (T_FUNCTION === $ho_prior && T_STRING === $ho_token[0]) {
            $ho_in = $ho_token[1];
        } elseif (T_STRING === $ho_token[0] && in_array($ho_token[1], array('skyphusion_worker_call', 'wp_remote_request', 'wp_remote_post', 'wp_remote_get', 'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_request', 'wp_remote_head'), true)) {
            $ho_senders[$ho_token[1]][basename($ho_file) . ':' . $ho_in] = true;
        }
        if (T_CONSTANT_ENCAPSED_STRING === $ho_token[0] && 1 === preg_match('#/(vectorize|workers)/#', $ho_token[1])) {
            $ho_plain[basename($ho_file) . ':' . $ho_in] = true;
        }
        $ho_prior = $ho_token[0];
    }
}
$ho_names = static function ($found) {
    $found = array_keys($found);
    sort($found);
    return $found;
};
$ho_http = array();
foreach ($ho_senders as $ho_sender => $ho_places) {
    if ('skyphusion_worker_call' !== $ho_sender) {
        $ho_http += $ho_places;
    }
}
expect('N29 one function calls the host', $ho_names($ho_senders['skyphusion_worker_call']), array('embed.php:skyphusion_ai_worker_op'));
expect('N29 the functions that send HTTP are known', $ho_names($ho_http), array(
    'assistant.php:skyphusion_ai_assistant_safety_ok',
    'assistant.php:skyphusion_ai_assistant_stream_relay',
    'assistant.php:skyphusion_ai_assistant_text',
    'backfill.php:skyphusion_ai_backfill_call',
    'budget.php:skyphusion_ai_neuron_embeddings_post',
    'embed.php:skyphusion_ai_vectorize_request',
    // It has its own GET. It is the one exception (issue 437, N29).
    'health.php:skyphusion_ai_health_store_fetch',
    'insights.php:skyphusion_ai_insight_write_next',
    'links.php:skyphusion_ai_link_ask',
    'models.php:skyphusion_ai_account_models_refresh',
    'models.php:skyphusion_ai_model_licence_accept',
    'prompts.php:skyphusion_ai_prompt_test',
    'provider.php:skyphusion_ai_query',
    'settings.php:skyphusion_ai_connection_check',
    'translate.php:skyphusion_ai_translate',
    'worker.php:skyphusion_ai_worker_api',
    // A search question to the public address of the Worker.
    'worker.php:skyphusion_ai_worker_retrieve',
));
expect('N29 the functions that name an index or Worker address are known', $ho_names($ho_plain), array(
    'embed.php:skyphusion_ai_vectorize_url',
    'embed.php:skyphusion_ai_vectorize_url_parts',
    'worker.php:skyphusion_ai_worker_check_address',
    'worker.php:skyphusion_ai_worker_deploy_locked',
    'worker.php:skyphusion_ai_worker_script_url',
));
$ho_health_src = (string) file_get_contents(dirname(__DIR__) . '/includes/health.php');
preg_match('/^function skyphusion_ai_health_store_fetch\(.*?^}/ms', $ho_health_src, $ho_fetch);
expect('N29 the one exception sends a GET only', array(substr_count($ho_fetch[0], 'wp_remote_'), 1 === preg_match("/'method'\s*=>\s*'GET'|wp_remote_get/", $ho_fetch[0])), array(substr_count($ho_fetch[0], 'wp_remote_'), true));

// N30. Under a hold nothing runs, and a removal waits.
ho_fresh();
foreach (array(1, 2, 3) as $ho_id) {
    pl_store($ho_id, 2);
}
ho_moved();
$ho_before = $GLOBALS['cfais_embed_meta'][3];
$GLOBALS['step_cron'] = array();
pl_hide(1);
skyphusion_ai_embed_on_delete(2);
unset($GLOBALS['cfais_posts_by_id'][2]);
$ho_changed = pl_write(3, 2, 'C');
skyphusion_ai_embed_sync_post($ho_changed);
expect('N30 a hidden and a deleted post wait, with no request', array($GLOBALS['cfais_calls'], ho_waiting()), array(0, array(1 => 0, 2 => 0)));
expect('N30 the record of a stored post does not change', $GLOBALS['cfais_embed_meta'][3], $ho_before);
$ho_cursor = $GLOBALS['cfais_options']['skyphusion_ai_embed_cursor'] ?? null;
skyphusion_ai_embed_on_removal_event();
skyphusion_ai_embed_on_step_event();
skyphusion_ai_embed_hidden_event();
skyphusion_ai_embed_removal_ensure();
skyphusion_ai_embed_schedule('step');
expect('N30 the events do nothing and queue nothing', array($GLOBALS['cfais_calls'], ho_waiting(), array_keys($GLOBALS['step_cron']), $GLOBALS['cfais_options']['skyphusion_ai_embed_cursor'] ?? null), array(0, array(1 => 0, 2 => 0), array(), $ho_cursor));
expect('N30 a delete by id says held, and saves no record of a sent delete', array(skyphusion_ai_embed_delete_ids(array('1'), str_repeat('a', 32), 'skyphusion-ai', 't', 1), array_values(preg_grep('/^skyphusion_ai_embed_sent_/', array_keys($GLOBALS['cfais_options'])))), array('held', array()));
expect('N23 reconcile does not say reconciled', skyphusion_ai_embed_reconcile_all()['state'], 'hold');
expect('N30 the answer keeps the records', array(ho_answer('moved'), skyphusion_ai_embed_site_hold(), ho_waiting()), array('moved', false, array(1 => 0, 2 => 0)));
expect('N30 and it queues the removal event', isset($GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()]), true);
$GLOBALS['pl_log'] = array();
skyphusion_ai_embed_on_removal_event();
expect('N30 then the event sends the two deletes', array(count(pl_sent('delete_by_ids')), ho_waiting()), array(2, array()));

// N30. The paths of issues 404 to 435. Each one does nothing under a hold.
ho_fresh();
ho_moved();
$ho_lost = ho_lost_create();
expect('N30 the check of the index sends nothing and sets no schema mark', array($ho_lost, $GLOBALS['cfais_calls'], ho_rows('skyphusion_ai_embed_schema')), array('hold', 0, array()));

ho_fresh();
pl_store(1, 2);
ho_moved();
unset($GLOBALS['cfais_posts_by_id'][1]);
$ho_before = $GLOBALS['cfais_embed_meta'][1];
$GLOBALS['skyphusion_ai_embed_posts'] = array();
$ho_ran = array(skyphusion_ai_embed_reconcile_all()['state'], ho_embed(array('reconcile'))[2]);
expect('N30 a record with no post row stays, also at a reconcile', array($ho_ran, $GLOBALS['cfais_calls'], $GLOBALS['cfais_embed_meta'][1], ho_waiting()), array(array('hold', true), 0, $ho_before, array()));

ho_fresh();
pl_store(1, 1);
$ho_cursor = array_merge(skyphusion_ai_embed_cursor(), array('state' => 'failed'));
skyphusion_ai_embed_cursor_save($ho_cursor);
ho_moved();
$ho_ran = ho_embed(array('retry'));
expect('N30 a retry sends nothing and does not end the failed run', array($ho_ran[0], $ho_ran[2], skyphusion_ai_embed_cursor()['state']), array(0, true, 'failed'));

// A failed read of the terms does not say that the post must leave.
$ho_terms = static function ($status, $fail) {
    ho_fresh();
    unset($GLOBALS['cfais_wp_term_fail']);
    pf_config(array('tax_mode' => 'include', 'terms' => array('news')));
    pl_private_on();
    $GLOBALS['cfais_wp_terms'] = array(1 => array('category' => array('news')));
    pl_store(1, 1);
    ho_moved();
    // With no Worker on record, the rule for private posts reads the Worker at Cloudflare.
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    $GLOBALS['cfais_posts_by_id'][1]['post_status'] = $status;
    $GLOBALS['cfais_wp_terms'] = array(1 => array('category' => $fail ? array('news') : array('other')));
    $GLOBALS['cfais_wp_term_fail'] = $fail ? array('category' => 'error') : array();
    $state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1]);
    $found = array(!empty($state['held']), $GLOBALS['cfais_calls'], array_keys(ho_waiting()), skyphusion_ai_embed_failed(1));
    rp_terms_end();
    return $found;
};
expect('N30 a failed term read queues no removal and marks nothing', $ho_terms('publish', true), array(true, 0, array(), false));
expect('N30 a failed term read of a private post sends no Worker read', $ho_terms('private', true), array(true, 0, array(), false));
expect('N30 a draft waits, also with a failed term read', $ho_terms('draft', true), array(true, 0, array(1), false));
expect('N30 a post that the terms leave out waits', $ho_terms('publish', false), array(true, 0, array(1), false));

// The record of a large delete, and the waiting row next to it, stay.
ho_fresh();
pl_store(1, 1);
ho_grow(1, 250);
ho_moved();
$ho_sent_name = skyphusion_ai_embed_sent_name(1, str_repeat('a', 32), 'skyphusion-ai');
$ho_far_name = skyphusion_ai_embed_sent_name(1, str_repeat('b', 32), 'skyphusion-ai');
$GLOBALS['cfais_options'][$ho_sent_name] = $GLOBALS['cfais_options'][$ho_far_name] = '0123456789abcdef:250:100:0';
$ho_records = ho_rows('skyphusion_ai_embed_sent_');
pl_hide(1);
skyphusion_ai_embed_on_removal_event();
skyphusion_ai_embed_delete_ids(array('p1'), str_repeat('b', 32), 'skyphusion-ai', 't', 1);
skyphusion_ai_embed_delete_index(true);
expect('N30 the records of a large delete stay, also for another account and at Delete index', array($GLOBALS['cfais_calls'], ho_waiting(), 2 === count($ho_records), ho_rows('skyphusion_ai_embed_sent_') === $ho_records), array(0, array(1 => 0), true, true));

// The mark of a text that was never sent.
ho_fresh();
pl_write(1, 1);
skyphusion_ai_embed_unsent_note(1);
skyphusion_ai_embed_fail_set(1, true);
ho_moved();
$ho_marked = skyphusion_ai_embed_unsent(1);
skyphusion_ai_embed_on_delete(1);
pl_store(2, 1);
expect('N30 a deleted post whose text was never sent does not wait, and a new post gets no mark', array($ho_marked, $GLOBALS['cfais_calls'], ho_waiting(), skyphusion_ai_embed_unsent(2)), array(true, 0, array(), false));

// The saved position of a long read.
ho_fresh();
pl_long_legacy(1, 10000, array(9999));
// The helper puts its own database in place.
$GLOBALS['wpdb'] = new Ho_Db();
ho_next_request();
pl_hide(1);
$ho_seek = pl_seek(1);
$ho_record = array($GLOBALS['cfais_embed_meta'][1], ho_rows('skyphusion_ai_embed_unremoved_'));
ho_moved();
skyphusion_ai_embed_on_removal_event();
expect('N30 a removal that reads in parts stays at its position', array($ho_seek, $GLOBALS['cfais_calls'], array($GLOBALS['cfais_embed_meta'][1], ho_rows('skyphusion_ai_embed_unremoved_')) === $ho_record), array(array(60, ''), 0, true));
$ho_ended = ho_answer('copy');
unset($GLOBALS['skyphusion_ai_embed_clock']);
expect('N33 the copy forgets the position and its waiting row', array($ho_ended, array_filter($GLOBALS['cfais_embed_meta']), ho_waiting()), array('copied', array(), array()));

// N31. The first confirmed address comes from saved data.
$ho_start = static function ($prepare) {
    ho_fresh();
    pl_store(1, 2);
    unset($GLOBALS['cfais_options']['skyphusion_ai_embed_site']);
    foreach ($GLOBALS['cfais_embed_meta'][1]['_skyphusion_ai_embed_places'] as $at => $place) {
        unset($GLOBALS['cfais_embed_meta'][1]['_skyphusion_ai_embed_places'][$at]['site']);
    }
    $GLOBALS['cfais_options']['home'] = 'https://copy.example';
    $prepare();
    unset($GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']);
    ho_next_request();
    $GLOBALS['cfais_calls'] = 0;
    return array(skyphusion_ai_embed_hold_reason(), $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'] ?? null, $GLOBALS['cfais_calls']);
};
$ho_old_worker = static function () {
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://w.example', 'site_key' => 'shop.example');
};
$ho_old_place = static function () {
    $GLOBALS['cfais_embed_meta'][1]['_skyphusion_ai_embed_places'][0]['site'] = 'shop.example';
};
$ho_old_site = static function () {
    $GLOBALS['cfais_options']['skyphusion_ai_embed_site'] = 'shop.example';
};
expect('N31 the site key of the Worker record gives a hold', $ho_start($ho_old_worker), array('address', 'shop.example', 0));
expect('N31 the site key of one post record gives a hold', $ho_start($ho_old_place), array('address', 'shop.example', 0));
expect('N31 the saved site of the index gives a hold', $ho_start($ho_old_site), array('address', 'shop.example', 0));
unset($GLOBALS['cfais_options']['skyphusion_ai_worker']);
skyphusion_ai_reset_apply();
ho_next_request();
expect('N31 a reset does not end the hold', array(isset($GLOBALS['cfais_options']['skyphusion_ai_vectorize']), skyphusion_ai_embed_hold_reason()), array(false, 'address'));
$ho_start($ho_old_site);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']);
ho_next_request();
skyphusion_ai_reset_apply();
ho_next_request();
expect('N31 a reset before the first read does not lose the old address', skyphusion_ai_embed_hold_reason(), 'address');
expect('N31 with no record the address of now is confirmed', $ho_start(static function () {
}), array('', 'copy.example', 0));
$ho_broken = $ho_start(static function () {
    $GLOBALS['wpdb']->broken = 'records';
});
expect('N31 a read that fails writes nothing and is a hold', $ho_broken, array('unread', null, 0));

// N32. The answer is a deliberate act of an administrator.
$ho_state = static function () {
    ho_next_request();
    return array(skyphusion_ai_embed_hold_reason(), $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'], count($GLOBALS['cfais_embed_meta'][1] ?? array()));
};
ho_fresh();
pl_store(1, 2);
ho_moved();
$ho_same = $ho_state();
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cfais_bad_nonce'] = true;
$ho_nonce = ho_post('moved');
$GLOBALS['cfais_bad_nonce'] = false;
expect('N32 a post with no nonce changes nothing', array($ho_nonce, $ho_state()), array('bad_nonce', $ho_same));
$GLOBALS['cfais_can'] = array();
ho_post('moved');
expect('N32 a subscriber changes nothing', $ho_state(), $ho_same);
$GLOBALS['cfais_can'] = array('manage_options' => true);
foreach (array('moved', 'copy') as $ho_word) {
    ho_post($ho_word, 'older.example');
    ho_post($ho_word, null, 'other.example');
    expect('N32 stale addresses change nothing: ' . $ho_word, $ho_state(), $ho_same);
}
ho_post('');
ho_post('yes');
expect('N32 a word that is no answer changes nothing', $ho_state(), $ho_same);
$ho_cli = array();
foreach (array(array(array('run'), array('yes' => true)), array(array(), array('yes' => true)), array(array('site'), array('yes' => true)), array(array('site', 'moved'), array()), array(array('site'), array('confirmed' => 'shop.example', 'now' => 'copy.example')), array(array('site', 'copy'), array('confirmed' => 'old.example', 'now' => 'copy.example'))) as $ho_call) {
    $ho_ran = ho_embed($ho_call[0], $ho_call[1]);
    $ho_cli[] = array($ho_ran[0], $ho_ran[2]);
}
expect('N32 a command with no answer sends nothing and fails', array(array_unique($ho_cli, SORT_REGULAR), $ho_state()), array(array(array(0, true)), $ho_same));
$ho_reads = array();
foreach (array('status', 'estimate') as $ho_call) {
    $ho_reads[] = ho_embed(array($ho_call))[2];
}
$ho_reads[] = ho_embed(array('reconcile'), array('dry-run' => true))[2];
expect('N32 the commands that only read still run', $ho_reads, array(false, false, false));
foreach (array('deploy', 'remove', 'forget') as $ho_call) {
    $GLOBALS['cfais_cli_log'] = array();
    unset($GLOBALS['cfais_cli_error']);
    ('skyphusion_ai_worker_cli_' . $ho_call)();
    expect('N32 worker ' . $ho_call . ' prints the state and fails', array(in_array('embed_hold=address', $GLOBALS['cfais_cli_log'], true), isset($GLOBALS['cfais_cli_error'])), array(true, true));
}
$GLOBALS['cfais_options']['home'] = '';
ho_next_request();
expect('N32 no answer while the address cannot be read', array(ho_answer('moved'), ho_answer('copy')), array('skyphusion_ai_embed_hold_no_address', 'skyphusion_ai_embed_hold_no_address'));
$GLOBALS['cfais_options']['home'] = 'https://copy.example';
ho_next_request();
ho_post('moved');
expect('N32 the right post is taken', $ho_state(), array('', 'copy.example', $ho_same[2]));
$ho_surface = array();
foreach (glob(dirname(__DIR__) . '/includes/*.php') as $ho_file) {
    if (1 === preg_match('/(register_rest_route|wp_ajax_|apply_filters|\bdefined\s*\(\s*.SKYPHUSION)[^;]*hold/s', (string) file_get_contents($ho_file))) {
        $ho_surface[] = basename($ho_file);
    }
}
expect('N32 no route, ajax action, filter or constant names the hold', $ho_surface, array());

// N33. The copy answer sends no request, and the hold ends last.
$ho_copy = static function ($posts) {
    ho_fresh();
    pl_store(1, 2);
    // The mark of a text that was never sent is a record of the original too.
    $GLOBALS['cfais_embed_meta'][1][skyphusion_ai_embed_unsent_key()] = '1';
    $row = $GLOBALS['cfais_embed_meta'][1];
    for ($id = 2; $id <= $posts; $id++) {
        $GLOBALS['cfais_embed_meta'][$id] = $row;
    }
    $GLOBALS['cfais_embed_meta'][1]['_other_key'] = 'stays';
    $GLOBALS['cfais_options']['skyphusion_ai_embed_install'] = 'the-original';
    $GLOBALS['cfais_options']['skyphusion_ai_embed_schema'] = '9';
    $GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] = array('account' => str_repeat('a', 32), 'index' => 'skyphusion-ai', 'time' => 1);
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://w.example', 'secret' => 'x', 'site_key' => 'shop.example');
    $GLOBALS['cfais_options']['skyphusion_ai_worker_pending'] = 5;
    skyphusion_ai_embed_pending_write(7, str_repeat('a', 32), 'skyphusion-ai', 2);
    ho_moved();
};
$ho_copy(1000);
$GLOBALS['wpdb']->after_batch = static function ($batch) {
    if (4 === $batch) {
        throw new RuntimeException('the request ended');
    }
};
try {
    ho_answer('copy');
    $ho_ended = false;
} catch (RuntimeException $ho_stopped) {
    $ho_ended = true;
}
$GLOBALS['wpdb']->after_batch = null;
$ho_left = count(array_filter($GLOBALS['cfais_embed_meta']));
ho_next_request();
expect('N33 a stop in the middle leaves the hold', array($ho_ended, 0 < $ho_left && 1000 > $ho_left, skyphusion_ai_embed_hold_reason(), $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']), array(true, true, 'clearing', 'shop.example'));
expect('N33 then only the same answer is taken', ho_answer('moved'), 'skyphusion_ai_embed_hold_clearing');
$ho_locks = preg_grep('/lock/', array_keys($GLOBALS['cfais_options']));
expect('N33 no lock is left', array_values($ho_locks), array());
expect('N33 the second answer ends the hold', array(ho_answer('copy'), skyphusion_ai_embed_hold_reason()), array('copied', ''));
$ho_config = skyphusion_ai_embed_config();
expect('N33 the copied post records are gone, other post data stays', array_filter($GLOBALS['cfais_embed_meta']), array(1 => array('_other_key' => 'stays')));
expect('N33 the copied options are gone', array_values(array_intersect(array_merge(skyphusion_ai_embed_copy_options(), array('skyphusion_ai_embed_copy_clearing'), preg_grep('/^skyphusion_ai_embed_(unremoved|sent|count)_/', array_keys($GLOBALS['cfais_options']))), array_keys($GLOBALS['cfais_options']))), array());
expect('N33 the copy has its own index name, install id and address', array(1 === preg_match('/^skyphusion-ai-[0-9a-f]{8}$/', $ho_config['index']), $ho_config['created'], $ho_config['account'], $GLOBALS['cfais_options']['skyphusion_ai_embed_install'] !== 'the-original', $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']), array(true, 0, '', true, 'copy.example'));
expect('N33 the settings stay', array($ho_config['post_types'], $ho_config['fields']), array(array('post', 'product'), array('title', 'content', 'excerpt')));
expect('N33 no request was sent', $GLOBALS['cfais_calls'], 0);
skyphusion_ai_embed_on_delete(2);
skyphusion_ai_embed_after_delete(2);
skyphusion_ai_embed_on_removal_event();
expect('N33 a deleted post that had a copied record sends nothing', array($GLOBALS['cfais_calls'], ho_waiting()), array(0, array()));
$ho_copy(600);
$GLOBALS['cfais_options']['skyphusion_ai_vectorize']['account_seen'] = str_repeat('a', 32);
$GLOBALS['wpdb']->after_batch = static function ($batch) {
    if (1 === $batch) {
        $GLOBALS['cfais_embed_meta'][700] = array('skyphusion_ai_embed_hash' => 'late');
        skyphusion_ai_embed_pending_write(700, str_repeat('a', 32), 'skyphusion-ai', 2);
    }
};
expect('N33 a record that is written during the clearing goes too', array(ho_answer('copy'), $GLOBALS['cfais_embed_meta'][700], ho_waiting()), array('copied', array(), array()));
$ho_copy(3);
$ho_real = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class () extends Ho_Db {
    public function query($query)
    {
        return strpos($query, 'DELETE FROM wp_postmeta') === 0 ? false : parent::query($query);
    }
};
expect('N33 a delete that fails leaves the hold', array(ho_answer('copy'), skyphusion_ai_embed_hold_reason()), array('skyphusion_ai_embed_hold_unsaved', 'clearing'));
$GLOBALS['wpdb'] = $ho_real;

// S2. A copy does not take the index of its original.
expect('S2 the copy answer is given', ho_answer('copy'), 'copied');
$ho_account = str_repeat('a', 32);
expect('S2 the index of the original is refused on its account only', array(skyphusion_ai_embed_copied_index($ho_account, 'skyphusion-ai'), skyphusion_ai_embed_copied_index(str_repeat('b', 32), 'skyphusion-ai'), skyphusion_ai_embed_copied_index($ho_account, skyphusion_ai_embed_config()['index'])), array(true, false, false));
$GLOBALS['cfais_calls'] = 0;
expect('S2 no read can say that the index of the original is ours', array(skyphusion_ai_embed_index_proof($ho_account, 'skyphusion-ai', '', 't', true), $GLOBALS['cfais_calls']), array('foreign', 0));
$ho_own = skyphusion_ai_embed_config()['index'];
skyphusion_ai_embed_apply(array('index' => 'skyphusion-ai', 'post_types' => array('post')));
$ho_told = (string) get_transient(skyphusion_ai_embed_notice_key());
expect('S2 the settings do not save its name', array(skyphusion_ai_embed_config()['index'], strpos($ho_told, 'the one of the original site') !== false), array($ho_own, true));
expect('S2 the copy works with its own index after one answer', array(skyphusion_ai_embed_ensure(skyphusion_ai_embed_config())['state'] !== 'hold', skyphusion_ai_embed_site_hold()), array(true, false));

// S1. A wrong "address changed" can be corrected.
ho_fresh();
pl_store(1, 2);
expect('S1 with no hold there is no copy answer', ho_answer('copy'), 'skyphusion_ai_embed_hold_none');
ho_moved();
expect('S1 the copy answer is taken after "address changed"', array(ho_answer('moved'), ho_answer('copy'), $GLOBALS['cfais_embed_meta'][1], ho_answer('copy')), array('moved', 'copied', array(), 'skyphusion_ai_embed_hold_none'));

// N34 and S4. The hold is loud, and no text asks for a rebuild.
ho_fresh();
foreach (array(1, 2) as $ho_id) {
    pl_store($ho_id, 2);
}
$GLOBALS['cfais_options']['skyphusion_ai_embed_schema'] = '1';
$GLOBALS['cfais_can'] = array('manage_options' => true);
$ho_stale = ho_print('skyphusion_ai_embed_render_schema_notice', null);
ho_moved();
pl_hide(1);
$ho_notice = ho_print('skyphusion_ai_embed_hold_notice');
expect('N34 the notice shows the two addresses and the count', array(strpos($ho_notice, 'Confirmed address: shop.example. Address now: copy.example.') !== false, strpos($ho_notice, 'wait to be removed: 1.') !== false, strpos($ho_notice, 'stays in the answers of the old index until you answer') !== false, strpos($ho_notice, 'is-dismissible')), array(true, true, true, false));
expect('S4 the notice names the fast action and the uninstall', array(strpos($ho_notice, 'turn off the assistant and AI search') !== false, strpos($ho_notice, 'the Worker is not removed') !== false), array(true, true));
expect('N34 the schema notice has a button with no hold only', array(strpos($ho_stale, '<button') !== false || strpos($ho_stale, '<input type="submit"') !== false, ho_print('skyphusion_ai_embed_render_schema_notice', null)), array(true, ''));
$ho_form = ho_print('skyphusion_ai_embed_hold_form', true, true);
expect('N32 the form has its own nonce and its own action', array(strpos($ho_form, 'nonce-skyphusion_ai_embed_hold"') !== false, strpos($ho_form, 'name="action" value="skyphusion_ai_embed_hold"') !== false), array(true, true));
$ho_fixed = 'Choose this only if the old address is no longer a separate live site.';
$ho_status = implode("\n", ho_embed(array('status'))[1]);
expect('N34 the fixed sentence is in the form and in the command', array(strpos($ho_form, $ho_fixed) !== false, strpos($ho_status, $ho_fixed) !== false, strpos($ho_status, 'embed_hold=address') !== false), array(true, true, true));
expect('N34 each answer has a label, a text, and no answer is selected', array(substr_count($ho_form, '<label for='), substr_count($ho_form, 'aria-describedby='), strpos($ho_form, ' checked')), array(2, 2, false));
$ho_health = skyphusion_ai_embed_hold_tests(array());
expect('N34 Site Health says critical', array(isset($ho_health['direct']['skyphusion_ai_site_hold']), skyphusion_ai_embed_hold_health()['status']), array(true, 'critical'));
$GLOBALS['cfais_can'] = array();
expect('N34 a user with no rights sees no address', ho_print('skyphusion_ai_embed_hold_notice'), '');
$GLOBALS['cfais_can'] = array('manage_options' => true);
$GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'] = "a.example/<b>\nembed_hold=none";
ho_next_request();
$ho_notice = ho_print('skyphusion_ai_embed_hold_notice');
$ho_status = ho_embed(array('status'))[1];
expect('SM-11 an address that is no site key is not printed', array(strpos($ho_notice, 'Confirmed address: not readable.') !== false, strpos($ho_notice, 'a.example'), in_array('embed_site_confirmed=not readable', $ho_status, true), strpos(implode('|', $ho_status), "\n")), array(true, false, true, false));

// S3. WP_HOME that follows the request host.
ho_fresh();
$_SERVER['HTTP_HOST'] = 'shop.example';
expect('S3 a fixed address gives no Site Health test', array(skyphusion_ai_embed_hold_home_follows(), skyphusion_ai_embed_hold_tests(array())), array(false, array()));
$GLOBALS['wpdb'] = new class () extends Ho_Db {
    public function get_results($query)
    {
        $rows = parent::get_results($query);
        foreach ($rows as $row) {
            if ('home' === ($row->option_name ?? '')) {
                $row->option_value = 'https://original.example';
            }
        }
        return $rows;
    }
};
expect('S3 an address that follows the request is told', array(skyphusion_ai_embed_hold_home_follows(), skyphusion_ai_embed_hold_health()['status'], strpos(skyphusion_ai_embed_hold_health()['description'], 'cannot tell a copy from its original') !== false), array(true, 'recommended', true));
unset($_SERVER['HTTP_HOST']);

// Issue 530. After the answer moved, the hidden-post check runs soon.
foreach (array('moved', 'copy') as $ho_word) {
    ho_fresh();
    pl_private_on();
    pl_store(1, 1);
    ho_moved();
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    $GLOBALS['cfais_posts_by_id'][1]['post_status'] = 'private';
    skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1]);
    $ho_kept = ho_waiting();
    $GLOBALS['step_cron'] = array();
    $ho_state = ho_answer($ho_word);
    $ho_when = $GLOBALS['step_cron'][skyphusion_ai_embed_hidden_hook()] ?? 0;
    expect('530 the answer ' . $ho_word . ' and the hidden-post check', array($ho_kept, $ho_state, $ho_when > time() && $ho_when <= time() + 300), 'moved' === $ho_word ? array(array(), 'moved', true) : array(array(), 'copied', false));
}

// #453. A site with no index, no Worker and no record of them confirms a new address itself.
$ho_records = array(
    'skyphusion_ai_embed_install', 'skyphusion_ai_embed_pin', 'skyphusion_ai_embed_site', 'skyphusion_ai_worker', 'skyphusion_ai_worker_pending',
    'skyphusion_ai_embed_moved_from', 'skyphusion_ai_embed_copied_indexes', 'skyphusion_ai_embed_check', 'skyphusion_ai_embed_cursor',
    'skyphusion_ai_embed_schema', 'skyphusion_ai_embed_schema_pending', 'skyphusion_ai_embed_removal_from', 'skyphusion_ai_embed_removed_at',
);
$ho_meta_keys = array('_skyphusion_ai_embed_places', 'skyphusion_ai_embed_hash', 'skyphusion_ai_embed_parts', 'skyphusion_ai_embed_failed', 'skyphusion_ai_embed_unsent');
$ho_row_names = array('skyphusion_ai_embed_unremoved_7', 'skyphusion_ai_embed_sent_abc_7', 'skyphusion_ai_embed_count_7');

/** A site on a new address, with settings and no record of anything at Cloudflare. */
function ho_bare()
{
    ho_fresh();
    global $ho_records, $ho_row_names;
    foreach (array_keys($GLOBALS['cfais_options']) as $name) {
        if (in_array($name, $ho_records, true) || preg_grep('/^skyphusion_ai_embed_(unremoved|sent|count)_/', array($name))) {
            unset($GLOBALS['cfais_options'][$name]);
        }
    }
    $GLOBALS['cfais_options'][skyphusion_ai_embed_option_name()] = array('index' => 'skyphusion-ai', 'created' => 0, 'account' => '', 'account_seen' => '');
    $GLOBALS['cfais_options']['skyphusion_ai_embed_update_check'] = SKYPHUSION_AI_VERSION . ' done';
    $GLOBALS['cfais_embed_meta'] = array();
    $GLOBALS['cfais_options'][skyphusion_ai_embed_confirmed_name()] = 'shop.example';
    $GLOBALS['cfais_options']['home'] = 'https://copy.example';
    $GLOBALS['cfais_can']['manage_options'] = true;
    ho_next_request();
    $GLOBALS['pl_log'] = array();
    $GLOBALS['cfais_calls'] = 0;
}

/** The reason and the confirmed address, as the database has them. */
function ho_answered()
{
    ho_next_request();
    return array(skyphusion_ai_embed_hold_reason(), $GLOBALS['cfais_options'][skyphusion_ai_embed_confirmed_name()] ?? null);
}

function ho_notice_of_screen()
{
    ob_start();
    skyphusion_ai_embed_hold_notice();
    return ob_get_clean();
}

ho_bare();
expect('#453 before a screen is opened the site is on hold', ho_answered(), array('address', 'shop.example'));
$ho_shown = ho_notice_of_screen();
expect('#453 an admin screen of a site with nothing confirms the new address and shows no notice', array($ho_shown, ho_answered(), isset($GLOBALS['cfais_options'][skyphusion_ai_embed_moved_name()]), $GLOBALS['cfais_calls']), array('', array('', 'copy.example'), false, 0));

// Each record alone keeps the hold.
$ho_cases = array();
foreach ($ho_records as $ho_name) {
    $ho_cases[$ho_name] = static function () use ($ho_name) {
        $GLOBALS['cfais_options'][$ho_name] = 'x';
    };
}
foreach (array('created' => 1, 'account' => str_repeat('a', 32), 'account_seen' => str_repeat('a', 32)) as $ho_key => $ho_value) {
    $ho_cases['config ' . $ho_key] = static function () use ($ho_key, $ho_value) {
        $GLOBALS['cfais_options'][skyphusion_ai_embed_option_name()][$ho_key] = $ho_value;
    };
}
foreach ($ho_meta_keys as $ho_key) {
    $ho_cases['meta ' . $ho_key] = static function () use ($ho_key) {
        $GLOBALS['cfais_embed_meta'][7][$ho_key] = '1';
    };
}
foreach ($ho_row_names as $ho_name) {
    $ho_cases['row ' . $ho_name] = static function () use ($ho_name) {
        $GLOBALS['cfais_options'][$ho_name] = '1';
    };
}
$ho_cases['a config that is not an array'] = static function () {
    $GLOBALS['cfais_options'][skyphusion_ai_embed_option_name()] = 'broken';
};
$ho_cases['a record that does not unserialize'] = static function () {
    $GLOBALS['cfais_options']['skyphusion_ai_embed_pin'] = false;
};
$ho_wrong = array();
foreach ($ho_cases as $ho_label => $ho_set) {
    ho_bare();
    $ho_set();
    $ho_shown = ho_notice_of_screen();
    if (array('address', 'shop.example') !== ho_answered() || false === strpos($ho_shown, 'notice')) {
        $ho_wrong[] = $ho_label;
    }
}
expect('#453 each record alone keeps the hold', array(count($ho_cases), $ho_wrong), array(26, array()));

// A failed read holds, and nothing is written.
$ho_wrong = array();
foreach (array('options', 'meta', 'names') as $ho_broken) {
    ho_bare();
    skyphusion_ai_embed_hold_reason();
    $GLOBALS['wpdb']->broken = $ho_broken;
    skyphusion_ai_embed_hold_self_confirm();
    $GLOBALS['wpdb']->broken = '';
    if (array('address', 'shop.example') !== ho_answered()) {
        $ho_wrong[] = $ho_broken;
    }
}
expect('#453 a failed read of each query keeps the hold and writes nothing', $ho_wrong, array());

ho_bare();
$GLOBALS['wpdb'] = new class () extends Ho_Db {
    public function get_results($query)
    {
        $rows = parent::get_results($query);
        foreach ($rows as $row) {
            if (skyphusion_ai_embed_confirmed_name() === ($row->option_name ?? '')) {
                $row->option_value = 'shop.example';
            }
        }
        return $rows;
    }
};
ho_notice_of_screen();
ho_next_request();
expect('#453 a value that is not read back leaves the hold', skyphusion_ai_embed_hold_reason(), 'address');

// Only for a person who can manage the plugin.
ho_bare();
unset($GLOBALS['cfais_can']['manage_options']);
ho_notice_of_screen();
skyphusion_ai_embed_hold_tests(array());
skyphusion_ai_embed_hold_health();
expect('#453 a request with no such person writes nothing', ho_answered(), array('address', 'shop.example'));

ho_bare();
expect('#453 Site Health of a site with nothing has no test to show', array(skyphusion_ai_embed_hold_tests(array()), ho_answered()), array(array(), array('', 'copy.example')));
ho_bare();
expect('#453 the Site Health result confirms too', array(skyphusion_ai_embed_hold_health()['status'], ho_answered()), array('recommended', array('', 'copy.example')));
ho_bare();
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_hold_cli_state();
expect('#453 embed status on WP-CLI confirms', array(in_array('embed_hold=none', $GLOBALS['cfais_cli_log'], true), ho_answered()), array(true, array('', 'copy.example')));
ho_bare();
expect('#453 a command on WP-CLI is not stopped', array(skyphusion_ai_embed_hold_cli_stops(), ho_answered()), array(false, array('', 'copy.example')));

// Issues 536 and 544. The rule does not confirm an address that can come from the request.

/** A bare site whose saved Site Address in the database is this. */
function ho_saved_home($saved, $home = 'https://copy.example', $asks = 'copy.example')
{
    ho_bare();
    $GLOBALS['cfais_options']['home'] = $home;
    $_SERVER['HTTP_HOST'] = $asks;
    $GLOBALS['wpdb'] = new class () extends Ho_Db {
        public $saved;
        private $names = array();
        public function prepare($query, ...$args)
        {
            $this->names = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
            return parent::prepare($query, ...$args);
        }
        public function get_results($query)
        {
            $rows = parent::get_results($query);
            if (! in_array('home', $this->names, true)) {
                return $rows;
            }
            if ('fails' === $this->saved) {
                $this->last_error = 'the read failed';
                return array();
            }
            foreach ($rows as $at => $row) {
                if ('home' !== ($row->option_name ?? '')) {
                    continue;
                }
                if (null === $this->saved) {
                    unset($rows[$at]);
                } else {
                    $row->option_value = $this->saved;
                }
            }
            return array_values($rows);
        }
    };
    $GLOBALS['wpdb']->saved = $saved;
}

/** What an admin screen leaves, and whether Site Health has the WP_HOME line. */
function ho_screen_then_health()
{
    ho_notice_of_screen();
    $health = skyphusion_ai_embed_hold_health();
    return array_merge(ho_answered(), array(false !== strpos($health['description'], 'cannot tell a copy from its original')));
}

$ho_stays = array('address', 'shop.example');
ho_saved_home('https://original.example');
expect('#536 an address that follows the request is not confirmed by the rule', ho_screen_then_health(), array_merge($ho_stays, array(true)));
ho_saved_home('fails');
expect('#536 a saved address that cannot be read is not confirmed over, and gives no WP_HOME line', ho_screen_then_health(), array_merge($ho_stays, array(false)));
ho_saved_home(null);
expect('#536 a saved address with no row stops the rule', ho_screen_then_health(), array_merge($ho_stays, array(false)));
ho_saved_home(serialize(array('x')));
expect('#536 a saved address that is not text stops the rule', ho_screen_then_health(), array_merge($ho_stays, array(false)));
ho_saved_home('original.example');
expect('#536 a saved address with no scheme is read', ho_screen_then_health(), array_merge($ho_stays, array(true)));
ho_saved_home('https://copy.example', 'https://copy.example:8081', 'copy.example:8081');
expect('#544 a port that follows the request is not confirmed by the rule', ho_screen_then_health(), array_merge($ho_stays, array(true)));
ho_saved_home('https://copy.example', 'https://copy.example/fr');
expect('#544 a path that is not the saved one stops the rule, with no WP_HOME line', ho_screen_then_health(), array_merge($ho_stays, array(false)));
ho_saved_home('https://original.example', 'https://copy.example', 'inside:8080');
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'copy.example, proxy.example';
expect('#544 an address that follows X-Forwarded-Host is not confirmed by the rule', ho_screen_then_health(), array_merge($ho_stays, array(true)));
unset($_SERVER['HTTP_X_FORWARDED_HOST']);
ho_saved_home('copy.example', 'https://copy.example/');
expect('#536 a request on the saved address still confirms', ho_screen_then_health(), array('', 'copy.example', false));
ho_saved_home('https://original.example');
unset($_SERVER['HTTP_HOST']);
ho_notice_of_screen();
expect('#536 with no request host the site confirms', ho_answered(), array('', 'copy.example'));
ho_saved_home('https://original.example');
ho_notice_of_screen();
$ho_asked = ho_answered();
$ho_gave = ho_answer('moved');
ho_notice_of_screen();
expect('#536 a fixed WP_HOME that differs is asked once and stays confirmed', array($ho_asked, $ho_gave, ho_answered()), array($ho_stays, 'moved', array('', 'copy.example')));
unset($_SERVER['HTTP_HOST']);

// With the bridge of a host the rule reads nothing. The constant needs its own process.
$ho_code = 'define("ABSPATH", "/"); define("SKYPHUSION_AI_CF_BRIDGE", true);'
    . ' function skyphusion_worker_call() {} function add_action() {} function add_filter() {}'
    . ' $wpdb = new class () { public $options = "o"; public function prepare() { echo "read "; return ""; } public function get_results() { return array(); } };'
    . ' require $argv[1] . "/includes/embed.php";'
    . ' skyphusion_ai_embed_hold_self_confirm(); echo "end";';
expect('#453 with the bridge of a host nothing is read', shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($ho_code) . ' ' . escapeshellarg(dirname(__DIR__)) . ' 2>&1'), 'end');
// Issue 452. Each gate of the hold, and each guard of an answer.
$ho_held = static function () {
    ho_fresh();
    pl_store(1, 2);
    pl_store(2, 1);
    $GLOBALS['cfais_posts_by_id'][2]['post_status'] = 'private';
    $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://w.example', 'secret' => 'x', 'site_key' => 'shop.example');
    skyphusion_ai_embed_pending_write(7, str_repeat('a', 32), skyphusion_ai_embed_config()['index'], 2);
    ho_moved();
    $GLOBALS['step_cron'] = array();
    $GLOBALS['cfais_store'] = array();
};
$ho_state = static function () {
    $options = $GLOBALS['cfais_options'];
    return array(
        'options' => $options,
        'meta'    => $GLOBALS['cfais_embed_meta'],
        'cron'    => $GLOBALS['step_cron'],
        'store'   => $GLOBALS['cfais_store'],
    );
};
// The return value, the number of requests, and what is not as it was.
$ho_gate = static function ($call, $prepare = null) use ($ho_held, $ho_state) {
    $ho_held();
    if (null !== $prepare) {
        $prepare();
    }
    ho_next_request();
    $before = $ho_state();
    $result = $call();
    $after = $ho_state();
    $changed = array();
    foreach ($before as $part => $values) {
        foreach (array_keys($values + $after[$part]) as $name) {
            if (!array_key_exists($name, $values) || !array_key_exists($name, $after[$part]) || $values[$name] !== $after[$part][$name]) {
                $changed[] = $part . ':' . $name;
            }
        }
    }
    return array($result, $GLOBALS['cfais_calls'], $changed);
};
$ho_nothing = static function ($label, $call, $returns, $prepare = null) use ($ho_gate) {
    expect('452 under a hold: ' . $label, $ho_gate($call, $prepare), array($returns, 0, array()));
};
$ho_account = str_repeat('a', 32);

$ho_nothing('worker_forget keeps the record', static function () {
    return ho_code(skyphusion_ai_worker_forget());
}, 'skyphusion_ai_embed_site_hold');
$ho_nothing('the Worker is not removed', static function () {
    return ho_code(skyphusion_ai_worker_remove());
}, 'skyphusion_ai_embed_site_hold');
$ho_nothing('the Worker is not deployed', static function () {
    return ho_code(skyphusion_ai_worker_deploy());
}, 'skyphusion_ai_embed_site_hold');
$ho_nothing('no Worker call that is not a read', static function () {
    $number = 0;
    return ho_code(skyphusion_ai_worker_api('DELETE', 'https://api.example', 't', '', 'application/json', 30, $number));
}, 'skyphusion_ai_embed_site_hold');
$ho_nothing('delete_index', static function () {
    return skyphusion_ai_embed_delete_index(true);
}, array('state' => 'blocked', 'reason' => 'hold'));
$ho_nothing('delete_ids', static function () use ($ho_account) {
    return skyphusion_ai_embed_delete_ids(array('1'), $ho_account, skyphusion_ai_embed_config()['index'], 't', 1);
}, 'held');
$ho_nothing('rebuild_start keeps the hashes', static function () {
    return skyphusion_ai_embed_rebuild_start();
}, false);
$ho_nothing('remove_hidden', static function () {
    return skyphusion_ai_embed_remove_hidden(skyphusion_ai_embed_config()) === skyphusion_ai_embed_hold_text();
}, true);
$ho_nothing('remove_some_hidden', static function () {
    return skyphusion_ai_embed_remove_some_hidden(skyphusion_ai_embed_config(), skyphusion_ai_embed_credentials());
}, null);
$ho_nothing('ensure', static function () {
    return skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
}, array('state' => 'hold'));
$ho_nothing('the account note is not taken', static function () {
    return skyphusion_ai_embed_take_account_note();
}, null, static function () {
    $GLOBALS['cfais_options']['skyphusion_ai_embed_note_due'] = '1';
    $GLOBALS['cfais_options']['skyphusion_ai_vectorize']['account'] = '';
    $GLOBALS['cfais_options']['skyphusion_ai_vectorize']['account_seen'] = '';
});
$ho_nothing('no note is kept that no removal is due', static function () {
    return skyphusion_ai_embed_removal_ensure();
}, null, static function () {
    unset($GLOBALS['cfais_options'][skyphusion_ai_embed_pending_name(7, str_repeat('a', 32), skyphusion_ai_embed_config()['index'])]);
});
$ho_nothing('no removal is tried again', static function () {
    return skyphusion_ai_embed_retry_removals();
}, 0);
$ho_nothing('schedule', static function () {
    return skyphusion_ai_embed_schedule('step');
}, null);
$ho_nothing('the step does not run', static function () {
    return skyphusion_ai_embed_step()['state'];
}, 'hold');
$ho_nothing('step_now starts no cursor', static function () {
    return skyphusion_ai_embed_step_now()['state'];
}, 'hold');
$ho_nothing('the step event', static function () {
    return skyphusion_ai_embed_on_step_event();
}, null);
$ho_nothing('the removal event keeps its plan', static function () {
    return skyphusion_ai_embed_on_removal_event();
}, null, static function () {
    unset($GLOBALS['cfais_options'][skyphusion_ai_embed_pending_name(7, str_repeat('a', 32), skyphusion_ai_embed_config()['index'])]);
    foreach (preg_grep('/^skyphusion_ai_embed_unremoved_/', array_keys($GLOBALS['cfais_options'])) as $name) {
        unset($GLOBALS['cfais_options'][$name]);
    }
    $GLOBALS['step_cron'][skyphusion_ai_embed_removal_hook()] = 1;
});
$ho_nothing('the hidden event', static function () {
    return skyphusion_ai_embed_hidden_event();
}, null);
$ho_nothing('the hidden event is not planned', static function () {
    return skyphusion_ai_embed_hidden_ensure();
}, null);
$ho_check_due = static function () {
    $config = skyphusion_ai_embed_config();
    update_option(skyphusion_ai_embed_check_name(), array('account' => skyphusion_ai_embed_account(), 'index' => $config['index'], 'due' => 1), false);
};
$ho_nothing('the check is not planned', static function () {
    return skyphusion_ai_embed_check_ensure();
}, null, $ho_check_due);
$ho_nothing('the check does not run', static function () {
    return skyphusion_ai_embed_check_run();
}, '', $ho_check_due);
$ho_nothing('the check of an update is not taken', static function () {
    return skyphusion_ai_embed_take_update_check();
}, null, static function () {
    update_option(skyphusion_ai_embed_update_check_name(), SKYPHUSION_AI_VERSION, true);
});
$ho_nothing('reconcile_all', static function () {
    return skyphusion_ai_embed_reconcile_all();
}, array('state' => 'hold', 'removed' => 0));
$ho_nothing('reconcile', static function () {
    return skyphusion_ai_embed_reconcile(array($GLOBALS['cfais_posts_by_id'][2]));
}, array('state' => 'hold', 'removed' => 0));
$ho_nothing('retry_all', static function () {
    return skyphusion_ai_embed_retry_all();
}, array('state' => 'hold', 'retried' => 0));
$ho_nothing('retry', static function () {
    return skyphusion_ai_embed_retry(array($GLOBALS['cfais_posts_by_id'][1]));
}, array('state' => 'hold', 'retried' => 0), static function () {
    skyphusion_ai_embed_fail_set(1, true);
});
$ho_nothing('move_all', static function () {
    return skyphusion_ai_embed_move_all('another-index');
}, array('state' => 'hold', 'moved' => 0));
$ho_nothing('move', static function () {
    return skyphusion_ai_embed_move('another-index', array($GLOBALS['cfais_posts_by_id'][1]));
}, array('state' => 'hold', 'moved' => 0));

$ho_nothing('no notice asks for a rebuild', static function () {
    return ho_print('skyphusion_ai_embed_render_schema_notice', null);
}, '');

// The settings save no new index name. The stored index is not ours here, so
// that only the hold stands against the name.
$ho_held();
$GLOBALS['cfais_options']['skyphusion_ai_vectorize']['created'] = 0;
ho_next_request();
$ho_index = skyphusion_ai_embed_config()['index'];
skyphusion_ai_embed_apply(array('index' => 'another-index', 'post_types' => array('post')));
expect('452 under a hold: the settings save no new index name', array(skyphusion_ai_embed_config()['index'], get_transient(skyphusion_ai_embed_notice_key()) === skyphusion_ai_embed_hold_text()), array($ho_index, true));

// The buttons say why nothing ran.
foreach (array('run', 'rebuild', 'delete') as $ho_word) {
    $ho_held();
    $GLOBALS['cfais_can'] = array('manage_options' => true);
    ho_next_request();
    $_POST['skyphusion_ai_embed_delete_confirm'] = '1';
    try {
        call_user_func('skyphusion_ai_embed_handle_' . $ho_word);
    } catch (RuntimeException $ho_stopped) {
        // The redirect stand-in of an earlier file.
    }
    unset($_POST['skyphusion_ai_embed_delete_confirm']);
    expect('452 under a hold: the ' . $ho_word . ' button says so and sends nothing', array(get_transient(skyphusion_ai_embed_notice_key()) === skyphusion_ai_embed_hold_text(), $GLOBALS['cfais_calls']), array(true, 0));
}
$GLOBALS['cfais_can'] = $ho_can;

// The guards of an answer. A value that is not read is a hold, and saves nothing.
foreach (array('nosite' => 'a read with no row of the site address', 'second' => 'a second read that fails') as $ho_broken => $ho_label) {
    ho_fresh();
    unset($GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site']);
    $GLOBALS['wpdb']->broken = $ho_broken;
    ho_next_request();
    expect('452 ' . $ho_label . ' is a hold, and no row is written', array(skyphusion_ai_embed_hold_reason(), isset($GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'])), array('unread', false));
}

// Each lock of an answer. A lock that another task holds changes nothing.
$ho_locked = static function ($take, $answer) use ($ho_copy, $ho_state) {
    $ho_copy(3);
    $take();
    $before = $ho_state();
    $code = ho_answer($answer);
    return array($code, $ho_state() === $before);
};
foreach (array('moved', 'copy') as $ho_word) {
    expect('452 the step lock stops the answer ' . $ho_word, $ho_locked(static function () {
        skyphusion_ai_embed_lock_take();
    }, $ho_word), array('skyphusion_ai_embed_hold_busy', true));
    expect('452 the removal lock stops the answer ' . $ho_word, $ho_locked(static function () {
        skyphusion_ai_embed_lock_take(skyphusion_ai_embed_removal_lock_name());
    }, $ho_word), array('skyphusion_ai_embed_hold_busy', true));
}
$ho_copy(3);
$GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy'] = 600;
$ho_before = $ho_state();
expect('452 the Worker lock stops the copy answer', array(ho_answer('copy'), $ho_state() === $ho_before), array('skyphusion_ai_embed_hold_busy', true));
unset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']);
$ho_copy(600);
$ho_second = '';
$GLOBALS['wpdb']->after_batch = static function ($batch) use (&$ho_second) {
    if (1 === $batch) {
        $ho_second = ho_answer('copy');
    }
};
expect('452 two answers at the same time give one result', array(ho_answer('copy'), $ho_second), array('copied', 'skyphusion_ai_embed_hold_busy'));

// An option that is there after its delete is not cleared.
$ho_copy(3);
$GLOBALS['cfais_option_delete_fails'] = 'skyphusion_ai_worker';
expect('452 an option that stays after its delete leaves the hold', array(ho_answer('copy'), skyphusion_ai_embed_hold_reason()), array('skyphusion_ai_embed_hold_unsaved', 'clearing'));
unset($GLOBALS['cfais_option_delete_fails']);

// The second clearing, after the new settings are saved.
$ho_copy(3);
$GLOBALS['wpdb']->on_install_read = static function () use ($ho_account) {
    skyphusion_ai_embed_pending_write(700, $ho_account, 'skyphusion-ai', 2);
};
expect('452 a row that is written after the last batch goes before the hold ends', array(ho_answer('copy'), ho_waiting(), skyphusion_ai_embed_hold_reason()), array('more', array(), 'clearing'));
expect('452 then the same answer ends the hold', ho_answer('copy'), 'copied');

// The time stop of the loop.
$ho_copy(600);
$ho_now = 0;
$GLOBALS['skyphusion_ai_embed_clock'] = static function () use (&$ho_now) {
    return $ho_now;
};
$GLOBALS['wpdb']->after_batch = static function () use (&$ho_now) {
    $ho_now += SKYPHUSION_AI_EMBED_COPY_SECONDS;
};
expect('452 the answer stops when its time is used', array(ho_answer('copy'), $GLOBALS['wpdb']->meta_batches, skyphusion_ai_embed_hold_reason()), array('more', 1, 'clearing'));
unset($GLOBALS['skyphusion_ai_embed_clock']);

// The planned events of the original are cleared.
$ho_copy(3);
$GLOBALS['step_cron'] = array(skyphusion_ai_embed_step_hook() => 1, skyphusion_ai_embed_removal_hook() => 1, skyphusion_ai_embed_hidden_hook() => 1);
expect('452 the copy answer clears the planned events', array(ho_answer('copy'), array_keys($GLOBALS['step_cron'])), array('copied', array()));

// The state for the tests that come after this one.
$GLOBALS['wpdb'] = $ho_db;
$GLOBALS['cfais_options'] = $ho_options;
$GLOBALS['cfais_embed_meta'] = $ho_meta;
$GLOBALS['cfais_posts_by_id'] = $ho_posts;
$GLOBALS['cfais_can'] = $ho_can;
$GLOBALS['skyphusion_ai_embed_proof'] = array();
unset($GLOBALS['skyphusion_ai_embed_posts'], $GLOBALS['ho_blog'], $GLOBALS['ho_sent']);
hold_off();

// Issue 454. The answer is checked again under the last lock that it takes.
$ho_answers_late = static function ($answer) {
    ho_fresh();
    pl_store(1, 2);
    ho_moved();
    $keys = skyphusion_ai_embed_hold_keys();
    $change = static function () {
        $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'] = 'other.example';
    };
    if ('copy' === $answer) {
        // The Worker lock is the last one of the copy answer.
        $GLOBALS['cfais_on_lock'] = $change;
    } else {
        // The removal lock is the last one of the other answer.
        $GLOBALS['wpdb']->on_insert = static function ($name) use ($change) {
            if (skyphusion_ai_embed_removal_lock_name() === $name) {
                $change();
            }
        };
    }
    $result = skyphusion_ai_embed_hold_answer($answer, $keys['saved'], $keys['now']);
    unset($GLOBALS['cfais_on_lock']);
    $GLOBALS['wpdb']->on_insert = null;
    return array(ho_code($result), $GLOBALS['cfais_options']['skyphusion_ai_embed_confirmed_site'], count($GLOBALS['cfais_embed_meta'][1]) > 0, preg_grep('/lock/', array_keys($GLOBALS['cfais_options'])), $GLOBALS['cfais_locks']);
};
foreach (array('moved', 'copy') as $ho_word) {
    expect('454 a state that changes before the last lock makes the answer stale: ' . $ho_word, $ho_answers_late($ho_word), array('skyphusion_ai_embed_hold_stale', 'other.example', true, array(), array()));
}
ho_fresh();
ho_moved();
$GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy'] = 600;
$ho_keys = skyphusion_ai_embed_hold_keys();
$ho_busy = skyphusion_ai_embed_hold_answer('copy', $ho_keys['saved'], $ho_keys['now']);
expect('454 a busy answer gives the true time, and keeps the lock of the other task', array($ho_busy->get_error_code(), strpos($ho_busy->get_error_message(), 'up to 15 minutes') !== false, isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy'])), array('skyphusion_ai_embed_hold_busy', true, true));
unset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']);

// A request that ends hard runs no finally block. This needs its own process.
$ho_hard = static function ($mode) {
    return trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/hold-lock.php') . ' ' . escapeshellarg($mode) . ' 2>&1'));
};
expect('454 a request that ends in the answer releases the Worker lock', $ho_hard('die'), 'released');
expect('454 it releases no lock that it did not take', $ho_hard('busy'), '');
expect('454 it releases its lock once, so a later holder keeps it', $ho_hard('done'), 'released');

// Issue 455. What must leave is decided before the hold.
$ho_leaves = static function ($status, $fail, $worker) {
    ho_fresh();
    unset($GLOBALS['cfais_wp_term_fail']);
    pf_config(array('tax_mode' => 'include', 'terms' => array('news')));
    pl_private_on();
    $GLOBALS['cfais_wp_terms'] = array(1 => array('category' => array('news')));
    pl_store(1, 1);
    ho_moved();
    unset($GLOBALS['skyphusion_ai_embed_private_rule']);
    if ($worker) {
        $GLOBALS['cfais_options']['skyphusion_ai_worker'] = array('url' => 'https://w.example', 'secret' => 'x', 'site_key' => 'shop.example');
    }
    $GLOBALS['cfais_posts_by_id'][1]['post_status'] = $status;
    $GLOBALS['cfais_wp_term_fail'] = $fail ? array('category' => 'error') : array();
    $state = skyphusion_ai_embed_sync_post($GLOBALS['cfais_posts_by_id'][1]);
    $found = array(!empty($state['held']), $GLOBALS['cfais_calls'], array_keys(ho_waiting()), skyphusion_ai_embed_failed(1));
    rp_terms_end();
    return $found;
};
expect('455 a stored post that a live Worker can read waits', $ho_leaves('private', false, true), array(true, 0, array(1), false));
expect('455 and also with a failed term read', $ho_leaves('private', true, true), array(true, 0, array(1), false));
expect('455 a public post with a failed term read does not wait', $ho_leaves('publish', true, true), array(true, 0, array(), false));
expect('455 with no Worker on record the same post stays', $ho_leaves('private', false, false), array(true, 0, array(), false));


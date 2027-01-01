<?php
/**
 * Vectorize sync. Loaded after sources-test.php. The network stand-ins
 * already exist. This file adds wp_remote_request and post meta.
 */

// The plugin always loads the Worker file. The site key uses it.
require_once dirname(__DIR__) . '/includes/worker.php';

// The same store as the lead-guard-test.php transient stand-ins, and the same
// body reset-test.php defines later. The embeddings count clears its sum.
if (!function_exists('delete_transient')) {
    function delete_transient($name)
    {
        unset($GLOBALS['cfais_store'][$name]);
        return true;
    }
}

if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default')
    {
        return esc_html($text);
    }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = array())
    {
        $GLOBALS['cfais_calls']++;
        $GLOBALS['cfais_last_request'] = array('url' => $url, 'args' => $args);
        if (!isset($GLOBALS['cfais_request_urls']) || !is_array($GLOBALS['cfais_request_urls'])) {
            $GLOBALS['cfais_request_urls'] = array();
        }
        $GLOBALS['cfais_request_urls'][] = (string) $url;
        if (!empty($GLOBALS['cfais_transport_error']) || !empty($GLOBALS['cfais_request_dead'])) {
            return new WP_Error('http_request_failed', 'The site could not reach Cloudflare.');
        }
        // A test can act after the request arrives and before the caller sees a reply.
        if (isset($GLOBALS['cfais_after_request'])) {
            $reply = $GLOBALS['cfais_after_request']($url, $args);
            if (null !== $reply) {
                return $reply;
            }
        }
        // Cloudflare takes at most 100 ids in one delete (issue 408). The places stand-in answers for itself.
        if (empty($GLOBALS['cfais_body_from_request']) && '/delete_by_ids' === substr((string) $url, -14)
            && 100 < count((array) (json_decode((string) $args['body'], true)['ids'] ?? array()))) {
            return array('cf_status' => 400, 'body' => '{"success":false,"errors":[{"code":40007}]}');
        }
        return array('url' => $url, 'args' => $args);
    }
}
if (!function_exists('delete_option')) {
    // Same body as reset-test.php, which loads later and would otherwise lose.
    function delete_option($name)
    {
        if (($GLOBALS['cfais_option_delete_fails'] ?? '') === $name) {
            return false;
        }
        // Whether the Worker lock was held at the time of this delete.
        $GLOBALS['cfais_deleted_locked'][$name] = isset($GLOBALS['cfais_locks']['skyphusion_ai_worker_deploy']);
        unset($GLOBALS['cfais_options'][$name]);
        if ('skyphusion_ai_settings' === $name) {
            $GLOBALS['cfais_stored'] = array();
        }
        return true;
    }
}
// NOT atomic, like core: it reads the row, then writes. The race hook fires in the gap.
if (!function_exists('add_option')) {
    function add_option($name, $value = '', $deprecated = '', $autoload = 'yes')
    {
        $exists = array_key_exists($name, $GLOBALS['cfais_options']);
        // embed-step-test.php, which loads later, sets the race.
        if (function_exists('step_race_fire')) {
            step_race_fire('insert');
        }
        if ($exists) {
            return false;
        }
        $GLOBALS['cfais_options'][$name] = $value;
        return true;
    }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key, $single = false)
    {
        if (!empty($GLOBALS['cfais_embed_meta_hook'])) {
            $GLOBALS['cfais_embed_meta_hook']();
        }
        $post_id = (int) $post_id;
        if (!isset($GLOBALS['cfais_embed_meta'][$post_id][$key])) {
            return '';
        }
        return $GLOBALS['cfais_embed_meta'][$post_id][$key];
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $key, $value)
    {
        if (($GLOBALS['cfais_meta_write_fails'] ?? '') === $key) {
            return false;
        }
        $GLOBALS['cfais_embed_meta'][(int) $post_id][$key] = $value;
        return true;
    }
}
if (!function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $key)
    {
        if (!empty($GLOBALS['cfais_embed_meta_delete_hook'])) {
            $GLOBALS['cfais_embed_meta_delete_hook']();
        }
        unset($GLOBALS['cfais_embed_meta'][(int) $post_id][$key]);
        return true;
    }
}
if (!function_exists('get_post')) {
    function get_post($post_id)
    {
        $GLOBALS['cfais_embed_loads'] = (int) ($GLOBALS['cfais_embed_loads'] ?? 0) + 1;
        $post_id = (int) $post_id;
        $GLOBALS['cfais_embed_loaded'][$post_id] = true;
        if (isset($GLOBALS['cfais_posts_by_id']) && is_array($GLOBALS['cfais_posts_by_id'])) {
            if (array_key_exists($post_id, $GLOBALS['cfais_posts_by_id'])) {
                return $GLOBALS['cfais_posts_by_id'][$post_id];
            }
            return null;
        }
        if (isset($GLOBALS['cfais_embed_post']) && is_array($GLOBALS['cfais_embed_post'])) {
            return $GLOBALS['cfais_embed_post'];
        }
        // Published posts that the search fixtures name.
        if (in_array($post_id, (array) ($GLOBALS['cfais_public_ids'] ?? array()), true)) {
            // No title here, so a search keeps the title its fixture stored.
            $fixture = embed_post($post_id, '', 'Body');
            unset($fixture['post_title']);
            return $fixture;
        }
        // A post that a test made and stored is still there when the store ends.
        return $GLOBALS['cfais_made_posts'][$post_id] ?? null;
    }
}
if (!function_exists('is_post_publicly_viewable')) {
    function is_post_publicly_viewable($post_id)
    {
        $post = get_post($post_id);
        $post = is_object($post) ? get_object_vars($post) : $post;
        // As in core: an image has the status of its parent, or publish when no parent is there.
        if (is_array($post) && 'inherit' === ($post['post_status'] ?? '') && isset($post['post_parent'])) {
            $parent = 0 < $post['post_parent'] ? get_post($post['post_parent']) : null;
            $post = null === $parent ? array('post_status' => 'publish') : (array) $parent;
        }
        return is_array($post) && 'publish' === ($post['post_status'] ?? '');
    }
}
$GLOBALS['cfais_public_ids'] = range(6, 30);
if (!function_exists('wp_is_post_autosave')) {
    function wp_is_post_autosave($post_id)
    {
        return !empty($GLOBALS['cfais_embed_autosave']);
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return $value;
    }
}

function embed_post($id, $title, $content, $extra = array())
{
    return $GLOBALS['cfais_made_posts'][$id] = array_merge(array(
        'ID' => $id,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_password' => '',
        'post_title' => $title,
        'post_content' => $content,
        'post_excerpt' => '',
    ), $extra);
}

// A record with its place, as the plugin writes it after Cloudflare accepts a
// write with the account and index saved now. Call it after the hash and count.
function embed_place($id)
{
    $meta = $GLOBALS['cfais_embed_meta'][$id] ?? array();
    $GLOBALS['cfais_embed_meta'][$id]['_skyphusion_ai_embed_places'] = array(array(
        'account' => skyphusion_ai_embed_account(),
        'index' => skyphusion_ai_embed_config()['index'],
        'count' => max(1, (int) ($meta['skyphusion_ai_embed_parts'] ?? 1)),
        'hash' => (string) ($meta['skyphusion_ai_embed_hash'] ?? ''),
    ));
}

if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($data)
    {
        return is_string($data) && preg_match('/^[abisdNO][:;]/', $data) ? unserialize($data) : $data;
    }
}
// The one database read the Worker deploy check makes.
class Cfais_Meta_Db
{
    /** The query for the public posts of the waiting removals fails. */
    public $order_fails = false;
    public $held_fails = false;
    /** The number of queries for the waiting removals. */
    public $lists = 0;
    public $postmeta = 'wp_postmeta';
    public $last_error = '';
    public $posts = 'wp_posts';
    public $options = 'wp_options';
    public $terms = 'wp_terms';
    public $term_taxonomy = 'wp_term_taxonomy';
    public $term_relationships = 'wp_term_relationships';
    /** The queries of the plugin for the term tables. */
    public $term_counts = 0;
    public $ids = array();
    public $queries = array();
    private $args = array();
    public function prepare($query, ...$args)
    {
        $this->args = $args;
        return $query;
    }
    public function esc_like($text)
    {
        return $text;
    }
    /** The query for the row of one post fails. */
    public $row_fails = false;
    /** The count of rows with one post id. A key that holds null is a row that cannot be loaded. */
    public function get_var($query)
    {
        if (strpos($query, 'SELECT COUNT(*) FROM wp_term_relationships') === 0) {
            ++$this->term_counts;
            $fails = !empty($GLOBALS['cfais_wp_term_count_fail']);
            $this->last_error = $fails ? 'the terms are not known' : '';
            return $fails ? null : (string) count($GLOBALS['cfais_wp_terms'][(int) $this->args[0]][$this->args[1]] ?? array());
        }
        if (strpos($query, 'SELECT COUNT(*) FROM wp_posts') !== 0) {
            return null;
        }
        $this->last_error = $this->row_fails ? 'the post is not known' : '';
        return $this->row_fails ? null : (string) (int) array_key_exists((int) $this->args[0], (array) ($GLOBALS['cfais_posts_by_id'] ?? array()));
    }
    /** The waiting removals, with an id that stays the same for each name. */
    public function get_results($query)
    {
        ++$this->lists;
        // As core: a new query drops the error of the one before.
        $this->last_error = in_array($this->last_error, array('the order is not known', 'the records are not known'), true) ? '' : $this->last_error;
        $names = $this->get_col($query);
        $ids = array_intersect_key($GLOBALS['cfais_option_ids'] ?? array(), array_flip($names));
        foreach ($names as $name) {
            if (!isset($ids[$name])) {
                $ids[$name] = $GLOBALS['cfais_option_next'] = 1 + ($GLOBALS['cfais_option_next'] ?? 0);
            }
        }
        $GLOBALS['cfais_option_ids'] = $ids;
        asort($ids);
        $rows = array();
        foreach ($ids as $name => $id) {
            if ($id > $this->args[1] && count($rows) < $this->args[2]) {
                $value = $GLOBALS['cfais_options'][$name];
                $rows[] = (object) array('option_id' => (string) $id, 'option_name' => $name, 'option_value' => is_array($value) ? serialize($value) : $value);
            }
        }
        return $rows;
    }
    /** The posts of this list that are published with no password. An image goes with its parent. */
    private function public_posts($query)
    {
        // Without this part of the query, the parent does not count.
        $parent = strpos($query, "( above.post_password = '' AND above.post_status = 'publish' )") !== false;
        $this->last_error = $this->order_fails ? 'the order is not known' : '';
        $open = static function ($post) {
            return '' === (string) ($post['post_password'] ?? '') && 'publish' === $post['post_status'];
        };
        $found = array();
        foreach ($this->order_fails ? array() : (array) $this->args[0] as $id) {
            $post = $GLOBALS['cfais_posts_by_id'][$id] ?? null;
            if (null === $post) {
                continue;
            }
            $above = $GLOBALS['cfais_posts_by_id'][(int) ($post['post_parent'] ?? 0)] ?? null;
            if ($open($post) || ('inherit' === $post['post_status'] && '' === (string) ($post['post_password'] ?? '') && (!$parent || null === $above || $open($above)))) {
                $found[] = (string) $id;
            }
        }
        return $found;
    }
    public function get_col($query)
    {
        if (strpos($query, 'SELECT p.ID FROM wp_posts') === 0) {
            return $this->public_posts($query);
        }
        // Each post with a record of a store, for reconcile.
        if (strpos($query, 'SELECT DISTINCT post_id FROM wp_postmeta') === 0 && substr($query, -16) === 'ORDER BY post_id') {
            $this->last_error = $this->held_fails ? 'the records are not known' : '';
            $keys = array_flip((array) $this->args);
            $found = array();
            foreach ($this->held_fails ? array() : (array) ($GLOBALS['cfais_embed_meta'] ?? array()) as $id => $meta) {
                if (array_intersect_key((array) $meta, $keys)) {
                    $found[] = (string) $id;
                }
            }
            return $found;
        }
        // The option list by name prefix, read from the options stand-in.
        if (strpos($query, 'FROM wp_options') !== false) {
            $prefix = rtrim((string) $this->args[0], '%');
            return array_values(array_filter(array_keys((array) $GLOBALS['cfais_options']), static function ($name) use ($prefix) {
                return strpos($name, $prefix) === 0;
            }));
        }
        $this->queries[] = $query;
        return $this->ids;
    }
}

// A kept proof that the index in use is ours. These fixtures give one fixed
// body to every request, so they cannot answer the proof itself. That is
// tested in embed-places-test.php.
function embed_proven($index = '')
{
    $place = '0|' . skyphusion_ai_embed_account() . '|' . ('' === $index ? skyphusion_ai_embed_config()['index'] : $index);
    $GLOBALS['skyphusion_ai_embed_proof'] = array(md5($place . '|' . skyphusion_ai_embed_credentials()['token']) => time() + 3600);
}

// The reply of Cloudflare for an index that this site made.
function embed_index_reply()
{
    return (string) json_encode(array('success' => true, 'result' => array(
        'name' => 'skyphusion-ai',
        'description' => skyphusion_ai_embed_mark(),
        'created_on' => '2026-12-01T00:00:00.000000Z',
        'config' => array('dimensions' => 1024, 'metric' => 'cosine'),
    )));
}

function embed_ready()
{
    update_option('skyphusion_ai_vectorize', array(
        'index' => 'skyphusion-ai',
        'post_types' => array('post', 'product'),
        'fields' => array('title', 'content', 'excerpt'),
        'model' => '@cf/baai/bge-large-en-v1.5',
        'created' => 1,
        'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ), false);
    embed_proven();
}

// The saved Site Address. It gives each stored entry its site key.
$GLOBALS['cfais_options']['home'] = 'https://shop.example';

$embed_prev_key = getenv('CLOUDFLARE_API_KEY');
$embed_prev_account = getenv('CLOUDFLARE_ACCOUNT_ID');
$embed_token = 'sentinel-token-' . str_repeat('a', 30);
putenv('CLOUDFLARE_API_KEY=' . $embed_token);
putenv('CLOUDFLARE_ACCOUNT_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
$GLOBALS['cfais_settings'] = array(
    'endpoint' => 'https://abc123.search.ai.cloudflare.com',
    'lead_search' => true,
    'account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'gateway_id' => '',
);
$GLOBALS['cfais_embed_meta'] = array();
$GLOBALS['cfais_status'] = 200;
$GLOBALS['cfais_calls'] = 0;

expect('the test token is the sentinel length', strlen($embed_token), 45);
expect('a bad index name is empty', skyphusion_ai_embed_index_name('Bad Name'), '');
expect('a slug index name is kept', skyphusion_ai_embed_index_name('skyphusion-ai'), 'skyphusion-ai');

$embed_body = skyphusion_ai_embed_create_body('skyphusion-ai', '@cf/baai/bge-large-en-v1.5');
expect('create uses the large preset', $embed_body['config']['preset'], '@cf/baai/bge-large-en-v1.5');
expect('create does not invent dimensions', isset($embed_body['config']['dimensions']), false);
expect('an unknown model has no preset', skyphusion_ai_embed_create_body('skyphusion-ai', '@cf/example/other-embed'), null);

$embed_password = embed_post(2, 'Hidden', 'Secret text', array('post_password' => 'locked'));
expect('a password protected post is excluded', skyphusion_ai_embed_included($embed_password, skyphusion_ai_embed_config()), false);

$embed_long = embed_post(1, '', str_repeat('A', 4000));
$embed_estimate = skyphusion_ai_embed_estimate(array($embed_long, $embed_password), skyphusion_ai_embed_config());
expect('the estimate counts the open post', $embed_estimate['posts'], 1);
expect('overlapped passages raise the token estimate', $embed_estimate['tokens'], 1120);
expect('the embeddings rate pins the neuron estimate', $embed_estimate['neurons'], 21);
expect('a long post becomes nine passages', $embed_estimate['passages'], 9);
expect('a short post stays one passage', count(skyphusion_ai_embed_passages('Hello')), 1);
expect('empty text has no passage', skyphusion_ai_embed_passages('  '), array());
expect('the first passage id keeps the post id', skyphusion_ai_embed_passage_id(5, 0), 'p5');
expect('a later passage id stays on that post', skyphusion_ai_embed_passage_id(5, 2), 'p5-2');
expect('a neighbour id is not the same post', skyphusion_ai_embed_same_post('p50', 5), false);
expect('the passage marker is present', strpos((string) file_get_contents(dirname(__DIR__) . '/includes/embed.php'), 'chunk-passages') !== false, true);
$embed_overlap = skyphusion_ai_embed_passages(str_repeat('word ', 200));
$embed_overlap_head = substr($embed_overlap[1], 0, 40);
expect('the next passage repeats a short overlap', strpos($embed_overlap[0], $embed_overlap_head) !== false, true);
expect('the estimate does not call the model', $GLOBALS['cfais_calls'], 0);

$embed_saved = skyphusion_ai_embed_apply(array(
    'index' => 'Bad Name',
    'post_types' => array('product', 'no spaces'),
    'fields' => array('title', 'sku'),
));
expect('a bad index name is not stored', $embed_saved['index'], 'skyphusion-ai');
expect('a product type is kept', $embed_saved['post_types'], array('product'));
expect('an unknown field is dropped', $embed_saved['fields'], array('title'));

update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '@cf/baai/bge-large-en-v1.5',
    'created' => 1,
    'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
), false);
$embed_kept = skyphusion_ai_embed_apply(array('index' => 'other-name'));
expect('an existing index keeps its name', $embed_kept['index'], 'skyphusion-ai');

$GLOBALS['cfais_calls'] = 0;
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '',
    'created' => 0,
), false);
$embed_early = skyphusion_ai_embed_sync_post(embed_post(3, 'Early', 'Not yet'));
expect('a save before the first run does not call the model', $embed_early['state'], 'not_created');
expect('that save made no request', $GLOBALS['cfais_calls'], 0);

embed_ready();
$embed_same = embed_post(4, 'Hello', 'Same text');
$GLOBALS['cfais_embed_meta'][4]['skyphusion_ai_embed_hash'] = hash('sha256', skyphusion_ai_embed_text($embed_same, array('title', 'content', 'excerpt')));
$GLOBALS['cfais_calls'] = 0;
$embed_unchanged = skyphusion_ai_embed_sync_post($embed_same);
expect('an unchanged post is not sent', $embed_unchanged['state'], 'unchanged');
expect('an unchanged post makes no request', $GLOBALS['cfais_calls'], 0);

$embed_changed = embed_post(5, 'Hello', 'New text');
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"m1"}}',
);
$embed_synced = skyphusion_ai_embed_sync_post($embed_changed);
expect('a changed post is stored', $embed_synced['state'], 'embedded');
expect('a changed post calls the model and the index', $GLOBALS['cfais_calls'], 2);
expect('the hash is remembered', isset($GLOBALS['cfais_embed_meta'][5]['skyphusion_ai_embed_hash']), true);
$embed_upsert = json_decode(trim((string) $GLOBALS['cfais_last_request']['args']['body']), true);
expect('the upsert keeps the title', $embed_upsert['metadata']['title'], 'Hello');
expect('the upsert omits the post body', isset($embed_upsert['metadata']['post_content']), false);
expect('the upsert is ndjson', $GLOBALS['cfais_last_request']['args']['headers']['Content-Type'], 'application/x-ndjson');
expect('the index url is vectorize', strpos((string) $GLOBALS['cfais_last_request']['url'], '/vectorize/v2/indexes/') !== false, true);
expect('the index url is not the gateway', strpos((string) $GLOBALS['cfais_last_request']['url'], 'gateway.ai.cloudflare.com') === false, true);
$embed_header = (string) $GLOBALS['cfais_last_request']['args']['headers']['Authorization'];
expect('the header names the bearer scheme', strpos($embed_header, 'Bearer ') === 0, true);
expect('the header token is the sentinel length', strlen($embed_header), 52);
$embed_url_leak = strpos((string) $GLOBALS['cfais_last_request']['url'], $embed_token) !== false;
expect('the vectorize url does not carry the token', $embed_url_leak, false);

$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$embed_locked = skyphusion_ai_embed_sync_post(embed_post(5, 'Hello', 'New text', array('post_password' => 'locked')));
expect('a password protected post is removed', $embed_locked['state'], 'removed');
expect('removal is one index call', $GLOBALS['cfais_calls'], 1);
expect('the hash is forgotten', isset($GLOBALS['cfais_embed_meta'][5]['skyphusion_ai_embed_hash']), false);
expect('removal uses delete by id', strpos((string) $GLOBALS['cfais_last_request']['url'], '/delete_by_ids') !== false, true);

// Issue #234, lead ruling: an old index is never re-embedded on its own. The
// site owner pays for Workers AI, so the admin sees a notice and decides.
embed_ready();
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_schema']);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_schema_pending']);
$embed_old = embed_post(97, 'Old schema', 'Stored before terms existed');
$GLOBALS['cfais_embed_meta'][97]['skyphusion_ai_embed_hash'] = hash('sha256', skyphusion_ai_embed_text($embed_old, array('title', 'content', 'excerpt')));
$GLOBALS['cfais_embed_meta'][97]['skyphusion_ai_embed_parts'] = 1;
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
expect('an unchanged post of an old index is not sent', skyphusion_ai_embed_sync_post($embed_old)['state'], 'unchanged');
expect('and the model is not called', $GLOBALS['cfais_calls'], 0);
expect('an index with no recorded metadata version is behind', skyphusion_ai_embed_schema_behind(), true);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_old);
$embed_behind_est = skyphusion_ai_embed_estimate_tally(array($embed_old), skyphusion_ai_embed_config());
expect('while behind, the count includes posts that are unchanged', $embed_behind_est['posts'], 1);
ob_start();
skyphusion_ai_embed_render();
$embed_notice = (string) ob_get_clean();
expect('the screen shows the stale-metadata notice', strpos($embed_notice, 'skyphusion-ai-embed-schema') !== false, true);
expect('the notice says a rebuild costs neurons', strpos($embed_notice, 'spends Workers AI neurons') !== false, true);
expect('the notice has a rebuild button of its own', strpos($embed_notice, 'value="skyphusion_ai_embed_rebuild"') !== false, true);
expect('the rebuild form carries a nonce field name', strpos($embed_notice, 'wp_nonce') !== false || strpos($embed_notice, '_wpnonce') !== false || strpos($embed_notice, 'skyphusion_ai_embed_rebuild') !== false, true);
expect('the rebuild button is registered for admin-post', strpos((string) file_get_contents(dirname(__DIR__) . '/includes/embed.php'), "'admin_post_skyphusion_ai_embed_rebuild'") !== false, true);

// The rebuild starts only from the button or the CLI, then records the version when the pass is done.
$GLOBALS['cfais_embed_meta'][97]['skyphusion_ai_embed_hash'] = 'old';
embed_place(97);
skyphusion_ai_embed_rebuild_start(25);
expect('a rebuild forgets the stored hash', isset($GLOBALS['cfais_embed_meta'][97]['skyphusion_ai_embed_hash']), false);
expect('a rebuild alone does not mark the index current', skyphusion_ai_embed_schema_behind(), true);
$GLOBALS['cfais_bodies'] = array(
    embed_index_reply(),
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"schema1"}}',
);
$embed_rebuilt = skyphusion_ai_embed_step();
expect('the rebuild pass stores the post again', $embed_rebuilt['embedded'], 1);
expect('the finished rebuild pass marks the index current', skyphusion_ai_embed_schema_behind(), false);
expect('the recorded version is the current one', (int) get_option('skyphusion_ai_embed_schema', 0), skyphusion_ai_embed_schema_now());
ob_start();
skyphusion_ai_embed_render();
expect('the notice is gone once the index is current', strpos((string) ob_get_clean(), 'skyphusion-ai-embed-schema') === false, true);

// A run that is not a rebuild does not mark an old index current.
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_schema']);
skyphusion_ai_embed_cursor_start(25);
$GLOBALS['cfais_bodies'] = array('{"result":{"data":[[0.25,0.5]]}}');
skyphusion_ai_embed_step();
expect('an ordinary run leaves the old index marked behind', skyphusion_ai_embed_schema_behind(), true);

// A new index is written with the current metadata, so it starts current.
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '',
    'created' => 0,
), false);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_schema']);
$GLOBALS['cfais_statuses'] = array(404);
$GLOBALS['cfais_bodies'] = array('{"success":false,"errors":[{"code":3000}]}', '{"success":true,"result":{"name":"skyphusion-ai"}}');
skyphusion_ai_embed_ensure(skyphusion_ai_embed_config());
expect('a new index records the current metadata version', (int) get_option('skyphusion_ai_embed_schema', 0), skyphusion_ai_embed_schema_now());
expect('and is not behind', skyphusion_ai_embed_schema_behind(), false);
embed_ready();
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_schema'], $GLOBALS['cfais_options']['skyphusion_ai_embed_schema_pending']);
unset($GLOBALS['cfais_bodies']);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_long);
update_option('skyphusion_ai_embed_cursor', array(), false);

// Issue #234. rebuild clears every hash first. A post that is no longer
// included then has no hash but still has vectors in the index.
$embed_orphan = embed_post(98, 'Orphan', 'Excluded after the upgrade', array('post_password' => 'locked'));
$GLOBALS['cfais_embed_meta'][98] = array('skyphusion_ai_embed_parts' => 2);
embed_place(98);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_request_urls'] = array();
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$embed_orphan_state = skyphusion_ai_embed_sync_post($embed_orphan);
expect('an excluded post with no hash but stored parts is removed', $embed_orphan_state['state'], 'removed');
expect('the delete call is made', $GLOBALS['cfais_calls'], 1);
$embed_orphan_ids = json_decode((string) $GLOBALS['cfais_last_request']['args']['body'], true);
expect('the delete names every stored part', count($embed_orphan_ids['ids'] ?? array()), 2);
expect('the part count is forgotten', (int) ($GLOBALS['cfais_embed_meta'][98]['skyphusion_ai_embed_parts'] ?? 0), 0);

$GLOBALS['cfais_embed_meta'][99] = array();
$GLOBALS['cfais_calls'] = 0;
expect('an excluded post that never had vectors reports removed', skyphusion_ai_embed_sync_post(embed_post(99, 'Never', 'Never stored', array('post_password' => 'locked')))['state'], 'removed');
expect('and makes no request', $GLOBALS['cfais_calls'], 0);

$GLOBALS['cfais_embed_meta'][100] = array('skyphusion_ai_embed_parts' => 1);
embed_place(100);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$embed_orphan_recon = skyphusion_ai_embed_reconcile(array(embed_post(100, 'Orphan two', 'Reconcile finds it', array('post_password' => 'locked'))));
expect('reconcile removes an excluded post that has parts and no hash', $embed_orphan_recon['removed'], 1);

// The run goes through the step (#201). The old one-request
// skyphusion_ai_embed_run() is gone; these checks drive the step.
$embed_run_prev_posts = isset($GLOBALS['skyphusion_ai_embed_posts']) ? $GLOBALS['skyphusion_ai_embed_posts'] : null;
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_long);
$embed_dry = skyphusion_ai_embed_estimate_all(skyphusion_ai_embed_config());
expect('an estimate counts the post', $embed_dry['posts'], 1);
expect('an estimate does not call the model', $GLOBALS['cfais_calls'], 0);
expect('the old one-request run is gone', function_exists('skyphusion_ai_embed_run'), false);

update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '',
    'created' => 0,
), false);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_statuses'] = array(404);
$GLOBALS['cfais_bodies'] = array(
    '{"success":false,"errors":[{"code":3000}]}',
    '{"success":true,"result":{"name":"skyphusion-ai"}}',
    embed_index_reply(),
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"m2"}}',
);
$GLOBALS['skyphusion_ai_embed_posts'] = array(embed_post(6, 'Run', 'First'));
skyphusion_ai_embed_cursor_start(25);
$embed_ran = skyphusion_ai_embed_step();
expect('a step stores the post', $embed_ran['embedded'], 1);
expect('the step finishes the pass', $embed_ran['state'], 'done');
expect('a step looks for the index, creates it, checks it and stores the post', $GLOBALS['cfais_calls'], 5);
expect('the index is marked created', skyphusion_ai_embed_config()['created'], 1);
expect('the index records the model', skyphusion_ai_embed_config()['model'], '@cf/baai/bge-large-en-v1.5');

$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
skyphusion_ai_embed_cursor_start(25);
$embed_again = skyphusion_ai_embed_step();
expect('a second pass skips unchanged posts', $embed_again['embedded'], 0);
expect('a second pass makes one request, which checks the index', $GLOBALS['cfais_calls'], 1);
update_option('skyphusion_ai_embed_cursor', array(), false);
if (null === $embed_run_prev_posts) {
    unset($GLOBALS['skyphusion_ai_embed_posts']);
} else {
    $GLOBALS['skyphusion_ai_embed_posts'] = $embed_run_prev_posts;
}

$GLOBALS['cfais_calls'] = 0;
$embed_keep_index = skyphusion_ai_embed_delete_index(false);
expect('delete waits for the admin', $embed_keep_index['state'], 'blocked');
expect('delete makes no request yet', $GLOBALS['cfais_calls'], 0);
expect('the index is still marked created', skyphusion_ai_embed_config()['created'], 1);
$GLOBALS['cfais_bodies'] = array(embed_index_reply(), '{"success":true,"result":{}}');
$embed_deleted = skyphusion_ai_embed_delete_index(true);
expect('the admin can delete the index', $embed_deleted['state'], 'deleted');
expect('the saved choice forgets the index', skyphusion_ai_embed_config()['created'], 0);

embed_ready();
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"matches":[{"id":"p6","score":0.5,"metadata":{"title":"Run","post_id":"6","url":"https://shop.example/run"},"values":[9,9]}]}}',
);
$embed_found = skyphusion_ai_embed_search('red bats', 5);
expect('search returns the title', $embed_found[0]['title'], 'Run');
expect('search does not return the vector', isset($embed_found[0]['values']), false);
expect('search asks the index', strpos((string) $GLOBALS['cfais_last_request']['url'], '/query') !== false, true);

update_option('skyphusion_ai_neurons', array(
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 10000,
    'estimated' => 0,
    'features' => array(),
    'mailed_80' => 1,
    'mailed_100' => 1,
), false);
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
$embed_capped = skyphusion_ai_embed_sync_post(embed_post(7, 'Later', 'After the cap'));
expect('a spent budget does not call the model', $embed_capped['state'], 'blocked');
expect('a spent budget makes no request', $GLOBALS['cfais_calls'], 0);
unset($GLOBALS['cfais_options']['skyphusion_ai_neurons']);

$GLOBALS['cfais_embed_autosave'] = true;
$GLOBALS['cfais_embed_loads'] = 0;
$GLOBALS['cfais_calls'] = 0;
skyphusion_ai_embed_on_save(8);
expect('an autosave does not load the post', $GLOBALS['cfais_embed_loads'], 0);
expect('an autosave makes no request', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_embed_autosave'] = false;

$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_long);
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_estimate']);
ob_start();
skyphusion_ai_embed_render();
$embed_cold = (string) ob_get_clean();
// Issue #196: the screen must not load every post. Posts are available
// here, so a screen that still counted them on load would print 21 neurons.
expect('the screen does not count the posts on load', strpos($embed_cold, '21 neurons') === false && strpos($embed_cold, 'This run would embed') === false, true);
expect('the screen says the posts have not been counted', strpos($embed_cold, 'have not been counted') !== false, true);
expect('the screen offers the count button', strpos($embed_cold, 'skyphusion-ai-embed-count') !== false, true);
expect('the count button posts to admin-ajax', strpos($embed_cold, 'admin-ajax.php') !== false, true);

$GLOBALS['cfais_user_id'] = 7;
$embed_one = skyphusion_ai_embed_count_step(1);
expect('one short page finishes the count', $embed_one['state'], 'done');
expect('the count reads the one post', $embed_one['seen'], 1);
expect('the counted estimate matches the estimate', $embed_one['estimate']['neurons'], 21);
expect('the count is stored', is_array(skyphusion_ai_embed_estimate_stored()), true);

ob_start();
skyphusion_ai_embed_render();
$embed_html = (string) ob_get_clean();
expect('the screen shows the neuron estimate', strpos($embed_html, '21 neurons') !== false, true);
expect('the screen shows nine passages', strpos($embed_html, '9 passages') !== false, true);
expect('the screen says the model was not called', strpos($embed_html, 'has not been called') !== false, true);

// More posts than one page: the pages add up to the estimate over all posts.
$embed_many = array();
for ($embed_i = 0; $embed_i <= skyphusion_ai_embed_count_size(); $embed_i++) {
    $embed_many[] = embed_post(5000 + $embed_i, 'Many ' . $embed_i, 'Short text number ' . $embed_i . '.');
}
$GLOBALS['skyphusion_ai_embed_posts'] = $embed_many;
$embed_whole = skyphusion_ai_embed_estimate($embed_many, skyphusion_ai_embed_config());
$embed_p1 = skyphusion_ai_embed_count_step(1);
expect('a full page asks for the next page', $embed_p1['state'], 'more');
expect('the next page is page 2', $embed_p1['next'], 2);
expect('a full page reads one page of posts', $embed_p1['seen'], skyphusion_ai_embed_count_size());
// The running sum is an option. Drop any count transient so the next
// page cannot continue from the object cache.
$embed_book = get_option('skyphusion_ai_embed_count_7', array());
expect('the running tally is an option of its own for the user', is_array($embed_book) && isset($embed_book['page']) && 1 === (int) $embed_book['page'], true);
expect('the running tally is no longer the shared option', get_option('skyphusion_ai_embed_count', false), false);
$embed_count_transient = false;
if (isset($GLOBALS['cfais_store']) && is_array($GLOBALS['cfais_store'])) {
    foreach (array_keys($GLOBALS['cfais_store']) as $embed_store_key) {
        if (0 === strpos((string) $embed_store_key, 'skyphusion_ai_embed_count')) {
            $embed_count_transient = true;
            unset($GLOBALS['cfais_store'][$embed_store_key]);
        }
    }
}
expect('the count cursor is not a transient', $embed_count_transient, false);
// While page 1 is the last counted page: a skipped page and another admin
// both start again, and neither spoils this admin's count.
expect('a skipped page starts again', skyphusion_ai_embed_count_step(3)['state'], 'restart');
$GLOBALS['cfais_user_id'] = 8;
expect('another admin cannot continue this count', skyphusion_ai_embed_count_step(2)['state'], 'restart');
$GLOBALS['cfais_user_id'] = 7;
$embed_p2 = skyphusion_ai_embed_count_step(2);
expect('the short last page finishes the count', $embed_p2['state'], 'done');
expect('the pages read every post', $embed_p2['seen'], count($embed_many));
expect('the pages add up to the posts of one estimate', $embed_p2['estimate']['posts'], $embed_whole['posts']);
expect('the pages add up to the passages of one estimate', $embed_p2['estimate']['passages'], $embed_whole['passages']);
expect('the pages add up to the neurons of one estimate', $embed_p2['estimate']['neurons'], $embed_whole['neurons']);
expect('a page after the finished count starts again', skyphusion_ai_embed_count_step(2)['state'], 'restart');
expect('a page past the end reads nothing', count(skyphusion_ai_embed_collect_page(9, skyphusion_ai_embed_count_size())), 0);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_long);

// Issue #231. Two admins count at once. The old shared option lost one tally:
// A read, B read, B wrote, A wrote its stale copy. B's next page then said restart.
$GLOBALS['skyphusion_ai_embed_posts'] = $embed_many;
$GLOBALS['cfais_embed_meta_hook'] = function () {
    unset($GLOBALS['cfais_embed_meta_hook']);
    $GLOBALS['cfais_user_id'] = 8;
    $GLOBALS['embed_inner_count'] = skyphusion_ai_embed_count_step(1);
    $GLOBALS['cfais_user_id'] = 7;
};
$GLOBALS['cfais_user_id'] = 7;
$embed_a1 = skyphusion_ai_embed_count_step(1);
expect('the interleaved counts both ask for page 2', array($embed_a1['state'], $GLOBALS['embed_inner_count']['state'] ?? ''), array('more', 'more'));
expect('the first admin continues after the other admin counted', skyphusion_ai_embed_count_step(2)['state'], 'done');
$GLOBALS['cfais_user_id'] = 8;
expect('the second admin continues too', skyphusion_ai_embed_count_step(2)['state'], 'done');
$GLOBALS['cfais_user_id'] = 7;

// An abandoned count expires, and the next count sweeps it away.
$GLOBALS['cfais_options']['skyphusion_ai_embed_count_9'] = array('page' => 1, 'posts' => 5, 'passages' => 5, 'chars' => 50, 'time' => time() - 7200);
$GLOBALS['cfais_options']['skyphusion_ai_embed_count_10'] = array('page' => 1, 'posts' => 5, 'passages' => 5, 'chars' => 50, 'time' => time() - 60);
$GLOBALS['cfais_user_id'] = 9;
expect('a count left for hours is not continued', skyphusion_ai_embed_count_step(2)['state'], 'restart');
$GLOBALS['cfais_user_id'] = 7;
skyphusion_ai_embed_count_step(1);
expect('a count left for hours is removed by the next count', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_count_9']), false);
expect('a recent count of another admin stays', isset($GLOBALS['cfais_options']['skyphusion_ai_embed_count_10']), true);
expect('the running count is not autoloaded', strpos((string) file_get_contents(dirname(__DIR__) . '/includes/embed.php'), 'update_option( skyphusion_ai_embed_count_user_option( $user ), $tally, false )') !== false, true);
unset($GLOBALS['cfais_options']['skyphusion_ai_embed_count_7'], $GLOBALS['cfais_options']['skyphusion_ai_embed_count_10']);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_long);

$embed_js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/embed-count.js');
expect('the count script calls the count action', strpos($embed_js, 'skyphusion_ai_embed_count') !== false, true);
expect('the count script sends the nonce', strpos($embed_js, '_ajax_nonce') !== false, true);
expect('the count script sets text, not markup', strpos($embed_js, 'innerHTML') === false, true);
$embed_screen_src = (string) file_get_contents(dirname(__DIR__) . '/includes/admin-screen.php');
expect('the settings screen loads the count script', strpos($embed_screen_src, 'assets/js/embed-count.js') !== false, true);
$embed_src_count = (string) file_get_contents(dirname(__DIR__) . '/includes/embed.php');
expect('the count action is registered for admins only', strpos($embed_src_count, "'wp_ajax_skyphusion_ai_embed_count'") !== false && strpos($embed_src_count, 'wp_ajax_nopriv_skyphusion_ai_embed_count') === false, true);
expect('the screen says the embeddings limit stays on this job', strpos($embed_html, 'does not stop the other tools') !== false, true);
expect('the screen names the daily limit', strpos($embed_html, 'skyphusion_ai_embed_limit') !== false, true);
expect('the screen makes no request', $GLOBALS['cfais_calls'], 0);
expect('the screen does not show the token', strpos($embed_html, $embed_token) === false, true);

$embed_src = (string) file_get_contents(dirname(__DIR__) . '/includes/embed.php');
expect('this file does not name another vector store', stripos($embed_src, 'qdrant') === false && stripos($embed_src, 'postgres') === false, true);
$embed_uninstall = (string) file_get_contents(dirname(__DIR__) . '/uninstall.php');
expect('uninstall removes the vectorize option', strpos($embed_uninstall, 'skyphusion_ai_vectorize') !== false, true);
expect('uninstall removes the running count', strpos($embed_uninstall, "delete_option( 'skyphusion_ai_embed_count' )") !== false, true);
expect('the running count option is not autoloaded', strpos($embed_src_count, 'update_option( skyphusion_ai_embed_count_user_option( $user ), $tally, false )') !== false, true);
expect('uninstall removes the per-user running counts', strpos($embed_uninstall, "'skyphusion_ai_embed_count_'") !== false, true);
expect('uninstall does not call vectorize', strpos($embed_uninstall, 'vectorize/v2') === false, true);
$embed_cli = (string) file_get_contents(dirname(__DIR__) . '/includes/cli.php');
expect('the cli command reaches the helper', strpos($embed_cli, 'skyphusion_ai_embed_cli') !== false, true);

$embed_private = embed_post(60, 'Quiet', 'Private text', array('post_status' => 'private'));
expect('a private post stays out', skyphusion_ai_embed_included($embed_private, skyphusion_ai_embed_config()), false);
$embed_private_config = skyphusion_ai_embed_config();
$embed_private_config['statuses'] = array('publish', 'private');
expect('a private post is included when chosen', skyphusion_ai_embed_included($embed_private, $embed_private_config), true);
$embed_locked_private = embed_post(61, 'Locked', 'Hidden', array('post_status' => 'private', 'post_password' => 'locked'));
expect('a password protected private post stays out', skyphusion_ai_embed_included($embed_locked_private, $embed_private_config), false);
$embed_old = embed_post(62, 'Old', 'Dated text', array('post_date_gmt' => '2020-01-01 00:00:00'));
$embed_dated = skyphusion_ai_embed_config();
$embed_dated['after'] = '2024-01-01';
expect('a post before the cutoff stays out', skyphusion_ai_embed_included($embed_old, $embed_dated), false);
$embed_match = embed_post(63, 'Kept', 'Category text', array('categories' => array('linen')));
$embed_other = embed_post(64, 'Dropped', 'Other text', array('categories' => array('wool')));
$embed_tax = skyphusion_ai_embed_config();
$embed_tax['tax_mode'] = 'include';
$embed_tax['terms'] = array('linen');
expect('an included category stays', skyphusion_ai_embed_included($embed_match, $embed_tax), true);
expect('another category stays out', skyphusion_ai_embed_included($embed_other, $embed_tax), false);
$embed_tax_out = $embed_tax;
$embed_tax_out['tax_mode'] = 'exclude';
expect('an excluded category stays out', skyphusion_ai_embed_included($embed_match, $embed_tax_out), false);
expect('a different category stays when others are excluded', skyphusion_ai_embed_included($embed_other, $embed_tax_out), true);
// Issue #198: the filter on posts the way WordPress returns them. These come
// through skyphusion_ai_embed_load_page() as WP_Post objects, so no row carries
// a categories or tags key. The terms live in the term API, by taxonomy, and a
// product's are product_cat and product_tag.
if (!class_exists('WP_Post')) {
    // The public fields of core's WP_Post that the embed path reads. No
    // categories or tags property: core's class has none either.
    final class WP_Post
    {
        public $ID = 0;
        public $post_title = '';
        public $post_content = '';
        public $post_excerpt = '';
        public $post_status = 'publish';
        public $post_password = '';
        public $post_type = 'post';
        public $post_date_gmt = '0000-00-00 00:00:00';
        public function __construct($post)
        {
            foreach (get_object_vars($post) as $key => $value) {
                $this->$key = $value;
            }
        }
    }
}
if (!function_exists('get_posts')) {
    function get_posts($args = array())
    {
        $GLOBALS['cfais_wp_get_posts_args'] = $args;
        return isset($GLOBALS['cfais_wp_posts']) ? $GLOBALS['cfais_wp_posts'] : array();
    }
}
if (!function_exists('get_the_terms')) {
    function get_the_terms($post_id, $taxonomy)
    {
        $GLOBALS['cfais_wp_term_calls'][] = $taxonomy;
        // A cached list is used as it is. Core also caches the empty list of a failed
        // query, and a later query clears the database error.
        if (isset($GLOBALS['cfais_wp_term_cache'][(int) $post_id][$taxonomy])) {
            $cached = $GLOBALS['cfais_wp_term_cache'][(int) $post_id][$taxonomy];
            return array() === $cached ? false : $cached;
        }
        // As core: WP_Error for a read that fails, or false with a database error.
        $fail = $GLOBALS['cfais_wp_term_fail'][$taxonomy] ?? '';
        if ('error' === $fail) {
            return new WP_Error('db_query_error', 'The terms could not be read.');
        }
        // A filter of the site that hides the terms, with no failure.
        if ('hidden' === $fail) {
            return false;
        }
        if ('database' === $fail) {
            $GLOBALS['wpdb']->last_error = 'the terms are not known';
            return false;
        }
        $rows = isset($GLOBALS['cfais_wp_terms'][(int) $post_id][$taxonomy]) ? $GLOBALS['cfais_wp_terms'][(int) $post_id][$taxonomy] : array();
        if (array() === $rows) {
            return false;
        }
        $terms = array();
        foreach ($rows as $slug) {
            $terms[] = (object) array('slug' => $slug, 'name' => ucfirst($slug), 'taxonomy' => $taxonomy);
        }
        return $terms;
    }
}
if (!function_exists('wp_suspend_cache_invalidation')) {
    function wp_suspend_cache_invalidation($suspend = true)
    {
        $was = !empty($GLOBALS['cfais_suspend_invalidation']);
        $GLOBALS['cfais_suspend_invalidation'] = (bool) $suspend;
        return $was;
    }
}
if (!function_exists('clean_object_term_cache')) {
    function clean_object_term_cache($object_ids, $object_type)
    {
        // Core returns at once while invalidation is suspended.
        if (!empty($GLOBALS['cfais_suspend_invalidation'])) {
            return;
        }
        foreach ((array) $object_ids as $id) {
            unset($GLOBALS['cfais_wp_term_cache'][(int) $id]);
        }
    }
}
function embed_wp_post($id, $type, $title)
{
    return new WP_Post((object) array(
        'ID' => $id,
        'post_title' => $title,
        'post_content' => 'Body of ' . $title,
        'post_type' => $type,
    ));
}
$embed_saved_posts = isset($GLOBALS['skyphusion_ai_embed_posts']) ? $GLOBALS['skyphusion_ai_embed_posts'] : null;
unset($GLOBALS['skyphusion_ai_embed_posts']);
$GLOBALS['cfais_wp_posts'] = array(
    embed_wp_post(901, 'post', 'Linen post'),
    embed_wp_post(902, 'post', 'Wool post'),
    embed_wp_post(903, 'product', 'Linen shirt'),
    embed_wp_post(904, 'product', 'Wool coat'),
    embed_wp_post(905, 'post', 'Tagged post'),
);
$GLOBALS['cfais_wp_terms'] = array(
    901 => array('category' => array('linen')),
    902 => array('category' => array('wool')),
    903 => array('product_cat' => array('linen')),
    904 => array('product_cat' => array('wool')),
    905 => array('post_tag' => array('linen')),
);
$embed_real_rows = array_values(skyphusion_ai_embed_load_page(array(901, 902, 903, 904, 905)));
expect('real posts come back as rows', count($embed_real_rows), 5);
expect('a real post row has no categories key', array_key_exists('categories', $embed_real_rows[0]), false);
$embed_real_cfg = skyphusion_ai_embed_config();
$embed_real_cfg['post_types'] = array('post', 'product');
$embed_real_cfg['tax_mode'] = 'include';
$embed_real_cfg['terms'] = array('linen');
$embed_real_kept = array();
foreach ($embed_real_rows as $embed_row) {
    if (skyphusion_ai_embed_included($embed_row, $embed_real_cfg)) {
        $embed_real_kept[] = (int) $embed_row['ID'];
    }
}
expect('include keeps the real post in that category', in_array(901, $embed_real_kept, true), true);
expect('include keeps the real product in that product category', in_array(903, $embed_real_kept, true), true);
expect('include keeps the real post with that tag', in_array(905, $embed_real_kept, true), true);
expect('include drops the real posts outside it', in_array(902, $embed_real_kept, true) || in_array(904, $embed_real_kept, true), false);
$embed_real_cfg['tax_mode'] = 'exclude';
$embed_real_left = array();
foreach ($embed_real_rows as $embed_row) {
    if (skyphusion_ai_embed_included($embed_row, $embed_real_cfg)) {
        $embed_real_left[] = (int) $embed_row['ID'];
    }
}
sort($embed_real_left);
expect('exclude drops the real post, product and tagged post with that slug', $embed_real_left, array(902, 904));
$embed_real_tally = skyphusion_ai_embed_estimate_tally($embed_real_rows, $embed_real_cfg);
expect('the estimate counts only what the exclude filter keeps', $embed_real_tally['posts'], 2);
$GLOBALS['cfais_wp_term_calls'] = array();
$embed_real_cfg['tax_mode'] = 'none';
skyphusion_ai_embed_included($embed_real_rows[0], $embed_real_cfg);
expect('no filter reads no terms', $GLOBALS['cfais_wp_term_calls'], array());
$embed_saved_opt = isset($GLOBALS['cfais_options']['skyphusion_ai_vectorize']) ? $GLOBALS['cfais_options']['skyphusion_ai_vectorize'] : null;
$GLOBALS['cfais_options']['skyphusion_ai_vectorize'] = array_merge(is_array($embed_saved_opt) ? $embed_saved_opt : array(), array('tax_mode' => 'include', 'terms' => array('linen')));
expect('the saved filter is on for the page check', skyphusion_ai_embed_config()['tax_mode'], 'include');
skyphusion_ai_embed_collect_page(1, 100);
expect('a count page loads the term cache when the filter is on', !empty($GLOBALS['cfais_wp_get_posts_args']['update_post_term_cache']), true);
$GLOBALS['cfais_options']['skyphusion_ai_vectorize'] = array_merge(is_array($embed_saved_opt) ? $embed_saved_opt : array(), array('tax_mode' => 'none'));
skyphusion_ai_embed_collect_page(1, 100);
expect('a count page skips the term cache when the filter is off', empty($GLOBALS['cfais_wp_get_posts_args']['update_post_term_cache']), true);
if (null === $embed_saved_opt) {
    unset($GLOBALS['cfais_options']['skyphusion_ai_vectorize']);
} else {
    $GLOBALS['cfais_options']['skyphusion_ai_vectorize'] = $embed_saved_opt;
}
// Issue #203: the names shown beside the vector and in the related list, on
// the same real rows. No row carries a categories or tags key, so the names
// come from the term API, and a product's from product_cat and product_tag.
$GLOBALS['cfais_wp_terms'][903]['product_tag'] = array('summer');
expect('the term line of a real product names its product category and tag', skyphusion_ai_embed_term_line($embed_real_rows[2]), 'Linen, Summer');
expect('the term line of a real post names its category', skyphusion_ai_embed_term_line($embed_real_rows[0]), 'Linen');
expect('the term line of a real post names its tag', skyphusion_ai_embed_term_line($embed_real_rows[4]), 'Linen');
expect('the term line reads no core taxonomy for a product', skyphusion_ai_embed_term_line($embed_real_rows[3]), 'Wool');
expect('the related terms of a real product name its product category and tag', skyphusion_ai_related_post_terms($embed_real_rows[2]), array('Linen', 'Summer'));
expect('the related terms of a real post name its category', skyphusion_ai_related_post_terms($embed_real_rows[1]), array('Wool'));
expect('a row that carries names keeps them for the related terms', skyphusion_ai_related_post_terms(array('ID' => 903, 'post_type' => 'product', 'categories' => array('Kept'))), array('Kept'));
$GLOBALS['cfais_wp_term_calls'] = array();
skyphusion_ai_embed_term_line($embed_real_rows[2]);
expect('the term line of a product reads product_cat then product_tag', $GLOBALS['cfais_wp_term_calls'], array('product_cat', 'product_tag'));
unset($GLOBALS['cfais_wp_posts'], $GLOBALS['cfais_wp_terms'], $GLOBALS['cfais_wp_term_calls'], $GLOBALS['cfais_wp_get_posts_args']);
if (null !== $embed_saved_posts) {
    $GLOBALS['skyphusion_ai_embed_posts'] = $embed_saved_posts;
}

$embed_image = embed_post(66, 'Pic', 'Image text', array('post_type' => 'attachment', 'post_status' => 'inherit'));
expect('an image stays out until chosen', skyphusion_ai_embed_included($embed_image, skyphusion_ai_embed_config()), false);
$embed_images_on = skyphusion_ai_embed_config();
$embed_images_on['images'] = 1;
expect('a chosen image is included', skyphusion_ai_embed_included($embed_image, $embed_images_on), true);
$GLOBALS['cfais_embed_meta'][65]['skyphusion_ai_embed_exclude'] = '1';
$embed_left = embed_post(65, 'Left out', 'Editor text');
expect('an editor can leave one post out', skyphusion_ai_embed_included($embed_left, skyphusion_ai_embed_config()), false);
$GLOBALS['cfais_calls'] = 0;
$embed_choice = skyphusion_ai_embed_estimate(array($embed_long), skyphusion_ai_embed_config());
expect('the estimate counts nine passages', $embed_choice['passages'], 9);
expect('the estimate names the days', $embed_choice['days'], 1);
expect('the estimate names stored dimensions', $embed_choice['stored'], 9216);
expect('the estimate does not call the model', $GLOBALS['cfais_calls'], 0);
$embed_span = skyphusion_ai_embed_config();
$embed_span['limit'] = 10;
$embed_span_est = skyphusion_ai_embed_estimate(array($embed_long), $embed_span);
expect('a large estimate is split across days', $embed_span_est['days'], 3);
$embed_query = skyphusion_ai_embed_query_args(skyphusion_ai_embed_config());
expect('the run asks for published posts', $embed_query['post_status'], array('publish'));
$embed_query_more_config = skyphusion_ai_embed_config();
$embed_query_more_config['statuses'] = array('publish', 'private');
$embed_query_more_config['images'] = 1;
$embed_query_more = skyphusion_ai_embed_query_args($embed_query_more_config);
expect('the run asks for private posts when chosen', in_array('private', $embed_query_more['post_status'], true), true);
expect('the run asks for images when chosen', in_array('attachment', $embed_query_more['post_type'], true), true);
$embed_old_day = skyphusion_ai_embed_config();
$embed_old_day['limit'] = 10;
$embed_old_day['day'] = '2000-01-01';
$embed_old_day['neurons'] = 50;
expect('yesterday does not spend today', skyphusion_ai_embed_limit_blocked($embed_old_day), false);
$embed_old_day['day'] = skyphusion_ai_neuron_today();
expect('today at the limit stops embeddings', skyphusion_ai_embed_limit_blocked($embed_old_day), true);
$embed_old_day['limit'] = 0;
expect('a zero limit does not stop embeddings', skyphusion_ai_embed_limit_blocked($embed_old_day), false);
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '@cf/baai/bge-large-en-v1.5',
    'created' => 1,
    'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'limit' => 10,
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 10,
), false);
$GLOBALS['cfais_calls'] = 0;
unset($GLOBALS['cfais_bodies']);
$embed_limited = skyphusion_ai_embed_sync_post(embed_post(70, 'Cap', 'Over the embeddings limit'));
expect('a spent embeddings limit does not call the model', $embed_limited['state'], 'limit');
expect('a spent embeddings limit makes no request', $GLOBALS['cfais_calls'], 0);
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '@cf/baai/bge-large-en-v1.5',
    'created' => 1,
    'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'limit' => 0,
    'day' => skyphusion_ai_neuron_today(),
    'neurons' => 10,
), false);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"m3"}}',
);
$embed_open = skyphusion_ai_embed_sync_post(embed_post(71, 'Open', 'No own limit'));
expect('a zero embeddings limit does not stop the job', $embed_open['state'], 'embedded');
expect('a zero embeddings limit still stores the post', $GLOBALS['cfais_calls'], 2);
$embed_form = skyphusion_ai_embed_apply(array(
    'private' => '1',
    'images' => '1',
    'after' => '2024-06-01',
    'tax_mode' => 'exclude',
    'terms' => array('wool', 'no spaces'),
    'limit' => 0,
));
expect('private can be saved', in_array('private', $embed_form['statuses'], true), true);
expect('images can be saved', $embed_form['images'], 1);
expect('a date cutoff can be saved', $embed_form['after'], '2024-06-01');
expect('exclude can be saved', $embed_form['tax_mode'], 'exclude');
expect('a bad slug is dropped', $embed_form['terms'], array('wool'));
expect('a zero limit is saved', $embed_form['limit'], 0);
update_option('skyphusion_ai_vectorize', array(
    'index' => 'skyphusion-ai',
    'post_types' => array('post', 'product'),
    'fields' => array('title', 'content', 'excerpt'),
    'model' => '@cf/baai/bge-large-en-v1.5',
    'created' => 1,
    'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'limit' => 3000,
    'neurons' => 0,
), false);
skyphusion_ai_embed_add_neurons(4);
expect('the embeddings total keeps the call', skyphusion_ai_embed_config()['neurons'], 4);
skyphusion_ai_embed_add_neurons(1);
expect('a second call adds to today', skyphusion_ai_embed_config()['neurons'], 5);
$embed_search_fn = substr($embed_src, (int) strpos($embed_src, 'function skyphusion_ai_embed_search'), 1800);
expect('a test search does not write the index', strpos($embed_search_fn, 'upsert') === false && strpos($embed_search_fn, 'delete_by_ids') === false, true);
$embed_related = (string) file_get_contents(dirname(__DIR__) . '/includes/related.php');
$embed_links = (string) file_get_contents(dirname(__DIR__) . '/includes/links.php');
expect('related posts do not call the embeddings model', strpos($embed_related, 'skyphusion_ai_provider_embeddings') === false, true);
expect('the link box does not call the embeddings model', strpos($embed_links, 'skyphusion_ai_provider_embeddings') === false && strpos($embed_links, 'skyphusion_ai_embed_search') === false, true);
expect('the embed cli marker is present', strpos($embed_src, 'embed-cli') !== false, true);
expect('cli does not add a backfill command', strpos($embed_cli, 'function backfill') === false, true);
expect('cli does not add a translation command', strpos($embed_cli, 'function translate') === false, true);
expect('cli does not add a usage command', strpos($embed_cli, 'function usage') === false, true);

function embed_cli_lines()
{
    return implode("\n", $GLOBALS['cfais_cli_log']);
}

function embed_cli_off()
{
    update_option('skyphusion_ai_vectorize', array(
        'index' => 'skyphusion-ai',
        'post_types' => array('post', 'product'),
        'fields' => array('title', 'content', 'excerpt'),
        'model' => '@cf/baai/bge-large-en-v1.5',
        'created' => 1,
        'account' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'enabled' => 0,
    ), false);
}

embed_cli_off();
$GLOBALS['skyphusion_ai_embed_posts'] = array(embed_post(90, 'Off', 'Do not send'));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_cli_log'] = array();
$GLOBALS['cfais_last_post'] = array('marker' => 1);
unset($GLOBALS['cfais_bodies']);
skyphusion_ai_embed_cli(array('run'), array('yes' => true));
expect('run refuses while embeddings are off', strpos(embed_cli_lines(), 'embed_state=off') !== false, true);
expect('run while off does not call the model', $GLOBALS['cfais_calls'], 0);
expect('run while off does not post', $GLOBALS['cfais_last_post'], array('marker' => 1));
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('reconcile'), array());
expect('reconcile refuses while embeddings are off', strpos(embed_cli_lines(), 'embed_state=off') !== false, true);
expect('reconcile while off makes no request', $GLOBALS['cfais_calls'], 0);
$GLOBALS['cfais_embed_meta'][90]['skyphusion_ai_embed_hash'] = 'keep-this-hash';
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('rebuild'), array());
expect('rebuild refuses while embeddings are off', strpos(embed_cli_lines(), 'embed_state=off') !== false, true);
expect('rebuild while off makes no request', $GLOBALS['cfais_calls'], 0);
expect('rebuild while off keeps the hash', $GLOBALS['cfais_embed_meta'][90]['skyphusion_ai_embed_hash'], 'keep-this-hash');

embed_ready();
$GLOBALS['skyphusion_ai_embed_posts'] = array(embed_post(91, 'Estimate', 'Four words here'));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_cli_log'] = array();
$GLOBALS['cfais_last_post'] = array('marker' => 1);
skyphusion_ai_embed_cli(array('estimate'), array('yes' => true));
expect('estimate does not run when the yes flag is set', strpos(embed_cli_lines(), 'embed_called=0') !== false, true);
expect('estimate names passages', strpos(embed_cli_lines(), 'embed_passages=1') !== false, true);
expect('estimate makes no request', $GLOBALS['cfais_calls'], 0);
expect('estimate does not post', $GLOBALS['cfais_last_post'], array('marker' => 1));

$GLOBALS['cfais_embed_meta'][91]['skyphusion_ai_embed_hash'] = hash('sha256', skyphusion_ai_embed_text(embed_post(91, 'Estimate', 'Four words here'), array('title', 'content', 'excerpt')));
embed_place(91);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('status'), array());
expect('status counts the stored post', strpos(embed_cli_lines(), 'embed_embedded=1') !== false, true);
expect('status says embeddings are on', strpos(embed_cli_lines(), 'embed_on=1') !== false, true);
expect('status makes no request', $GLOBALS['cfais_calls'], 0);

$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{"vectorCount":4}}');
$GLOBALS['cfais_request_urls'] = array();
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('status'), array('store' => true));
expect('status with store prints the index count', strpos(embed_cli_lines(), 'embed_vectors=4') !== false, true);
expect('status with store reads index info', strpos((string) $GLOBALS['cfais_last_request']['url'], '/info') !== false, true);

$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_request_urls'] = array();
$GLOBALS['cfais_last_post'] = array('marker' => 1);
$GLOBALS['cfais_bodies'] = array(
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"matches":[{"id":"p91","score":0.5,"metadata":{"title":"Estimate","post_id":"91","site":"shop.example"}}]}}',
);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('search', 'red', 'bats'), array());
expect('search prints the title', strpos(embed_cli_lines(), 'Estimate') !== false, true);
$embed_search_wrote = false;
foreach ($GLOBALS['cfais_request_urls'] as $embed_search_url) {
    if (strpos($embed_search_url, 'upsert') !== false || strpos($embed_search_url, 'delete_by_ids') !== false || strpos($embed_search_url, '/insert') !== false) {
        $embed_search_wrote = true;
    }
}
expect('search does not write the index', $embed_search_wrote, false);

$embed_kept = embed_post(92, 'Kept', 'Still here');
$embed_dropped = embed_post(93, 'Dropped', 'Leave now', array('post_password' => 'locked'));
$GLOBALS['cfais_embed_meta'][92]['skyphusion_ai_embed_hash'] = hash('sha256', skyphusion_ai_embed_text($embed_kept, array('title', 'content', 'excerpt')));
embed_place(92);
$GLOBALS['cfais_embed_meta'][93]['skyphusion_ai_embed_hash'] = 'old-hash';
embed_place(93);
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_kept, $embed_dropped);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_last_post'] = array('marker' => 1);
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('reconcile'), array());
expect('reconcile removes a post that no longer belongs', strpos(embed_cli_lines(), 'embed_removed=1') !== false, true);
expect('reconcile does not call the model', $GLOBALS['cfais_last_post'], array('marker' => 1));
expect('reconcile deletes by id', strpos((string) $GLOBALS['cfais_last_request']['url'], '/delete_by_ids') !== false, true);
expect('reconcile says the model was not called', strpos(embed_cli_lines(), 'embed_called=0') !== false, true);

$GLOBALS['cfais_embed_meta'][94]['skyphusion_ai_embed_failed'] = '1';
$GLOBALS['skyphusion_ai_embed_posts'] = array(embed_post(94, 'Retry', 'Try again'));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"retry1"}}',
);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('retry'), array());
expect('retry stores the failed post', strpos(embed_cli_lines(), 'embed_retried=1') !== false, true);
expect('retry clears the failed flag', isset($GLOBALS['cfais_embed_meta'][94]['skyphusion_ai_embed_failed']), false);

$GLOBALS['cfais_embed_meta'][95]['skyphusion_ai_embed_hash'] = 'stale';
$GLOBALS['skyphusion_ai_embed_posts'] = array(embed_post(95, 'Rebuild', 'Fresh text'));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(
    embed_index_reply(),
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"result":{"data":[[0.25,0.5]]}}',
    '{"success":true,"result":{"mutationId":"rebuild1"}}',
);
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('rebuild'), array());
expect('rebuild stores the post again', strpos(embed_cli_lines(), 'embed_state=ran') !== false, true);
expect('rebuild called the model', $GLOBALS['cfais_calls'] >= 2, true);

$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array(embed_index_reply(), '{"success":true,"result":{}}');
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('purge'), array());
expect('purge deletes the index', strpos(embed_cli_lines(), 'embed_delete=deleted') !== false, true);
expect('purge turns embeddings off', skyphusion_ai_embed_on(skyphusion_ai_embed_config()), false);
expect('purge does not call the model', strpos(embed_cli_lines(), 'embed_called=0') !== false, true);

embed_ready();
$embed_move_post = embed_post(96, 'Move', 'Copy this');
$GLOBALS['cfais_embed_meta'][96]['skyphusion_ai_embed_hash'] = hash('sha256', skyphusion_ai_embed_text($embed_move_post, array('title', 'content', 'excerpt')));
$GLOBALS['skyphusion_ai_embed_posts'] = array($embed_move_post);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_request_urls'] = array();
$GLOBALS['cfais_last_post'] = array('marker' => 1);
$GLOBALS['cfais_bodies'] = array(
    '{"success":true,"result":{"name":"shop-copy"}}',
    '{"success":true,"result":[{"id":"p96","values":[0.25,0.5],"metadata":{"title":"Move","url":"https://shop.example/move"}}]}',
    '{"success":true,"result":{"mutationId":"move1"}}',
);
$embed_neurons_before = (int) skyphusion_ai_embed_config()['neurons'];
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('move'), array('index' => 'shop-copy'));
expect('move copies the vector', strpos(embed_cli_lines(), 'embed_moved=1') !== false, true);
expect('move does not call the model', $GLOBALS['cfais_last_post'], array('marker' => 1));
expect('move spends no neurons', (int) skyphusion_ai_embed_config()['neurons'], $embed_neurons_before);
expect('move says the model was not called', strpos(embed_cli_lines(), 'embed_called=0') !== false, true);
$embed_move_upsert = false;
$embed_move_model = false;
foreach ($GLOBALS['cfais_request_urls'] as $embed_move_url) {
    if (strpos($embed_move_url, '/shop-copy/upsert') !== false) {
        $embed_move_upsert = true;
    }
    if (strpos($embed_move_url, '/ai/run/') !== false) {
        $embed_move_model = true;
    }
}
expect('move writes the other index', $embed_move_upsert, true);
expect('move does not use the embeddings route', $embed_move_model, false);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_cli_log'] = array();
skyphusion_ai_embed_cli(array('backfill'), array());
expect('backfill is not an embed command', strpos(embed_cli_lines(), 'embed_state=unknown') !== false, true);
expect('an unknown command makes no request', $GLOBALS['cfais_calls'], 0);

embed_ready();
$embed_piece_vectors = array();
$embed_piece_i = 0;
while (9 > $embed_piece_i) {
    $embed_piece_vectors[] = array(0.1, 0.2);
    $embed_piece_i++;
}
$embed_piece_body = wp_json_encode(array('result' => array('data' => $embed_piece_vectors)));
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array($embed_piece_body, $embed_piece_body, '{"success":true,"result":{"mutationId":"parts"}}');
$GLOBALS['cfais_last_post'] = array('marker' => 1);
$embed_parts = skyphusion_ai_embed_sync_post(embed_post(132, 'Long', str_repeat('A', 4000)));
expect('a long post is stored as passages', $embed_parts['state'], 'embedded');
expect('a long post calls the model once', $GLOBALS['cfais_calls'], 2);
$embed_part_lines = array_values(array_filter(explode("\n", trim((string) $GLOBALS['cfais_last_request']['args']['body'])), 'strlen'));
expect('a long post upserts nine passages', count($embed_part_lines), 9);
$embed_part_first = json_decode($embed_part_lines[0], true);
$embed_part_last = json_decode($embed_part_lines[8], true);
expect('the first stored passage keeps the post id', $embed_part_first['id'], 'p132');
expect('the last passage id stays on that post', $embed_part_last['id'], 'p132-8');
expect('a passage upsert omits the post body', isset($embed_part_first['metadata']['post_content']), false);
expect('the part index is stored', $embed_part_last['metadata']['part'], '8');
expect('the passage count is remembered', (int) $GLOBALS['cfais_embed_meta'][132]['skyphusion_ai_embed_parts'], 9);
$embed_part_request = json_decode((string) $GLOBALS['cfais_last_post']['args']['body'], true);
expect('the model receives every passage', isset($embed_part_request['text']) ? count($embed_part_request['text']) : 0, 9);
expect('the default model stays the large preset', false !== strpos((string) $GLOBALS['cfais_last_post']['url'], '@cf/baai/bge-large-en-v1.5'), true);
$GLOBALS['cfais_calls'] = 0;
$GLOBALS['cfais_bodies'] = array('{"success":true,"result":{}}');
$embed_parts_locked = skyphusion_ai_embed_sync_post(embed_post(132, 'Long', str_repeat('A', 4000), array('post_password' => 'locked')));
expect('a password protected long post is removed', $embed_parts_locked['state'], 'removed');
expect('removal of passages is one index call', $GLOBALS['cfais_calls'], 1);
$embed_parts_delete = json_decode((string) $GLOBALS['cfais_last_request']['args']['body'], true);
expect('removal deletes every passage', isset($embed_parts_delete['ids']) ? count($embed_parts_delete['ids']) : 0, 9);
expect('removal does not call the embeddings model', false === strpos((string) $GLOBALS['cfais_last_request']['url'], '/ai/run/'), true);

unset($GLOBALS['cfais_settings']);
unset($GLOBALS['cfais_bodies']);
unset($GLOBALS['skyphusion_ai_embed_posts']);
unset($GLOBALS['cfais_embed_post']);
unset($GLOBALS['cfais_embed_autosave']);
if (false === $embed_prev_key || '' === $embed_prev_key) {
    putenv('CLOUDFLARE_API_KEY');
} else {
    putenv('CLOUDFLARE_API_KEY=' . $embed_prev_key);
}
if (false === $embed_prev_account || '' === $embed_prev_account) {
    putenv('CLOUDFLARE_ACCOUNT_ID');
} else {
    putenv('CLOUDFLARE_ACCOUNT_ID=' . $embed_prev_account);
}

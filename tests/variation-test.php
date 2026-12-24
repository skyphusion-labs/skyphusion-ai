<?php
/**
 * Purchasable variation for an AI Search hit on a variable product.
 *
 * Loaded by tests/endpoint-test.php after stock-test.php, which defines
 * wc_get_product(), the product stand-ins and the settings store. No
 * WordPress, no WooCommerce, no network.
 */

require_once dirname(__DIR__) . '/includes/search-variation.php';
if (!function_exists('esc_html')) {
    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_url')) {
    function esc_url($url)
    {
        return (string) $url;
    }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title($title)
    {
        return trim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower((string) $title)), '-');
    }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url)
    {
        return $url . '?' . http_build_query($args);
    }
}
if (!function_exists('get_permalink')) {
    function get_permalink($id)
    {
        if (isset($GLOBALS['cfais_permalinks'][$id])) {
            return $GLOBALS['cfais_permalinks'][$id];
        }
        return array(201 => 'https://shop.test/product/hoodie/', 220 => 'https://shop.test/product/cap/')[$id] ?? '';
    }
}
if (!function_exists('url_to_postid')) {
    function url_to_postid($url)
    {
        return array(
            'https://shop.test/product/hoodie/' => 201,
            'https://shop.test/product/cap/' => 220,
        )[$url] ?? 0;
    }
}
if (!function_exists('taxonomy_exists')) {
    function taxonomy_exists($name)
    {
        return 'pa_color' === $name;
    }
}
if (!function_exists('get_term_by')) {
    function get_term_by($field, $value, $taxonomy)
    {
        $names = array('sky' => 'Aqua');
        return isset($names[$value]) ? (object) array('name' => $names[$value]) : false;
    }
}

class Cfai_Var_Parent extends Cfai_Stock_Test_Search_Product
{
    public $options = array();
    public function get_status()
    {
        return 'publish';
    }
    public function is_visible()
    {
        return true;
    }
    public function get_variation_attributes()
    {
        return $this->options;
    }
}

class Cfai_Var_Variation extends Cfai_Stock_Test_Search_Product
{
    public $attrs = array();
    public $shown = true;
    public $buyable = true;
    public function variation_is_visible()
    {
        return $this->shown;
    }
    public function is_purchasable()
    {
        return $this->buyable;
    }
    public function is_in_stock()
    {
        return 'outofstock' !== $this->status;
    }
    public function get_variation_attributes()
    {
        return $this->attrs;
    }
}

function cfai_var_variation($id, $sku, $color, $logo, $qty, $status = 'instock')
{
    $v = new Cfai_Var_Variation($id, 'variation', true, $qty, array(), $sku, $status);
    $v->attrs = array('attribute_pa_color' => $color, 'attribute_pa_logo' => $logo);
    return $v;
}

$var_parent = new Cfai_Var_Parent(201, 'variable', false, null, array(211, 212, 213, 214, 215, 216, 217));
$var_parent->options = array(
    'pa_color' => array('red', 'green', 'blue', 'purple', 'sky'),
    'pa_logo' => array('no', 'yes'),
);
$GLOBALS['cfai_stock_test_products'][201] = $var_parent;
$GLOBALS['cfai_stock_test_products'][211] = cfai_var_variation(211, 'HOOD-RED', 'red', 'no', 3);
$GLOBALS['cfai_stock_test_products'][212] = cfai_var_variation(212, 'HOOD-GREEN', 'green', 'no', 10);
$GLOBALS['cfai_stock_test_products'][213] = cfai_var_variation(213, 'HOOD-BLUE', 'blue', 'no', 0, 'outofstock');
$GLOBALS['cfai_stock_test_products'][214] = cfai_var_variation(214, 'HOOD-BLUE-LOGO', 'blue', 'yes', 6);
$GLOBALS['cfai_stock_test_products'][215] = cfai_var_variation(215, 'HOOD-PURPLE', 'purple', 'no', 5);
$GLOBALS['cfai_stock_test_products'][215]->shown = false;
$GLOBALS['cfai_stock_test_products'][216] = cfai_var_variation(216, 'HOOD-GREEN-LOGO', 'green', 'yes', 4);
$GLOBALS['cfai_stock_test_products'][217] = cfai_var_variation(217, 'HOOD-SKY', 'sky', '', 8);
$GLOBALS['cfai_stock_test_products'][220] = new Cfai_Stock_Test_Search_Product(220, 'simple', true, 15, array(), 'CAP-1');

$var_settings_before = $GLOBALS['cfais_stored'];
$GLOBALS['cfais_stored'] = array('endpoint' => 'https://x.search.ai.cloudflare.com', 'stock_mode' => 'legacy');
$var_hoodie = 'https://shop.test/product/hoodie/';
$var_cap = 'https://shop.test/product/cap/';

$var_hit = skyphusion_ai_variation_resolve($var_hoodie, 'hood-red');
expect('exact variation SKU (any case) links the variation', $var_hit['url'], $var_hoodie . '?attribute_pa_color=red&attribute_pa_logo=no');
expect('exact variation SKU shows current WooCommerce stock', $var_hit['stock'], skyphusion_ai_search_stock_facts($GLOBALS['cfai_stock_test_products'][211]));
expect('the stock text names the variation SKU and its count', strpos($var_hit['stock'], 'HOOD-RED') !== false && strpos($var_hit['stock'], '3') !== false, true);

$var_hit = skyphusion_ai_variation_resolve($var_hoodie, 'red hoodie');
expect('a colour that fits one variation links it', $var_hit['url'], $var_hoodie . '?attribute_pa_color=red&attribute_pa_logo=no');
expect('a colour that fits one variation shows its stock', $var_hit['stock'], skyphusion_ai_search_stock_facts($GLOBALS['cfai_stock_test_products'][211]));
expect('a colour that fits several variations keeps the parent', skyphusion_ai_variation_resolve($var_hoodie, 'green hoodie'), null);
expect('two attributes that fit one variation link it', skyphusion_ai_variation_resolve($var_hoodie, 'green hoodie yes')['url'], $var_hoodie . '?attribute_pa_color=green&attribute_pa_logo=yes');
expect('a term name (not only the slug) matches', skyphusion_ai_variation_resolve($var_hoodie, 'aqua hoodie')['url'], $var_hoodie . '?attribute_pa_color=sky');
expect('an attribute the variation leaves open is not put in the link', strpos(skyphusion_ai_variation_resolve($var_hoodie, 'aqua hoodie')['url'], 'attribute_pa_logo'), false);
expect('two colour words that fit two variations keep the parent', skyphusion_ai_variation_resolve($var_hoodie, 'sky blue hoodie'), null);

expect('an out-of-stock variation SKU is not offered', skyphusion_ai_variation_resolve($var_hoodie, 'HOOD-BLUE'), null);
expect('an out-of-stock SKU does not fall back to a colour word', skyphusion_ai_variation_resolve($var_hoodie, 'hood-blue'), null);
expect('a hidden variation SKU is not offered', skyphusion_ai_variation_resolve($var_hoodie, 'HOOD-PURPLE'), null);
expect('a hidden variation is not offered by colour', skyphusion_ai_variation_resolve($var_hoodie, 'purple hoodie'), null);
expect('an unpurchasable variation is not offered', (function () {
    $GLOBALS['cfai_stock_test_products'][211]->buyable = false;
    $out = skyphusion_ai_variation_resolve('https://shop.test/product/hoodie/', 'HOOD-RED');
    $GLOBALS['cfai_stock_test_products'][211]->buyable = true;
    return $out;
})(), null);
expect('only the purchasable one of two blue variations is offered', skyphusion_ai_variation_resolve($var_hoodie, 'blue hoodie')['url'], $var_hoodie . '?attribute_pa_color=blue&attribute_pa_logo=yes');

expect('no attribute or SKU in the query keeps the parent', skyphusion_ai_variation_resolve($var_hoodie, 'something warm to wear'), null);
expect('a one-letter word is not an attribute', skyphusion_ai_variation_resolve($var_hoodie, 'a hoodie'), null);
expect('an empty query keeps the parent', skyphusion_ai_variation_resolve($var_hoodie, '  '), null);
expect('a simple product is unchanged', skyphusion_ai_variation_resolve($var_cap, 'CAP-1'), null);
expect('a hit that already names a variation is unchanged', skyphusion_ai_variation_resolve($var_hoodie . '?attribute_pa_color=red', 'hood-red'), null);
expect('an unknown URL is unchanged', skyphusion_ai_variation_resolve('https://shop.test/about/', 'hood-red'), null);

$var_off = skyphusion_ai_variation_resolve($var_hoodie, 'hood-red');
$GLOBALS['cfais_stored']['stock_mode'] = 'off';
$var_hit = skyphusion_ai_variation_resolve($var_hoodie, 'hood-red');
expect('stock mode off still links the variation', $var_hit['url'], $var_off['url']);
expect('stock mode off prints no stock', $var_hit['stock'], '');
$GLOBALS['cfais_stored']['stock_mode'] = 'legacy';

$GLOBALS['cfai_stock_test_products'][211]->qty = 2;
$var_stock = skyphusion_ai_variation_resolve($var_hoodie, 'hood-red')['stock'];
expect('stock is read now, not cached', $var_stock, skyphusion_ai_search_stock_facts($GLOBALS['cfai_stock_test_products'][211]));
expect('the new count shows', strpos($var_stock, '2') !== false && strpos($var_stock, '3') === false, true);

$var_result = skyphusion_ai_variation_apply(
    array(
        'answer' => 'Yes.',
        'sources' => array('Hoodie', 'Cap', 'About'),
        'source_urls' => array($var_hoodie, $var_cap, 'https://shop.test/about/'),
    ),
    'red hoodie'
);
expect('apply swaps only the resolved URL', $var_result['source_urls'], array($var_hoodie . '?attribute_pa_color=red&attribute_pa_logo=no', $var_cap, 'https://shop.test/about/'));
expect('apply carries stock for the resolved row only', $var_result['source_stock'], array($var_stock, '', ''));
expect('apply leaves a row with no URL list alone', skyphusion_ai_variation_apply(array('answer' => 'x'), 'red hoodie'), array('answer' => 'x'));

ob_start();
skyphusion_ai_lead_sources_html($var_result);
$var_html = (string) ob_get_clean();
expect('the list links the variation with its stock', strpos($var_html, '<a href="' . $var_hoodie . '?attribute_pa_color=red&attribute_pa_logo=no" rel="nofollow">Hoodie</a> <span class="cloudflare-ai-search-source-stock">' . esc_html($var_stock) . '</span>') !== false, true);
expect('a parent row has no stock note', strpos($var_html, '>Cap</a></li>') !== false, true);

$GLOBALS['cfais_stored'] = $var_settings_before;
foreach (array(201, 211, 212, 213, 214, 215, 216, 217, 220) as $var_id) {
    unset($GLOBALS['cfai_stock_test_products'][$var_id]);
}

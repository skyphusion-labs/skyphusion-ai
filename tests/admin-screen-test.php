<?php
/**
 * Settings screen layout. Issue #184.
 */

$admin_screen_root = dirname(__DIR__);
$admin_screen_php = (string) file_get_contents($admin_screen_root . '/includes/admin-screen.php');
$admin_screen_css = (string) file_get_contents($admin_screen_root . '/assets/admin.css');
$admin_screen_menu = (string) file_get_contents($admin_screen_root . '/includes/settings.php');
$admin_screen_boot = (string) file_get_contents($admin_screen_root . '/skyphusion-ai.php');

expect('the menu uses the grouped screen', strpos($admin_screen_menu, "'skyphusion_ai_admin_screen'") !== false, true);
expect('the plugin loads the screen file', strpos($admin_screen_boot, '/includes/admin-screen.php') !== false, true);
expect('the screen groups the connection form', strpos($admin_screen_php, 'skyphusion-ai-connection') !== false, true);
expect('the screen groups the assistant', strpos($admin_screen_php, 'skyphusion_ai_assistant_render') !== false, true);
expect('the screen still loads embeddings', strpos($admin_screen_php, "/embed.php") !== false, true);
expect('the stylesheet names the screen', strpos($admin_screen_css, '.skyphusion-ai-screen') !== false, true);
expect('the stylesheet names a panel', strpos($admin_screen_css, '.skyphusion-ai-panel') !== false, true);

// Issue #289: each row title is a label for the control its callback prints.
if (!function_exists('add_settings_section')) {
    function add_settings_section($id, $title, $callback, $page)
    {
    }
}
if (!function_exists('add_settings_field')) {
    function add_settings_field($id, $title, $callback, $page, $section = 'default', $args = array())
    {
        $GLOBALS['admin_screen_fields'][$id] = array('callback' => $callback, 'args' => $args);
    }
}
$GLOBALS['admin_screen_fields'] = array();
skyphusion_ai_gateway_register_fields();
skyphusion_ai_model_register_fields();
foreach (array('gateway_route', 'model_writing', 'model_light', 'model_vision', 'model_image', 'model_speech', 'model_embeddings') as $admin_screen_field) {
    $admin_screen_row = $GLOBALS['admin_screen_fields'][$admin_screen_field];
    $admin_screen_for = isset($admin_screen_row['args']['label_for']) ? (string) $admin_screen_row['args']['label_for'] : '';
    ob_start();
    call_user_func($admin_screen_row['callback']);
    $admin_screen_out = (string) ob_get_clean();
    expect(
        'the ' . $admin_screen_field . ' row title is a label for its control',
        '' !== $admin_screen_for && 1 === preg_match('/<(input|select)\b[^>]*\sid="' . preg_quote($admin_screen_for, '/') . '"/', $admin_screen_out),
        true
    );
}

<?php
/**
 * The Connectors screen and the AI Client, for the load cases of worker-uninstall.php.
 *
 * Issue #467. Only the token saved on the Connectors screen can give a token here.
 * In the case "load_dies" the model base class is final, so PHP ends the request.
 */

namespace WordPress\AiClient\Providers\Http\DTO {
    class ApiKeyRequestAuthentication
    {
        public function __construct(private string $key)
        {
        }
        public function getApiKey()
        {
            return $this->key;
        }
    }
}

namespace WordPress\AiClient {
    class AiClient
    {
        public $auth = null;
        private $providers = array();
        private static $registry = null;
        public static function defaultRegistry()
        {
            return self::$registry ??= new self();
        }
        public function registerProvider($class)
        {
            $this->providers[] = $class;
        }
        public function hasProvider($name)
        {
            return array() !== $this->providers;
        }
        public function getProviderRequestAuthentication($id)
        {
            return $this->auth;
        }
    }
}

namespace {
    require __DIR__ . '/ai-client-stand-in.php';
    ai_client_stand_in(str_ends_with($GLOBALS['case'], 'load_dies') ? 'final-base' : 'current');

    class WP_Connector_Registry
    {
        public $connectors = array();
        private static $one = null;
        public static function get_instance()
        {
            return self::$one ??= new self();
        }
        public function is_registered($id)
        {
            return isset($this->connectors[$id]);
        }
        public function register($id, $args)
        {
            $this->connectors[$id] = $args;
        }
    }
    function _wp_connectors_pass_default_keys_to_ai_client()
    {
        foreach (WP_Connector_Registry::get_instance()->connectors as $args) {
            // The read is that of WordPress, so it is not counted as one of the plugin.
            $key = $GLOBALS['options'][$args['authentication']['setting_name']] ?? '';
            \WordPress\AiClient\AiClient::defaultRegistry()->auth = new \WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication($key);
        }
    }
    function update_option($name, $value, $autoload = null)
    {
        if ('skyphusion_ai_uninstall_load' === $name) {
            $GLOBALS['marker_saves'][] = $autoload;
            if ('load_unsaved_marker' === $GLOBALS['case']) {
                return false;
            }
        }
        $GLOBALS['options'][$name] = $value;
        return true;
    }
}

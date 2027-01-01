<?php
/**
 * Which token an AI Client call uses (issue #494). Run as a subprocess by
 * tests/provider-guard-test.php: php key-order.php env|constant|client
 *
 * The stand-ins declare only what includes/provider-models.php needs. The real
 * AI Client is in tests/wp-runtime-smoke.sh. Every value here is a dummy.
 */

namespace WordPress\AiClient\Common\Exception {
    class RuntimeException extends \RuntimeException {}
}
namespace WordPress\AiClient\Providers\Contracts {
    interface ProviderAvailabilityInterface {}
    interface ModelMetadataDirectoryInterface {}
}
namespace WordPress\AiClient\Providers\Http\Contracts {
    interface WithRequestAuthenticationInterface {}
}
namespace WordPress\AiClient\Providers\Http\Traits {
    trait WithRequestAuthenticationTrait
    {
        private $requestAuthentication = null;
        public function setRequestAuthentication($auth)
        {
            $this->requestAuthentication = $auth;
        }
        public function getRequestAuthentication()
        {
            if (null === $this->requestAuthentication) {
                throw new \WordPress\AiClient\Common\Exception\RuntimeException('no authentication');
            }
            return $this->requestAuthentication;
        }
    }
}
namespace WordPress\AiClient\Providers\Http\DTO {
    class ApiKeyRequestAuthentication
    {
        public function __construct(private $key) {}
        public function getApiKey()
        {
            return $this->key;
        }
    }
    class Request
    {
        public function __construct($method, $url, public $headers = array(), $data = null) {}
    }
    class RequestOptions
    {
        public function setMaxRedirects($count) {}
    }
}
namespace WordPress\AiClient\Providers\Http\Enums {
    class HttpMethodEnum
    {
        public static function post()
        {
            return 'POST';
        }
    }
}
namespace WordPress\AiClient\Providers\ApiBasedImplementation {
    abstract class AbstractApiProvider {}
    abstract class AbstractApiBasedModel
    {
        use \WordPress\AiClient\Providers\Http\Traits\WithRequestAuthenticationTrait;
        public $sent = '';
        public function getRequestOptions()
        {
            return null;
        }
        public function getHttpTransporter()
        {
            return new class($this) {
                public function __construct(private $model) {}
                public function send($request, $options)
                {
                    $this->model->sent = $request->headers['Authorization'];
                    return new class {
                        public function getData()
                        {
                            return array();
                        }
                        public function isSuccessful()
                        {
                            return true;
                        }
                        public function getStatusCode()
                        {
                            return 200;
                        }
                        public function getBody()
                        {
                            return '';
                        }
                        public function getHeaderAsString($name)
                        {
                            return null;
                        }
                    };
                }
            };
        }
    }
}
namespace WordPress\AiClient\Providers\Models\TextGeneration\Contracts {
    interface TextGenerationModelInterface {}
}
namespace WordPress\AiClient\Providers\Models\ImageGeneration\Contracts {
    interface ImageGenerationModelInterface {}
}

namespace {
    use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;

    $mode = $argv[1];

    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['key_filters'] = array();
    function add_action() {}
    function add_filter($hook, $callback, $priority = 10, $args = 1)
    {
        $GLOBALS['key_filters'][$hook][$priority][] = array($callback, $args);
    }
    function apply_key_filters($hook, ...$values)
    {
        ksort($GLOBALS['key_filters'][$hook]);
        foreach ($GLOBALS['key_filters'][$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                $values[0] = call_user_func_array($entry[0], array_slice($values, 0, $entry[1]));
            }
        }
        return $values[0];
    }
    function skyphusion_ai_settings()
    {
        return array('account_id' => str_repeat('a', 32), 'gateway_id' => '');
    }
    // No saved option, so no daily limit is on.
    function get_option($name, $default = false)
    {
        return $default;
    }
    function is_wp_error()
    {
        return false;
    }
    function esc_html__($text)
    {
        return $text;
    }
    function esc_html($text)
    {
        return $text;
    }

    putenv('CLOUDFLARE_API_KEY');
    putenv('CLOUDFLARE_ACCOUNT_ID');
    if ('env' === $mode) {
        putenv('CLOUDFLARE_API_KEY=dummy-cloudflare');
    } elseif ('constant' === $mode) {
        define('CLOUDFLARE_API_KEY', 'dummy-cloudflare');
    }

    $root = dirname(__DIR__);
    require $root . '/includes/routes.php';
    require $root . '/includes/gateway.php';
    require $root . '/includes/provider.php';
    require $root . '/includes/provider-models.php';

    $configured = function ($key) {
        $availability = new Cloudflare_AI_Provider_Availability();
        if (null !== $key) {
            $availability->setRequestAuthentication(new ApiKeyRequestAuthentication($key));
        }
        return $availability->isConfigured() ? 'yes' : 'no';
    };
    $bearer = function ($key) {
        $model = new class extends \WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel {};
        if (null !== $key) {
            $model->setRequestAuthentication(new ApiKeyRequestAuthentication($key));
        }
        try {
            skyphusion_ai_provider_post($model, 'https://api.cloudflare.com/client/v4/accounts/' . str_repeat('a', 32) . '/ai/run/@cf/meta/m', array());
        } catch (\RuntimeException $e) {
            return 'refused';
        }
        return str_replace('Bearer ', '', $model->sent);
    };
    // WordPress tests a typed token at priority 10 of rest_post_dispatch.
    $typed = function ($method, $route, $key) use ($configured) {
        $request = new class($method, $route) {
            public function __construct(private $method, private $route) {}
            public function get_method()
            {
                return $this->method;
            }
            public function get_route()
            {
                return $this->route;
            }
        };
        $seen = '';
        $GLOBALS['key_filters']['rest_post_dispatch'][10] = array(array(function ($response) use ($configured, $key, &$seen) {
            $seen = $configured($key);
            return $response;
        }, 1));
        apply_key_filters('rest_post_dispatch', 'response', null, $request);
        return $seen;
    };

    echo 'configured=', $configured(null),
        ' bearer=', $bearer(null),
        ' other=', $bearer('dummy-client'),
        ' typed_bad=', $typed('POST', '/wp/v2/settings', 'dummy bad token'),
        ' typed_good=', $typed('PUT', '/WP/v2/Settings', 'dummy-typed'),
        ' after=', $configured('dummy bad token'),
        ' read=', $typed('GET', '/wp/v2/settings', 'dummy bad token'),
        ' elsewhere=', $typed('POST', '/wp/v2/posts', 'dummy bad token');
}

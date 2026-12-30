<?php
/**
 * The provider boot against a stand-in AI Client. Run as a subprocess by
 * tests/provider-guard-test.php: php provider-compat.php none|current|old|old-speech|old-base|contracts
 *
 * Issue #359. The stand-in declares only what PHP needs to load the provider
 * classes. "old" adds the method that php-ai-client 0.3.x (bundled by the AI
 * plugin 0.1.1 to 0.4.1) asks of a text model. It is not a test of the client.
 * "old-base" adds an abstract method to the model base class. "contracts" loads
 * the current stand-in and compares the method lists with the classes.
 */

namespace WordPress\AiClient {
    if ('none' !== $argv[1]) {
        class AiClient {}
    }
}

namespace {
    $client = $argv[1];

    if ('none' !== $client) {
        $stream_text = 'old' === $client ? 'public function streamGenerateTextResult(array $prompt): \Generator;' : '';
        $stream_speech = 'old-speech' === $client ? 'public function streamGenerateSpeechResult(array $prompt): \Generator;' : '';
        $base_method = 'old-base' === $client ? 'abstract public function newThing();' : '';
        // eval, because one file cannot declare an interface two ways.
        eval('namespace WordPress\AiClient\Providers\ApiBasedImplementation {
            abstract class AbstractApiProvider {
                abstract protected static function createModel(\WordPress\AiClient\Providers\Models\DTO\ModelMetadata $modelMetadata, \WordPress\AiClient\Providers\DTO\ProviderMetadata $providerMetadata): \WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
                abstract protected static function createProviderMetadata(): \WordPress\AiClient\Providers\DTO\ProviderMetadata;
            }
            abstract class AbstractApiBasedModel { ' . $base_method . ' }
        }
        namespace WordPress\AiClient\Providers\Contracts {
            interface ProviderAvailabilityInterface { public function isConfigured(): bool; }
            interface ModelMetadataDirectoryInterface { public function listModelMetadata(): array; }
        }
        namespace WordPress\AiClient\Providers\Http\Contracts {
            interface WithRequestAuthenticationInterface { public function getRequestAuthentication(); }
        }
        namespace WordPress\AiClient\Providers\Http\Traits {
            trait WithRequestAuthenticationTrait { public function getRequestAuthentication() {} }
        }
        namespace WordPress\AiClient\Providers\Models\TextGeneration\Contracts {
            interface TextGenerationModelInterface {
                public function generateTextResult(array $prompt): \WordPress\AiClient\Results\DTO\GenerativeAiResult;
                ' . $stream_text . '
            }
        }
        namespace WordPress\AiClient\Providers\Models\ImageGeneration\Contracts {
            interface ImageGenerationModelInterface { public function generateImageResult(array $prompt): \WordPress\AiClient\Results\DTO\GenerativeAiResult; }
        }
        namespace WordPress\AiClient\Providers\Models\SpeechGeneration\Contracts {
            interface SpeechGenerationModelInterface {
                public function generateSpeechResult(array $prompt): \WordPress\AiClient\Results\DTO\GenerativeAiResult;
                ' . $stream_speech . '
            }
        }');
    }

    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['compat_hooks'] = array();
    function add_action($hook, $callback)
    {
        $GLOBALS['compat_hooks'][$hook][] = $callback;
    }
    function add_filter() {}
    function current_user_can()
    {
        return true;
    }
    // A site has a saved address, so the copy guard is not on (issue 426).
    function get_option($name, $default = false)
    {
        return 'home' === $name ? 'https://shop.example' : $default;
    }
    function skyphusion_ai_worker_site_key($url)
    {
        return 'shop.example';
    }
    function esc_html__($text)
    {
        return $text;
    }

    $root = dirname(__DIR__);
    require __DIR__ . '/hold-off.php';
    require $root . '/includes/provider.php';
    // Only the one function is wanted from settings.php, which needs WordPress to load.
    preg_match('/^function skyphusion_ai_connectors_available\(\).*?^}/ms', (string) file_get_contents($root . '/includes/settings.php'), $found);
    eval($found[0]);

    skyphusion_ai_provider_boot();

    if ('contracts' === $client) {
        $rows = array_merge(skyphusion_ai_provider_contracts(), skyphusion_ai_provider_speech_contracts());
        $files = array(realpath($root . '/includes/provider-models.php'), realpath($root . '/includes/provider-speech.php'));
        $classes = 0;
        $matched = array();
        $drift = array();
        foreach (get_declared_classes() as $class) {
            $reflect = new ReflectionClass($class);
            if (!in_array($reflect->getFileName(), $files, true)) {
                continue;
            }
            ++$classes;
            $listed = array();
            foreach ($rows as $number => $row) {
                if (is_a($class, $row[0], true)) {
                    $listed = array_merge($listed, $row[1]);
                    $matched[$number] = true;
                }
            }
            $written = array();
            foreach ($reflect->getMethods() as $method) {
                // A trait method has the file of the trait.
                if (!$method->isPrivate() && in_array($method->getFileName(), $files, true)) {
                    $written[] = $method->getName();
                }
            }
            foreach (array_diff($listed, $written) as $name) {
                $drift[] = 'listed, not written: ' . $class . '::' . $name;
            }
            foreach (array_diff($written, $listed) as $name) {
                $drift[] = 'written, not listed: ' . $class . '::' . $name;
            }
        }
        echo 'classes=' . $classes . ' rows_without_a_class=' . (count($rows) - count($matched)) . ' drift=' . implode('; ', $drift) . "\n";
        exit(0);
    }

    ob_start();
    foreach ($GLOBALS['compat_hooks']['admin_notices'] ?? array() as $callback) {
        call_user_func($callback);
    }
    $notice = (string) ob_get_clean();

    $yes = function ($value) {
        return $value ? 'yes' : 'no';
    };
    echo 'models=' . $yes(class_exists('Cloudflare_AI_Text_Model', false))
        . ' speech=' . $yes(class_exists('Cloudflare_AI_Speech_Model', false))
        . ' register=' . $yes(in_array('skyphusion_ai_provider_register', $GLOBALS['compat_hooks']['init'] ?? array(), true))
        . ' notice=' . $yes(false !== strpos($notice, 'did not add Workers AI'))
        . ' connectors=' . $yes(skyphusion_ai_connectors_available())
        . "\n";
}

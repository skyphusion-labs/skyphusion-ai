<?php
/**
 * The provider boot against a stand-in AI Client. Run as a subprocess by
 * tests/provider-guard-test.php: php provider-compat.php none|current|old|old-speech
 *
 * Issue #359. The stand-in declares only what PHP needs to load the provider
 * classes. "old" adds the method that php-ai-client 0.3.x (bundled by the AI
 * plugin 0.1.1 to 0.4.1) asks of a text model. It is not a test of the client.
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
        // eval, because one file cannot declare an interface two ways.
        eval('namespace WordPress\AiClient\Providers\ApiBasedImplementation {
            abstract class AbstractApiProvider {
                abstract protected static function createModel(\WordPress\AiClient\Providers\Models\DTO\ModelMetadata $modelMetadata, \WordPress\AiClient\Providers\DTO\ProviderMetadata $providerMetadata): \WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
                abstract protected static function createProviderMetadata(): \WordPress\AiClient\Providers\DTO\ProviderMetadata;
            }
            abstract class AbstractApiBasedModel {}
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
    function esc_html__($text)
    {
        return $text;
    }

    $root = dirname(__DIR__);
    require $root . '/includes/provider.php';
    // Only the one function is wanted from settings.php, which needs WordPress to load.
    preg_match('/^function skyphusion_ai_connectors_available\(\).*?^}/ms', (string) file_get_contents($root . '/includes/settings.php'), $found);
    eval($found[0]);

    skyphusion_ai_provider_boot();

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

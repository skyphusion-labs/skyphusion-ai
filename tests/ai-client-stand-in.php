<?php
/**
 * The types of the AI Client that PHP needs to load the provider classes.
 *
 * Read by provider-compat.php and worker-uninstall.php, each in its own process.
 * It is not a test of the client. "final-base" has a final model base class,
 * which the check of the method names cannot see.
 */

function ai_client_stand_in($client)
{
    $stream_text = 'old' === $client ? 'public function streamGenerateTextResult(array $prompt): \Generator;' : '';
    $stream_speech = 'old-speech' === $client ? 'public function streamGenerateSpeechResult(array $prompt): \Generator;' : '';
    $base_method = 'old-base' === $client ? 'abstract public function newThing();' : '';
    // Issue #467. PHP ends the request on a class that extends a final class.
    $base_kind = 'final-base' === $client ? 'final' : 'abstract';
    // eval, because one file cannot declare an interface two ways.
    eval('namespace WordPress\AiClient\Providers\ApiBasedImplementation {
        abstract class AbstractApiProvider {
            abstract protected static function createModel(\WordPress\AiClient\Providers\Models\DTO\ModelMetadata $modelMetadata, \WordPress\AiClient\Providers\DTO\ProviderMetadata $providerMetadata): \WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
            abstract protected static function createProviderMetadata(): \WordPress\AiClient\Providers\DTO\ProviderMetadata;
        }
        ' . $base_kind . ' class AbstractApiBasedModel { ' . $base_method . ' }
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

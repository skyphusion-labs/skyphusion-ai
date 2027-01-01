<?php
/**
 * WordPress AI Client provider for Workers AI, optionally through AI Gateway.
 *
 * Loaded only after the AI Client interfaces exist. The API token comes from
 * skyphusion_ai_provider_token(). This file never writes that token.
 *
 * @package Skyphusion_AI
 */

/*
 * NOT COVERED BY tests/endpoint-test.php, AND THAT IS A DECISION.
 *
 * Measured with pcov: this file is never loaded by the harness, so it has no
 * coverage denominator at all rather than zero coverage. 19,553 bytes.
 *
 * Covering it would mean stubbing AbstractApiBasedModel and ModelMetadata,
 * which belong to the WordPress AI Client and not to this repo. A stub of
 * another package's class hierarchy encodes an assumption about that package,
 * and when the package changes shape the test keeps passing against a shape
 * the SDK no longer has. That is a fixture that lies later, quietly, in the
 * reassuring direction, so it was declined rather than deferred.
 *
 * What IS covered is the path that protects a site without the SDK:
 * tests/provider-guard-test.php asserts skyphusion_ai_provider_boot() never
 * requires this file while the AI Client is absent. The risk this file
 * carries is being loaded without its types, and that is the assertion.
 *
 * See skyphusion-ai issue 3. Do not read the gap as an oversight.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Contracts\WithRequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Http\Traits\WithRequestAuthenticationTrait;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

class Cloudflare_AI_Provider extends AbstractApiProvider {

	protected static function baseUrl(): string {
		return 'https://api.cloudflare.com';
	}

	protected static function createProviderMetadata(): ProviderMetadata {
		return new ProviderMetadata(
			'skyphusion-ai',
			'Skyphusion AI for Cloudflare',
			ProviderTypeEnum::cloud(),
			'https://dash.cloudflare.com/?to=/:account/ai/workers-ai', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- dashboard link, not a remote asset.
			RequestAuthenticationMethod::apiKey(),
			'Workers AI text, images, and speech. AI Gateway when a gateway id is set. AI Search stays on the public endpoint.',
			null
		);
	}

	protected static function createProviderAvailability(): ProviderAvailabilityInterface {
		return new Cloudflare_AI_Provider_Availability();
	}

	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new Cloudflare_AI_Model_Directory();
	}

	protected static function createModel( ModelMetadata $modelMetadata, ProviderMetadata $providerMetadata ): \WordPress\AiClient\Providers\Models\Contracts\ModelInterface {
		$entry = skyphusion_ai_model_resolved_entry( $modelMetadata->getId() );
		if ( $entry === null ) {
			throw new InvalidArgumentException( esc_html__( 'That Cloudflare model is not in the catalog.', 'skyphusion-ai' ) );
		}
		if ( $entry['kind'] === 'image' ) {
			return new Cloudflare_AI_Image_Model( $modelMetadata, $providerMetadata );
		}
		if ( $entry['kind'] === 'speech' ) {
			if ( ! class_exists( 'Cloudflare_AI_Speech_Model', false ) ) {
				throw new InvalidArgumentException( esc_html__( 'Speech generation is not available in this WordPress version.', 'skyphusion-ai' ) );
			}
			return new Cloudflare_AI_Speech_Model( $modelMetadata, $providerMetadata );
		}
		return new Cloudflare_AI_Text_Model( $modelMetadata, $providerMetadata );
	}
}

/**
 * Whether WordPress is testing a token that the owner typed on Connectors.
 *
 * WordPress 7.0 and later test a typed token on rest_post_dispatch, at
 * priority 10, of a request that saves /wp/v2/settings. It puts the typed
 * token in the AI Client and asks if the provider is configured. The two
 * filters below are on each side of that priority. Between them the check
 * must use the typed token, also when CLOUDFLARE_API_KEY is set.
 *
 * @param bool|null $set New value, or null to read.
 * @return bool
 */
function skyphusion_ai_typed_token_check( $set = null ) {
	static $on = false;
	if ( null !== $set ) {
		$on = (bool) $set;
	}
	return $on;
}

/**
 * Start of the typed token check.
 *
 * @param mixed           $response Response of the request.
 * @param WP_REST_Server  $server   Server.
 * @param WP_REST_Request $request  Request.
 * @return mixed The response, unchanged.
 */
function skyphusion_ai_typed_token_check_start( $response, $server, $request ) {
	// The same method and route test that WordPress uses for its check.
	if ( in_array( $request->get_method(), array( 'POST', 'PUT' ), true )
		&& preg_match( '@^/wp/v2/settings$@i', $request->get_route() )
	) {
		skyphusion_ai_typed_token_check( true );
	}
	return $response;
}

/**
 * End of the typed token check.
 *
 * @param mixed $response Response of the request.
 * @return mixed The response, unchanged.
 */
function skyphusion_ai_typed_token_check_end( $response ) {
	skyphusion_ai_typed_token_check( false );
	return $response;
}
add_filter( 'rest_post_dispatch', 'skyphusion_ai_typed_token_check_start', 9, 3 );
add_filter( 'rest_post_dispatch', 'skyphusion_ai_typed_token_check_end', 11 );

class Cloudflare_AI_Provider_Availability implements ProviderAvailabilityInterface, WithRequestAuthenticationInterface {

	use WithRequestAuthenticationTrait;

	public function isConfigured(): bool {
		$key = '';
		if ( $this->requestAuthentication instanceof ApiKeyRequestAuthentication ) {
			$key = $this->requestAuthentication->getApiKey();
		}
		// A token that the owner typed on Connectors is tested as it is.
		if ( ! skyphusion_ai_typed_token_check() ) {
			$key = skyphusion_ai_provider_token( $key );
		}
		$account = '';
		if ( function_exists( 'skyphusion_ai_settings' ) ) {
			$settings = skyphusion_ai_settings();
			$account  = $settings['account_id'];
		}
		$credentials = skyphusion_ai_provider_resolve_credentials( $key, $account );
		return $credentials['account_id'] !== '' && $credentials['token'] !== '';
	}
}

class Cloudflare_AI_Model_Directory implements ModelMetadataDirectoryInterface {

	public function listModelMetadata(): array {
		$models = array();
		foreach ( skyphusion_ai_model_directory_rows() as $entry ) {
			if ( $entry['kind'] === 'speech' && ! class_exists( 'Cloudflare_AI_Speech_Model', false ) ) {
				continue;
			}
			$models[] = skyphusion_ai_provider_model_metadata( $entry );
		}
		return $models;
	}

	public function hasModelMetadata( string $modelId ): bool {
		return $this->find( $modelId ) !== null;
	}

	public function getModelMetadata( string $modelId ): ModelMetadata {
		$entry = $this->find( $modelId );
		if ( $entry === null ) {
			throw new InvalidArgumentException( esc_html__( 'That Cloudflare model is not in the catalog.', 'skyphusion-ai' ) );
		}
		return skyphusion_ai_provider_model_metadata( $entry );
	}

	private function find( string $modelId ): ?array {
		$entry = skyphusion_ai_model_resolved_entry( $modelId );
		if ( $entry === null ) {
			return null;
		}
		if ( $entry['kind'] === 'speech' && ! class_exists( 'Cloudflare_AI_Speech_Model', false ) ) {
			return null;
		}
		return $entry;
	}
}

function skyphusion_ai_provider_model_metadata( array $entry ): ModelMetadata {
	$capabilities = array();
	$options      = array();
	if ( $entry['kind'] === 'text' ) {
		$capabilities[] = CapabilityEnum::textGeneration();
		$capabilities[] = CapabilityEnum::chatHistory();
		$modalities     = array( array( ModalityEnum::text() ) );
		if ( $entry['vision'] ) {
			$modalities[] = array( ModalityEnum::image() );
			$modalities[] = array( ModalityEnum::text(), ModalityEnum::image() );
		}
		$options[] = new SupportedOption( OptionEnum::inputModalities(), $modalities );
		$options[] = new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) );
		foreach ( array( 'systemInstruction', 'maxTokens', 'temperature', 'topP', 'topK', 'candidateCount', 'stopSequences', 'presencePenalty', 'frequencyPenalty' ) as $option ) {
			$options[] = new SupportedOption( OptionEnum::{$option}() );
		}
		if ( $entry['tools'] ) {
			$options[] = new SupportedOption( OptionEnum::functionDeclarations() );
		}
		if ( $entry['json'] ) {
			$options[] = new SupportedOption( OptionEnum::outputMimeType() );
			$options[] = new SupportedOption( OptionEnum::outputSchema() );
		}
	} elseif ( $entry['kind'] === 'image' ) {
		$capabilities[] = CapabilityEnum::imageGeneration();
		$options[]      = new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) );
		$options[]      = new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::image() ) ) );
	} else {
		$capabilities[] = CapabilityEnum::speechGeneration();
		$options[]      = new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) );
		$options[]      = new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::audio() ) ) );
		$options[]      = new SupportedOption( OptionEnum::outputSpeechVoice() );
	}

	return new ModelMetadata( $entry['id'], $entry['name'], $capabilities, $options );
}

/**
 * POST a JSON body. The bearer is the token half of the Connectors key.
 *
 * A caller outside this plugin can pass an address. Only two addresses are
 * accepted: the current chat route of this site, which takes its gateway
 * headers, and an address under https://api.cloudflare.com/client/v4/accounts/,
 * which is a direct call. Any other address returns a WP_Error and nothing is
 * sent.
 *
 * @param AbstractApiBasedModel $model   Model.
 * @param array|string          $route   Route from skyphusion_ai_provider_route(), or an address.
 * @param array                 $payload Request body.
 * @return array{status: int, data: array<string, mixed>|null, body: string, content_type: string}|WP_Error
 */
function skyphusion_ai_provider_post( AbstractApiBasedModel $model, $route, array $payload ) {
	$url = is_array( $route ) ? (string) $route['url'] : (string) $route;
	if ( $url === '' ) {
		throw new RuntimeException( esc_html__( 'Add the Cloudflare account ID before using Workers AI.', 'skyphusion-ai' ) );
	}
	$skyphusion_ai_cheap         = skyphusion_ai_neuron_cheap_request( $url, $payload );
	$url                         = $skyphusion_ai_cheap[0];
	$payload                     = $skyphusion_ai_cheap[1];
	$skyphusion_ai_neuron_closed = skyphusion_ai_neuron_closed_message( $url, $payload );
	if ( '' !== $skyphusion_ai_neuron_closed ) {
		throw new RuntimeException( esc_html( $skyphusion_ai_neuron_closed ) );
	}
	$credentials = skyphusion_ai_provider_request_account( $model );
	if ( $credentials['token'] === '' || $credentials['account_id'] === '' ) {
		throw new RuntimeException( esc_html__( 'Cloudflare Workers AI is not connected. Add the account ID and the API token on Connectors.', 'skyphusion-ai' ) );
	}

	$route = skyphusion_ai_provider_post_route( $route, $credentials['account_id'], skyphusion_ai_provider_gateway_from_settings() );
	if ( is_wp_error( $route ) ) {
		return $route;
	}
	// The cheaper model at the cap changes the model in a run address.
	$route['url'] = $url;
	$payload      = skyphusion_ai_gateway_apply_route( $payload, $route );
	$request      = new Request(
		HttpMethodEnum::post(),
		$url,
		skyphusion_ai_gateway_transport_headers( $route, $credentials['token'] ),
		$payload
	);
	// A redirect is an error. The clone keeps the timeout and does not change the object of the caller.
	$options = $model->getRequestOptions();
	$options = null === $options ? new RequestOptions() : clone $options;
	$options->setMaxRedirects( 0 );
	$response = $model->getHttpTransporter()->send( $request, $options );
	$data     = skyphusion_ai_neuron_note( $response->getData() );
	if ( ! $response->isSuccessful() ) {
		if ( function_exists( 'skyphusion_ai_gateway_note' ) ) {
			$skyphusion_ai_gateway_feature = 'text';
			if ( isset( $GLOBALS['skyphusion_ai_neuron_call']['feature'] ) ) {
				$skyphusion_ai_gateway_feature = (string) $GLOBALS['skyphusion_ai_neuron_call']['feature'];
			}
			skyphusion_ai_gateway_note(
				$route,
				$skyphusion_ai_gateway_feature,
				array(
					'response' => array( 'code' => $response->getStatusCode() ),
					'body'     => (string) $response->getBody(),
				)
			);
		}
		throw new RuntimeException( esc_html( skyphusion_ai_provider_error_message( $response->getStatusCode(), $data ) ) );
	}
	$type = $response->getHeaderAsString( 'Content-Type' );
	return array(
		'status'       => $response->getStatusCode(),
		'data'         => $data,
		'body'         => (string) $response->getBody(),
		'content_type' => $type === null ? '' : $type,
	);
}

function skyphusion_ai_provider_gateway_from_settings() {
	if ( ! function_exists( 'skyphusion_ai_settings' ) ) {
		return '';
	}
	return skyphusion_ai_settings()['gateway_id'];
}

function skyphusion_ai_provider_account_from_settings() {
	if ( ! function_exists( 'skyphusion_ai_settings' ) ) {
		return '';
	}
	return skyphusion_ai_settings()['account_id'];
}

/**
 * Account id and token for one model call.
 *
 * The token is CLOUDFLARE_API_KEY, then the key of the model. For the account,
 * the key prefix wins, then the saved account id, then CLOUDFLARE_ACCOUNT_ID.
 * A missing authenticator is an empty key, not an exception for the caller.
 *
 * @return array{account_id: string, token: string}
 */
function skyphusion_ai_provider_request_account( AbstractApiBasedModel $model ) {
	$key = '';
	try {
		$auth = $model->getRequestAuthentication();
		if ( $auth instanceof ApiKeyRequestAuthentication ) {
			$key = $auth->getApiKey();
		}
	} catch ( RuntimeException $e ) {
		$key = '';
	}
	return skyphusion_ai_provider_resolve_credentials( skyphusion_ai_provider_token( $key ), skyphusion_ai_provider_account_from_settings() );
}

class Cloudflare_AI_Text_Model extends AbstractApiBasedModel implements TextGenerationModelInterface {

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$entry  = skyphusion_ai_provider_catalog_entry( $this->metadata()->getId() );
		$config = $this->getConfig();
		$spec   = array(
			'model'             => $this->metadata()->getId(),
			'system'            => $config->getSystemInstruction(),
			'messages'          => skyphusion_ai_provider_prompt_messages( $prompt ),
			'temperature'       => $config->getTemperature(),
			'max_tokens'        => $config->getMaxTokens(),
			'top_p'             => $config->getTopP(),
			'top_k'             => $config->getTopK(),
			'frequency_penalty' => $config->getFrequencyPenalty(),
			'presence_penalty'  => $config->getPresencePenalty(),
			'n'                 => $config->getCandidateCount(),
			'stop'              => $config->getStopSequences(),
		);
		$mime   = $config->getOutputMimeType();
		if ( $entry && $entry['json'] && $mime === 'application/json' ) {
			$spec['json']   = true;
			$spec['schema'] = $config->getOutputSchema();
		}
		if ( $entry && $entry['tools'] ) {
			$declarations = $config->getFunctionDeclarations();
			if ( is_array( $declarations ) ) {
				$tools = array();
				foreach ( $declarations as $declaration ) {
					$tools[] = array(
						'name'        => $declaration->getName(),
						'description' => $declaration->getDescription(),
						'parameters'  => $declaration->getParameters(),
					);
				}
				$spec['tools'] = $tools;
			}
		}

		$account = skyphusion_ai_provider_request_account( $this );
		$route   = skyphusion_ai_provider_route( 'chat', $account['account_id'], skyphusion_ai_provider_gateway_from_settings() );
		$posted  = skyphusion_ai_provider_post( $this, $route, skyphusion_ai_provider_chat_body( $spec ) );
		$parsed  = skyphusion_ai_provider_read_text( $posted['data'] );
		if ( ! $parsed['candidates'] ) {
			throw new RuntimeException( esc_html__( 'Cloudflare returned no text.', 'skyphusion-ai' ) );
		}

		$candidates = array();
		foreach ( $parsed['candidates'] as $candidate ) {
			$parts = array();
			if ( $candidate['text'] !== '' ) {
				$parts[] = new MessagePart( $candidate['text'] );
			}
			foreach ( $candidate['tool_calls'] as $call ) {
				$id      = $call['id'] !== '' ? $call['id'] : null;
				$name    = $call['name'] !== '' ? $call['name'] : null;
				$parts[] = new MessagePart( new FunctionCall( $id, $name, $call['arguments'] ) );
			}
			if ( ! $parts ) {
				$parts[] = new MessagePart( '' );
			}
			$finish = FinishReasonEnum::stop();
			if ( $candidate['finish'] === 'length' ) {
				$finish = FinishReasonEnum::length();
			} elseif ( $candidate['finish'] === 'content_filter' ) {
				$finish = FinishReasonEnum::contentFilter();
			} elseif ( $candidate['finish'] === 'tool_calls' ) {
				$finish = FinishReasonEnum::toolCalls();
			} elseif ( $candidate['finish'] === 'error' ) {
				$finish = FinishReasonEnum::error();
			}
			$candidates[] = new Candidate( new Message( MessageRoleEnum::model(), $parts ), $finish );
		}

		$usage = $parsed['usage'];
		return new GenerativeAiResult(
			$parsed['id'] !== '' ? $parsed['id'] : 'cloudflare',
			$candidates,
			new TokenUsage( $usage['prompt'], $usage['completion'], $usage['total'] ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}

class Cloudflare_AI_Image_Model extends AbstractApiBasedModel implements ImageGenerationModelInterface {

	public function generateImageResult( array $prompt ): GenerativeAiResult {
		$text = skyphusion_ai_provider_prompt_text( $prompt );
		if ( $text === '' ) {
			throw new InvalidArgumentException( esc_html__( 'Image generation needs a text prompt.', 'skyphusion-ai' ) );
		}
		$account = skyphusion_ai_provider_request_account( $this );
		$route   = skyphusion_ai_provider_route(
			'run',
			$account['account_id'],
			skyphusion_ai_provider_gateway_from_settings(),
			$this->metadata()->getId()
		);
		$posted  = skyphusion_ai_provider_post( $this, $route, array( 'prompt' => $text ) );
		$image   = skyphusion_ai_provider_read_image( $posted['data'] );
		if ( $image === '' ) {
			throw new RuntimeException( esc_html__( 'Cloudflare returned no image.', 'skyphusion-ai' ) );
		}
		$file = new File( 'data:image/jpeg;base64,' . $image );
		return new GenerativeAiResult(
			'cloudflare',
			array(
				new Candidate(
					new Message( MessageRoleEnum::model(), array( new MessagePart( $file ) ) ),
					FinishReasonEnum::stop()
				),
			),
			new TokenUsage( 0, 0, 0 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}

/**
 * @param list<Message> $prompt
 * @return array<int, array<string, mixed>>
 */
function skyphusion_ai_provider_prompt_messages( array $prompt ) {
	$messages = array();
	foreach ( $prompt as $message ) {
		$role           = $message->getRole()->isModel() ? 'assistant' : 'user';
		$text           = array();
		$images         = array();
		$tool_calls     = array();
		$tool_responses = array();
		foreach ( $message->getParts() as $part ) {
			if ( $part->getType()->isText() ) {
				$text[] = (string) $part->getText();
			} elseif ( $part->getType()->isFile() ) {
				$file = $part->getFile();
				if ( $file !== null && $file->isImage() ) {
					$url = $file->getDataUri();
					if ( $url === null || $url === '' ) {
						$url = $file->getUrl();
					}
					if ( is_string( $url ) && $url !== '' ) {
						$images[] = $url;
					}
				}
			} elseif ( $part->getType()->isFunctionCall() ) {
				$call = $part->getFunctionCall();
				if ( $call !== null ) {
					$tool_calls[] = array(
						'id'        => (string) $call->getId(),
						'name'      => (string) $call->getName(),
						'arguments' => $call->getArgs(),
					);
				}
			} elseif ( $part->getType()->isFunctionResponse() ) {
				$response = $part->getFunctionResponse();
				if ( $response !== null ) {
					$tool_responses[] = array(
						'role'         => 'tool',
						'tool_call_id' => (string) $response->getId(),
						'content'      => $response->getResponse(),
					);
				}
			}
		}
		if ( $tool_responses && ! $text && ! $images && ! $tool_calls ) {
			foreach ( $tool_responses as $tool_response ) {
				$messages[] = $tool_response;
			}
			continue;
		}
		$messages[] = array(
			'role'       => $role,
			'text'       => trim( implode( "\n", $text ) ),
			'images'     => $images,
			'tool_calls' => $tool_calls,
		);
		foreach ( $tool_responses as $tool_response ) {
			$messages[] = $tool_response;
		}
	}
	return $messages;
}

/**
 * @param list<Message> $prompt
 */
function skyphusion_ai_provider_prompt_text( array $prompt ) {
	$chunks = array();
	foreach ( skyphusion_ai_provider_prompt_messages( $prompt ) as $message ) {
		if ( isset( $message['text'] ) && $message['text'] !== '' ) {
			$chunks[] = $message['text'];
		}
	}
	return trim( implode( "\n", $chunks ) );
}

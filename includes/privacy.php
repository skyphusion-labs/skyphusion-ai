<?php
/**
 * Suggested privacy policy text for a site that deployed the assistant Worker.
 *
 * The text is added only while a Worker address is saved. WordPress compares
 * the suggested text with the last one that the owner saw, so a deploy, a
 * removal or a changed gateway choice on a new deploy shows its own notice.
 * The gateway sentences come from the saved deploy record, not from the
 * settings, because a changed setting does not change a live Worker.
 *
 * The text states what the code in worker/index.js and
 * assets/js/assistant-edge.js does. Change them together.
 *
 * @package skyphusion-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The suggested text. Empty while no Worker address is saved.
 *
 * A paragraph with the privacy-policy-tutorial class is for the owner only.
 * WordPress leaves it out when the owner copies the text.
 *
 * @return string
 */
function skyphusion_ai_privacy_text() {
	if ( '' === skyphusion_ai_worker_url() ) {
		return '';
	}
	$saved = skyphusion_ai_worker_saved();

	$notes = array(
		esc_html__( 'This is suggested text. Check it and edit it before you publish it. It covers the assistant Worker only.', 'skyphusion-ai' ),
		esc_html__( 'It describes the Worker that this version of the plugin deploys. If the settings screen says that the live Worker is behind, deploy the Worker again first.', 'skyphusion-ai' ),
		esc_html__( 'Add what applies to your site. For example, say how long you keep logs in Cloudflare, and say if you turned on Worker logs.', 'skyphusion-ai' ),
	);

	$text = array(
		esc_html__( 'This site has an assistant that answers questions. It runs on a Cloudflare Worker in the Cloudflare account of the site owner.', 'skyphusion-ai' ),
		esc_html__( 'When you ask a question, the assistant script sends it from your browser directly to the Worker, with up to 20 earlier questions and answers from the page. Cloudflare receives your IP address and the usual data that a browser sends, such as the browser type and the address of this site.', 'skyphusion-ai' ),
		esc_html__( 'If that script does not run, your question does not leave your browser.', 'skyphusion-ai' ),
		esc_html__( 'The Worker uses your question to find matching pages. It sends the question, the page titles and earlier questions and answers to an AI model through Cloudflare. For a long chat, it can also ask the model for a short summary of the earlier turns.', 'skyphusion-ai' ),
		sprintf(
			/* translators: %d: number of seconds that the rate limit counter covers. */
			esc_html__( 'To limit the number of requests, the Worker reads your IP address when you ask a question. For an IPv6 address, it keeps the first 64 bits only. It gives that value to Cloudflare Workers rate limiting, in the account of the site owner, as the key of a counter. The counter covers %d seconds.', 'skyphusion-ai' ),
			(int) SKYPHUSION_AI_WORKER_RATE_PERIOD
		),
		esc_html__( 'The Worker code does not write your IP address to storage or to a log. It does not send the address to this website, to the AI model, to AI Gateway tags or to Skyphusion, the author of the plugin. This does not describe what Cloudflare records.', 'skyphusion-ai' ),
		esc_html__( 'The Worker code does not store your question or the answer. This website does not save a chat that the assistant script sends to the Worker. The script keeps the chat on the page only. It does not save the chat in cookies or in browser storage.', 'skyphusion-ai' ),
		esc_html__( 'The plugin does not turn on Cloudflare Worker logs. If the site owner turns them on, that is a separate choice that the plugin does not control.', 'skyphusion-ai' ),
	);

	if ( isset( $saved['gateway_id'] ) && '' !== (string) $saved['gateway_id'] ) {
		$text[] = esc_html__( 'The calls to the AI model go through Cloudflare AI Gateway, in the account of the site owner. Each call carries tags: the address of this site, the feature, the model and the tool. The user tag is empty.', 'skyphusion-ai' );

		if ( isset( $saved['gateway_collect'] ) && 'true' === (string) $saved['gateway_collect'] ) {
			$text[] = esc_html__( 'Log collection is on for this Worker. AI Gateway can keep your question, earlier questions and answers, and the new answer in a log in the account of the site owner. The Worker asks AI Gateway not to log the call that prepares your question for the page search.', 'skyphusion-ai' );
		} else {
			$text[] = esc_html__( 'The Worker asks AI Gateway not to collect a log of these calls.', 'skyphusion-ai' );
		}
		// A log choice does not stop a billing entry or a Logpush job.
		$text[] = esc_html__( 'For some paid calls, Cloudflare can still keep a log entry when the Worker asked for none. That entry does not hold your question or the answer.', 'skyphusion-ai' );
		$text[] = esc_html__( 'The site owner can also set Cloudflare to export AI Gateway logs. The export can hold your question, earlier questions and answers in an encrypted copy that the site owner can open, also for calls that the Worker asked AI Gateway not to log.', 'skyphusion-ai' );

		$cache = isset( $saved['gateway_cache'] ) ? (string) $saved['gateway_cache'] : '';
		if ( '3600' === $cache ) {
			$text[] = esc_html__( 'AI Gateway can keep a copy of a response for one hour, and use it again for the same request.', 'skyphusion-ai' );
		} elseif ( 'skip' === $cache ) {
			$text[] = esc_html__( 'The Worker asks AI Gateway not to use its cache.', 'skyphusion-ai' );
		} else {
			$text[] = esc_html__( 'The cache settings of the gateway apply. The gateway can keep a copy of a response.', 'skyphusion-ai' );
		}

		if ( isset( $saved['gateway_route'] ) && '' !== (string) $saved['gateway_route'] ) {
			$text[] = esc_html__( 'A route that the site owner set in Cloudflare chooses the model. That route can send your question to another AI provider.', 'skyphusion-ai' );
		}

		$notes[] = esc_html__( 'This text does not cover the model calls that this website makes itself. With a gateway id, chat calls go to the host of Cloudflare AI Gateway. Embedding, text tool, image and speech calls go to api.cloudflare.com and name the gateway.', 'skyphusion-ai' );
		$notes[] = esc_html__( 'Check the log and cache settings of your gateway in the Cloudflare dashboard.', 'skyphusion-ai' );
		$notes[] = esc_html__( 'Check if your gateway has a Logpush job. It exports the encrypted requests and responses, also when log collection is off. With no Logpush job, you can remove the sentences about the export.', 'skyphusion-ai' );
	}

	$text[] = esc_html__( 'If you are signed in and use member search, this website sends your search words to the same Worker.', 'skyphusion-ai' );

	$html = '';
	foreach ( $notes as $note ) {
		$html .= '<p class="privacy-policy-tutorial">' . $note . '</p>';
	}
	foreach ( $text as $paragraph ) {
		$html .= '<p>' . $paragraph . '</p>';
	}
	return $html;
}

/**
 * Give the text to the WordPress privacy policy guide.
 *
 * The hook is admin_init. WordPress compares the texts later in the same hook,
 * at priority 100.
 *
 * @return void
 */
function skyphusion_ai_privacy_register() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	$text = skyphusion_ai_privacy_text();
	if ( '' === $text ) {
		return;
	}
	wp_add_privacy_policy_content( 'Skyphusion AI for Cloudflare', $text );
}

add_action( 'admin_init', 'skyphusion_ai_privacy_register' );

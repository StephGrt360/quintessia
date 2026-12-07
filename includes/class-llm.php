<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Appel aux API de modèles de langage (Anthropic par défaut, OpenAI, Mistral).
 * Journalise les tokens réellement consommés.
 */
class QUINTESSIA_LLM {

	public static function prices() {
		$o = QUINTESSIA_Settings::get();
		return array( 'in' => (float) $o['price_in'], 'out' => (float) $o['price_out'] );
	}

	public static function available() {
		$p = QUINTESSIA_Settings::get( 'provider' );
		return (bool) QUINTESSIA_Settings::get( $p . '_key' );
	}

	public static function test() {
		if ( ! self::available() ) {
			return array( 'ok' => false, 'message' => 'Clé API absente pour ' . QUINTESSIA_Settings::get( 'provider' ) . '.' );
		}
		$r = self::complete( 'Réponds uniquement par le mot OK.', 'Test', 'Test de connexion', 20, false );
		return is_wp_error( $r ) ? array( 'ok' => false, 'message' => $r->get_error_message() ) : array( 'ok' => true, 'message' => QUINTESSIA_Settings::get( 'provider' ) . ' / ' . QUINTESSIA_Settings::get( QUINTESSIA_Settings::get( 'provider' ) . '_model' ) . ' répond.' );
	}

	/**
	 * @param string $label Libellé de l'étape pour le journal des coûts.
	 * @return string|WP_Error
	 */
	public static function complete( $system, $user, $label = 'Rédaction', $max_tokens = 4000, $json = true ) {
		$provider = QUINTESSIA_Settings::get( 'provider' );
		$key      = QUINTESSIA_Settings::get( $provider . '_key' );
		$model    = QUINTESSIA_Settings::get( $provider . '_model' );
		if ( ! $key ) {
			return new WP_Error( 'quintessia-no-llm-key', 'Clé API absente pour le fournisseur « ' . $provider . ' ».' );
		}

		if ( 'anthropic' === $provider ) {
			$url     = 'https://api.anthropic.com/v1/messages';
			$headers = array( 'x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' );
			$payload = array(
				'model'       => $model,
				'max_tokens'  => $max_tokens,
				'system'      => $system,
				'messages'    => array( array( 'role' => 'user', 'content' => $user ) ),
			);
		} else {
			$url     = ( 'mistral' === $provider ) ? 'https://api.mistral.ai/v1/chat/completions' : 'https://api.openai.com/v1/chat/completions';
			$headers = array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' );
			$payload = array(
				'model'       => $model,
				'temperature' => 0.2,
				'max_tokens'  => $max_tokens,
				'messages'    => array(
					array( 'role' => 'system', 'content' => $system ),
					array( 'role' => 'user', 'content' => $user ),
				),
			);
			if ( $json ) {
				$payload['response_format'] = array( 'type' => 'json_object' );
			}
		}

		$body = QUINTESSIA_Util::http_json( 'POST', $url, $headers, $payload, 300 );
		if ( is_wp_error( $body ) ) {
			return new WP_Error( $body->get_error_code(), ucfirst( $provider ) . ' : ' . $body->get_error_message() );
		}

		if ( 'anthropic' === $provider ) {
			$text = '';
			foreach ( (array) ( $body['content'] ?? array() ) as $block ) {
				if ( 'text' === ( $block['type'] ?? '' ) ) {
					$text .= $block['text'];
				}
			}
			$in  = (int) ( $body['usage']['input_tokens'] ?? 0 );
			$out = (int) ( $body['usage']['output_tokens'] ?? 0 );
			if ( 'max_tokens' === ( $body['stop_reason'] ?? '' ) ) {
				return new WP_Error( 'quintessia-llm-cut', 'Réponse coupée (limite de tokens atteinte) à l\'étape « ' . $label . ' ».' );
			}
		} else {
			$text = (string) ( $body['choices'][0]['message']['content'] ?? '' );
			$in   = (int) ( $body['usage']['prompt_tokens'] ?? 0 );
			$out  = (int) ( $body['usage']['completion_tokens'] ?? 0 );
		}
		QUINTESSIA_Costs::add( 'llm', $label . ' (' . $model . ')', array( 'input_tokens' => $in, 'output_tokens' => $out ) );

		if ( '' === trim( $text ) ) {
			return new WP_Error( 'quintessia-llm-empty', 'Réponse vide du moteur à l\'étape « ' . $label . ' ».' );
		}
		return $text;
	}

	/** Appel + extraction JSON. */
	public static function complete_json( $system, $user, $label, $max_tokens = 4000 ) {
		$text = self::complete( $system, $user, $label, $max_tokens, true );
		return is_wp_error( $text ) ? $text : self::parse_json( $text );
	}

	/**
	 * Extrait un objet JSON d'une réponse texte (tolère les balises ```json).
	 *
	 * @return array|WP_Error
	 */
	public static function parse_json( $text ) {
		$text  = trim( (string) $text );
		$text  = preg_replace( '/^```(?:json)?\s*|\s*```$/', '', $text );
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end ) {
			return new WP_Error( 'quintessia-json', 'Le moteur n\'a pas renvoyé de JSON exploitable.' );
		}
		$data = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'quintessia-json', 'JSON invalide : ' . json_last_error_msg() );
		}
		return $data;
	}
}

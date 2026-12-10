<?php
/**
 * Shared HTTP helpers for external integrations.
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base HTTP utilities for integration clients.
 */
class RWF_Integration_Http {
	/**
	 * Perform an HTTP request and decode JSON responses.
	 *
	 * Failures include `status` on the WP_Error data so WordPress REST does not
	 * default them to HTTP 500. Auth responses (401 and 403) keep that status.
	 * Timeouts use 504. Other network and upstream failures use 502.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url    Request URL.
	 * @param array<string, mixed> $args   wp_remote_request args.
	 * @return array{code: int, data: mixed, body: string}|WP_Error
	 */
	public static function request_json( $method, $url, $args = array() ) {
		$args = array_merge(
			array(
				'method'  => strtoupper( $method ),
				'timeout' => 30,
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
			),
			$args
		);

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$code = $response->get_error_code();
			if ( '' === $code ) {
				$code = 'http_request_failed';
			}

			return new WP_Error(
				$code,
				$response->get_error_message(),
				array(
					'status' => self::is_timeout_error( $response ) ? 504 : 502,
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = __( 'Integration request failed.', 'reactwoo-flow' );
			if ( is_array( $data ) && ! empty( $data['message'] ) ) {
				$message = (string) $data['message'];
			} elseif ( is_array( $data ) && ! empty( $data['errorMessages'][0] ) ) {
				$message = (string) $data['errorMessages'][0];
			}

			return new WP_Error(
				'rwf_integration_http_error',
				$message,
				array(
					'status'    => self::rest_status_for_upstream( $code ),
					'http_code' => $code,
					'body'      => $data,
				)
			);
		}

		return array(
			'code' => $code,
			'data' => $data,
			'body' => $body,
		);
	}

	/**
	 * REST status to expose for an upstream HTTP failure.
	 *
	 * @param int $code Upstream status code.
	 * @return int
	 */
	private static function rest_status_for_upstream( $code ) {
		$code = (int) $code;

		if ( 401 === $code || 403 === $code ) {
			return $code;
		}

		if ( 408 === $code || 504 === $code ) {
			return 504;
		}

		return 502;
	}

	/**
	 * Whether a transport error is a timeout.
	 *
	 * @param WP_Error $error Transport error from wp_remote_request.
	 * @return bool
	 */
	private static function is_timeout_error( WP_Error $error ) {
		$message = strtolower( $error->get_error_message() );

		return false !== strpos( $message, 'timed out' )
			|| false !== strpos( $message, 'timeout' )
			|| false !== strpos( $message, 'curl error 28' );
	}
}

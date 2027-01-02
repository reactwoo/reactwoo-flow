<?php
/**
 * PHPUnit bootstrap: minimal WordPress stubs for ReactWoo Flow unit tests.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/reactwoo-flow/' );
define( 'RWF_PLUGIN_DIR', dirname( __DIR__ ) . '/reactwoo-flow/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @var string */
		public $code;
		/** @var string */
		public $message;
		/** @var mixed */
		public $data;

		/**
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 * @param mixed  $data    Optional data.
		 */
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		/**
		 * @return mixed
		 */
		public function get_error_data() {
			return $this->data;
		}

		/**
		 * @return string
		 */
		public function get_error_code() {
			return $this->code;
		}

		/**
		 * @param string $code Optional error code.
		 * @return string
		 */
		public function get_error_message( $code = '' ) {
			unset( $code );
			return (string) $this->message;
		}
	}
}

if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		/** @var int */
		public $ID = 1;
		/** @var string */
		public $display_name = 'Test User';
	}
}

$GLOBALS['rwf_test_post_meta'] = array();
$GLOBALS['rwf_test_options']     = array();
$GLOBALS['rwf_test_caps']        = array();

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return $text;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return is_scalar( $str ) ? trim( (string) $str ) : '';
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return is_scalar( $str ) ? trim( (string) $str ) : '';
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		$key = strtolower( (string) $key );
		return preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $maybeint ) {
		return (int) abs( (float) $maybeint );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return trim( (string) $url );
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $string ) {
		return rtrim( (string) $string, '/\\' );
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		$store = $GLOBALS['rwf_test_post_meta'];
		if ( ! isset( $store[ $post_id ][ $key ] ) ) {
			return $single ? '' : array();
		}
		$value = $store[ $post_id ][ $key ];
		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value ) {
		$GLOBALS['rwf_test_post_meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		return array_key_exists( $option, $GLOBALS['rwf_test_options'] ) ? $GLOBALS['rwf_test_options'][ $option ] : $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value ) {
		$GLOBALS['rwf_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, $object_id = 0 ) {
		$key = (string) $capability;
		if ( $object_id ) {
			$key .= ':' . (int) $object_id;
		}
		return ! empty( $GLOBALS['rwf_test_caps'][ $key ] );
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		if ( isset( $GLOBALS['rwf_test_current_user'] ) && $GLOBALS['rwf_test_current_user'] instanceof WP_User ) {
			return $GLOBALS['rwf_test_current_user'];
		}
		return new WP_User();
	}
}

if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		return 'mysql' === $type ? '2026-06-07 12:00:00' : '2026-06-07T12:00:00+00:00';
	}
}

$GLOBALS['rwf_test_posts'] = array();

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$post = $GLOBALS['rwf_test_posts'][ $post_id ] ?? null;
		return is_array( $post ) ? (object) array_merge( array( 'ID' => (int) $post_id ), $post ) : $post;
	}
}

if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati() {
		return array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft', 'inherit' );
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return is_object( $post ) ? (string) $post->post_title : '';
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return strip_tags( (string) $text );
	}
}

if ( ! function_exists( 'get_post_time' ) ) {
	function get_post_time( $type, $gmt, $post ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return '2026-06-07T12:00:00+00:00';
	}
}

if ( ! function_exists( 'rwf_test_query_meta_ids' ) ) {
	/**
	 * @param array<int, array<string, mixed>> $meta_query Meta query clauses.
	 * @return int[]
	 */
	function rwf_test_query_meta_ids( $meta_query ) {
		$store = isset( $GLOBALS['rwf_test_post_meta'] ) ? $GLOBALS['rwf_test_post_meta'] : array();
		$ids   = array();

		foreach ( $store as $post_id => $meta ) {
			$match = true;
			foreach ( $meta_query as $clause ) {
				if ( ! is_array( $clause ) || empty( $clause['key'] ) ) {
					continue;
				}
				$key   = (string) $clause['key'];
				$value = isset( $clause['value'] ) ? (string) $clause['value'] : '';
				if ( ! isset( $meta[ $key ] ) || (string) $meta[ $key ] !== $value ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				$ids[] = (int) $post_id;
			}
		}

		return $ids;
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		/** @var int[] */
		public $posts = array();

		/**
		 * @param array<string, mixed> $args Query args.
		 */
		public function __construct( $args = array() ) {
			if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
				$this->posts = rwf_test_query_meta_ids( $args['meta_query'] );
			}
		}
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	/**
	 * @param array<string, mixed> $postarr Post data.
	 * @return int|WP_Error
	 */
	function wp_insert_post( $postarr, $wp_error = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( ! empty( $GLOBALS['rwf_test_insert_fail'] ) ) {
			return new WP_Error( 'db_insert_error', 'Insert failed.' );
		}
		$GLOBALS['rwf_test_next_post_id'] = isset( $GLOBALS['rwf_test_next_post_id'] ) ? $GLOBALS['rwf_test_next_post_id'] + 1 : 1000;
		$id = $GLOBALS['rwf_test_next_post_id'];
		$GLOBALS['rwf_test_posts'][ $id ]     = $postarr;
		$GLOBALS['rwf_test_post_meta'][ $id ] = isset( $GLOBALS['rwf_test_post_meta'][ $id ] ) ? $GLOBALS['rwf_test_post_meta'][ $id ] : array();
		return $id;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( array_key_exists( $option, $GLOBALS['rwf_test_options'] ) ) {
			return false;
		}
		$GLOBALS['rwf_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		unset( $GLOBALS['rwf_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_actions'][] = array( $hook, $args );
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = array() ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_mail'][] = array( $to, $subject, $message, $headers );
		return true;
	}
}

foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $rwf_const => $rwf_val ) {
	if ( ! defined( $rwf_const ) ) {
		define( $rwf_const, $rwf_val );
	}
}
$GLOBALS['rwf_test_filters'] = array();
$GLOBALS['rwf_test_users']   = array();
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( isset( $GLOBALS['rwf_test_filters'][ $hook ] ) ) {
			return call_user_func_array( $GLOBALS['rwf_test_filters'][ $hook ], array_merge( array( $value ), $args ) );
		}
		return $value;
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		foreach ( $GLOBALS['rwf_test_users'] as $user ) {
			if ( 'email' === $field && strtolower( $user->user_email ) === strtolower( $value ) ) {
				return $user;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return 'https://reactwoo.example' . $path;
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '', $url2 = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( null !== $url2 ) {
			$args = array( $args => $url );
			$url  = $url2;
		}
		return $url . '?' . http_build_query( $args );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

$GLOBALS['rwf_test_http_requests'] = array();
$GLOBALS['rwf_test_http_handler']  = null;

if ( ! function_exists( 'wp_remote_request' ) ) {
	/**
	 * @param string               $url  Request URL.
	 * @param array<string, mixed> $args Request arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	function wp_remote_request( $url, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_http_requests'][] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( isset( $GLOBALS['rwf_test_http_handler'] ) && is_callable( $GLOBALS['rwf_test_http_handler'] ) ) {
			return call_user_func( $GLOBALS['rwf_test_http_handler'], $url, $args );
		}

		return new WP_Error( 'http_request_failed', 'No HTTP handler configured.' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * @param array<string, mixed>|WP_Error $response HTTP response.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $response ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return ( is_array( $response ) && isset( $response['response']['code'] ) ) ? (int) $response['response']['code'] : 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	/**
	 * @param array<string, mixed>|WP_Error $response HTTP response.
	 * @return string
	 */
	function wp_remote_retrieve_body( $response ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		return ( is_array( $response ) && isset( $response['body'] ) ) ? (string) $response['body'] : '';
	}
}

$base = dirname( __DIR__ ) . '/reactwoo-flow/includes/';
require_once $base . 'class-rwf-capabilities.php';
require_once $base . 'class-rwf-cpt.php';
require_once $base . 'class-rwf-settings.php';
require_once $base . 'class-rwf-agent.php';
require_once $base . 'providers/interface-rwf-provider.php';
require_once $base . 'providers/class-rwf-provider-openai.php';
require_once $base . 'providers/class-rwf-provider-anthropic.php';
require_once $base . 'providers/class-rwf-provider-cursor-mcp.php';
require_once $base . 'class-rwf-automation.php';
require_once $base . 'class-rwf-ai.php';
require_once $base . 'class-rwf-handoff-markdown.php';
require_once $base . 'class-rwf-rest.php';
require_once $base . 'integrations/class-rwf-integration-http.php';
require_once $base . 'integrations/class-rwf-integration-jira.php';
require_once $base . 'integrations/class-rwf-integration-github.php';
require_once $base . 'integrations/class-rwf-integration-confluence.php';
require_once $base . 'integrations/class-rwf-integration-cursor-mcp.php';
require_once $base . 'class-rwf-integrations.php';
require_once $base . 'class-rwf-intake.php';
require_once $base . 'class-rwf-email-intake.php';
require_once $base . 'class-rwf-incident-queue.php';

/* Transient and HTTP POST stubs for intake spam protection (RG-114). */
if ( ! isset( $GLOBALS['rwf_test_transients'] ) ) {
	$GLOBALS['rwf_test_transients'] = array();
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $transient ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		if ( ! isset( $GLOBALS['rwf_test_transients'][ $transient ] ) ) {
			return false;
		}
		$entry = $GLOBALS['rwf_test_transients'][ $transient ];
		if ( $entry['expires'] > 0 && $entry['expires'] <= time() ) {
			unset( $GLOBALS['rwf_test_transients'][ $transient ] );
			return false;
		}
		return $entry['value'];
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $transient, $value, $expiration = 0 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$GLOBALS['rwf_test_transients'][ $transient ] = array(
			'value'   => $value,
			'expires' => $expiration > 0 ? time() + (int) $expiration : 0,
		);
		$GLOBALS['rwf_test_transient_ttls'][ $transient ] = (int) $expiration;
		return true;
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$args['method'] = 'POST';
		return wp_remote_request( $url, $args );
	}
}

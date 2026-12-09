<?php
/**
 * Email fallback (ReactWoo Connect P2-06).
 *
 * Support emails become Flow items, but an email is never acted on until
 * its sender is verified: anyone can put any address in From. A message
 * from a known customer gets a confirmation email sent to the address on
 * their account (only the real owner of that mailbox can confirm it); any
 * other message waits for an operator to verify it in Flow.
 *
 * Messages arrive by one of two transports, both off by default:
 * - WP-CLI: `wp rwf email-ingest` reads one raw message from STDIN, for a
 *   cPanel "pipe to a program" forwarder.
 * - IMAP: every five minutes, when the PHP imap extension is present and
 *   RWF_EMAIL_IMAP_MAILBOX, RWF_EMAIL_IMAP_USER and RWF_EMAIL_IMAP_PASSWORD
 *   are defined in wp-config.php (never stored in the database).
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses support emails and files them as unverified Flow items.
 */
class RWF_Email_Intake {
	const POLL_HOOK     = 'rwf_email_poll';
	const POLL_STATUS   = 'rwf_email_poll_status';
	const MAX_BYTES     = 2097152;
	const MAX_PER_POLL  = 20;
	const CONFIRM_DAYS  = 7;
	const CONFIRM_LIMIT = 5;
	const SKIPPED       = 'rwf_email_skipped';
	const SKIPPED_KEEP  = 50;

	/** Statuses a held item may still move to: talk, close, discard. */
	const HELD_ALLOWED = array( 'needs_triage', 'awaiting_information', 'closed', 'duplicate', 'wont_fix' );

	/**
	 * Hook in.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll_imap' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_confirmation' ) );
		add_action( 'admin_post_rwf_verify_email_sender', array( __CLASS__, 'handle_operator_verify' ) );
		add_filter( 'rwf_status_transition_allowed', array( __CLASS__, 'filter_transition' ), 10, 4 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'rwf email-ingest', array( __CLASS__, 'cli_ingest' ) );
		}
	}

	/* --------------------------------------------------------------------
	 * Ingest
	 * ------------------------------------------------------------------ */

	/**
	 * File one raw RFC 822 message.
	 *
	 * @param string $raw       Raw message.
	 * @param string $transport cli or imap (recorded on the item).
	 * @return array{status:string,item_id?:int,reason?:string}
	 */
	public static function ingest( $raw, $transport = 'cli' ) {
		$raw = (string) $raw;
		if ( '' === trim( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			return array( 'status' => 'skipped', 'reason' => 'empty_or_too_large' );
		}

		$mail = self::parse( $raw );
		if ( '' === $mail['from_email'] || ! is_email( $mail['from_email'] ) ) {
			return self::skip( $mail, 'no_sender' );
		}
		if ( self::is_automated( $mail ) ) {
			return self::skip( $mail, 'automated' );
		}
		if ( strtolower( $mail['from_email'] ) === strtolower( self::sender_address() ) ) {
			return self::skip( $mail, 'own_address' );
		}

		$dedupe = self::dedupe_key( $mail );
		$found  = RWF_Intake::find_by_dedupe_key( $dedupe );
		if ( $found ) {
			return array( 'status' => 'duplicate', 'item_id' => $found );
		}

		$sender = self::resolve_sender( $mail['from_email'] );
		$site   = self::pick_site( $sender['sites'], $mail['subject'] . "\n" . $mail['body'] );
		$body   = self::strip_quoted( $mail['body'] );
		$body   = '' === trim( $body ) ? '(The email had no text.)' : $body;
		$footer = "\n\n— Received by email from " . ( '' !== $mail['from_name'] ? $mail['from_name'] . ' ' : '' ) . '<' . $mail['from_email'] . '>. Sender not verified yet.';
		$title  = '' !== $mail['subject'] ? $mail['subject'] : '(No subject)';

		$result = RWF_Intake::create_item(
			array(
				'title'            => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 200 ) : substr( $title, 0, 200 ),
				'description'      => ( function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 9000 ) : substr( $body, 0, 9000 ) ) . $footer,
				'source'           => 'support_email',
				'category'         => 'question',
				'customer_email'   => $mail['from_email'],
				'customer_user_id' => $sender['user_id'],
				'managed_site_id'  => $site ? (int) $site['id'] : 0,
				'site_url'         => $site ? (string) $site['url'] : '',
				'reporter'         => $mail['from_name'],
				'dedupe_key'       => $dedupe,
			)
		);
		if ( is_wp_error( $result ) ) {
			return array( 'status' => 'error', 'reason' => $result->get_error_code() );
		}
		if ( empty( $result['created'] ) ) {
			return array( 'status' => 'duplicate', 'item_id' => (int) $result['item_id'] );
		}

		$item_id = (int) $result['item_id'];
		RWF_CPT::update_meta( $item_id, 'email_from', $mail['from_email'] );
		RWF_CPT::update_meta( $item_id, 'email_message_id', substr( $mail['message_id'], 0, 500 ) );
		RWF_CPT::update_meta( $item_id, 'email_transport', 'imap' === $transport ? 'imap' : 'cli' );
		RWF_CPT::update_meta( $item_id, 'email_verification', $sender['user_id'] ? 'pending' : 'unmatched' );

		if ( $sender['user_id'] && '' !== $sender['account_email'] ) {
			self::send_confirmation( $item_id, $sender['account_email'], $title );
		}

		/**
		 * Fires after a support email is filed (still unverified).
		 *
		 * @param int   $item_id Item ID.
		 * @param array $mail    Parsed message.
		 * @param array $sender  Resolved sender.
		 */
		do_action( 'rwf_email_filed', $item_id, $mail, $sender );

		return array( 'status' => 'created', 'item_id' => $item_id );
	}

	/**
	 * Record a skipped message so an operator can see what was not filed.
	 *
	 * @param array  $mail   Parsed message.
	 * @param string $reason Reason code.
	 * @return array{status:string,reason:string}
	 */
	private static function skip( array $mail, $reason ) {
		$log   = (array) get_option( self::SKIPPED, array() );
		$log[] = array(
			'at'      => time(),
			'from'    => substr( (string) $mail['from_email'], 0, 200 ),
			'subject' => substr( (string) $mail['subject'], 0, 200 ),
			'reason'  => $reason,
		);
		update_option( self::SKIPPED, array_slice( $log, -self::SKIPPED_KEEP ), false );

		return array( 'status' => 'skipped', 'reason' => $reason );
	}

	/**
	 * Settings panel: whether the mailbox is being read, and what was skipped.
	 */
	public static function render_settings_panel() {
		$status  = (array) get_option( self::POLL_STATUS, array() );
		$skipped = array_reverse( (array) get_option( self::SKIPPED, array() ) );
		$reasons = array(
			'automated'          => __( 'Automatic reply, bounce or mailing list', 'reactwoo-flow' ),
			'own_address'        => __( 'Sent from Flow\'s own address', 'reactwoo-flow' ),
			'no_sender'          => __( 'No sender address', 'reactwoo-flow' ),
			'empty_or_too_large' => __( 'Empty or larger than 2 MB', 'reactwoo-flow' ),
		);

		echo '<div class="rwf-panel"><h2>' . esc_html__( 'Email intake', 'reactwoo-flow' ) . '</h2>';
		if ( ! self::imap_configured() ) {
			echo '<p>' . esc_html__( 'The mailbox is not being read. It needs the PHP imap extension and the three RWF_EMAIL_IMAP_ settings in wp-config.php.', 'reactwoo-flow' ) . '</p>';
		} elseif ( empty( $status['at'] ) ) {
			echo '<p>' . esc_html__( 'Set up. Waiting for the first check (every five minutes).', 'reactwoo-flow' ) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: time, 2: fetched, 3: created. */
					__( 'Last checked %1$s: %2$d fetched, %3$d filed.', 'reactwoo-flow' ),
					wp_date( 'j M Y H:i', (int) $status['at'] ),
					isset( $status['fetched'] ) ? (int) $status['fetched'] : 0,
					isset( $status['created'] ) ? (int) $status['created'] : 0
				)
			);
			if ( ! empty( $status['error'] ) ) {
				echo ' <strong>' . esc_html( 'connect_failed' === $status['error'] ? __( 'Could not sign in to the mailbox.', 'reactwoo-flow' ) : sprintf( /* translators: %s: error code. */ __( 'Error: %s', 'reactwoo-flow' ), $status['error'] ) ) . '</strong>';
			}
			echo '</p>';
		}
		if ( array() !== $skipped ) {
			echo '<h3>' . esc_html__( 'Recently skipped (not filed)', 'reactwoo-flow' ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'These were marked read in the mailbox. To file one anyway, forward it to the support address from a person\'s mailbox.', 'reactwoo-flow' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'reactwoo-flow' ) . '</th><th>' . esc_html__( 'From', 'reactwoo-flow' ) . '</th><th>' . esc_html__( 'Subject', 'reactwoo-flow' ) . '</th><th>' . esc_html__( 'Why', 'reactwoo-flow' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $skipped, 0, 20 ) as $row ) {
				$row = (array) $row;
				echo '<tr><td>' . esc_html( wp_date( 'j M H:i', (int) ( isset( $row['at'] ) ? $row['at'] : 0 ) ) ) . '</td><td>' . esc_html( isset( $row['from'] ) ? (string) $row['from'] : '' ) . '</td><td>' . esc_html( isset( $row['subject'] ) ? (string) $row['subject'] : '' ) . '</td><td>' . esc_html( isset( $row['reason'], $reasons[ $row['reason'] ] ) ? $reasons[ $row['reason'] ] : (string) ( isset( $row['reason'] ) ? $row['reason'] : '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/**
	 * Stable dedupe key: the Message-ID, or a hash of the message when it has none.
	 *
	 * @param array $mail Parsed message.
	 * @return string
	 */
	public static function dedupe_key( array $mail ) {
		$basis = '' !== $mail['message_id']
			? 'id:' . strtolower( $mail['message_id'] )
			: 'raw:' . strtolower( $mail['from_email'] ) . '|' . $mail['subject'] . '|' . $mail['date'] . '|' . $mail['body'];

		return 'email:' . substr( hash( 'sha256', $basis ), 0, 40 );
	}

	/**
	 * Who sent it, as far as ReactWoo knows. The default looks up the
	 * WordPress user; the Support Portal adds the customer's sites.
	 *
	 * @param string $email Sender address (unverified).
	 * @return array{user_id:int,account_email:string,sites:array<int,array{id:int,url:string}>}
	 */
	public static function resolve_sender( $email ) {
		$found = array( 'user_id' => 0, 'account_email' => '', 'sites' => array() );
		$user  = function_exists( 'get_user_by' ) ? get_user_by( 'email', $email ) : false;
		if ( $user && ! empty( $user->ID ) ) {
			$found['user_id']       = (int) $user->ID;
			$found['account_email'] = (string) $user->user_email;
		}

		/**
		 * Filter the resolved sender of a support email.
		 *
		 * @param array  $found Default result.
		 * @param string $email Sender address (unverified).
		 */
		$found = apply_filters( 'rwf_email_resolve_sender', $found, $email );

		$sites = array();
		if ( isset( $found['sites'] ) && is_array( $found['sites'] ) ) {
			foreach ( $found['sites'] as $site ) {
				if ( is_array( $site ) && ! empty( $site['id'] ) && ! empty( $site['url'] ) ) {
					$sites[] = array( 'id' => absint( $site['id'] ), 'url' => (string) $site['url'] );
				}
			}
		}

		return array(
			'user_id'       => isset( $found['user_id'] ) ? absint( $found['user_id'] ) : 0,
			'account_email' => isset( $found['account_email'] ) && is_email( $found['account_email'] ) ? (string) $found['account_email'] : '',
			'sites'         => $sites,
		);
	}

	/**
	 * The customer's only site, or the one whose address the email mentions.
	 *
	 * @param array  $sites Sites ({id,url}).
	 * @param string $text  Subject and body.
	 * @return array{id:int,url:string}|null
	 */
	public static function pick_site( array $sites, $text ) {
		if ( 1 === count( $sites ) ) {
			return $sites[0];
		}
		$hits = array();
		$text = strtolower( (string) $text );
		foreach ( $sites as $site ) {
			$host = strtolower( (string) wp_parse_url( $site['url'], PHP_URL_HOST ) );
			$host = preg_replace( '/^www\./', '', $host );
			if ( '' !== $host && 1 === preg_match( '/(?<![a-z0-9.-])(www\.)?' . preg_quote( $host, '/' ) . '(?![a-z0-9-])/', $text ) ) {
				$hits[] = $site;
			}
		}

		return 1 === count( $hits ) ? $hits[0] : null;
	}

	/* --------------------------------------------------------------------
	 * Parsing
	 * ------------------------------------------------------------------ */

	/**
	 * Parse the parts of a message Flow needs.
	 *
	 * @param string $raw Raw message.
	 * @return array{from_email:string,from_name:string,subject:string,message_id:string,date:string,body:string,headers:array<string,array<int,string>>}
	 */
	public static function parse( $raw ) {
		list( $headers, $body ) = self::split( str_replace( array( "\r\n", "\r" ), "\n", (string) $raw ) );

		$from      = isset( $headers['from'][0] ) ? self::decode_header( $headers['from'][0] ) : '';
		$from_mail = '';
		$from_name = '';
		if ( preg_match( '/<\s*([^<>\s]+@[^<>\s]+)\s*>/', $from, $m ) ) {
			$from_mail = $m[1];
			$from_name = trim( trim( substr( $from, 0, (int) strpos( $from, '<' ) ) ), "\" \t" );
		} elseif ( preg_match( '/([^\s<>"]+@[^\s<>"]+)/', $from, $m ) ) {
			$from_mail = $m[1];
		}
		$message_id = isset( $headers['message-id'][0] ) ? trim( $headers['message-id'][0] ) : '';
		if ( preg_match( '/<([^<>]+)>/', $message_id, $m ) ) {
			$message_id = $m[1];
		}

		return array(
			'from_email' => sanitize_text_field( $from_mail ),
			'from_name'  => substr( sanitize_text_field( $from_name ), 0, 200 ),
			'subject'    => trim( sanitize_text_field( isset( $headers['subject'][0] ) ? self::decode_header( $headers['subject'][0] ) : '' ) ),
			'message_id' => preg_replace( '/[^\x21-\x7e]/', '', $message_id ),
			'date'       => isset( $headers['date'][0] ) ? trim( $headers['date'][0] ) : '',
			'body'       => trim( self::text_from_part( $headers, $body, 0 ) ),
			'headers'    => $headers,
		);
	}

	/**
	 * Split header block from body and unfold headers.
	 *
	 * @param string $raw Message or part, with \n line endings.
	 * @return array{0:array<string,array<int,string>>,1:string}
	 */
	private static function split( $raw ) {
		$pos  = strpos( $raw, "\n\n" );
		$head = false === $pos ? $raw : substr( $raw, 0, $pos );
		$body = false === $pos ? '' : substr( $raw, $pos + 2 );
		$head = preg_replace( "/\n[ \t]+/", ' ', ltrim( $head, "\n" ) );

		$headers = array();
		foreach ( explode( "\n", (string) $head ) as $line ) {
			$colon = strpos( $line, ':' );
			if ( false === $colon || 0 === $colon ) {
				continue;
			}
			$headers[ strtolower( trim( substr( $line, 0, $colon ) ) ) ][] = trim( substr( $line, $colon + 1 ) );
		}

		return array( $headers, $body );
	}

	/**
	 * Plain text of a part: text/plain preferred, text/html stripped as a fallback.
	 *
	 * @param array  $headers Part headers.
	 * @param string $body    Part body.
	 * @param int    $depth   Nesting depth.
	 * @return string
	 */
	private static function text_from_part( array $headers, $body, $depth ) {
		$type = isset( $headers['content-type'][0] ) ? $headers['content-type'][0] : 'text/plain';
		$mime = strtolower( trim( strtok( $type, ';' ) ) );

		if ( 0 === strpos( $mime, 'multipart/' ) ) {
			if ( $depth > 5 || ! preg_match( '/boundary="?([^";]+)"?/i', $type, $m ) ) {
				return '';
			}
			$parts = explode( '--' . $m[1], $body );
			array_shift( $parts );
			$html = '';
			foreach ( $parts as $part ) {
				if ( 0 === strpos( $part, '--' ) ) {
					break;
				}
				list( $ph, $pb ) = self::split( $part );
				$disposition     = isset( $ph['content-disposition'][0] ) ? strtolower( $ph['content-disposition'][0] ) : '';
				if ( 0 === strpos( $disposition, 'attachment' ) ) {
					continue;
				}
				$ptype = isset( $ph['content-type'][0] ) ? strtolower( $ph['content-type'][0] ) : 'text/plain';
				$text  = self::text_from_part( $ph, $pb, $depth + 1 );
				if ( '' === trim( $text ) ) {
					continue;
				}
				if ( 0 === strpos( $ptype, 'text/html' ) ) {
					$html = '' === $html ? $text : $html;
					continue;
				}
				return $text;
			}

			return $html;
		}
		if ( 0 !== strpos( $mime, 'text/' ) ) {
			return '';
		}

		$encoding = isset( $headers['content-transfer-encoding'][0] ) ? strtolower( trim( $headers['content-transfer-encoding'][0] ) ) : '';
		if ( 'base64' === $encoding ) {
			$body = (string) base64_decode( preg_replace( '/\s+/', '', $body ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MIME transfer encoding.
		} elseif ( 'quoted-printable' === $encoding ) {
			$body = quoted_printable_decode( $body );
		}
		if ( preg_match( '/charset="?([A-Za-z0-9_.:-]+)"?/i', $type, $m ) && 'utf-8' !== strtolower( $m[1] ) && function_exists( 'mb_convert_encoding' ) ) {
			$converted = @mb_convert_encoding( $body, 'UTF-8', $m[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unknown charsets fall back to the raw text.
			$body      = is_string( $converted ) ? $converted : $body;
		}
		if ( 'text/html' === $mime ) {
			$body = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $body );
			$body = preg_replace( '#<br\s*/?>|</p>|</div>|</li>|</tr>#i', "\n", (string) $body );
			$body = html_entity_decode( wp_strip_all_tags( (string) $body ), ENT_QUOTES, 'UTF-8' );
			$body = preg_replace( "/\n{3,}/", "\n\n", (string) $body );
		}

		return str_replace( "\r", '', (string) $body );
	}

	/**
	 * Decode an RFC 2047 header.
	 *
	 * @param string $value Header value.
	 * @return string
	 */
	private static function decode_header( $value ) {
		if ( false === strpos( $value, '=?' ) ) {
			return $value;
		}
		if ( function_exists( 'iconv_mime_decode' ) ) {
			$decoded = @iconv_mime_decode( $value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed words fall back below.
			if ( is_string( $decoded ) ) {
				return $decoded;
			}
		}

		return function_exists( 'mb_decode_mimeheader' ) ? mb_decode_mimeheader( $value ) : $value;
	}

	/**
	 * Out-of-office replies, bounces and list mail are never filed: replying
	 * to them could start a mail loop.
	 *
	 * @param array $mail Parsed message.
	 * @return bool
	 */
	public static function is_automated( array $mail ) {
		$h    = $mail['headers'];
		$auto = isset( $h['auto-submitted'][0] ) ? strtolower( $h['auto-submitted'][0] ) : 'no';
		if ( 'no' !== $auto ) {
			return true;
		}
		if ( isset( $h['precedence'][0] ) && in_array( strtolower( trim( $h['precedence'][0] ) ), array( 'bulk', 'junk', 'list', 'auto_reply' ), true ) ) {
			return true;
		}
		// List-Unsubscribe and X-Auto-Response-Suppress are left out on purpose:
		// many mail services add them to messages a person wrote.
		foreach ( array( 'x-autoreply', 'x-autorespond', 'list-id' ) as $name ) {
			if ( isset( $h[ $name ] ) ) {
				return true;
			}
		}
		$local = strtolower( (string) strtok( $mail['from_email'], '@' ) );

		return in_array( $local, array( 'mailer-daemon', 'postmaster', 'no-reply', 'noreply', 'do-not-reply', 'donotreply' ), true );
	}

	/**
	 * Drop the quoted thread under a reply.
	 *
	 * @param string $body Body text.
	 * @return string
	 */
	public static function strip_quoted( $body ) {
		$kept = array();
		foreach ( explode( "\n", (string) $body ) as $line ) {
			if ( preg_match( '/^On .{4,200} wrote:\s*$/', trim( $line ) ) || preg_match( '/^-{2,}\s*Original Message\s*-{2,}$/i', trim( $line ) ) ) {
				break;
			}
			if ( 0 === strpos( ltrim( $line ), '>' ) ) {
				continue;
			}
			$kept[] = rtrim( $line );
		}

		return trim( implode( "\n", $kept ) );
	}

	/* --------------------------------------------------------------------
	 * Verification
	 * ------------------------------------------------------------------ */

	/**
	 * Whether an item came in by email and is not verified yet.
	 *
	 * @param int $post_id Item ID.
	 * @return bool
	 */
	public static function is_held( $post_id ) {
		$state = RWF_CPT::get_meta( $post_id, 'email_verification' );

		return '' !== $state && 'verified' !== $state;
	}

	/**
	 * Unverified email items may be triaged, discussed or closed, never worked on.
	 *
	 * @param bool|WP_Error $allowed Current answer.
	 * @param int           $post_id Item ID.
	 * @param string        $from    Current status.
	 * @param string        $to      Requested status.
	 * @return bool|WP_Error
	 */
	public static function filter_transition( $allowed, $post_id, $from, $to ) {
		unset( $from );
		if ( true !== $allowed || ! self::is_held( $post_id ) || in_array( $to, self::HELD_ALLOWED, true ) ) {
			return $allowed;
		}

		return new WP_Error( 'rwf_email_unverified', __( 'This request came by email and the sender is not verified yet. Verify the sender before working on it.', 'reactwoo-flow' ) );
	}

	/**
	 * Mark the sender verified.
	 *
	 * @param int    $post_id Item ID.
	 * @param string $by      customer or operator.
	 * @param int    $user_id Operator, when by operator.
	 * @return bool
	 */
	public static function mark_verified( $post_id, $by, $user_id = 0 ) {
		if ( ! self::is_held( $post_id ) ) {
			return false;
		}
		RWF_CPT::update_meta( $post_id, 'email_verification', 'verified' );
		RWF_CPT::update_meta( $post_id, 'email_verified_by', 'operator' === $by ? 'operator:' . absint( $user_id ) : 'customer' );
		RWF_CPT::update_meta( $post_id, 'email_verified_at', current_time( 'mysql' ) );

		/**
		 * Fires when an email request's sender is verified.
		 *
		 * @param int    $post_id Item ID.
		 * @param string $by      customer or operator.
		 */
		do_action( 'rwf_email_sender_verified', $post_id, $by );

		return true;
	}

	/**
	 * Signed confirmation link parameters.
	 *
	 * @param int    $post_id Item ID.
	 * @param string $email   Account email the link goes to.
	 * @param int    $expires Unix time.
	 * @return string
	 */
	public static function token( $post_id, $email, $expires ) {
		return hash_hmac( 'sha256', absint( $post_id ) . '|' . strtolower( (string) $email ) . '|' . (int) $expires, wp_salt( 'auth' ) . 'rwf-email-confirm' );
	}

	/**
	 * Check a confirmation link.
	 *
	 * @param int    $post_id Item ID.
	 * @param int    $expires Unix time.
	 * @param string $token   Token.
	 * @return bool
	 */
	public static function check_token( $post_id, $expires, $token ) {
		$expires = (int) $expires;
		$sent_to = RWF_CPT::get_meta( $post_id, 'email_confirm_to' );
		if ( $expires < time() || '' === $sent_to || 'pending' !== RWF_CPT::get_meta( $post_id, 'email_verification' ) ) {
			return false;
		}

		return hash_equals( self::token( $post_id, $sent_to, $expires ), (string) $token );
	}

	/**
	 * Ask the account holder to confirm the request.
	 *
	 * @param int    $post_id Item ID.
	 * @param string $to      Account email (from the account, not the message).
	 * @param string $subject Original subject.
	 * @return bool Whether it was sent.
	 */
	public static function send_confirmation( $post_id, $to, $subject ) {
		$key    = 'rwf_email_confirm_rate_' . md5( strtolower( $to ) );
		$recent = array_filter(
			(array) get_option( $key, array() ),
			static function ( $t ) {
				return (int) $t > time() - HOUR_IN_SECONDS;
			}
		);
		if ( count( $recent ) >= self::CONFIRM_LIMIT ) {
			return false;
		}
		$recent[] = time();
		update_option( $key, array_values( $recent ), false );

		$expires = time() + self::CONFIRM_DAYS * DAY_IN_SECONDS;
		RWF_CPT::update_meta( $post_id, 'email_confirm_to', $to );
		$url = add_query_arg(
			array(
				'rwf_email_confirm' => absint( $post_id ),
				'e'                 => $expires,
				't'                 => self::token( $post_id, $to, $expires ),
			),
			home_url( '/' )
		);

		$message = sprintf(
			"Hello,\n\nWe received a support request by email:\n\n  \"%s\"\n\nTo protect your websites we only act on email requests once the account holder confirms them. If you sent it, confirm it here (the link works for %d days):\n\n%s\n\nIf you did not send it, ignore this email and nothing will happen.\n\nReactWoo Support",
			$subject,
			self::CONFIRM_DAYS,
			$url
		);
		$headers = array( 'Auto-Submitted: auto-replied', 'X-Auto-Response-Suppress: All' );

		return (bool) wp_mail( $to, 'Please confirm your support request', $message, $headers );
	}

	/**
	 * The confirmation link. GET shows a button; only the POST confirms, so
	 * a mail scanner that opens the link does not confirm by itself.
	 */
	public static function handle_confirmation() {
		// phpcs:disable WordPress.Security.NonceVerification -- the signed token is the proof; a visitor has no session.
		if ( ! isset( $_REQUEST['rwf_email_confirm'] ) ) {
			return;
		}
		$id    = absint( wp_unslash( $_REQUEST['rwf_email_confirm'] ) );
		$exp   = isset( $_REQUEST['e'] ) ? absint( wp_unslash( $_REQUEST['e'] ) ) : 0;
		$token = isset( $_REQUEST['t'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['t'] ) ) : '';
		$post  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		// phpcs:enable

		nocache_headers();
		$title = __( 'Confirm your support request', 'reactwoo-flow' );
		if ( 'verified' === RWF_CPT::get_meta( $id, 'email_verification' ) ) {
			wp_die( esc_html__( 'This request is already confirmed. Thank you.', 'reactwoo-flow' ), esc_html( $title ), array( 'response' => 200 ) );
		}
		if ( ! self::check_token( $id, $exp, $token ) ) {
			wp_die( esc_html__( 'This confirmation link is not valid or has expired. Please email us again.', 'reactwoo-flow' ), esc_html( $title ), array( 'response' => 403 ) );
		}
		if ( $post ) {
			self::mark_verified( $id, 'customer' );
			wp_die( esc_html__( 'Thank you. Your request is confirmed and our team will pick it up.', 'reactwoo-flow' ), esc_html( $title ), array( 'response' => 200 ) );
		}

		$form  = '<p>' . esc_html( sprintf( /* translators: %s: request subject. */ __( 'Confirm that you sent "%s".', 'reactwoo-flow' ), get_the_title( $id ) ) ) . '</p>';
		$form .= '<form method="post" action="' . esc_url( home_url( '/' ) ) . '">';
		$form .= '<input type="hidden" name="rwf_email_confirm" value="' . esc_attr( (string) $id ) . '" />';
		$form .= '<input type="hidden" name="e" value="' . esc_attr( (string) $exp ) . '" />';
		$form .= '<input type="hidden" name="t" value="' . esc_attr( $token ) . '" />';
		$form .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, I sent this request', 'reactwoo-flow' ) . '</button></p></form>';
		wp_die( $form, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
	}

	/**
	 * Operator verifies the sender (after checking by phone, a reply from
	 * the account address, or the customer's account).
	 */
	public static function handle_operator_verify() {
		$id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		check_admin_referer( 'rwf_verify_email_sender_' . $id );
		if ( ! RWF_Capabilities::can_edit_item( $id ) ) {
			wp_die( esc_html__( 'You cannot verify this request.', 'reactwoo-flow' ), '', array( 'response' => 403 ) );
		}
		self::mark_verified( $id, 'operator', get_current_user_id() );
		wp_safe_redirect( add_query_arg( array( 'page' => RWF_Admin::PAGE_ITEM, 'id' => $id, 'message' => 'sender_verified' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Notice and button on the item screen.
	 *
	 * @param int $post_id Item ID.
	 */
	public static function render_item_notice( $post_id ) {
		$state = RWF_CPT::get_meta( $post_id, 'email_verification' );
		if ( '' === $state ) {
			return;
		}
		if ( 'verified' === $state ) {
			$by = RWF_CPT::get_meta( $post_id, 'email_verified_by' );
			echo '<div class="notice notice-success inline"><p>' . esc_html( 'customer' === $by ? __( 'Email request: confirmed by the account holder.', 'reactwoo-flow' ) : __( 'Email request: sender verified by an operator.', 'reactwoo-flow' ) ) . '</p></div>';
			return;
		}
		$text = 'pending' === $state
			? __( 'Email request: the sender address matches a customer account, and a confirmation email was sent to that account. Do not act on it until it is confirmed or you have verified the sender another way.', 'reactwoo-flow' )
			: __( 'Email request from an address that matches no customer account. Check who sent it (for example by phone, or a reply from the address on their account) before acting on it.', 'reactwoo-flow' );
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Sender not verified.', 'reactwoo-flow' ) . '</strong> ' . esc_html( $text ) . '</p>';
		if ( RWF_Capabilities::can_edit_item( $post_id ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'rwf_verify_email_sender_' . absint( $post_id ) );
			echo '<input type="hidden" name="action" value="rwf_verify_email_sender" /><input type="hidden" name="post_id" value="' . esc_attr( (string) absint( $post_id ) ) . '" />';
			echo '<p><button type="submit" class="button">' . esc_html__( 'I have verified the sender', 'reactwoo-flow' ) . '</button></p></form>';
		}
		echo '</div>';
	}

	/* --------------------------------------------------------------------
	 * Transports
	 * ------------------------------------------------------------------ */

	/**
	 * `wp rwf email-ingest [--file=<path>]` (STDIN by default).
	 *
	 * @param array $args  Positional.
	 * @param array $assoc Named.
	 */
	public static function cli_ingest( $args, $assoc ) {
		unset( $args );
		$source = isset( $assoc['file'] ) ? (string) $assoc['file'] : 'php://stdin';
		$raw    = (string) file_get_contents( $source, false, null, 0, self::MAX_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- STDIN or a local file.
		$result = self::ingest( $raw, 'cli' );
		$line   = $result['status'] . ( isset( $result['item_id'] ) ? ' item ' . $result['item_id'] : '' ) . ( isset( $result['reason'] ) ? ' (' . $result['reason'] . ')' : '' );
		if ( 'error' === $result['status'] ) {
			WP_CLI::error( $line );
		}
		WP_CLI::success( $line );
	}

	/**
	 * Whether IMAP polling is configured on this server.
	 *
	 * @return bool
	 */
	public static function imap_configured() {
		return function_exists( 'imap_open' ) && defined( 'RWF_EMAIL_IMAP_MAILBOX' ) && defined( 'RWF_EMAIL_IMAP_USER' ) && defined( 'RWF_EMAIL_IMAP_PASSWORD' );
	}

	/**
	 * Five-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['rwf_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every five minutes (ReactWoo Flow email)',
		);

		return $schedules;
	}

	/**
	 * Keep the poll scheduled only while IMAP is configured.
	 */
	public static function schedule() {
		$next = wp_next_scheduled( self::POLL_HOOK );
		if ( self::imap_configured() && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'rwf_five_minutes', self::POLL_HOOK );
		} elseif ( ! self::imap_configured() && $next ) {
			wp_clear_scheduled_hook( self::POLL_HOOK );
		}
	}

	/**
	 * Fetch unread messages and file them. A message is marked read only
	 * after it was handled, so a failure is retried on the next poll.
	 *
	 * @return array{at:int,fetched:int,created:int,error:string}
	 */
	public static function poll_imap() {
		$status = array( 'at' => time(), 'fetched' => 0, 'created' => 0, 'error' => '' );
		if ( ! self::imap_configured() ) {
			$status['error'] = 'not_configured';
			update_option( self::POLL_STATUS, $status, false );
			return $status;
		}

		$box = @imap_open( (string) constant( 'RWF_EMAIL_IMAP_MAILBOX' ), (string) constant( 'RWF_EMAIL_IMAP_USER' ), (string) constant( 'RWF_EMAIL_IMAP_PASSWORD' ), 0, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported below without the credentials.
		if ( ! $box ) {
			$status['error'] = 'connect_failed';
			if ( function_exists( 'imap_errors' ) ) {
				imap_errors(); // Clear, so the message (which may include the host) is not printed.
			}
			update_option( self::POLL_STATUS, $status, false );
			return $status;
		}

		$ids = imap_search( $box, 'UNSEEN', SE_UID );
		foreach ( array_slice( is_array( $ids ) ? $ids : array(), 0, self::MAX_PER_POLL ) as $uid ) {
			$raw = (string) imap_fetchheader( $box, $uid, FT_UID ) . (string) imap_body( $box, $uid, FT_UID | FT_PEEK );
			++$status['fetched'];
			$result = self::ingest( $raw, 'imap' );
			if ( 'error' === $result['status'] ) {
				$status['error'] = (string) $result['reason'];
				continue;
			}
			if ( 'created' === $result['status'] ) {
				++$status['created'];
			}
			imap_setflag_full( $box, (string) $uid, '\\Seen', ST_UID );
		}
		imap_close( $box );
		update_option( self::POLL_STATUS, $status, false );

		return $status;
	}

	/**
	 * Address Flow sends from (never filed, to avoid loops).
	 *
	 * @return string
	 */
	private static function sender_address() {
		$admin = (string) get_option( 'admin_email', '' );

		return (string) apply_filters( 'rwf_email_own_address', $admin );
	}
}

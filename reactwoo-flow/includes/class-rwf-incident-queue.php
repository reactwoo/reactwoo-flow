<?php
/**
 * Incident queue (Connect P3-04): automatic incidents from the maintenance
 * hub are worked by an agent (Claude or Grok). If nobody picks one up in
 * time, a person is emailed.
 *
 * - Incidents are items with source "system_event" (filed by the Support
 *   Portal from maint.event/v1).
 * - Picked up: an agent claimed it (POST /incidents/<id>/claim), or its
 *   status moved on from New / Needs Triage.
 * - Fallback: 30 minutes after it was filed, during cover hours
 *   (07:00 to 22:00 Africa/Johannesburg, every day). Outside cover hours
 *   the email goes at the start of the next cover period.
 * - The email goes to support@reactwoo.com. It is marked Auto-Submitted, so
 *   Flow's own email intake (which reads that mailbox) skips it.
 *
 * Settings: option rwf_incident_escalation and the filter of the same
 * name; defaults in defaults().
 *
 * Agents may diagnose and report. Any change to a site still needs a human
 * approval (plan §14); claiming changes nothing on a site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RWF_Incident_Queue {

	const OPTION   = 'rwf_incident_escalation';
	const HOOK     = 'rwf_incident_escalation_check';
	const SOURCE   = 'system_event';
	const WAITING  = array( 'new', 'needs_triage' );
	const MAX_SEND = 20;

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rwf_item_created', array( __CLASS__, 'on_created' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_check' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * @return array{enabled:bool,email:string,minutes:int,start:string,end:string,timezone:string}
	 */
	public static function defaults() {
		return array(
			'enabled'  => true,
			'email'    => 'support@reactwoo.com',
			'minutes'  => 30,
			'start'    => '07:00',
			'end'      => '22:00',
			'timezone' => 'Africa/Johannesburg',
		);
	}

	/**
	 * Settings: defaults, then the option, then the filter.
	 *
	 * @return array{enabled:bool,email:string,minutes:int,start:string,end:string,timezone:string}
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		$cfg    = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		$cfg    = (array) apply_filters( self::OPTION, $cfg );
		$d      = self::defaults();

		return array(
			'enabled'  => ! empty( $cfg['enabled'] ),
			'email'    => is_string( $cfg['email'] ) && is_email( $cfg['email'] ) ? $cfg['email'] : $d['email'],
			'minutes'  => max( 1, min( 1440, (int) $cfg['minutes'] ) ),
			'start'    => self::valid_time( $cfg['start'] ) ? (string) $cfg['start'] : $d['start'],
			'end'      => self::valid_time( $cfg['end'] ) ? (string) $cfg['end'] : $d['end'],
			'timezone' => is_string( $cfg['timezone'] ) && in_array( $cfg['timezone'], timezone_identifiers_list(), true ) ? $cfg['timezone'] : $d['timezone'],
		);
	}

	/**
	 * @param mixed $value HH:MM.
	 * @return bool
	 */
	private static function valid_time( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}

	/**
	 * When the fallback email is due for an incident filed at $filed. Pure.
	 *
	 * filed + minutes, if that falls inside cover hours; otherwise the start
	 * of the next cover period after it.
	 *
	 * @param int                 $filed Unix time.
	 * @param array<string,mixed> $cfg   settings().
	 * @return int Unix time.
	 */
	public static function due_at( $filed, array $cfg ) {
		$tz   = new DateTimeZone( (string) $cfg['timezone'] );
		$at   = ( new DateTimeImmutable( '@' . ( (int) $filed + 60 * (int) $cfg['minutes'] ) ) )->setTimezone( $tz );
		$day  = $at->format( 'Y-m-d' );
		$from = new DateTimeImmutable( $day . ' ' . $cfg['start'], $tz );
		$to   = new DateTimeImmutable( $day . ' ' . $cfg['end'], $tz );
		if ( $from < $to ) {
			if ( $at >= $from && $at < $to ) {
				return $at->getTimestamp();
			}
			return ( $at < $from ? $from : $from->modify( '+1 day' ) )->getTimestamp();
		}
		// Cover runs past midnight (e.g. 18:00 to 06:00).
		if ( $at >= $from || $at < $to ) {
			return $at->getTimestamp();
		}

		return $from->getTimestamp();
	}

	/**
	 * A new hub incident starts waiting for an agent.
	 *
	 * @param int                 $post_id Item.
	 * @param array<string,mixed> $clean   create_item() arguments.
	 * @return void
	 */
	public static function on_created( $post_id, $clean ) {
		if ( ! is_array( $clean ) || self::SOURCE !== ( isset( $clean['source'] ) ? $clean['source'] : '' ) ) {
			return;
		}
		$cfg = self::settings();
		if ( ! $cfg['enabled'] ) {
			return;
		}
		RWF_CPT::update_meta( $post_id, 'escalation', 'pending' );
		RWF_CPT::update_meta( $post_id, 'escalation_due', (string) self::due_at( time(), $cfg ) );
	}

	/**
	 * Picked up: claimed by an agent, or its status moved on.
	 *
	 * @param int $post_id Item.
	 * @return bool
	 */
	public static function picked_up( $post_id ) {
		if ( '' !== RWF_CPT::get_meta( $post_id, 'claimed_by' ) ) {
			return true;
		}
		$status = RWF_CPT::get_meta( $post_id, 'status' );

		return '' !== $status && ! in_array( $status, self::WAITING, true );
	}

	/**
	 * Every five minutes.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 120, 'rwf_five_minutes', self::HOOK );
		}
	}

	/**
	 * Cron callback (returns nothing).
	 *
	 * @return void
	 */
	public static function run_check() {
		self::check( time() );
	}

	/**
	 * Send the fallback email for incidents that are due and still waiting.
	 *
	 * @param int $now Time.
	 * @return array{sent:int,picked_up:int}
	 */
	public static function check( $now ) {
		$out   = array( 'sent' => 0, 'picked_up' => 0 );
		$query = new WP_Query(
			array(
				'post_type'      => RWF_CPT::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small set: only incidents still pending.
					array(
						'key'   => RWF_CPT::meta_key( 'escalation' ),
						'value' => 'pending',
					),
				),
			)
		);
		$cfg = self::settings();
		foreach ( (array) $query->posts as $id ) {
			$id = (int) $id;
			if ( self::picked_up( $id ) ) {
				RWF_CPT::update_meta( $id, 'escalation', 'not_needed' );
				++$out['picked_up'];
				continue;
			}
			if ( (int) RWF_CPT::get_meta( $id, 'escalation_due' ) > $now || $out['sent'] >= self::MAX_SEND ) {
				continue;
			}
			if ( $cfg['enabled'] && self::send( $id, $cfg ) ) {
				RWF_CPT::update_meta( $id, 'escalation', 'sent' );
				RWF_CPT::update_meta( $id, 'escalated_at', (string) $now );
				++$out['sent'];
			}
		}

		return $out;
	}

	/**
	 * The fallback email.
	 *
	 * @param int                 $post_id Item.
	 * @param array<string,mixed> $cfg     settings().
	 * @return bool
	 */
	private static function send( $post_id, array $cfg ) {
		$title    = (string) get_the_title( $post_id );
		$priority = RWF_CPT::get_meta( $post_id, 'priority' );
		$site     = RWF_CPT::get_meta( $post_id, 'site_url' );
		$subject  = sprintf(
			/* translators: 1: priority, 2: title, 3: item ID. */
			__( '[ReactWoo] Not picked up (%1$s): %2$s (#%3$d)', 'reactwoo-flow' ),
			'' !== $priority ? $priority : 'high',
			$title,
			$post_id
		);
		$link = class_exists( 'RWF_Admin' ) && function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=' . RWF_Admin::PAGE_ITEM . '&id=' . $post_id ) : '';
		$body = sprintf(
			/* translators: 1: minutes, 2: title, 3: priority, 4: site, 5: link. */
			__( "No agent has picked up this incident within %1\$d minutes of cover time.\n\nIncident: %2\$s\nPriority: %3\$s\nWebsite: %4\$s\n\nOpen it: %5\$s\n\nPick it up by moving it on from Needs Triage, or claim it. Any change to the website still needs a human approval.", 'reactwoo-flow' ),
			(int) $cfg['minutes'],
			$title,
			'' !== $priority ? $priority : 'high',
			'' !== $site ? $site : '-',
			'' !== $link ? $link : '#' . $post_id
		);

		// Auto-Submitted: Flow's email intake reads this mailbox and skips automated mail.
		return (bool) wp_mail( $cfg['email'], $subject, $body, array( 'Auto-Submitted: auto-generated', 'X-RWF-Escalation: ' . (int) $post_id ) );
	}

	/* --------------------------------------------------------------------
	 * REST for agents
	 * ------------------------------------------------------------------ */

	/**
	 * GET  /reactwoo-flow/v1/incidents             open hub incidents, oldest first
	 * POST /reactwoo-flow/v1/incidents/<id>/claim  {"agent":"claude"}
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			RWF_REST::NAMESPACE,
			'/incidents',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => array( 'RWF_REST', 'can_list_items' ),
			)
		);
		register_rest_route(
			RWF_REST::NAMESPACE,
			'/incidents/(?P<id>\d+)/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_claim' ),
				'permission_callback' => array( 'RWF_REST', 'can_analyse_item' ),
				'args'                => array(
					'agent' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Claim an incident for an agent.
	 *
	 * @param int    $post_id Item.
	 * @param string $agent   Agent name (claude, grok, a user login...).
	 * @param int    $now     Time.
	 * @return array{claimed:bool,item_id:int,claimed_by:string,claimed_at:int}|WP_Error
	 */
	public static function claim( $post_id, $agent, $now ) {
		$post_id = (int) $post_id;
		$agent   = substr( sanitize_key( (string) $agent ), 0, 40 );
		$post    = get_post( $post_id );
		if ( ! $post || self::SOURCE !== RWF_CPT::get_meta( $post_id, 'source' ) ) {
			return new WP_Error( 'rwf_not_incident', __( 'Not a hub incident.', 'reactwoo-flow' ), array( 'status' => 404 ) );
		}
		if ( '' === $agent ) {
			return new WP_Error( 'rwf_no_agent', __( 'Say which agent is claiming it.', 'reactwoo-flow' ), array( 'status' => 400 ) );
		}
		$current = RWF_CPT::get_meta( $post_id, 'claimed_by' );
		if ( '' !== $current && $current !== $agent ) {
			return new WP_Error( 'rwf_claimed', sprintf( /* translators: %s: agent. */ __( 'Already claimed by %s.', 'reactwoo-flow' ), $current ), array( 'status' => 409 ) );
		}
		if ( '' === $current ) {
			RWF_CPT::update_meta( $post_id, 'claimed_by', $agent );
			RWF_CPT::update_meta( $post_id, 'claimed_at', (string) $now );
		}
		if ( 'pending' === RWF_CPT::get_meta( $post_id, 'escalation' ) ) {
			RWF_CPT::update_meta( $post_id, 'escalation', 'not_needed' );
		}

		return array(
			'claimed'    => true,
			'item_id'    => $post_id,
			'claimed_by' => $agent,
			'claimed_at' => (int) RWF_CPT::get_meta( $post_id, 'claimed_at' ),
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_claim( $request ) {
		$r = self::claim( absint( $request['id'] ), (string) $request->get_param( 'agent' ), time() );

		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}

	/**
	 * Open hub incidents, oldest first, with who has them and when the
	 * fallback email is due.
	 *
	 * @param int $limit Most items.
	 * @return array<int,array<string,mixed>>
	 */
	public static function open_incidents( $limit = 50 ) {
		$query = new WP_Query(
			array(
				'post_type'      => RWF_CPT::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one meta_key lookup.
					array(
						'key'   => RWF_CPT::meta_key( 'source' ),
						'value' => self::SOURCE,
					),
				),
			)
		);
		$done = array( 'resolved', 'closed', 'duplicate', 'wont_fix', 'released' );
		$out  = array();
		foreach ( (array) $query->posts as $id ) {
			$id     = (int) $id;
			$status = RWF_CPT::get_meta( $id, 'status' );
			if ( in_array( $status, $done, true ) ) {
				continue;
			}
			$out[] = array(
				'item_id'        => $id,
				'title'          => (string) get_the_title( $id ),
				'status'         => $status,
				'priority'       => RWF_CPT::get_meta( $id, 'priority' ),
				'site_url'       => RWF_CPT::get_meta( $id, 'site_url' ),
				'managed_site'   => (int) RWF_CPT::get_meta( $id, 'managed_site_id' ),
				'claimed_by'     => RWF_CPT::get_meta( $id, 'claimed_by' ),
				'escalation'     => RWF_CPT::get_meta( $id, 'escalation' ),
				'escalation_due' => (int) RWF_CPT::get_meta( $id, 'escalation_due' ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function rest_list() {
		return rest_ensure_response( array( 'incidents' => self::open_incidents() ) );
	}
}

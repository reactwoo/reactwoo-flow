<?php
/**
 * Frontend intake forms.
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles public website/support intake submissions.
 */
class RWF_Intake {
	/**
	 * Add hooks.
	 */
	public static function init() {
		add_shortcode( 'reactwoo_flow_intake', array( __CLASS__, 'render_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'admin_post_rwf_submit_intake', array( __CLASS__, 'handle_submission' ) );
		add_action( 'admin_post_nopriv_rwf_submit_intake', array( __CLASS__, 'handle_submission' ) );
	}

	/**
	 * Register frontend assets.
	 */
	public static function register_assets() {
		wp_register_style(
			'rwf-frontend',
			RWF_PLUGIN_URL . 'assets/frontend.css',
			array(),
			RWF_VERSION
		);
	}

	/**
	 * Render the intake shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'product'   => '',
				'item_type' => 'support_ticket',
				'title'     => __( 'Send a ReactWoo request', 'reactwoo-flow' ),
			),
			$atts,
			'reactwoo_flow_intake'
		);

		wp_enqueue_style( 'rwf-frontend' );

		$submitted = isset( $_GET['rwf_intake_submitted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['rwf_intake_submitted'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error     = isset( $_GET['rwf_intake_error'] ) ? sanitize_key( wp_unslash( $_GET['rwf_intake_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		ob_start();
		?>
		<div class="rwf-intake">
			<?php if ( $submitted ) : ?>
				<div class="rwf-intake-notice rwf-intake-notice-success">
					<?php esc_html_e( 'Thanks. Your request has been sent to ReactWoo Flow for triage.', 'reactwoo-flow' ); ?>
				</div>
			<?php elseif ( $error ) : ?>
				<div class="rwf-intake-notice rwf-intake-notice-error">
					<?php esc_html_e( 'Your request could not be submitted. Please check the form and try again.', 'reactwoo-flow' ); ?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<h2><?php echo esc_html( $atts['title'] ); ?></h2>
				<?php wp_nonce_field( 'rwf_submit_intake' ); ?>
				<input type="hidden" name="action" value="rwf_submit_intake" />
				<input type="hidden" name="rwf_redirect" value="<?php echo esc_url( self::current_url() ); ?>" />
				<input type="text" name="rwf_company_website" value="" class="rwf-honeypot" tabindex="-1" autocomplete="off" />

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'Product', 'reactwoo-flow' ); ?></span>
						<select name="rwf_product" required>
							<option value=""><?php esc_html_e( 'Select product', 'reactwoo-flow' ); ?></option>
							<?php foreach ( RWF_CPT::get_products() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $atts['product'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</label>

					<label>
						<span><?php esc_html_e( 'Request Type', 'reactwoo-flow' ); ?></span>
						<select name="rwf_item_type" required>
							<?php foreach ( RWF_CPT::get_item_types() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $atts['item_type'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</label>

					<label>
						<span><?php esc_html_e( 'Your Name', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_reporter" autocomplete="name" />
					</label>

					<label>
						<span><?php esc_html_e( 'Email', 'reactwoo-flow' ); ?></span>
						<input type="email" name="rwf_customer_email" autocomplete="email" />
					</label>
				</div>

				<label>
					<span><?php esc_html_e( 'Title', 'reactwoo-flow' ); ?></span>
					<input type="text" name="rwf_title" required />
				</label>

				<label>
					<span><?php esc_html_e( 'Description', 'reactwoo-flow' ); ?></span>
					<textarea name="rwf_description" rows="7" required></textarea>
				</label>

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'Plugin Version', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_plugin_version" />
					</label>

					<label>
						<span><?php esc_html_e( 'Site URL', 'reactwoo-flow' ); ?></span>
						<input type="url" name="rwf_site_url" />
					</label>
				</div>

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'WordPress Version', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_wordpress_version" />
					</label>

					<label>
						<span><?php esc_html_e( 'WooCommerce Version', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_woocommerce_version" />
					</label>

					<label>
						<span><?php esc_html_e( 'PHP Version', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_php_version" />
					</label>

					<label>
						<span><?php esc_html_e( 'Theme', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_theme" />
					</label>

					<label>
						<span><?php esc_html_e( 'Browser', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_browser" />
					</label>

					<label>
						<span><?php esc_html_e( 'Device', 'reactwoo-flow' ); ?></span>
						<input type="text" name="rwf_device" />
					</label>
				</div>

				<label>
					<span><?php esc_html_e( 'Error Message', 'reactwoo-flow' ); ?></span>
					<textarea name="rwf_error_message" rows="4"></textarea>
				</label>

				<label>
					<span><?php esc_html_e( 'Steps to Reproduce', 'reactwoo-flow' ); ?></span>
					<textarea name="rwf_steps_to_reproduce" rows="4"></textarea>
				</label>

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'Expected Behaviour', 'reactwoo-flow' ); ?></span>
						<textarea name="rwf_expected_behaviour" rows="4"></textarea>
					</label>

					<label>
						<span><?php esc_html_e( 'Actual Behaviour', 'reactwoo-flow' ); ?></span>
						<textarea name="rwf_actual_behaviour" rows="4"></textarea>
					</label>
				</div>

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'Screenshot URLs', 'reactwoo-flow' ); ?></span>
						<textarea name="rwf_screenshots" rows="3" placeholder="<?php esc_attr_e( 'One URL per line (optional if uploading files below)', 'reactwoo-flow' ); ?>"></textarea>
					</label>

					<label>
						<span><?php esc_html_e( 'Upload Screenshots', 'reactwoo-flow' ); ?></span>
						<input type="file" name="rwf_screenshot_files[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple />
						<span class="rwf-intake-hint"><?php esc_html_e( 'Up to 5 images (JPEG, PNG, GIF, WebP).', 'reactwoo-flow' ); ?></span>
					</label>
				</div>

				<div class="rwf-intake-grid">
					<label>
						<span><?php esc_html_e( 'Log Files or Log Excerpts', 'reactwoo-flow' ); ?></span>
						<textarea name="rwf_log_files" rows="3"></textarea>
					</label>

					<label>
						<span><?php esc_html_e( 'Upload Log Files', 'reactwoo-flow' ); ?></span>
						<input type="file" name="rwf_log_file_uploads[]" accept=".txt,.log,.csv,text/plain,text/csv" multiple />
						<span class="rwf-intake-hint"><?php esc_html_e( 'Up to 3 text or log files.', 'reactwoo-flow' ); ?></span>
					</label>
				</div>

				<button type="submit"><?php esc_html_e( 'Submit Request', 'reactwoo-flow' ); ?></button>
			</form>
		</div>
		<?php

		return ob_get_clean();
	}

	/**
	 * Handle intake form submissions.
	 */
	public static function handle_submission() {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'rwf_submit_intake' ) ) {
			self::redirect_with_error( 'nonce' );
		}

		if ( ! empty( $_POST['rwf_company_website'] ) ) {
			self::redirect_with_error( 'spam' );
		}

		$title       = isset( $_POST['rwf_title'] ) ? sanitize_text_field( wp_unslash( $_POST['rwf_title'] ) ) : '';
		$description = isset( $_POST['rwf_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rwf_description'] ) ) : '';
		$product     = isset( $_POST['rwf_product'] ) ? sanitize_key( wp_unslash( $_POST['rwf_product'] ) ) : '';
		$item_type   = isset( $_POST['rwf_item_type'] ) ? sanitize_key( wp_unslash( $_POST['rwf_item_type'] ) ) : '';

		$products   = RWF_CPT::get_products();
		$item_types = RWF_CPT::get_item_types();

		if ( '' === $title || '' === $description || ! isset( $products[ $product ] ) || ! isset( $item_types[ $item_type ] ) ) {
			self::redirect_with_error( 'required' );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => RWF_CPT::POST_TYPE,
				'post_title'   => $title,
				'post_content' => $description,
				'post_status'  => 'publish',
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			self::redirect_with_error( 'insert' );
		}

		RWF_CPT::update_meta( $post_id, 'product', $product );
		RWF_CPT::update_meta( $post_id, 'item_type', $item_type );
		RWF_CPT::update_meta( $post_id, 'priority', 'medium' );
		RWF_CPT::transition_status( $post_id, 'needs_triage', __( 'Submitted from website intake form.', 'reactwoo-flow' ) );
		RWF_CPT::update_meta( $post_id, 'source', 'website_form' );
		RWF_CPT::update_meta( $post_id, 'reporter', isset( $_POST['rwf_reporter'] ) ? wp_unslash( $_POST['rwf_reporter'] ) : '' );
		RWF_CPT::update_meta( $post_id, 'customer_email', isset( $_POST['rwf_customer_email'] ) ? wp_unslash( $_POST['rwf_customer_email'] ) : '' );
		self::save_optional_meta_fields(
			$post_id,
			array(
				'plugin_version',
				'site_url',
				'wordpress_version',
				'woocommerce_version',
				'php_version',
				'theme',
				'browser',
				'device',
				'error_message',
				'steps_to_reproduce',
				'expected_behaviour',
				'actual_behaviour',
				'screenshots',
				'log_files',
			)
		);
		RWF_Uploads::handle_intake_uploads( $post_id );
		self::send_notification( $post_id );

		self::redirect_with_success();
	}

	/**
	 * Environment fields a caller may pass through to the item.
	 */
	const PASSTHROUGH_FIELDS = array( 'plugin_version', 'wordpress_version', 'woocommerce_version', 'php_version', 'theme', 'browser', 'device', 'error_message', 'steps_to_reproduce', 'expected_behaviour', 'actual_behaviour' );

	/** Sources that are customer support requests and need a category. */
	const SUPPORT_SOURCES = array( 'customer_portal', 'managed_site', 'support_email' );

	/**
	 * Create a Flow item from trusted server-side code (P2-05).
	 *
	 * Used by the Support Portal on the same WordPress install. The caller
	 * has already proven who the customer and site are (signed site request
	 * or logged-in My Account session); this method does no authentication
	 * of its own and must not be exposed to requests directly.
	 *
	 * With a dedupe_key, a repeat call returns the item created first
	 * (created = false) instead of creating another.
	 *
	 * @param array $args {
	 *     @type string $title            Required. Max 200 characters.
	 *     @type string $description      Required. Max 10,000 characters.
	 *     @type string $source           Required. A key from RWF_CPT::get_sources().
	 *     @type string $category         Required for support sources. A key from RWF_CPT::get_support_categories().
	 *     @type string $item_type        Default support_ticket.
	 *     @type string $product          Default managed_maintenance.
	 *     @type string $priority         Default medium.
	 *     @type string $customer_email   Optional, must be a valid email.
	 *     @type int    $customer_user_id Optional.
	 *     @type int    $subscription_id  Optional.
	 *     @type int    $managed_site_id  Optional.
	 *     @type string $site_url         Optional http(s) URL.
	 *     @type string $site_name        Optional customer site name.
	 *     @type string $page_url         Optional http(s) URL.
	 *     @type string $reporter         Optional display name.
	 *     @type string $reply_to         Optional. Reply-To on the intake notification. Must be an email.
	 *     @type string $from_name        Optional display name for that notification. The mailbox stays ReactWoo's.
	 *     @type string $admin_email      Optional customer-site admin email. Must be an email. Not used as From.
	 *     @type string $maintenance_plan Optional plan name supplied by the portal.
	 *     @type string $dedupe_key       Optional, up to 191 characters of [A-Za-z0-9:._-].
	 *     @type array  $environment      Optional, keys from PASSTHROUGH_FIELDS.
	 *     @type bool   $notify           Send the intake notification email. Default true.
	 * }
	 * @return array{item_id:int,created:bool}|WP_Error
	 */
	public static function create_item( $args ) {
		$args  = is_array( $args ) ? $args : array();
		$clean = self::validate_item_args( $args );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$lock = '';
		if ( '' !== $clean['dedupe_key'] ) {
			$existing = self::find_by_dedupe_key( $clean['dedupe_key'] );
			if ( $existing ) {
				return array( 'item_id' => $existing, 'created' => false );
			}
			// add_option() is atomic on the unique option_name, so two
			// simultaneous calls with the same key cannot both insert.
			$lock = 'rwf_dedupe_lock_' . md5( $clean['dedupe_key'] );
			if ( ! add_option( $lock, time(), '', 'no' ) ) {
				$stale = (int) get_option( $lock, 0 ) < time() - 60;
				$existing = self::find_by_dedupe_key( $clean['dedupe_key'] );
				if ( $existing ) {
					return array( 'item_id' => $existing, 'created' => false );
				}
				if ( ! $stale ) {
					return new WP_Error( 'rwf_dedupe_busy', __( 'An identical request is being created. Try again shortly.', 'reactwoo-flow' ) );
				}
				update_option( $lock, time(), false );
			}
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => RWF_CPT::POST_TYPE,
				'post_title'   => $clean['title'],
				'post_content' => $clean['description'],
				'post_status'  => 'publish',
				'post_author'  => 0,
			),
			true
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			if ( '' !== $lock ) {
				delete_option( $lock );
			}
			return new WP_Error( 'rwf_insert_failed', __( 'The item could not be saved.', 'reactwoo-flow' ) );
		}
		$post_id = (int) $post_id;

		foreach ( array( 'product', 'item_type', 'priority', 'source', 'customer_email', 'reporter', 'site_url', 'page_url', 'dedupe_key' ) as $field ) {
			RWF_CPT::update_meta( $post_id, $field, $clean[ $field ] );
		}
		RWF_CPT::update_meta( $post_id, 'support_category', $clean['category'] );
		foreach ( array( 'reply_to', 'from_name', 'admin_email', 'maintenance_plan', 'site_name' ) as $field ) {
			RWF_CPT::update_meta( $post_id, $field, $clean[ $field ] );
		}
		foreach ( array( 'customer_user_id', 'subscription_id', 'managed_site_id' ) as $field ) {
			RWF_CPT::update_meta( $post_id, $field, $clean[ $field ] ? (string) $clean[ $field ] : '' );
		}
		foreach ( $clean['environment'] as $field => $value ) {
			RWF_CPT::update_meta( $post_id, $field, $value );
		}

		$sources = RWF_CPT::get_sources();
		RWF_CPT::transition_status(
			$post_id,
			'needs_triage',
			sprintf(
				/* translators: %s: source label. */
				__( 'Created from %s.', 'reactwoo-flow' ),
				RWF_CPT::option_label( $sources, $clean['source'] )
			)
		);

		if ( '' !== $lock ) {
			delete_option( $lock );
		}

		if ( $clean['notify'] ) {
			self::send_notification( $post_id );
		}

		/**
		 * Fires after a Flow item is created through create_item().
		 *
		 * @param int   $post_id Item ID.
		 * @param array $clean   Validated arguments.
		 */
		do_action( 'rwf_item_created', $post_id, $clean );

		return array( 'item_id' => $post_id, 'created' => true );
	}

	/**
	 * Validate and normalise create_item() arguments.
	 *
	 * @param array $args Raw arguments.
	 * @return array|WP_Error
	 */
	public static function validate_item_args( $args ) {
		$text = function ( $key ) use ( $args ) {
			return isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ? (string) $args[ $key ] : '';
		};

		$title       = trim( sanitize_text_field( $text( 'title' ) ) );
		$description = trim( sanitize_textarea_field( $text( 'description' ) ) );
		$source      = sanitize_key( $text( 'source' ) );
		$category    = sanitize_key( $text( 'category' ) );
		$item_type   = '' !== $text( 'item_type' ) ? sanitize_key( $text( 'item_type' ) ) : 'support_ticket';
		$product     = '' !== $text( 'product' ) ? sanitize_key( $text( 'product' ) ) : 'managed_maintenance';
		$priority    = '' !== $text( 'priority' ) ? sanitize_key( $text( 'priority' ) ) : 'medium';
		$email       = trim( $text( 'customer_email' ) );
		$dedupe      = trim( $text( 'dedupe_key' ) );

		if ( '' === $title || '' === $description ) {
			return new WP_Error( 'rwf_missing_fields', __( 'A title and a description are required.', 'reactwoo-flow' ) );
		}
		if ( strlen( $title ) > 200 || strlen( $description ) > 10000 ) {
			return new WP_Error( 'rwf_too_long', __( 'The title or description is too long.', 'reactwoo-flow' ) );
		}
		if ( ! isset( RWF_CPT::get_sources()[ $source ] ) ) {
			return new WP_Error( 'rwf_invalid_source', __( 'Unknown source.', 'reactwoo-flow' ) );
		}
		if ( in_array( $source, self::SUPPORT_SOURCES, true ) && ! isset( RWF_CPT::get_support_categories()[ $category ] ) ) {
			return new WP_Error( 'rwf_invalid_category', __( 'Choose what the request is about.', 'reactwoo-flow' ) );
		}
		if ( '' !== $category && ! isset( RWF_CPT::get_support_categories()[ $category ] ) ) {
			return new WP_Error( 'rwf_invalid_category', __( 'Choose what the request is about.', 'reactwoo-flow' ) );
		}
		if ( ! isset( RWF_CPT::get_item_types()[ $item_type ] ) || ! isset( RWF_CPT::get_products()[ $product ] ) || ! isset( RWF_CPT::get_priorities()[ $priority ] ) ) {
			return new WP_Error( 'rwf_invalid_option', __( 'Unknown item type, product or priority.', 'reactwoo-flow' ) );
		}
		if ( '' !== $email && ! is_email( $email ) ) {
			return new WP_Error( 'rwf_invalid_email', __( 'The customer email is not valid.', 'reactwoo-flow' ) );
		}
		$reply_to = self::optional_email( $text( 'reply_to' ), __( 'The reply-to address is not valid.', 'reactwoo-flow' ) );
		if ( is_wp_error( $reply_to ) ) {
			return $reply_to;
		}
		$admin_email = self::optional_email( $text( 'admin_email' ), __( 'The site admin email is not valid.', 'reactwoo-flow' ) );
		if ( is_wp_error( $admin_email ) ) {
			return $admin_email;
		}
		if ( '' !== $dedupe && ( strlen( $dedupe ) > 191 || ! preg_match( '/^[A-Za-z0-9:._-]+$/', $dedupe ) ) ) {
			return new WP_Error( 'rwf_invalid_dedupe_key', __( 'The dedupe key is not valid.', 'reactwoo-flow' ) );
		}

		$urls = array();
		foreach ( array( 'site_url', 'page_url' ) as $key ) {
			$url = trim( $text( $key ) );
			if ( '' !== $url && ! preg_match( '#^https?://[^\s]+$#i', $url ) ) {
				return new WP_Error( 'rwf_invalid_url', __( 'Site and page addresses must start with http:// or https://.', 'reactwoo-flow' ) );
			}
			$urls[ $key ] = '' === $url ? '' : esc_url_raw( $url );
		}

		$environment = array();
		if ( isset( $args['environment'] ) && is_array( $args['environment'] ) ) {
			foreach ( self::PASSTHROUGH_FIELDS as $field ) {
				if ( isset( $args['environment'][ $field ] ) && is_scalar( $args['environment'][ $field ] ) ) {
					$environment[ $field ] = substr( sanitize_textarea_field( (string) $args['environment'][ $field ] ), 0, 5000 );
				}
			}
		}

		return array(
			'title'            => $title,
			'description'      => $description,
			'source'           => $source,
			'category'         => $category,
			'item_type'        => $item_type,
			'product'          => $product,
			'priority'         => $priority,
			'customer_email'   => $email,
			'customer_user_id' => isset( $args['customer_user_id'] ) ? absint( $args['customer_user_id'] ) : 0,
			'subscription_id'  => isset( $args['subscription_id'] ) ? absint( $args['subscription_id'] ) : 0,
			'managed_site_id'  => isset( $args['managed_site_id'] ) ? absint( $args['managed_site_id'] ) : 0,
			'site_url'         => $urls['site_url'],
			'page_url'         => $urls['page_url'],
			'reporter'         => substr( sanitize_text_field( $text( 'reporter' ) ), 0, 200 ),
			'reply_to'         => $reply_to,
			'from_name'        => self::plain_text( $text( 'from_name' ), 200 ),
			'admin_email'      => $admin_email,
			'maintenance_plan' => self::plain_text( $text( 'maintenance_plan' ), 200 ),
			'site_name'        => self::plain_text( $text( 'site_name' ), 200 ),
			'dedupe_key'       => $dedupe,
			'environment'      => $environment,
			'notify'           => ! isset( $args['notify'] ) || (bool) $args['notify'],
		);
	}

	/**
	 * Find an item by its dedupe key.
	 *
	 * @param string $key Dedupe key.
	 * @return int Item ID, or 0.
	 */
	public static function find_by_dedupe_key( $key ) {
		$query = new WP_Query(
			array(
				'post_type'      => RWF_CPT::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed meta_key lookup per create.
					array(
						'key'   => RWF_CPT::meta_key( 'dedupe_key' ),
						'value' => (string) $key,
					),
				),
			)
		);

		return ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
	}

	/**
	 * Send optional notification email for new intake submissions.
	 *
	 * @param int $post_id Item post ID.
	 */
	private static function send_notification( $post_id ) {
		$email = RWF_Settings::get( 'rwf_intake_notification_email' );

		if ( '' === $email || ! is_email( $email ) || ! class_exists( 'RWF_Admin' ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: %d: item ID. */
			__( 'New ReactWoo Flow intake item #%d', 'reactwoo-flow' ),
			$post_id
		);
		$body    = sprintf(
			/* translators: 1: item ID, 2: title, 3: product, 4: type, 5: admin URL. */
			__( "A new ReactWoo Flow item was submitted.\n\nID: %1\$d\nTitle: %2\$s\nProduct: %3\$s\nType: %4\$s\n\nOpen item: %5\$s", 'reactwoo-flow' ),
			$post_id,
			get_the_title( $post_id ),
			RWF_CPT::option_label( RWF_CPT::get_products(), RWF_CPT::get_meta( $post_id, 'product' ) ),
			RWF_CPT::option_label( RWF_CPT::get_item_types(), RWF_CPT::get_meta( $post_id, 'item_type' ) ),
			admin_url( 'admin.php?page=' . RWF_Admin::PAGE_ITEM . '&id=' . $post_id )
		);

		$headers = self::notification_headers( $post_id );
		if ( $headers ) {
			wp_mail( $email, $subject, $body, $headers );
		} else {
			wp_mail( $email, $subject, $body );
		}
	}

	/**
	 * Mail headers for an intake notification.
	 *
	 * From is the item's from_name (the customer site name) plus ReactWoo's
	 * own mailbox. Reply-To is the stored reply_to when that address is valid.
	 * The customer's site URL, reply_to and admin email are never the envelope
	 * sender. With neither field set, the caller keeps the previous wp_mail()
	 * call with no headers.
	 *
	 * @param int $post_id Item post ID.
	 * @return string[]
	 */
	private static function notification_headers( $post_id ) {
		$headers    = array();
		$from_name  = trim( str_replace( array( "\r", "\n", '<', '>' ), '', RWF_CPT::get_meta( $post_id, 'from_name' ) ) );
		$from_email = self::notification_from_address();

		if ( '' !== $from_name && '' !== $from_email ) {
			$headers[] = self::format_from_header( $from_name, $from_email );
		}

		$reply_to = RWF_CPT::get_meta( $post_id, 'reply_to' );
		if ( '' !== $reply_to && is_email( $reply_to ) && false === strpos( $reply_to, "\n" ) && false === strpos( $reply_to, "\r" ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		return $headers;
	}

	/**
	 * ReactWoo mailbox for the notification From header.
	 *
	 * This is the address Flow already sends from: the WordPress admin email
	 * on this site, or whatever rwf_email_own_address returns. It is not built
	 * from the customer site.
	 *
	 * @return string
	 */
	private static function notification_from_address() {
		$configured = (string) apply_filters( 'rwf_email_own_address', (string) get_option( 'admin_email', '' ) );
		$address    = sanitize_email( $configured );

		if ( '' === $address || ! is_email( $address ) ) {
			return '';
		}

		return $address;
	}

	/**
	 * From header. The display name is quoted when it contains characters
	 * that would split the header.
	 *
	 * @param string $name  Display name, already stripped of line breaks.
	 * @param string $email ReactWoo mailbox.
	 * @return string
	 */
	private static function format_from_header( $name, $email ) {
		if ( preg_match( '/["\\\\,;:]/', $name ) ) {
			$name = '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $name ) . '"';
		}

		return 'From: ' . $name . ' <' . $email . '>';
	}

	/**
	 * Optional email argument. Blank is allowed. Anything else must already be an email.
	 *
	 * @param string $raw     Raw argument.
	 * @param string $message Error message when it is not an email.
	 * @return string|WP_Error
	 */
	private static function optional_email( $raw, $message ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		$email = sanitize_email( $raw );
		if ( ! is_email( $raw ) || '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'rwf_invalid_email', $message );
		}

		return $email;
	}

	/**
	 * Single-line text, capped, with line breaks collapsed.
	 *
	 * @param string $raw   Raw argument.
	 * @param int    $limit Maximum length.
	 * @return string
	 */
	private static function plain_text( $raw, $limit ) {
		$value = sanitize_text_field( (string) $raw );
		$value = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $value ) );
		if ( strlen( $value ) > $limit ) {
			$value = substr( $value, 0, $limit );
		}

		return $value;
	}

	/**
	 * Save optional frontend fields into item meta.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $fields  Field keys without the rwf_ prefix.
	 */
	private static function save_optional_meta_fields( $post_id, $fields ) {
		foreach ( $fields as $field_key ) {
			$request_key = 'rwf_' . $field_key;
			$value       = isset( $_POST[ $request_key ] ) ? wp_unslash( $_POST[ $request_key ] ) : '';

			RWF_CPT::update_meta( $post_id, $field_key, $value );
		}
	}

	/**
	 * Redirect after successful submission.
	 */
	private static function redirect_with_success() {
		wp_safe_redirect(
			add_query_arg(
				'rwf_intake_submitted',
				'1',
				self::get_redirect_url()
			)
		);
		exit;
	}

	/**
	 * Redirect after failed submission.
	 *
	 * @param string $error Error code.
	 */
	private static function redirect_with_error( $error ) {
		wp_safe_redirect(
			add_query_arg(
				'rwf_intake_error',
				sanitize_key( $error ),
				self::get_redirect_url()
			)
		);
		exit;
	}

	/**
	 * Return a safe redirect target.
	 *
	 * @return string
	 */
	private static function get_redirect_url() {
		$redirect = isset( $_POST['rwf_redirect'] ) ? esc_url_raw( wp_unslash( $_POST['rwf_redirect'] ) ) : '';

		return $redirect ? $redirect : home_url( '/' );
	}

	/**
	 * Return current URL without form status query args.
	 *
	 * @return string
	 */
	private static function current_url() {
		$scheme = is_ssl() ? 'https://' : 'http://';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return remove_query_arg( array( 'rwf_intake_submitted', 'rwf_intake_error' ), $scheme . $host . $uri );
	}
}

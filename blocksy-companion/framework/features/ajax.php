<?php

namespace Blocksy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Frontend AJAX router, modeled on WooCommerce's WC_AJAX.
 *
 * Routes registered actions through a real frontend request
 * (`home_url('/')?blocksy_ajax_action=<action>`) so WordPress and every
 * plugin bootstrap with `is_admin() === false` from start to finish —
 * avoiding mid-bootstrap `current_screen` overrides and `admin_init`
 * stripping.
 *
 * Action names are unprefixed (e.g. `get_popup_content`) because the query
 * parameter already namespaces them.
 */
class Ajax {
	const QUERY_ARG = 'blocksy_ajax_action';

	private static $actions         = array();
	private static $hooks_installed = false;

	/**
	 * Register an AJAX action.
	 *
	 * @param string   $action   Unprefixed action name (e.g. `get_popup_content`).
	 * @param callable $callback Handler callback.
	 * @param array    $args     Optional. {
	 *     @type bool $nopriv Whether logged-out visitors can invoke the action. Default true.
	 * }
	 */
	public static function register( $action, $callback, $args = array() ) {
		if ( ! is_string( $action ) || '' === $action ) {
			return;
		}

		$args = wp_parse_args(
			$args,
			array(
				'nopriv' => true,
			)
		);

		self::$actions[ $action ] = array(
			'callback' => $callback,
			'nopriv'   => (bool) $args['nopriv'],
		);

		self::init();
	}

	/**
	 * Return the AJAX endpoint URL (or base URL when $action is empty).
	 *
	 * @param string $action Optional action name.
	 * @return string
	 */
	public static function get_endpoint( $action = '' ) {
		$base = home_url( '/' );

		if ( '' === $action ) {
			return esc_url_raw( $base );
		}

		return esc_url_raw( add_query_arg( self::QUERY_ARG, $action, $base ) );
	}

	/**
	 * Return the allowlisted AJAX action names.
	 *
	 * @return array
	 */
	public static function get_actions() {
		return array_keys( self::$actions );
	}

	private static function init() {
		if ( self::$hooks_installed ) {
			return;
		}

		self::$hooks_installed = true;

		add_filter(
			'blocksy:general:ct-scripts-localizations',
			array( __CLASS__, 'localize_endpoint' )
		);

		add_filter(
			'pll_is_ajax_on_front',
			array( __CLASS__, 'filter_polylang_ajax_on_front' )
		);

		// Dispatch at `parse_request` priority 0: after `plugins_loaded`,
		// `after_setup_theme`, `init` and `wp_loaded` (so block styles,
		// WooCommerce frontend/cart and multilingual state are ready), and
		// before `WP_Query`, `wp` and `template_redirect` (avoiding a homepage
		// query, homepage block pre-output and canonical/maintenance redirects).
		add_action(
			'parse_request',
			array( __CLASS__, 'do_ajax' ),
			0
		);
	}

	public static function localize_endpoint( $data ) {
		$data['blocksy_ajax_url'] = self::get_endpoint();

		return $data;
	}

	public static function filter_polylang_ajax_on_front( $is_ajax_on_front ) {
		if ( $is_ajax_on_front ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_REQUEST['lang'] ) ) {
			return $is_ajax_on_front;
		}

		return '' !== self::get_requested_action();
	}

	public static function do_ajax() {
		$action = self::get_requested_action();

		if ( '' === $action ) {
			return;
		}

		$entry = self::$actions[ $action ];

		self::send_headers();

		add_filter( 'wp_doing_ajax', '__return_true' );

		try {
			if ( $entry['nopriv'] || is_user_logged_in() ) {
				call_user_func( $entry['callback'] );
			}

			wp_die( '0', 400 );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	}

	private static function send_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard cache-plugin opt-out constant
			define( 'DONOTCACHEPAGE', true );
		}

		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard cache-plugin opt-out constant
			define( 'DONOTCACHEOBJECT', true );
		}

		if ( ! defined( 'DONOTCACHEDB' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard cache-plugin opt-out constant
			define( 'DONOTCACHEDB', true );
		}

		if ( ! headers_sent() ) {
			send_origin_headers();
			send_nosniff_header();
			nocache_headers();
			header( 'X-Robots-Tag: noindex' );
			status_header( 200 );
		}
	}

	private static function get_requested_action() {
		if ( is_admin() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_REQUEST[ self::QUERY_ARG ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_text_field(
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_unslash( $_REQUEST[ self::QUERY_ARG ] )
		);

		if ( ! isset( self::$actions[ $action ] ) ) {
			return '';
		}

		return $action;
	}
}

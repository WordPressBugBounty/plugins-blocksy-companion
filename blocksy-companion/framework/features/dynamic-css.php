<?php

namespace Blocksy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DynamicCss {
	private $wp_filesystem = null;

	public function __construct() {
		add_filter(
			'blocksy:dynamic-css:has_files_cache',
			function () {
				if ( is_customize_preview() ) {
					if ( ! wp_doing_ajax() ) {
						return false;
					}
				}

				if ( ! $this->should_use_files() ) {
					return false;
				}

				$theme_paths = $this->maybe_prepare_theme_uploads_path();

				if ( ! $theme_paths ) {
					return false;
				}

				foreach ( $this->get_chunks() as $chunk ) {
					if ( ! $chunk['enabled'] ) {
						continue;
					}

					$file = $theme_paths['css_path'] . '/' . $chunk['filename'];

					if ( ! file_exists( $file ) ) {
						return false;
					}
				}

				return true;
			}
		);

		add_filter(
			'blocksy_performance_end_customizer_options',
			function ( $opts ) {
				$opts['dynamic_css_file'] = array(
					'label'   => __( 'Dynamic CSS Output', 'blocksy-companion' ),
					'type'    => 'ct-radio',
					'value'   => 'file',
					'view'    => 'text',
					'desc'    => __( 'The strategy of outputting the dynamic CSS. File - all the CSS code will be placed in a static file, otherwise it will be placed inline in head.', 'blocksy-companion' ),
					'choices' => array(
						'file'   => __( 'File', 'blocksy-companion' ),
						'inline' => __( 'Inline', 'blocksy-companion' ),
					),
				);

				$opts[ blocksy_companion_theme_functions()->blocksy_rand_md5() ] = array(
					'type' => 'ct-divider',
				);

				return $opts;
			}
		);

		add_filter(
			'blocksy:dynamic-css:global-css-version',
			function ( $version ) {
				return $version . ':' . $this->get_watched_plugins_hash();
			}
		);

		add_action(
			'blocksy:dynamic-css:refresh-caches',
			function () {
				$this->generate_css_files();
			}
		);

		add_action(
			'init',
			function () {
				$this->enqueue_dynamic_css();
			}
		);

		// Needs to run very early.
		// Will catch when the import is done and will refresh the dynamic CSS.
		// All in One WP Migration compatibility.
		add_action(
			'ai1wm_status_import_done',
			function () {
				/**
				 * Fires when the dynamic CSS caches should be invalidated.
				 *
				 * Listeners drop their generated CSS files/transients so the
				 * next request regenerates them.
				 *
				 * @since 1.6.2
				 * @since 1.8.0 Renamed from `blocksy:dynamic-css:regenere_css_files`.
				 */
				do_action( 'blocksy:dynamic-css:refresh-caches' );
			}
		);
	}

	public function should_use_files() {
		return blocksy_companion_theme_functions()->blocksy_get_theme_mod( 'dynamic_css_file', 'file' ) === 'file';
	}

	public function get_chunks() {
		return array(
			array(
				'filename' => 'global.css',
				'context'  => 'files:global',
				'enabled'  => true,
			),
		);
	}

	public function enqueue_dynamic_css() {
		if (
			is_admin()
			||
			is_login()
		) {
			return;
		}

		if ( ! blocksy_companion_theme_functions()->blocksy_has_dynamic_css_in_frontend() ) {
			return;
		}

		$this->maybe_refresh_dynamic_css_on_version_change();

		if ( ! blocksy_companion_theme_functions()->blocksy_has_css_in_files() ) {
			return;
		}

		$theme_paths = $this->maybe_prepare_theme_uploads_path();

		if ( ! $theme_paths ) {
			return;
		}

		foreach ( $this->get_chunks() as $chunk ) {
			if ( ! $chunk['enabled'] ) {
				continue;
			}

			$file = $theme_paths['css_path'] . '/' . $chunk['filename'];
			$url  = $theme_paths['css_url'] . '/' . $chunk['filename'];

			wp_enqueue_style(
				'blocksy-dynamic-' . pathinfo( $chunk['filename'], PATHINFO_FILENAME ),
				set_url_scheme( $url ),
				array(),
				substr( (string) filemtime( $file ), -5, 5 )
			);
		}
	}

	public function generate_css_files() {
		if ( ! $this->should_use_files() ) {
			return false;
		}

		$theme_paths = $this->maybe_prepare_theme_uploads_path(
			array(
				'should_generate' => true,
			)
		);

		if ( ! $theme_paths ) {
			return false;
		}

		$chunks = $this->get_chunks();

		foreach ( $chunks as $chunk ) {
			if ( ! $chunk['enabled'] ) {
				continue;
			}

			$file = $theme_paths['css_path'] . '/' . $chunk['filename'];

			if (
				function_exists( 'blocksy_get_dynamic_css_file_content' )
				&&
				$this->wp_filesystem
			) {
				$this->wp_filesystem->put_contents(
					$file,
					blocksy_get_dynamic_css_file_content( array( 'context' => $chunk['context'] ) )
				);

				clearstatcache( true, $file );
			}
		}
	}

	public function maybe_prepare_theme_uploads_path( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'should_generate' => false,
			)
		);

		require_once ABSPATH . '/wp-admin/includes/file.php';
		WP_Filesystem();

		global $wp_filesystem;

		$this->wp_filesystem = $wp_filesystem;
		$uploads             = wp_upload_dir();

		// Theme folders in `uploads` directory.
		$folders_in_uploads = array(
			'base' => 'blocksy',
			'css'  => 'blocksy/css',
		);

		$theme_paths = array();

		foreach ( $folders_in_uploads as $folder => $path ) {
			// Server path.
			$theme_paths[ $folder . '_path' ] = $uploads['basedir'] . '/' . $path;

			// URL.
			$theme_paths[ $folder . '_url' ] = $uploads['baseurl'] . '/' . $path;
		}

		// Custom css file.

		if ( ! $this->has_direct_access( $theme_paths['css_path'] ) ) {
			return false;
		}

		if ( null === $this->wp_filesystem ) {
			return false;
		}

		if ( $args['should_generate'] ) {
			foreach ( array_keys( $folders_in_uploads ) as $folder ) {
				$path   = $theme_paths[ $folder . '_path' ];
				$parent = dirname( $path );

				if ( $this->wp_filesystem->is_writable( $parent ) ) {
					if ( ! $this->wp_filesystem->is_dir( $path ) ) {
						$this->wp_filesystem->mkdir( $path );
					}
				}
			}
		}

		return $theme_paths;
	}

	public function has_direct_access( $context = null ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();

		/** @var WP_Filesystem_Base $wp_filesystem */
		global $wp_filesystem;

		if ( $wp_filesystem ) {
			if ( 'direct' !== $wp_filesystem->method ) {
				return false;
			} else {
				return true;
			}
		}

		if ( get_filesystem_method( array(), $context ) === 'direct' ) {
			ob_start();

			$creds = request_filesystem_credentials(
				admin_url(),
				'',
				false,
				$context,
				null
			);

			ob_end_clean();

			if ( WP_Filesystem( $creds ) ) {
				return true;
			}
		}

		return false;
	}

	public function get_wp_filesystem() {
		return $this->wp_filesystem;
	}

	public function get_watched_plugins() {
		$has_pro = blocksy_companion_site_has_feature( 'base_pro' );

		$plugins = array(
			'woocommerce'      => class_exists( 'WooCommerce' ) && function_exists( 'is_woocommerce' ),
			'elementor'        => class_exists( '\Elementor\Plugin' ),
			'bbpress'          => class_exists( 'bbPress' ),
			'tutor'            => function_exists( 'tutor' ),
			'buddypress'       => function_exists( 'is_buddypress' ),
			'tribe_events'     => class_exists( 'Tribe__Events__Main' ),
			'eventkoi'         => class_exists( '\EventKoi\Init' ),
			'visual_portfolio' => class_exists( 'Visual_Portfolio' ),
			'companion'        => true,
			'companion_pro'    => $has_pro,
		);

		if ( $has_pro ) {
			$provider = blocksy_companion_theme_functions()->blocksy_get_i18n_provider();

			$plugins['i18n'] = $provider && 'none' !== $provider->get_id();
		}

		/**
		 * Filters the map of plugins whose activation state affects global dynamic CSS.
		 *
		 * Each key identifies a watched plugin or integration and its boolean value
		 * indicates whether it is currently active. Active keys are hashed into a
		 * dynamic CSS version component so caches refresh when watched plugins
		 * activate or deactivate.
		 *
		 * @since 2.1.66
		 *
		 * @param array<string, bool> $plugins Map of watched plugin slug => active state.
		 */
		return apply_filters( 'blocksy:dynamic-css:watched-plugins', $plugins );
	}

	public function get_watched_plugins_hash() {
		$active = array();

		foreach ( $this->get_watched_plugins() as $slug => $is_active ) {
			if ( $is_active ) {
				$active[] = (string) $slug;
			}
		}

		sort( $active );
		$active = array_values( array_unique( $active ) );

		return substr( md5( implode( ',', $active ) ), 0, 8 );
	}

	public function maybe_refresh_dynamic_css_on_version_change() {
		if (
			wp_installing()
			||
			is_customize_preview()
			||
			wp_doing_cron()
			||
			( defined( 'WP_CLI' ) && WP_CLI )
		) {
			return;
		}

		$is_up_to_date = $this->is_global_css_up_to_date();

		if ( null === $is_up_to_date || $is_up_to_date ) {
			return;
		}

		/**
		 * Fires when the dynamic CSS caches should be invalidated.
		 *
		 * Listeners drop their generated CSS files/transients so the
		 * next request regenerates them.
		 *
		 * @since 1.6.2
		 * @since 1.8.0 Renamed from `blocksy:dynamic-css:regenere_css_files`.
		 */
		do_action( 'blocksy:dynamic-css:refresh-caches' );
	}

	protected function is_global_css_up_to_date() {
		return blocksy_companion_theme_functions()->blocksy_is_global_dynamic_css_up_to_date();
	}
}

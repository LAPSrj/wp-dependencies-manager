<?php
/**
 * WP Dependencies Manager
 *
 * A lightweight class to add to WordPress plugins or themes to automatically install
 * required plugin dependencies. Uses a JSON config file to declare plugin dependencies.
 * It can install a plugin from w.org, GitHub, Bitbucket, GitLab, Gitea or direct URL.
 *
 * Based on WP Dependency Installer by Andy Fragen, Matt Gibbs, Raruto.
 *
 * @package   WP_Dependencies_Manager
 * @author    Andy Fragen, Matt Gibbs, Raruto
 * @license   MIT
 * @link      https://github.com/afragen/wp-dependency-installer
 */

/**
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! class_exists( 'WP_Dependencies_Manager' ) ) {
	/**
	 * Class WP_Dependencies_Manager
	 */
	class WP_Dependencies_Manager {
		/**
		 * Holds the JSON file contents.
		 *
		 * @var array $config
		 */
		private $config;

		/**
		 * Holds the current dependency's slug.
		 *
		 * @var string $current_slug
		 */
		private $current_slug;

		/**
		 * Holds the calling plugin/theme file path.
		 *
		 * @var string $source
		 */
		private static $caller;

		/**
		 * Holds the calling plugin/theme slug.
		 *
		 * @var string $source
		 */
		private static $source;


		/**
		 * Factory.
		 *
		 * @param string $caller File path to calling plugin/theme.
		 */
		public static function instance( $caller = false ) {
			static $instance = null;
			if ( null === $instance ) {
				$instance = new self();
			}
			self::$caller = $caller;
			self::$source = ! $caller ? false : basename( $caller );

			return $instance;
		}

		/**
		 * Private constructor.
		 */
		private function __construct() {
			$this->config = [];
		}

		/**
		 * Load hooks.
		 *
		 * @return void
		 */
		public function load_hooks() {
			// get_plugins(), is_plugin_active() etc. Core only loads this on every request since WP 6.8.
			require_once ABSPATH . 'wp-admin/includes/plugin.php';

			add_action( 'admin_init', [ $this, 'admin_init' ] );
			add_action( 'admin_init', [ $this, 'handle_admin_page_actions' ] );
			add_action( 'admin_menu', [ $this, 'admin_menu' ] );
			add_action( 'admin_notices', [ $this, 'admin_notices' ] );
			add_action( 'network_admin_notices', [ $this, 'admin_notices' ] );
			add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
			add_filter( 'http_request_args', [ $this, 'add_basic_auth_headers' ], 15, 2 );
		}

		/**
		 * Let's get going.
		 * First load data from wp-dependencies.json if present.
		 * Then load hooks needed to run.
		 *
		 * @param string $caller Path to plugin or theme calling the framework.
		 *
		 * @return self
		 */
		public function run( $caller = false ) {
			$caller = ! $caller ? self::$caller : $caller;
			$config = $this->json_file_decode( $caller . '/wp-dependencies.json' );
			if ( ! empty( $config ) ) {
				$this->register( $config, $caller );
			}
			if ( ! empty( $this->config ) ) {
				$this->load_hooks();
			}

			return $this;
		}

		/**
		 * Decode JSON config data from a file.
		 *
		 * @param string $json_path File path to JSON config file.
		 *
		 * @return bool|array $config
		 */
		public function json_file_decode( $json_path ) {
			$config = [];
			if ( file_exists( $json_path ) ) {
				$config = file_get_contents( $json_path );
				$config = json_decode( $config, true );
			}

			return $config;
		}

		/**
		 * Register dependencies (supports multiple instances).
		 *
		 * @param array  $config JSON config as array.
		 * @param string $caller Path to plugin or theme calling the framework.
		 *
		 * @return self
		 */
		public function register( $config, $caller = false ) {
			$caller_path = $caller ? $caller : self::$caller;
			$source      = ! self::$source ? basename( $caller ) : self::$source;
			foreach ( $config as $dependency ) {
				// Save a reference of current dependent plugin.
				$dependency['source']    = $source;
				$dependency['sources'][] = $source;
				$dependency['caller']    = $caller_path;
				$slug                    = $dependency['slug'];
				$dependency['nonce']     = \wp_create_nonce( 'wp-dependency-installer_' . $slug );

				// Keep a reference of all dependent plugins.
				if ( isset( $this->config[ $slug ] ) ) {
					$dependency['sources'] = array_merge( $this->config[ $slug ]['sources'], $dependency['sources'] );
				}
				// Update config.
				if ( ! isset( $this->config[ $slug ] ) || $this->is_required( $dependency ) ) {
					$this->config[ $slug ] = $dependency;
				}
			}

			return $this;
		}

		/**
		 * Process the registered dependencies.
		 */
		private function apply_config() {
			foreach ( $this->config as $dependency ) {
				$download_link = null;
				$base          = null;
				$uri           = $dependency['uri'];
				$slug          = $dependency['slug'];
				$uri_args      = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				$port          = isset( $uri_args['port'] ) ? $uri_args['port'] : null;
				$api           = isset( $uri_args['host'] ) ? $uri_args['host'] : null;
				$api           = ! $port ? $api : "{$api}:{$port}";
				$scheme        = isset( $uri_args['scheme'] ) ? $uri_args['scheme'] : null;
				$scheme        = null !== $scheme ? $scheme . '://' : 'https://';
				$path          = isset( $uri_args['path'] ) ? $uri_args['path'] : null;
				$owner_repo    = str_replace( '.git', '', trim( $path, '/' ) );

				switch ( $dependency['host'] ) {
					case 'github':
						$base          = null === $api || 'github.com' === $api ? 'api.github.com' : $api;
						$download_link = "{$scheme}{$base}/repos/{$owner_repo}/zipball/{$dependency['branch']}";
						break;
					case 'bitbucket':
						$base          = null === $api || 'bitbucket.org' === $api ? 'bitbucket.org' : $api;
						$download_link = "{$scheme}{$base}/{$owner_repo}/get/{$dependency['branch']}.zip";
						break;
					case 'gitlab':
						$base          = null === $api || 'gitlab.com' === $api ? 'gitlab.com' : $api;
						$project_id    = rawurlencode( $owner_repo );
						$download_link = "{$scheme}{$base}/api/v4/projects/{$project_id}/repository/archive.zip";
						$download_link = add_query_arg( 'sha', $dependency['branch'], $download_link );
						break;
					case 'gitea':
						$download_link = "{$scheme}{$api}/api/v1/repos/{$owner_repo}/archive/{$dependency['branch']}.zip";
						break;
					case 'wordpress':  // phpcs:ignore WordPress.WP.CapitalPDangit.Misspelled
						$download_link = $this->get_dot_org_latest_download( basename( $owner_repo ) );
						break;
					case 'direct':
						$download_link = filter_var( $uri, FILTER_VALIDATE_URL );
						break;
					case 'local':
						$caller_dir    = isset( $dependency['caller'] ) ? $dependency['caller'] : '';
						$download_link = trailingslashit( $caller_dir ) . $uri;
						break;
				}

				/**
				 * Allow filtering of download link for dependency configuration.
				 *
				 * @since 1.4.11
				 *
				 * @param string $download_link Download link.
				 * @param array  $dependency    Dependency configuration.
				 */
				$dependency['download_link'] = apply_filters( 'wp_dependency_download_link', $download_link, $dependency );

				/**
				 * Allow filtering of individual dependency config.
				 *
				 * @since 3.0.0
				 *
				 * @param array  $dependency    Dependency configuration.
				 */
				$this->config[ $slug ] = apply_filters( 'wp_dependency_config', $dependency );
			}
		}

		/**
		 * Get lastest download link from WordPress API.
		 *
		 * @param  string $slug Plugin slug.
		 * @return string $download_link
		 */
		private function get_dot_org_latest_download( $slug ) {
			$download_link = get_site_transient( 'wpdi-' . md5( $slug ) );

			if ( ! $download_link ) {
				$url           = 'https://api.wordpress.org/plugins/info/1.2/';
				$url           = add_query_arg(
					[
						'action'                        => 'plugin_information',
						rawurlencode( 'request[slug]' ) => $slug,
					],
					$url
				);
				$response      = wp_remote_get( $url );
				$response      = json_decode( wp_remote_retrieve_body( $response ) );
				$download_link = empty( $response )
					? "https://downloads.wordpress.org/plugin/{$slug}.zip"
					: $response->download_link;

				set_site_transient( 'wpdi-' . md5( $slug ), $download_link, DAY_IN_SECONDS );
			}

			return $download_link;
		}

		/**
		 * Determine if dependency is active or installed.
		 */
		public function admin_init() {
			// Get the gears turning.
			$this->apply_config();

			// Generate admin notices.
			foreach ( $this->config as $slug => $dependency ) {
				$is_required = $this->is_required( $dependency );

				if ( $is_required ) {
					$this->modify_plugin_row( $slug );
				}

				if ( ! wp_verify_nonce( $dependency['nonce'], 'wp-dependency-installer_' . $slug ) ) {
					return false;
				}

				// Auto-install and activate required plugins.
				if ( $is_required ) {
					if ( ! $this->is_installed( $slug ) ) {
						$this->install( $slug );
					} elseif ( ! $this->is_active( $slug ) ) {
						$this->activate( $slug );
					}
				}
			}
		}

		/**
		 * Check if a dependency is currently required.
		 *
		 * @param string|array $plugin Plugin dependency slug or config.
		 *
		 * @return boolean True if required. Default: False
		 */
		public function is_required( &$plugin ) {
			if ( empty( $this->config ) ) {
				return false;
			}
			if ( is_string( $plugin ) && isset( $this->config[ $plugin ] ) ) {
				$dependency = &$this->config[ $plugin ];
			} else {
				$dependency = &$plugin;
			}
			if ( isset( $dependency['required'] ) ) {
				return true === $dependency['required'] || 'true' === $dependency['required'];
			}
			if ( isset( $dependency['optional'] ) ) {
				return false === $dependency['optional'] || 'false' === $dependency['optional'];
			}

			return false;
		}

		/**
		 * Is dependency installed?
		 *
		 * @param string $slug Plugin slug.
		 *
		 * @return boolean
		 */
		public function is_installed( $slug ) {
			$plugins = get_plugins();

			return isset( $plugins[ $slug ] );
		}

		/**
		 * Is dependency active?
		 *
		 * @param string $slug Plugin slug.
		 *
		 * @return boolean
		 */
		public function is_active( $slug ) {
			return is_plugin_active( $slug );
		}

		/**
		 * Install and activate dependency.
		 *
		 * @param string $slug Plugin slug.
		 *
		 * @return bool|array false or Message.
		 */
		public function install( $slug ) {
			if ( $this->is_installed( $slug ) || ! current_user_can( 'update_plugins' ) ) {
				return false;
			}

			// The upgrader needs WP_Filesystem() etc., which outside wp-admin (REST, cron, CLI) nothing loads.
			require_once ABSPATH . 'wp-admin/includes/file.php';

			// Without direct access or stored FTP/SSH credentials the upgrader fails as "download failed".
			if ( 'direct' !== get_filesystem_method() ) {
				ob_start();
				$credentials = request_filesystem_credentials( self_admin_url() );
				ob_end_clean();

				if ( ! $credentials ) {
					return [
						'status'  => 'error',
						'message' => esc_html__( 'The filesystem is currently unavailable for managing plugins.' ),
					];
				}
			}

			$this->current_slug = $slug;
			add_filter( 'upgrader_source_selection', [ $this, 'upgrader_source_selection' ], 10, 2 );

			$skin     = new WP_Dependencies_Manager_Skin(
				[
					'type'  => 'plugin',
					'nonce' => wp_nonce_url( $this->config[ $slug ]['download_link'] ),
				]
			);
			$upgrader = new Plugin_Upgrader( $skin );
			$result   = $upgrader->install( $this->config[ $slug ]['download_link'] );

			if ( is_wp_error( $result ) ) {
				return [
					'status'  => 'error',
					'message' => $result->get_error_message(),
				];
			}

			if ( null === $result ) {
				return [
					'status'  => 'error',
					'message' => esc_html__( 'Plugin download failed' ),
				];
			}

			wp_cache_flush();
			if ( $this->is_required( $slug ) ) {
				$result = $this->activate( $slug );
				if ( ! is_wp_error( $result ) && 'error' !== $result['status'] ) {
					return [
						'status'  => 'updated',
						'slug'    => $slug,
						/* translators: %s: Plugin name */
						'message' => sprintf( esc_html__( '%s has been installed and activated.' ), $this->config[ $slug ]['name'] ),
						'source'  => $this->config[ $slug ]['source'],
					];
				}
			}

			if ( is_wp_error( $result ) || ( true !== $result && 'error' === $result['status'] ) ) {
				return $result;
			}

			return [
				'status'  => 'updated',
				/* translators: %s: Plugin name */
				'message' => sprintf( esc_html__( '%s has been installed.' ), $this->config[ $slug ]['name'] ),
				'source'  => $this->config[ $slug ]['source'],
			];
		}

		/**
		 * Activate dependency.
		 *
		 * @param string $slug Plugin slug.
		 *
		 * @return array Message.
		 */
		public function activate( $slug ) {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return new WP_Error( 'wpdi_activate_plugins', __( 'Current user cannot activate plugins.' ), $this->config[ $slug ]['name'] );
			}

			// network activate only if on network admin pages.
			$result = is_network_admin() ? activate_plugin( $slug, null, true ) : activate_plugin( $slug );

			if ( is_wp_error( $result ) ) {
				return [
					'status'  => 'error',
					'message' => $result->get_error_message(),
				];
			}

			return [
				'status'  => 'updated',
				'slug'    => $slug,
				/* translators: %s: Plugin name */
				'message' => sprintf( esc_html__( '%s has been activated.' ), $this->config[ $slug ]['name'] ),
				'source'  => $this->config[ $slug ]['source'],
			];
		}

		/**
		 * Register the Dependencies admin page under Plugins menu.
		 *
		 * @return void
		 */
		public function admin_menu() {
			if ( ! current_user_can( 'install_plugins' ) ) {
				return;
			}

			$count = 0;
			foreach ( $this->config as $slug => $dependency ) {
				if ( ! $this->is_active( $slug ) ) {
					$count++;
				}
			}

			$menu_title = __( 'Dependencies' );
			if ( $count > 0 ) {
				$menu_title .= sprintf( ' <span class="update-plugins count-%1$d"><span class="plugin-count">%1$d</span></span>', $count );
			}

			add_plugins_page(
				__( 'Dependencies' ),
				$menu_title,
				'install_plugins',
				'wp-dependencies-manager',
				[ $this, 'render_admin_page' ]
			);
		}

		/**
		 * Process bulk actions from the dependencies admin page.
		 * Runs on admin_init before any output so redirects work.
		 *
		 * @return void
		 */
		public function handle_admin_page_actions() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! isset( $_REQUEST['page'] ) || 'wp-dependencies-manager' !== $_REQUEST['page'] ) {
				return;
			}

			// Bulk actions come via POST, row actions via GET.
			$action = false;
			$slugs  = [];

			if ( isset( $_POST['action'] ) && '-1' !== $_POST['action'] ) {
				$action = sanitize_key( $_POST['action'] );
				$slugs  = isset( $_POST['checked'] ) ? array_map( 'sanitize_text_field', (array) $_POST['checked'] ) : [];
				check_admin_referer( 'bulk-dependencies' );
			} elseif ( isset( $_POST['action2'] ) && '-1' !== $_POST['action2'] ) {
				$action = sanitize_key( $_POST['action2'] );
				$slugs  = isset( $_POST['checked'] ) ? array_map( 'sanitize_text_field', (array) $_POST['checked'] ) : [];
				check_admin_referer( 'bulk-dependencies' );
			} elseif ( isset( $_GET['action'] ) && isset( $_GET['checked'] ) ) {
				$action = sanitize_key( $_GET['action'] );
				$slugs  = array_map( 'sanitize_text_field', (array) $_GET['checked'] );
				check_admin_referer( 'bulk-dependencies' );
			}

			if ( ! $action ) {
				return;
			}

			if ( empty( $slugs ) ) {
				return;
			}

			// Only process valid slugs from our config.
			$valid_slugs = array_keys( $this->config );
			$slugs       = array_intersect( $slugs, $valid_slugs );

			if ( empty( $slugs ) ) {
				return;
			}

			$results = [];

			foreach ( $slugs as $slug ) {
				switch ( $action ) {
					case 'install':
						if ( current_user_can( 'install_plugins' ) && ! $this->is_installed( $slug ) ) {
							$result = $this->install( $slug );
							if ( ! is_wp_error( $result ) && false !== $result ) {
								$results[] = $result;
							}
						}
						break;
					case 'activate':
						if ( current_user_can( 'activate_plugins' ) && $this->is_installed( $slug ) && ! $this->is_active( $slug ) ) {
							$result = $this->activate( $slug );
							if ( ! is_wp_error( $result ) ) {
								$results[] = $result;
							}
						}
						break;
				}
			}

			// Store results for display after redirect.
			if ( ! empty( $results ) ) {
				set_transient( 'wpdm_admin_page_results', $results, 30 );
			}

			// Redirect to avoid resubmission.
			wp_safe_redirect( admin_url( 'plugins.php?page=wp-dependencies-manager&action_performed=' . $action ) );
			exit;
		}

		/**
		 * Render the Dependencies admin page.
		 *
		 * @return void
		 */
		public function render_admin_page() {
			// Show result messages from redirected actions.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['action_performed'] ) ) {
				$results = get_transient( 'wpdm_admin_page_results' );
				if ( ! empty( $results ) ) {
					delete_transient( 'wpdm_admin_page_results' );
					$messages = [
						'error'   => [],
						'success' => [],
					];
					foreach ( $results as $result ) {
						if ( isset( $result['message'] ) ) {
							$type                = isset( $result['status'] ) && 'error' === $result['status'] ? 'error' : 'success';
							$messages[ $type ][] = esc_html( $result['message'] );
						}
					}
					foreach ( $messages as $type => $lines ) {
						if ( ! empty( $lines ) ) {
							echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>';
							echo wp_kses_post( implode( '<br>', $lines ) );
							echo '</p></div>';
						}
					}
				}
			}

			$table = new WP_Dependencies_Manager_List_Table( $this );
			$table->prepare_items();

			echo '<div class="wrap">';
			echo '<h1>' . esc_html__( 'Dependencies' ) . '</h1>';

			$table->views();

			echo '<form method="post">';
			echo '<input type="hidden" name="page" value="wp-dependencies-manager" />';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$plugin_status = isset( $_GET['plugin_status'] ) ? sanitize_key( $_GET['plugin_status'] ) : 'all';
			echo '<input type="hidden" name="plugin_status" value="' . esc_attr( $plugin_status ) . '" />';
			wp_nonce_field( 'bulk-dependencies' );
			$table->display();
			echo '</form>';
			echo '</div>';
		}

		/**
		 * Correctly rename dependency for activation.
		 *
		 * @param string $source        Path fo $source.
		 * @param string $remote_source Path of $remote_source.
		 *
		 * @return string $new_source
		 */
		public function upgrader_source_selection( $source, $remote_source ) {
			$new_source = trailingslashit( $remote_source ) . dirname( $this->current_slug );
			$this->move_dir( $source, $new_source, true );

			return trailingslashit( $new_source );
		}

		/**
		 * Moves a directory from one location to another via the rename() PHP function.
		 * If the renaming failed, falls back to copy_dir().
		 *
		 * Assumes that WP_Filesystem() has already been called and setup.
		 *
		 * @since 6.2.0
		 *
		 * @global WP_Filesystem_Base $wp_filesystem WordPress filesystem subclass.
		 *
		 * @param string $from      Source directory.
		 * @param string $to        Destination directory.
		 * @param bool   $overwrite Overwrite destination.
		 *                          Default is false.
		 * @return bool|WP_Error True on success, False or WP_Error on failure.
		 */
		private function move_dir( $from, $to, $overwrite = false ) {
			global $wp_filesystem;

			if ( trailingslashit( strtolower( $from ) ) === trailingslashit( strtolower( $to ) ) ) {
				return new \WP_Error( 'source_destination_same_move_dir', __( 'The source and destination are the same.' ) );
			}

			if ( $wp_filesystem->exists( $to ) ) {
				if ( ! $overwrite ) {
					return new \WP_Error( 'destination_already_exists_move_dir', __( 'The destination folder already exists.' ), $to );
				} elseif ( ! $wp_filesystem->delete( $to, true ) ) {
					// Can't overwrite if the destination couldn't be deleted.
					return new \WP_Error( 'destination_not_deleted_move_dir', __( 'The destination directory already exists and could not be removed.' ) );
				}
			}

			$result = false;

			if ( 'direct' === $wp_filesystem->method ) {
				if ( $wp_filesystem->delete( $to, true ) ) {
					$result = @rename( $from, $to );
				}
			} else {
				// Non-direct filesystems use some version of rename without a fallback.
				$result = $wp_filesystem->move( $from, $to, $overwrite );
			}

			if ( $result ) {
				/*
				 * When using an environment with shared folders,
				 * there is a delay in updating the filesystem's cache.
				 *
				 * This is a known issue in environments with a VirtualBox provider.
				 *
				 * A 200ms delay gives time for the filesystem to update its cache,
				 * prevents "Operation not permitted", and "No such file or directory" warnings.
				 *
				 * This delay is used in other projects, including Composer.
				 * @link https://github.com/composer/composer/blob/main/src/Composer/Util/Platform.php#L228-L233
				 */
				usleep( 200000 );
				$this->wp_opcache_invalidate_directory( $to );
			}

			if ( ! $result ) {
				if ( ! $wp_filesystem->is_dir( $to ) ) {
					if ( ! $wp_filesystem->mkdir( $to, FS_CHMOD_DIR ) ) {
						return new \WP_Error( 'mkdir_failed_move_dir', __( 'Could not create directory.' ), $to );
					}
				}

				$result = copy_dir( $from, $to, [ basename( $to ) ] );

				// Clear the source directory.
				if ( ! is_wp_error( $result ) ) {
					$wp_filesystem->delete( $from, true );
				}
			}

			return $result;
		}


		/**
		 * Attempts to clear the opcode cache for a directory of files.
		 *
		 * @since 6.2.0
		 *
		 * @see wp_opcache_invalidate()
		 * @link https://www.php.net/manual/en/function.opcache-invalidate.php
		 * @global WP_Filesystem_Base $wp_filesystem WordPress filesystem subclass.
		 *
		 * @param string $dir The path to the directory for which the opcode cache is to be cleared.
		 */
		private function wp_opcache_invalidate_directory( $dir ) {
			global $wp_filesystem;

			if ( ! is_string( $dir ) || '' === trim( $dir ) ) {
				if ( WP_DEBUG ) {
					$error_message = sprintf(
						/* translators: %s: The function name. */
						__( '%s expects a non-empty string.' ),
						'<code>wp_opcache_invalidate_directory()</code>'
					);
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
					trigger_error( $error_message );
				}
				return;
			}

			$dirlist = $wp_filesystem->dirlist( $dir, false, true );

			if ( empty( $dirlist ) ) {
				return;
			}

			/*
			 * Recursively invalidate opcache of files in a directory.
			 *
			 * WP_Filesystem_*::dirlist() returns an array of file and directory information.
			 *
			 * This does not include a path to the file or directory.
			 * To invalidate files within sub-directories, recursion is needed
			 * to prepend an absolute path containing the sub-directory's name.
			 *
			 * @param array  $dirlist Array of file/directory information from WP_Filesystem_Base::dirlist(),
			 *                        with sub-directories represented as nested arrays.
			 * @param string $path    Absolute path to the directory.
			 */
			$invalidate_directory = static function( $dirlist, $path ) use ( &$invalidate_directory ) {
				$path = trailingslashit( $path );

				foreach ( $dirlist as $name => $details ) {
					if ( 'f' === $details['type'] ) {
						wp_opcache_invalidate( $path . $name, true );
						continue;
					}

					if ( is_array( $details['files'] ) && ! empty( $details['files'] ) ) {
						$invalidate_directory( $details['files'], $path . $name );
					}
				}
			};

			$invalidate_directory( $dirlist, $dir );
		}

		/**
		 * Display a single consolidated admin notice for all dependencies.
		 *
		 * @return bool/string false or Admin notice.
		 */
		public function admin_notices() {
			if ( ! current_user_can( 'update_plugins' ) ) {
				return false;
			}

			$required_not_installed    = [];
			$required_inactive         = [];
			$recommended_not_installed = [];
			$recommended_inactive      = [];

			foreach ( $this->config as $slug => $dependency ) {
				if ( $this->is_active( $slug ) ) {
					continue;
				}

				$name        = isset( $dependency['name'] ) ? $dependency['name'] : dirname( $slug );
				$name_bold   = '<strong>' . esc_html( $name ) . '</strong>';
				$is_required = $this->is_required( $dependency );

				if ( ! $this->is_installed( $slug ) ) {
					if ( $is_required ) {
						$required_not_installed[] = $name_bold;
					} else {
						$recommended_not_installed[] = $name_bold;
					}
				} else {
					if ( $is_required ) {
						$required_inactive[] = $name_bold;
					} else {
						$recommended_inactive[] = $name_bold;
					}
				}
			}

			$has_items = ! empty( $required_not_installed ) || ! empty( $required_inactive )
				|| ! empty( $recommended_not_installed ) || ! empty( $recommended_inactive );

			if ( ! $has_items ) {
				return false;
			}

			$deps_url = admin_url( 'plugins.php?page=wp-dependencies-manager' );
			$lines    = [];

			if ( ! empty( $required_not_installed ) ) {
				$lines[] = sprintf(
					/* translators: %s: comma-separated list of plugin names */
					__( 'The following required plugins are not installed: %s.' ),
					implode( ', ', $required_not_installed )
				);
			}

			if ( ! empty( $required_inactive ) ) {
				$lines[] = sprintf(
					/* translators: %s: comma-separated list of plugin names */
					__( 'The following required plugins are installed but not active: %s.' ),
					implode( ', ', $required_inactive )
				);
			}

			if ( ! empty( $recommended_not_installed ) ) {
				$lines[] = sprintf(
					/* translators: %s: comma-separated list of plugin names */
					__( 'The following recommended plugins are not installed: %s.' ),
					implode( ', ', $recommended_not_installed )
				);
			}

			if ( ! empty( $recommended_inactive ) ) {
				$lines[] = sprintf(
					/* translators: %s: comma-separated list of plugin names */
					__( 'The following recommended plugins are installed but not active: %s.' ),
					implode( ', ', $recommended_inactive )
				);
			}

			$lines[] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $deps_url ),
				esc_html__( 'Manage dependencies &rarr;' )
			);

			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				wp_kses_post( implode( '<br>', $lines ) )
			);
		}

		/**
		 * Register REST API routes for managing declared dependencies.
		 *
		 * Exposes install/activate for all sources this library supports
		 * (GitHub, Bitbucket, GitLab, Gitea, direct URL, local ZIP, wordpress.org),
		 * unlike core's wp/v2/plugins endpoint which only installs from wordpress.org.
		 *
		 * Routes are scoped to declared dependencies only, so this is not a
		 * general-purpose "install any plugin" endpoint.
		 *
		 * @return void
		 */
		public function register_rest_routes() {
			$namespace = 'wp-dependencies-manager/v1';

			register_rest_route(
				$namespace,
				'/dependencies',
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'rest_list' ],
					'permission_callback' => static function () {
						return current_user_can( 'install_plugins' );
					},
				]
			);

			register_rest_route(
				$namespace,
				'/dependencies/install',
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'rest_install' ],
					'permission_callback' => static function () {
						return current_user_can( 'install_plugins' ) && current_user_can( 'update_plugins' );
					},
					'args'                => [
						'slug' => [
							'required' => true,
							'type'     => 'string',
						],
					],
				]
			);

			register_rest_route(
				$namespace,
				'/dependencies/activate',
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'rest_activate' ],
					'permission_callback' => static function () {
						return current_user_can( 'activate_plugins' );
					},
					'args'                => [
						'slug' => [
							'required' => true,
							'type'     => 'string',
						],
					],
				]
			);
		}

		/**
		 * REST: list declared dependencies with their install/active status.
		 *
		 * @return WP_REST_Response
		 */
		public function rest_list() {
			// Resolve download links etc., as admin_init does.
			$this->apply_config();

			$dependencies = [];
			foreach ( $this->config as $slug => $dependency ) {
				$dependencies[] = [
					'slug'      => $slug,
					'name'      => isset( $dependency['name'] ) ? $dependency['name'] : $slug,
					'required'  => $this->is_required( $dependency ),
					'installed' => $this->is_installed( $slug ),
					'active'    => $this->is_active( $slug ),
				];
			}

			return rest_ensure_response( $dependencies );
		}

		/**
		 * REST: install (and activate, if required) a declared dependency.
		 *
		 * @param WP_REST_Request $request Request object.
		 *
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_install( $request ) {
			$slug = $request->get_param( 'slug' );

			if ( ! isset( $this->config[ $slug ] ) ) {
				return new \WP_Error(
					'wpdm_unknown_dependency',
					__( 'Unknown dependency.' ),
					[ 'status' => 404 ]
				);
			}

			// Resolve download link for the requested slug before installing.
			$this->apply_config();

			$result = $this->install( $slug );

			// install() returns false when already installed or the user lacks caps.
			if ( false === $result ) {
				return new \WP_Error(
					'wpdm_install_unavailable',
					__( 'Dependency is already installed or you do not have permission to install it.' ),
					[ 'status' => 409 ]
				);
			}

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( isset( $result['status'] ) && 'error' === $result['status'] ) {
				return new \WP_Error(
					'wpdm_install_failed',
					isset( $result['message'] ) ? $result['message'] : __( 'Plugin installation failed.' ),
					[ 'status' => 500 ]
				);
			}

			return rest_ensure_response( $result );
		}

		/**
		 * REST: activate a declared dependency.
		 *
		 * @param WP_REST_Request $request Request object.
		 *
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_activate( $request ) {
			$slug = $request->get_param( 'slug' );

			if ( ! isset( $this->config[ $slug ] ) ) {
				return new \WP_Error(
					'wpdm_unknown_dependency',
					__( 'Unknown dependency.' ),
					[ 'status' => 404 ]
				);
			}

			if ( ! $this->is_installed( $slug ) ) {
				return new \WP_Error(
					'wpdm_not_installed',
					__( 'Dependency is not installed.' ),
					[ 'status' => 409 ]
				);
			}

			$result = $this->activate( $slug );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( isset( $result['status'] ) && 'error' === $result['status'] ) {
				return new \WP_Error(
					'wpdm_activate_failed',
					isset( $result['message'] ) ? $result['message'] : __( 'Plugin activation failed.' ),
					[ 'status' => 500 ]
				);
			}

			return rest_ensure_response( $result );
		}

		/**
		 * Make modifications to plugin row.
		 *
		 * @param string $plugin_file Plugin file.
		 */
		private function modify_plugin_row( $plugin_file ) {
			add_filter( 'network_admin_plugin_action_links_' . $plugin_file, [ $this, 'unset_action_links' ], 10, 2 );
			add_filter( 'plugin_action_links_' . $plugin_file, [ $this, 'unset_action_links' ], 10, 2 );
			add_action( 'after_plugin_row_' . $plugin_file, [ $this, 'modify_plugin_row_elements' ] );
		}

		/**
		 * Unset plugin action links so required plugins can't be removed or deactivated.
		 *
		 * @param array  $actions     Action links.
		 * @param string $plugin_file Plugin file.
		 *
		 * @return mixed
		 */
		public function unset_action_links( $actions, $plugin_file ) {
			unset( $actions['delete'], $actions['deactivate'] );

			return $actions;
		}

		/**
		 * Modify the plugin row elements.
		 *
		 * @param string $plugin_file Plugin file.
		 *
		 * @return void
		 */
		public function modify_plugin_row_elements( $plugin_file ) {
			print '<script>';
			/**
			 * Allow to display additional row meta info of required plugin.
			 *
			 * @since 3.0.0
			 *
			 * @param bool $display show plugin row meta.
			 */
			if ( apply_filters( 'wp_dependency_required_row_meta', true ) ) {
				print 'jQuery("tr[data-plugin=\'' . esc_attr( $plugin_file ) . '\'] .plugin-version-author-uri").append("<br><br><strong>' . esc_html__( 'Required by:' ) . '</strong> ' . esc_html( $this->get_dependency_sources( $plugin_file ) ) . '");';
			}
			print 'jQuery(".inactive[data-plugin=\'' . esc_attr( $plugin_file ) . '\']").attr("class", "active");';
			print 'jQuery(".active[data-plugin=\'' . esc_attr( $plugin_file ) . '\'] .check-column input").remove();';
			print '</script>';
		}

		/**
		 * Get formatted string of dependent plugins.
		 *
		 * @param string $plugin_file Plugin file.
		 *
		 * @return string $dependents
		 */
		private function get_dependency_sources( $plugin_file ) {
			// Remove empty values from $sources.
			$sources = array_filter( $this->config[ $plugin_file ]['sources'] );
			$sources = array_map( [ $this, 'get_dismiss_label' ], $sources );
			$sources = implode( ', ', $sources );

			return $sources;
		}

		/**
		 * Get formatted source string for text usage.
		 *
		 * @param string $source plugin source.
		 *
		 * @return string friendly plugin name.
		 */
		private function get_dismiss_label( $source ) {
			$label = str_replace( '-', ' ', $source );
			$label = ucwords( $label );
			$label = str_ireplace( 'wp ', 'WP ', $label );

			/**
			 * Filters the dismissal notice label
			 *
			 * @since 3.0.0
			 *
			 * @param  string $label  Default dismissal notice string.
			 * @param  string $source Plugin slug of calling plugin.
			 * @return string Dismissal notice string.
			 */
			return apply_filters( 'wp_dependency_dismiss_label', $label, $source );
		}

		/**
		 * Get the configuration.
		 *
		 * @since 1.4.11
		 *
		 * @param string $slug Plugin slug.
		 * @param string $key Dependency key.
		 *
		 * @return mixed|array The configuration.
		 */
		public function get_config( $slug = '', $key = '' ) {
			if ( empty( $slug ) && empty( $key ) ) {
				return $this->config;
			} elseif ( empty( $key ) ) {
				return isset( $this->config[ $slug ] ) ? $this->config[ $slug ] : null;
			} else {
				return isset( $this->config[ $slug ][ $key ] ) ? $this->config[ $slug ][ $key ] : null;
			}
		}

		/**
		 * Add Basic Auth headers for authentication.
		 *
		 * @param array  $args HTTP header args.
		 * @param string $url  URL.
		 *
		 * @return array $args
		 */
		public function add_basic_auth_headers( $args, $url ) {
			if ( null === $this->current_slug ) {
				return $args;
			}
			$package = $this->config[ $this->current_slug ];
			$host    = $package['host'];
			$token   = empty( $package['token'] ) ? false : $package['token'];

			if ( $token && $url === $package['download_link'] ) {
				if ( 'bitbucket' === $host ) {
					// Bitbucket token must be in the form of 'username:password'.
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					$args['headers']['Authorization'] = 'Basic ' . base64_encode( $token );
				}
				if ( 'github' === $host || 'gitea' === $host ) {
					$args['headers']['Authorization'] = 'token ' . $token;
				}
				if ( 'gitlab' === $host ) {
					$args['headers']['Authorization'] = 'Bearer ' . $token;
				}
			}

			// dot org should not have auth header.
			// phpcs:ignore WordPress.WP.CapitalPDangit.Misspelled
			if ( 'wordpress' === $host ) {
				unset( $args['headers']['Authorization'] );
			}
			remove_filter( 'http_request_args', [ $this, 'add_basic_auth_headers' ] );

			return $args;
		}
	}
}

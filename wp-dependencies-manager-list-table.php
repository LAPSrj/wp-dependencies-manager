<?php
/**
 * WP Dependencies Manager List Table
 *
 * Extends WP_List_Table to display registered plugin dependencies
 * with their current status and available actions.
 *
 * Based on WP Dependency Installer by Andy Fragen, Matt Gibbs, Raruto.
 *
 * @package WP_Dependencies_Manager
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

if ( ! class_exists( 'WP_Dependencies_Manager_List_Table' ) ) {

	class WP_Dependencies_Manager_List_Table extends WP_List_Table {

		/**
		 * Reference to the main manager instance.
		 *
		 * @var WP_Dependencies_Manager
		 */
		private $manager;

		/**
		 * Constructor.
		 *
		 * @param WP_Dependencies_Manager $manager Manager instance.
		 */
		public function __construct( $manager ) {
			$this->manager = $manager;

			parent::__construct(
				[
					'singular' => 'dependency',
					'plural'   => 'dependencies',
					'ajax'     => false,
				]
			);
		}

		/**
		 * Get the current view filter.
		 *
		 * @return string
		 */
		private function get_current_view() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status = isset( $_GET['plugin_status'] ) ? sanitize_key( $_GET['plugin_status'] ) : 'all';
			$valid  = [ 'all', 'not-installed', 'inactive', 'active' ];

			return in_array( $status, $valid, true ) ? $status : 'all';
		}

		/**
		 * Get view links for filtering.
		 *
		 * @return array
		 */
		protected function get_views() {
			$config  = $this->manager->get_config();
			$current = $this->get_current_view();

			$counts = [
				'all'           => 0,
				'not-installed' => 0,
				'inactive'      => 0,
				'active'        => 0,
			];

			foreach ( $config as $slug => $dependency ) {
				$counts['all']++;
				if ( $this->manager->is_active( $slug ) ) {
					$counts['active']++;
				} elseif ( $this->manager->is_installed( $slug ) ) {
					$counts['inactive']++;
				} else {
					$counts['not-installed']++;
				}
			}

			$base_url = admin_url( 'plugins.php?page=wp-dependencies-manager' );
			$views    = [];

			$labels = [
				'all'           => __( 'All' ),
				'not-installed' => __( 'Not Installed' ),
				'inactive'      => __( 'Inactive' ),
				'active'        => __( 'Active' ),
			];

			foreach ( $labels as $key => $label ) {
				$class = ( $current === $key ) ? ' class="current"' : '';
				$url   = ( 'all' === $key ) ? $base_url : add_query_arg( 'plugin_status', $key, $base_url );

				$views[ $key ] = sprintf(
					'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
					esc_url( $url ),
					$class,
					esc_html( $label ),
					$counts[ $key ]
				);
			}

			return $views;
		}

		/**
		 * Define table columns.
		 *
		 * @return array
		 */
		public function get_columns() {
			return [
				'cb'       => '<input type="checkbox" />',
				'name'     => __( 'Plugin' ),
				'source'   => __( 'Source' ),
				'type'     => __( 'Type' ),
				'status'   => __( 'Status' ),
			];
		}

		/**
		 * Define sortable columns.
		 *
		 * @return array
		 */
		protected function get_sortable_columns() {
			return [
				'name'   => [ 'name', false ],
				'type'   => [ 'type', false ],
				'status' => [ 'status', false ],
			];
		}

		/**
		 * Define bulk actions.
		 *
		 * @return array
		 */
		protected function get_bulk_actions() {
			$view    = $this->get_current_view();
			$actions = [];

			if ( 'active' !== $view ) {
				if ( current_user_can( 'install_plugins' ) && 'inactive' !== $view ) {
					$actions['install'] = __( 'Install' );
				}
				if ( current_user_can( 'activate_plugins' ) && 'not-installed' !== $view ) {
					$actions['activate'] = __( 'Activate' );
				}
			}

			return $actions;
		}

		/**
		 * Checkbox column.
		 *
		 * @param array $item Row data.
		 * @return string
		 */
		protected function column_cb( $item ) {
			if ( 'active' === $item['status_key'] ) {
				return '';
			}

			return sprintf(
				'<input type="checkbox" name="checked[]" value="%s" />',
				esc_attr( $item['slug'] )
			);
		}

		/**
		 * Plugin name column with row actions.
		 *
		 * @param array $item Row data.
		 * @return string
		 */
		protected function column_name( $item ) {
			$actions = [];
			$page    = 'wp-dependencies-manager';

			if ( 'not-installed' === $item['status_key'] && current_user_can( 'install_plugins' ) ) {
				$install_url = wp_nonce_url(
					add_query_arg(
						[
							'page'       => $page,
							'action'     => 'install',
							'checked'    => [ $item['slug'] ],
						],
						admin_url( 'plugins.php' )
					),
					'bulk-dependencies'
				);
				$actions['install'] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $install_url ),
					esc_html__( 'Install' )
				);
			}

			if ( 'inactive' === $item['status_key'] && current_user_can( 'activate_plugins' ) ) {
				$activate_url = wp_nonce_url(
					add_query_arg(
						[
							'page'       => $page,
							'action'     => 'activate',
							'checked'    => [ $item['slug'] ],
						],
						admin_url( 'plugins.php' )
					),
					'bulk-dependencies'
				);
				$actions['activate'] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $activate_url ),
					esc_html__( 'Activate' )
				);
			}

			return sprintf(
				'<strong>%s</strong>%s',
				esc_html( $item['name'] ),
				$this->row_actions( $actions )
			);
		}

		/**
		 * Source column.
		 *
		 * @param array $item Row data.
		 * @return string
		 */
		protected function column_source( $item ) {
			$host_labels = [
				'github'    => 'GitHub',
				'bitbucket' => 'Bitbucket',
				'gitlab'    => 'GitLab',
				'gitea'     => 'Gitea',
				'wordpress' => 'WordPress.org',
				'direct'    => __( 'Direct URL' ),
				'local'     => __( 'Bundled' ),
			];

			$host = isset( $item['host'] ) ? $item['host'] : '';

			return isset( $host_labels[ $host ] ) ? esc_html( $host_labels[ $host ] ) : esc_html( $host );
		}

		/**
		 * Type column (required vs optional).
		 *
		 * @param array $item Row data.
		 * @return string
		 */
		protected function column_type( $item ) {
			if ( $item['is_required'] ) {
				return '<strong>' . esc_html__( 'Required' ) . '</strong>';
			}

			return esc_html__( 'Recommended' );
		}

		/**
		 * Status column.
		 *
		 * @param array $item Row data.
		 * @return string
		 */
		protected function column_status( $item ) {
			switch ( $item['status_key'] ) {
				case 'active':
					return '<span style="color: #00a32a;">' . esc_html__( 'Active' ) . '</span>';
				case 'inactive':
					return '<span style="color: #996800;">' . esc_html__( 'Installed, Not Active' ) . '</span>';
				case 'not-installed':
				default:
					return '<span style="color: #d63638;">' . esc_html__( 'Not Installed' ) . '</span>';
			}
		}

		/**
		 * Default column handler.
		 *
		 * @param array  $item        Row data.
		 * @param string $column_name Column name.
		 * @return string
		 */
		protected function column_default( $item, $column_name ) {
			return isset( $item[ $column_name ] ) ? esc_html( $item[ $column_name ] ) : '';
		}

		/**
		 * Message when no dependencies are registered.
		 *
		 * @return void
		 */
		public function no_items() {
			esc_html_e( 'No plugin dependencies found.' );
		}

		/**
		 * Add CSS class to rows based on status.
		 *
		 * @param array $item The current item.
		 * @return string
		 */
		protected function get_row_class( $item ) {
			$classes = '';
			if ( 'active' === $item['status_key'] ) {
				$classes = 'active';
			} elseif ( 'inactive' === $item['status_key'] ) {
				$classes = 'inactive';
			}

			return $classes;
		}

		/**
		 * Override single_row to add status-based CSS classes.
		 *
		 * @param array $item Row data.
		 * @return void
		 */
		public function single_row( $item ) {
			$class = $this->get_row_class( $item );
			echo '<tr';
			if ( $class ) {
				echo ' class="' . esc_attr( $class ) . '"';
			}
			echo '>';
			$this->single_row_columns( $item );
			echo '</tr>';
		}

		/**
		 * Prepare items for display.
		 *
		 * @return void
		 */
		public function prepare_items() {
			$config = $this->manager->get_config();
			$view   = $this->get_current_view();
			$items  = [];

			foreach ( $config as $slug => $dependency ) {
				if ( $this->manager->is_active( $slug ) ) {
					$status_key = 'active';
				} elseif ( $this->manager->is_installed( $slug ) ) {
					$status_key = 'inactive';
				} else {
					$status_key = 'not-installed';
				}

				if ( 'all' !== $view && $view !== $status_key ) {
					continue;
				}

				$items[] = [
					'slug'        => $slug,
					'name'        => isset( $dependency['name'] ) ? $dependency['name'] : dirname( $slug ),
					'host'        => isset( $dependency['host'] ) ? $dependency['host'] : '',
					'is_required' => $this->manager->is_required( $dependency ),
					'status_key'  => $status_key,
				];
			}

			// Handle sorting.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'name';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$order   = isset( $_GET['order'] ) ? sanitize_key( $_GET['order'] ) : 'asc';

			usort(
				$items,
				function( $a, $b ) use ( $orderby, $order ) {
					$val_a = '';
					$val_b = '';

					switch ( $orderby ) {
						case 'type':
							$val_a = $a['is_required'] ? 'a' : 'b';
							$val_b = $b['is_required'] ? 'a' : 'b';
							break;
						case 'status':
							$status_order = [
								'not-installed' => 1,
								'inactive'      => 2,
								'active'        => 3,
							];
							$val_a = isset( $status_order[ $a['status_key'] ] ) ? $status_order[ $a['status_key'] ] : 0;
							$val_b = isset( $status_order[ $b['status_key'] ] ) ? $status_order[ $b['status_key'] ] : 0;

							return ( 'asc' === $order ) ? ( $val_a - $val_b ) : ( $val_b - $val_a );
						case 'name':
						default:
							$val_a = strtolower( $a['name'] );
							$val_b = strtolower( $b['name'] );
							break;
					}

					$result = strcmp( $val_a, $val_b );

					return ( 'asc' === $order ) ? $result : -$result;
				}
			);

			$this->_column_headers = [
				$this->get_columns(),
				[],
				$this->get_sortable_columns(),
			];

			$this->items = $items;
		}
	}
}

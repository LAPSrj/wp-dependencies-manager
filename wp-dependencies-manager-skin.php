<?php
/**
 * Upgrader API: WP_Dependencies_Manager_Skin class
 *
 * @package WordPress
 * @subpackage Upgrader
 */

/**
 * Plugin Dependencies Manager Skin for WordPress Plugin Installer.
 *
 * Based on WP Dependency Installer by Andy Fragen, Matt Gibbs, Raruto.
 *
 * @see WP_Upgrader_Skin
 */
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

/**
 * Class WP_Dependencies_Manager_Skin
 */
class WP_Dependencies_Manager_Skin extends Plugin_Installer_Skin {
	/**
	 * Header
	 *
	 * @return void
	 */
	public function header() {
	}

	/**
	 * Footer
	 *
	 * @return void
	 */
	public function footer() {
	}

	/**
	 * Error
	 *
	 * @param array $errors Array of errors.
	 *
	 * @return void
	 */
	public function error( $errors ) {
	}

	/**
	 * Feedback
	 *
	 * @param string $string Feedback string.
	 * @param array  ...$args Array of args.
	 *
	 * @return void
	 */
	public function feedback( $string, ...$args ) {
	}
}

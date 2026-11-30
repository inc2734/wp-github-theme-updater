<?php
/**
 * @package wp-github-theme-updater
 * @author inc2734
 * @license GPL-2.0+
 */

namespace Inc2734\WP_GitHub_Theme_Updater\App\Model;

use WP_Error;

class Upgrader {

	/**
	 * The theme name
	 *
	 * @var string
	 */
	protected $theme_name;

	/**
	 * Core upgrader currently installing this theme.
	 *
	 * @var \Theme_Upgrader|null
	 */
	private $install;

	/**
	 * Constructor.
	 *
	 * @param string $theme_name Theme name.
	 */
	public function __construct( $theme_name ) {
		$this->theme_name = $theme_name;
	}

	/**
	 * Install over the existing theme, regardless of the ZIP's enclosing directory.
	 *
	 * @param array $options Core package options.
	 * @return array
	 */
	public function package_options( $options ) {
		if ( ( $options['hook_extra']['theme'] ?? null ) !== $this->theme_name || empty( $options['clear_destination'] ) ) {
			return $options;
		}

		$themes = wp_get_themes( array( 'errors' => null ) );
		if ( ! isset( $themes[ $this->theme_name ] ) || $options['destination'] !== $themes[ $this->theme_name ]->get_theme_root() ) {
			return $options;
		}

		$options['destination']                      = $themes[ $this->theme_name ]->get_stylesheet_directory();
		$options['hook_extra']['inc2734_theme_path'] = $this->theme_name;
		return $options;
	}

	/**
	 * Filters the installation response before the installation has started.
	 *
	 * @param bool|WP_Error $bool       Installation response.
	 * @param array         $hook_extra Extra arguments passed to hooked filters.
	 * @return bool|WP_Error.
	 */
	public function pre_install( $bool, $hook_extra ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.boolFound
		if ( is_wp_error( $bool ) || ( $hook_extra['theme'] ?? null ) !== $this->theme_name ) {
			return $bool;
		}

		global $wp_filesystem;

		$theme_dir = $wp_filesystem->find_folder( trailingslashit( get_theme_root( $this->theme_name ) ) . $this->theme_name );
		if ( ! $theme_dir || ! $wp_filesystem->is_writable( $theme_dir ) ) {
			return new WP_Error( 'theme_not_writable', __( 'The installed theme directory is not writable.', 'inc2734-wp-github-theme-updater' ) );
		}

		return $bool;
	}

	/**
	 * Filters whether to return the package.
	 *
	 * @param bool $reply Whether to bail without returning the package.
	 * @param string $package The package file name.
	 * @param WP_Upgrader $upgrader The WP_Upgrader instance.
	 * @param array $hook_extra Extra arguments passed to hooked filters.
	 * @return bool
	 */
	public function upgrader_pre_download( $reply, $package, $upgrader, $hook_extra ) {
		if ( ! empty( $hook_extra['theme'] ) && $this->theme_name === $hook_extra['theme'] ) {
			$upgrader->strings['downloading_package'] = __( 'Downloading update&#8230;', 'inc2734-wp-github-theme-updater' );
		}
		return $reply;
	}

	/**
	 * Select theme files within the unpacked ZIP, before Core backs up the installation.
	 *
	 * @param string|WP_Error $source        Selected package directory.
	 * @param string          $remote_source Unpacked ZIP directory.
	 * @param \WP_Upgrader    $install       Core upgrader.
	 * @param array           $hook_extra    Upgrade arguments.
	 * @return string|WP_Error
	 */
	public function source_selection( $source, $remote_source, $install, $hook_extra ) {
		if ( ( $hook_extra['inc2734_theme_path'] ?? null ) !== $this->theme_name ) {
			return $source;
		}

		$this->install = $install;
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		global $wp_filesystem;

		$source = trailingslashit( $source );
		$parts  = explode( '/', $this->theme_name, 2 );
		if ( isset( $parts[1] ) && $wp_filesystem->is_file( $source . $parts[1] . '/style.css' ) ) {
			$source .= $parts[1] . '/';
		}
		if ( ! $wp_filesystem->is_file( $source . 'style.css' ) ) {
			return new WP_Error( 'incompatible_archive_theme_no_style', __( 'The theme package is missing style.css.', 'inc2734-wp-github-theme-updater' ) );
		}

		// Core creates its backup root, but not the parent directories of a nested slug.
		if ( isset( $parts[1], $hook_extra['temp_backup'] ) ) {
			$backup = $hook_extra['temp_backup'];
			$path   = $wp_filesystem->wp_content_dir();
			if ( ! $path ) {
				return new WP_Error( 'fs_no_content_dir', $install->strings['fs_no_content_dir'] );
			}
			foreach ( explode( '/', 'upgrade-temp-backup/' . $backup['dir'] . '/' . dirname( $backup['slug'] ) ) as $directory ) {
				$path = trailingslashit( $path ) . $directory;
				if ( ! $wp_filesystem->is_dir( $path ) && ! $wp_filesystem->mkdir( $path, FS_CHMOD_DIR ) && ! $wp_filesystem->is_dir( $path ) ) {
					return new WP_Error( 'fs_temp_backup_mkdir', $install->strings['temp_backup_mkdir_failed'] );
				}
			}
		}
		return $source;
	}

	/**
	 * Supply the stylesheet identifier before Theme_Upgrader::current_after() checks it.
	 * Core leaves destination_name empty when given the exact destination.
	 *
	 * @param bool|WP_Error $response   Installation response.
	 * @param array         $hook_extra Upgrade arguments.
	 * @return bool|WP_Error
	 */
	public function set_destination_name( $response, $hook_extra ) {
		if ( ( $hook_extra['inc2734_theme_path'] ?? null ) === $this->theme_name && $this->install && is_array( $this->install->result ) ) {
			$this->install->result['destination_name'] = $this->theme_name;
		}
		return $response;
	}

	/**
	 * Preserve the installation error and leave maintenance mode after Core's rollback.
	 *
	 * @param array|WP_Error $result     Installation result.
	 * @param array          $hook_extra Upgrade arguments.
	 * @return array|WP_Error
	 */
	public function install_result( $result, $hook_extra ) {
		if ( ( $hook_extra['inc2734_theme_path'] ?? null ) !== $this->theme_name || ! $this->install ) {
			return $result;
		}

		$install       = $this->install;
		$this->install = null;
		if ( is_wp_error( $result ) ) {
			$install->result = $result;
			if ( ! $install->bulk && get_stylesheet() === $this->theme_name ) {
				add_action(
					'shutdown',
					static function () use ( $install ) {
						$install->maintenance_mode( false );
					},
					11
				);
			}
		}
		return $result;
	}
}

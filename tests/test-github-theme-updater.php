<?php
class GitHub_Theme_Updater_Test extends WP_UnitTestCase {

	private $_upgrade_dir;
	private $_theme_root;
	private $_original_theme_directories;

	public function set_up() {
		parent::set_up();

		global $wp_filesystem, $wp_theme_directories;

		$fixture                           = trailingslashit( realpath( sys_get_temp_dir() ) ) . uniqid( 'github-theme-updater-', true );
		$this->_upgrade_dir                = $fixture . '/upgrade';
		$this->_theme_root                 = $fixture . '/themes';
		$this->_original_theme_directories = $wp_theme_directories;
		wp_mkdir_p( $this->_upgrade_dir );
		wp_mkdir_p( $this->_theme_root . '/twentyseventeen' );

		if ( ! $wp_filesystem ) {
			include_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php' );
			include_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php' );
			$wp_filesystem = new WP_Filesystem_Direct( [] );
		}

		$wp_filesystem->put_contents(
			$this->_theme_root . '/twentyseventeen/style.css',
			"/*\nTheme Name: Twenty Seventeen\nVersion: 1.0.0\nRequires at least: 5.9\nRequires PHP: 7.4\n*/",
			0644
		);

		$wp_filesystem->put_contents( $this->_theme_root . '/twentyseventeen/index.php', '<?php', 0644 );
		register_theme_directory( $this->_theme_root );
		add_filter( 'theme_root', [ $this, '_set_theme_root' ] );
		wp_clean_themes_cache();
	}

	public function tear_down() {
		global $wp_filesystem, $wp_theme_directories;

		remove_filter( 'theme_root', [ $this, '_set_theme_root' ] );
		$wp_theme_directories = $this->_original_theme_directories;
		$wp_filesystem->delete( dirname( $this->_theme_root ), true );
		wp_clean_themes_cache();
		parent::tear_down();
	}

	public function _set_theme_root() {
		return $this->_theme_root;
	}

	/**
	 * @test
	 */
	public function success_transmission() {
		$updater = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-twentyseventeen' );
		$transient = apply_filters( 'pre_set_site_transient_update_themes', false );
		$expected  = new stdClass();
		$expected->response = [
			'twentyseventeen' => [
				'theme'        => 'twentyseventeen',
				'new_version'  => '1000001',
				'url'          => false,
				'package'      => 'https://github.com/inc2734/dummy-twentyseventeen/releases/download/1000001/dummy-twentyseventeen.zip',
				'requires'     => '5.5',
				'requires_php' => '5.6',
				'tested'       => '',
			],
		];
		$this->assertEquals( $expected, $transient );
	}

	/**
	 * @test
	 */
	public function fail_transmission() {
		$updater = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-norepo' );
		$transient = apply_filters( 'pre_set_site_transient_update_themes', false );
		$this->assertFalse( $transient );
	}

	/**
	 * @test
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function themes_screen_offers_updates_requiring_wordpress_72_on_rc3() {
		if ( ! defined( 'WP_RUN_CORE_TESTS' ) ) {
			define( 'WP_RUN_CORE_TESTS', true );
		}
		$GLOBALS['wp_version']           = '7.2-RC3';
		$GLOBALS['_wp_tests_wp_version'] = '7.2-RC3';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( '7.2', '7.2.0', '7.2.1' ) as $required ) {
			$updater = $this->get_updater(
				(object) array( 'tag_name' => '2.0', 'package' => 'https://example.org/theme.zip' ),
				array( 'requires' => $required )
			);
			set_site_transient( 'update_themes', new stdClass() );
			$updates = get_site_transient( 'update_themes' );
			$themes  = wp_prepare_themes_for_js( array( 'twentyseventeen' => wp_get_theme( 'twentyseventeen' ) ) );
			$display = array_column( $themes, 'hasUpdate', 'id' );
			$offered = '7.2.1' !== $required;
			$this->assertSame( $offered, isset( $updates->response['twentyseventeen'] ), $required );
			$this->assertSame( ! $offered, isset( $updates->no_update['twentyseventeen'] ), $required );
			$this->assertSame( $offered, $display['twentyseventeen'], $required );
			remove_filter( 'pre_set_site_transient_update_themes', array( $updater, '_pre_set_site_transient_update_themes' ) );
		}
	}

	/**
	 * @test
	 */
	public function no_update_when_latest_version_is_installed() {
		$current = wp_get_theme( 'twentyseventeen' );
		$updater = $this->get_updater(
			(object) array(
				'tag_name' => $current->get( 'Version' ),
				'package'  => false,
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );

		$this->assertObjectHasProperty( 'no_update', $transient );
		$this->assertArrayHasKey( 'twentyseventeen', $transient->no_update );
	}

	/**
	 * @test
	 */
	public function no_update_when_installed_version_is_newer() {
		$updater = $this->get_updater(
			(object) array(
				'tag_name' => '0.0.1',
				'package'  => false,
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );

		$this->assertObjectHasProperty( 'no_update', $transient );
		$this->assertArrayHasKey( 'twentyseventeen', $transient->no_update );
	}

	/**
	 * @test
	 */
	public function no_response_when_update_package_is_unavailable() {
		$updater = $this->get_updater(
			(object) array(
				'tag_name' => '1000000',
				'package'  => false,
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );

		$this->assertFalse( $transient );
	}

	/**
	 * @test
	 */
	public function no_update_when_filtered_version_is_not_newer() {
		$filter_name = 'inc2734_github_theme_updater_transient_response_inc2734/dummy-twentyseventeen';
		$filter      = function( $update ) {
			$update['new_version'] = '0.0.1';
			return $update;
		};

		add_filter( $filter_name, $filter );

		$updater = $this->get_updater(
			(object) array(
				'tag_name' => '1000000',
				'package'  => 'https://example.com/theme.zip',
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );

		remove_filter( $filter_name, $filter );

		$this->assertObjectHasProperty( 'no_update', $transient );
		$this->assertArrayHasKey( 'twentyseventeen', $transient->no_update );
		$this->assertSame( '0.0.1', $transient->no_update['twentyseventeen']['new_version'] );
	}

	/**
	 * @test
	 */
	public function no_response_when_filtered_version_is_newer_but_package_is_unavailable() {
		$current     = wp_get_theme( 'twentyseventeen' );
		$filter_name = 'inc2734_github_theme_updater_transient_response_inc2734/dummy-twentyseventeen';
		$filter      = function( $update ) {
			$update['new_version'] = '1000000';
			return $update;
		};

		add_filter( $filter_name, $filter );

		$updater = $this->get_updater(
			(object) array(
				'tag_name' => $current->get( 'Version' ),
				'package'  => false,
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );

		remove_filter( $filter_name, $filter );

		$this->assertFalse( $transient );
	}

	/**
	 * @test
	 */
	public function custom_update_fields_are_applied() {
		$updater = $this->get_updater(
			(object) array(
				'tag_name' => '1000000',
				'package'  => 'https://example.com/theme.zip',
			),
			array(
				'tested'       => '99.0',
				'requires'     => '1.0',
				'requires_php' => '5.0',
			)
		);

		$transient = $updater->_pre_set_site_transient_update_themes( false );
		$update    = $transient->response['twentyseventeen'];

		$this->assertSame( '99.0', $update['tested'] );
		$this->assertSame( '1.0', $update['requires'] );
		$this->assertSame( '5.0', $update['requires_php'] );
	}

	/**
	 * @test
	 */
	public function upgrader_pre_install() {
		$updater  = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-twentyseventeen' );
		$upgrader = new Inc2734\WP_GitHub_Theme_Updater\App\Model\Upgrader( 'twentyseventeen' );

		$result = $upgrader->pre_install( true, [ 'theme' => 'twentysixteen' ] );
		$this->assertTrue( $result );

		$result = $upgrader->pre_install( true, [ 'theme' => 'twentyseventeen' ] );
		$this->assertTrue( $result );

		rename( get_theme_root() . '/twentyseventeen', get_theme_root() . '/twentyseventeen-org' );
		$result = $upgrader->pre_install( true, [ 'theme' => 'twentyseventeen' ] );
		$this->assertTrue( is_wp_error( $result ) );
		rename( get_theme_root() . '/twentyseventeen-org', get_theme_root() . '/twentyseventeen' );
	}

	public static function theme_packages() {
		return array(
			'flat ZIP, active parent'            => array( 'example', '', false ),
			'flat ZIP, active child'             => array( 'example', '', true ),
			'versioned wrapper'                  => array( 'example', 'release-2.0/', false ),
			'nested theme in repository archive' => array( 'bundle/example', 'release-2.0/example/', false ),
			'nested theme with active child'     => array( 'bundle/example', '', true ),
		);
	}

	/**
	 * @test
	 * @dataProvider theme_packages
	 */
	public function installs_package_over_the_original_theme( $slug, $prefix, $child_active ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$destination = $this->_theme_root . '/' . $slug;
		$header      = "/*\nTheme Name: Example\nVersion: 1.0\n*/";
		wp_mkdir_p( $destination );
		file_put_contents( $destination . '/style.css', $header );
		file_put_contents( $destination . '/index.php', '<?php' );
		wp_mkdir_p( $this->_theme_root . '/example-child' );
		file_put_contents( $this->_theme_root . '/example-child/style.css', "/*\nTheme Name: Child\nTemplate: $slug\n*/" );
		wp_clean_themes_cache();
		$active = $child_active ? 'example-child' : $slug;
		switch_theme( $active );
		set_theme_mod( 'updater_fixture', 'saved value' );

		// An unpacked ZIP with either a single wrapper or files at its root.
		wp_mkdir_p( $this->_upgrade_dir . '/' . $prefix );
		file_put_contents( $this->_upgrade_dir . '/' . $prefix . 'style.css', str_replace( '1.0', '2.0', $header ) );
		file_put_contents( $this->_upgrade_dir . '/' . $prefix . 'index.php', '<?php' );

		new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( $slug, 'inc2734', 'fixture' );
		$install = new Theme_Upgrader( new Automatic_Upgrader_Skin() );
		$install->init();
		$install->bulk = true; // Exercise current_after() without enabling maintenance mode.
		add_filter( 'upgrader_post_install', array( $install, 'current_after' ), 10, 2 );
		$options = apply_filters(
			'upgrader_package_options',
			array(
				'source'            => $this->_upgrade_dir,
				'destination'       => $this->_theme_root,
				'clear_destination' => true,
				'clear_working'     => true,
				'hook_extra'        => array( 'theme' => $slug ),
			)
		);
		$this->assertSame( $destination, $options['destination'] );
		$result = $install->install_package( $options );
		$this->assertNotWPError( $result );
		$this->assertSame( $slug, $result['destination_name'] );
		wp_clean_themes_cache();
		$this->assertSame( '2.0', wp_get_theme( $slug )->get( 'Version' ) );
		$this->assertSame( $slug, get_template() );
		$this->assertSame( $active, get_stylesheet() );
		$this->assertSame( 'saved value', get_theme_mod( 'updater_fixture' ) );
	}

	/**
	 * @test
	 */
	public function preserves_prior_installation_errors() {
		$service = new Inc2734\WP_GitHub_Theme_Updater\App\Model\Upgrader( 'example' );
		$extra   = array( 'theme' => 'example', 'inc2734_theme_path' => 'example' );
		$error   = new WP_Error( 'earlier_filter', 'Update stopped.' );
		$this->assertSame( $error, $service->pre_install( $error, $extra ) );
		$this->assertSame( $error, $service->source_selection( $error, $this->_upgrade_dir, null, $extra ) );
	}

	/**
	 * @test
	 */
	public function retrieves_the_stylesheet_relative_to_the_repository() {
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$requests ) {
				$requests[] = $url;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'content' => base64_encode( "/*\nRequires at least: 7.2\n*/" ) ) ),
				);
			},
			PHP_INT_MAX, 3
		);
		foreach ( array( 'bundle', 'bundle/example' ) as $slug ) {
			$model = new Inc2734\WP_GitHub_Theme_Updater\App\Model\GitHubRepositoryContent( $slug, 'owner', 'repo' );
			foreach ( array( null, 'v2.0', null, 'v2.0' ) as $ref ) {
				$this->assertSame( '7.2', $model->get_headers( $ref )['RequiresWP'] );
			}
		}
		$this->assertSame(
			array(
				'https://api.github.com/repos/owner/repo/contents/style.css',
				'https://api.github.com/repos/owner/repo/contents/style.css?ref=v2.0',
				'https://api.github.com/repos/owner/repo/contents/example/style.css',
				'https://api.github.com/repos/owner/repo/contents/example/style.css?ref=v2.0',
			),
			$requests
		);
	}

	/**
	 * @test
	 */
	public function upgrader_process_complete() {
		$updater        = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-twentyseventeen' );
		$hook_extra_list = array(
			array( 'theme' => 'twentyseventeen' ),
			array( 'themes' => array( 'twentyseventeen' ) ),
		);

		foreach ( $hook_extra_list as $hook_extra ) {
			set_transient( 'wp_github_theme_updater_twentyseventeen', 'release' );
			set_transient( 'wp_github_theme_updater_repository_data_twentyseventeen', 'repository' );

			$updater->_upgrader_process_complete(
				null,
				array_merge(
					array(
						'action' => 'update',
						'type'   => 'theme',
					),
					$hook_extra
				)
			);

			$this->assertFalse( get_transient( 'wp_github_theme_updater_twentyseventeen' ) );
			$this->assertFalse( get_transient( 'wp_github_theme_updater_repository_data_twentyseventeen' ) );
		}
	}

	/**
	 * @test
	 */
	public function upgrader_process_complete_ignores_other_themes() {
		$updater = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-twentyseventeen' );

		set_transient( 'wp_github_theme_updater_twentyseventeen', 'release' );
		set_transient( 'wp_github_theme_updater_repository_data_twentyseventeen', 'repository' );

		$updater->_upgrader_process_complete(
			null,
			array(
				'action' => 'update',
				'type'   => 'theme',
				'theme'  => 'twentysixteen',
			)
		);

		$this->assertSame( 'release', get_transient( 'wp_github_theme_updater_twentyseventeen' ) );
		$this->assertSame( 'repository', get_transient( 'wp_github_theme_updater_repository_data_twentyseventeen' ) );

		delete_transient( 'wp_github_theme_updater_twentyseventeen' );
		delete_transient( 'wp_github_theme_updater_repository_data_twentyseventeen' );
	}

	/**
	 * Return an updater with stubbed GitHub responses.
	 *
	 * @param object $response GitHub release response.
	 * @param array  $fields Theme data fields.
	 * @return Inc2734\WP_GitHub_Theme_Updater\Bootstrap
	 */
	private function get_updater( $response, array $fields = array() ) {
		$updater = new Inc2734\WP_GitHub_Theme_Updater\Bootstrap( 'twentyseventeen', 'inc2734', 'dummy-twentyseventeen', $fields );

		$github_releases = new class( $response ) {
			private $response;

			public function __construct( $response ) {
				$this->response = $response;
			}

			public function get() {
				return $this->response;
			}
		};

		$github_repository_content = new class() {
			public function get_headers( $version = null ) {
				return array(
					'Tested up to' => '',
					'RequiresPHP'  => '',
					'RequiresWP'   => '',
				);
			}
		};

		$this->set_protected_property( $updater, 'github_releases', $github_releases );
		$this->set_protected_property( $updater, 'github_repository_content', $github_repository_content );

		return $updater;
	}

	/**
	 * Set a protected property.
	 *
	 * @param object $object Object to update.
	 * @param string $name Property name.
	 * @param mixed  $value Property value.
	 */
	private function set_protected_property( $object, $name, $value ) {
		$property = new ReflectionProperty( $object, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $object, $value );
	}
}

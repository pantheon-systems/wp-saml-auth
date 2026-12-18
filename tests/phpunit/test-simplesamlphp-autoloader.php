<?php
/**
 * Test SimpleSAMLphp autoloader discovery.
 *
 * Only the SimpleSAMLphp 2.x layout (`vendor/autoload.php`) is discovered.
 * The SimpleSAMLphp 1.x layout (`lib/_autoload.php`) is no longer supported.
 *
 * @package WP_SAML_Auth
 */

/**
 * Class Test_SimpleSAMLphp_Autoloader
 */
class Test_SimpleSAMLphp_Autoloader extends WP_UnitTestCase {

	/**
	 * Directory standing in for a SimpleSAMLphp install.
	 *
	 * @var string
	 */
	private $install_dir = '';

	/**
	 * Create an empty install directory and stop the bootstrap forcing the autoloader option.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->install_dir = trailingslashit( get_temp_dir() ) . 'wpsa-ssp-' . wp_generate_password( 12, false );
		wp_mkdir_p( $this->install_dir );

		remove_filter( 'wp_saml_auth_option', '_wp_saml_auth_filter_option', 10 );
		add_filter( 'wp_saml_auth_simplesamlphp_path_array', [ $this, 'filter_path_array' ] );
	}

	/**
	 * Remove the install directory and restore the bootstrap filter.
	 */
	public function tearDown(): void {
		remove_filter( 'wp_saml_auth_simplesamlphp_path_array', [ $this, 'filter_path_array' ] );
		add_filter( 'wp_saml_auth_option', '_wp_saml_auth_filter_option', 10, 2 );

		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		( new WP_Filesystem_Direct( null ) )->rmdir( $this->install_dir, true );

		parent::tearDown();
	}

	/**
	 * Limit the search to the temporary install directory.
	 *
	 * @return array
	 */
	public function filter_path_array() {
		return [ $this->install_dir ];
	}

	/**
	 * Install layouts and the autoloader (relative to the install) each should resolve to.
	 *
	 * @return array
	 */
	public function data_layouts() {
		return [
			'2.x vendor autoloader is found'       => [ [ 'vendor/autoload.php' ], 'vendor/autoload.php' ],
			'1.x lib autoloader is ignored'        => [ [ 'lib/_autoload.php' ], '' ],
			'2.x is used when 1.x is also present' => [ [ 'lib/_autoload.php', 'vendor/autoload.php' ], 'vendor/autoload.php' ],
			'empty install finds nothing'          => [ [], '' ],
		];
	}

	/**
	 * @dataProvider data_layouts
	 *
	 * @param string[] $files    Files to create inside the install directory.
	 * @param string   $expected Expected autoloader path relative to the install, or '' for none.
	 */
	public function test_autoloader_discovery( $files, $expected ) {
		foreach ( $files as $file ) {
			wp_mkdir_p( dirname( $this->install_dir . '/' . $file ) );
			file_put_contents( $this->install_dir . '/' . $file, "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$expected_path = '' === $expected ? '' : $this->install_dir . '/' . $expected;

		$this->assertSame( $expected_path, WP_SAML_Auth::get_simplesamlphp_autoloader() );
	}
}

<?php

/**
 * Test the plugin's security defaults for the internal (OneLogin) connection type.
 */
#[AllowDynamicProperties]
class Test_Security_Defaults extends WP_UnitTestCase {

	/**
	 * Provider that existed on the WP_SAML_Auth singleton before the test.
	 *
	 * @var mixed
	 */
	private $original_provider;

	/**
	 * `security` block a test case adds through the internal config filter.
	 *
	 * @var mixed
	 */
	private $filtered_security = null;

	public function setUp(): void {
		parent::setUp();
		$this->original_provider = $this->get_provider_property();
		$this->set_provider_property( null );
		$this->filtered_security = null;
		add_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20, 2 );
		add_filter( 'wp_saml_auth_internal_config', array( $this, 'filter_internal_config' ) );
	}

	public function tearDown(): void {
		remove_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20 );
		remove_filter( 'wp_saml_auth_internal_config', array( $this, 'filter_internal_config' ) );
		$this->set_provider_property( $this->original_provider );
		parent::tearDown();
	}

	/**
	 * Cases for the `security` block a site supplies.
	 *
	 * @return array
	 */
	public function data_security_cases() {
		return array(
			'no security block'                    => array( null, false, false ),
			'empty security block'                 => array( array(), false, false ),
			'other keys keep the default'          => array( array( 'wantAssertionsSigned' => true ), false, true ),
			'site opts back in to RSA 1.5'         => array( array( 'allowRSA15KeyTransport' => true ), true, false ),
			'site explicitly refuses RSA 1.5'      => array( array( 'allowRSA15KeyTransport' => false ), false, false ),
			'non-array security block is replaced' => array( 'invalid', false, false ),
		);
	}

	/**
	 * @dataProvider data_security_cases
	 *
	 * @param mixed   $security             Value of `security` supplied by the site, or null for none.
	 * @param boolean $expect_rsa15         Expected `allowRSA15KeyTransport` on the provider.
	 * @param boolean $expect_assertions_signed Expected `wantAssertionsSigned` on the provider.
	 */
	public function test_rsa15_default_and_site_overrides( $security, $expect_rsa15, $expect_assertions_signed ) {
		$this->filtered_security = $security;

		$provider = WP_SAML_Auth::get_instance()->get_provider();

		$this->assertInstanceOf( 'OneLogin\Saml2\Auth', $provider );
		$settings = $provider->getSettings()->getSecurityData();
		$this->assertSame( $expect_rsa15, $settings['allowRSA15KeyTransport'] );
		$this->assertSame( $expect_assertions_signed, $settings['wantAssertionsSigned'] );
		$this->assertTrue( $settings['rejectDeprecatedAlgorithm'] );
	}

	public function test_non_array_config_is_returned_unchanged() {
		$this->assertSame( 'invalid', WP_SAML_Auth::apply_security_defaults( 'invalid' ) );
	}

	/**
	 * Supply an internal connection whose config replaces the plugin default entirely.
	 *
	 * @param mixed  $value       Existing value.
	 * @param string $option_name Option being requested.
	 * @return mixed
	 */
	public function filter_wp_saml_auth_option( $value, $option_name ) {
		switch ( $option_name ) {
			case 'connection_type':
				return 'internal';
			case 'internal_config':
				return array(
					'strict' => true,
					'sp'     => array(
						'entityId'                 => 'urn:sp',
						'assertionConsumerService' => array( 'url' => 'https://sp.example.org/wp-login.php' ),
					),
					'idp'    => array(
						'entityId'            => 'urn:idp',
						'singleSignOnService' => array( 'url' => 'https://idp.example.org/sso' ),
						'certFingerprint'     => str_repeat( 'ab', 20 ),
					),
				);
		}
		return $value;
	}

	/**
	 * Add the test case's `security` block to the internal config.
	 *
	 * @param array $config Internal config.
	 * @return array
	 */
	public function filter_internal_config( $config ) {
		if ( null !== $this->filtered_security ) {
			$config['security'] = $this->filtered_security;
		}
		return $config;
	}

	private function get_provider_property() {
		$property = new ReflectionProperty( 'WP_SAML_Auth', 'provider' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		return $property->getValue( WP_SAML_Auth::get_instance() );
	}

	private function set_provider_property( $provider ) {
		$property = new ReflectionProperty( 'WP_SAML_Auth', 'provider' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( WP_SAML_Auth::get_instance(), $provider );
	}
}

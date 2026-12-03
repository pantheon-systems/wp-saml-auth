<?php

/**
 * Logging out with the "internal" (OneLogin php-saml) connection type.
 *
 * These tests use the real OneLogin provider, with no mocks.
 */
#[AllowDynamicProperties]
class Test_Internal_Logout extends WP_UnitTestCase {

	const SSO_URL = 'https://idp.example.test/sso';
	const SLO_URL = 'https://idp.example.test/slo';

	/**
	 * The provider that existed on the WP_SAML_Auth singleton before the test.
	 *
	 * @var mixed
	 */
	private $original_provider;

	/**
	 * Whether the internal config includes a single logout service URL.
	 *
	 * @var boolean
	 */
	private $with_slo = false;

	/**
	 * Whether the internal config includes an IdP certificate fingerprint.
	 *
	 * @var boolean
	 */
	private $with_cert = false;

	public function setUp(): void {
		parent::setUp();
		$this->original_provider = $this->get_provider_property();
		$this->set_provider_property( null );
		$this->with_slo  = false;
		$this->with_cert = false;
		add_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20, 2 );
	}

	public function tearDown(): void {
		remove_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20 );
		$this->set_provider_property( $this->original_provider );
		parent::tearDown();
	}

	/**
	 * Cases for logging out.
	 *
	 * - with_slo:  whether idp.singleLogoutService.url is configured.
	 * - with_cert: whether the IdP certificate fingerprint is configured.
	 * - exception: the exception class logout should throw, or null for none.
	 *
	 * Configuring a single logout service makes the plugin redirect to the IdP
	 * and exit, which cannot run to the end inside PHPUnit, so the only such
	 * case here is one that fails before the redirect.
	 *
	 * @return array
	 */
	public function data_logout_cases() {
		return array(
			'no single logout service, no IdP certificate' => array( false, false, null ),
			'no single logout service, IdP certificate'    => array( false, true, null ),
			'single logout service, no IdP certificate'    => array( true, false, 'OneLogin\Saml2\Error' ),
		);
	}

	/**
	 * @dataProvider data_logout_cases
	 *
	 * @param boolean     $with_slo  Whether a single logout service URL is configured.
	 * @param boolean     $with_cert Whether an IdP certificate fingerprint is configured.
	 * @param string|null $exception Expected exception class, or null.
	 */
	public function test_wp_logout( $with_slo, $with_cert, $exception ) {
		$this->with_slo  = $with_slo;
		$this->with_cert = $with_cert;
		wp_set_current_user( $this->factory->user->create() );
		$this->assertGreaterThan( 0, get_current_user_id() );

		if ( null !== $exception ) {
			$this->expectException( $exception );
			wp_logout();
			return;
		}

		// With a single logout service this would redirect and exit. Reaching the next line shows it returned early.
		wp_logout();
		$this->assertSame( 0, get_current_user_id() );
		$this->assertNotInstanceOf( 'OneLogin\Saml2\Auth', $this->get_provider_property(), 'The provider should not be built when there is no single logout service.' );
	}

	/**
	 * Supply the internal connection, with or without a single logout service and IdP certificate.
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
				$config = array(
					'strict'  => true,
					'debug'   => false,
					'baseurl' => 'https://sp.example.test',
					'sp'      => array(
						'entityId'                 => 'urn:sp.example.test',
						'assertionConsumerService' => array(
							'url'     => 'https://sp.example.test/wp-login.php',
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
						),
					),
					'idp'     => array(
						'entityId'            => 'https://idp.example.test/metadata',
						'singleSignOnService' => array(
							'url'     => self::SSO_URL,
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
						),
					),
				);
				if ( $this->with_slo ) {
					$config['idp']['singleLogoutService'] = array(
						'url'     => self::SLO_URL,
						'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
					);
				}
				if ( $this->with_cert ) {
					$config['idp']['certFingerprint'] = str_repeat( 'ab', 20 );
				}
				return $config;
		}
		return $value;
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

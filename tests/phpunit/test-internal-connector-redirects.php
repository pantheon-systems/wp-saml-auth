<?php

/**
 * Redirect requests built by the "internal" (OneLogin php-saml) connection type.
 *
 * The plugin's login and logout handlers redirect and then exit, so they cannot
 * run to the end inside PHPUnit. The library's `stay` option returns the
 * redirect URL instead, so these tests build the same requests from the real
 * provider the plugin creates, and check the URL and the decoded SAML request.
 * There are no mocks.
 */
#[AllowDynamicProperties]
class Test_Internal_Connector_Redirects extends WP_UnitTestCase {

	const SSO_URL      = 'https://idp.example.test/sso';
	const SLO_URL      = 'https://idp.example.test/slo';
	const SP_ENTITY_ID = 'urn:sp.example.test';
	const SP_BASE_URL  = 'https://sp.example.test';
	const SP_ACS_PATH  = '/wp-login.php';
	const RETURN_TO    = 'https://sp.example.test/wp-admin/';
	const NS_ASSERTION = 'urn:oasis:names:tc:SAML:2.0:assertion';

	/**
	 * The provider that existed on the WP_SAML_Auth singleton before the test.
	 *
	 * @var mixed
	 */
	private $original_provider;

	/**
	 * Whether the internal config includes a single logout service.
	 *
	 * @var boolean
	 */
	private $with_slo = true;

	public function setUp(): void {
		parent::setUp();
		$this->original_provider = $this->get_provider_property();
		$this->set_provider_property( null );
		$this->with_slo = true;
		add_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20, 2 );
	}

	public function tearDown(): void {
		remove_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20 );
		$this->set_provider_property( $this->original_provider );
		parent::tearDown();
	}

	/**
	 * Cases for the login (AuthnRequest) redirect.
	 *
	 * - force_authn: the forceAuthn argument.
	 * - parameters:  extra query parameters passed to login().
	 *
	 * @return array
	 */
	public function data_login_cases() {
		return array(
			'defaults'                    => array( false, array() ),
			'force authentication'        => array( true, array() ),
			'extra query parameter'       => array( false, array( 'extra' => 'value' ) ),
			'force authentication + extra' => array( true, array( 'extra' => 'value' ) ),
		);
	}

	/**
	 * @dataProvider data_login_cases
	 *
	 * @param boolean $force_authn The forceAuthn argument.
	 * @param array   $parameters  Extra query parameters.
	 */
	public function test_login_redirect_request( $force_authn, $parameters ) {
		$provider = WP_SAML_Auth::get_instance()->get_provider();
		$this->assertInstanceOf( 'OneLogin\Saml2\Auth', $provider, 'The real OneLogin provider should be in use.' );

		$url = $provider->login( self::RETURN_TO, $parameters, $force_authn, false, true );

		list( $parts, $query, $request ) = $this->parse_redirect( $url );
		$this->assertSame( self::SSO_URL, $parts['scheme'] . '://' . $parts['host'] . $parts['path'] );
		$this->assertSame( self::RETURN_TO, $query['RelayState'] );
		foreach ( $parameters as $name => $value ) {
			$this->assertSame( $value, $query[ $name ] );
		}
		$this->assertSame( 'AuthnRequest', $request->localName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertSame( self::SSO_URL, $request->getAttribute( 'Destination' ) );
		$this->assertSame( self::SP_BASE_URL . self::SP_ACS_PATH, $request->getAttribute( 'AssertionConsumerServiceURL' ) );
		$this->assertSame( self::SP_ENTITY_ID, $this->issuer( $request ) );
		$this->assertSame( $force_authn, 'true' === $request->getAttribute( 'ForceAuthn' ) );
	}

	/**
	 * Cases for the logout (LogoutRequest) redirect.
	 *
	 * - name_id:       the NameID passed to logout(), or null.
	 * - session_index: the SessionIndex passed to logout(), or null.
	 * - parameters:    extra query parameters passed to logout().
	 *
	 * @return array
	 */
	public function data_logout_cases() {
		return array(
			'name id and session index' => array( 'user@example.test', '_session0001', array() ),
			'name id only'              => array( 'user@example.test', null, array() ),
			'no name id'                => array( null, null, array() ),
			'extra query parameter'     => array( 'user@example.test', '_session0001', array( 'extra' => 'value' ) ),
		);
	}

	/**
	 * @dataProvider data_logout_cases
	 *
	 * @param string|null $name_id       NameID, or null.
	 * @param string|null $session_index SessionIndex, or null.
	 * @param array       $parameters    Extra query parameters.
	 */
	public function test_logout_redirect_request( $name_id, $session_index, $parameters ) {
		$provider = WP_SAML_Auth::get_instance()->get_provider();
		$this->assertInstanceOf( 'OneLogin\Saml2\Auth', $provider, 'The real OneLogin provider should be in use.' );

		$url = $provider->logout( self::RETURN_TO, $parameters, $name_id, $session_index, true );

		list( $parts, $query, $request ) = $this->parse_redirect( $url );
		$this->assertSame( self::SLO_URL, $parts['scheme'] . '://' . $parts['host'] . $parts['path'] );
		$this->assertSame( self::RETURN_TO, $query['RelayState'] );
		foreach ( $parameters as $name => $value ) {
			$this->assertSame( $value, $query[ $name ] );
		}
		$this->assertSame( 'LogoutRequest', $request->localName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertSame( self::SLO_URL, $request->getAttribute( 'Destination' ) );
		$this->assertSame( self::SP_ENTITY_ID, $this->issuer( $request ) );

		$name_ids = $request->getElementsByTagNameNS( self::NS_ASSERTION, 'NameID' );
		$this->assertSame( 1, $name_ids->length, 'A logout request always carries a NameID.' );
		if ( null !== $name_id ) {
			$this->assertSame( $name_id, $name_ids->item( 0 )->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		$session_indexes = $request->getElementsByTagName( 'SessionIndex' );
		$this->assertSame( null === $session_index ? 0 : 1, $session_indexes->length );
		if ( null !== $session_index ) {
			$this->assertSame( $session_index, $session_indexes->item( 0 )->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	public function test_wp_logout_without_a_single_logout_service_does_not_redirect() {
		$this->with_slo = false;
		$before         = did_action( 'wp_saml_auth_pre_logout' );

		// With a logout URL this would redirect and exit. Reaching the next line shows it returned early.
		$result = WP_SAML_Auth::get_instance()->action_wp_logout();

		$this->assertNull( $result );
		$this->assertSame( $before + 1, did_action( 'wp_saml_auth_pre_logout' ), 'The pre-logout action should still fire.' );
	}

	/**
	 * Supply the internal connection, with or without a single logout service.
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
					'baseurl' => self::SP_BASE_URL,
					'sp'      => array(
						'entityId'                 => self::SP_ENTITY_ID,
						'assertionConsumerService' => array(
							'url'     => self::SP_BASE_URL . self::SP_ACS_PATH,
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
						),
					),
					'idp'     => array(
						'entityId'            => 'https://idp.example.test/metadata',
						'singleSignOnService' => array(
							'url'     => self::SSO_URL,
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
						),
						'certFingerprint'     => str_repeat( 'ab', 20 ),
					),
				);
				if ( $this->with_slo ) {
					$config['idp']['singleLogoutService'] = array(
						'url'     => self::SLO_URL,
						'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
					);
				}
				return $config;
		}
		return $value;
	}

	/**
	 * Split a redirect URL and decode its SAMLRequest (HTTP-Redirect binding: deflate, then base64).
	 *
	 * @param string $url Redirect URL.
	 * @return array URL parts, query parameters, and the request's root element.
	 */
	private function parse_redirect( $url ) {
		$parts = wp_parse_url( $url );
		parse_str( $parts['query'], $query );
		$this->assertArrayHasKey( 'SAMLRequest', $query );

		$xml = gzinflate( base64_decode( $query['SAMLRequest'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertNotFalse( $xml, 'SAMLRequest should be deflated, base64-encoded XML.' );

		$doc = new DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ) );
		return array( $parts, $query, $doc->documentElement ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Text of the request's Issuer element.
	 *
	 * @param DOMElement $request Request root element.
	 * @return string
	 */
	private function issuer( $request ) {
		$issuers = $request->getElementsByTagNameNS( self::NS_ASSERTION, 'Issuer' );
		$this->assertSame( 1, $issuers->length );
		return $issuers->item( 0 )->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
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

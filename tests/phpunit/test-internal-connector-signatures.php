<?php

use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

/**
 * Signature validation for the "internal" (OneLogin php-saml) connection type.
 *
 * These tests drive the real OneLogin\Saml2\Auth through the plugin's
 * authentication entry point (wp_signon() with a POSTed SAMLResponse). There
 * are no mocks and the SimpleSAML stub is not involved.
 *
 * Throwaway RSA keys and self-signed certificates are generated at runtime and
 * are never written to disk, so no key material lives in the repository.
 */
#[AllowDynamicProperties]
class Test_Internal_Connector_Signatures extends WP_UnitTestCase {

	const IDP_ENTITY_ID = 'https://idp.example.test/metadata';
	const SP_ENTITY_ID  = 'urn:sp.example.test';
	const SP_BASE_URL   = 'https://sp.example.test';
	const SP_REQUEST    = '/wp-login.php';
	const USER_EMAIL    = 'saml.signature.user@example.test';

	/**
	 * Generated key pairs, keyed by name ('trusted', 'untrusted').
	 *
	 * @var array
	 */
	private static $keys = array();

	/**
	 * The provider that existed on the WP_SAML_Auth singleton before the test.
	 *
	 * @var mixed
	 */
	private $original_provider;

	/**
	 * Saved copies of superglobals that the test changes.
	 *
	 * @var array
	 */
	private $saved_globals = array();

	public function setUp(): void {
		parent::setUp();

		$this->saved_globals = array(
			'_POST'   => $_POST,
			'_GET'    => $_GET,
			'_SERVER' => $_SERVER,
		);

		// Replace the provider built by the bootstrap's SimpleSAML stub with a
		// real OneLogin provider, which is built lazily from the filters below.
		$this->original_provider = $this->get_provider_property();
		$this->set_provider_property( null );

		add_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20, 2 );

		$_SERVER['REQUEST_URI'] = self::SP_REQUEST;
		unset( $_GET['action'] );
	}

	public function tearDown(): void {
		remove_filter( 'wp_saml_auth_option', array( $this, 'filter_wp_saml_auth_option' ), 20 );

		// Put the singleton back the way the other test classes expect it.
		$this->set_provider_property( $this->original_provider );

		$_POST   = $this->saved_globals['_POST'];
		$_GET    = $this->saved_globals['_GET'];
		$_SERVER = $this->saved_globals['_SERVER'];

		parent::tearDown();
	}

	/**
	 * Cases for signed SAML response handling.
	 *
	 * - signer:  'trusted' (the IdP key configured in the plugin), 'untrusted'
	 *            (a different key), or 'none' (no signature at all).
	 * - tamper:  change the NameID text after the response has been signed.
	 * - expired: build the response with validity timestamps in the past.
	 * - reason:  pattern the OneLogin error reason must match when rejected.
	 *
	 * @return array
	 */
	public function data_signed_response_cases() {
		return array(
			'valid signature from configured IdP'  => array( 'trusted', false, false, true, '' ),
			'unsigned response'                    => array( 'none', false, false, false, '/signature/i' ),
			'signed by untrusted key'              => array( 'untrusted', false, false, false, '/signature validation failed/i' ),
			'NameID modified after signing'        => array( 'trusted', true, false, false, '/reference validation failed|digest/i' ),
			'expired assertion with valid signature' => array( 'trusted', false, true, false, '/expired|NotOnOrAfter/i' ),
		);
	}

	/**
	 * @dataProvider data_signed_response_cases
	 *
	 * @param string  $signer         Which key signs the assertion.
	 * @param boolean $tamper         Whether to alter the NameID after signing.
	 * @param boolean $expired        Whether the timestamps are in the past.
	 * @param boolean $expect_login   Whether the user should be logged in.
	 * @param string  $reason_pattern Pattern for the rejection reason.
	 */
	public function test_signed_response_validation( $signer, $tamper, $expired, $expect_login, $reason_pattern ) {
		$user_id    = $this->factory->user->create(
			array(
				'user_login' => 'samlsigneduser',
				'user_email' => self::USER_EMAIL,
			)
		);
		$user_count = count_users()['total_users'];

		$xml = $this->build_response( $signer, $tamper, $expired );
		$this->assertNotEmpty( $xml );

		$_POST['SAMLResponse'] = base64_encode( $xml );
		$result                = wp_signon();

		$provider = WP_SAML_Auth::get_instance()->get_provider();
		$this->assertInstanceOf( 'OneLogin\Saml2\Auth', $provider, 'The real OneLogin provider should be in use.' );

		if ( $expect_login ) {
			$this->assertSame( array(), $provider->getErrors(), 'Unexpected SAML errors: ' . $provider->getLastErrorReason() );
			$this->assertTrue( $provider->isAuthenticated() );
			$this->assertInstanceOf( 'WP_User', $result );
			$this->assertSame( $user_id, $result->ID );
			$this->assertSame( $user_id, get_current_user_id() );
			$this->assertSame( self::USER_EMAIL, wp_get_current_user()->user_email );
			return;
		}

		$this->assertFalse( $provider->isAuthenticated() );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'wp_saml_auth_unauthenticated', $result->get_error_code() );
		$this->assertMatchesRegularExpression( $reason_pattern, $result->get_error_message() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( $user_count, count_users()['total_users'], 'A rejected response must not provision a user.' );
	}

	/**
	 * Supply the internal connection and its configuration.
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
					'strict'  => true,
					'debug'   => false,
					'baseurl' => self::SP_BASE_URL,
					'sp'      => array(
						'entityId'                 => self::SP_ENTITY_ID,
						'assertionConsumerService' => array(
							'url'     => $this->acs_url(),
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
						),
					),
					'idp'     => array(
						'entityId'            => self::IDP_ENTITY_ID,
						'singleSignOnService' => array(
							'url'     => 'https://idp.example.test/sso',
							'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
						),
						'x509cert'            => $this->key_pair( 'trusted' )['cert'],
					),
				);
		}
		return $value;
	}

	private function acs_url() {
		return self::SP_BASE_URL . self::SP_REQUEST;
	}

	/**
	 * Generate (once per run) a throwaway RSA key and self-signed certificate.
	 *
	 * @param string $name Key name.
	 * @return array With 'private' and 'cert' PEM strings.
	 */
	private function key_pair( $name ) {
		if ( isset( self::$keys[ $name ] ) ) {
			return self::$keys[ $name ];
		}

		$key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$this->assertNotFalse( $key, 'openssl_pkey_new failed: ' . openssl_error_string() );

		$csr = openssl_csr_new( array( 'commonName' => "{$name}.idp.example.test" ), $key, array( 'digest_alg' => 'sha256' ) );
		$this->assertNotFalse( $csr, 'openssl_csr_new failed: ' . openssl_error_string() );

		$cert = openssl_csr_sign( $csr, null, $key, 1, array( 'digest_alg' => 'sha256' ) );
		$this->assertNotFalse( $cert, 'openssl_csr_sign failed: ' . openssl_error_string() );

		openssl_pkey_export( $key, $private_pem );
		openssl_x509_export( $cert, $cert_pem );

		self::$keys[ $name ] = array(
			'private' => $private_pem,
			'cert'    => $cert_pem,
		);
		return self::$keys[ $name ];
	}

	/**
	 * Build a SAML Response whose Assertion is signed (or not) as requested.
	 *
	 * @param string  $signer  'trusted', 'untrusted' or 'none'.
	 * @param boolean $tamper  Change the NameID after signing.
	 * @param boolean $expired Use validity timestamps in the past.
	 * @return string Response XML.
	 */
	private function build_response( $signer, $tamper, $expired ) {
		$now = time();
		if ( $expired ) {
			$issued       = $now - 2 * HOUR_IN_SECONDS;
			$not_before   = $now - 2 * HOUR_IN_SECONDS;
			$not_on_after = $now - HOUR_IN_SECONDS;
		} else {
			$issued       = $now - MINUTE_IN_SECONDS;
			$not_before   = $now - 5 * MINUTE_IN_SECONDS;
			$not_on_after = $now + 10 * MINUTE_IN_SECONDS;
		}

		$fmt  = function ( $timestamp ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		};
		$idp  = self::IDP_ENTITY_ID;
		$sp   = self::SP_ENTITY_ID;
		$acs  = $this->acs_url();
		$mail = self::USER_EMAIL;

		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
			. ' ID="_response0001" Version="2.0" IssueInstant="' . $fmt( $issued ) . '" Destination="' . $acs . '">'
			. '<saml:Issuer>' . $idp . '</saml:Issuer>'
			. '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
			. '<saml:Assertion ID="_assertion0001" Version="2.0" IssueInstant="' . $fmt( $issued ) . '">'
			. '<saml:Issuer>' . $idp . '</saml:Issuer>'
			. '<saml:Subject>'
			. '<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">' . $mail . '</saml:NameID>'
			. '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">'
			. '<saml:SubjectConfirmationData NotOnOrAfter="' . $fmt( $not_on_after ) . '" Recipient="' . $acs . '"/>'
			. '</saml:SubjectConfirmation>'
			. '</saml:Subject>'
			. '<saml:Conditions NotBefore="' . $fmt( $not_before ) . '" NotOnOrAfter="' . $fmt( $not_on_after ) . '">'
			. '<saml:AudienceRestriction><saml:Audience>' . $sp . '</saml:Audience></saml:AudienceRestriction>'
			. '</saml:Conditions>'
			. '<saml:AuthnStatement AuthnInstant="' . $fmt( $issued ) . '" SessionIndex="_session0001">'
			. '<saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef></saml:AuthnContext>'
			. '</saml:AuthnStatement>'
			. '<saml:AttributeStatement>'
			. '<saml:Attribute Name="mail"><saml:AttributeValue>' . $mail . '</saml:AttributeValue></saml:Attribute>'
			. '<saml:Attribute Name="uid"><saml:AttributeValue>samlsigneduser</saml:AttributeValue></saml:Attribute>'
			. '</saml:AttributeStatement>'
			. '</saml:Assertion>'
			. '</samlp:Response>';

		$doc = new DOMDocument( '1.0', 'UTF-8' );
		$doc->preserveWhiteSpace = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$doc->loadXML( $xml );

		$xpath = new DOMXPath( $doc );
		$xpath->registerNamespace( 'saml', 'urn:oasis:names:tc:SAML:2.0:assertion' );
		$assertion = $xpath->query( '/*/saml:Assertion' )->item( 0 );

		if ( 'none' !== $signer ) {
			$pair = $this->key_pair( $signer );

			$dsig = new XMLSecurityDSig();
			$dsig->setCanonicalMethod( XMLSecurityDSig::EXC_C14N );
			$dsig->addReference(
				$assertion,
				XMLSecurityDSig::SHA256,
				array( 'http://www.w3.org/2000/09/xmldsig#enveloped-signature', XMLSecurityDSig::EXC_C14N ),
				array(
					'id_name'   => 'ID',
					'overwrite' => false,
				)
			);

			$private_key = new XMLSecurityKey( XMLSecurityKey::RSA_SHA256, array( 'type' => 'private' ) );
			$private_key->loadKey( $pair['private'], false );
			$dsig->sign( $private_key );
			$dsig->add509Cert( $pair['cert'], true );

			// The schema places Signature directly after the assertion's Issuer.
			$dsig->insertSignature( $assertion, $xpath->query( 'saml:Subject', $assertion )->item( 0 ) );
		}

		if ( $tamper ) {
			$name_id = $xpath->query( 'saml:Subject/saml:NameID', $assertion )->item( 0 );
			$name_id->nodeValue = 'someone.else@example.test'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return $doc->saveXML();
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

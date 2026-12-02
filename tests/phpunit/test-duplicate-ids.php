<?php

/**
 * Test rejection of SAML responses that repeat an element ID.
 */
class Test_Duplicate_Ids extends WP_UnitTestCase {

	public function test_unique_ids_are_accepted() {
		$this->assertFalse( $this->has_duplicates( '<r ID="a"><c ID="b"/></r>' ) );
	}

	public function test_repeated_id_is_detected() {
		$this->assertTrue( $this->has_duplicates( '<r ID="a"><c ID="a"/></r>' ) );
	}

	public function test_repeated_id_across_attribute_spellings_is_detected() {
		$this->assertTrue( $this->has_duplicates( '<r ID="a"><c Id="a"/></r>' ) );
		$this->assertTrue( $this->has_duplicates( '<r ID="a"><c id="a"/></r>' ) );
	}

	public function test_repeated_namespaced_id_is_detected() {
		$this->assertTrue( $this->has_duplicates( '<r xmlns:x="urn:x" ID="a"><c x:ID="a"/></r>' ) );
	}

	public function test_unparseable_input_is_left_to_the_toolkit() {
		$this->assertFalse( WP_SAML_Auth::saml_response_has_duplicate_ids( '' ) );
		$this->assertFalse( $this->has_duplicates( 'not xml' ) );
	}

	public function test_doctype_is_rejected() {
		$this->expectException( Exception::class );
		$this->has_duplicates( '<!DOCTYPE r><r/>' );
	}

	public function test_internal_connector_rejects_duplicate_ids_before_processing() {
		$instance = WP_SAML_Auth::get_instance();
		$property = new ReflectionProperty( WP_SAML_Auth::class, 'provider' );
		$property->setAccessible( true );
		$original = $property->getValue( $instance );

		$provider = new OneLogin\Saml2\Auth(
			array(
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
			)
		);
		$property->setValue( $instance, $provider );
		$_POST['SAMLResponse'] = base64_encode( '<r ID="a"><c ID="a"/></r>' );

		try {
			$result = $instance->do_saml_authentication();
		} finally {
			unset( $_POST['SAMLResponse'] );
			$property->setValue( $instance, $original );
		}

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertEquals( 'wp_saml_auth_invalid_response', $result->get_error_code() );
		$this->assertFalse( $provider->isAuthenticated() );
		$this->assertEquals( 0, get_current_user_id() );
	}

	private function has_duplicates( $xml ) {
		return WP_SAML_Auth::saml_response_has_duplicate_ids( base64_encode( $xml ) );
	}
}

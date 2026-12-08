<?php
/**
 * Test the renamed bootstrap function, its deprecated alias, and the default option filter.
 *
 * @package WP_SAML_Auth
 */

/**
 * Class Test_Function_Aliases
 */
class Test_Function_Aliases extends WP_UnitTestCase {

	/**
	 * The deprecated bootstrap alias exists and forwards to the new function.
	 */
	public function test_deprecated_bootstrap_alias_forwards_to_new_function() {
		$this->assertTrue( function_exists( 'wpsa_boostrap' ), 'wpsa_boostrap() should still exist' );
		$this->assertTrue( function_exists( 'wp_saml_auth_bootstrap' ), 'wp_saml_auth_bootstrap() should exist' );

		// Read the alias's own source so we can check it forwards without re-running the bootstrap.
		$reflection = new ReflectionFunction( 'wpsa_boostrap' );
		$lines      = file( $reflection->getFileName() );
		$body       = implode( '', array_slice( $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );
		$this->assertStringContainsString( 'wp_saml_auth_bootstrap(', $body, 'wpsa_boostrap() should forward to wp_saml_auth_bootstrap()' );
	}

	/**
	 * Option names and the value the default filter should produce for each.
	 *
	 * @return array
	 */
	public function data_filter_option_values() {
		return [
			'known option uses default'     => [ 'connection_type', 'passed-in', 'simplesamlphp' ],
			'known boolean default'         => [ 'auto_provision', 'passed-in', true ],
			'unknown option passes through' => [ 'not_a_real_option', 'passed-in', 'passed-in' ],
		];
	}

	/**
	 * The default option filter returns the expected value for each option.
	 *
	 * @dataProvider data_filter_option_values
	 *
	 * @param string $option_name Option name.
	 * @param mixed  $value       Incoming value.
	 * @param mixed  $expected    Expected result.
	 */
	public function test_filter_option_defaults( $option_name, $value, $expected ) {
		$this->assertSame( $expected, wpsa_filter_option( $value, $option_name ) );
	}

	/**
	 * The default option filter is attached to wp_saml_auth_option at priority 0.
	 */
	public function test_default_filter_is_attached_to_option_hook() {
		$this->assertSame( 0, has_filter( 'wp_saml_auth_option', 'wpsa_filter_option' ) );
	}
}

<?php
/**
 * Compatibility with WP Defender's user enumeration protection.
 *
 * @package Site_Portrait
 */

use PHPUnit\Framework\TestCase;
use Site_Portrait\Compat;

final class CompatTest extends TestCase {

	public function test_lifts_defender_refusal_on_plugin_routes() {
		$this->assertTrue( Compat::should_lift( array( 'rest_cannot_access' ), '/site-portrait/v1/portrait', true, true ) );
		// ?rest_route= form, without the leading slash.
		$this->assertTrue( Compat::should_lift( array( 'rest_cannot_access' ), 'site-portrait/v1/portrait', true, true ) );
	}

	public function test_keeps_refusal_when_setting_off_or_defender_absent() {
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '/site-portrait/v1/portrait', false, true ) );
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '/site-portrait/v1/portrait', true, false ) );
	}

	public function test_keeps_refusal_on_other_routes() {
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '/wp/v2/users', true, true ) );
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '/site-portrait/v2/portrait', true, true ) );
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '/other/site-portrait/v1/portrait', true, true ) );
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access' ), '', true, true ) );
	}

	public function test_keeps_other_errors() {
		$this->assertFalse( Compat::should_lift( array( 'incorrect_password' ), '/site-portrait/v1/portrait', true, true ) );
		$this->assertFalse( Compat::should_lift( array( 'rest_cannot_access', 'incorrect_password' ), '/site-portrait/v1/portrait', true, true ) );
	}
}

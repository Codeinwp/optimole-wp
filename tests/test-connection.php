<?php
/**
 * Tests for the account data the plugin needs to be connected.
 *
 * @package Optimole-WP
 */

use Optimole\Sdk\Optimole;

/**
 * Class Test_Connection.
 */
class Test_Connection extends WP_UnitTestCase {

	/**
	 * A site is connected as soon as it stores the CDN key.
	 */
	public function test_is_connected_with_the_cdn_key_only(): void {
		$settings = new Optml_Settings();

		$settings->update( 'service_data', [ 'cdn_key' => 'test123' ] );
		$this->assertTrue( $settings->is_connected() );

		$settings->update( 'service_data', [ 'cdn_key' => '' ] );
		$this->assertFalse( $settings->is_connected() );

		$settings->update( 'service_data', '' );
		$this->assertFalse( $settings->is_connected() );
	}

	/**
	 * Offloading identifies the account by its key and authenticates with the API key.
	 */
	public function test_offloading_uses_the_api_key(): void {
		Optml_Config::init( [ 'key' => 'test123', 'api_key' => 'api-key' ] );

		$manager  = Optimole::offload();
		$property = ( new ReflectionObject( $manager ) )->getProperty( 'options' );
		$property->setAccessible( true );
		$options = $property->getValue( $manager );

		$this->assertSame( [ 'userKey' => 'test123' ], $options['upload_api_credentials'] );
		$this->assertSame( 'api-key', $options['dashboard_api_key'] );
	}

	/**
	 * The dashboard page does not print a secret an older version stored.
	 */
	public function test_dashboard_data_has_no_secret(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		( new Optml_Settings() )->update( 'service_data', [ 'cdn_key' => 'test123', 'cdn_secret' => 'stored-secret' ] );

		$method = new ReflectionMethod( Optml_Admin::class, 'localize_dashboard_app' );
		$method->setAccessible( true );
		$data = $method->invoke( new Optml_Admin() );

		$this->assertSame( 'test123', $data['user_data']['cdn_key'] );
		$this->assertStringNotContainsString( 'stored-secret', (string) wp_json_encode( $data ) );
	}
}

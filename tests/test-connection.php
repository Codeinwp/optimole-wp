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
		$request = [];
		$capture = static function ( $response, array $args, string $url ) use ( &$request ) {
			$request = [ $url, $args['headers']['Authorization'] ?? '', json_decode( $args['body'], true ) ];

			return [ 'headers' => [], 'body' => '"ok"', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		};
		Optml_Config::init( [ 'key' => 'test123', 'api_key' => 'api-key' ] );

		add_filter( 'pre_http_request', $capture, 10, 3 );
		Optimole::offload()->deleteImage( 'image-id' );
		remove_filter( 'pre_http_request', $capture, 10 );

		$this->assertSame(
			[
				'https://dashboard.optimole.com/api/integrations/wordpress/upload',
				'Bearer api-key',
				[ 'userKey' => 'test123', 'id' => 'image-id', 'deleteUrl' => 'true' ],
			],
			$request
		);
	}

	/**
	 * A secret an older version stored is not read, and goes with the next save of any setting.
	 */
	public function test_stored_secret_is_dropped(): void {
		update_option( 'optml_settings', [ 'service_data' => [ 'cdn_key' => 'test123', 'cdn_secret' => 'stored-secret' ] ] );

		$settings = new Optml_Settings();
		$this->assertSame( [ 'cdn_key' => 'test123' ], $settings->get( 'service_data' ) );

		$settings->update( 'quality', 50 );
		$this->assertSame( [ 'cdn_key' => 'test123' ], $settings->get_raw_settings()['service_data'] );
	}

	/**
	 * Selecting an application stores the API key that offloads to it. Without one, the stored key made the request.
	 *
	 * @dataProvider selection_api_keys
	 */
	public function test_selected_application_keeps_its_api_key( string $sent, string $stored ): void {
		( new Optml_Settings() )->update( 'api_key', 'first-key' );
		$reply = static function () {
			return [ 'headers' => [], 'body' => '{"code":200,"data":{"cdn_key":"second"}}', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		};
		$request = new WP_REST_Request( 'POST', '/optml/v1/select_application' );
		$request->set_param( 'api_key', $sent );
		$request->set_param( 'application', 'second' );

		add_filter( 'pre_http_request', $reply );
		( new Optml_Rest() )->select_application( $request );
		remove_filter( 'pre_http_request', $reply );

		$settings = new Optml_Settings();
		$this->assertSame( 'second', $settings->get( 'service_data' )['cdn_key'] );
		$this->assertSame( $stored, $settings->get( 'api_key' ) );
	}

	/**
	 * @return array<string, array{string, string}> The API key sent, and the one stored afterwards.
	 */
	public static function selection_api_keys(): array {
		return [
			'another key' => [ 'second-key', 'second-key' ],
			'an empty key' => [ '', 'first-key' ],
		];
	}

	/**
	 * The dashboard is not given a route for the retired onboarding request.
	 */
	public function test_onboarding_route_is_gone(): void {
		$this->assertArrayNotHasKey( 'upload_onboard_images', array_merge( ...array_values( Optml_Rest::$rest_routes ) ) );
	}
}

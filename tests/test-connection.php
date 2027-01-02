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
	 * Connecting and selecting an application store the API key that was used. Without one, that is the stored key.
	 *
	 * @dataProvider connection_api_keys
	 */
	public function test_connection_keeps_its_api_key( string $route, string $sent, string $used, int $updates ): void {
		( new Optml_Settings() )->update( 'api_key', 'first-key' );
		$authorization = '';
		$reply         = static function ( $response, array $args ) use ( &$authorization ) {
			$authorization = $args['headers']['Authorization'] ?? '';

			return [ 'headers' => [], 'body' => '{"code":200,"data":{"cdn_key":"second","app_count":2}}', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		};
		$saves   = 0;
		$count   = static function ( $value ) use ( &$saves ) {
			++$saves;

			return $value;
		};
		$request = new WP_REST_Request( 'POST', '/optml/v1/' . $route );
		$request->set_param( 'api_key', $sent );
		$request->set_param( 'application', 'second' );

		add_filter( 'pre_http_request', $reply, 10, 2 );
		add_filter( 'optml_dont_trigger_settings_updated', $count );
		( new Optml_Rest() )->$route( $request );
		remove_filter( 'optml_dont_trigger_settings_updated', $count );
		remove_filter( 'pre_http_request', $reply, 10 );

		$settings = new Optml_Settings();
		$this->assertSame( 'Bearer ' . $used, $authorization );
		$this->assertSame( $used, $settings->get( 'api_key' ) );
		$this->assertSame( $updates, $saves );
		if ( $route === 'select_application' ) {
			$this->assertSame( 'second', $settings->get( 'service_data' )['cdn_key'] );
		}
	}

	/**
	 * @return array<string, array{string, string, string, int}> The route, the API key sent, the one used and stored, and the number of settings updates.
	 */
	public static function connection_api_keys(): array {
		return [
			'connect with another key' => [ 'connect', 'second-key', 'second-key', 1 ],
			'connect with the stored key' => [ 'connect', 'first-key', 'first-key', 0 ],
			'connect with an empty key' => [ 'connect', '', 'first-key', 0 ],
			'connect with a key Optml_Api ignores' => [ 'connect', '0', 'first-key', 0 ],
			'select with another key' => [ 'select_application', 'second-key', 'second-key', 2 ],
			'select with the stored key' => [ 'select_application', 'first-key', 'first-key', 1 ],
			'select with an empty key' => [ 'select_application', '', 'first-key', 1 ],
			'select with a key Optml_Api ignores' => [ 'select_application', '0', 'first-key', 1 ],
		];
	}

	/**
	 * A connected site without a stored API key keeps its new images local, and its dashboard asks to connect again.
	 */
	public function test_site_without_api_key_has_to_reconnect(): void {
		$settings = new Optml_Settings();
		$settings->update( 'service_data', [ 'cdn_key' => 'test123', 'app_count' => 1, 'available_apps' => [ [ 'key' => 'test123', 'status' => 'active' ] ], 'whitelist' => [ 'example.com' ] ] );
		$settings->update( 'api_key', '' );
		$settings->update( 'offload_media', 'enabled' );
		$reply = static function () {
			return new WP_Error( 'offline' );
		};
		$id   = self::factory()->attachment->create();
		$meta = [ 'file' => '2026/01/a.jpg', 'width' => 10, 'height' => 10 ];

		add_filter( 'pre_http_request', $reply );
		$result = Optml_Media_Offload::instance()->generate_image_meta( $meta, $id );
		remove_filter( 'pre_http_request', $reply );

		$this->assertTrue( $settings->is_connected() );
		$this->assertSame( $meta, $result );
		$this->assertSame( 'true', get_post_meta( $id, Optml_Media_Offload::META_KEYS['offload_error'], true ) );
		$this->assertStringContainsString( 'no API key is stored', Optml_Logger::instance()->get_log( Optml_Logger::LOG_TYPE_OFFLOAD ) );
		$new_site = [ 'connection_status' => 'no', 'has_application' => 'no', 'user_status' => 'inactive', 'available_apps' => null, 'user_data' => [] ];
		$this->assertSame( $new_site, array_intersect_key( $this->dashboard_data(), $new_site ) );

		$settings->update( 'api_key', 'api-key' );
		$this->assertSame( 'yes', $this->dashboard_data()['connection_status'] );
	}

	/**
	 * The dashboard is not given a route for the retired onboarding request.
	 */
	public function test_onboarding_route_is_gone(): void {
		$this->assertArrayNotHasKey( 'upload_onboard_images', array_merge( ...array_values( Optml_Rest::$rest_routes ) ) );
	}

	/**
	 * @return array<string, mixed> The data the dashboard page is given.
	 */
	private function dashboard_data(): array {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$method = new ReflectionMethod( Optml_Admin::class, 'localize_dashboard_app' );
		$method->setAccessible( true );

		return $method->invoke( new Optml_Admin() );
	}
}

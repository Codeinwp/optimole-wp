<?php
/**
 * Tests for the requests Optml_Api sends.
 *
 * @package Optimole-WP
 */

/**
 * Class Test_Api_Requests.
 */
class Test_Api_Requests extends WP_UnitTestCase {

	/**
	 * The arguments of the requests sent during a test, in order.
	 *
	 * @var list<array<string, mixed>>
	 */
	private $requests = [];

	/**
	 * The body every request is answered with.
	 *
	 * @var string
	 */
	private $response_body = '{}';

	/**
	 * Set up the test environment before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->requests      = [];
		$this->response_body = '{}';
		add_filter( 'pre_http_request', [ $this, 'capture_request' ], 10, 2 );
	}

	/**
	 * Record the request and answer it without sending anything.
	 *
	 * @param false|array<string, mixed>|WP_Error $response The short-circuit value.
	 * @param array<string, mixed>                $args     The request arguments.
	 *
	 * @return array<string, mixed>
	 */
	public function capture_request( $response, $args ) {
		$this->requests[] = $args;

		return [
			'headers'  => [],
			'body'     => $this->response_body,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Every request to the Optimole API checks the server certificate.
	 */
	public function test_requests_verify_the_server_certificate(): void {
		$api = new Optml_Api();

		$api->get_user_data( 'test-key' );
		$api->log_offload_error( [ 'response' => [ 'code' => 500 ] ] );

		$this->assertCount( 2, $this->requests );
		foreach ( $this->requests as $args ) {
			$this->assertTrue( $args['sslverify'] );
		}
	}

	/**
	 * The account data the service returns reaches the plugin without the upload secret.
	 */
	public function test_user_data_has_no_secret(): void {
		$this->response_body = '{"code":200,"data":{"cdn_key":"key","cdn_secret":"secret","plan":"free"}}';

		$this->assertSame( [ 'cdn_key' => 'key', 'plan' => 'free' ], ( new Optml_Api() )->get_user_data( 'test-key' ) );
	}

	/**
	 * So does the account a registration creates.
	 */
	public function test_created_account_has_no_secret(): void {
		$this->response_body = '{"code":200,"data":{"res":{"api_key":"api","cdn_key":"key","cdn_secret":"secret"}}}';

		$this->assertSame( [ 'res' => [ 'api_key' => 'api', 'cdn_key' => 'key' ] ], ( new Optml_Api() )->create_account( 'user@example.org' ) );
	}
}

<?php
/**
 * Page processing after a fatal error.
 *
 * @package     Optimole-WP
 * @subpackage  Tests
 */

/**
 * Class Test_Fatal_Error_Passthrough.
 */
class Test_Fatal_Error_Passthrough extends WP_UnitTestCase {

	/**
	 * Engine fatals that can cut a query short count as fatal errors.
	 *
	 * @dataProvider fatal_error_types
	 *
	 * @param int $type The error type.
	 */
	public function test_engine_fatal_errors_are_detected( int $type ): void {
		$this->assertTrue( Optml_Manager::is_fatal_error( [ 'type' => $type, 'message' => 'Allowed memory size exhausted' ] ) );
	}

	/**
	 * @return array<string, array{int}>
	 */
	public function fatal_error_types(): array {
		return [
			'E_ERROR'         => [ E_ERROR ],
			'E_PARSE'         => [ E_PARSE ],
			'E_CORE_ERROR'    => [ E_CORE_ERROR ],
			'E_COMPILE_ERROR' => [ E_COMPILE_ERROR ],
		];
	}

	/**
	 * Warnings, notices and deprecations don't stop the page from being processed.
	 *
	 * @dataProvider non_fatal_errors
	 *
	 * @param array<string, mixed>|null $error The last error.
	 */
	public function test_other_errors_are_not_fatal( $error ): void {
		$this->assertFalse( Optml_Manager::is_fatal_error( $error ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>|null}>
	 */
	public function non_fatal_errors(): array {
		return [
			'no error'     => [ null ],
			'E_WARNING'    => [ [ 'type' => E_WARNING ] ],
			'E_NOTICE'     => [ [ 'type' => E_NOTICE ] ],
			'E_DEPRECATED' => [ [ 'type' => E_DEPRECATED ] ],
			'no type'      => [ [ 'message' => 'x' ] ],
		];
	}
}

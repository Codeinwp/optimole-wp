<?php
/**
 * QA only: adds strings to test the translation check (issue #1272). Not loaded anywhere. Do not merge.
 *
 * @package Optimole
 */

// Close to the existing "Can not connect to Optimole service", so the model should suggest a match.
esc_html__( 'Cannot connect to the Optimole service', 'optimole-wp' );
// New wording with no close match.
esc_html__( 'Skip lazy loading for images inside the site header', 'optimole-wp' );

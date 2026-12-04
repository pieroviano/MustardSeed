<?php
/**
 * Mustard Seed child theme.
 */

add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_style( 'mustard-seed', get_stylesheet_uri(), array(), wp_get_theme()->get( 'Version' ) );
} );

add_action( 'after_setup_theme', function () {
	add_editor_style( 'style.css' );
} );

// Current year for the footer copyright, e.g. [ms_year].
add_shortcode( 'ms_year', function () {
	return esc_html( wp_date( 'Y' ) );
} );

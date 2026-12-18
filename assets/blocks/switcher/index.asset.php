<?php
/**
 * Hand-written asset manifest — this block ships UNBUILT (plain createElement,
 * no JSX), so there is no bundler to generate one. WP reads it to attach the
 * script dependencies; without it the editor script would load dep-less and
 * every wp.* global would be undefined.
 *
 * @package ZeroLingua
 */

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
	'version'      => ZERO_LINGUA_VERSION,
);

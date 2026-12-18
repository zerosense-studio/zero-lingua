<?php
/**
 * The page's language as a Bricks ELEMENT CONDITION («Zerø Lingua → Language, is / is not»).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;

final class LanguageCondition {

	/** The group in the condition picker. */
	public const GROUP = 'zero_lingua';

	/** The condition's key, stored in the element's `_conditions` items. */
	public const KEY = 'zero_lingua_language';

	/**
	 * The builder's query parameter: Bricks' BRICKS_BUILDER_PARAM (functions.php, a plain
	 * define), which is not defined yet when this registers — at plugins_loaded, before the
	 * theme loads.
	 */
	public const BUILDER_PARAM = 'bricks';

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context
	) {}

	public function register(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION): the filters are Bricks 2.4's.
		if ( ! Documents::active() ) {
			return;
		}
		add_filter( 'bricks/conditions/result', array( $this, 'result' ), 10, 3 );
		// THE PICKER, on the builder's request only: bricks_is_builder(), read the way Bricks
		// reads it (the theme, and so the function, loads after this runs). A visitor's
		// request, a REST or AJAX call and wp-admin never run the group callback Bricks would
		// apply at their wp_loaded for nobody.
		if ( ! is_admin() && isset( $_GET[ self::BUILDER_PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only asks whether this is the builder's page, as bricks_is_builder() does; nothing is read from it.
			add_filter( 'bricks/conditions/groups', array( $this, 'groups' ) );
			add_filter( 'bricks/conditions/options', array( $this, 'options' ) );
		}
	}

	/**
	 * @param mixed $groups
	 * @return mixed
	 */
	public function groups( $groups ) {
		if ( ! is_array( $groups ) ) {
			return $groups;
		}
		$groups[] = array(
			'name'  => self::GROUP,
			'label' => 'Zerø Lingua',
		);
		return $groups;
	}

	/**
	 * The condition's controls — asked by Bricks in the builder only.
	 *
	 * @param mixed $options
	 * @return mixed
	 */
	public function options( $options ) {
		if ( ! is_array( $options ) ) {
			return $options;
		}
		$languages = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$code               = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$native             = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			$languages[ $code ] = $native . ' (' . $code . ')';
		}
		$options[] = array(
			'key'     => self::KEY,
			'group'   => self::GROUP,
			'label'   => esc_html__( 'Language', 'zero-lingua' ),
			'compare' => array(
				'type'        => 'select',
				'options'     => array(
					'==' => esc_html__( 'is', 'zero-lingua' ),
					'!=' => esc_html__( 'is not', 'zero-lingua' ),
				),
				'placeholder' => esc_html__( 'is', 'zero-lingua' ),
			),
			'value'   => array(
				'type'    => 'select',
				'options' => $languages,
			),
		);
		return $options;
	}

	/**
	 * @param mixed $render    Bricks' verdict for this item
	 * @param mixed $key       the item's condition key
	 * @param mixed $condition the item: `compare` ('==' when absent, as Bricks reads it) and
	 *                         `value`, a code — or a list of codes, «any of them»
	 * @return mixed
	 */
	public function result( $render, $key = '', $condition = array() ) {
		if ( self::KEY !== $key ) {
			return $render;
		}
		$condition = is_array( $condition ) ? $condition : array();
		$chosen    = array_map( 'strval', (array) ( $condition['value'] ?? array() ) );
		$is        = in_array( $this->context->code(), $chosen, true );
		return '!=' === ( $condition['compare'] ?? '==' ) ? ! $is : $is;
	}
}

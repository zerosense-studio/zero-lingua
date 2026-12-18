<?php
/**
 * A selector the server refuses to resolve — the 400 of docs/SELECTOR-CONTRACT.md.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

final class SelectorError extends \InvalidArgumentException {

	/** Every code the contract names, in its order. The contract test reads this list. */
	public const CODES = array(
		'zl_selector_missing',
		'zl_selector_langs_required',
		'zl_selector_lang_unknown',
		'zl_selector_scope_invalid',
		'zl_selector_targets_invalid',
		'zl_selector_status_unknown',
		'zl_selector_filter_misplaced',
		'zl_selector_filter_unknown',
		'zl_selector_status_not_allowed',
		'zl_selector_cursor_invalid',
		'zl_selector_before',
		'zl_selector_upto',
	);

	public function __construct( public readonly string $error_code, string $message ) {
		parent::__construct( $message );
	}

	/** The REST shape: a 400 WP_Error with the contract's code. */
	public function toWpError(): \WP_Error {
		return new \WP_Error( $this->error_code, $this->getMessage(), array( 'status' => 400 ) );
	}
}

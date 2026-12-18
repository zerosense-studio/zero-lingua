<?php
/**
 * The selector: a description of a set, never a list the client worked out (docs/SELECTOR-DESIGN.md,
 * docs/SELECTOR-CONTRACT.md).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a SelectorError message travels as JSON in a 400 WP_Error, never as HTML.

final class Selector {

	/** The panel's words (Admin\Hub::word()), in the order the rail paints them. */
	public const WORDS = array( 'translated', 'needs_review', 'in_progress', 'not_translated' );

	/**
	 * CLI and wp-admin speak done/todo; the server translates them. The console's «to approve» (L26722) is
	 * `needs_review` and what is all served with some of it read by nobody (`unread`, no word of its own).
	 */
	public const ALIASES = array(
		'done'       => array( 'translated' ),
		'todo'       => array( 'needs_review', 'in_progress', 'not_translated' ),
		'to_approve' => array( 'needs_review', 'unread' ),
	);

	/**
	 * Every post the hub lists, of every content type (the console's «All content» view, Units::postIds()).
	 * A name no post type can have: a post type's is a sanitize_key, never with `@`.
	 */
	public const ALL = '@all';

	/** Scope types that are not post types. */
	public const CONTAINER_TYPES = array( 'terms', 'menus', 'forms', 'json-loops', 'strings', self::ALL );

	/** What a target may be. `component` is a post, named as the document scope names it. */
	public const TARGET_KINDS = array( 'post', 'component', 'term', 'menu', 'form', 'loop', 'string' );

	/** The DoS bound on `targets`, the same as every other array route (PanelRoutes::MAX_BATCH). */
	public const MAX_TARGETS = 500;

	/**
	 * @param array<int,array{id:int|string,kind:string}>|null $targets
	 * @param string[]                                         $langs
	 * @param string[]                                         $status
	 * @param string[]                                         $kinds
	 * @param string[]                                         $taxonomies
	 */
	private function __construct(
		public readonly ?string $type,
		public readonly int $document,
		public readonly bool $site_identity,
		public readonly ?array $targets,
		public readonly array $langs,
		public readonly array $status,
		public readonly string $search,
		public readonly array $kinds,
		public readonly array $taxonomies
	) {}

	/**
	 * Parse and validate. `$site` says what exists here:
	 *   langs       enabled target language codes (never the source);
	 *   types       post types the hub lists (Hub::searchTypes());
	 *   kinds       the strings pool's kind keys (StringMembership::poolKinds());
	 *   taxonomies  the terms scope's taxonomies (TaxonomyTranslator::panelTaxonomies());
	 *   wide        false for a reviewer alone: no scope of the site's but «All content» (Units::site()).
	 *
	 * @param mixed                                                                           $raw
	 * @param array{langs:string[],types:string[],kinds:string[],taxonomies:string[],wide?:bool} $site
	 * @throws SelectorError With a contract code.
	 */
	public static function parse( $raw, array $site ): self {
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			throw new SelectorError( 'zl_selector_missing', __( 'Send the set as a `selector` object.', 'zero-lingua' ) );
		}

		// LANGUAGES FIRST: the one rule this whole design refuses to default.
		$langs = self::keys( $raw['langs'] ?? array() );
		if ( array() === $langs ) {
			throw new SelectorError( 'zl_selector_langs_required', __( 'Name the languages to act on — an empty list never means every language.', 'zero-lingua' ) );
		}
		foreach ( $langs as $lang ) {
			if ( ! in_array( $lang, $site['langs'], true ) ) {
				/* translators: %s: a language code. */
				throw new SelectorError( 'zl_selector_lang_unknown', sprintf( __( '«%s» is not an active target language on this site.', 'zero-lingua' ), $lang ) );
			}
		}

		$has_scope   = isset( $raw['scope'] ) && null !== $raw['scope'];
		$has_targets = isset( $raw['targets'] ) && null !== $raw['targets'];
		if ( $has_scope === $has_targets ) {
			throw new SelectorError( 'zl_selector_scope_invalid', __( 'Describe the set with exactly one of `scope` or `targets`.', 'zero-lingua' ) );
		}

		$type          = null;
		$document      = 0;
		$site_identity = false;
		$targets       = null;
		if ( $has_scope ) {
			$scope = $raw['scope'];
			if ( ! is_array( $scope ) || 1 !== count( $scope ) ) {
				throw new SelectorError( 'zl_selector_scope_invalid', __( '`scope` holds exactly one of `type`, `document` or `site_identity`.', 'zero-lingua' ) );
			}
			if ( array_key_exists( 'type', $scope ) ) {
				$type = is_string( $scope['type'] ) ? $scope['type'] : '';
				if ( ! in_array( $type, ( $site['wide'] ?? true ) ? self::CONTAINER_TYPES : array( self::ALL ), true ) && ! in_array( $type, $site['types'], true ) ) {
					/* translators: %s: the scope type that was sent. */
					throw new SelectorError( 'zl_selector_scope_invalid', sprintf( __( '«%s» is not a scope this site lists.', 'zero-lingua' ), $type ) );
				}
			} elseif ( array_key_exists( 'document', $scope ) ) {
				$document = self::positiveInt( $scope['document'] );
				if ( $document < 1 ) {
					throw new SelectorError( 'zl_selector_scope_invalid', __( '`scope.document` is a post id.', 'zero-lingua' ) );
				}
			} elseif ( array_key_exists( 'site_identity', $scope ) && true === $scope['site_identity'] && ( $site['wide'] ?? true ) ) {
				$site_identity = true;
			} else {
				throw new SelectorError( 'zl_selector_scope_invalid', __( '`scope` holds exactly one of `type`, `document` or `site_identity`.', 'zero-lingua' ) );
			}
		} else {
			$targets = self::targets( $raw['targets'] );
		}

		$status = array();
		foreach ( self::keys( $raw['status'] ?? array() ) as $word ) {
			if ( isset( self::ALIASES[ $word ] ) ) {
				$status = array_merge( $status, self::ALIASES[ $word ] );
			} elseif ( in_array( $word, self::WORDS, true ) ) {
				$status[] = $word;
			} else {
				/* translators: 1: the status word that was sent, 2: the accepted words. */
				throw new SelectorError( 'zl_selector_status_unknown', sprintf( __( '«%1$s» is not a status. Use %2$s.', 'zero-lingua' ), $word, implode( ', ', array_merge( self::WORDS, array_keys( self::ALIASES ) ) ) ) );
			}
		}
		// Normalised to the vocabulary's order, so «todo» and its three words are the
		// same selector.
		$status = array_values( array_intersect( array_merge( self::WORDS, array( 'unread' ) ), $status ) );

		$search     = trim( is_string( $raw['search'] ?? null ) ? (string) $raw['search'] : '' );
		$kinds      = self::keys( $raw['kinds'] ?? array() );
		$taxonomies = self::keys( $raw['taxonomies'] ?? array() );
		if ( '' !== $search && null === $type ) {
			throw new SelectorError( 'zl_selector_filter_misplaced', __( '`search` narrows a `scope.type` only.', 'zero-lingua' ) );
		}
		if ( array() !== $kinds ) {
			if ( 'strings' !== $type ) {
				throw new SelectorError( 'zl_selector_filter_misplaced', __( '`kinds` narrows the strings scope only.', 'zero-lingua' ) );
			}
			$unknown = array_diff( $kinds, $site['kinds'] );
			if ( array() !== $unknown ) {
				/* translators: %s: the kinds that were not recognised. */
				throw new SelectorError( 'zl_selector_filter_unknown', sprintf( __( 'Unknown string kinds: %s.', 'zero-lingua' ), implode( ', ', $unknown ) ) );
			}
		}
		if ( array() !== $taxonomies ) {
			if ( 'terms' !== $type ) {
				throw new SelectorError( 'zl_selector_filter_misplaced', __( '`taxonomies` narrows the terms scope only.', 'zero-lingua' ) );
			}
			$unknown = array_diff( $taxonomies, $site['taxonomies'] );
			if ( array() !== $unknown ) {
				/* translators: %s: the taxonomies that were not recognised. */
				throw new SelectorError( 'zl_selector_filter_unknown', sprintf( __( 'Unknown taxonomies: %s.', 'zero-lingua' ), implode( ', ', $unknown ) ) );
			}
		}
		sort( $kinds );
		sort( $taxonomies );

		return new self( $type, $document, $site_identity, $targets, $langs, $status, $search, $kinds, $taxonomies );
	}

	/**
	 * Rebuild a stored selector (a queue job's) without re-asking the site: it was valid when stored.
	 *
	 * @param array<mixed> $row
	 */
	public static function fromStored( array $row ): self {
		$strings = static function ( mixed $raw ): array {
			$out = array();
			foreach ( is_array( $raw ) ? $raw : array() as $v ) {
				$out[] = is_scalar( $v ) ? (string) $v : '';
			}
			return $out;
		};
		$targets = null;
		if ( isset( $row['targets'] ) && is_array( $row['targets'] ) ) {
			$targets = array();
			foreach ( $row['targets'] as $t ) {
				if ( is_array( $t ) && ( is_int( $t['id'] ?? null ) || is_string( $t['id'] ?? null ) ) && is_string( $t['kind'] ?? null ) ) {
					$targets[] = array( 'id' => $t['id'], 'kind' => $t['kind'] );
				}
			}
		}
		return new self(
			isset( $row['type'] ) && is_scalar( $row['type'] ) ? (string) $row['type'] : null,
			is_numeric( $row['document'] ?? null ) ? (int) $row['document'] : 0,
			! empty( $row['site_identity'] ),
			$targets,
			$strings( $row['langs'] ?? array() ),
			$strings( $row['status'] ?? array() ),
			is_scalar( $row['search'] ?? null ) ? (string) $row['search'] : '',
			$strings( $row['kinds'] ?? array() ),
			$strings( $row['taxonomies'] ?? array() )
		);
	}

	/**
	 * The canonical form: what is stored, and what is hashed.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return array(
			'type'          => $this->type,
			'document'      => $this->document,
			'site_identity' => $this->site_identity,
			'targets'       => $this->targets,
			'langs'         => $this->langs,
			'status'        => $this->status,
			'search'        => $this->search,
			'kinds'         => $this->kinds,
			'taxonomies'    => $this->taxonomies,
		);
	}

	/** The same set in ONE language — a queue job's selector. */
	public function inLang( string $lang ): self {
		return new self( $this->type, $this->document, $this->site_identity, $this->targets, array( $lang ), $this->status, $this->search, $this->kinds, $this->taxonomies );
	}

	/**
	 * What makes two runs the same run: the canonical selector plus whatever else changes the answer (the verb,
	 * `force`, `locked`, the user). Order-independent in `langs`, because «fr, de» and «de, fr» are one set.
	 *
	 * @param array<string,mixed> $extra
	 */
	public function fingerprint( string $verb, array $extra = array() ): string {
		$canon          = $this->toArray();
		$langs          = $this->langs;
		sort( $langs );
		$canon['langs'] = $langs;
		ksort( $extra );
		return substr( sha1( (string) json_encode( array( $verb, $canon, $extra ) ) ), 0, 20 );
	}

	/** An empty `status` filters nothing. */
	public function matches( string $word ): bool {
		return array() === $this->status || in_array( $word, $this->status, true );
	}

	/* ------------------------------------------------------------- helpers -- */

	/**
	 * A list of keys, normalised the way sanitize_key() does it — without WordPress.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function keys( $value ): array {
		if ( is_string( $value ) ) {
			$value = '' === trim( $value ) ? array() : explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$key = (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $item ) );
			if ( '' !== $key ) {
				$out[ $key ] = true;
			}
		}
		return array_keys( $out );
	}

	/** @param mixed $value */
	private static function positiveInt( $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		return is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0;
	}

	/**
	 * @param mixed $raw
	 * @return array<int,array{id:int|string,kind:string}>
	 */
	private static function targets( $raw ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw ) {
			throw new SelectorError( 'zl_selector_targets_invalid', __( '`targets` is a non-empty list of { id, kind }.', 'zero-lingua' ) );
		}
		if ( count( $raw ) > self::MAX_TARGETS ) {
			/* translators: %d: the most targets one selector may name. */
			throw new SelectorError( 'zl_selector_targets_invalid', sprintf( __( 'A selector names at most %d targets — describe a larger set with a scope.', 'zero-lingua' ), self::MAX_TARGETS ) );
		}
		$out = array();
		foreach ( $raw as $target ) {
			$kind = is_array( $target ) && is_string( $target['kind'] ?? null ) ? (string) $target['kind'] : '';
			$id   = is_array( $target ) ? ( $target['id'] ?? null ) : null;
			if ( ! in_array( $kind, self::TARGET_KINDS, true ) ) {
				throw new SelectorError( 'zl_selector_targets_invalid', __( 'A target\'s `kind` is post, component, term, menu, form, loop or string.', 'zero-lingua' ) );
			}
			if ( 'string' === $kind ) {
				$id = is_string( $id ) ? strtolower( $id ) : '';
				if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
					throw new SelectorError( 'zl_selector_targets_invalid', __( 'A string target\'s `id` is its hash.', 'zero-lingua' ) );
				}
			} elseif ( 'loop' === $kind ) {
				$id = is_scalar( $id ) ? trim( (string) $id ) : '';
				if ( '' === $id ) {
					throw new SelectorError( 'zl_selector_targets_invalid', __( 'A loop target\'s `id` is the loop\'s key.', 'zero-lingua' ) );
				}
			} else {
				$id = self::positiveInt( $id );
				if ( $id < 1 ) {
					throw new SelectorError( 'zl_selector_targets_invalid', __( 'A target\'s `id` is a positive id for its kind.', 'zero-lingua' ) );
				}
			}
			// `component` is a post; one identity per unit, so a post named twice is one.
			$kind                     = 'component' === $kind ? 'post' : $kind;
			$out[ $kind . '|' . $id ] = array( 'id' => $id, 'kind' => $kind );
		}
		return array_values( $out );
	}
}

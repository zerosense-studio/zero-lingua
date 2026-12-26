<?php
/**
 * Custom-field VALUES on a Bricks page, the door adapter.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\FieldSources;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Translate\Elision;
use ZeroLingua\Translate\Resolver;

final class FieldValues {

	/**
	 * Tag prefix → the namespace DynamicFields (and the per-field opt-out filter) know it by. Pods, CMB2 and
	 * Toolset have no Etch namespace: the name is what the opt-out filter receives, nothing else keys on it.
	 *
	 * @var array<string,string>
	 */
	public const PROVIDERS = array(
		'cf_'   => 'meta',
		'acf_'  => 'acf',
		'mb_'   => 'metabox',
		'je_'   => 'jetengine',
		'pods_' => 'pods',
		'cmb2_' => 'cmb2',
		'ts_'   => 'toolset',
	);

	/**
	 * The namespaces whose editor field Bricks 2.4 prints through `Helpers::parse_editor_content()`
	 * (Meta Box, CMB2, Toolset `wysiwyg`). Other providers hand the value over as their plugin
	 * formatted it, or raw.
	 */
	private const EDITOR_FORMATTED = array( 'metabox', 'cmb2', 'toolset' );

	/**
	 * One frame per `render_content` call still open: its pre-render template, context,
	 * and the field values printed inside it.
	 *
	 * @var array<int,array{tpl:string,ctx:string,printed:array<int,string>}>
	 */
	private array $frames = array();

	public function __construct(
		private readonly DynamicFields $fields,
		private readonly Resolver $resolver
	) {}

	/** Serving side. Every hook is a `bricks/*` filter: inert without Bricks. */
	public function registerApplier(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION): one lane, one answer — a site
		// whose Bricks elements are not translated does not get its Bricks field
		// VALUES translated either, which is what «the lane is off» has to mean.
		if ( ! Documents::active() ) {
			return;
		}
		// After Bricks' own fallback handler (10): a `{cf_x:fallback}` that fell
		// back is the fallback text, and that is what gets translated.
		add_filter( 'bricks/dynamic_data/format_value', array( $this, 'formatValue' ), 20, 5 );
		// Around Bricks' own renderer (10), which is what calls the filter above.
		add_filter( 'bricks/dynamic_data/render_content', array( $this, 'openComposite' ), 9, 3 );
		add_filter( 'bricks/dynamic_data/render_content', array( $this, 'closeComposite' ), PHP_INT_MAX, 3 );
	}

	/**
	 * @param mixed $content
	 * @param mixed $post
	 * @param mixed $context
	 * @return mixed
	 */
	public function openComposite( $content, $post = null, $context = 'text' ) {
		$this->frames[] = array(
			'tpl'     => is_string( $content ) ? $content : '',
			'ctx'     => is_string( $context ) ? $context : 'text',
			'printed' => array(),
		);
		return $content;
	}

	/**
	 * Declare the text nodes of a finished composite that hold a field value this
	 * door printed into it (class docblock, PLAN-DEUDA D22), after contextual elision.
	 *
	 * @param mixed $content
	 * @param mixed $post
	 * @param mixed $context
	 * @return mixed
	 */
	public function closeComposite( $content, $post = null, $context = 'text' ) {
		$frame = array_pop( $this->frames );
		if ( null === $frame || ! is_string( $content ) ) {
			return $content;
		}
		$lang = 'text' === $frame['ctx'] ? $this->fields->translatingLanguage() : '';
		if ( '' !== $lang && '' !== $frame['tpl'] && $frame['tpl'] !== $content ) {
			$content = Elision::afterExpressions( $frame['tpl'], $content, $lang );
		}
		$printed = $frame['printed'];
		if ( empty( $printed ) ) {
			return $content;
		}
		foreach ( preg_split( '/<[^>]*>/', $content ) ?: array() as $piece ) {
			$text = self::spelling( $piece );
			foreach ( $printed as $value ) {
				if ( '' !== $text && str_contains( $text, $value ) ) {
					$this->resolver->refuse( $text );
					break;
				}
			}
		}
		return $content;
	}

	/** Decoded and trimmed, the way `Translate\Refused` and the seam's tokens spell a text. */
	private static function spelling( string $text ): string {
		return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @param mixed  $value
	 * @param mixed  $tag
	 * @param mixed  $post_id
	 * @param mixed  $filters
	 * @param mixed  $context text | link | image | media | video…
	 * @return mixed
	 */
	public function formatValue( $value, $tag, $post_id, $filters, $context ) {
		if ( Documents::off( 'bricks-fields' ) ) {
			is_string( $value ) && 'text' === $context && $this->note( $value ); // still declared: the seam makes no row of it
			return $value;
		}
		// Every step asks Bricks' private registries (Providers, Query, Helpers): one that moved in an
		// update throws here, and nothing above this filter catches it (Render\SourceOnFailure).
		try {
			return $this->serveFormatted( $value, $tag, is_numeric( $post_id ) ? (int) $post_id : 0, $context );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'Bricks field value', $e );
			return $value;
		}
	}

	/**
	 * formatValue() itself, unguarded.
	 *
	 * @param mixed $value
	 * @param mixed $tag
	 * @param mixed $context
	 * @return mixed
	 */
	private function serveFormatted( $value, $tag, int $post_id, $context ) {
		if ( 'text' !== $context || ! is_string( $value ) || '' === $value || ! is_string( $tag ) ) {
			return $value;
		}
		$ns = self::namespaceOf( $tag );
		if ( null === $ns ) {
			return $value;
		}
		$declared      = self::declared( $tag, $ns );
		[ $type, $id ] = self::object( $declared, $ns, $post_id );
		$key           = self::choiceKey( $declared, $value );
		// Bricks echoes text-context values as they are — no escaping of its own —
		// so the translation is handed over as stored, not decoded. With the formatter
		// an editor field was printed through, so the core can tell the printing of a
		// stored text from a text of its own (DynamicFields::storedFormOf()); and with
		// whether the field holds text of the object's at all (holdsText()).
		$field   = is_array( $declared['field'] ?? null ) ? $declared['field'] : array();
		$parent  = is_array( $declared['parent'] ?? null ) ? $declared['parent'] : array();
		$unautop = 'acf' === $ns
			&& 'wysiwyg' === ( $field['type'] ?? '' )
			&& 'group' === ( $parent['type'] ?? '' )
			&& empty( $declared['nested_group'] );
		$format  = self::formatterFor( $ns, $declared )
			?? ( 'acf' === $ns && false !== stripos( $value, '</p>' ) ? DynamicFields::acfFormatter( true ) : null );
		$served  = $this->fields->serveValue( $value, $ns, self::leafOf( $tag, $ns ), $type, $id, false, $format, ! $key && self::holdsText( $declared, $ns, $type, $id ), ! $unautop, isset( $field['type'] ) ? 'wysiwyg' === $field['type'] : null );
		// Noted for the composite it lands in, as PRINTED: on a translated page the
		// text node holds the translation, not the source. A value rendered outside
		// `render_content` has no frame and nothing to declare; a choice's key is not declared.
		if ( ! $key ) {
			$this->note( $served );
		}
		return $served;
	}

	/** What a value printed, for the composite frame it lands in (closeComposite()). */
	private function note( string $printed ): void {
		if ( array() === $this->frames ) {
			return;
		}
		foreach ( preg_split( '/<[^>]*>/', $printed ) ?: array() as $piece ) {
			$piece = self::spelling( $piece );
			if ( '' !== $piece ) {
				$this->frames[ array_key_last( $this->frames ) ]['printed'][] = $piece;
			}
		}
	}

	/**
	 * What Bricks runs over a stored editor value of this namespace before `format_value` (or ACF's
	 * `acf_the_content` when `$declared` names an ACF `wysiwyg` field). Null where printed raw.
	 *
	 * @param array<string,mixed> $declared
	 * @return (\Closure(string):string)|null
	 */
	public static function formatterFor( string $ns, array $declared = array() ): ?\Closure {
		$field  = is_array( $declared['field'] ?? null ) ? $declared['field'] : array();
		$parent = is_array( $declared['parent'] ?? null ) ? $declared['parent'] : array();
		if ( 'acf' === $ns && 'wysiwyg' === ( $field['type'] ?? '' ) ) {
			$autop = ! ( 'group' === ( $parent['type'] ?? '' ) && empty( $declared['nested_group'] ) );
			return DynamicFields::acfFormatter( $autop );
		}
		$helpers = '\Bricks\Helpers';
		if ( ! in_array( $ns, self::EDITOR_FORMATTED, true ) || ! is_callable( array( $helpers, 'parse_editor_content' ) ) ) {
			return null;
		}
		return static function ( string $value ) use ( $helpers ): string {
			$printed = (string) $helpers::parse_editor_content( $value );
			return function_exists( 'wp_kses_post' ) ? (string) wp_kses_post( $printed ) : $printed;
		};
	}

	/**
	 * The residue takes the storage reads' type decision (FieldSources::METABOX_ATTACHMENT_TYPES,
	 * METABOX_NO_LANGUAGE_TYPES): a Meta Box `video` prints as a download link, which must not become a
	 * FIELD row when storage refuses the field. Type read from the object's registry as storage does.
	 * Meta Box only: storage takes no type decision for CMB2 or Toolset.
	 *
	 * @param array<string,mixed> $declared declared()
	 */
	private static function holdsText( array $declared, string $ns, string $type, int $id ): bool {
		if ( 'metabox' !== $ns ) {
			return true;
		}
		$field_id = is_array( $declared['field'] ?? null ) ? ( $declared['field']['id'] ?? null ) : null;
		if ( ! is_string( $field_id ) || '' === $field_id ) {
			return true;
		}
		$parent = is_array( $declared['parent'] ?? null ) ? ( $declared['parent']['id'] ?? '' ) : '';
		return ! FieldSources::metaboxFieldNotText( $type, $id, $field_id, is_string( $parent ) ? $parent : '' );
	}

	/**
	 * A CHOICE FIELD'S STORED KEY, printed as stored (ACF's «value» format, `:value`), is no text
	 * of the object's (DECISIONS «La clave guardada de un campo de opción», 20-10): this door
	 * cannot tell a class from a text, so it neither notes nor declares it, and rung 5 takes it
	 * only where the page prints it as visible text. A key that is also its own label is a label.
	 *
	 * @param array<string,mixed> $declared declared()
	 */
	private static function choiceKey( array $declared, string $value ): bool {
		$field   = (array) ( $declared['field'] ?? array() );
		$options = $field['choices'] ?? $field['options'] ?? null;
		if ( ! is_array( $options ) || ! in_array( (string) ( $field['type'] ?? '' ), array( ...FieldSources::METABOX_CHOICE_TYPES, 'checkbox' ), true ) ) {
			return false;
		}
		return array() === array_diff( explode( ', ', $value ), array_map( 'strval', array_keys( $options ) ) ) && ! in_array( $value, $options, true );
	}

	/**
	 * Bricks' own registration of a tag — `field` (the provider's definition, as Bricks
	 * annotated it) and, for a sub-field, `parent` — from the provider registry every
	 * `{…}` is rendered through (Providers::get_registered_provider(), Bricks 1.9.9, under
	 * the floor). Empty when Bricks is not there or does not know the tag.
	 *
	 * @return array<string,mixed>
	 */
	private static function declared( string $tag, string $ns ): array {
		$providers = '\Bricks\Integrations\Dynamic_Data\Providers';
		if ( ! class_exists( $providers, false ) || ! is_callable( array( $providers, 'get_registered_provider' ) ) ) {
			return array();
		}
		$provider = $providers::get_registered_provider( 'meta' === $ns ? 'wp' : $ns );
		$tags     = is_object( $provider ) && method_exists( $provider, 'get_tags' ) ? $provider->get_tags() : null;
		return is_array( $tags ) && is_array( $tags[ $tag ] ?? null ) ? $tags[ $tag ] : array();
	}

	/** The namespace a tag's provider prefix maps to, or null for a non-field tag. */
	public static function namespaceOf( string $tag ): ?string {
		foreach ( self::PROVIDERS as $prefix => $ns ) {
			if ( str_starts_with( $tag, $prefix ) && strlen( $tag ) > strlen( $prefix ) ) {
				return $ns;
			}
		}
		return null;
	}

	/**
	 * The SLOT, in the storage read's words (the meta key): `cf_price`, `acf_price`, `mb_page_price`,
	 * `pods_book_price` and `ts_price` → `price`. A repeater row's tag cannot name its index, so a
	 * per-row slot override is unreachable here (the inherited default still translates).
	 */
	public static function leafOf( string $tag, string $ns ): string {
		$prefix = (string) array_search( $ns, self::PROVIDERS, true );
		$rest   = substr( $tag, strlen( $prefix ) );
		if ( in_array( $ns, array( 'metabox', 'pods' ), true ) ) {
			$cut = strpos( $rest, '_' );
			if ( false !== $cut && $cut < strlen( $rest ) - 1 ) {
				$rest = substr( $rest, $cut + 1 );
			}
		}
		return $rest;
	}

	/**
	 * Where each provider's registration (Bricks 2.4 get_fields()) says what KIND of object a field belongs to:
	 * the annotated key, and its values → post | term | user | option.
	 *
	 * @var array<string,array{0:string,1:array<string,string>}>
	 */
	private const KINDS = array(
		'metabox'   => array( '_brx_object_type', array( 'post' => 'post', 'term' => 'term', 'user' => 'user', 'setting' => 'option' ) ),
		'jetengine' => array( '_brx_type', array( 'post' => 'post', 'term' => 'term', 'user' => 'user', 'page' => 'option' ) ),
		'pods'      => array( 'object_type', array( 'post_type' => 'post', 'taxonomy' => 'term', 'user' => 'user', 'settings' => 'option' ) ),
	);

	/**
	 * The object the value belongs to, as the providers resolve it: an option field → `('option', 0)`
	 * (site-wide, not counted on every page); a loop item of the tag's kind; a term or user field → the
	 * queried object (or the current user); a post field → the post. A term or user field with nothing
	 * of its kind to read stays site-wide; an undeclared tag keeps the loop item or the post.
	 *
	 * @param array<string,mixed> $declared declared()
	 * @return array{0:string,1:int}
	 */
	private static function object( array $declared, string $ns, int $post_id ): array {
		$kinds = self::kinds( $declared, $ns );
		if ( in_array( 'option', $kinds, true ) ) {
			return array( 'option', 0 );
		}
		$item = self::loopItem();
		if ( null !== $item && ( array() === $kinds || in_array( $item[0], $kinds, true ) ) ) {
			return $item;
		}
		if ( array() !== array_intersect( array( 'term', 'user' ), $kinds ) ) {
			$queried = self::queried( $post_id );
			if ( in_array( 'term', $kinds, true ) && $queried instanceof \WP_Term ) {
				return array( 'term', (int) $queried->term_id );
			}
			if ( in_array( 'user', $kinds, true ) && $queried instanceof \WP_User ) {
				return array( 'user', (int) $queried->ID );
			}
			if ( array( 'user' ) === $kinds && get_current_user_id() > 0 ) {
				return array( 'user', get_current_user_id() );
			}
			if ( ! in_array( 'post', $kinds, true ) ) {
				return array( 'option', 0 );
			}
		}
		return array( 'post', $post_id );
	}

	/**
	 * The kinds of object the tag's field is declared for (KINDS; ACF from the location
	 * rules Bricks reduces to `_bricks_locations` — provider-acf.php
	 * get_fields_locations(), merged from the parent group into a sub-field — any of
	 * post, term, user, option). Empty when nothing is declared.
	 *
	 * @param array<string,mixed> $declared
	 * @return string[]
	 */
	private static function kinds( array $declared, string $ns ): array {
		if ( 'acf' === $ns ) {
			$field_locs  = is_array( $declared['field'] ?? null ) ? (array) ( $declared['field']['_bricks_locations'] ?? array() ) : array();
			$parent_locs = is_array( $declared['parent'] ?? null ) ? (array) ( $declared['parent']['_bricks_locations'] ?? array() ) : array();
			$locations   = array_merge( $field_locs, $parent_locs, (array) ( $declared['_bricks_locations'] ?? array() ) );
			return array_values( array_intersect( array( 'post', 'term', 'user', 'option' ), $locations ) );
		}
		if ( ! isset( self::KINDS[ $ns ] ) ) {
			return array();
		}
		[ $key, $map ] = self::KINDS[ $ns ];
		$kind          = is_array( $declared['field'] ?? null ) ? ( $declared['field'][ $key ] ?? null ) : null;
		return is_string( $kind ) && isset( $map[ $kind ] ) ? array( $map[ $kind ] ) : array();
	}

	/**
	 * The item of the query loop Bricks is inside — a term, a user or a post (its
	 * `$post_id` is then the page's, not the item's) — or null.
	 *
	 * @return array{0:string,1:int}|null
	 */
	private static function loopItem(): ?array {
		// Bricks' loop registry, reached by name: the theme is not a dependency
		// and loads after us, so nothing here may be typed against it.
		$query = '\Bricks\Query';
		if ( class_exists( $query, false ) && is_callable( array( $query, 'is_any_looping' ) ) && $query::is_any_looping() ) {
			$looping = $query::is_any_looping();
			$type    = (string) $query::get_loop_object_type( $looping );
			$object  = $query::get_loop_object( $looping );
			if ( 'term' === $type && is_object( $object ) && isset( $object->term_id ) ) {
				return array( 'term', (int) $object->term_id );
			}
			if ( 'user' === $type && is_object( $object ) && isset( $object->ID ) ) {
				return array( 'user', (int) $object->ID );
			}
			if ( 'post' === $type && is_object( $object ) && isset( $object->ID ) ) {
				return array( 'post', (int) $object->ID );
			}
		}
		return null;
	}

	/**
	 * The object the page is about, asked the way the providers ask it: Bricks' own
	 * helper (a template's preview object in the builder, else WordPress' queried object).
	 *
	 * @return mixed
	 */
	private static function queried( int $post_id ) {
		$helpers = '\Bricks\Helpers';
		if ( class_exists( $helpers, false ) && is_callable( array( $helpers, 'get_queried_object' ) ) ) {
			return $helpers::get_queried_object( $post_id );
		}
		return function_exists( 'get_queried_object' ) ? get_queried_object() : null;
	}
}

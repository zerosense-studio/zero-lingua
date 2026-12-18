<?php
/**
 * WS Form strings via its own translation API (WS_Form_Translate), so WS Form decides what is
 * displayable: `wsf_translate_register` registers on save (walk in the SITE language,
 * speakSite()), `wsf_translate` serves at render and submit, `wsf_translate_plugins` paints our
 * per-form toggle. Cuts in collects(): email metas, and default values unless the form's switch
 * is on (Hidden never; L1881, L23038, L23143). Submitted values are never touched.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Routing\Router;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class WsFormTranslator {

	/** Our id in WS Form's integration registry; their gate reads `translate_zero_lingua` form meta from it. */
	public const PLUGIN_ID = 'zero_lingua';

	/**
	 * The form meta behind our «Translate Default Values» checkbox, named like WS Form's
	 * (`translate_{id}_data_grid`). Ours to read: WS Form has no gate for it.
	 */
	public const DEFAULTS_KEY = 'translate_' . self::PLUGIN_ID . '_default_value';

	/**
	 * Strings handed over since `wsf_translate_start`, hash → skeleton, in walk order.
	 * Flushed ONCE on `wsf_translate_finish`: one unstamped() SELECT per save, not per label.
	 *
	 * @var array<string,string>
	 */
	private array $pending = array();

	/**
	 * Hashes of the last completed walk, in walk order — what stringsFor() returns.
	 *
	 * @var string[]
	 */
	private array $collected = array();

	/**
	 * The last walk's field names, hash => WS Form's string name (`group_29_label`…), for visibleRows().
	 *
	 * @var array<string,string>
	 */
	private array $names = array();

	/**
	 * form id => its toggle, its default-values switch and, with the switch on, its Hidden
	 * fields, as translate() read them on this render (servedForm()).
	 *
	 * @var array<int,array{enabled:bool,defaults:bool,hidden:array<int,true>}>
	 */
	private array $served_forms = array();

	/**
	 * formsList()'s answer for the request; null until asked or after forgetForms().
	 *
	 * @var array<int,array{id:int,label:string,enabled:bool}>|null
	 */
	private ?array $forms = null;

	/** True while stringsFor() runs the host's walk, whose `wsf_translate_start` is ours and moves nothing. */
	private bool $walking = false;

	/** Whether WS Form's own form events forget $forms yet (armed by the first list read). */
	private bool $forms_armed = false;

	/**
	 * What speakSite() moved for the walk in course — [core switched?, parked config] — or null.
	 *
	 * @var array{0:bool,1:array<mixed>|null}|null
	 */
	private ?array $spoken = null;

	/**
	 * hostText()'s map, meta key => WS Form's own text in the site's language; null until asked.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $host_texts = null;

	/** forgetForeignRows()' walks: the locale they speak instead of the site's, and nothing written. */
	private ?string $walk_locale = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** WS Form present? All wiring is inert without the host. */
	public static function hostActive(): bool {
		return class_exists( '\WS_Form_Translate' );
	}

	/** Collector side + the Translations-tab config. Registered when WS Form is active (`hostActive()`). */
	public function registerCollector(): void {
		// `wsf_translate_load` is armed in zero-lingua.php at file-load time: WS Form reads
		// it at plugins_loaded:10, before our boot at 20.
		add_filter( 'wsf_translate_plugins', array( $this, 'plugins' ) );
		add_filter( 'wsf_config_meta_keys', array( $this, 'configMetaKeys' ), 10, 2 );
		add_filter( 'wsf_translate_fieldsets', array( $this, 'translationTabFieldsets' ) );
		add_filter( 'wsf_translate_data_grids', array( $this, 'dataGrids' ), 10, 2 );
		add_action( 'wsf_translate_start', array( $this, 'onStart' ) );
		add_action( 'wsf_translate_register', array( $this, 'onRegister' ), 10, 6 );
		add_action( 'wsf_translate_finish', array( $this, 'onFinish' ) );
	}

	/** Serving side. Inside the dormancy gate, like every applier. */
	public function registerApplier(): void {
		add_filter( 'wsf_translate', array( $this, 'translate' ), 10, 3 );
	}

	/**
	 * @param mixed $plugins
	 * @return array<int,array<string,string>>
	 */
	public function plugins( $plugins ): array {
		$plugins   = is_array( $plugins ) ? $plugins : array();
		$plugins[] = array(
			'id'    => self::PLUGIN_ID,
			'label' => 'Zerø Lingua',
		);
		return $plugins;
	}

	/**
	 * The meta keys behind our fieldset on their Translations tab. Their gates read `translate_{id}` and
	 * `translate_{id}_data_grid` by naming convention (WS_Form_Translate::is_plugin_translation_enabled).
	 *
	 * @param mixed $meta_keys
	 * @param mixed $form_id
	 * @return array<string,mixed>
	 */
	public function configMetaKeys( $meta_keys, $form_id = 0 ): array {
		$meta_keys = is_array( $meta_keys ) ? $meta_keys : array();

		// BORN ON (L3890): the host materialises this default into a new form's meta, so
		// unticking is a real opt-out. Existing forms are not swept: «never touched» and
		// «switched off» both store ''. The default must be set here; a later
		// `wsf_config_meta_keys` filter does not change the birth value.
		$meta_keys[ 'translate_' . self::PLUGIN_ID ] = array(
			'label'       => __( 'Enable', 'zero-lingua' ),
			'type'        => 'checkbox',
			'default'     => 'on',
			'help'        => __( 'When enabled, this form\'s labels, placeholders, help text, choices and messages are registered with Zerø Lingua on each save, and translations are served on the rendered page.', 'zero-lingua' ),
			'data_change' => array(
				'event'  => 'change',
				'action' => 'save',
			),
		);

		// BORN OFF, on purpose: a default value prefills the field, so an unchanged submit
		// would send the page's language — the owner's call, per form. A missing key reads
		// as this default, so older forms are off too.
		$meta_keys[ self::DEFAULTS_KEY ] = array(
			'label'     => __( 'Translate Default Values', 'zero-lingua' ),
			'type'      => 'checkbox',
			'default'   => '',
			'help'      => __( 'When enabled, the default values that prefill this form\'s fields are registered and served translated. A visitor who submits a default value unchanged then sends it in the language of the page. Hidden fields keep their default value as written.', 'zero-lingua' ),
			'condition' => array(
				array(
					'logic'      => '==',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_key'   => 'translate_' . self::PLUGIN_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value' => 'on',
				),
			),
		);

		$meta_keys[ 'translate_' . self::PLUGIN_ID . '_data_grid' ] = array(
			'label'     => __( 'Translate Data Grids', 'zero-lingua' ),
			'type'      => 'checkbox',
			'default'   => 'on',
			'help'      => __( 'When enabled, choice labels in select, checkbox and radio fields are registered too. Fields with a dynamic Data Source are excluded.', 'zero-lingua' ),
			'condition' => array(
				array(
					'logic'      => '==',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_key'   => 'translate_' . self::PLUGIN_ID,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value' => 'on',
				),
			),
		);

		return $meta_keys;
	}

	/**
	 * @param mixed $fieldsets
	 * @return array<int,array<string,mixed>>
	 */
	public function translationTabFieldsets( $fieldsets ): array {
		$fieldsets   = is_array( $fieldsets ) ? $fieldsets : array();
		$fieldsets[] = array(
			'label'     => 'Zerø Lingua',
			'meta_keys' => array(
				'translate_' . self::PLUGIN_ID,
				'translate_' . self::PLUGIN_ID . '_data_grid',
				self::DEFAULTS_KEY,
			),
		);
		return $fieldsets;
	}

	/**
	 * Their data-grid walk runs only when some plugin asks for it; we ask when
	 * our per-form data-grid checkbox is on (Polylang's exact shape).
	 *
	 * @param mixed $enabled
	 * @param mixed $form_object
	 */
	public function dataGrids( $enabled, $form_object ): bool {
		if ( true === $enabled ) {
			return true;
		}
		if ( ! self::hostActive() || ! is_object( $form_object ) ) {
			return (bool) $enabled;
		}
		return \WS_Form_Translate::is_plugin_translation_enabled( $form_object, self::PLUGIN_ID )
			&& \WS_Form_Translate::is_plugin_translate_data_grid_enabled( $form_object, self::PLUGIN_ID );
	}

	public function onStart(): void {
		$this->speakSite();
		$this->pending = array();
		// A walk this instance did not start is the host registering a just-saved form,
		// whose toggle may have moved.
		if ( ! $this->walking ) {
			$this->forgetForms();
		}
	}

	/**
	 * The forms may have moved: formsList() reads the host again. Called by a walk someone
	 * else started (onStart()) and by WS Form's own form events.
	 */
	public function forgetForms(): void {
		$this->forms = null;
	}

	/**
	 * One string from the host's walk. Buffered; the flush happens on finish.
	 *
	 * @param mixed $string_value
	 * @param mixed $string_name
	 * @param mixed $string_title
	 * @param mixed $type
	 * @param mixed $form_id
	 * @param mixed $form_label
	 */
	public function onRegister( $string_value, $string_name = '', $string_title = '', $type = '', $form_id = 0, $form_label = '' ): void {
		if ( ! is_string( $string_value ) || '' === $string_value ) {
			return;
		}
		$form_object = $this->formObject( $form_id );
		if ( ! self::enabledIn( $form_object ) ) {
			return;
		}
		// A data-grid string reaches every listener when ANY plugin turned the grid walk
		// on; our per-form checkbox decides whether we take it (Polylang's guard).
		if (
			self::hostActive() &&
			\WS_Form_Translate::translate_register_is_data_grid_context()
		) {
			$form_object = \WS_Form_Translate::get_registering_form_object();
			if (
				is_object( $form_object ) &&
				! \WS_Form_Translate::is_plugin_translate_data_grid_enabled( $form_object, self::PLUGIN_ID )
			) {
				return;
			}
		}
		$defaults = self::defaultsIn( $form_object );
		$name     = is_scalar( $string_name ) ? (string) $string_name : '';
		if ( ! self::collects( $name, $defaults, $defaults ? self::hiddenFields( $form_object ) : array() ) ) {
			return;
		}
		$unit = $this->extractor->unit( $string_value );
		if ( $unit && ! isset( $this->pending[ (string) $unit['hash'] ] ) ) {
			$this->pending[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
		}
		if ( $unit ) {
			$this->names[ (string) $unit['hash'] ] = $name;
		}
	}

	/**
	 * The walk is complete: write what the memory does not hold (unstamped(), as
	 * MenuTranslator: the is_global latch and the producers OR). One SELECT, zero writes
	 * when nothing changed.
	 */
	public function onFinish(): void {
		$this->collected = array_keys( $this->pending );
		if ( ! empty( $this->pending ) && null === $this->walk_locale ) {
			foreach ( $this->tm->sources()->unstamped( $this->collected, Producer::FORM ) as $hash ) {
				// Site-global: a form is site chrome on any page that embeds it, so
				// approving its strings is an editor-tier act (as menus; L26343).
				$this->tm->sources()->upsertSource( $hash, (string) $this->pending[ $hash ], true, Producer::FORM );
			}
		}
		$this->pending = array();
		$this->speakBack();
	}

	/**
	 * THE WALK SPEAKS THE SITE'S LANGUAGE (or forgetForeignRows()' locale): core switched first,
	 * our page answer parked second (Admin\PanelLocale, measurement 4), the engine not following,
	 * and WS Form's per-request meta config set aside, since it may hold another locale's text.
	 */
	private function speakSite(): void {
		$this->speakBack(); // a walk that threw never reached its finish
		$locale = $this->walk_locale ?? $this->siteLocale();
		LanguageSwitch::suspendFollow();
		$switched = '' !== $locale && switch_to_locale( $locale );
		LanguageSwitch::resumeFollow();
		Router::suspendLocale();
		$this->spoken = array( $switched, self::parkConfig( null ) );
	}

	/** The locale of the site's language: what its content, and the walk, are written in. */
	private function siteLocale(): string {
		return $this->context->atSource(
			function (): string {
				$locale = $this->context->current()['locale'] ?? '';
				return is_scalar( $locale ) ? (string) $locale : '';
			}
		);
	}

	/** speakSite() undone, once. */
	private function speakBack(): void {
		if ( null === $this->spoken ) {
			return;
		}
		[ $switched, $parked ] = $this->spoken;
		$this->spoken          = null;
		self::parkConfig( $parked );
		Router::resumeLocale();
		if ( $switched ) {
			LanguageSwitch::suspendFollow();
			restore_previous_locale();
			LanguageSwitch::resumeFollow();
		}
	}

	/**
	 * WS Form's meta config for this request (`WS_Form_Config::$meta_keys[false]`, read by the
	 * walk) handed back and replaced by $config — null leaves none, so the walk builds its own.
	 *
	 * @param array<mixed>|null $config
	 * @return array<mixed>|null
	 */
	private static function parkConfig( ?array $config ): ?array {
		if ( ! class_exists( '\WS_Form_Config' ) ) {
			return null;
		}
		$was = \WS_Form_Config::$meta_keys[0] ?? null;
		unset( \WS_Form_Config::$meta_keys[0] );
		if ( null !== $config ) {
			\WS_Form_Config::$meta_keys[0] = $config;
		}
		return is_array( $was ) ? $was : null;
	}

	/**
	 * THE ROWS A WALK WROTE IN ANOTHER LANGUAGE, before walks spoke the site's: what WS Form's
	 * .mo answers in each of $locales and not in the site's goes, but only a row no one else
	 * wrote, translated or mapped (forgetUnusedSources()). A text the owner typed is the same in
	 * every locale, so it is never a candidate. Once per re-collect pass (Core\Plugin).
	 *
	 * @param string[] $locales
	 */
	public function forgetForeignRows( array $locales ): int {
		$site    = array_flip( $this->allStrings() );
		$foreign = array();
		try {
			foreach ( array_unique( array_filter( $locales ) ) as $locale ) {
				$this->walk_locale = (string) $locale;
				$foreign          += array_flip( $this->allStrings() );
			}
		} finally {
			$this->walk_locale = null;
		}
		return $this->tm->removal()->forgetUnusedSources( array_keys( array_diff_key( $foreign, $site ) ), Producer::FORM );
	}

	/**
	 * Which of the host's strings we register (pure, unit-tested by name). Default values are OUT (a submitted
	 * value must not depend on the serving language) unless `$defaults` says so, and never a Hidden field's.
	 *
	 * @param array<int,true> $hidden the form's Hidden fields, by id
	 */
	public static function collects( string $string_name, bool $defaults = false, array $hidden = array() ): bool {
		if ( self::isDefaultValue( $string_name ) && ( ! $defaults || self::ofField( $string_name, $hidden ) ) ) {
			return false;
		}
		if ( preg_match( '/_action_\d+_email_/', $string_name ) ) {
			return false;
		}
		return true;
	}

	/** Is this one of the host's default values, by its string name (`…_default_value`, `…_default_value_textarea`)? */
	private static function isDefaultValue( string $string_name ): bool {
		return 1 === preg_match( '/_default_value(?:_textarea)?$/', $string_name );
	}

	/**
	 * Is this string one of these fields' — `field_{id}_…`, WS Form's get_string_name()?
	 *
	 * @param array<int,true> $fields field id => true
	 */
	private static function ofField( string $string_name, array $fields ): bool {
		return array() !== $fields && 1 === preg_match( '/^field_(\d+)_/', $string_name, $m ) && isset( $fields[ (int) $m[1] ] );
	}

	/**
	 * The form's HIDDEN fields (WS Form Pro's `hidden` type), by id: their default value is
	 * sent unseen (a CRM route, a campaign tag), so it must reach the server the same in every
	 * language — the Etch rule for a hidden input (EtchFormat::valueIsRead()). The type is
	 * only in the form object (groups → sections → fields), walked in memory.
	 *
	 * @return array<int,true>
	 */
	private static function hiddenFields( ?object $form_object ): array {
		$hidden = array();
		foreach ( self::listOf( $form_object, 'groups' ) as $group ) {
			foreach ( self::listOf( $group, 'sections' ) as $section ) {
				foreach ( self::listOf( $section, 'fields' ) as $field ) {
					$field = (array) $field;
					if ( 'hidden' === ( $field['type'] ?? '' ) && is_numeric( $field['id'] ?? null ) ) {
						$hidden[ (int) $field['id'] ] = true;
					}
				}
			}
		}
		return $hidden;
	}

	/**
	 * A list WS Form keeps on one of its objects, which it hands as an object or an array.
	 *
	 * @param mixed $parent
	 * @return array<int|string,mixed>
	 */
	private static function listOf( $parent, string $key ): array {
		$list = is_object( $parent ) ? ( $parent->{$key} ?? null ) : ( is_array( $parent ) ? ( $parent[ $key ] ?? null ) : null );
		return is_array( $list ) ? $list : ( is_object( $list ) ? (array) $list : array() );
	}

	/**
	 * One string at serve time. The language gate goes first (the form toggle costs a query, and the walk runs
	 * when ANY registered plugin is enabled). No row → source unchanged.
	 *
	 * @param mixed $string_value
	 * @param mixed $string_name
	 * @param mixed $form_id
	 * @return mixed
	 */
	public function translate( $string_value, $string_name = '', $form_id = 0 ) {
		if ( ! is_string( $string_value ) ) {
			return $string_value;
		}
		if ( ! $this->context->translating() ) {
			return $string_value;
		}
		$form = $this->servedForm( $form_id );
		if ( ! $form['enabled'] ) {
			return $string_value;
		}
		// The default-value cut, enforced here too: a row shared with a label must not decide
		// what the visitor sends (see the class doc).
		$name = is_scalar( $string_name ) ? (string) $string_name : '';
		if ( self::isDefaultValue( $name ) && ( ! $form['defaults'] || self::ofField( $name, $form['hidden'] ) ) ) {
			return $string_value;
		}
		$source = '' === $string_value ? $this->hostText( $name ) : $string_value;
		if ( '' === $source ) {
			return $string_value;
		}
		$translated = $this->resolver->translateText( $source, $this->context->code() );
		return null !== $translated ? $translated : $string_value;
	}

	/**
	 * The text WS Form puts in an empty meta (its config's `translate_empty_key`), in the SITE's
	 * language — what the walk collected — by the meta key that ends the string's name; '' when it
	 * fills none. One build per request (speakSite()), kept in the object cache per locale and version.
	 */
	private function hostText( string $string_name ): string {
		if ( null === $this->host_texts && class_exists( '\WS_Form_Config' ) ) {
			$key              = 'wsf_empty:' . ( defined( 'WS_FORM_VERSION' ) ? WS_FORM_VERSION : '' ) . ':' . $this->siteLocale();
			$cached           = wp_cache_get( $key, 'zero_lingua' );
			$this->host_texts = is_array( $cached ) ? $cached : null;
			if ( null === $this->host_texts ) {
				$this->speakSite();
				try {
					$config = (array) \WS_Form_Config::get_meta_keys( 0, false, true );
				} finally {
					$this->speakBack();
				}
				$this->host_texts = array();
				foreach ( $config as $meta_key => $meta ) {
					$empty = is_array( $meta ) ? ( $meta['translate_empty_key'] ?? null ) : null;
					if ( is_string( $empty ) && is_string( $meta[ $empty ] ?? null ) ) {
						$this->host_texts[ (string) $meta_key ] = $meta[ $empty ];
					}
				}
				wp_cache_set( $key, $this->host_texts, 'zero_lingua' );
			}
		}
		return (string) ( $this->host_texts[ (string) preg_replace( '/^(?:form|group|section|field)_\d+_/', '', $string_name ) ] ?? '' );
	}

	/**
	 * The host's own variables in a string — `#blog_name`, `#user_email`, … A SORTED MULTISET, like
	 * `Marks::marksOf`: a translation may move a variable, and losing one of two is still a loss.
	 *
	 * @return string[]
	 */
	public static function variables( string $text ): array {
		preg_match_all( '/#[a-zA-Z_][a-zA-Z0-9_]*/', $text, $m );
		$out = $m[0];
		sort( $out );
		return $out;
	}

	/** May $text stand in for $source without losing a variable? */
	public static function variablesSurvive( string $source, string $text ): bool {
		$want = self::variables( $source );
		if ( array() === $want ) {
			return true;
		}
		return $want === self::variables( $text );
	}

	/**
	 * The forms a piece of content EMBEDS, by id, so the server-side admin-bar chip can know a page holds a form
	 * without rendering it. Both shortcode shapes WS Form documents: `[ws_form id="29"]` and `[ws_form 29]`.
	 *
	 * @return int[]
	 */
	public static function embeddedFormIds( string $content ): array {
		if ( '' === $content || ! has_shortcode( $content, 'ws_form' ) ) {
			return array();
		}
		$ids = array();
		if ( preg_match_all( '/\[ws_form\b[^\]]*?\bid=["\']?(\d+)/', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/\[ws_form\s+(\d+)\s*\]/', $content, $m2 ) ) {
			$ids = array_merge( $ids, $m2[1] );
		}
		return array_values( array_unique( array_map( 'intval', array_filter( $ids ) ) ) );
	}

	/**
	 * Every source hash this form contributes, in walk order — THE definition of «what belongs to this form»
	 * (sibling of MenuTranslator::stringsFor()).
	 *
	 * @return string[]
	 */
	public function stringsFor( int $form_id ): array {
		if ( ! self::hostActive() ) {
			return array();
		}
		$form_object = \WS_Form_Translate::get_form_object_for_string_registration( $form_id );
		if ( ! is_object( $form_object ) || ! \WS_Form_Translate::is_plugin_translation_enabled( $form_object, self::PLUGIN_ID ) ) {
			return array();
		}
		// The walk talks through HOOKS, so this instance must listen (a no-op when
		// registerCollector() already did). Deliberately never removed: removing would
		// disarm the LIVE collector when the caller is the booted instance.
		add_action( 'wsf_translate_start', array( $this, 'onStart' ) );
		add_action( 'wsf_translate_register', array( $this, 'onRegister' ), 10, 6 );
		add_action( 'wsf_translate_finish', array( $this, 'onFinish' ) );
		$this->collected = array();
		$outer           = $this->walking;
		$this->walking   = true;
		try {
			( new \WS_Form_Translate() )->form_register( $form_object );
		} finally {
			$this->walking = $outer;
			$this->speakBack();
		}
		return $this->collected;
	}

	/**
	 * Every row of a form a visitor can meet (Marco 19-10, «backstage»): hash => its name, all but the
	 * form's own title when the form does not print it (`label_render`).
	 *
	 * @return array<string,string>
	 */
	public function visibleRows( int $form_id ): array {
		$this->names = array();
		$hashes      = $this->stringsFor( $form_id );
		$form        = self::hostActive() ? \WS_Form_Translate::get_form_object_for_string_registration( $form_id ) : null;
		$titled      = is_object( $form ) && 'on' === (string) ( $form->meta->label_render ?? '' );
		$out         = array();
		/** @var array<string,string> $names stringsFor() refills it (its walk). */
		$names = $this->names;
		foreach ( $hashes as $hash ) {
			$name = $names[ $hash ] ?? '';
			if ( $titled || ! preg_match( '/^form_\d+_label$/', $name ) ) {
				$out[ $hash ] = $name;
			}
		}
		return $out;
	}

	/**
	 * Every form with its toggle state; the TOTAL lets an empty Forms door say «N forms exist».
	 *
	 * @return array<int,array{id:int,label:string,enabled:bool}>
	 */
	public function formsList(): array {
		if ( null !== $this->forms ) {
			return $this->forms;
		}
		if ( ! self::hostActive() || ! class_exists( '\WS_Form_Form' ) ) {
			return array();
		}
		$rows = ( new \WS_Form_Form() )->db_read_all( '', "NOT (status = 'trash')", 'label ASC, id ASC', '', '', false, true );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row = (array) $row;
			$id  = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			if ( $id < 1 ) {
				continue;
			}
			$form_object = \WS_Form_Translate::get_form_object_for_string_registration( $id );
			$out[]       = array(
				'id'      => $id,
				'label'   => is_scalar( $row['label'] ?? null ) ? (string) $row['label'] : '',
				'enabled' => is_object( $form_object ) && \WS_Form_Translate::is_plugin_translation_enabled( $form_object, self::PLUGIN_ID ),
			);
		}
		if ( ! $this->forms_armed ) {
			$this->forms_armed = true;
			foreach ( array( 'wsf_form_create', 'wsf_form_update', 'wsf_form_publish', 'wsf_form_trash', 'wsf_form_restore', 'wsf_form_delete' ) as $event ) {
				add_action( $event, array( $this, 'forgetForms' ) );
			}
		}
		return $this->forms = $out;
	}

	/**
	 * Every hash every ENABLED form contributes — the Strings pool's claim.
	 *
	 * @return string[]
	 */
	public function allStrings(): array {
		$out = array();
		foreach ( $this->formsList() as $form ) {
			if ( empty( $form['enabled'] ) ) {
				continue;
			}
			foreach ( $this->stringsFor( (int) $form['id'] ) as $hash ) {
				$out[ $hash ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * The form's toggle, default-values switch and Hidden fields for the SERVE path, read once per form and render
	 * from the one form object.
	 *
	 * @param mixed $form_id
	 * @return array{enabled:bool,defaults:bool,hidden:array<int,true>}
	 */
	private function servedForm( $form_id ): array {
		$id = is_scalar( $form_id ) ? absint( $form_id ) : 0;
		if ( ! isset( $this->served_forms[ $id ] ) ) {
			$form_object              = $this->formObject( $id );
			$defaults                 = self::defaultsIn( $form_object );
			$this->served_forms[ $id ] = array(
				'enabled'  => self::enabledIn( $form_object ),
				'defaults' => $defaults,
				'hidden'   => $defaults ? self::hiddenFields( $form_object ) : array(),
			);
		}
		return $this->served_forms[ $id ];
	}

	/**
	 * The form as WS Form hands it for registration — during a walk, the form being registered (no read);
	 * otherwise its published snapshot (a query). Null without the host, for direct calls (tests, WP-CLI).
	 *
	 * @param mixed $form_id
	 */
	private function formObject( $form_id ): ?object {
		if ( ! self::hostActive() ) {
			return null;
		}
		$form_object = \WS_Form_Translate::get_form_object_for_string_registration( is_scalar( $form_id ) ? absint( $form_id ) : 0 );
		return is_object( $form_object ) ? $form_object : null;
	}

	/** The per-form toggle, read through their gate. */
	private static function enabledIn( ?object $form_object ): bool {
		return null !== $form_object && \WS_Form_Translate::is_plugin_translation_enabled( $form_object, self::PLUGIN_ID );
	}

	/**
	 * Is the form's «Translate Default Values» box ticked? Meta comes as object or array; a
	 * missing key is off. Ticked per WS_Form_Common::is_true(), or its rule when unloaded.
	 */
	private static function defaultsIn( ?object $form_object ): bool {
		$meta  = null === $form_object ? null : ( $form_object->meta ?? null );
		$value = is_array( $meta ) ? ( $meta[ self::DEFAULTS_KEY ] ?? '' ) : ( is_object( $meta ) ? ( $meta->{self::DEFAULTS_KEY} ?? '' ) : '' );
		if ( class_exists( '\WS_Form_Common' ) ) {
			return (bool) \WS_Form_Common::is_true( $value );
		}
		return is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), array( '1', 'on', 'yes', 'true' ), true );
	}
}

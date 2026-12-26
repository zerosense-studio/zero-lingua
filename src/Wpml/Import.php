<?php
/**
 * The WPML import: writes what Plan counted, step by step, each change logged first (Store\WriteLog) so `undo`
 * can put it back.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Detect\Detector;
use ZeroLingua\Frontend\SwitcherQuery;
use ZeroLingua\Frontend\WooEmails;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\MarkupSetAside;
use ZeroLingua\Translate\TextCorrections;
use ZeroLingua\Translate\TranslationWrite;

final class Import {

	public const STEPS = array( 'languages', 'memory', 'strings', 'options', 'bases', 'aliases', 'slugs', 'presence', 'references', 'orders', 'switchers', 'close' );

	/** WPML's own plugins, deactivated by the close step. */
	public const WPML_PLUGINS = array(
		'sitepress-multilingual-cms/sitepress.php',
		'woocommerce-multilingual/wpml-woocommerce.php',
		'wpml-string-translation/plugin.php',
		'acfml/wpml-acf.php',
		'wpml-media-translation/plugin.php',
	);

	/** The taxonomy the close sets a term copy apart in: registered by nobody, so nothing lists it. */
	public const TERM_PARK = 'zl_wpml_copy';

	/** WHAT THE WPML MIGRATION'S WRITE WEARS IN `ai_model` (0.9.1): a LABEL, like MODEL_MCP, on an `import` row the migration wrote. */
	public const MODEL = \ZeroLingua\Store\ImportedUnreviewed::MODEL;

	/** One HTML character reference: named, decimal or hexadecimal. */
	private const ENTITY = '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i';

	/** The piece the memory, strings and options steps share (L26303). */
	private readonly ImportAside $aside;

	private readonly ImportStrings $strings;

	/** @var \Closure(int):void */
	private \Closure $rebuild_post;

	/** @var \Closure(int):void */
	private \Closure $rebuild_term;

	/**
	 * @param callable(int):void $rebuild_post RoutesCollector::onSave() for one post
	 * @param callable(int):void $rebuild_term TermRoutesCollector::onEditTerm() for one term
	 */
	public function __construct(
		private readonly Plan $plan,
		private readonly Source $wpml,
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly IdAliases $aliases,
		private readonly WriteLog $log,
		callable $rebuild_post,
		callable $rebuild_term,
		?TextCorrections $texts = null,
		?Extractor $extractor = null,
		private readonly ?UrlBases $bases = null,
		?callable $reads = null
	) {
		$this->aside        = new ImportAside( $plan, $tm, $log );
		$this->rebuild_post = \Closure::fromCallable( $rebuild_post );
		$this->rebuild_term = \Closure::fromCallable( $rebuild_term );
		$detector           = null;
		$reads              = null !== $reads // text → the language it reads as ('' for none); swapsIn()
			? \Closure::fromCallable( $reads )
			: static function ( string $text ) use ( &$detector ): string {
				$detector ??= new Detector();
				return (string) ( $detector->detect( array( $text ) )['language'] ?? '' );
			};
		$this->strings      = new ImportStrings( $wpml, $tm, $registry, $log, $this->aside, $texts, $extractor, $reads );
	}

	/**
	 * Run the steps, in STEPS order, of a plan that has been built.
	 *
	 * @param list<string> $steps
	 * @return array<string,mixed> step => counts; `error` when the run stopped
	 */
	public function run( string $run, array $steps = self::STEPS ): array {
		$report = array( 'run' => $run );
		$wanted = array_values( array_intersect( self::STEPS, $steps ) );
		$this->aside->lastStep( (string) current( array_reverse( array_intersect( $wanted, array( 'memory', 'strings', 'options' ) ) ) ) );
		if ( in_array( 'languages', $wanted, true ) || in_array( 'slugs', $wanted, true ) ) {
			$def_code = $this->registry->default()['code'] ?? '';
			$default  = is_scalar( $def_code ) ? (string) $def_code : '';
			if ( $this->wpml->defaultLanguage() !== $default ) {
				$report['error'] = sprintf( 'The default language differs: WPML says «%s», Zerø Lingua «%s». Make them agree first; nothing was written.', $this->wpml->defaultLanguage(), $default );
				return $report;
			}
		}
		foreach ( $wanted as $step ) {
			try {
				$report[ $step ] = match ( $step ) {
					'languages'  => $this->languages( $run ),
					'memory'     => $this->memory( $run ),
					'strings'    => $this->strings->strings( $run ),
					'options'    => $this->strings->options( $run ),
					'bases'      => $this->bases( $run ),
					'aliases'    => $this->aliasesStep( $run ),
					'slugs'      => $this->slugs( $run ),
					'presence'   => $this->presence( $run ),
					'references' => $this->references( $run ),
					'orders'     => $this->orders( $run ),
					'switchers'  => ( new Switchers() )->run( $this->log, $run ),
					'close'      => $this->close( $run ),
				};
			} catch ( \RuntimeException $e ) {
				$report[ $step ] = array( 'error' => $e->getMessage() ); // a log entry refused (logged())
			}
			if ( isset( $report[ $step ]['error'] ) ) {
				$report['error'] = $report[ $step ]['error'];
				break;
			}
		}
		if ( ! $this->aside->dry && array() !== array_intersect( $wanted, array( 'memory', 'strings', 'options' ) ) ) {
			$report['not_served'] = $this->aside->notServed( $run );
		}
		return $report;
	}

	/**
	 * Written down first, or not written (W-04): the undo reverts only what the log holds. $undo takes
	 * back a write that had to come first (an insert, for its id).
	 *
	 * @param mixed $before
	 * @param mixed $after
	 */
	private function logged( string $run, string $step, string $target, string $ref, $before, $after, ?\Closure $undo = null ): void {
		if ( ! $this->log->append( $run, $step, $target, $ref, $before, $after ) ) {
			if ( null !== $undo ) {
				$undo();
			}
			throw new \RuntimeException( sprintf( 'The write log refused a %s entry; the step stopped before writing it.', $step ) );
		}
	}

	/**
	 * What the memory, strings and options steps would serve unreviewed, run DRY: the same code,
	 * nothing written (ImportAside::$dry). The check's «to approve · live» (Brief, L26853).
	 *
	 * @return array<string,array<string,int>> code => lost|length => how many
	 */
	public function unreviewed(): array {
		$this->aside->dry = true;
		$this->run( WriteLog::newRun(), array( 'memory', 'strings', 'options' ) );
		return $this->aside->unreviewed();
	}

	/** @return list<string> after unreviewed(): the translations the import would keep as drafts (ImportAside::notServed()) */
	public function notServed(): array {
		return $this->aside->notServed( '' );
	}

	// ------------------------------------------------------------- languages ==

	/**
	 * The registry's rows with WPML's hreflang seeded (0.9.2, Marco's decision 8): a language
	 * whose WPML `tag` is an hreflang code other than the one the registry gives it keeps the
	 * tag as its own code (`pt-br` → `pt-BR`, `zh-hans` → `zh-Hans`), so the site goes on
	 * announcing what search engines indexed — unless the language has its own already, or
	 * another language carries that code (Registry::hreflangTaken()). Pure but for the reads.
	 *
	 * @param array<string,string> $tags WPML code => tag
	 * @return array<int,array<string,mixed>>
	 */
	public static function hreflangSeeds( Registry $registry, array $tags ): array {
		$rows = $registry->all();
		foreach ( $rows as &$row ) {
			$code = is_scalar( $row['code'] ?? null ) ? (string) $row['code'] : '';
			$want = Registry::sanitizeHreflang( (string) ( $tags[ $code ] ?? '' ) );
			$cur  = is_scalar( $row['hreflang'] ?? null ) ? (string) $row['hreflang'] : '';
			if ( '' !== $want && '' === Registry::sanitizeHreflang( $cur ) && 0 !== strcasecmp( $want, $registry->hreflang( $row ) ) && ! $registry->hreflangTaken( $code, $want ) ) {
				$row['hreflang'] = $want;
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * WHAT VISITORS SEE AFTER THE IMPORT (L26808): a language WPML served is served here too, added or put live
	 * where it never went live here (no `live` key: the activation's Spanish, or one added and never published).
	 *
	 * @param array<int,array<string,mixed>> $rows the registry's
	 * @param list<array<string,mixed>>      $wpml Source::languages()
	 * @return array{rows:array<int,array<string,mixed>>,added:list<string>,live:list<string>,kept:list<string>}
	 */
	public static function languageRows( array $rows, array $wpml ): array {
		$out = array( 'rows' => array_values( $rows ), 'added' => array(), 'live' => array(), 'kept' => array() );
		foreach ( $wpml as $lang ) {
			$code = Registry::sanitizeCode( is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '' );
			$at   = array_search( $code, array_column( $out['rows'], 'code' ), true );
			$row  = false === $at ? null : $out['rows'][ $at ];
			if ( '' === $code || ( null !== $row && ( ! empty( $lang['hidden'] ) || ! empty( $row['default'] ) || ( ! empty( $row['enabled'] ) && ! empty( $row['live'] ) ) ) ) ) {
				continue;
			}
			if ( null !== $row ) {
				if ( empty( $row['enabled'] ) || array_key_exists( 'live', $row ) ) {
					$out['kept'][] = $code;
				} else {
					$out['rows'][ $at ]['live'] = true;
					$out['live'][]              = $code;
				}
				continue;
			}
			$entry = Catalog::entry( $code ) ?? array(
				'code'         => $code,
				'locale'       => $lang['locale'],
				'native_name'  => $lang['english_name'],
				'english_name' => $lang['english_name'],
				'flag'         => '',
				'rtl'          => false,
			);
			$entry['prefix']  = $code;
			$entry['enabled'] = true;
			$entry['live']    = empty( $lang['hidden'] );
			$entry['default'] = false;
			$entry['order']   = count( $out['rows'] );
			$out['rows'][]    = $entry;
			$out['added'][]   = $code;
		}
		// A list nobody has arranged here (the activation's own rows) takes the order WPML's switcher had.
		$others = array_column( array_filter( $rows, static fn( array $r ): bool => empty( $r['default'] ) ), 'code' );
		if ( array() !== $out['added'] && array() === array_diff( $others, $out['live'] ) ) {
			$at = array_flip( array_map( static fn( array $l ): string => Registry::sanitizeCode( is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '' ), $wpml ) );
			usort( $out['rows'], static fn( array $a, array $b ): int => array( empty( $a['default'] ), $at[ $a['code'] ] ?? 99 ) <=> array( empty( $b['default'] ), $at[ $b['code'] ] ?? 99 ) );
			foreach ( array_keys( $out['rows'] ) as $i ) {
				$out['rows'][ $i ]['order'] = $i;
			}
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private function languages( string $run ): array {
		$before = $this->registry->all();
		$wpml   = $this->wpml->languages();
		$rows   = self::languageRows( $before, $wpml );
		if ( $rows['rows'] !== array_values( $before ) ) {
			if ( ! $this->log->append( $run, 'languages', 'registry', \ZeroLingua\Core\Persisted::LANGUAGES, $before, $rows['rows'] ) ) {
				return array( 'error' => 'The write log refused the languages entry; nothing was written.' );
			}
			$this->registry->save( $rows['rows'] );
		}
		// A run begun before 0.13 whose WPML settings are gone: what WPML hid cannot be read (Source),
		// so those languages are not shown here, and the report names them.
		$unknown = array_column( array_filter( $wpml, fn( array $l ): bool => ! empty( $l['unknown'] ) && ! $this->registry->isLive( (string) $l['code'] ) ), 'code' );
		$out     = array_filter( array( 'added' => count( $rows['added'] ), 'live' => $rows['live'], 'kept' => $rows['kept'], 'hidden_unknown' => $unknown ), static fn( $v ): bool => array() !== $v );
		// THE HREFLANG WPML PRINTED (0.9.2, Marco's decision 8), as each language's own code
		// where it differs from the registry's rule: its own entry, after the languages are in.
		$was    = $this->registry->all();
		$seeded = self::hreflangSeeds( $this->registry, array_column( $wpml, 'tag', 'code' ) );
		if ( $seeded !== $was ) {
			if ( ! $this->log->append( $run, 'languages', 'registry', \ZeroLingua\Core\Persisted::LANGUAGES, $was, $seeded ) ) {
				return $out + array( 'error' => 'The write log refused the hreflang entry; nothing was written.' );
			}
			$this->registry->save( $seeded );
			$out['hreflang'] = array_diff_assoc( array_column( $seeded, 'hreflang', 'code' ), array_column( $was, 'hreflang', 'code' ) );
		}
		// THE SITE'S OWN LANGUAGE. WPML switches the locale for its default language by its
		// own settings, so a Spanish shop can run for years on an English WPLANG; without
		// WPML the default language's pages would say `lang="en-US"` and print WordPress'
		// and every plugin's text in English. Only to a locale whose pack is installed.
		$def_locale = $this->registry->default()['locale'] ?? '';
		$locale     = is_scalar( $def_locale ) ? (string) $def_locale : '';
		$cur_wplang = get_option( 'WPLANG', '' );
		$current    = is_scalar( $cur_wplang ) ? (string) $cur_wplang : '';
		if ( '' !== $locale && ( '' === $current ? 'en_US' : $current ) !== $locale ) {
			if ( 'en_US' !== $locale && ! in_array( $locale, get_available_languages(), true ) ) {
				$out['site_language_pack_missing'] = $locale;
			} else {
				$next = 'en_US' === $locale ? '' : $locale;
				if ( ! $this->log->append( $run, 'languages', 'option', 'WPLANG', $current, $next ) ) {
					return $out + array( 'error' => 'The write log refused the site language entry; it was not changed.' );
				}
				update_option( 'WPLANG', $next );
				$out['site_language'] = $locale;
			}
		}
		// THE PARAMETERS WPML'S SWITCHER COPIED (0.9): a site that filtered a page by a query
		// parameter (Paellas' order form, `?b_service-area=…&city=…`) kept the filter when a
		// visitor changed language; Frontend\SwitcherQuery does the same with WPML's list.
		// `lang` is WPML's own parameter and means nothing here. Only onto an empty list:
		// the site owner's own choice is never overwritten.
		$keep = array_values( array_diff( SwitcherQuery::parse( $this->wpml->copyParameters() ), array( 'lang' ) ) );
		if ( array() !== $keep && array() === SwitcherQuery::names() ) {
			if ( ! $this->log->append( $run, 'languages', 'option', SwitcherQuery::OPTION, get_option( SwitcherQuery::OPTION, null ), $keep ) ) {
				return $out + array( 'error' => 'The write log refused the switcher parameters entry; they were not copied.' );
			}
			SwitcherQuery::save( implode( ',', $keep ) );
			$out['switcher_keeps'] = $keep;
		}
		return $out;
	}

	// ---------------------------------------------------------------- memory ==

	/**
	 * What one (source, language) comes to, given the row that already exists and the
	 * WPML texts for it (first copy first). Pure, so the rule can be read and tested.
	 *
	 * @param array{text:string,origin:string,review:string,locked:bool,ai_model:?string}|null $existing
	 * @param list<string>                                                                    $texts
	 * @param bool                                                                            $ours     this run wrote $existing: the run may write it again
	 * @return array{outcome:string,write:?string,review:string,model:string,aside:list<string>}
	 *         outcome: written | same | locked | kept | refused
	 */
	public static function decide( string $source, ?array $existing, array $texts, bool $last = false, bool $same_lang = false, bool $ours = false ): array {
		$texts   = array_values( array_unique( array_map( static fn( string $t ): string => self::sourceEncoding( $source, $t ), $texts ) ) );
		$texts   = array_merge( array_diff( $texts, array( $source ) ), array_intersect( $texts, array( $source ) ) ); // L25547: the source's own text last
		$primary = (string) ( $texts[0] ?? '' );
		$served  = MarkupSetAside::serves( $source, $primary ) ? $primary : PlanContentTexts::servable( $source, $primary ); // L28258
		$changed = $served !== $primary;
		if ( $changed && 1 !== preg_match( '#<a\s#i', $primary ) ) {
			unset( $texts[0] ); // only its dress is gone: nothing to set aside
		}
		$primary = $served;
		// Marks lost or a long verbatim span of the source kept: served unreviewed (`auto`), never dropped.
		$verdict       = TranslationWrite::verdicts( $source, $primary );
		$lost_mark     = ! $verdict['structure_survives'];
		$long_original = ! $lost_mark && ! $same_lang && $primary !== $source && LongOriginal::has( $source, $primary );
		$review        = ( $lost_mark || $long_original || $changed ) ? TranslationMemory::REVIEW_AUTO : TranslationMemory::REVIEW_APPROVED;
		$review        = MarkupSetAside::serves( $source, $primary ) ? $review : TranslationMemory::REVIEW_DRAFT; // L28258: never called live
		$model         = $long_original ? \ZeroLingua\Store\ImportedUnreviewed::LONG_ORIGINAL : self::MODEL;
		unset( $verdict['structure_survives'] );
		$others        = static fn( string $keep ): array => array_values( array_filter( $texts, static fn( string $t ): bool => $t !== $keep ) );

		if ( null !== $existing && $existing['locked'] ) {
			return array( 'outcome' => 'locked', 'write' => null, 'review' => $review, 'model' => $model, 'aside' => $others( $existing['text'] ) );
		}
		if ( null !== $existing && $existing['text'] === $primary ) {
			return array( 'outcome' => 'same', 'write' => null, 'review' => $review, 'model' => $model, 'aside' => $others( $primary ) );
		}
		if ( null !== $existing && TranslationMemory::ORIGIN_IMPORT !== $existing['origin'] ) {
			return array( 'outcome' => 'kept', 'write' => null, 'review' => $review, 'model' => $model, 'aside' => $others( $existing['text'] ) );
		}
		if ( $primary === $source ) { // left as the source: aside behind another text; alone at the run's last memory step, written (0.10.7)
			return array( 'outcome' => $last && null === $existing ? 'written' : 'same', 'write' => $last && null === $existing ? $source : null, 'review' => $review, 'model' => $model, 'aside' => null === $existing ? array() : $texts );
		}
		if ( null !== $existing && ! $ours && TranslationMemory::REVIEW_APPROVED === $existing['review'] ) { // an approved XLIFF or PO row this run did not write (W-03)
			return array( 'outcome' => 'kept', 'write' => null, 'review' => $review, 'model' => $model, 'aside' => $others( $existing['text'] ) );
		}
		if ( '' === $primary || null !== TranslationWrite::guardText( $verdict ) ) {
			return array( 'outcome' => 'refused', 'write' => null, 'review' => $review, 'model' => $model, 'aside' => $others( '' ) );
		}
		return array( 'outcome' => 'written', 'write' => $primary, 'review' => $review, 'model' => $model, 'aside' => $others( $primary ) );
	}

	/** THE TRANSLATION SPEAKS THE SOURCE'S ENCODING. */
	public static function sourceEncoding( string $source, string $text ): string {
		if ( ! str_contains( $text, '&' ) || 1 === preg_match( self::ENTITY, $source ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			self::ENTITY,
			static function ( array $m ): string {
				$char = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return ( '<' === $char || '>' === $char ) ? $m[0] : $char;
			},
			$text
		);
	}

	/**
	 * sourceEncoding() for the strings step's rows, which write text corrections and group
	 * translations without passing through decide(): WPML handed «&Agrave;rees de servei»
	 * back for the registered string «Service Areas» too (4 rows on the Paellas copy, 2026-09-29).
	 *
	 * @param list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}> $rows
	 * @return list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}>
	 */
	public static function speakSources( array $rows ): array {
		return array_map(
			static function ( array $row ): array {
				$row['text'] = self::sourceEncoding( $row['source'] ?? '', $row['text'] ?? '' );
				return $row;
			},
			$rows
		);
	}

	/** @return array<string,mixed> */
	private function memory( string $run ): array {
		$counts   = array( 'written' => 0, 'unreviewed' => 0, 'by_length' => 0, 'long_original' => 0, 'same' => 0, 'locked' => 0, 'kept' => 0, 'refused' => 0, 'set_aside' => 0 );
		$sources  = $this->plan->sources();
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$entries = array();
		foreach ( $this->plan->translations() as $hash => $langs ) {
			$source = (string) ( $sources[ $hash ] ?? '' );
			if ( '' === $source ) {
				continue;
			}
			$this->aside->source( (string) $hash, $source, false );
			$src_lang = $this->plan->sourceLang( (string) $hash );
			$src_lang = '' !== $src_lang ? $src_lang : $default;
			foreach ( $langs as $lang => $variants ) {
				$existing = $this->aside->row( (string) $hash, (string) $lang );
				// The first is the one written: a person's translation before the source left as it was, one the
				// shape paired before one paired by length (Align::byLength()), then the one on most pages.
				$texts = array_map( 'strval', array_keys( $variants ) );
				// (each page keeps its own, so first the one a place with none needs: Plan::placeless()).
				$bare  = $this->plan->placeless( (string) $hash, (string) $lang );
				$rank  = fn( string $t ): array => array( $t === $source, $this->plan->byLength( (string) $hash, (string) $lang, $t ), ! in_array( $t, $bare, true ), -count( array_unique( $variants[ $t ] ) ) );
				usort( $texts, static fn( string $a, string $b ): int => $rank( $a ) <=> $rank( $b ) );
				$decision = $this->plan->wholeCaption( (string) $hash, (string) $lang ) && ( null === $existing || $existing['text'] === $source )
					? array( 'aside' => array_values( array_diff( $texts, array( $source ) ) ) ) + self::decide( $source, $existing, array( $source ), true )
					: $this->aside->decideAfter( $run, 'memory', (string) $hash, (string) $lang, $source, $existing, $texts, LongOriginal::sameLanguage( $src_lang, (string) $lang ) );
				++$counts[ $decision['outcome'] ];
				if ( null !== $decision['write'] ) {
					// Paired by length: served unreviewed, under its own mark — the written text's (the first).
					$length = $this->plan->byLength( (string) $hash, (string) $lang, $texts[0] );
					$review = $length && TranslationMemory::REVIEW_DRAFT !== $decision['review'] ? TranslationMemory::REVIEW_AUTO : $decision['review'];
					$model  = $length ? \ZeroLingua\Store\ImportedUnreviewed::BY_LENGTH : $decision['model'];
					$after  = array( 'text' => $decision['write'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => $review, 'locked' => false, 'ai_model' => $model );
					if ( ! $this->aside->put( $run, 'memory', (string) $hash, (string) $lang, $existing, $after ) ) {
						return $counts + array( 'error' => 'The write log refused an entry; the memory step stopped before that write.' );
					}
					if ( $length && TranslationMemory::REVIEW_DRAFT !== $review ) {
						++$counts['by_length'];
					} elseif ( TranslationMemory::REVIEW_AUTO === $review ) {
						++$counts[ \ZeroLingua\Store\ImportedUnreviewed::LONG_ORIGINAL === $model ? 'long_original' : 'unreviewed' ];
					}
				}
				$kept = null !== $decision['write'] ? $decision['write'] : (string) ( $existing['text'] ?? '' );
				array_push( $entries, ...array_map( static fn( string $text ): array => array( (string) $hash, (string) $lang, $text, $kept ), $decision['aside'] ) );
			}
		}
		foreach ( $this->aside->waiting() as $hash ) { // a copy's own text, as above
			$this->aside->source( (string) $hash, (string) $sources[ $hash ], false );
		}
		$this->aside->writeSlots( $run, 'memory', $counts, $default );
		foreach ( $this->plan->fileTitles() as [ $hash, $lang, $text ] ) {
			$kept = (string) ( $this->aside->row( $hash, $lang )['text'] ?? $sources[ $hash ] ?? '' );
			if ( $kept !== $text ) {
				$entries[] = array( $hash, $lang, $text, $kept );
			}
		}
		$entries             = array_values( array_filter( $entries, fn( array $e ): bool => ! $this->aside->placed( $e[0], $e[1], $e[2] ) ) );
		$counts['set_aside'] = $this->aside->storeAside( $run, 'memory', $entries ) + $this->aside->asideSame( $run, 'memory', $counts );
		$counts['fields_per_language'] = $this->aside->dry ? array() : $this->perLanguage( $run );
		if ( is_string( $counts['fields_per_language'] ) ) {
			return $counts + array( 'error' => $counts['fields_per_language'] );
		}
		// The pages a person should read again: what the shape could not pair, paired by length.
		return $counts + ( 0 === $counts['by_length'] ? array() : array( 'by_length_pages' => $this->plan->lengthPages() ) );
	}

	/**
	 * A FIELD WPML TRANSLATES WHOSE VALUE IS NO TEXT (Plan::langValues(): Paellas' `menu_pdf`, a PDF
	 * per language), held per language where the core keeps it (Frontend\PerLanguageMeta): each
	 * original's values on its row — a language the post already holds keeps its own —, and the
	 * keys on the site's list; each written down first, so the undo takes them back.
	 *
	 * @return list<string>|string the keys held per language, or the error when the log refused
	 */
	private function perLanguage( string $run ): array|string {
		$keys = \ZeroLingua\Core\SiteOptions::langMeta();
		foreach ( $this->plan->langValues() as $post_id => $by_key ) {
			$had   = get_post_meta( (int) $post_id, \ZeroLingua\Frontend\PerLanguageMeta::MAP, true );
			$after = is_array( $had ) ? $had : array();
			foreach ( $by_key as $key => $langs ) {
				foreach ( $langs as $lang => $values ) {
					$after[ $key ][ $lang ] ??= $values;
				}
				$keys[] = (string) $key;
			}
			if ( $after === $had ) {
				continue;
			}
			if ( ! $this->log->append( $run, 'memory', 'postmeta', $post_id . '|' . \ZeroLingua\Frontend\PerLanguageMeta::MAP, is_array( $had ) ? $had : null, $after ) ) {
				return 'The write log refused a field\'s values per language; they were not written.';
			}
			update_post_meta( (int) $post_id, \ZeroLingua\Frontend\PerLanguageMeta::MAP, wp_slash( $after ) );
		}
		$keys = array_values( array_unique( $keys ) );
		if ( $keys !== \ZeroLingua\Core\SiteOptions::langMeta() ) {
			$raw_opt    = get_option( \ZeroLingua\Core\Persisted::SITE_OPTIONS, null );
			$before_opt = is_array( $raw_opt ) ? array_intersect_key( $raw_opt, array( 'lang_meta' => true ) ) : null;
			if ( ! $this->log->append( $run, 'memory', 'option', \ZeroLingua\Core\Persisted::SITE_OPTIONS, $before_opt, $keys ) ) {
				return 'The write log refused the list of fields held per language; it was not saved.';
			}
			\ZeroLingua\Core\SiteOptions::saveLangMeta( $keys );
		}
		return $keys;
	}

	// --------------------------------------------------------------- aliases ==

	/** @return array<string,int> */
	private function aliasesStep( string $run ): array {
		$counts = array( 'recorded' => 0, 'already' => 0, 'refused' => 0 );
		foreach ( $this->plan->aliasMap() as $kind => $copies ) {
			$code = IdAliases::kind( $kind );
			if ( null === $code ) {
				continue;
			}
			foreach ( $copies as $copy => $info ) {
				if ( $this->aliases->canonical( $code, (int) $copy ) === (int) $info['canonical'] ) {
					++$counts['already'];
					continue;
				}
				$this->logged( $run, 'aliases', 'alias', $code . ':' . $copy, null, array( 'canonical' => (int) $info['canonical'], 'lang' => $info['lang'] ) );
				$ok = $this->aliases->record( $code, (int) $copy, (int) $info['canonical'], (string) $info['lang'], ImportRows::ALIAS_ORIGIN );
				++$counts[ $ok ? 'recorded' : 'refused' ];
			}
		}
		return $counts;
	}

	// ----------------------------------------------------------------- slugs ==

	/** @return array<string,int> */
	private function slugs( string $run ): array {
		$counts = array( 'posts' => 0, 'terms' => 0, 'owner_kept' => 0 );
		// Terms first: a permalink that names a taxonomy (`/show/%type-of-show%/`) carries their slugs.
		$carry = array();
		foreach ( $this->plan->termSlugs() as $term_id => $by_lang ) {
			$changed = $this->mergeOverrides( $run, 'term', (int) $term_id, TermRoutesCollector::OVERRIDES_META, $by_lang, $counts );
			if ( $changed ) {
				++$counts['terms'];
				( $this->rebuild_term )( (int) $term_id );
				$carry += array_flip( ImportRows::postsCarrying( (int) $term_id ) );
			}
		}
		foreach ( $this->plan->postSlugs() as $post_id => $by_lang ) {
			$changed = $this->mergeOverrides( $run, 'post', (int) $post_id, RoutesCollector::OVERRIDES_META, $by_lang, $counts );
			if ( $changed ) {
				++$counts['posts'];
				$carry[ (int) $post_id ] = true;
			}
		}
		foreach ( array_keys( $carry ) as $post_id ) {
			( $this->rebuild_post )( $post_id );
		}
		return $counts;
	}

	/**
	 * @param array<string,string> $by_lang
	 * @param array<string,int>    $counts
	 */
	private function mergeOverrides( string $run, string $type, int $id, string $key, array $by_lang, array &$counts ): bool {
		$before  = 'post' === $type ? get_post_meta( $id, $key, true ) : get_term_meta( $id, $key, true );
		$current = is_array( $before ) ? $before : array();
		$after   = $current;
		foreach ( $by_lang as $lang => $slug ) {
			if ( '' !== (string) ( $current[ $lang ] ?? '' ) ) {
				if ( (string) $current[ $lang ] !== (string) $slug ) {
					++$counts['owner_kept'];
				}
				continue;
			}
			$after[ $lang ] = sanitize_title( (string) $slug );
		}
		if ( $after === $current ) {
			return false;
		}
		$this->logged( $run, 'slugs', $type . 'meta', $id . '|' . $key, is_array( $before ) ? $before : null, $after );
		if ( 'post' === $type ) {
			update_post_meta( $id, $key, $after );
		} else {
			update_term_meta( $id, $key, $after );
		}
		return true;
	}

	// ------------------------------------------------------------ references ==

	/** @return array<string,int> */
	private function references( string $run ): array {
		global $wpdb;
		$map    = $this->plan->aliasMap();
		$posts  = array_map( static fn( array $i ): int => (int) $i['canonical'], $map['post'] ?? array() );
		$terms  = array_map( static fn( array $i ): int => (int) $i['canonical'], $map['term'] ?? array() );
		$counts = array( 'order_lines' => 0, 'lookup' => 0, 'thumbnails' => 0, 'galleries' => 0, 'order_meta' => 0, 'post_meta' => 0, 'elementor' => 0 );
		if ( array() === $posts && array() === $terms ) {
			return $counts;
		}

		// Order lines. The table is WooCommerce's with or without HPOS.
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( array() !== $posts && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $itemmeta ) ) ) {
			foreach ( array_chunk( array_keys( $posts ), 500 ) as $chunk ) {
				$in   = implode( ',', array_map( 'intval', $chunk ) );
				$rows = (array) $wpdb->get_results( "SELECT meta_id, meta_value FROM {$itemmeta} WHERE meta_key IN ('_product_id','_variation_id') AND meta_value IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
				foreach ( $rows as $row ) {
					$new = $posts[ (int) $row['meta_value'] ];
					$this->logged( $run, 'references', 'itemmeta', (string) $row['meta_id'], array( 'value' => (string) $row['meta_value'] ), array( 'value' => (string) $new ) );
					$wpdb->query( $wpdb->prepare( "UPDATE {$itemmeta} SET meta_value = %s WHERE meta_id = %d", (string) $new, (int) $row['meta_id'] ) );
					++$counts['order_lines'];
				}
			}
			$lookup = $wpdb->prefix . 'wc_order_product_lookup';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup ) ) ) {
				foreach ( array_chunk( array_keys( $posts ), 500 ) as $chunk ) {
					$in   = implode( ',', array_map( 'intval', $chunk ) );
					$rows = (array) $wpdb->get_results( "SELECT order_item_id, product_id, variation_id FROM {$lookup} WHERE product_id IN ({$in}) OR variation_id IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
					foreach ( $rows as $row ) {
						$after = array( 'product_id' => $posts[ (int) $row['product_id'] ] ?? (int) $row['product_id'], 'variation_id' => $posts[ (int) $row['variation_id'] ] ?? (int) $row['variation_id'] );
						$this->logged( $run, 'references', 'lookup', (string) $row['order_item_id'], array( 'product_id' => (int) $row['product_id'], 'variation_id' => (int) $row['variation_id'] ), $after );
						$wpdb->query( $wpdb->prepare( "UPDATE {$lookup} SET product_id = %d, variation_id = %d WHERE order_item_id = %d", $after['product_id'], $after['variation_id'], (int) $row['order_item_id'] ) );
						++$counts['lookup'];
					}
				}
			}
		}

		$copy_posts = array_fill_keys( array_keys( $posts ), true );

		// Featured images and galleries of the posts that stay.
		foreach ( array( '_thumbnail_id', '_product_image_gallery' ) as $key ) {
			foreach ( ImportRows::rows( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", array( $key ), 'meta_id' ) as $row ) {
				if ( isset( $copy_posts[ (int) $row['post_id'] ] ) ) {
					continue;
				}
				$ids = array_map( 'intval', explode( ',', (string) $row['meta_value'] ) );
				$new = implode( ',', array_map( static fn( int $id ): int => $posts[ $id ] ?? $id, $ids ) );
				if ( $new === (string) $row['meta_value'] ) {
					continue;
				}
				$this->updateMetaRow( $run, 'postmeta', $wpdb->postmeta, (int) $row['meta_id'], (string) $row['meta_value'], $new );
				++$counts[ '_thumbnail_id' === $key ? 'thumbnails' : 'galleries' ];
			}
		}

		// Meta keys the dry run found holding ids of copies.
		$columns = $this->plan->idColumnKeys();
		$orders  = $wpdb->prefix . 'wc_orders_meta';
		if ( array() !== $columns['order'] && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders ) ) ) {
			foreach ( array_filter( $columns['order'], PlanReferences::idKey( ... ), ARRAY_FILTER_USE_KEY ) as $key => $kind ) {
				$ids = 'term' === $kind ? $terms : $posts;
				foreach ( ImportRows::rows( "SELECT id, meta_value FROM {$orders} WHERE meta_key = %s", array( $key ), 'id' ) as $row ) {
					if ( isset( $ids[ (int) $row['meta_value'] ] ) && (string) (int) $row['meta_value'] === (string) $row['meta_value'] ) {
						$this->logged( $run, 'references', 'ordermeta', (string) $row['id'], array( 'value' => (string) $row['meta_value'] ), array( 'value' => (string) $ids[ (int) $row['meta_value'] ] ) );
						$wpdb->query( $wpdb->prepare( "UPDATE {$orders} SET meta_value = %s WHERE id = %d", (string) $ids[ (int) $row['meta_value'] ], (int) $row['id'] ) );
						++$counts['order_meta'];
					}
				}
			}
		}
		foreach ( $columns['post'] as $key => $kind ) {
			if ( in_array( $key, array( '_thumbnail_id', '_product_image_gallery', '_menu_item_object_id' ), true ) || ! PlanReferences::idKey( $key ) ) {
				continue; // handled above, left to the menus step, or a number that only matches an id (W-01)
			}
			$ids = 'term' === $kind ? $terms : $posts;
			foreach ( ImportRows::rows( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", array( $key ), 'meta_id' ) as $row ) {
				if ( isset( $copy_posts[ (int) $row['post_id'] ] ) || ! isset( $ids[ (int) $row['meta_value'] ] ) || (string) (int) $row['meta_value'] !== (string) $row['meta_value'] ) {
					continue;
				}
				$this->updateMetaRow( $run, 'postmeta', $wpdb->postmeta, (int) $row['meta_id'], (string) $row['meta_value'], (string) $ids[ (int) $row['meta_value'] ] );
				++$counts['post_meta'];
			}
		}

		// Elementor trees can weigh megabytes each: a few at a time.
		foreach ( array() === $posts ? array() : ImportRows::rows( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_data' AND meta_value LIKE %s", array( '%template%' ), 'meta_id', 50 ) as $row ) {
			if ( isset( $copy_posts[ (int) $row['post_id'] ] ) ) {
				continue;
			}
			$tree = json_decode( (string) $row['meta_value'], true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			$repointed = Plan::repointElementorTree( $tree, $posts );
			if ( $repointed['changed'] <= 0 ) {
				continue;
			}
			$after = wp_json_encode( $repointed['tree'] );
			if ( is_string( $after ) && $after !== (string) $row['meta_value'] ) {
				$this->updateMetaRow( $run, 'postmeta', $wpdb->postmeta, (int) $row['meta_id'], (string) $row['meta_value'], $after );
				++$counts['elementor'];
			}
		}

		\ZeroLingua\Core\WpmlCompat::flushRows();
		return $counts;
	}

	private function updateMetaRow( string $run, string $target, string $table, int $meta_id, string $before, string $after ): void {
		global $wpdb;
		$this->logged( $run, 'references', $target, (string) $meta_id, array( 'value' => $before ), array( 'value' => $after ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET meta_value = %s WHERE meta_id = %d", $after, $meta_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table names.
	}

	// ---------------------------------------------------------------- orders ==

	/** @return array<string,int|string> */
	private function orders( string $run ): array {
		global $wpdb;
		$counts  = array( 'hpos' => 0, 'posts' => 0, 'unknown_language' => 0 );
		$enabled = array_fill_keys( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $this->registry->enabled() ), true );
		$meta    = WooEmails::META;

		$orders = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders ) ) ) {
			$hpos = ImportRows::rows( "SELECT m.id, m.order_id, m.meta_value FROM {$orders} m WHERE m.meta_key = 'wpml_language' AND NOT EXISTS ( SELECT 1 FROM {$orders} z WHERE z.order_id = m.order_id AND z.meta_key = %s )", array( $meta ), 'm.id' );
			foreach ( $hpos as $row ) {
				if ( ! isset( $enabled[ (string) $row['meta_value'] ] ) ) {
					++$counts['unknown_language'];
					continue;
				}
				if ( false === $wpdb->insert( $orders, array( 'order_id' => (int) $row['order_id'], 'meta_key' => $meta, 'meta_value' => (string) $row['meta_value'] ) ) ) { // phpcs:ignore WordPress.DB.SlowDBQuery
					return $counts + array( 'error' => 'An order\'s language could not be written; the orders step stopped there.' ); // no insert_id to log (W-06)
				}
				$new_id = (int) $wpdb->insert_id;
				$this->logged( $run, 'orders', 'ordermeta_new', (string) $new_id, null, array( 'order_id' => (int) $row['order_id'], 'value' => (string) $row['meta_value'] ), static fn() => $wpdb->delete( $orders, array( 'id' => $new_id ) ) );
				++$counts['hpos'];
			}
		}

		// Legacy order storage, or HPOS with compatibility sync: the same, in postmeta.
		$legacy = ImportRows::rows( "SELECT m.meta_id, m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type IN ('shop_order','shop_order_placehold') WHERE m.meta_key = 'wpml_language' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} z WHERE z.post_id = m.post_id AND z.meta_key = %s )", array( $meta ), 'm.meta_id' );
		foreach ( $legacy as $row ) {
			if ( ! isset( $enabled[ (string) $row['meta_value'] ] ) ) {
				++$counts['unknown_language'];
				continue;
			}
			$id = add_post_meta( (int) $row['post_id'], $meta, (string) $row['meta_value'], true );
			if ( false !== $id ) {
				$this->logged( $run, 'orders', 'postmeta_new', (string) $id, null, array( 'post_id' => (int) $row['post_id'], 'value' => (string) $row['meta_value'] ), static fn() => delete_metadata_by_mid( 'post', (int) $id ) );
				++$counts['posts'];
			}
		}
		\ZeroLingua\Core\WpmlCompat::flushRows();
		return $counts;
	}

	// ----------------------------------------------------------------- close ==

	/**
	 * Copies to the Trash on their rows (Rows says why not wp_trash_post()), and WPML off.
	 *
	 * @return array<string,mixed>
	 */
	private function close( string $run ): array {
		if ( defined( 'EMPTY_TRASH_DAYS' ) && 0 === (int) EMPTY_TRASH_DAYS ) {
			return array( 'error' => 'The trash is off on this site (EMPTY_TRASH_DAYS is 0): trashing a copy would delete it. Nothing was trashed.' );
		}
		$counts = array( 'trashed' => 0, 'products' => 0, 'attachments_left' => 0, 'terms_recounted' => 0, 'plugins_deactivated' => 0 );
		$ids    = array();
		foreach ( $this->plan->aliasMap()['post'] ?? array() as $copy => $info ) {
			if ( 'attachment' === $info['type'] ) {
				++$counts['attachments_left'];
				continue;
			}
			$ids[] = (int) $copy;
		}
		// A product WPML lost track of goes with the copies (ProductMerge): its addresses first, then every product copy's reviews.
		$merged = ProductMerge::close( $this->log, $run, $this->plan->merged() );
		if ( is_string( $merged ) ) {
			return $counts + array( 'error' => $merged );
		}
		$counts += $merged;
		$moved = ProductMerge::reviews( $this->log, $run, $this->plan->aliasMap()['post'] ?? array() );
		if ( is_string( $moved ) ) {
			return $counts + array( 'error' => $moved );
		}
		$counts['reviews_moved'] = $moved;

		$terms = ImportRows::termsOf( $ids );
		if ( array() !== $terms ) {
			$before = array(
				'counts' => array_map( static fn( array $t ): int => $t['count'], $terms ),
				'meta'   => ImportRows::termMetaRows( array_values( array_unique( array_column( $terms, 'term_id' ) ) ) ),
			);
			if ( ! $this->log->append( $run, 'close', 'term_counts', 'close', $before, null ) ) {
				return $counts + array( 'error' => 'The write log refused the term counts; nothing was trashed.' );
			}
		}

		$routes     = new \ZeroLingua\Store\Routes();
		$membership = new \ZeroLingua\Store\StringMembership();
		$trashed    = array();
		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			[ $rows, $meta, $comments, $ours ] = ImportRows::postRows( $chunk );
			foreach ( $chunk as $id ) {
				$row = $rows[ $id ] ?? null;
				if ( null === $row || 'trash' === $row['post_status'] ) {
					continue; // deleted before the migration, or in the trash already
				}
				$snapshot         = Rows::snapshot( $row, $meta[ $id ] ?? array(), $comments[ $id ] ?? array() );
				$snapshot['ours'] = $ours[ $id ] ?? array( 'routes' => array(), 'strings' => array() );
				if ( ! $this->log->append( $run, 'close', 'trash', (string) $id, $snapshot, array( 'status' => 'trash' ) ) ) {
					if ( array() !== $trashed && \ZeroLingua\Search\FulltextIndex::hasAnyReady() ) {
						\ZeroLingua\Store\SearchIndexStore::dropPosts( $trashed );
					}
					return $counts + array( 'error' => 'The write log refused a copy; the close stopped before trashing it.' );
				}
				ImportRows::trashRows( $id, Rows::trashWrites( $snapshot, time() ), array_keys( $snapshot['comments'] ) );
				// RoutesCollector::onTrash() and MembershipCollector::onRemove(), as the hooks ran them.
				$routes->deleteForPost( $id );
				$membership->forget( $id );
				$this->tm->ownership()->forgetOwners( array(), $id );
				$trashed[] = $id;
				++$counts['trashed'];
				$counts['products'] += 'product' === $row['post_type'] ? 1 : 0; // a cart filled in another language lost it
			}
		}
		if ( $counts['trashed'] > 0 ) {
			\ZeroLingua\Seo\Sitemap::purge();
		}
		if ( \ZeroLingua\Search\FulltextIndex::hasAnyReady() ) {
			$drop_ids = array_merge( $trashed, array_map( 'intval', array_keys( $this->plan->merged() ) ) );
			if ( array() !== $drop_ids ) {
				\ZeroLingua\Store\SearchIndexStore::dropPosts( $drop_ids );
			}
			\ZeroLingua\Search\FulltextIndex::onPurgeEverything();
		}

		$by_taxonomy = array();
		foreach ( $terms as $tt_id => $term ) {
			$by_taxonomy[ $term['taxonomy'] ][] = (int) $tt_id;
		}
		foreach ( $by_taxonomy as $taxonomy => $tt_ids ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_update_term_count_now( $tt_ids, (string) $taxonomy );
				$counts['terms_recounted'] += count( $tt_ids );
			}
		}
		if ( array() !== $terms ) {
			// What the recount LEFT, so the undo can tell it from what moved on these terms after
			// the close — they are shared with the rest of the site (restoreTerms()). After the
			// trash: a log that refuses it costs only that, and the undo writes the terms back whole.
			$this->log->append(
				$run,
				'close',
				'term_recount',
				'close',
				null,
				array(
					'counts' => ImportRows::termCounts( array_keys( $terms ) ),
					'meta'   => ImportRows::termMetaRows( array_values( array_unique( array_column( $terms, 'term_id' ) ) ) ),
				)
			);
		}

		// Set aside aliased term/menu copies into an unregistered taxonomy (terms have no trash, so
		// without WPML's filter copies duplicate in forms, 092/wpml2). Non-copy posts move to the
		// original first (05-11); any attribute copy they hold stays named. Menu copies follow their
		// items and transfer locations to the original.
		$moved = ImportRows::moveTermCopies( $this->log, $run, $ids );
		if ( is_string( $moved ) ) {
			return $counts + array( 'error' => $moved );
		}
		$counts['terms_moved']                     = $moved;
		[ $park, $counts['terms_in_use'], $menus ] = ImportRows::termCopies( $ids );
		$counts['menu_locations']                  = ImportRows::menuLocations( $this->log, $run, $menus );
		if ( is_string( $counts['menu_locations'] ) ) {
			return $counts + array( 'error' => $counts['menu_locations'] );
		}
		if ( array() !== $park ) {
			if ( ! $this->log->append( $run, 'close', 'term_park', 'close', $park, self::TERM_PARK ) ) {
				return $counts + array( 'error' => 'The write log refused the term copies; they were left in their taxonomies.' );
			}
			global $wpdb;
			$cleaned = array();
			foreach ( $park as $tt_id => [ $term_id, $taxonomy ] ) {
				$wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => self::TERM_PARK ), array( 'term_taxonomy_id' => $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$cleaned[ $taxonomy ][] = $term_id;
			}
			foreach ( $cleaned as $taxonomy => $term_ids ) {
				clean_term_cache( $term_ids, (string) $taxonomy, false );
			}
		}
		$counts['terms_parked'] = count( $park );

		// WPML'S OWN TRANSLATION FILES (092/wpml2 review): String Translation serves a text domain
		// from the files it writes in languages/wpml/, and where those are the only ones (Paellas'
		// WooCommerce in Spanish and Catalan) WooCommerce read English once WPML was off, the
		// checkout's terms line too. Each goes where WordPress reads it, never over one that is there.
		$put = $this->translationFiles( $run );
		if ( is_string( $put ) ) {
			return $counts + array( 'error' => $put );
		}
		$counts['translation_files'] = $put;

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = array_values( array_filter( self::WPML_PLUGINS, static fn( string $p ): bool => is_plugin_active( $p ) ) );
		if ( array() !== $active ) {
			$after = array( 'deactivated' => $active );
			// NETWORK-ACTIVATED on a multisite, deactivate_plugins() takes WPML off the network's
			// list, which the site's own never named: written down too, or the undo had nothing
			// to put back and WPML stayed off on every site of the network. (On a single site,
			// get_site_option() reads an option nobody has.)
			$sitewide = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $sitewide ) && array() !== array_intersect_key( $sitewide, array_flip( $active ) ) ) {
				$after['network'] = $sitewide;
			}
			if ( ! $this->log->append( $run, 'close', 'active_plugins', 'active_plugins', ImportRows::optionRow( 'active_plugins' ), $after ) ) {
				return $counts + array( 'error' => 'The write log refused the plugins entry; WPML was left active.' );
			}
			deactivate_plugins( $active, true );
			$counts['plugins_deactivated'] = count( $active );
			// …and the lists as the deactivation LEFT them, which is not always «less WPML»: it
			// saves with update_option(), and a plugin that keeps itself first answers the save
			// (WPCodeBox 2 on the Paellas copy). The undo tells a person's change from the close's
			// by these (pluginsBack()). A log that refuses it costs only that: the undo compares
			// with «less WPML» instead.
			$left = array( 'value' => ImportRows::optionRow( 'active_plugins' ) );
			if ( isset( $after['network'] ) ) {
				$left['network'] = get_site_option( 'active_sitewide_plugins', array() );
			}
			$this->log->append( $run, 'close', 'plugins_left', 'active_plugins', null, $left );
		}
		return $counts;
	}

	/**
	 * WPML's translation file of each text domain String Translation holds, in each enabled
	 * language, copied where WordPress reads it — core's beside its own files, any other domain's
	 * in plugins/, which WordPress reads for a theme's too — where nothing is (ownFile()); written down first
	 * (the undo takes away a file while it is the one copied).
	 *
	 * @return int|string how many files, or the error when the log refused
	 */
	private function translationFiles( string $run ): int|string {
		$from = WP_LANG_DIR . '/wpml/';
		if ( ! is_dir( $from ) ) {
			return 0;
		}
		$put = 0;
		foreach ( $this->wpml->gettextDomains() as $domain ) {
			foreach ( $this->registry->enabled() as $lang ) {
				$locale = is_scalar( $lang['locale'] ?? null ) ? (string) $lang['locale'] : '';
				foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
					$file = "{$from}{$domain}-{$locale}{$ext}";
					$to   = ( 'default' === $domain ? $locale : "plugins/{$domain}-{$locale}" ) . $ext;
					if ( '' === $locale || ! is_file( $file ) || file_exists( WP_LANG_DIR . '/' . $to ) || self::ownFile( $domain, $locale ) ) {
						continue;
					}
					if ( ! $this->log->append( $run, 'close', 'translation_file', $to, null, md5_file( $file ) ) ) {
						return 'The write log refused a translation file; WPML was left active.';
					}
					$put += (int) copy( $file, WP_LANG_DIR . '/' . $to );
				}
			}
		}
		return $put;
	}

	/**
	 * Has $domain its own file in $locale where WordPress finds it (a theme's languages/ca.mo)?
	 * Then no copy: plugins/ is read first and would hide it (zl-paellas-lab 10-11, Bricks' ca.mo).
	 */
	private static function ownFile( string $domain, string $locale ): bool {
		$reg  = $GLOBALS['wp_textdomain_registry'] ?? null;
		$path = is_object( $reg ) && method_exists( $reg, 'get' ) ? $reg->get( $domain, $locale ) : false;
		return is_string( $path ) && ( is_file( "{$path}{$domain}-{$locale}.mo" ) || is_file( "{$path}{$domain}-{$locale}.l10n.php" ) || is_file( "{$path}{$locale}.mo" ) );
	}

	// -------------------------------------------------------------- presence ==

	/** @return array<string,mixed> */
	private function presence( string $run ): array {
		$counts   = array( 'only_in' => 0, 'terms_only_in' => 0, 'written_in' => 0, 'owner_kept' => 0, 'every_language' => 0 );
		$enabled  = array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $this->registry->enabled() );
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		foreach ( $this->plan->presence() as $post_id => $presence ) {
			$post_id = (int) $post_id;
			if ( null !== $presence['langs'] ) {
				$set = array_values( array_intersect( $enabled, $presence['langs'] ) );
				if ( array() === $set || array() === array_diff( $enabled, $set ) ) {
					++$counts['every_language'];
				} else {
					$counts[ $this->presenceMeta( $run, $post_id, ContentLanguages::LANGS_META, $set ) ? 'only_in' : 'owner_kept' ] += 1;
				}
			}
			$written = $presence['written_in'];
			if ( '' !== $written && $written !== $default && in_array( $written, $enabled, true ) ) {
				$counts[ $this->presenceMeta( $run, $post_id, ContentLanguages::WRITTEN_META, $written ) ? 'written_in' : 'owner_kept' ] += 1;
			}
		}
		foreach ( $this->plan->termPresence() as $term_id => $langs ) {
			$set = array_values( array_intersect( $enabled, $langs ) );
			if ( array() !== $set && array() !== array_diff( $enabled, $set ) ) {
				$counts[ $this->presenceMeta( $run, (int) $term_id, ContentLanguages::LANGS_META, $set, 'term' ) ? 'terms_only_in' : 'owner_kept' ] += 1;
			}
		}
		$had  = \ZeroLingua\Core\SiteOptions::originalOnly();
		$kept = array_values( array_unique( array_merge( $had, $this->plan->originalOnly() ) ) );
		if ( $kept !== $had ) {
			$this->logged( $run, 'presence', 'option', \ZeroLingua\Core\Persisted::SITE_OPTIONS, array( 'original_only' => $had ), $kept );
			\ZeroLingua\Core\SiteOptions::save( array( 'original_only' => $kept ) );
		}
		$counts['original_only'] = count( $kept ) - count( $had );
		return $counts;
	}

	/**
	 * One `_zl_langs` meta (L17270), logged first, unless the owner already set one. True when written.
	 *
	 * @param list<string>|string $value
	 */
	private function presenceMeta( string $run, int $id, string $key, $value, string $type = 'post' ): bool {
		$before = get_metadata( $type, $id, $key, true );
		if ( '' !== $before && array() !== $before ) {
			return false;
		}
		$this->logged( $run, 'presence', $type . 'meta', $id . '|' . $key, null, $value );
		update_metadata( $type, $id, $key, $value );
		return true;
	}

	// ----------------------------------------------------------------- bases ==

	/**
	 * The UrlBases kinds a WPML base or endpoint lands on. Pure.
	 *
	 * @param array<string,array{group:string,name:string,base:string,original:string,label:string,derived:bool}> $table UrlBases::kinds()
	 * @return list<string>
	 */
	public static function baseKinds( string $wpml_kind, array $table ): array {
		[ $group, $name ] = array_pad( explode( ':', $wpml_kind, 2 ), 2, '' );
		if ( 'post' === $group ) {
			$post  = UrlBases::postKind( $name );
			$out   = isset( $table[ $post ] ) ? array( $post ) : array();
			$arch  = UrlBases::archiveKind( $name );
			if ( array() !== $out && isset( $table[ $arch ] ) && $table[ $arch ]['original'] === $table[ $post ]['original'] ) {
				$out[] = $arch;
			}
			return $out;
		}
		if ( 'tax' === $group ) {
			return isset( $table[ UrlBases::taxKind( $name ) ] ) ? array( UrlBases::taxKind( $name ) ) : array();
		}
		if ( 'endpoint' === $group ) {
			if ( isset( $table[ UrlBases::endpointKind( $name ) ] ) ) {
				return array( UrlBases::endpointKind( $name ) );
			}
			foreach ( $table as $kind => $row ) {
				if ( 'endpoint' === $row['group'] && $row['original'] === $name ) {
					return array( (string) $kind );
				}
			}
		}
		return array();
	}

	/** @return array<string,mixed> */
	private function bases( string $run ): array {
		$counts = array( 'kinds' => 0, 'cells' => 0, 'default_language' => 0, 'owner_kept' => 0, 'unmatched' => array(), 'posts_rebuilt' => 0, 'terms_rebuilt' => 0 );
		if ( null === $this->bases ) {
			return $counts + array( 'error' => 'The import was not handed the URL bases; the bases step wrote nothing.' );
		}
		// An endpoint's original is what WooCommerce stores. Outside wp-admin — WP-CLI too — WCML
		// answers WooCommerce's endpoints in the current language, and the default language's own
		// translation read as the original, so its cell was dropped (Paellas, 01-10: Spanish served
		// /procesar-pedido/order-received/ after the close). This process is the import's.
		global $woocommerce_wpml;
		if ( isset( $woocommerce_wpml->endpoints ) ) {
			remove_filter( 'woocommerce_get_query_vars', array( $woocommerce_wpml->endpoints, 'registerAndTranslate' ), 99 );
		}
		$table    = $this->bases->kinds();
		$cells    = $this->bases->byKind();
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$enabled  = array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $this->registry->enabled() );
		$wanted  = array();
		foreach ( $this->wpml->bases() as $wpml_kind => $base ) {
			$wanted[ $wpml_kind ] = $base['translations'];
		}
		foreach ( $this->wpml->endpoints() as $endpoint => $translations ) {
			$wanted[ 'endpoint:' . $endpoint ] = $translations;
		}
		$next = array();
		foreach ( $wanted as $wpml_kind => $translations ) {
			$kinds = self::baseKinds( (string) $wpml_kind, $table );
			if ( array() === $kinds ) {
				$counts['unmatched'][] = (string) $wpml_kind;
				continue;
			}
			foreach ( $kinds as $kind ) {
				$merged = $next[ $kind ] ?? ( $cells[ $kind ] ?? array() );
				foreach ( $translations as $lang => $translated ) {
					$lang = (string) $lang;
					if ( ! in_array( $lang, $enabled, true ) || $translated === $table[ $kind ]['original'] ) {
						continue;
					}
					if ( isset( $merged[ $lang ] ) ) {
						$counts['owner_kept'] += $merged[ $lang ] !== $translated ? 1 : 0;
						continue;
					}
					$merged[ $lang ] = (string) $translated;
					++$counts['cells'];
					$counts['default_language'] += $lang === $default ? 1 : 0;
				}
				if ( $merged !== ( $cells[ $kind ] ?? array() ) ) {
					$next[ $kind ] = $merged;
				}
			}
		}
		$counts['kinds'] = count( $next );
		if ( array() === $next ) {
			return $counts;
		}
		$before = get_option( \ZeroLingua\Core\Persisted::URL_BASES, null );
		if ( ! $this->log->append( $run, 'bases', 'url_bases', \ZeroLingua\Core\Persisted::URL_BASES, $before, $next ) ) {
			return $counts + array( 'error' => 'The write log refused the URL bases entry; nothing was written.' );
		}
		$refused = $this->bases->saveByKind( $next );
		if ( array() !== $refused ) {
			return $counts + array( 'refused' => $refused, 'error' => 'Zerø Lingua refused these URL bases (two listings would answer at one address); nothing was written. Resolve them in Open console → settings → URLs & SEO and run the step again.' );
		}
		[ $counts['posts_rebuilt'], $counts['terms_rebuilt'] ] = ImportRows::rebuildKinds( array_keys( $next ), $this->rebuild_post, $this->rebuild_term );
		return $counts;
	}

	/**
	 * For a site migrated before 0.9.1: serves, unreviewed (`auto`, signed MODEL), each draft the import wrote
	 * whose text lost a mark of its source, logged under $run for `wpml undo`.
	 *
	 * @return int how many were served
	 */
	public static function serveDrafts( WriteLog $log, TranslationMemory $tm, string $run, string $import_run ): int {
		$wrote = array(); // hash|lang => the draft the import wrote
		$below = 0;
		do {
			$entries = $log->entries( $import_run, 500, $below );
			foreach ( $entries as $entry ) {
				$below = $entry['id'];
				$after = $entry['after'];
				if ( 'translation' === $entry['target'] && in_array( $entry['step'], array( 'memory', 'strings', 'options' ), true ) && is_array( $after )
					&& TranslationMemory::ORIGIN_IMPORT === ( $after['origin'] ?? '' ) && TranslationMemory::REVIEW_DRAFT === ( $after['review'] ?? '' ) ) {
					$wrote[ $entry['ref'] ] = (string) ( $after['text'] ?? '' );
				}
			}
		} while ( array() !== $entries );
		if ( array() === $wrote ) {
			return 0;
		}
		$hashes = array_values( array_unique( array_map( static fn( string $ref ): string => (string) explode( '|', $ref, 2 )[0], array_keys( $wrote ) ) ) );
		$served = 0;
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$sources = $tm->rows()->sourcesForHashes( $chunk );
			foreach ( $tm->rows()->translationRowsForHashes( $chunk ) as $hash => $langs ) {
				foreach ( $langs as $lang => $row ) {
					$ref = $hash . '|' . $lang;
					if ( ! isset( $sources[ $hash ], $wrote[ $ref ] ) || $wrote[ $ref ] !== $row['text'] || TranslationMemory::ORIGIN_IMPORT !== $row['origin'] || TranslationMemory::REVIEW_DRAFT !== $row['review'] ) {
						continue; // not a draft this import wrote, or no longer as it wrote it
					}
					if ( $row['locked'] || InlineHtml::structureSurvives( $sources[ $hash ], $row['text'] ) || ! MarkupSetAside::serves( $sources[ $hash ], $row['text'] ) ) {
						continue;
					}
					$before = array( 'text' => $row['text'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => TranslationMemory::REVIEW_DRAFT, 'locked' => false, 'ai_model' => null );
					$after  = array( 'review' => TranslationMemory::REVIEW_AUTO, 'ai_model' => self::MODEL ) + $before;
					if ( ! $log->append( $run, 'unreviewed', 'translation', $ref, $before, $after ) ) {
						break 3; // nothing written that is not written down
					}
					$tm->writer()->setTranslation( (string) $hash, (string) $lang, $row['text'], TranslationMemory::ORIGIN_IMPORT, TranslationMemory::REVIEW_AUTO, self::MODEL, null, TranslationMemory::WRITE_IF_SAME, array( 'updated_at' => $row['updatedAt'] ) + $row );
					++$served;
				}
			}
		}
		return $served;
	}
}

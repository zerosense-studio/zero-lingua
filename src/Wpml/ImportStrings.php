<?php
/**
 * The import's strings and options steps: String Translation's corrections and group translations into the
 * memory, and the admin-text options swapped to the default language (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Detect\Families;
use ZeroLingua\Frontend\OptionTexts;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\TextCorrections;

final class ImportStrings {

	/** @param \Closure(string):string $reads text → the language it reads as ('' for none); swapsIn() */
	public function __construct(
		private readonly Source $wpml,
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly WriteLog $log,
		private readonly ImportAside $aside,
		private readonly ?TextCorrections $texts,
		private readonly ?Extractor $extractor,
		private readonly \Closure $reads
	) {}

	// --------------------------------------------------------------- strings ==

	/**
	 * What one correction or group translation comes to, given the row there is. Pure.
	 *
	 * @param array{text:string,origin:string,review:string,locked:bool}|null $existing
	 * @param bool                                                           $ours     this run wrote $existing
	 * @return string written | same | locked | kept
	 */
	public static function decideOwn( ?array $existing, string $text, bool $ours = false ): string {
		return match ( true ) {
			null === $existing                                         => 'written',
			(bool) $existing['locked']                                 => 'locked',
			$existing['text'] === $text                                => 'same',
			TranslationMemory::ORIGIN_IMPORT !== $existing['origin'] => 'kept',
			! $ours && TranslationMemory::REVIEW_APPROVED === $existing['review'] => 'kept', // a PO file's, approved (W-03)
			default                                                    => 'written',
		};
	}

	/**
	 * The default-language translations an option string lacks, borrowed from a string with the
	 * same source in the same context (the memory's rule: by content); WPML keeps one string per
	 * name, so duplicates carry their own translations. Pure; only options, only into the default
	 * language, only where the string has none; swapOption() still checks.
	 *
	 * @param list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}> $rows manualStringRows()
	 * @return list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}>
	 */
	public static function borrowDefault( array $rows, string $default ): array {
		$have = array();
		$by   = array();
		foreach ( $rows as $row ) {
			if ( $row['lang'] === $default ) {
				$have[ $row['context'] . "\0" . $row['name'] ] = true;
				$by[ $row['context'] . "\0" . trim( $row['source'] ) ] ??= $row['text'];
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$key = $row['context'] . "\0" . $row['name'];
			$src = $row['context'] . "\0" . trim( $row['source'] );
			if ( isset( $have[ $key ] ) || ! isset( $by[ $src ] ) || $row['source_language'] === $default || Source::STRING_OPTION !== Source::stringKind( $row ) ) {
				continue;
			}
			$have[ $key ] = true;
			$out[]        = array_merge( $row, array( 'lang' => $default, 'text' => $by[ $src ] ) );
		}
		return $out;
	}

	/** @return list<string> the enabled languages — in a dry run, as the languages step would leave them */
	private function enabled(): array {
		$rows = $this->aside->dry ? Import::languageRows( $this->registry->all(), $this->wpml->languages() )['rows'] : $this->registry->enabled();
		return array_values( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', array_filter( $rows, static fn( array $l ): bool => ! empty( $l['enabled'] ) ) ) );
	}

	/** @return array<string,mixed> */
	public function strings( string $run ): array {
		$blank  = array( 'written' => 0, 'same' => 0, 'locked' => 0, 'kept' => 0, 'refused' => 0 );
		$counts = array(
			'gettext' => $blank,
			'groups'  => $blank,
			'memory'  => $blank + array( 'unreviewed' => 0, 'long_original' => 0, 'set_aside' => 0 ),
			'skipped' => array( 'content' => 0, 'url' => 0, 'runtime' => 0, 'default_language_to_swap' => 0, 'language_not_enabled' => 0, 'not_language' => 0 ),
			'options' => array( 'swapped' => 0, 'changed' => 0, 'reads_default' => 0, 'not_default' => 0, 'not_an_option' => 0 ),
			'swaps'    => array(),
			'refusals' => array(),
		);
		if ( null === $this->texts || null === $this->extractor ) {
			return $counts + array( 'error' => 'The import was not handed the text corrections; the strings step wrote nothing.' );
		}
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$enabled  = $this->enabled();
		$hasher  = new Hasher();
		$rows    = $this->wpml->manualStringRows();
		$rows    = Plurals::fromSite( Import::speakSources( array_merge( $rows, self::borrowDefault( $rows, $default ) ) ), $this->wpml, new \ZeroLingua\Translate\TextCatalog( $this->registry, $this->tm, $hasher ) );
		// Every language WPML has for one string, for an option swap to carry them along.
		$every = array();
		foreach ( $rows as $row ) {
			$every[ $row['context'] . "\0" . $row['name'] ][ $row['lang'] ] = $row['text'];
		}
		$names   = array(); // context => name => the text WPML registered under it
		$entries = array();
		$written = array(); // hash => the language its source is written in ('' = the default's)
		$mine    = array( // what this run wrote before, by ref: it may write it again (decideOwn())
			'gettext' => $this->log->lastAfters( $run, array( 'strings' ), 'gettext' ),
			'group'   => $this->log->lastAfters( $run, array( 'strings' ), 'group' ),
		);
		foreach ( $rows as $row ) {
			$kind = Source::stringKind( $row );
			if ( Source::STRING_REGISTERED === $kind ) {
				$names[ $row['context'] ][ $row['name'] ] = $row['source'];
			}
			if ( Source::STRING_CONTENT === $kind || Source::STRING_URL === $kind || Source::STRING_RUNTIME === $kind ) {
				++$counts['skipped'][ $kind ];
				continue;
			}
			$lang = $row['lang'];
			if ( ! in_array( $lang, $enabled, true ) ) {
				++$counts['skipped']['language_not_enabled'];
				continue;
			}
			if ( $lang === $row['source_language'] && $row['text'] === $row['source'] ) {
				continue;
			}
			if ( Source::STRING_GETTEXT === $kind ) {
				$existing = $this->texts->gettext( $row['context'], $row['gettext_context'], $row['source'] )[ $lang ] ?? null;
				$ref      = md5( $row['context'] . "\x04" . $row['gettext_context'] . "\x04" . $row['source'] ) . '|' . $lang;
				$outcome  = self::decideOwn( $existing, $row['text'], isset( $mine['gettext'][ $ref ] ) );
				if ( 'written' === $outcome && ! $this->aside->dry ) {
					$after = array( 'domain' => $row['context'], 'context' => $row['gettext_context'], 'msgid' => $row['source'], 'lang' => $lang, 'text' => $row['text'] );
					if ( ! $this->log->append( $run, 'strings', 'gettext', $ref, $existing, $after ) ) {
						return $counts + array( 'error' => 'The write log refused an entry; the strings step stopped before that write.' );
					}
					$refused = $this->texts->setGettext( $row['context'], $row['gettext_context'], $row['source'], $lang, explode( "\0", $row['text'] ), TranslationMemory::REVIEW_APPROVED, TranslationMemory::ORIGIN_IMPORT );
					$outcome = null === $refused ? 'written' : self::refusal( $counts, $row, $refused );
				}
				++$counts['gettext'][ $outcome ];
				continue;
			}
			if ( Source::STRING_REGISTERED === $kind ) {
				$existing = $this->texts->group( $row['context'], $row['source'] )[ $lang ] ?? null;
				$ref      = md5( $row['context'] . "\x04" . $row['source'] ) . '|' . $lang;
				$outcome  = self::decideOwn( $existing, $row['text'], isset( $mine['group'][ $ref ] ) );
				if ( 'written' === $outcome && ! $this->aside->dry ) {
					$after = array( 'group' => $row['context'], 'source' => $row['source'], 'lang' => $lang, 'text' => $row['text'] );
					if ( ! $this->log->append( $run, 'strings', 'group', $ref, $existing, $after ) ) {
						return $counts + array( 'error' => 'The write log refused an entry; the strings step stopped before that write.' );
					}
					$refused = $this->texts->setGroup( $row['context'], $row['source'], $lang, $row['text'], TranslationMemory::REVIEW_APPROVED, TranslationMemory::ORIGIN_IMPORT );
					$outcome = null === $refused ? 'written' : self::refusal( $counts, $row, $refused );
				}
				++$counts['groups'][ $outcome ];
			}
			// The memory by content, keyed by the text as the site stores it. The default language
			// is never a translation there: a label WRITTEN in English and shown in Spanish by
			// WPML is a text to swap into the default language (the detection's work), counted.
			if ( $lang === $default ) {
				if ( $row['source_language'] !== $default && $row['text'] !== $row['source'] ) {
					$swapped = Source::STRING_OPTION === $kind ? $this->swapOption( $run, $row, $default, $enabled, $every[ $row['context'] . "\0" . $row['name'] ] ?? array(), $counts ) : false;
					if ( is_string( $swapped ) ) {
						return $counts + array( 'error' => $swapped );
					}
					if ( true !== $swapped ) {
						++$counts['skipped']['default_language_to_swap'];
					}
				}
				continue;
			}
			$unit = $this->extractor->unit( $row['source'] );
			if ( null === $unit ) {
				++$counts['skipped']['not_language'];
				continue;
			}
			$hash         = (string) $unit['hash'];
			$source       = (string) $unit['skeleton'];
			// The language the source is written in: WPML's label only when the detector reads it so (L17990, L27077).
			$written[ $hash ] ??= $row['source_language'] !== $default && in_array( $row['source_language'], $enabled, true )
				&& Families::base( (string) ( $this->reads )( $row['source'] ) ) === Families::base( $row['source_language'] ) ? $row['source_language'] : '';
			[ $skeleton ] = $hasher->skeleton( trim( $row['text'] ) );
			$existing     = $this->aside->row( $hash, $lang );
			$src_lang     = '' !== $written[ $hash ] ? $written[ $hash ] : ( '' !== $row['source_language'] ? $row['source_language'] : $default );
			$decision     = $this->aside->decideAfter( $run, 'strings', $hash, $lang, $source, $existing, array( (string) $skeleton ), LongOriginal::sameLanguage( $src_lang, $lang ) );
			if ( null !== $decision['write'] && ! $this->aside->writeSiteText( $run, 'strings', $hash, $source, $lang, $existing, $decision, $counts['memory'] ) ) {
				return $counts + array( 'error' => 'The write log refused an entry; the strings step stopped before that write.' );
			}
			if ( $skeleton === $source ) { // the sweep decides it
				$this->aside->wait( $hash, $lang, $source );
			} else {
				array_push( $entries, ...array_map( static fn( string $text ): array => array( $hash, $lang, $text, (string) ( $decision['write'] ?? $existing['text'] ?? '' ) ), $decision['aside'] ) );
			}
			++$counts['memory'][ $decision['outcome'] ];
		}
		$counts['memory']['set_aside'] = $this->aside->storeAside( $run, 'strings', $entries ) + $this->aside->asideSame( $run, 'strings', $counts['memory'] );
		$this->aside->writeSlots( $run, 'strings', $counts['memory'], $default );
		foreach ( $this->aside->dry ? array() : array_unique( array_filter( $written ) ) as $code ) {
			$counts['memory']['written_in'] = ( $counts['memory']['written_in'] ?? 0 ) + $this->tm->sources()->setWrittenIn( array_keys( $written, $code, true ), $code );
		}
		// A gateway's text stored as WooCommerce's own default (BACS' «Direct bank transfer»): WCML
		// served it through WooCommerce's gettext when its by-name string had nothing
		// (get_translated_gateway_string()), and after the close nothing does — it read English in
		// all three languages on Paellas. The same swap as a by-name text, the `.mo`'s texts under
		// WPML's own by name (092/wpml2). WooCommerce's msgids are English.
		foreach ( $this->wpml->gatewayStrings() as $name ) {
			[ $option, $keys ] = self::optionPath( 'admin_texts_woocommerce_gateways', $name ) ?? array( '', array() );
			$raw               = '' === $option ? null : ImportRows::optionRow( $option ); // as stored: see swapOption()
			$settings          = null === $raw ? null : maybe_unserialize( (string) Rows::bytes( $raw['value'] ) );
			$stored            = OptionTexts::dig( $settings, $keys );
			if ( ! is_array( $settings ) || 'yes' !== ( $settings['enabled'] ?? '' ) || ! is_string( $stored ) || '' === $stored ) {
				continue;
			}
			$langs = ( $every[ 'admin_texts_woocommerce_gateways' . "\0" . $name ] ?? array() ) + $this->wpml->gettextTranslations( 'woocommerce', $stored, 'cheque_gateway_title' === $name ? 'Check payment method' : '' );
			if ( isset( $langs[ $default ] ) && $langs[ $default ] !== $stored ) { // not one swapped by name above
				$row     = array( 'context' => 'admin_texts_woocommerce_gateways', 'name' => $name, 'source' => $stored, 'source_language' => 'en', 'lang' => $default, 'text' => $langs[ $default ] );
				$swapped = $this->swapOption( $run, $row, $default, $enabled, $langs, $counts );
				if ( is_string( $swapped ) ) {
					return $counts + array( 'error' => $swapped );
				}
			} elseif ( ! isset( $langs[ $default ] ) ) {
				// Stored in the default language already (a site in English): nothing to swap, and
				// its translations are what WCML served.
				$refused = $this->carry( $run, $stored, $langs, $default, $enabled );
				if ( null !== $refused ) {
					return $counts + array( 'error' => $refused );
				}
			}
		}
		// …and the names, for the bridge to answer a name with its registered text's translation
		// whatever text the caller passes, as WPML did (WpmlBridge::translateSingleString()).
		$had  = (array) get_option( \ZeroLingua\Core\Persisted::WPML_STRING_NAMES, array() );
		$next = array_replace_recursive( $had, $names );
		if ( $next !== $had && ! $this->aside->dry ) {
			if ( ! $this->log->append( $run, 'strings', 'option_row', \ZeroLingua\Core\Persisted::WPML_STRING_NAMES, ImportRows::optionRow( \ZeroLingua\Core\Persisted::WPML_STRING_NAMES ), null ) ) {
				return $counts + array( 'error' => 'The write log refused an entry; the strings step stopped before that write.' );
			}
			update_option( \ZeroLingua\Core\Persisted::WPML_STRING_NAMES, $next, true );
			$counts['names'] = count( $names, COUNT_RECURSIVE ) - count( $names );
		}
		return $counts;
	}

	/**
	 * Swaps in a default-language translation of an OPTION's text: the memory never holds the default language, so
	 * without this the default checkout would print the other language.
	 *
	 * @param array<string,string>                                                                                                                                                              $row
	 * @param list<string>                                                                                                                                                                      $enabled
	 * @param array<string,string>                                                                                                                                                              $every   language => the text WPML has for this string
	 * @param array{gettext:array<string,int>,groups:array<string,int>,memory:array<string,int>,skipped:array<string,int>,options:array<string,int>,swaps:list<string>,refusals:list<array{context:string,source:string,lang:string,reason:string}>} $counts
	 * @return bool|string true when swapped, false when not, the error when the log refused
	 */
	private function swapOption( string $run, array $row, string $default, array $enabled, array $every, array &$counts ): bool|string {
		$path = self::optionPath( $row['context'], $row['name'] );
		// Not an option: a Meta Box definition's label is written into the definition (0.9).
		$def = null === $path ? MetaBoxDefinitions::where( $row['context'], $row['name'] ) : null;
		if ( ( null === $path && null === $def ) || null === $this->extractor ) {
			++$counts['options']['not_an_option'];
			return false;
		}
		$stored = null;
		$value  = null;
		if ( null !== $path ) {
			[ $option, $keys ] = $path;
			// AS STORED: in this process WPML's admin-text filter answers get_option() with its own
			// texts (BACS' title read as its registered Spanish on the lab, 092/wpml2), and the swap
			// below writes this value back whole.
			$stored            = ImportRows::optionRow( $option );
			$value             = null === $stored ? null : maybe_unserialize( (string) Rows::bytes( $stored['value'] ) );
			$current           = OptionTexts::dig( $value, $keys );
			$where             = $option . ( array() === $keys ? '' : '[' . implode( '][', $keys ) . ']' );
		} else {
			$current = MetaBoxDefinitions::read( $def );
			$where   = (string) $def['type'] . ':' . (string) $def['post'] . ':' . $row['name'];
		}
		if ( ! is_string( $current ) || trim( $current ) !== trim( $row['source'] ) ) {
			++$counts['options']['changed'];
			return false;
		}
		$refused = self::swapsIn( $current, $row['text'], $default, $this->reads );
		if ( null !== $refused ) {
			++$counts['options'][ $refused ];
			return false;
		}
		if ( ! \ZeroLingua\Translate\TranslationWrite::markupKept( $row['text'] ) ) { // markup the sanitizer would strip never lands in an option (W-11)
			$counts['options']['unsafe_markup'] = ( $counts['options']['unsafe_markup'] ?? 0 ) + 1;
			return false;
		}
		if ( $this->aside->dry ) { // nothing written: carry() below keeps what it would
			$next = null;
		} elseif ( null !== $path ) {
			$next = OptionTexts::put( $value, $keys, $row['text'] );
			// ON ITS ROW, AS STORED, AND WPML'S OWN ROWS OF THIS TEXT AS THEY ARE (0.9.1): String
			// Translation's `update_option_*` listener rewrote its rows, and WooCommerce Multilingual
			// stores the swapped text as the default-language translation on its next load (the
			// Redsys deposit's Spanish, Paellas copy and lab, 2026-10-01): the undo puts back the
			// same bytes.
			$strings = ImportRows::stringRows( (string) $row['context'], 'admin_texts_woocommerce_gateways' === $row['context'] ? (string) strstr( (string) $row['name'], '_gateway_', true ) . '_gateway_' : '' );
			if ( null !== $strings && ! $this->log->append( $run, 'strings', 'wpml_strings', (string) $row['context'] . '|' . (string) $row['name'], $strings, null ) ) {
				return 'The write log refused an entry; the strings step stopped before that write.';
			}
			$ser_next = maybe_serialize( $next );
			$ser_str  = is_scalar( $ser_next ) ? (string) $ser_next : '';
			if ( ! $this->log->append( $run, 'strings', 'option_row', $option, $stored, array( 'value' => Rows::carry( $ser_str ) ) ) ) {
				return 'The write log refused an entry; the strings step stopped before that write.';
			}
			ImportRows::putOptionRow( $option, array( 'value' => Rows::carry( $ser_str ), 'autoload' => null !== $stored ? $stored['autoload'] : 'yes' ) );
		} else {
			$wrote = MetaBoxDefinitions::write( $def, $row['text'], fn( string $target, string $ref, $before, $after ): bool => $this->log->append( $run, 'strings', $target, $ref, $before, $after ) );
			if ( true !== $wrote ) {
				if ( 'The write log refused an entry.' === $wrote ) {
					return 'The write log refused an entry; the strings step stopped before that write.';
				}
				++$counts['options']['changed'];
				return false;
			}
		}
		++$counts['options']['swapped'];
		if ( count( $counts['swaps'] ) < 20 ) {
			$counts['swaps'][] = $where . ': ' . mb_substr( $current, 0, 40 ) . ' → ' . mb_substr( $row['text'], 0, 40 );
		}

		return $this->carry( $run, $row['text'], array( (string) $row['source_language'] => $current ) + $every, $default, $enabled ) ?? true;
	}

	/**
	 * An option's text the site now stores, and what WPML served for it in the other languages, as
	 * the memory's rows of that text (logged): what serves it in each language after the close.
	 *
	 * @param array<string,string> $langs   language => the text WPML served
	 * @param list<string>         $enabled
	 * @return string|null the error when the log refused
	 */
	private function carry( string $run, string $text, array $langs, string $default, array $enabled ): ?string {
		$unit = null === $this->extractor ? null : $this->extractor->unit( $text );
		if ( null === $unit ) {
			return null;
		}
		$hash   = (string) $unit['hash'];
		$source = (string) $unit['skeleton'];
		$hasher = new Hasher();
		$this->aside->source( $hash, $source );
		foreach ( $langs as $lang => $served ) {
			$lang = (string) $lang;
			if ( $lang === $default || ! in_array( $lang, $enabled, true ) || '' === trim( (string) $served ) ) {
				continue;
			}
			[ $skeleton ] = $hasher->skeleton( trim( (string) $served ) );
			$existing     = $this->aside->row( $hash, $lang );
			$decision     = Import::decide( $source, $existing, array( (string) $skeleton ), false, LongOriginal::sameLanguage( $default, $lang ), null !== $existing && $this->aside->mine( $run, $hash . '|' . $lang ) );
			if ( null === $decision['write'] ) {
				continue;
			}
			$after = array( 'text' => $decision['write'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => $decision['review'], 'locked' => false, 'ai_model' => $decision['model'] );
			if ( ! $this->aside->put( $run, 'strings', $hash, $lang, $existing, $after ) ) {
				return 'The write log refused an entry; the strings step stopped before that write.';
			}
		}
		return null;
	}

	/**
	 * Where WPML's admin text lives: the option and the keys inside its value, or null when it is not an option.
	 *
	 * @return array{0:string,1:list<string>}|null
	 */
	public static function optionPath( string $context, string $name ): ?array {
		if ( 'admin_texts_woocommerce_gateways' === $context ) {
			return 1 === preg_match( '/^([a-z0-9_\-]+)_gateway_(title|description|instructions)$/', $name, $m ) ? array( 'woocommerce_' . $m[1] . '_settings', array( $m[2] ) ) : null;
		}
		if ( ! str_starts_with( $context, 'admin_texts_' ) ) {
			return null;
		}
		$option = substr( $context, strlen( 'admin_texts_' ) );
		if ( '' === $option ) {
			return null;
		}
		if ( $name === $option ) {
			return array( $option, array() );
		}
		$head = '[' . $option . ']';
		if ( ! str_starts_with( $name, $head ) ) {
			return null;
		}
		$rest = substr( $name, strlen( $head ) );
		$keys = array();
		while ( 1 === preg_match( '/^\[([^\]]+)\](.*)$/s', $rest, $m ) ) {
			$keys[] = $m[1];
			$rest   = $m[2];
		}
		if ( '' !== $rest ) {
			$keys[] = $rest;
		}
		return array() === $keys ? null : array( $option, $keys );
	}

	/**
	 * Is a default-language translation of an option's text one to swap in?
	 *
	 * @param callable(string):string $reads text → the language it reads as, '' for none
	 * @return string|null null to swap; otherwise why not: `reads_default`, `not_default`
	 */
	public static function swapsIn( string $stored, string $translation, string $default, callable $reads ): ?string {
		$base = Families::base( $default );
		if ( Families::base( (string) $reads( $stored ) ) === $base ) {
			return 'reads_default';
		}
		if ( Families::base( (string) $reads( $translation ) ) !== $base ) {
			return 'not_default';
		}
		return null;
	}

	/**
	 * A refused write, counted with its reason (the first five kept for the report).
	 *
	 * @param array{gettext:array<string,int>,groups:array<string,int>,memory:array<string,int>,skipped:array<string,int>,options:array<string,int>,swaps:list<string>,refusals:list<array{context:string,source:string,lang:string,reason:string}>} $counts
	 * @param array<string,string>                                                                                                                                                              $row
	 */
	private static function refusal( array &$counts, array $row, string $reason ): string {
		if ( count( $counts['refusals'] ) < 5 ) {
			$counts['refusals'][] = array( 'context' => $row['context'], 'source' => mb_substr( $row['source'], 0, 80 ), 'lang' => $row['lang'], 'reason' => $reason );
		}
		return 'refused';
	}

	// --------------------------------------------------------------- options ==

	/**
	 * What WPML translated in other plugins' options, as Frontend\OptionTexts serves it: the
	 * paths of each option that are a text or an address, in the site's list (logged: the undo
	 * gives the list back as it was), and a multilingual option's text pairs in the memory, by
	 * the memory step's rules (decide()).
	 *
	 * @return array<string,mixed>
	 */
	public function options( string $run ): array {
		$counts  = array(
			'multilingual' => 0,
			'admin_texts'  => 0,
			'texts'        => 0,
			'addresses'    => 0,
			'memory'       => array( 'written' => 0, 'unreviewed' => 0, 'long_original' => 0, 'same' => 0, 'locked' => 0, 'kept' => 0, 'refused' => 0, 'set_aside' => 0 ),
			'by_hand'      => array(),
			'by_hand_count' => 0,
		);
		if ( null === $this->extractor ) {
			return $counts + array( 'error' => 'The import was not handed the extractor; the options step wrote nothing.' );
		}
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$enabled  = array_values( array_diff( $this->enabled(), array( $default ) ) );
		$home_opt = get_option( 'home' );
		$home     = is_scalar( $home_opt ) ? (string) $home_opt : '';
		$paths   = \ZeroLingua\Core\SiteOptions::optionTexts();
		$hasher  = new Hasher();
		$is_text = fn( string $text ): bool => null !== $this->extractor->unit( $text ) && ! Options::isToken( $text );
		$pairs   = array(); // hash|lang => the source and every text WPML's copies give it, in order

		foreach ( $this->wpml->multilingualOptions( $enabled ) as $option => $found ) {
			if ( Options::servedElsewhere( (string) $option ) ) {
				continue;
			}
			$read = Options::read( (string) $option, $found['value'], $found['copies'], $is_text, static fn( string $text ): bool => Options::isAddress( $text, $home ) );
			$counts['by_hand_count'] += count( $read['by_hand'] );
			$counts['by_hand']        = array_slice( array_merge( $counts['by_hand'], $read['by_hand'] ), 0, 20 );
			if ( array() === $read['paths'] ) {
				continue;
			}
			++$counts['multilingual'];
			foreach ( $read['paths'] as $path => $kind ) {
				$paths[ (string) $option ][ (string) $path ] = $kind;
				++$counts[ \ZeroLingua\Frontend\OptionTexts::URL === $kind ? 'addresses' : 'texts' ];
			}
			foreach ( $read['texts'] as $pair ) {
				$unit = $this->extractor->unit( $pair['source'] );
				if ( null === $unit ) {
					continue;
				}
				[ $skeleton ] = $hasher->skeleton( trim( $pair['text'] ) );
				$key          = (string) $unit['hash'] . '|' . $pair['lang'];
				$pairs[ $key ] ??= array( 'hash' => (string) $unit['hash'], 'source' => (string) $unit['skeleton'], 'lang' => $pair['lang'], 'variants' => array() );
				$pairs[ $key ]['variants'][] = (string) $skeleton;
			}
		}

		// ONE ROW PER TEXT AND LANGUAGE, by the memory step's rules: the memory is keyed by the
		// text, and the same Spanish under two keys of one option can have two Catalan texts in
		// WPML's copy (Paellas' `superadmin`: «Elige cantidades» is «Tria quantitats» under one
		// key and «Escull quantitats» under another). The first is written; the other is set
		// aside on its source, where the panel offers «use this», as decide() does for content.
		$entries = array();
		foreach ( $pairs as $key => $pair ) {
			$existing = $this->aside->row( $pair['hash'], $pair['lang'] );
			$decision = $this->aside->decideAfter( $run, 'options', $pair['hash'], $pair['lang'], $pair['source'], $existing, $pair['variants'], LongOriginal::sameLanguage( $default, $pair['lang'] ) );
			++$counts['memory'][ $decision['outcome'] ];
			if ( null !== $decision['write'] && ! $this->aside->writeSiteText( $run, 'options', $pair['hash'], $pair['source'], $pair['lang'], $existing, $decision, $counts['memory'] ) ) {
				return $counts + array( 'error' => 'The write log refused an entry; the options step stopped before that write.' );
			}
			array_push( $entries, ...array_map( static fn( string $text ): array => array( $pair['hash'], $pair['lang'], $text, (string) ( $decision['write'] ?? $existing['text'] ?? '' ) ), $decision['aside'] ) );
			if ( in_array( $pair['source'], $pair['variants'], true ) && 'same' === $decision['outcome'] && array() === $decision['aside'] ) {
				$this->aside->wait( $pair['hash'], $pair['lang'], $pair['source'] );
			}
		}
		$counts['memory']['set_aside'] = $this->aside->storeAside( $run, 'options', $entries ) + $this->aside->asideSame( $run, 'options', $counts['memory'] );
		$this->aside->writeSlots( $run, 'options', $counts['memory'], $default );
		if ( $this->aside->dry ) {
			return $counts; // the rest writes the option paths
		}

		// Admin texts: their translations came in with the strings step, by content; the path is
		// what is still missing for anything to serve them.
		$values = array();
		foreach ( $this->wpml->manualStringRows() as $row ) {
			if ( Source::STRING_OPTION !== Source::stringKind( $row ) || $row['lang'] === $default || ! in_array( $row['lang'], $enabled, true ) ) {
				continue;
			}
			$where = self::optionPath( $row['context'], $row['name'] );
			if ( null === $where || 'admin_texts_woocommerce_gateways' === $row['context'] || Options::servedElsewhere( $where[0] ) ) {
				continue;
			}
			[ $option, $keys ] = $where;
			$values[ $option ] ??= get_option( $option, null );
			$leaf              = \ZeroLingua\Frontend\OptionTexts::dig( $values[ $option ], $keys );
			$path              = implode( \ZeroLingua\Frontend\OptionTexts::SEPARATOR, $keys );
			if ( ! is_string( $leaf ) || ! $is_text( $leaf ) || isset( $paths[ $option ][ $path ] ) ) {
				continue;
			}
			$paths[ $option ][ $path ] = \ZeroLingua\Frontend\OptionTexts::TEXT;
			++$counts['admin_texts'];
		}

		if ( $paths !== \ZeroLingua\Core\SiteOptions::optionTexts() ) {
			$raw_opt    = get_option( \ZeroLingua\Core\Persisted::SITE_OPTIONS, null );
			$before_opt = is_array( $raw_opt ) ? array_intersect_key( $raw_opt, array( 'option_texts' => true ) ) : null;
			if ( ! $this->log->append( $run, 'options', 'option', \ZeroLingua\Core\Persisted::SITE_OPTIONS, $before_opt, $paths ) ) {
				return $counts + array( 'error' => 'The write log refused the list of option texts; it was not saved.' );
			}
			\ZeroLingua\Core\SiteOptions::saveOptionTexts( $paths );
		}
		return $counts;
	}
}

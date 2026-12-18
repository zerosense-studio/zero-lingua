<?php
/**
 * Glossary / term base. Injected into the AI prompt to keep brand terms
 * verbatim and enforce preferred translations.
 *
 * Stored as raw text, one rule per line:
 *   BrandName                          → do NOT translate (keep verbatim)
 *   Read more => es: Leer más; fr: Lire la suite   → preferred translations
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;

final class Glossary {

	private const OPTION      = Persisted::GLOSSARY;
	public const MAX_TERM_LEN  = 200;
	public const MAX_VALUE_LEN = 200;
	public const MAX_RAW_BYTES = 16000;

	public function raw(): string {
		$raw = get_option( self::OPTION, '' );
		return is_scalar( $raw ) ? (string) $raw : '';
	}

	public function save( string $text ): void {
		update_option( self::OPTION, $text );
	}

	/**
	 * Terms that must stay verbatim (brand / product / technical names). These are masked as placeholders before
	 * the AI ever sees them, so the model cannot alter them — there is no prompt rule to disobey.
	 *
	 * @return string[]
	 */
	public function doNotTranslate(): array {
		$terms = array();
		foreach ( $this->lines() as $line ) {
			if ( ! str_contains( $line, '=>' ) ) {
				$terms[] = $line;
			}
		}
		usort( $terms, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		return $terms;
	}

	/**
	 * Preferred source→target translations for a target language. A target may list several acceptable forms
	 * separated by "|" (e.g. "Haus | Häuser"): the first is canonical, and the advisory check accepts any of them.
	 *
	 * @return array<string,string[]> source term => acceptable target forms
	 */
	public function preferred( string $lang ): array {
		$preferred = array();
		foreach ( $this->lines() as $line ) {
			if ( ! str_contains( $line, '=>' ) ) {
				continue;
			}
			[ $term, $rest ] = array_map( 'trim', explode( '=>', $line, 2 ) );
			foreach ( explode( ';', $rest ) as $pair ) {
				if ( preg_match( '/^\s*([a-z\-]+)\s*:\s*(.+)$/i', $pair, $m )
					&& strtolower( $m[1] ) === strtolower( $lang ) ) {
					$forms = array_values( array_filter(
						array_map( 'trim', explode( '|', $m[2] ) ),
						static fn( string $s ): bool => '' !== $s
					) );
					if ( $forms ) {
						$preferred[ $term ] = $forms;
					}
				}
			}
		}
		return $preferred;
	}

	/**
	 * Fold another glossary's lines into this one: the import half of export/import, and the server half of the
	 * editor's «+ glossary».
	 *
	 * @return int Lines added plus pairs added or replaced; 0 when nothing changed.
	 */
	public function merge( string $text, bool $overwrite = false ): int {
		$lines   = self::split( $this->raw() );
		$changes = 0;
		$arrow   = array(); // term => index into $lines
		$plain   = array(); // verbatim line => true
		foreach ( $lines as $i => $line ) {
			$parsed = self::parse( $line );
			if ( null === $parsed ) {
				$plain[ $line ] = true;
				continue;
			}
			$arrow[ $parsed['term'] ] = $i;
		}
		foreach ( self::split( $text ) as $incoming ) {
			$parsed = self::parse( $incoming );
			if ( null === $parsed ) {
				if ( ! isset( $plain[ $incoming ] ) ) {
					$lines[]            = $incoming;
					$plain[ $incoming ] = true;
					++$changes;
				}
				continue;
			}
			$term = $parsed['term'];
			if ( ! isset( $arrow[ $term ] ) ) {
				$lines[]        = $incoming;
				$arrow[ $term ] = count( $lines ) - 1;
				++$changes;
				continue;
			}
			$current = self::parse( $lines[ $arrow[ $term ] ] );
			$pairs   = null !== $current ? $current['pairs'] : array();
			$touched = false;
			foreach ( $parsed['pairs'] as $key => $pair ) {
				if ( ! isset( $pairs[ $key ] ) ) {
					$pairs[ $key ] = $pair;
					$touched       = true;
					++$changes;
				} elseif ( $overwrite && $pairs[ $key ]['value'] !== $pair['value'] ) {
					$pairs[ $key ] = $pair;
					$touched       = true;
					++$changes;
				}
			}
			if ( $touched ) {
				$lines[ $arrow[ $term ] ] = self::serialize( $term, $pairs );
			}
		}
		if ( $changes > 0 ) {
			$this->save( implode( "\n", $lines ) );
		}
		return $changes;
	}

	/**
	 * The editor's «+ glossary»: ONE preferred translation for one term, written over whatever that term already
	 * had for that language (the translator just chose it).
	 */
	public function add( string $term, string $lang, string $value ): int {
		$term  = trim( (string) preg_replace( '/\s+/', ' ', $term ) );
		$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );
		$lang  = trim( $lang );
		if ( '' === $term || '' === $value || ! preg_match( '/^[a-z0-9_\-]+$/i', $lang ) ) {
			return 0;
		}
		if ( str_contains( $term, '=>' ) || str_contains( $value, ';' ) ) {
			return 0;
		}
		return $this->merge( $term . ' => ' . $lang . ': ' . $value, true );
	}

	/**
	 * Parse glossary text into structured maps: do-not-translate terms and preferred translations.
	 *
	 * @return array{keep:array<string,bool>,terms:array<string,array<string,string>>}
	 */
	public static function structured( ?string $raw = null ): array {
		$raw_opt = null === $raw ? get_option( self::OPTION, '' ) : $raw;
		$text    = is_scalar( $raw_opt ) ? (string) $raw_opt : '';
		$keep  = array();
		$terms = array();
		foreach ( self::split( $text ) as $line ) {
			$parsed = self::parse( $line );
			if ( null === $parsed ) {
				$keep[ $line ] = true;
				continue;
			}
			if ( '' === $parsed['term'] ) {
				continue;
			}
			$pairs = $terms[ $parsed['term'] ] ?? array();
			foreach ( $parsed['pairs'] as $pair ) {
				$pairs[ $pair['lang'] ] = $pair['value'];
			}
			if ( array() !== $pairs ) {
				$terms[ $parsed['term'] ] = $pairs;
			}
		}
		return array( 'keep' => $keep, 'terms' => $terms );
	}

	/**
	 * Apply a structured merge-patch to the glossary (upsert or null-delete), validating all entries first.
	 *
	 * @param array{keep?:array<string,bool|null>,terms?:array<string,array<string,string|null>|null>} $patch
	 * @param list<string>                                                                             $valid_langs
	 * @return array{ok:bool,changed?:list<array{path:string,from:mixed,to:mixed}>,previous?:array{keep?:array<string,bool|null>,terms?:array<string,array<string,string|null>|null>},refused?:list<array{path:string,code:string,message:string}>,raw?:string}
	 */
	public static function patch( array $patch, array $valid_langs, int $max_deletes = 20, bool $dry_run = false ): array {
		if ( $dry_run ) {
			return self::applyPatch( $patch, $valid_langs, $max_deletes, true );
		}
		/** @var array{ok:bool,changed?:list<array{path:string,from:mixed,to:mixed}>,previous?:array{keep?:array<string,bool|null>,terms?:array<string,array<string,string|null>|null>},refused?:list<array{path:string,code:string,message:string}>,raw?:string} $result */
		$result = array( 'ok' => false, 'refused' => array() );
		Lock::around(
			'zl_glossary_',
			static function () use ( $patch, $valid_langs, $max_deletes, &$result ): void {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( self::OPTION, 'options' );
				$result = self::applyPatch( $patch, $valid_langs, $max_deletes, false );
			}
		);
		return $result;
	}

	/**
	 * Validate and optionally persist a structured glossary merge-patch, preserving untouched raw lines.
	 *
	 * @param array{keep?:array<string,bool|null>,terms?:array<string,array<string,string|null>|null>} $patch
	 * @param list<string>                                                                             $valid_langs
	 * @return array{ok:bool,changed?:list<array{path:string,from:mixed,to:mixed}>,previous?:array{keep?:array<string,bool|null>,terms?:array<string,array<string,string|null>|null>},refused?:list<array{path:string,code:string,message:string}>,raw?:string}
	 */
	private static function applyPatch( array $patch, array $valid_langs, int $max_deletes, bool $dry_run ): array {
		$glossary      = new self();
		$before_raw    = $glossary->raw();
		$before        = self::structured( $before_raw );
		$state         = $before;
		$refused       = array();
		$changed       = array();
		$prev_keep     = array();
		$prev_terms    = array();
		$touched_keep  = array();
		$touched_terms = array();
		$deletes       = 0;

		foreach ( array_keys( $patch ) as $section ) {
			if ( ! in_array( $section, array( 'keep', 'terms' ), true ) ) {
				$refused[] = array( 'path' => "glossary.{$section}", 'code' => 'invalid_value', 'message' => __( 'Glossary patch only accepts keep and terms.', 'zero-lingua' ) );
			}
		}

		if ( array_key_exists( 'keep', $patch ) ) {
			self::patchKeep( $patch['keep'], $state['keep'], $changed, $prev_keep, $touched_keep, $refused, $deletes );
		}
		if ( array_key_exists( 'terms', $patch ) ) {
			self::patchTerms( $patch['terms'], $before['terms'], $state['terms'], $valid_langs, $changed, $prev_terms, $touched_terms, $refused, $deletes );
		}
		if ( $deletes > $max_deletes ) {
			/* translators: %d: maximum number of glossary deletions allowed per call */
			$refused[] = array( 'path' => 'glossary', 'code' => 'too_many_deletes', 'message' => sprintf( __( 'Too many glossary deletions in one call (maximum %d).', 'zero-lingua' ), $max_deletes ) );
		}
		if ( array() !== $refused ) {
			return array( 'ok' => false, 'refused' => $refused );
		}

		$raw = array() !== $changed ? self::applyToLines( $before_raw, $state, $touched_keep, $touched_terms ) : $before_raw;
		if ( strlen( $raw ) > self::MAX_RAW_BYTES && strlen( $raw ) > strlen( $before_raw ) ) {
			/* translators: %d: maximum byte size allowed for the serialized glossary */
			return array( 'ok' => false, 'refused' => array( array( 'path' => 'glossary', 'code' => 'invalid_value', 'message' => sprintf( __( 'Glossary cannot exceed %d bytes.', 'zero-lingua' ), self::MAX_RAW_BYTES ) ) ) );
		}

		$previous = array();
		if ( array() !== $prev_keep ) {
			$previous['keep'] = $prev_keep;
		}
		if ( array() !== $prev_terms ) {
			$previous['terms'] = $prev_terms;
		}
		if ( ! $dry_run && array() !== $changed ) {
			$glossary->save( $raw );
		}
		return array( 'ok' => true, 'changed' => $changed, 'previous' => $previous, 'raw' => $raw );
	}

	/**
	 * Validate and apply the `keep` section of a glossary patch.
	 *
	 * @param mixed                                               $entries
	 * @param array<string,bool>                                  $keep
	 * @param list<array{path:string,from:mixed,to:mixed}>        $changed
	 * @param array<string,bool|null>                             $prev_keep
	 * @param array<string,true>                                  $touched_keep
	 * @param list<array{path:string,code:string,message:string}> $refused
	 */
	private static function patchKeep( mixed $entries, array &$keep, array &$changed, array &$prev_keep, array &$touched_keep, array &$refused, int &$deletes ): void {
		if ( ! is_array( $entries ) ) {
			$refused[] = array( 'path' => 'glossary.keep', 'code' => 'invalid_value', 'message' => __( 'Glossary keep must be an object.', 'zero-lingua' ) );
			return;
		}
		foreach ( $entries as $raw_term => $val ) {
			$term = self::validateTerm( (string) $raw_term );
			if ( null === $term ) {
				$refused[] = array( 'path' => 'glossary.keep.' . (string) $raw_term, 'code' => 'invalid_value', 'message' => __( 'Invalid glossary term.', 'zero-lingua' ) );
				continue;
			}
			if ( ! is_bool( $val ) && null !== $val ) {
				$refused[] = array( 'path' => "glossary.keep.{$term}", 'code' => 'invalid_value', 'message' => __( 'Keep entries must be true, false, or null.', 'zero-lingua' ) );
				continue;
			}
			$existed = ! empty( $keep[ $term ] );
			if ( true === $val ) {
				if ( ! $existed ) {
					$keep[ $term ]         = true;
					$touched_keep[ $term ] = true;
					$changed[]             = array( 'path' => "glossary.keep.{$term}", 'from' => null, 'to' => true );
					$prev_keep[ $term ]    = null;
				}
			} elseif ( $existed ) {
				unset( $keep[ $term ] );
				$touched_keep[ $term ] = true;
				++$deletes;
				$changed[]          = array( 'path' => "glossary.keep.{$term}", 'from' => true, 'to' => null );
				$prev_keep[ $term ] = true;
			}
		}
	}

	/**
	 * Validate and apply the `terms` section of a glossary patch.
	 *
	 * @param mixed                                                     $entries
	 * @param array<string,array<string,string>>                        $before_terms
	 * @param array<string,array<string,string>>                        $terms
	 * @param list<string>                                              $valid_langs
	 * @param list<array{path:string,from:mixed,to:mixed}>              $changed
	 * @param array<string,array<string,string|null>|null>              $prev_terms
	 * @param array<string,true>                                        $touched_terms
	 * @param list<array{path:string,code:string,message:string}>       $refused
	 */
	private static function patchTerms( mixed $entries, array $before_terms, array &$terms, array $valid_langs, array &$changed, array &$prev_terms, array &$touched_terms, array &$refused, int &$deletes ): void {
		if ( ! is_array( $entries ) ) {
			$refused[] = array( 'path' => 'glossary.terms', 'code' => 'invalid_value', 'message' => __( 'Glossary terms must be an object.', 'zero-lingua' ) );
			return;
		}
		foreach ( $entries as $raw_term => $pairs_patch ) {
			$term = self::validateTerm( (string) $raw_term );
			if ( null === $term ) {
				$refused[] = array( 'path' => 'glossary.terms.' . (string) $raw_term, 'code' => 'invalid_value', 'message' => __( 'Invalid glossary term.', 'zero-lingua' ) );
				continue;
			}
			if ( null === $pairs_patch ) {
				if ( isset( $terms[ $term ] ) ) {
					$old = $terms[ $term ];
					unset( $terms[ $term ] );
					$touched_terms[ $term ] = true;
					++$deletes;
					$changed[]           = array( 'path' => "glossary.terms.{$term}", 'from' => $old, 'to' => null );
					$prev_terms[ $term ] = $old;
				}
				continue;
			}
			if ( ! is_array( $pairs_patch ) ) {
				$refused[] = array( 'path' => "glossary.terms.{$term}", 'code' => 'invalid_value', 'message' => __( 'Term patch must be a language map or null.', 'zero-lingua' ) );
				continue;
			}
			$existed_before = isset( $before_terms[ $term ] );
			foreach ( $pairs_patch as $raw_lang => $val ) {
				$lang = trim( (string) $raw_lang );
				if ( 1 !== preg_match( '/^[a-z0-9_\-]+$/i', $lang ) ) {
					$refused[] = array( 'path' => "glossary.terms.{$term}.{$lang}", 'code' => 'invalid_value', 'message' => __( 'Invalid language code.', 'zero-lingua' ) );
					continue;
				}
				if ( ! in_array( $lang, $valid_langs, true ) ) {
					$refused[] = array( 'path' => "glossary.terms.{$term}.{$lang}", 'code' => 'unknown_language', 'message' => __( 'Unknown or disabled target language.', 'zero-lingua' ) );
					continue;
				}
				$current      = $terms[ $term ] ?? array();
				$existing_key = self::findLangKey( $current, $lang );
				if ( null === $val ) {
					if ( null !== $existing_key ) {
						$old_val = $current[ $existing_key ];
						unset( $terms[ $term ][ $existing_key ] );
						if ( array() === $terms[ $term ] ) {
							unset( $terms[ $term ] );
						}
						$touched_terms[ $term ] = true;
						++$deletes;
						$changed[] = array( 'path' => "glossary.terms.{$term}.{$lang}", 'from' => $old_val, 'to' => null );
						if ( $existed_before ) {
							$prev_terms[ $term ][ $lang ] = $old_val;
						}
					}
					continue;
				}
				$clean_val = self::validateValue( $val );
				if ( null === $clean_val ) {
					$refused[] = array( 'path' => "glossary.terms.{$term}.{$lang}", 'code' => 'invalid_value', 'message' => __( 'Invalid glossary translation value.', 'zero-lingua' ) );
					continue;
				}
				$old_val = null !== $existing_key ? $current[ $existing_key ] : null;
				if ( $old_val === $clean_val && $existing_key === $lang ) {
					continue;
				}
				if ( null !== $existing_key && $existing_key !== $lang ) {
					unset( $terms[ $term ][ $existing_key ] );
				}
				$terms[ $term ][ $lang ] = $clean_val;
				$touched_terms[ $term ]  = true;
				$changed[]               = array( 'path' => "glossary.terms.{$term}.{$lang}", 'from' => $old_val, 'to' => $clean_val );
				if ( $existed_before ) {
					$prev_terms[ $term ][ $lang ] = $old_val;
				} else {
					$prev_terms[ $term ] = null;
				}
			}
		}
	}

	/** Validate and normalize a glossary term; returns null when invalid. */
	private static function validateTerm( string $raw ): ?string {
		if ( 1 === preg_match( '/[\r\n]/', $raw ) || str_contains( $raw, '=>' ) ) {
			return null;
		}
		$term = trim( (string) preg_replace( '/\s+/', ' ', $raw ) );
		return '' !== $term && mb_strlen( $term ) <= self::MAX_TERM_LEN ? $term : null;
	}

	/** Validate and normalize a glossary translation value; returns null when invalid. */
	private static function validateValue( mixed $raw ): ?string {
		if ( ! is_string( $raw ) || 1 === preg_match( '/[\r\n]/', $raw ) || str_contains( $raw, ';' ) ) {
			return null;
		}
		$value = trim( (string) preg_replace( '/\s+/', ' ', $raw ) );
		return '' !== $value && mb_strlen( $value ) <= self::MAX_VALUE_LEN ? $value : null;
	}

	/**
	 * Find an existing language key in a term's pairs map (exact match first, then case-insensitive).
	 *
	 * @param array<string,string> $pairs
	 */
	private static function findLangKey( array $pairs, string $lang ): ?string {
		if ( array_key_exists( $lang, $pairs ) ) {
			return $lang;
		}
		foreach ( array_keys( $pairs ) as $key ) {
			if ( 0 === strcasecmp( (string) $key, $lang ) ) {
				return (string) $key;
			}
		}
		return null;
	}

	/**
	 * Update only touched lines in the raw glossary text, preserving untouched lines, ordering and notes.
	 *
	 * @param array{keep:array<string,bool>,terms:array<string,array<string,string>>} $state
	 * @param array<string,true>                                                      $touched_keep
	 * @param array<string,true>                                                      $touched_terms
	 */
	private static function applyToLines( string $before_raw, array $state, array $touched_keep, array $touched_terms ): string {
		$lines        = '' === trim( $before_raw ) ? array() : ( preg_split( '/\r\n|\r|\n/', $before_raw ) ?: array() );
		$out          = array();
		$done_keep    = array();
		$done_terms   = array();
		foreach ( $lines as $raw_line ) {
			$trimmed = trim( $raw_line );
			if ( '' === $trimmed ) {
				$out[] = $raw_line;
				continue;
			}
			$parsed = self::parse( $trimmed );
			if ( null === $parsed ) {
				if ( isset( $touched_keep[ $trimmed ] ) ) {
					if ( ! empty( $state['keep'][ $trimmed ] ) && ! isset( $done_keep[ $trimmed ] ) ) {
						$out[]                 = $trimmed;
						$done_keep[ $trimmed ] = true;
					}
					continue;
				}
				$out[] = $raw_line;
				continue;
			}
			$term = $parsed['term'];
			if ( '' === $term || array() === $parsed['pairs'] || ! isset( $touched_terms[ $term ] ) ) {
				$out[] = $raw_line;
				continue;
			}
			if ( ! empty( $state['terms'][ $term ] ) && ! isset( $done_terms[ $term ] ) ) {
				$out[]               = self::formatPairsLine( $term, $state['terms'][ $term ] );
				$done_terms[ $term ] = true;
			}
		}
		foreach ( $touched_keep as $term => $_ ) {
			if ( ! empty( $state['keep'][ $term ] ) && ! isset( $done_keep[ $term ] ) ) {
				$out[] = (string) $term;
			}
		}
		foreach ( $touched_terms as $term => $_ ) {
			if ( ! empty( $state['terms'][ $term ] ) && ! isset( $done_terms[ $term ] ) ) {
				$out[] = self::formatPairsLine( (string) $term, $state['terms'][ $term ] );
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * Format one term => pairs line in canonical order.
	 *
	 * @param array<string,string> $pairs
	 */
	private static function formatPairsLine( string $term, array $pairs ): string {
		$formatted = array();
		foreach ( $pairs as $lang => $value ) {
			$formatted[ strtolower( (string) $lang ) ] = array(
				'lang'  => (string) $lang,
				'value' => $value,
			);
		}
		return self::serialize( $term, $formatted );
	}

	/**
	 * One line, read: null for a verbatim (do-not-translate) term, else the source
	 * term and its language pairs keyed by lowercased code (the spelling the author
	 * used survives in `lang`, so a merge writes back what was written).
	 *
	 * @return array{term:string,pairs:array<string,array{lang:string,value:string}>}|null
	 */
	private static function parse( string $line ): ?array {
		if ( ! str_contains( $line, '=>' ) ) {
			return null;
		}
		[ $term, $rest ] = array_map( 'trim', explode( '=>', $line, 2 ) );
		$pairs           = array();
		foreach ( explode( ';', $rest ) as $pair ) {
			if ( preg_match( '/^\s*([a-z0-9_\-]+)\s*:\s*(.+)$/i', $pair, $m ) ) {
				$pairs[ strtolower( $m[1] ) ] = array(
					'lang'  => $m[1],
					'value' => trim( $m[2] ),
				);
			}
		}
		return array(
			'term'  => $term,
			'pairs' => $pairs,
		);
	}

	/** @param array<string,array{lang:string,value:string}> $pairs */
	private static function serialize( string $term, array $pairs ): string {
		$out = array();
		foreach ( $pairs as $pair ) {
			$out[] = $pair['lang'] . ': ' . $pair['value'];
		}
		return $term . ' => ' . implode( '; ', $out );
	}

	/**
	 * @return string[] non-empty trimmed lines
	 */
	private function lines(): array {
		$raw = $this->raw();
		if ( function_exists( 'is_multisite' ) && is_multisite() && class_exists( \ZeroLingua\Multisite\Network::class ) ) {
			$raw = \ZeroLingua\Multisite\Network::inheritedGlossary( $raw );
		}
		return self::split( $raw );
	}

	/** @return string[] non-empty trimmed lines of any glossary text */
	private static function split( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * A translation is glossary-OK when every preferred term in the source has a target form in it. Word-aware
	 * (termPresent): regular suffixes pass (casa↔casas), a term inside another word does not ("art" in "start").
	 *
	 * @param array<string,string[]> $preferred source term => acceptable target forms
	 */
	public static function glossaryOk( string $source, string $translated, array $preferred ): bool {
		foreach ( $preferred as $term => $forms ) {
			// An INT key when the term spells an integer (see AiClient::glossaryFragment),
			// and termPresent() takes a string.
			$term = (string) $term;
			if ( '' === $term || ! self::termPresent( $source, $term ) ) {
				continue;
			}
			$forms = array_filter( (array) $forms, static fn( $f ): bool => '' !== $f );
			if ( empty( $forms ) ) {
				continue;
			}
			// Pass if ANY listed form is present (multi-form entries cover stem-changing
			// inflection like Haus | Häuser); a single form is just a one-item list.
			$present = false;
			foreach ( $forms as $f ) {
				if ( self::termPresent( $translated, $f ) ) {
					$present = true;
					break;
				}
			}
			if ( ! $present ) {
				return false;
			}
		}
		return true;
	}

	/** Is $needle present in $haystack as a word, tolerating regular (suffixal) inflection? */
	private static function termPresent( string $haystack, string $needle ): bool {
		return '' === trim( $needle ) || array() !== self::termWords( $haystack, $needle );
	}

	/**
	 * The words of $haystack that $needle matches, by termPresent's rule, as written
	 * there — so a surface can point at them without a second matcher of its own.
	 *
	 * @return string[]
	 */
	private static function termWords( string $haystack, string $needle ): array {
		$needle = trim( $needle );
		if ( '' === $needle ) {
			return array();
		}
		// Multi-word / punctuated term → boundary-anchored substring.
		if ( preg_match( '/\s/u', $needle ) ) {
			preg_match_all( '/(?<![\p{L}\p{N}])' . preg_quote( $needle, '/' ) . '/iu', $haystack, $m );
			return array_values( array_unique( $m[0] ) );
		}
		// Single word → compare against each word, allowing either side an
		// inflectional suffix (paver↔pavers), so correct plurals are not flagged.
		$n   = mb_strtolower( $needle );
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', $haystack, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $word ) {
			$w = mb_strtolower( $word );
			if ( $w === $n || ( min( mb_strlen( $w ), mb_strlen( $n ) ) >= 4 && ( str_starts_with( $w, $n ) || str_starts_with( $n, $w ) ) ) ) {
				$out[ $word ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Each row of a payload with the glossary entries its source holds (the bar's card marks them): kept-verbatim
	 * terms and this language's preferred translations, by the validator's own rule, with the words they matched.
	 *
	 * @param array<int,array<string,mixed>> $strings
	 * @return array<int,array<string,mixed>>
	 */
	public function withHits( array $strings, string $lang ): array {
		$keep = '' !== $lang ? $this->doNotTranslate() : array();
		$pref = '' !== $lang ? $this->preferred( $lang ) : array();
		if ( array() === $keep && array() === $pref ) {
			return $strings;
		}
		foreach ( $strings as $i => $row ) {
			$src  = isset( $row['source'] ) && is_scalar( $row['source'] ) ? (string) $row['source'] : '';
			$text = wp_strip_all_tags( $src );
			$hits = array();
			foreach ( $keep as $term ) {
				$words = self::termWords( $text, $term );
				if ( array() !== $words ) {
					$hits[] = array( 'term' => $term, 'keep' => true, 'words' => $words );
				}
			}
			foreach ( $pref as $term => $forms ) {
				$words = self::termWords( $text, (string) $term );
				if ( array() !== $words ) {
					$hits[] = array( 'term' => (string) $term, 'translation' => implode( ' | ', $forms ), 'words' => $words );
				}
			}
			if ( array() !== $hits ) {
				$strings[ $i ]['glossary'] = $hits;
			}
		}
		return $strings;
	}
}

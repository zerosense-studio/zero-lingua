<?php
/**
 * Portable agency style & memory pack (`.zl-pack.json`): schema-versioned export and import
 * of Brand Profile (`context`, `formality`, per-language `tones`), structured glossary, and
 * human-approved site-global translations, using only `TranslationMemory` public methods.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\IO;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\TranslationWrite;

final class StylePack {

	public const VERSION                 = 1;
	public const MAX_SHARED_TRANSLATIONS = 5000;

	private AiSettings $ai_settings;
	private Registry $registry;
	private Glossary $glossary;
	private TranslationMemory $tm;
	private Hasher $hasher;

	public function __construct(
		?AiSettings $ai_settings = null,
		?Registry $registry = null,
		?Glossary $glossary = null,
		?TranslationMemory $tm = null,
		?Hasher $hasher = null
	) {
		$this->ai_settings = $ai_settings ?? new AiSettings();
		$this->registry    = $registry ?? new Registry();
		$this->glossary    = $glossary ?? new Glossary();
		$this->tm          = $tm ?? new TranslationMemory();
		$this->hasher      = $hasher ?? new Hasher();
	}

	/**
	 * Build a portable `.zl-pack.json` array.
	 *
	 * @param array{includeShared?:bool,include_shared?:bool} $opts
	 * @return array<string,mixed>
	 */
	public function export( array $opts = array() ): array {
		$include_shared = (bool) ( $opts['includeShared'] ?? ( $opts['include_shared'] ?? true ) );
		return array(
			'version'            => self::VERSION,
			'exportedAt'         => gmdate( 'c' ),
			'brandProfile'       => array(
				'context'   => $this->ai_settings->context(),
				'formality' => $this->ai_settings->formality(),
				'tones'     => $this->exportTones(),
			),
			'glossary'           => Glossary::structured( $this->glossary->raw() ),
			'sharedTranslations' => $include_shared ? $this->exportSharedTranslations() : array(),
		);
	}

	/**
	 * Validate, preview (`$dry_run`), or apply a `.zl-pack.json` payload.
	 *
	 * @param array<string,mixed> $pack
	 * @return array<string,mixed>
	 */
	public function import( array $pack, bool $dry_run = false, bool $overwrite = false ): array {
		if ( ! isset( $pack['version'] ) || ! is_int( $pack['version'] ) || self::VERSION !== $pack['version'] ) {
			return self::fail( 'unsupported_version', __( 'Unsupported style pack version.', 'zero-lingua' ) );
		}

		$brief = $this->planBrandProfile( $pack['brandProfile'] ?? array(), $overwrite );
		if ( ! $brief['ok'] ) {
			return $brief;
		}

		$gloss = $this->planGlossary( $pack['glossary'] ?? array(), $overwrite );
		if ( ! $gloss['ok'] ) {
			return $gloss;
		}

		$shared = $this->planSharedTranslations( $pack['sharedTranslations'] ?? array(), $overwrite );
		if ( ! $shared['ok'] ) {
			return $shared;
		}

		if ( ! $dry_run ) {
			$this->applyBrandProfile( $brief );
			if ( $gloss['changed'] > 0 ) {
				$this->glossary->save( $gloss['mergedRaw'] );
			}
			$this->applySharedTranslations( $shared['writes'] );
		}

		$counts = array(
			'contextChanged'       => $brief['contextChanged'] ? 1 : 0,
			'formalityChanged'     => $brief['formalityChanged'] ? 1 : 0,
			'tonesChanged'         => count( $brief['tonePatches'] ),
			'tonesSkipped'         => $brief['tonesSkipped'],
			'briefChanged'         => ( $brief['contextChanged'] ? 1 : 0 ) + ( $brief['formalityChanged'] ? 1 : 0 ) + count( $brief['tonePatches'] ),
			'glossaryChanged'      => $gloss['changed'],
			'translationsImported' => count( $shared['writes'] ),
			'translationsSkipped'  => $shared['skipped'],
			'translationsRefused'  => $shared['refused'],
		);

		return array(
			'ok'        => true,
			'dryRun'    => $dry_run,
			'overwrite' => $overwrite,
			'counts'    => $counts,
			'error'     => '',
		);
	}

	/** @return array<string,array{formality?:string,tone?:string}> */
	private function exportTones(): array {
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		$out         = array();
		foreach ( $this->registry->all() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( '' === $code || $code === $default || ! empty( $lang['default'] ) ) {
				continue;
			}
			$entry = array();
			if ( '' !== Registry::formalityOf( $lang ) ) {
				$entry['formality'] = Registry::formalityOf( $lang );
			}
			if ( '' !== Registry::toneOf( $lang ) ) {
				$entry['tone'] = Registry::toneOf( $lang );
			}
			if ( array() !== $entry ) {
				$out[ $code ] = $entry;
			}
		}
		ksort( $out );
		return $out;
	}

	/** @return list<array{hash:string,source:string,translations:array<string,string>}> */
	private function exportSharedTranslations(): array {
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		$by_lang  = $this->tm->rows()->allTranslationsByLang();
		$meta     = $this->tm->rows()->allTranslationMetaByLang();
		$by_hash  = array();
		foreach ( $this->tm->sources()->allStrings() as $row ) {
			if ( empty( $row['is_global'] ) || Producer::VISITOR === (int) ( $row['producers'] ?? 0 ) ) {
				continue;
			}
			$hash   = (string) ( $row['hash'] ?? '' );
			$source = (string) ( $row['source_text'] ?? '' );
			if ( '' === $hash || '' === trim( $source ) || ( str_contains( $source, '://' ) && HomeUrl::owns( $source ) ) ) {
				continue;
			}
			$translations = array();
			foreach ( $by_lang as $lang => $map ) {
				$lang = (string) $lang;
				$text = $map[ $hash ] ?? null;
				if ( $lang === $default || ! TranslationMemory::isTranslatedText( $text ) ) {
					continue;
				}
				if ( TranslationMemory::REVIEW_APPROVED === ( $meta[ $lang ][ $hash ]['review'] ?? '' ) ) {
					$translations[ $lang ] = (string) $text;
				}
			}
			if ( array() !== $translations ) {
				ksort( $translations );
				$by_hash[ $hash ] = array(
					'hash'         => $hash,
					'source'       => $source,
					'translations' => $translations,
				);
			}
		}
		ksort( $by_hash );
		return array_values( $by_hash );
	}

	/**
	 * @param mixed $raw
	 * @return array{ok:false,error:string,message:string}|array{ok:true,nextContext:?string,contextChanged:bool,nextFormality:?string,formalityChanged:bool,tonePatches:array<string,array{formality?:string,tone?:string}>,tonesSkipped:int}
	 */
	private function planBrandProfile( $raw, bool $overwrite ): array {
		if ( ! is_array( $raw ) ) {
			return self::fail( 'invalid_brand_profile', __( 'Brand profile must be an object.', 'zero-lingua' ) );
		}
		foreach ( array_keys( $raw ) as $key ) {
			if ( ! in_array( (string) $key, array( 'context', 'formality', 'tones' ), true ) ) {
				return self::fail( 'invalid_brand_profile', __( 'Brand profile contains an unknown field.', 'zero-lingua' ) );
			}
		}

		$next_context   = null;
		$context_change = false;
		if ( array_key_exists( 'context', $raw ) ) {
			if ( ! is_string( $raw['context'] ) ) {
				return self::fail( 'invalid_context', __( 'Site context must be a string.', 'zero-lingua' ) );
			}
			$err = AiSettings::validateContext( $raw['context'] );
			if ( null !== $err ) {
				return self::fail( 'invalid_context', $err );
			}
			$clean = trim( $raw['context'] );
			$cur   = $this->ai_settings->context();
			if ( '' !== $clean && $clean !== $cur && ( $overwrite || '' === $cur ) ) {
				$next_context   = $clean;
				$context_change = true;
			}
		}

		$next_formality   = null;
		$formality_change = false;
		if ( array_key_exists( 'formality', $raw ) ) {
			if ( ! is_string( $raw['formality'] ) || ! in_array( $raw['formality'], Registry::FORMALITIES, true ) ) {
				return self::fail( 'invalid_formality', __( 'Formality must be empty, formal, or informal.', 'zero-lingua' ) );
			}
			$cur = $this->ai_settings->formality();
			if ( '' !== $raw['formality'] && $raw['formality'] !== $cur && ( $overwrite || '' === $cur ) ) {
				$next_formality   = $raw['formality'];
				$formality_change = true;
			}
		}

		$tones_raw = $raw['tones'] ?? array();
		if ( ! is_array( $tones_raw ) ) {
			return self::fail( 'invalid_tones', __( 'Language tones must be an object.', 'zero-lingua' ) );
		}
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		$patches     = array();
		$tones_skip  = 0;
		foreach ( $tones_raw as $raw_code => $spec ) {
			$code = Registry::sanitizeCode( (string) $raw_code );
			if ( '' === $code || $code !== (string) $raw_code ) {
				return self::fail( 'invalid_tones', __( 'Invalid language code in tones.', 'zero-lingua' ) );
			}
			$item = is_string( $spec ) ? array( 'tone' => $spec ) : $spec;
			if ( ! is_array( $item ) ) {
				return self::fail( 'invalid_tones', __( 'Each language tone entry must be an object or string.', 'zero-lingua' ) );
			}
			$err = self::validateToneSpec( $item );
			if ( null !== $err ) {
				return self::fail( 'invalid_tones', $err );
			}
			$lang_row = $this->registry->get( $code );
			if ( null === $lang_row || $code === $default ) {
				++$tones_skip;
				continue;
			}
			$patch = array();
			if ( isset( $item['formality'] ) && is_string( $item['formality'] ) && '' !== $item['formality'] ) {
				$cur_f = Registry::formalityOf( $lang_row );
				if ( $item['formality'] !== $cur_f && ( $overwrite || '' === $cur_f ) ) {
					$patch['formality'] = $item['formality'];
				}
			}
			if ( isset( $item['tone'] ) && is_string( $item['tone'] ) && '' !== trim( $item['tone'] ) ) {
				$clean_t = Registry::sanitizeTone( $item['tone'] );
				$cur_t   = Registry::toneOf( $lang_row );
				if ( '' !== $clean_t && $clean_t !== $cur_t && ( $overwrite || '' === $cur_t ) ) {
					$patch['tone'] = $clean_t;
				}
			}
			if ( array() !== $patch ) {
				$patches[ $code ] = $patch;
			}
		}

		return array(
			'ok'               => true,
			'nextContext'      => $next_context,
			'contextChanged'   => $context_change,
			'nextFormality'    => $next_formality,
			'formalityChanged' => $formality_change,
			'tonePatches'      => $patches,
			'tonesSkipped'     => $tones_skip,
		);
	}

	/** @param array<string,mixed> $item */
	private static function validateToneSpec( array $item ): ?string {
		foreach ( array_keys( $item ) as $field ) {
			if ( ! in_array( (string) $field, array( 'formality', 'tone' ), true ) ) {
				return __( 'Language tone entries only accept formality and tone.', 'zero-lingua' );
			}
		}
		if ( array_key_exists( 'formality', $item ) && ( ! is_string( $item['formality'] ) || ! in_array( $item['formality'], Registry::FORMALITIES, true ) ) ) {
			return __( 'Formality must be empty, formal, or informal.', 'zero-lingua' );
		}
		if ( array_key_exists( 'tone', $item ) ) {
			if ( ! is_string( $item['tone'] ) ) {
				return __( 'Language tone must be a string.', 'zero-lingua' );
			}
			if ( 1 === preg_match( '/<\/?[a-z][^>]*>/i', $item['tone'] ) || 1 === preg_match( '/[\r\n]/', $item['tone'] ) ) {
				return __( 'Language tone must be a single plain-text line.', 'zero-lingua' );
			}
			if ( mb_strlen( $item['tone'] ) > Registry::TONE_MAX ) {
				/* translators: %d: maximum character length for language tone */
				return sprintf( __( 'Language tone cannot exceed %d characters.', 'zero-lingua' ), Registry::TONE_MAX );
			}
		}
		return null;
	}

	/**
	 * @param mixed $raw
	 * @return array{ok:false,error:string,message:string}|array{ok:true,changed:int,mergedRaw:string}
	 */
	private function planGlossary( $raw, bool $overwrite ): array {
		if ( is_string( $raw ) ) {
			if ( strlen( $raw ) > Glossary::MAX_RAW_BYTES ) {
				return self::fail( 'glossary_too_large', __( 'Glossary exceeds maximum size.', 'zero-lingua' ) );
			}
			$raw = Glossary::structured( $raw );
		}
		if ( ! is_array( $raw ) ) {
			return self::fail( 'invalid_glossary', __( 'Glossary must be a structured object.', 'zero-lingua' ) );
		}
		foreach ( array_keys( $raw ) as $sec ) {
			if ( ! in_array( (string) $sec, array( 'keep', 'terms' ), true ) ) {
				return self::fail( 'invalid_glossary', __( 'Glossary only accepts keep and terms.', 'zero-lingua' ) );
			}
		}

		$current = Glossary::structured( $this->glossary->raw() );
		$keep    = $current['keep'];
		$terms   = $current['terms'];
		$changed = 0;

		$in_keep = $raw['keep'] ?? array();
		if ( ! is_array( $in_keep ) || ( array() !== $in_keep && array_is_list( $in_keep ) ) ) {
			return self::fail( 'invalid_glossary', __( 'Glossary keep list must be an object.', 'zero-lingua' ) );
		}
		foreach ( $in_keep as $term => $flag ) {
			if ( ! $flag ) {
				continue;
			}
			$clean = trim( (string) $term );
			if ( '' === $clean || mb_strlen( $clean ) > Glossary::MAX_TERM_LEN || str_contains( $clean, '=>' ) || 1 === preg_match( '/[\r\n]/', $clean ) ) {
				return self::fail( 'invalid_glossary_term', __( 'Invalid glossary keep term.', 'zero-lingua' ) );
			}
			if ( ! isset( $keep[ $clean ] ) ) {
				$keep[ $clean ] = true;
				++$changed;
			}
		}

		$in_terms = $raw['terms'] ?? array();
		if ( ! is_array( $in_terms ) || ( array() !== $in_terms && array_is_list( $in_terms ) ) ) {
			return self::fail( 'invalid_glossary', __( 'Glossary terms map must be an object.', 'zero-lingua' ) );
		}
		foreach ( $in_terms as $term => $pairs ) {
			$clean_term = trim( (string) $term );
			if ( '' === $clean_term || mb_strlen( $clean_term ) > Glossary::MAX_TERM_LEN || str_contains( $clean_term, '=>' ) || 1 === preg_match( '/[\r\n]/', $clean_term ) || ! is_array( $pairs ) || ( array() !== $pairs && array_is_list( $pairs ) ) ) {
				return self::fail( 'invalid_glossary_term', __( 'Invalid glossary preferred term.', 'zero-lingua' ) );
			}
			foreach ( $pairs as $lang => $val ) {
				$clean_lang = trim( (string) $lang );
				if ( ! is_string( $val ) || 1 !== preg_match( '/^[a-z0-9_\-]+$/i', $clean_lang ) ) {
					return self::fail( 'invalid_glossary_value', __( 'Invalid glossary translation entry.', 'zero-lingua' ) );
				}
				$clean_val = trim( $val );
				if ( '' === $clean_val || mb_strlen( $clean_val ) > Glossary::MAX_VALUE_LEN || str_contains( $clean_val, ';' ) || 1 === preg_match( '/[\r\n]/', $clean_val ) ) {
					return self::fail( 'invalid_glossary_value', __( 'Invalid glossary translation value.', 'zero-lingua' ) );
				}
				$existing = $terms[ $clean_term ][ $clean_lang ] ?? null;
				if ( null === $existing || ( $overwrite && $existing !== $clean_val ) ) {
					$terms[ $clean_term ][ $clean_lang ] = $clean_val;
					++$changed;
				}
			}
		}

		$merged_raw = self::serializeGlossary( $keep, $terms );
		if ( strlen( $merged_raw ) > Glossary::MAX_RAW_BYTES ) {
			return self::fail( 'glossary_too_large', __( 'Merged glossary exceeds the maximum size.', 'zero-lingua' ) );
		}

		return array(
			'ok'        => true,
			'changed'   => $changed,
			'mergedRaw' => $merged_raw,
		);
	}

	/**
	 * @param array<string,bool>                 $keep
	 * @param array<string,array<string,string>> $terms
	 */
	private static function serializeGlossary( array $keep, array $terms ): string {
		$lines = array_keys( array_filter( $keep ) );
		foreach ( $terms as $term => $pairs ) {
			if ( array() === $pairs ) {
				continue;
			}
			$parts = array();
			foreach ( $pairs as $lang => $val ) {
				$parts[] = $lang . ': ' . $val;
			}
			$lines[] = $term . ' => ' . implode( '; ', $parts );
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param mixed $raw
	 * @return array{ok:false,error:string,message:string}|array{ok:true,writes:list<array{hash:string,skeleton:string,lang:string,text:string,source_exists?:bool}>,skipped:int,refused:int}
	 */
	private function planSharedTranslations( $raw, bool $overwrite ): array {
		if ( ! is_array( $raw ) ) {
			return self::fail( 'invalid_translations', __( 'Shared translations must be a list.', 'zero-lingua' ) );
		}
		if ( count( $raw ) > self::MAX_SHARED_TRANSLATIONS ) {
			return self::fail( 'too_many_translations', __( 'Style pack exceeds maximum size.', 'zero-lingua' ) );
		}
		$raw_default      = $this->registry->default()['code'] ?? '';
		$default          = is_scalar( $raw_default ) ? (string) $raw_default : '';
		$existing_text    = $this->tm->rows()->allTranslationsByLang();
		$existing_meta    = $this->tm->rows()->allTranslationMetaByLang();
		$existing_sources = array();
		foreach ( $this->tm->sources()->allStrings() as $srow ) {
			$sh = (string) ( $srow['hash'] ?? '' );
			if ( '' !== $sh ) {
				$existing_sources[ $sh ] = (string) ( $srow['source_text'] ?? '' );
			}
		}
		$writes  = array();
		$skipped = 0;
		$refused = 0;

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['source'] ?? null ) || ! is_array( $item['translations'] ?? null ) ) {
				return self::fail( 'invalid_translations', __( 'Each shared translation item requires source and translations.', 'zero-lingua' ) );
			}
			$source = trim( $item['source'] );
			if ( '' === $source ) {
				continue;
			}
			$skeleton         = str_contains( $source, "\u{27E6}" ) ? $source : $this->hasher->skeleton( $source )[0];
			$hash             = $this->hasher->hash( $skeleton );
			$effective_source = $existing_sources[ $hash ] ?? $skeleton;

			foreach ( $item['translations'] as $raw_lang => $text ) {
				$lang = Registry::sanitizeCode( (string) $raw_lang );
				if ( ! is_string( $text ) ) {
					return self::fail( 'invalid_translations', __( 'Translation values must be strings.', 'zero-lingua' ) );
				}
				if ( '' === $lang || $lang === $default || ! $this->registry->isKnown( $lang ) ) {
					++$skipped;
					continue;
				}
				$text_skel = str_contains( $text, "\u{27E6}" )
					? $text
					: $this->hasher->skeleton( $text, array( TranslationWrite::class, 'literal' ) )[0];
				if ( ! TranslationMemory::isTranslatedText( $text_skel ) || ! TranslationWrite::markupKept( $text_skel ) || null !== TranslationWrite::guardText( TranslationWrite::verdicts( $effective_source, $text_skel, true ) ) ) {
					++$refused;
					continue;
				}
				$cur_meta = $existing_meta[ $lang ][ $hash ] ?? array();
				$cur_text = $existing_text[ $lang ][ $hash ] ?? null;
				if ( ! empty( $cur_meta['locked'] ) ) {
					++$skipped;
					continue;
				}
				$has_cur = TranslationMemory::isTranslatedText( $cur_text );
				if ( $has_cur && ( ! $overwrite || ( $cur_text === $text_skel && TranslationMemory::REVIEW_APPROVED === ( $cur_meta['review'] ?? '' ) ) ) ) {
					++$skipped;
					continue;
				}
				$writes[ $hash . '|' . $lang ] = array(
					'hash'          => $hash,
					'skeleton'      => $skeleton,
					'lang'          => $lang,
					'text'          => $text_skel,
					'source_exists' => isset( $existing_sources[ $hash ] ),
				);
			}
		}

		return array(
			'ok'      => true,
			'writes'  => array_values( $writes ),
			'skipped' => $skipped,
			'refused' => $refused,
		);
	}

	/** @param array{ok:true,nextContext:?string,contextChanged:bool,nextFormality:?string,formalityChanged:bool,tonePatches:array<string,array{formality?:string,tone?:string}>,tonesSkipped:int} $brief */
	private function applyBrandProfile( array $brief ): void {
		$ai_patch = array();
		if ( null !== $brief['nextContext'] ) {
			$ai_patch['context'] = $brief['nextContext'];
		}
		if ( null !== $brief['nextFormality'] ) {
			$ai_patch['formality'] = $brief['nextFormality'];
		}
		if ( array() !== $ai_patch ) {
			$this->ai_settings->save( $ai_patch );
		}
		if ( array() !== $brief['tonePatches'] ) {
			$this->registry->patchBriefs( $brief['tonePatches'] );
		}
	}

	/** @param list<array{hash:string,skeleton:string,lang:string,text:string,source_exists?:bool}> $writes */
	private function applySharedTranslations( array $writes ): void {
		$existing_sources = array();
		foreach ( $this->tm->sources()->allStrings() as $srow ) {
			$sh = (string) ( $srow['hash'] ?? '' );
			if ( '' !== $sh ) {
				$existing_sources[ $sh ] = true;
			}
		}
		$seen = array();
		foreach ( $writes as $w ) {
			if ( empty( $w['source_exists'] ) && ! isset( $existing_sources[ $w['hash'] ] ) && ! isset( $seen[ $w['hash'] ] ) ) {
				$seen[ $w['hash'] ] = true;
				$this->tm->sources()->upsertSource( $w['hash'], $w['skeleton'], true, Producer::IMPORT );
			}
			$this->tm->writer()->setTranslation(
				$w['hash'],
				$w['lang'],
				$w['text'],
				TranslationMemory::ORIGIN_IMPORT,
				TranslationMemory::REVIEW_APPROVED,
				null,
				null,
				TranslationMemory::WRITE_IF_UNLOCKED
			);
		}
	}

	/** @return array{ok:false,error:string,message:string} */
	private static function fail( string $code, string $message ): array {
		return array(
			'ok'      => false,
			'error'   => $code,
			'message' => $message,
		);
	}
}

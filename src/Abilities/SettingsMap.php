<?php
/**
 * get_settings / update_settings (DECISIONS L27841): every Settings::snapshot() leaf and every
 * SiteOptions key says here what an agent may do with it: 'rw' write, 'r' read (administrators),
 * 'never' neither. tests/drift-check.php fails on one left out, so no setting is born without its
 * MCP policy. Lazy: only the /mcp/settings routes load it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Abilities;

use ZeroLingua\Admin\Settings;
use ZeroLingua\Admin\SettingsTabs;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TranslationMemory;

final class SettingsMap {

	/** Path => policy. The longest matching prefix decides; `*` is any language row. */
	public const MAP = array(
		'languages.*.code'        => 'r',
		'languages.*.name'        => 'r',
		'languages.*.flag'        => 'r',
		'languages.*.locale'      => 'r',
		'languages.*.region'      => 'r',
		'languages.*.prefix'      => 'r',
		'languages.*.enabled'     => 'r',
		'languages.*.default'     => 'r',
		'languages.*.live'        => 'r',
		'languages.*.pack'        => 'r',
		'languages.*.formality'   => 'rw',
		'languages.*.tone'        => 'rw',
		'languages.*.hreflangs'   => 'r',
		'languages.*.hreflangOwn' => 'r',
		'languages.*.fallback'    => 'r',
		'ai.provider'             => 'r',
		'ai.configured'           => 'r',
		'ai.model'                => 'r',
		'ai.batch'                => 'r',
		'ai.bulk_model'           => 'r',
		'ai.bulk_default'         => 'r',
		'ai.effort'               => 'r',
		'ai.budget'               => 'r',
		'ai.budgets'              => 'r',
		'ai.context'              => 'rw',
		'ai.formality'            => 'rw',
		'ai.auto_approve'         => 'r',
		'ai.auto_approve_types'   => 'r',
		'ai.auto_queue'           => 'r',
		'ai.auto_queue_types'     => 'r',
		'ai.queue_observed'       => 'r',
		'ai.base_url'             => 'never',
		'ai.base_url_pinned'      => 'never',
		'ai.keys'                 => 'never',
		'glossary'                => 'rw',
		'urlBases'                => 'r',
		'langHosts'               => 'r',
		'langCurrencies'          => 'r',
		'defaultPrefixed'         => 'r',
		'xDefault'                => 'r',
		'switcherKeepQuery'       => 'r',
		'browserBar'              => 'r',
		'returnBar'               => 'r',
		'switcher'                => 'r',
		'switcher.css'            => 'never',
		'keepDataOnUninstall'     => 'never',
		'htmlSeam'                => 'r',
		'sitemapUrl'              => 'r',
		'content'                 => 'r',
		'reviewers'               => 'never',
		'privacy'                 => 'never',
		'agents'                  => 'never',
		'license'                 => 'never',
		'option_texts'            => 'never',
	);

	/** Panel chrome derived from other settings or from the site: never a setting of its own. */
	public const UI_DERIVED = array( 'catalog', 'counts', 'languages.*.regions', 'ai.choices', 'wooMultiCurrency', 'switcherCanCode', 'switcherPreviewUrl', 'content.neverFieldChoices', 'content.originalOnlyChoices', 'content.langFieldChoices', 'content.optionTextChoices', 'content.exclusionsDefault', 'content.coreBlocksAuto' );

	/** SiteOptions::DEFAULTS key => the MAP path that shows it (tests/drift-check.php holds them complete). */
	public const OPTIONS = array(
		'ai_batch'          => 'ai.batch',
		'fonts'             => 'privacy.fonts',
		'update_stats'      => 'privacy.updateStats',
		'core_blocks'       => 'content.coreBlocks',
		'visitor_apart'     => 'content.visitorApart',
		'browser_bar'       => 'browserBar',
		'return_bar'        => 'returnBar',
		'abilities_enabled' => 'agents.abilitiesEnabled',
		'mcp_remote'        => 'agents.mcpRemote',
		'seam_exclusions'   => 'content.exclusions',
		'reviewer_types'    => 'reviewers.types',
		'never_fields'      => 'content.neverFields',
		'original_only'     => 'content.originalOnly',
		'option_texts'      => 'option_texts',
		'lang_meta'         => 'content.langFields',
		'lang_meta_types'   => 'content.langFields',
		'foreign_default'   => 'content.foreignDefault',
		'live_answers'      => 'content.liveAnswers',
		'live_texts'        => 'content.liveTexts',
		'switcher'          => 'switcher',
	);

	/** Where a person changes a read-only setting (SettingsTabs ids), by the same longest prefix. */
	private const TABS = array(
		'languages'               => 'languages',
		'languages.*.hreflangs'   => 'urls',
		'languages.*.hreflangOwn' => 'urls',
		'urlBases'                => 'urls',
		'langHosts'               => 'urls',
		'langCurrencies'          => 'urls',
		'defaultPrefixed'         => 'urls',
		'xDefault'                => 'urls',
		'sitemapUrl'              => 'urls',
		'switcherKeepQuery'       => 'urls',
		'switcher'                => 'switcher',
		'browserBar'              => 'switcher',
		'returnBar'               => 'switcher',
		'ai'                      => 'engine',
		'ai.auto_approve'         => 'automation',
		'ai.auto_approve_types'   => 'automation',
		'ai.auto_queue'           => 'automation',
		'ai.auto_queue_types'     => 'automation',
		'ai.queue_observed'       => 'automation',
		'htmlSeam'                => 'automation',
		'content'                 => 'content',
	);

	public const MAX_LEAVES   = 50;
	public const MAX_GLOSSARY = 20;
	public const MAX_DELETES  = 20;
	private const SAMPLE      = 12;

	/** Each 'rw' path and what it takes: get_settings shows it as `writable`. */
	public const WRITABLE = array(
		'ai.context'            => array( 'type' => 'string', 'maxLength' => AiSettings::CONTEXT_MAX ),
		'ai.formality'          => array( 'enum' => Registry::FORMALITIES ),
		'languages.*.formality' => array( 'enum' => Registry::FORMALITIES, 'empty' => 'inherits ai.formality' ),
		'languages.*.tone'      => array( 'type' => 'string', 'maxLength' => Registry::TONE_MAX ),
		'glossary'              => array( 'type' => 'merge-patch', 'null' => 'deletes', 'maxEntries' => self::MAX_GLOSSARY, 'maxDeletes' => self::MAX_DELETES ),
	);

	/** 'rw', 'r', 'never', 'ui' or null (unclassified) for a snapshot or patch path. */
	public static function policy( string $path ): ?string {
		return self::lookup( self::MAP + array_fill_keys( self::UI_DERIVED, 'ui' ), $path );
	}

	/**
	 * What get_settings answers. A translator reads the writing style only; an administrator
	 * every 'r' and 'rw' group (or the `$only` ones), what it may write and what is pinned.
	 *
	 * @param list<string>|null $only
	 * @return array<string,mixed>
	 */
	public static function read( Settings $settings, bool $is_admin, ?array $only = null, bool $sample = false, ?TranslationMemory $tm = null, ?bool $can_update = null ): array {
		$snap     = $settings->snapshot();
		$glossary = Glossary::structured();
		$glossary = array(
			'keep'  => self::obj( (array) ( $glossary['keep'] ?? array() ) ),
			'terms' => self::obj( (array) ( $glossary['terms'] ?? array() ) ),
		);
		if ( ! $is_admin ) {
			$brief = array_flip( array( 'code', 'name', 'default', 'formality', 'tone' ) );
			$ai    = is_array( $snap['ai'] ?? null ) ? $snap['ai'] : array();
			$langs = array();
			foreach ( is_array( $snap['languages'] ?? null ) ? $snap['languages'] : array() as $l ) {
				if ( is_array( $l ) ) {
					$langs[] = array_intersect_key( $l, $brief );
				}
			}
			return array(
				'tier'       => 'translator',
				'can_update' => false,
				'ai'         => array(
					'context'   => is_scalar( $ai['context'] ?? null ) ? (string) $ai['context'] : '',
					'formality' => is_scalar( $ai['formality'] ?? null ) ? (string) $ai['formality'] : '',
				),
				'languages'  => $langs,
				'glossary'   => $glossary,
			);
		}
		$out             = (array) self::visible( $snap, '' );
		$out['glossary'] = $glossary;
		if ( null !== $only ) {
			$out = array_intersect_key( $out, array_flip( $only ) );
		}
		$pinned   = array();
		$seam     = is_array( $snap['htmlSeam'] ?? null ) ? $snap['htmlSeam'] : array();
		$seam_pin = is_scalar( $seam['pinned'] ?? null ) ? (string) $seam['pinned'] : '';
		if ( '' !== $seam_pin ) {
			$pinned['htmlSeam.mode'] = $seam_pin;
		}
		$out = array( 'tier' => 'admin', 'can_update' => null === $can_update ? true : $can_update ) + $out + array(
			'writable' => self::WRITABLE,
			'pinned'   => self::obj( $pinned ),
		);
		if ( $sample && null !== $tm ) {
			$default = '';
			foreach ( is_array( $snap['languages'] ?? null ) ? $snap['languages'] : array() as $l ) {
				if ( is_array( $l ) && ! empty( $l['default'] ) && is_scalar( $l['code'] ?? null ) ) {
					$default = (string) $l['code'];
					break;
				}
			}
			$out['sample'] = array_map( static fn( string $t ): string => mb_substr( $t, 0, 500 ), $tm->rows()->profileTexts( $default, true, self::SAMPLE ) );
		}
		return $out;
	}

	/**
	 * What update_settings does: every leaf validated before anything is written; then briefs,
	 * glossary and AI context, unless `$dry_run` or one leaf was refused. `previous` undoes it.
	 *
	 * @param array<string,mixed> $patch
	 * @return array<string,mixed>
	 */
	public static function update( Settings $settings, Registry $registry, AiSettings $ai, array $patch, bool $dry_run = false ): array {
		$dupes  = array();
		$leaves = self::leaves( $patch, '', $dupes );
		$gloss  = $leaves['glossary'] ?? null;
		unset( $leaves['glossary'] );
		$entries = 0;
		foreach ( is_array( $gloss ) ? $gloss : array() as $part ) {
			foreach ( is_array( $part ) ? $part : array() as $one ) {
				$entries += is_array( $one ) ? max( 1, count( $one ) ) : 1;
			}
		}
		if ( count( $leaves ) > self::MAX_LEAVES || $entries > self::MAX_GLOSSARY ) {
			$why = sprintf( 'At most %1$d settings and %2$d glossary entries per call: split the patch.', self::MAX_LEAVES, self::MAX_GLOSSARY );
			return self::answer( $settings, $dry_run, false, array(), array( self::refusal( '', 'too_many_changes', $why ) ), array() );
		}
		$refused = array();
		foreach ( $dupes as $dup_path ) {
			$refused[] = self::refusal( $dup_path, 'invalid_value', 'Duplicate path in patch.' );
		}
		$ai_in  = array();
		$briefs = array();
		foreach ( $leaves as $path => $value ) {
			$norm   = self::normalize( $path );
			$policy = self::policy( $path );
			if ( ! isset( self::WRITABLE[ $norm ] ) ) {
				$refused[] = 'rw' === $policy
					? self::refusal( $path, 'invalid_value', 'A text is expected here.' )
					: self::refused( $path, $policy );
				continue;
			}
			if ( null !== $value && ! is_string( $value ) ) {
				$refused[] = self::refusal( $path, 'invalid_value', 'A text is expected here.' );
				continue;
			}
			$parts = explode( '.', $path );
			if ( 'ai' === $parts[0] ) {
				$bad = AiSettings::validateField( $parts[1], (string) $value );
				if ( null !== $bad ) {
					$refused[] = array( 'path' => $path ) + $bad;
					continue;
				}
				$ai_in[ $parts[1] ] = (string) $value;
			} else {
				$briefs[ $parts[1] ][ $parts[2] ] = (string) $value;
			}
		}
		$changed  = array();
		$previous = array();
		$now      = array(
			'context'   => $ai->context(),
			'formality' => $ai->formality(),
		);
		foreach ( $ai_in as $field => $value ) {
			$to = 'context' === $field ? sanitize_textarea_field( $value ) : $value;
			if ( $to === $now[ $field ] ) {
				unset( $ai_in[ $field ] );
				continue;
			}
			$ai_in[ $field ]          = $to;
			$changed[]                = array( 'path' => "ai.$field", 'from' => $now[ $field ], 'to' => $to );
			$previous['ai'][ $field ] = $now[ $field ];
		}
		if ( array() !== $briefs ) {
			$b       = $registry->patchBriefs( $briefs, true );
			$refused = array_merge( $refused, $b['refused'] ?? array() );
			foreach ( $b['changed'] ?? array() as $code => $fields ) {
				foreach ( $fields as $field => $move ) {
					$changed[]                                = array( 'path' => "languages.$code.$field", 'from' => $move['from'], 'to' => $move['to'] );
					$previous['languages'][ $code ][ $field ] = $move['from'];
				}
			}
		}
		$langs       = array_values( array_filter( array_map( static fn( array $l ): string => empty( $l['default'] ) && is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $registry->all() ) ) );
		$gloss_patch = null;
		if ( null !== $gloss && ! is_array( $gloss ) ) {
			$refused[] = self::refusal( 'glossary', 'invalid_value', 'The glossary takes {keep, terms}: see get_settings.' );
		} elseif ( null !== $gloss ) {
			$gloss_patch = $gloss;
			$g           = Glossary::patch( $gloss_patch, $langs, self::MAX_DELETES, true );
			$refused     = array_merge( $refused, $g['refused'] ?? array() );
			$changed     = array_merge( $changed, $g['changed'] ?? array() );
			if ( array() !== ( $g['changed'] ?? array() ) ) {
				$previous['glossary'] = $g['previous'] ?? array();
			}
		}
		$apply = ! $dry_run && array() === $refused && array() !== $changed;
		if ( $apply ) {
			$ai_changed    = array();
			$lang_changed  = array();
			$gloss_changed = array();
			$real_prev     = array();
			$real_refused  = array();
			if ( isset( $previous['languages'] ) ) {
				$b_real = $registry->patchBriefs( $briefs );
				if ( empty( $b_real['ok'] ) ) {
					$real_refused = array_merge( $real_refused, $b_real['refused'] ?? array() );
				} else {
					foreach ( $b_real['changed'] ?? array() as $code => $fields ) {
						foreach ( $fields as $field => $move ) {
							$lang_changed[]                            = array( 'path' => "languages.$code.$field", 'from' => $move['from'], 'to' => $move['to'] );
							$real_prev['languages'][ $code ][ $field ] = $move['from'];
						}
					}
				}
			}
			if ( array() === $real_refused && isset( $previous['glossary'] ) && null !== $gloss_patch ) {
				$g_real = Glossary::patch( $gloss_patch, $langs, self::MAX_DELETES );
				if ( empty( $g_real['ok'] ) ) {
					$real_refused = array_merge( $real_refused, $g_real['refused'] ?? array() );
				} else {
					$gloss_changed = $g_real['changed'] ?? array();
					if ( array() !== $gloss_changed ) {
						$real_prev['glossary'] = $g_real['previous'] ?? array();
					}
				}
			}
			if ( array() === $real_refused && array() !== $ai_in ) {
				$ai->save( $ai_in );
				foreach ( $ai_in as $field => $to ) {
					$ai_changed[]              = array( 'path' => "ai.$field", 'from' => $now[ $field ], 'to' => $to );
					$real_prev['ai'][ $field ] = $now[ $field ];
				}
			}
			$real_changed = array_merge( $ai_changed, $lang_changed, $gloss_changed );
			return self::answer( $settings, false, array() !== $real_changed, $real_changed, $real_refused, $real_prev );
		}
		return self::answer( $settings, $dry_run, false, $changed, $refused, $previous );
	}

	/**
	 * @param list<array<string,mixed>> $changed
	 * @param list<array<string,mixed>> $refused
	 * @param array<string,mixed>       $previous
	 * @return array<string,mixed>
	 */
	private static function answer( Settings $settings, bool $dry_run, bool $applied, array $changed, array $refused, array $previous ): array {
		return array(
			'ok'       => array() === $refused,
			'dry_run'  => $dry_run,
			'applied'  => $applied,
			'changed'  => $changed,
			'refused'  => $refused,
			'previous' => self::obj( $previous ),
			'settings' => self::read( $settings, true, array( 'ai', 'languages', 'glossary' ) ),
		);
	}

	/**
	 * A patch as path => value. The glossary stays whole (Glossary::patch() reads it); a language list, as
	 * get_settings reads it, is keyed by its `code`.
	 *
	 * @param list<string> $dupes
	 * @return array<string,mixed>
	 */
	private static function leaves( mixed $value, string $path, array &$dupes ): array {
		if ( 'languages' === $path && is_array( $value ) && array_is_list( $value ) ) {
			if ( array() === $value ) {
				return array();
			}
			$keyed = array();
			foreach ( $value as $row ) {
				if ( ! is_array( $row ) || ! is_string( $row['code'] ?? null ) || '' === trim( $row['code'] ) ) {
					return array( 'languages' => $value );
				}
				$code = $row['code'];
				if ( isset( $keyed[ $code ] ) ) {
					$dupes[] = "languages.$code";
					continue;
				}
				$keyed[ $code ] = array_diff_key( $row, array( 'code' => 0 ) );
			}
			$value = $keyed;
		}
		if ( 'glossary' === $path || ! is_array( $value ) || ( '' !== $path && ( array() === $value || array_is_list( $value ) ) ) ) {
			return '' === $path ? array() : array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $one ) {
			$child = self::leaves( $one, ( '' === $path ? '' : $path . '.' ) . $key, $dupes );
			foreach ( $child as $k => $v ) {
				if ( array_key_exists( $k, $out ) ) {
					$dupes[] = $k;
					continue;
				}
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/** The snapshot minus what is 'never', UI chrome or unclassified (fail closed); a SKIP marks a drop. */
	private static function visible( mixed $value, string $path ): mixed {
		$norm = self::normalize( $path );
		if ( is_array( $value ) && ( '' === $path || array() !== array_filter( array_keys( self::MAP + array_flip( self::UI_DERIVED ) ), static fn( $k ): bool => str_starts_with( (string) $k, $norm . '.' ) ) ) ) {
			$list = array_is_list( $value );
			$out  = array();
			foreach ( $value as $key => $one ) {
				$kept = self::visible( $one, ( '' === $path ? '' : $path . '.' ) . ( $list ? '*' : $key ) );
				if ( self::class !== $kept ) {
					$out[ $key ] = $kept;
				}
			}
			return $list ? array_values( $out ) : $out;
		}
		return in_array( self::policy( $path ), array( 'r', 'rw' ), true ) ? $value : self::class;
	}

	/** @param array<string,string> $table */
	private static function lookup( array $table, string $path ): ?string {
		for ( $p = self::normalize( $path ); '' !== $p; $p = substr( $p, 0, max( 0, (int) strrpos( $p, '.' ) ) ) ) {
			if ( isset( $table[ $p ] ) ) {
				return $table[ $p ];
			}
		}
		return null;
	}

	private static function normalize( string $path ): string {
		return (string) preg_replace( '/^languages\.[^.]+(?=\.|$)/', 'languages.*', $path );
	}

	/** @return array{path:string,code:string,message:string} */
	private static function refused( string $path, ?string $policy ): array {
		if ( 'r' === $policy ) {
			$tab = self::lookup( self::TABS, $path ) ?? 'languages';
			return self::refusal( $path, 'setting_read_only', sprintf( 'Agents read this setting but do not change it. A person changes it in %s.', SettingsTabs::path( $tab ) ) );
		}
		return null === $policy
			? self::refusal( $path, 'setting_unknown', 'There is no such setting: read the paths get_settings returns.' )
			: self::refusal( $path, 'setting_forbidden', 'This setting stays with a person in the panel.' );
	}

	/** @return array{path:string,code:string,message:string} */
	private static function refusal( string $path, string $code, string $message ): array {
		return array( 'path' => $path, 'code' => $code, 'message' => $message );
	}

	/**
	 * @param array<mixed> $map
	 * @return array<mixed>|\stdClass an empty map stays a JSON object
	 */
	private static function obj( array $map ): array|\stdClass {
		return array() === $map ? new \stdClass() : $map;
	}
}

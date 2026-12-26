<?php
/**
 * WPML dry-run content & metadata extraction helpers (bodies, ACF fields, terms, menus).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Frontend\FieldSources;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\MarkupSetAside;
use ZeroLingua\Translate\NoTranslate;

final class PlanContentTexts {

	/**
	 * Per-language field values for one key: the copy's values with any copy-id leaves repointed.
	 * Null when the result equals the original's. Pure.
	 *
	 * @param list<mixed>        $mine
	 * @param list<mixed>        $its
	 * @param callable(int):?int $canonical
	 * @return list<mixed>|null
	 */
	public static function langValue( array $mine, array $its, callable $canonical ): ?array {
		$map    = static function ( mixed $leaf ) use ( &$map, $canonical ): mixed {
			if ( is_array( $leaf ) ) {
				return array_map( $map, $leaf );
			}
			if ( is_int( $leaf ) ) {
				return $canonical( $leaf ) ?? $leaf;
			}
			if ( ! is_string( $leaf ) || 1 !== preg_match( '/^\d+(,\d+)*$/', $leaf ) ) {
				return $leaf;
			}
			return implode( ',', array_map( static fn( string $id ): string => (string) ( $canonical( (int) $id ) ?? $id ), explode( ',', $leaf ) ) );
		};
		$values = array_values( array_map( $map, $its ) );
		return $values === $mine ? null : $values;
	}

	/**
	 * The texts of a body, in reading order: classic spans and block tree freeform chunks.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	public static function contentTexts( string $content ): array {
		$out = array();
		self::blockTexts( parse_blocks( $content ), $out );
		return $out;
	}

	/**
	 * @param array<int|string,mixed>        $blocks
	 * @param list<array{0:string,1:string}> $out
	 */
	private static function blockTexts( array $blocks, array &$out ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			if ( '' !== $name && NoTranslate::block( $block ) ) {
				continue;
			}
			$inner         = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$inner_content = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
			$child         = 0;
			foreach ( $inner_content as $chunk ) {
				if ( null === $chunk ) {
					if ( isset( $inner[ $child ] ) ) {
						self::blockTexts( array( $inner[ $child ] ), $out );
					}
					++$child;
					continue;
				}
				if ( ! is_string( $chunk ) ) {
					continue;
				}
				foreach ( ClassicContent::spans( $chunk ) as $span ) {
					$out[] = array( $name, substr( $chunk, $span[0], $span[1] ) );
				}
			}
		}
	}

	/**
	 * @param list<string>      $fields
	 * @param array<string,int> $modes
	 * @return list<string>
	 */
	public static function postFields( int $post_id, array $fields, array $modes ): array {
		$all = get_post_meta( $post_id );
		if ( ! is_array( $all ) || array() === $all ) {
			return $fields;
		}
		$known_fields = array_fill_keys( $fields, true );
		$known_refs   = array();
		foreach ( $fields as $f ) {
			$ref_list = is_array( $all[ '_' . $f ] ?? null ) ? $all[ '_' . $f ] : array();
			$ref      = $ref_list[0] ?? '';
			if ( is_string( $ref ) && str_starts_with( $ref, 'field_' ) ) {
				$known_refs[ $ref ] = true;
			}
		}
		foreach ( array_keys( $all ) as $key ) {
			$key = (string) $key;
			if ( str_starts_with( $key, '_' ) || isset( $known_fields[ $key ] ) || isset( $modes[ $key ] ) ) {
				continue;
			}
			$ref_list = is_array( $all[ '_' . $key ] ?? null ) ? $all[ '_' . $key ] : array();
			$ref      = $ref_list[0] ?? '';
			if ( ! is_string( $ref ) || ! str_starts_with( $ref, 'field_' ) ) {
				continue;
			}
			if ( isset( $known_refs[ $ref ] ) || self::acfFieldTranslates( $ref ) ) {
				$fields[]             = $key;
				$known_fields[ $key ] = true;
				$known_refs[ $ref ]   = true;
			}
		}
		return $fields;
	}

	/**
	 * Defined fields (Meta Box, ACF) WPML was NOT told to translate and whose copy holds a value of its own: it
	 * served that one, whatever the mode (L28270). Only values that are no text, and the text types: a choice's
	 * key would translate that word everywhere.
	 *
	 * @param list<string>          $known   the keys already read
	 * @param callable(string):bool $is_text
	 * @return list<string>
	 */
	public static function ownFields( int $post_id, int $copy_id, array $known, callable $is_text ): array {
		$mine  = get_post_meta( $post_id );
		$raw   = get_post_meta( $copy_id );
		$its   = is_array( $raw ) ? $raw : array();
		$boxes = null;
		$out   = array();
		foreach ( $its as $key => $values ) {
			$key = (string) $key;
			$was = array_map( 'maybe_unserialize', (array) ( is_array( $mine ) ? ( $mine[ $key ] ?? array() ) : array() ) );
			$values = array_map( 'maybe_unserialize', (array) $values );
			if ( str_starts_with( $key, '_' ) || $values === $was || in_array( $key, $known, true ) || '' === trim( implode( '', Align::leaves( $values ) ) ) ) {
				continue;
			}
			$boxes ??= \ZeroLingua\Frontend\FieldSources::metaboxFields( 'post', $post_id );
			$ref     = ( (array) ( $its[ '_' . $key ] ?? ( is_array( $mine ) ? ( $mine[ '_' . $key ] ?? array() ) : array() ) ) )[0] ?? '';
			$field   = $boxes[ $key ] ?? ( is_string( $ref ) && str_starts_with( $ref, 'field_' ) && function_exists( 'acf_get_field' ) ? acf_get_field( $ref ) : null );
			$type    = is_array( $field ) ? ( $field['type'] ?? '' ) : '';
			if ( '' === $type || in_array( $type, array( 'group', 'repeater', 'flexible_content' ), true ) ) {
				continue; // a repeater's own row is its count: its fields come by their keys
			}
			$leaves = array_merge( array_values( Align::leaves( $values ) ), array_values( Align::leaves( $was ) ) );
			if ( in_array( $type, array( 'text', 'textarea', 'wysiwyg' ), true ) || array() === array_filter( $leaves, $is_text ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * The title and description written by hand for search engines, as the active SEO plugin reads them (Yoast's
	 * and SEOPress's keys begin with `_`: no field of $fields, L28270). One that lost a `%%variable%%` stays
	 * unpaired: the page would not serve it.
	 *
	 * @return array{pairs:list<array{key:string,source:string,target:string}>,source_only:array<int|string,string>,target_only:array<int|string,string>}
	 */
	public static function seo( \ZeroLingua\Seo\SeoPlugin $plugin, int $post_id, int $copy_id ): array {
		$mine = array_column( $plugin->ownedSources( $post_id, false ), 'value', 'role' );
		$its  = array_column( $plugin->ownedSources( $copy_id, false ), 'value', 'role' );
		return Align::byKey( $mine, array_filter( $its, static fn( string $text, string $role ): bool => \ZeroLingua\Seo\MetaTemplateTranslator::variablesSurvive( $mine[ $role ] ?? '', $text ), ARRAY_FILTER_USE_BOTH ) );
	}

	private static function acfFieldTranslates( string $ref ): bool {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return false;
		}
		$field = acf_get_field( $ref );
		$pref  = is_array( $field ) && is_numeric( $field['wpml_cf_preferences'] ?? null ) ? (int) $field['wpml_cf_preferences'] : 0;
		return Source::FIELD_TRANSLATE === $pref;
	}

	/**
	 * @param array<string,string> $leaves
	 * @return array<string,string>
	 */
	public static function prefixed( string $key, array $leaves ): array {
		$out = array();
		foreach ( $leaves as $path => $text ) {
			$out[ '' === $path ? $key : $key . '|' . $path ] = $text;
		}
		return $out;
	}

	/**
	 * Decodes URL-encoded dynamic tags where source has that tag and drops stray `<br>` tags. Pure.
	 */
	public static function sourceTags( string $source, string $target ): string {
		$target = (string) preg_replace_callback( '/%7B([^%{}\s"\'<>]+)%7D/i', static fn( array $m ): string => str_contains( $source, '{' . $m[1] . '}' ) ? '{' . $m[1] . '}' : $m[0], $target );
		return 1 === preg_match( '#<br\b#i', $source ) ? $target : (string) preg_replace( '#<br\b[^>]*>#i', '', $target );
	}

	/**
	 * THE NEAREST TRANSLATION THE PAGE CAN SERVE (L28258), for one whose tags the serve path refuses: first
	 * without the attributes the source lacks (`<p style>`), then without the marks it lacks (an emphasis, a
	 * link of its own), then without any. Unchanged when none would serve. Pure.
	 */
	public static function servable( string $source, string $text ): string {
		$attrs = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';
		$has   = static fn( string $re ): bool => 1 === preg_match( $re, $source );
		$bare  = (string) preg_replace_callback( "#<(p|h[1-6]|ul|ol|li|blockquote|strong|b|em|i|u|s|sub|sup)\s{$attrs}>#i", static fn( array $m ): string => $has( '#<' . $m[1] . '\s[^>]#i' ) ? $m[0] : '<' . $m[1] . '>', $text );
		$marks = "#</?(a|strong|b|em|i|u|s|sub|sup|span|small|mark|font|code|abbr|cite)(?=[\s>]){$attrs}>#i";
		$less  = (string) preg_replace_callback( $marks, static fn( array $m ): string => $has( '#<' . $m[1] . '[\s>]#i' ) ? $m[0] : '', $bare );
		foreach ( array( $bare, $less, (string) preg_replace( $marks, '', $bare ) ) as $try ) {
			if ( MarkupSetAside::serves( $source, $try ) ) {
				return $try;
			}
		}
		return $text;
	}

	/** A copy's name and id: `1217` a post, `term 45` a term — from the table: WPML filters get_term(). */
	public static function copyName( string $id ): string {
		global $wpdb;
		if ( ! str_starts_with( $id, 'term ' ) ) {
			return sprintf( '%s (%s)', get_the_title( (int) $id ), $id );
		}
		$name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->terms} WHERE term_id = %d", (int) substr( $id, 5 ) ) );
		return sprintf( '%s (%s)', is_string( $name ) ? $name : '', $id );
	}

	/** @return list<int> the posts that exist and hold this term_taxonomy id */
	public static function postsHolding( int $tt_id ): array {
		global $wpdb;
		return array_map( static fn( mixed $v ): int => is_numeric( $v ) ? (int) $v : 0, (array) $wpdb->get_col( $wpdb->prepare( "SELECT r.object_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE r.term_taxonomy_id = %d", $tt_id ) ) );
	}

	/** @return array<string,string> a term's own fields, from the table: WPML filters get_term_meta() */
	public static function termFields( int $term_id ): array {
		global $wpdb;
		$meta = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id = %d ORDER BY meta_id", $term_id ), ARRAY_A ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$k            = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';
			$v            = is_string( $row['meta_value'] ?? null ) ? $row['meta_value'] : '';
			$meta[ $k ][] = $v;
		}
		return self::fieldTexts( FieldSources::textOnlyMeta( $meta, 'term', $term_id ) );
	}

	/**
	 * Meta as get_term_meta( $id ) returns it, into path => text. Public for the unit suite.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,string>
	 */
	public static function fieldTexts( array $meta ): array {
		$out = array();
		foreach ( $meta as $key => $values ) {
			if ( ! str_starts_with( (string) $key, '_' ) && is_array( $values ) && array_key_exists( 0, $values ) ) {
				$first = $values[0];
				$unser = is_string( $first ) ? maybe_unserialize( $first ) : $first;
				$out  += self::prefixed( (string) $key, Align::leaves( $unser ) );
			}
		}
		return $out;
	}

	/**
	 * A term read from the tables (bypassing WPML's get_term filter).
	 *
	 * @return object{term_id:int,name:string,slug:string,taxonomy:string,description:string,parent:int|string}|null
	 */
	public static function termByTaxonomyId( int $tt_id ): ?object {
		global $wpdb;
		/** @var \stdClass|null $row */
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.taxonomy, tt.description, tt.parent
				 FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.term_taxonomy_id = %d",
				$tt_id
			)
		);
		if ( ! is_object( $row ) ) {
			return null;
		}
		return (object) array(
			'term_id'     => is_numeric( $row->term_id ?? null ) ? (int) $row->term_id : 0,
			'name'        => is_string( $row->name ?? null ) ? $row->name : '',
			'slug'        => is_string( $row->slug ?? null ) ? $row->slug : '',
			'taxonomy'    => is_string( $row->taxonomy ?? null ) ? $row->taxonomy : '',
			'description' => is_string( $row->description ?? null ) ? $row->description : '',
			'parent'      => is_int( $row->parent ?? null ) || is_string( $row->parent ?? null ) ? $row->parent : 0,
		);
	}

	/**
	 * A menu's labels in order, as MenuTranslator reads them. Public for the unit suite.
	 *
	 * @param array<int,object> $items
	 * @return list<string>
	 */
	public static function menuLabels( array $items ): array {
		return array_map(
			static function ( object $item ): string {
				$classes = isset( $item->classes ) && is_array( $item->classes ) ? $item->classes : array();
				if ( array() !== array_intersect( $classes, array( 'notranslate', 'zl-notranslate' ) ) ) {
					return '';
				}
				return \ZeroLingua\Frontend\MenuTranslator::written( $item );
			},
			array_values( $items )
		);
	}
}

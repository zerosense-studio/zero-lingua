<?php
/**
 * A theme's or plugin's texts as a .po file, out and back in, through WordPress' own PO class.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Store\TranslationMemory;

final class TextPo {

	public function __construct(
		private readonly TextCatalog $catalog,
		private readonly TextCorrections $corrections
	) {}

	/** The .po file's text for $domain in $lang, with $locale in its header. */
	public function export( string $domain, string $lang, string $locale ): string {
		self::loadPomo();
		$po = new \PO();
		$po->set_headers(
			array(
				'Project-Id-Version'        => $domain,
				'Language'                  => $locale,
				'MIME-Version'              => '1.0',
				'Content-Type'              => 'text/plain; charset=UTF-8',
				'Content-Transfer-Encoding' => '8bit',
				'X-Generator'               => 'Zero Lingua',
				'X-Domain'                  => $domain,
			)
		);
		foreach ( $this->catalog->all( $domain, $lang ) as $row ) {
			$corr  = is_array( $row['correction'] ?? null ) ? $row['correction'] : null;
			$forms = null !== $corr
				? (array) ( $corr['forms'] ?? array() )
				: (array) ( $row['forms'] ?? ( null !== ( $row['pack'] ?? null ) ? array( $row['pack'] ) : array() ) );
			$args  = array(
				'singular'     => is_scalar( $row['msgid'] ?? null ) ? (string) $row['msgid'] : '',
				'translations' => array_values( array_filter( array_map( static fn( mixed $t ): string => is_scalar( $t ) ? (string) $t : '', $forms ), static fn( string $t ): bool => '' !== $t ) ),
			);
			$context = is_scalar( $row['context'] ?? null ) ? (string) $row['context'] : '';
			if ( '' !== $context ) {
				$args['context'] = $context;
			}
			if ( null !== ( $row['plural'] ?? null ) ) {
				$args['plural']    = is_scalar( $row['plural'] ) ? (string) $row['plural'] : '';
				$args['is_plural'] = true;
			}
			$po->add_entry( new \Translation_Entry( $args ) );
		}
		return $po->export();
	}

	/**
	 * Read $content (a .po file) into $domain's corrections in $lang.
	 *
	 * @return array{written:int,same:int,skipped:int,error:string}
	 */
	public function import( string $domain, string $lang, string $content ): array {
		$out = array( 'written' => 0, 'same' => 0, 'skipped' => 0, 'error' => '' );
		self::loadPomo();
		$file = wp_tempnam( 'zl-po' );
		if ( '' === $file || false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$out['error'] = 'The file could not be read.';
			return $out;
		}
		$po = new \PO();
		$ok = $po->import_from_file( $file );
		wp_delete_file( $file );
		if ( ! $ok || array() === $po->entries ) {
			$out['error'] = 'This is not a .po file, or it has no texts.';
			return $out;
		}
		// What the site serves now, by core's key: the pack's forms and the correction's.
		$now = array();
		foreach ( $this->catalog->all( $domain, $lang ) as $row ) {
			$key  = is_scalar( $row['key'] ?? null ) ? (string) $row['key'] : '';
			$corr = is_array( $row['correction'] ?? null ) ? $row['correction'] : null;
			$now[ $key ] = array(
				'pack' => (array) ( $row['forms'] ?? ( null !== ( $row['pack'] ?? null ) ? array( $row['pack'] ) : array() ) ),
				'fix'  => null !== $corr ? (array) ( $corr['forms'] ?? array() ) : null,
			);
		}
		foreach ( $po->entries as $entry ) {
			$forms = array_values( array_map( 'strval', (array) $entry->translations ) );
			if ( '' === (string) $entry->singular || array() === array_filter( $forms, static fn( string $t ): bool => '' !== $t ) || in_array( 'fuzzy', (array) $entry->flags, true ) ) {
				++$out['skipped'];
				continue;
			}
			$context = (string) $entry->context;
			$key     = TextCatalog::key( $context, (string) $entry->singular );
			$have    = $now[ $key ] ?? array( 'pack' => array(), 'fix' => null );
			if ( $forms === $have['fix'] || ( null === $have['fix'] && $forms === $have['pack'] ) ) {
				++$out['same'];
				continue;
			}
			if ( null !== $have['fix'] && $forms === $have['pack'] ) {
				// Back to exactly the pack's words: the correction has nothing left to say.
				$this->corrections->deleteGettext( $domain, $context, (string) $entry->singular, $lang );
				++$out['written'];
				continue;
			}
			$said = $this->corrections->setGettext( $domain, $context, (string) $entry->singular, $lang, count( $forms ) > 1 ? $forms : $forms[0], TranslationMemory::REVIEW_APPROVED, TranslationMemory::ORIGIN_IMPORT, $entry->is_plural ? (string) $entry->plural : null );
			null === $said ? ++$out['written'] : ++$out['skipped'];
		}
		return $out;
	}

	private static function loadPomo(): void {
		if ( ! class_exists( '\PO' ) ) {
			require_once ABSPATH . 'wp-includes/pomo/po.php';
		}
	}
}

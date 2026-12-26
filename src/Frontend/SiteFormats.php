<?php
/**
 * How a date and a time are written in each language: the site's `date_format` and `time_format`, served as the
 * language writes them. What WPML brought (L28270) first; then, for a site on its language's usual formats, the usual
 * ones of the language being read (L28282). A format the owner chose is the same everywhere.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\TextCorrections;

final class SiteFormats {

	/** Core's own formats, whose translation in a language pack is that language's usual one. */
	private const CORE = array( 'F j, Y', 'g:i a' );

	public function __construct(
		private readonly Extractor $extractor,
		private readonly Context $context,
		private readonly TextGate $gate
	) {}

	public function register(): void {
		add_filter( 'option_date_format', array( $this, 'serve' ) );
		add_filter( 'option_time_format', array( $this, 'serve' ) );
		add_action( 'admin_init', array( $this, 'learn' ) );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function serve( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( $this->gate->hasGroup( TextCorrections::FORMATS ) ) {
			$unit = TextCorrections::groupUnit( $this->extractor, TextCorrections::FORMATS, $value );
			$own  = null === $unit ? null : $this->gate->group( TextCorrections::FORMATS, $unit, $value );
			if ( null !== $own ) {
				return $own;
			}
		}
		return $this->context->translating() ? $this->usual( $value ) : $value;
	}

	/**
	 * The reading language's usual format, where $value is the usual one of the site's. Without its pack, $value. The
	 * English pair counts on any site: Settings offers it in no other language, so there it is what an install in
	 * English left behind, not a choice.
	 */
	private function usual( string $value ): string {
		$site = (array) get_option( Persisted::USUAL_FORMATS );
		foreach ( self::CORE as $i => $core ) {
			if ( $value === $core || $value === ( $site[ $i + 1 ] ?? null ) ) {
				$there  = translate( $core ); // phpcs:ignore WordPress.WP.I18n -- core's own string, in core's domain.
				$locale = $this->context->current()['locale'] ?? '';
				return $there !== $core || str_starts_with( is_string( $locale ) ? $locale : '', 'en' ) ? $there : $value;
			}
		}
		return $value;
	}

	/** Core writes them at install in the site's language, so a Spanish site starts at «H:i»: kept, read once per locale. */
	public function learn(): void {
		$locale = get_locale();
		if ( $this->context->translating() || $locale === ( ( (array) get_option( Persisted::USUAL_FORMATS ) )[0] ?? null ) ) {
			return;
		}
		$moved = switch_to_locale( $locale );
		if ( $moved || determine_locale() === $locale ) {
			update_option( Persisted::USUAL_FORMATS, array( $locale, translate( self::CORE[0] ), translate( self::CORE[1] ) ), true ); // phpcs:ignore WordPress.WP.I18n -- core's own strings.
		}
		if ( $moved ) {
			restore_previous_locale();
		}
	}
}

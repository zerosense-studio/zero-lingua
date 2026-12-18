<?php
/**
 * THE CONSOLE'S SETTINGS TABS AND TOOLS, NAMED AND REACHED FROM ONE PLACE: every message outside the console
 * that sends the owner to a setting takes its words and its door from here.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Routing\HomeUrl;

final class SettingsTabs {

	/** @return array<string,string> tab id => its name in the console; the last two are tools. */
	public static function names(): array {
		return array(
			'languages'  => __( 'languages', 'zero-lingua' ),
			'urls'       => __( 'URLs & SEO', 'zero-lingua' ),
			'switcher'   => __( 'language switcher', 'zero-lingua' ),
			'engine'     => __( 'AI', 'zero-lingua' ),
			'style'      => __( 'voice & glossary', 'zero-lingua' ),
			'content'    => __( 'content', 'zero-lingua' ),
			'automation' => __( 'automation', 'zero-lingua' ),
			'license'    => __( 'license & privacy', 'zero-lingua' ),
			'agents'     => __( 'agents & CLI', 'zero-lingua' ),
			'exchange'   => __( 'Import / export', 'zero-lingua' ),
			'cleanup'    => __( 'Clean up', 'zero-lingua' ),
		);
	}

	/** The door: the console opened on that tab (BuilderPanel::deepLinkSettings()). */
	public static function url( string $tab ): string {
		return HomeUrl::root() . '?zero-lingua&zl_settings=' . $tab;
	}

	/** What to follow, in words: «Open console → settings → AI», «Open console → Tools → Import / export». */
	public static function path( string $tab ): string {
		$name = self::names()[ $tab ] ?? $tab;
		if ( in_array( $tab, array( 'exchange', 'cleanup' ), true ) ) {
			/* translators: %s: a tool's name in the console, such as «Import / export» */
			return sprintf( __( 'Open console → Tools → %s', 'zero-lingua' ), $name );
		}
		/* translators: %s: a settings tab's name in the console, such as «AI» */
		return sprintf( __( 'Open console → settings → %s', 'zero-lingua' ), $name );
	}

	/** The words as a link, for HTML in wp-admin. */
	public static function link( string $tab ): string {
		return '<a href="' . esc_url( self::url( $tab ) ) . '">' . esc_html( self::path( $tab ) ) . '</a>';
	}
}

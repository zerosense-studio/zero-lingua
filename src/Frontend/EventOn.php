<?php
/**
 * EventON's calendars in the visitor's language, on the page and in what its own AJAX brings (L28236): its titles
 * are read raw, its labels and month names come from one option, and an AJAX answer never reaches the HTML seam.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Live\PageTexts;
use ZeroLingua\Seam\HtmlSeam;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\Resolver;

final class EventOn {

	/** Where EventON keeps its labels: one list per calendar language, `L1` the one it uses when nobody asks. */
	public const OPTION = 'evcal_options_evcal_2';

	/** The row of an event that is one link: date, title, subtitle and labels in a single run no translation can match. */
	private const ROW = '.evcal_list_a';

	/** The labels a visitor reads, by their key in OPTION: the ones with a key of their own… */
	private const NAMED = array(
		'evcal_lang_noeve'          => 'No Events',
		'evcal_lang_allday'         => 'All Day',
		'evcal_evcard_details'      => 'Event Details',
		'evcal_evcard_org'          => 'Organizer',
		'evcal_lang_location'       => 'Location',
		'evcal_lang_time'           => 'Time',
		'evcal_lang_more'           => 'more',
		'evcal_lang_less'           => 'less',
		'evcal_lang_gototoday'      => 'Current Month',
		'evcal_lang_jumpmonths'     => 'Jump Months',
		'evcal_lang_close'          => 'Close',
		'evcal_lang_repeats'        => 'Future Event Times in this Repeating Event Series',
		'evcal_evcard_learnmore2'   => 'Learn More',
		'evcal_evcard_addgcal'      => 'Add to google calendar',
		'evcal_evcard_addics'       => 'Add to your calendar',
		'evcal_evcard_calgcal'      => 'GoogleCal',
		'evcal_evcard_calncal'      => 'Calendar',
		'evcal_evcard_btn1'         => 'Buy Now',
		'evcalL_getdir_placeholder' => 'Type your address to get directions',
		'evcalL_getdir_title'       => 'Click here to get directions',
		'evo_lang_eventtags'        => 'Event Tags',
		'evoSR_001'                 => 'Search Events',
		'evoSR_001a'                => 'Search Calendar Events',
		'evoSR_002'                 => 'Searching',
		'evoSR_003'                 => 'What do you want to search for?',
		'evoSR_004'                 => 'Event(s) found',
	);

	/** …and the ones EventON files under their own words (evo_lang_texttovar_filter()). */
	private const WORDS = array(
		'Event Completed', 'Featured', 'Cancelled', 'Postponed', 'Rescheduled', 'Moved Online', 'Preliminary', 'Tentative',
		'Live Now', 'Online Event', 'Virtual Event', 'Physical Event', 'Repeating Event', 'Related Events', 'Get Directions',
		'Open in Maps', 'Coming up Next in', 'Time Left', 'Day', 'Days', 'Hours', 'Minutes', 'My Time', 'Until', 'Clear Filters',
	);

	private bool $registered = false;

	/** @var array<string,string> See body(). */
	private array $bodies = array();

	/** What $seam built. */
	private ?HtmlSeam $built = null;

	/** @param \Closure():HtmlSeam $seam Built only when a piece of HTML has to be served. */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context,
		private readonly \Closure $seam
	) {}

	/** Registered only where EventON is loaded (Plugin::boot()). */
	public function register(): void {
		add_filter( 'option_' . self::OPTION, array( $this, 'labels' ) );
		add_filter( 'default_option_' . self::OPTION, array( $this, 'labels' ) );
		add_filter( 'evodata_title', array( $this, 'title' ), 10, 2 );
		add_filter( 'evodata_subtitle', array( $this, 'subtitle' ) );
		add_filter( 'evo_event_data_array', array( $this, 'data' ), 10, 2 );
		add_filter( 'eventon_event_json_schema_adds', array( $this, 'schema' ), 10, 2 );
		add_filter( 'eventon_eventcard_array', array( $this, 'details' ), 10, 3 );
		add_filter( 'evo_generate_events_results', array( $this, 'results' ) );
		add_filter( 'evoajax_single_eventcard_data', array( $this, 'card' ) );
		add_filter( 'zero_lingua/html_seam_exclusions', static fn( $list ) => is_array( $list ) ? array_merge( $list, array( self::ROW ) ) : $list );
	}

	/**
	 * EventON's labels and its month and day names, in the page's language. `L1` holds the site's own words, so
	 * they are translated; another list is one the owner wrote for a language, and only its gaps are filled.
	 *
	 * @param mixed $stored
	 * @return mixed
	 */
	public function labels( $stored ) {
		if ( ! $this->context->translating() ) {
			return $stored;
		}
		$lists       = is_array( $stored ) ? $stored : array();
		$lists['L1'] = is_array( $lists['L1'] ?? null ) ? $lists['L1'] : array();
		$own         = self::own( $lists['L1'] );
		$lang        = $this->context->code();
		$this->resolver->primeTexts( array_values( $own ), $lang );
		foreach ( $own as $key => $text ) {
			$lists['L1'][ $key ] = $this->resolver->translateText( $text, $lang, false, false, null, true ) ?? $text;
		}
		$names = self::calendarNames();
		foreach ( $lists as $code => $list ) {
			if ( is_array( $list ) ) {
				$lists[ $code ] = 'L1' === $code ? array_merge( $list, $names ) : array_merge( $names, array_filter( $list ) );
			}
		}
		return $lists;
	}

	/**
	 * What the site prints for each label: the owner's words, or EventON's.
	 *
	 * @param array<mixed> $list
	 * @return array<string,string>
	 */
	private static function own( array $list ): array {
		$own = self::NAMED;
		foreach ( self::WORDS as $words ) {
			$own[ str_replace( ' ', '-', strtolower( $words ) ) ] = $words;
		}
		foreach ( $own as $key => $text ) {
			if ( is_string( $list[ $key ] ?? null ) && '' !== $list[ $key ] ) {
				$own[ $key ] = stripslashes( $list[ $key ] );
			}
		}
		return $own;
	}

	/** @return array<string,string> WordPress's own month and day names, under EventON's keys (Monday is 1). */
	private static function calendarNames(): array {
		global $wp_locale;
		$out = array();
		if ( ! $wp_locale instanceof \WP_Locale ) {
			return $out;
		}
		for ( $i = 1; $i <= 12; $i++ ) {
			$name                          = $wp_locale->get_month( $i );
			$out[ 'evcal_lang_' . $i ]     = $name;
			$out[ 'evo_lang_3Lm_' . $i ]   = $wp_locale->get_month_abbrev( $name );
			$out[ 'evo_lang_1Lm_' . $i ]   = mb_strtoupper( mb_substr( $name, 0, 1 ) );
		}
		for ( $i = 1; $i <= 7; $i++ ) {
			$name                          = $wp_locale->get_weekday( $i % 7 );
			$out[ 'evcal_lang_day' . $i ]  = $name;
			$out[ 'evo_lang_3Ld_' . $i ]   = $wp_locale->get_weekday_abbrev( $name );
			$out[ 'evo_lang_1Ld_' . $i ]   = $wp_locale->get_weekday_initial( $name );
		}
		return $out;
	}

	/**
	 * @param mixed $title
	 * @param mixed $event EventON's event: its `ID` is the post's.
	 * @return mixed
	 */
	public function title( $title, $event = null ) {
		return $this->text( $title, $event );
	}

	/**
	 * Escaped by EventON before it hands it over.
	 *
	 * @param mixed $subtitle
	 * @return mixed
	 */
	public function subtitle( $subtitle ) {
		$words = is_string( $subtitle ) ? html_entity_decode( $subtitle, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
		$said  = $this->text( $words, null, true );
		return $said === $words ? $subtitle : esc_html( is_string( $said ) ? $said : '' );
	}

	/**
	 * @param mixed $data
	 * @param mixed $event
	 * @return mixed
	 */
	public function data( $data, $event = null ) {
		if ( is_array( $data ) && isset( $data['event_title'] ) ) {
			$data['event_title'] = $this->text( $data['event_title'], $event );
		}
		return $data;
	}

	/**
	 * The event's JSON-LD: its name, and its description when that is the event's own body.
	 *
	 * @param mixed $schema
	 * @param mixed $event
	 * @return mixed
	 */
	public function schema( $schema, $event = null ) {
		if ( ! is_array( $schema ) || ! $this->context->translating() ) {
			return $schema;
		}
		$schema['name'] = $this->text( $schema['name'] ?? '', $event, true );
		$said           = $schema['description'] ?? '';
		$post           = get_post( self::idOf( $event ) );
		if ( is_string( $said ) && '' !== $said && $post instanceof \WP_Post ) {
			$body                  = $said === self::flat( $post->post_content ) ? self::flat( $this->body( $post ) ) : $said;
			$schema['description'] = $body === $said ? $this->text( $said, $event, true, 'excerpt' ) : $body;
		}
		return $schema;
	}

	/**
	 * The short description, which EventON cuts from the raw body: cut from the translated one instead.
	 *
	 * @param mixed $card
	 * @param mixed $values
	 * @param mixed $event_id
	 * @return mixed
	 */
	public function details( $card, $values = null, $event_id = 0 ) {
		$post = get_post( is_numeric( $event_id ) ? (int) $event_id : 0 );
		if ( is_array( $card ) && isset( $card['eventdetails']['excerpt'] ) && $post instanceof \WP_Post && $this->context->translating() && function_exists( 'eventon_get_event_excerpt' ) ) {
			$card['eventdetails']['excerpt'] = eventon_get_event_excerpt( $this->body( $post ), 30, $this->text( $post->post_excerpt, $post, false, 'excerpt' ) );
		}
		return $card;
	}

	/** An event's body in the page's language, once per request. */
	private function body( \WP_Post $post ): string {
		if ( OriginalOnly::covers( PostAbsent::POST, $post->ID ) ) {
			return wpautop( $post->post_content );
		}
		return $this->bodies[ $post->ID . $this->context->code() ] ??= $this->serve( wpautop( $post->post_content ) );
	}

	/**
	 * The events of one calendar, as the page prints them and as every one of its AJAX calls answers them.
	 *
	 * @param mixed $results
	 * @return mixed
	 */
	public function results( $results ) {
		if ( ! $this->registered ) {
			$this->registered = true;
			$stored           = $this->context->atSource( static fn() => get_option( self::OPTION ) );
			$list             = is_array( $stored ) && is_array( $stored['L1'] ?? null ) ? $stored['L1'] : array();
			CodeStrings::published()?->registerTexts( array_values( self::own( $list ) ) );
		}
		if ( is_array( $results ) && is_string( $results['html'] ?? null ) ) {
			$results['html'] = $this->serve( $results['html'] );
		}
		return $results;
	}

	/**
	 * @param mixed $answer
	 * @return mixed
	 */
	public function card( $answer ) {
		if ( is_array( $answer ) && is_string( $answer['content'] ?? null ) ) {
			$answer['content'] = $this->serve( $answer['content'] );
		}
		return $answer;
	}

	private function serve( string $html ): string {
		if ( ! $this->context->translating() ) {
			return $html;
		}
		PageTexts::mark();
		return ( $this->built ??= ( $this->seam )() )->fragment( $html );
	}

	/**
	 * @param mixed $text
	 * @param mixed $event
	 * @return mixed
	 */
	private function text( $text, $event = null, bool $plain = false, string $part = 'title' ) {
		if ( ! is_string( $text ) || '' === $text || ! $this->context->translating() ) {
			return $text;
		}
		$id = self::idOf( $event );
		return $this->resolver->translateText( $text, $this->context->code(), false, false, $id > 0 ? 'post:' . $id . ':' . $part : null, $plain ) ?? $text;
	}

	/** @param mixed $event */
	private static function idOf( $event ): int {
		return is_object( $event ) && isset( $event->ID ) && is_numeric( $event->ID ) ? (int) $event->ID : 0;
	}

	/** As EventON flattens the description it declares. */
	private static function flat( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) );
	}
}

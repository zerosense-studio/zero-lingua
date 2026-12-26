<?php
/**
 * Another plugin's option, in the language of the page (WPML's admin texts and multilingual options,
 * L22102): from the site's list (SiteOptions::optionTexts(), option => path => `t` text | `u` address),
 * an `option_<name>` filter serves only the listed paths. Only on a page view (MetaReadGate::isFrontendRead()),
 * and `pre_update_option_<name>` puts the source back, so a read-modify-write never stores a
 * translation. Nothing without a list; primed once and memoized per language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\MetaReadGate;

final class OptionTexts {

	/** A text, served from the memory. */
	public const TEXT = 't';

	/** An address, localized. */
	public const URL = 'u';

	/** Between the keys of a path (`nested` + SEPARATOR + `title`); '' is the whole option. */
	public const SEPARATOR = "\x1F";

	/** @var \Closure(array<int,string>,string):void texts, language → asked in one read */
	private \Closure $prime;

	/** @var \Closure(string,string):?string text, language → the served translation, or null */
	private \Closure $translate;

	/** @var \Closure(array<int,string>,string):array<string,string> addresses, language → address => localized */
	private \Closure $localize;

	/** @var array<string,array<string,string>> option => path => kind */
	private array $paths;

	/** @var array<string,array<string,array{0:mixed,1:mixed}>> option => language => [the stored value, what was served] */
	private array $served = array();

	/** @var array<string,array<string,array<string,string>>> option => path => what this request served there => what is stored */
	private array $shown = array();

	private ?Context $context = null;

	/**
	 * @param callable(array<int,string>,string):void                  $prime     Resolver::primeTexts()
	 * @param callable(string,string):?string                          $translate Resolver::translateText()
	 * @param callable(array<int,string>,string):array<string,string>  $localize  InternalLinks::localizeAll() for a language
	 * @param array<string,array<string,string>>|null                  $paths     SiteOptions::optionTexts() when null
	 */
	public function __construct( callable $prime, callable $translate, callable $localize, ?array $paths = null ) {
		$this->prime     = \Closure::fromCallable( $prime );
		$this->translate = \Closure::fromCallable( $translate );
		$this->localize  = \Closure::fromCallable( $localize );
		$this->paths     = $paths ?? SiteOptions::optionTexts();
	}

	/** Serving side, inside the dormancy gate: per listed option, the read filter and the belt on its write. */
	public function register( Context $context ): void {
		$this->context = $context;
		foreach ( array_keys( $this->paths ) as $option ) {
			add_filter( 'option_' . $option, array( $this, 'filter' ), 20, 2 );
			add_filter( 'pre_update_option_' . $option, array( $this, 'restoreSources' ), 10, 3 );
		}
	}

	/**
	 * `option_<name>`: the option in the language of a page view; as stored for anything that
	 * could write it (see the class doc).
	 *
	 * @param mixed  $value
	 * @param string $option the option's name, as WordPress hands it
	 * @return mixed
	 */
	public function filter( $value, $option = '' ) {
		if ( null === $this->context || ! MetaReadGate::isFrontendRead() || ! $this->context->translating() ) {
			return $value;
		}
		return $this->translate( (string) $option, $value, $this->context->code() );
	}

	/**
	 * `pre_update_option_<name>`, THE BELT: every listed path holding what this request served there is put back
	 * to what is stored. Runs whatever the gate says now — the read that fed the write may have been answered.
	 *
	 * @param mixed  $value
	 * @param mixed  $old_value read through filter(), so as served
	 * @param string $option    the option's name, as WordPress hands it
	 * @return mixed
	 */
	public function restoreSources( $value, $old_value = null, $option = '' ) {
		$option = (string) $option;
		$shown  = $this->shown[ $option ] ?? array();
		if ( array() === $shown ) {
			return $value;
		}
		foreach ( $shown as $path => $sources ) {
			$keys = self::keys( $path );
			$leaf = self::dig( $value, $keys );
			if ( is_string( $leaf ) && isset( $sources[ $leaf ] ) ) {
				$value = self::put( $value, $keys, $sources[ $leaf ] );
			}
		}
		foreach ( $this->served[ $option ] ?? array() as [ $stored ] ) {
			if ( $value === $stored ) {
				return $old_value;
			}
		}
		return $value;
	}

	/**
	 * The option's value with its listed texts and addresses in $lang.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function translate( string $option, $value, string $lang ) {
		$paths = $this->paths[ $option ] ?? array();
		if ( array() === $paths || ( ! is_array( $value ) && ! is_string( $value ) ) ) {
			return $value;
		}
		$memo = $this->served[ $option ][ $lang ] ?? null;
		if ( null !== $memo && $memo[0] === $value ) {
			return $memo[1];
		}
		$texts = array();
		$urls  = array();
		$keys  = array();
		foreach ( $paths as $path => $kind ) {
			$path_str = (string) $path;
			$k        = self::keys( $path_str );
			$leaf     = self::dig( $value, $k );
			if ( ! is_string( $leaf ) || '' === trim( $leaf ) ) {
				continue;
			}
			$keys[ $path_str ] = $k;
			if ( self::URL === $kind ) {
				$urls[ $path_str ] = $leaf;
			} else {
				$texts[ $path_str ] = $leaf;
			}
		}
		$out = $value;
		if ( array() !== $texts ) {
			( $this->prime )( array_values( $texts ), $lang );
			foreach ( $texts as $path => $text ) {
				$translated = ( $this->translate )( $text, $lang );
				if ( null !== $translated && $translated !== $text ) {
					$out = self::put( $out, $keys[ $path ], $translated );
					$this->shown[ $option ][ (string) $path ][ $translated ] = $text;
				}
			}
		}
		if ( array() !== $urls ) {
			$localized = ( $this->localize )( array_values( array_unique( $urls ) ), $lang );
			foreach ( $urls as $path => $url ) {
				if ( isset( $localized[ $url ] ) && (string) $localized[ $url ] !== $url ) {
					$out = self::put( $out, $keys[ $path ], (string) $localized[ $url ] );
					$this->shown[ $option ][ (string) $path ][ (string) $localized[ $url ] ] = $url;
				}
			}
		}
		$this->served[ $option ][ $lang ] = array( $value, $out );
		return $out;
	}

	/**
	 * A path's keys; '' is the whole option. A path of digits arrives as an int (an array key).
	 *
	 * @param int|string $path
	 * @return list<string>
	 */
	public static function keys( $path ): array {
		$path = (string) $path;
		return '' === $path ? array() : explode( self::SEPARATOR, $path );
	}

	/**
	 * @param mixed        $value
	 * @param list<string> $keys
	 * @return mixed the value at $keys, null when there is none
	 */
	public static function dig( $value, array $keys ) {
		foreach ( $keys as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/**
	 * @param mixed        $value
	 * @param list<string> $keys
	 * @return mixed $value with $text at $keys
	 */
	public static function put( $value, array $keys, string $text ) {
		if ( array() === $keys ) {
			return $text;
		}
		$key           = array_shift( $keys );
		$value         = is_array( $value ) ? $value : array();
		$value[ $key ] = self::put( $value[ $key ] ?? null, $keys, $text );
		return $value;
	}
}

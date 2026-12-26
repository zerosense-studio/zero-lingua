<?php
/**
 * Etch JSON loop translation at the data layer (`option_etch_loops`), so a loop renders translated wherever it
 * appears. Only text-ish fields (FIELDS) are translated; urls, classes and ids are left untouched.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\MetaReadGate;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;

final class LoopTranslator {

	/** Object keys whose string values are translatable. */
	private const FIELDS = array(
		'label', 'title', 'text', 'name', 'heading', 'subheading', 'subtitle',
		'content', 'description', 'excerpt', 'caption', 'alt', 'button', 'cta', 'tagline',
	);

	/** Option holding the last-collected hash set, so an unchanged admin load skips writes. */
	private const STAMP = Persisted::LOOPS_STAMP;

	private bool $collecting = false;

	/** @var array<string,array{0:array<mixed>,1:array<mixed>}> lang => [input, translated] */
	private array $swapped = array();

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function registerCollector(): void {
		add_action( 'update_option_etch_loops', array( $this, 'collect' ) );
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collect' ) );
		}
	}

	public function registerApplier(): void {
		add_filter( 'option_etch_loops', array( $this, 'translate' ) );
		add_action( 'update_option_etch_loops', array( $this, 'reset' ) );
		// THE BELT: a value about to be WRITTEN goes back to its sources first, because
		// the read that fed the write may have been answered translated. Keep in step
		// with Seo\SiteTemplates::restoreSources().
		add_filter( 'pre_update_option_etch_loops', array( $this, 'restoreSources' ), 10, 2 );
	}

	/** Drop per-request memo when etch_loops changes (update_option_etch_loops, tests). */
	public function reset(): void {
		$this->swapped = array();
	}

	public function collect(): void {
		if ( $this->collecting ) {
			return;
		}
		if ( ! is_array( $this->stored() ) ) {
			return;
		}
		$pairs = $this->units();

		// Unchanged hash set: no writes. admin_init runs this on every wp-admin load.
		// (Mirrors DynamicFields.)
		$hashes = array_keys( $pairs );
		sort( $hashes );
		$stamp = get_option( self::STAMP );
		if ( is_array( $stamp ) ) {
			sort( $stamp );
			if ( $hashes === $stamp ) {
				return;
			}
		}
		foreach ( $pairs as $hash => $skeleton ) {
			// Site-global: JSON loop items have no stable id and no owning post.
			// See L26343.
			$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::LOOP );
		}
		update_option( self::STAMP, $hashes, false );
	}

	/**
	 * All translatable JSON loops (for the panel's JSON Loops pill).
	 *
	 * @return array<int,array{id:string,name:string,itemCount:int}>
	 */
	public function loopList(): array {
		$loops = get_option( 'etch_loops' );
		$out   = array();
		if ( ! is_array( $loops ) ) {
			return $out;
		}
		foreach ( $loops as $id => $loop ) {
			if ( 'wpml-languages' === $id ) {
				continue;
			}
			if ( ( $loop['config']['type'] ?? '' ) !== 'json' ) {
				continue;
			}
			$data       = $loop['config']['data'] ?? null;
			$out[]      = array(
				'id'        => (string) $id,
				'name'      => (string) ( $loop['name'] ?? $id ),
				'itemCount' => is_array( $data ) ? count( $data ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Every JSON loop's units, hash => skeleton, `wpml-languages` too: what collect() writes and what the loops
	 * claim (Core\HistoryPrune, L27041).
	 *
	 * @return array<string,string>
	 */
	public function units(): array {
		$out = array();
		foreach ( (array) $this->stored() as $loop ) {
			if ( is_array( $loop ) && is_array( $loop['config'] ?? null ) && ( $loop['config']['type'] ?? '' ) === 'json' && isset( $loop['config']['data'] ) ) {
				$this->collectUnitsInto( $loop['config']['data'], $out );
			}
		}
		return $out;
	}

	/**
	 * content-hash => skeleton for one loop's translatable strings.
	 *
	 * @return array<string,string>
	 */
	public function loopUnits( string $loop_id ): array {
		$loops = get_option( 'etch_loops' );
		$out   = array();
		if ( ! is_array( $loops ) || ! isset( $loops[ $loop_id ]['config']['data'] ) ) {
			return $out;
		}
		$this->collectUnitsInto( $loops[ $loop_id ]['config']['data'], $out );
		return $out;
	}

	/**
	 * @param mixed $data
	 * @param array<string,string> $out
	 */
	private function collectUnitsInto( $data, array &$out ): void {
		if ( ! is_array( $data ) ) {
			return;
		}
		foreach ( $data as $key => $val ) {
			if ( is_array( $val ) ) {
				$this->collectUnitsInto( $val, $out );
			} elseif ( is_string( $val ) && $this->isField( $key ) ) {
				$unit = $this->extractor->unit( $val );
				if ( $unit ) {
					$out[ $unit['hash'] ] = $unit['skeleton'];
				}
			}
		}
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function translate( $value ) {
		if ( $this->collecting || ! is_array( $value ) ) {
			return $value;
		}
		// THE WRITER GATE. `translating()` alone does not exclude REST, AJAX, cron,
		// WP-CLI or `save_post`: a read-modify-write of this blob under a switched
		// language would persist the translation into the source data. So the strong
		// gate the meta seams use, plus the belt in restoreSources().
		if ( ! MetaReadGate::isFrontendRead() || ! $this->context->translating() ) {
			return $value;
		}
		// Keyed by language and compared to the stored array, so switches or updates re-walk.
		$lang = $this->context->code();
		if ( isset( $this->swapped[ $lang ] ) && $value === $this->swapped[ $lang ][0] ) {
			return $this->swapped[ $lang ][1];
		}
		$json_ids = array_keys( array_filter( $value, static fn( $loop ): bool => is_array( $loop ) && 'json' === ( $loop['config']['type'] ?? '' ) && isset( $loop['config']['data'] ) ) );
		if ( array() === $json_ids ) {
			return $this->swapped[ $lang ][1] = ( $this->swapped[ $lang ][0] = $value );
		}
		$this->prime( $value, $json_ids );
		$out = $value;
		foreach ( $json_ids as $id ) {
			$out[ $id ]['config']['data'] = $this->swap( $value[ $id ]['config']['data'] );
		}
		$this->swapped[ $lang ] = array( $value, $out );
		return $out;
	}

	/**
	 * Every loop leaf this request will swap, asked in ONE query before the first swap:
	 * site-global rows are covered by no post's prime.
	 *
	 * @param array<mixed>          $value
	 * @param array<int,int|string> $json_ids
	 */
	private function prime( array $value, array $json_ids ): void {
		$units = array();
		foreach ( $json_ids as $id ) {
			$loop = $value[ $id ] ?? null;
			if ( is_array( $loop ) && is_array( $loop['config'] ?? null ) && isset( $loop['config']['data'] ) ) {
				$this->collectUnitsInto( $loop['config']['data'], $units );
			}
		}
		if ( array() !== $units ) {
			$this->tm->primer()->prime( array_map( 'strval', array_keys( $units ) ), $this->context->code(), array_values( $units ) );
		}
	}

	/**
	 * A value about to be written, with every translated leaf put back to its source: the belt to the writer gate.
	 *
	 * @param mixed $value
	 * @param mixed $old_value What update_option() compares against, read through translate().
	 * @return mixed
	 */
	public function restoreSources( $value, $old_value = null ) {
		if ( ! is_array( $value ) || ! $this->context->translating() ) {
			return $value;
		}
		if ( $value === $old_value ) {
			return $old_value;
		}
		foreach ( $value as $id => $loop ) {
			if ( ( $loop['config']['type'] ?? '' ) === 'json' && isset( $loop['config']['data'] ) ) {
				$value[ $id ]['config']['data'] = $this->unswap( $loop['config']['data'] );
			}
		}
		return ( $value === $this->stored() ) ? $old_value : $value;
	}

	/**
	 * The option as it is stored: read with translate() standing down.
	 *
	 * @return mixed
	 */
	private function stored() {
		$this->collecting = true;
		$loops            = get_option( 'etch_loops' );
		$this->collecting = false;
		return $loops;
	}

	/**
	 * The mirror of swap(): a translated leaf becomes its source again. Asked of the MEMORY, not of what this
	 * request served: the write may come from another request's read.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	private function unswap( $data ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $val ) {
				$data[ $key ] = is_array( $val ) ? $this->unswap( $val ) : ( ( is_string( $val ) && $this->isField( (string) $key ) ) ? $this->sourceOf( $val ) : $val );
			}
			return $data;
		}
		return $data;
	}

	/** The source whose translation in this language is exactly $text, or $text. */
	private function sourceOf( string $text ): string {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		$source = $this->tm->rows()->sourceForTranslation( $text, $this->context->code() );
		return ( null === $source ) ? $text : $source;
	}


	/**
	 * @param mixed $data
	 * @return mixed
	 */
	private function swap( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $val ) {
			if ( is_array( $val ) ) {
				$data[ $key ] = $this->swap( $val );
			} elseif ( is_string( $val ) && $this->isField( $key ) ) {
				// PLAIN, like DynamicFields and the site-template seam: Etch escapes
				// dynamic data itself, so kses-encoded output would double-escape (`&amp;`).
				// `$plain` applies only when the source has no markup; real HTML keeps kses.
				$translated   = $this->resolver->translateText( $val, $this->context->code(), false, false, null, true );
				$data[ $key ] = $translated ?? $val;
			}
		}
		return $data;
	}

	/**
	 * @param int|string $key
	 */
	private function isField( $key ): bool {
		return is_string( $key ) && in_array( strtolower( $key ), self::FIELDS, true );
	}
}

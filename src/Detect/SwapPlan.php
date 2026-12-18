<?php
/**
 * The role swap's plan (docs/LANGUAGE-DETECT-DESIGN.md §3.1): the document unit by unit, each L text with a
 * proposal for its D text from the memory, then the AI drafter, then a person; every proposal passes fit().
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\MetaTemplateTranslator;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\AdminLabels;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\Status;

final class SwapPlan {

	/**
	 * The two kinds that swap. The codes are `Store\PostAbsent`'s (`p`, `t`), which every detector hook carries:
	 * the verdict's notice hands the swap hooks the same `$kind` it hands `Lang\ContentLanguages::save()`.
	 */
	public const KIND_POST = PostAbsent::POST;

	/**
	 * A term swaps as its own object, with the same plan, log, memory and undo
	 * (docs/LANGUAGE-DETECT-DESIGN.md §3) — never as a surface of some post: a term belongs to
	 * every post that carries it, its rows are site-global, and swapping it from one post's
	 * screen would change what every other post reads.
	 */
	public const KIND_TERM = PostAbsent::TERM;

	public const BY_MEMORY = 'memory';
	public const BY_AI     = 'ai';
	public const BY_CALLER = 'caller';

	/**
	 * The surfaces this swap writes on a post, in the order the plan lists them. `content` and `bricks` are the
	 * same surface seen twice: a post's document.
	 */
	public const SURFACES = array( 'title', 'excerpt', 'content', 'bricks', 'elementor', 'fields', 'seo', 'attributes' );

	/**
	 * And on a term: its name, its description and its own custom fields — exactly the set
	 * Frontend\TaxonomyTranslator::stringsFor() defines, which is the term's counterpart of
	 * Translate\Status::postHashes().
	 */
	public const TERM_SURFACES = array( 'name', 'description', 'fields' );

	/**
	 * What a surface's refusal reads like, one line each, with `%s` for the keys it names: what
	 * stands in the way differs per surface, and a person has to know which.
	 */
	private const REFUSALS = array(
		'content'    => 'the body holds text the swap cannot write from this post (%s)',
		'bricks'     => 'this Bricks page shows text the swap cannot write from this post (%s)',
		'elementor'  => 'this Elementor page shows text the swap cannot write from this post (%s)',
		'fields'     => 'custom fields hold text the swap cannot write back the way it was read (%s); only a free-text row stored as it is can swap',
		'seo'        => 'SEO text lives where the swap cannot write it back (%s); only a per-post field holding the template itself can swap',
		'attributes' => 'this product\'s attributes cannot be swapped (%s)',
	);

	/** @var \Closure(string,int):list<string> kind and id → the hashes that object owns */
	private readonly \Closure $owned;

	/** @var \Closure(list<string>,string,string,bool):array<int,?string>|null */
	private readonly ?\Closure $drafts;

	/** @var \Closure(int,list<string>):array<string,string> post id, hashes → hash => surface label */
	private readonly \Closure $surface_of;

	/** @var \Closure(int):string post id → '' | 'active' | 'below_floor' */
	private readonly \Closure $elementor_state;

	/**
	 * @param callable(string,int):list<string>                            $owned      what the object owns (Status::postHashes() without site-global rows, or SwapSources::termHashes())
	 * @param callable(list<string>,string,string,bool):array<int,?string>|null $drafts the AI drafter (texts, from, to, unattended); null = no drafts
	 * @param callable(int,list<string>):array<string,string>|null         $surface_of names the surface of a text the swap cannot write
	 * @param Status|null                                                  $status     the authority on a post's SEO text; null = a post with any refuses
	 * @param (callable(int):string)|null                                  $elementor_state override Elementor presence/floor probe in pure unit tests
	 */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly Hasher $hasher,
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly SwapWriter $writer,
		callable $owned,
		?callable $drafts = null,
		?callable $surface_of = null,
		private readonly ?Status $status = null,
		?callable $elementor_state = null
	) {
		$this->owned           = \Closure::fromCallable( $owned );
		$this->drafts          = null === $drafts ? null : \Closure::fromCallable( $drafts );
		$this->surface_of      = null === $surface_of
			? static fn( int $id, array $hashes ): array => array_fill_keys( $hashes, 'other' )
			: \Closure::fromCallable( $surface_of );
		$this->elementor_state = null === $elementor_state
			? static fn( int $id ): string => self::elementorState( $id )
			: \Closure::fromCallable( $elementor_state );
	}

	private static function elementorState( int $post_id ): string {
		if ( ! defined( 'ELEMENTOR_VERSION' ) && ! class_exists( '\Elementor\Plugin', false ) ) {
			return '';
		}
		if ( ! ElementorDocuments::rendersInsteadOfBlocks( $post_id ) ) {
			return '';
		}
		return ElementorDocuments::active() ? 'active' : 'below_floor';
	}

	/** Is an AI drafter wired? The automatic mode swaps only with one. */
	public function hasDrafts(): bool {
		return null !== $this->drafts;
	}

	/**
	 * The plan for one object.
	 *
	 * @param array<string,string> $texts      the caller's D texts, keyed by hash or by the L text
	 * @param bool                 $drafts     ask the AI drafter (when one is wired)
	 * @param bool                 $propose    false: only the units and the refusal (role_swap_available)
	 * @param bool                 $unattended nobody waits on this plan (the automatic swap, under
	 *                                         WP-cron): the drafter is told so, and asks the queue's
	 *                                         reasoning effort (AiTranslator::draftTexts)
	 * @return array{kind:string,id:int,from:string,to:string,fingerprint:string,refused:string,surfaces:array<string,list<string>>,units:array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}>,unsupported:array<string,string>,seen:int,elsewhere:int,shared:list<array<string,mixed>>,missing:int,complete:bool,at:string}
	 */
	public function build( string $kind, int $id, string $from, array $texts = array(), bool $drafts = true, bool $propose = true, bool $unattended = false ): array {
		$from     = Registry::sanitizeCode( $from );
		$def_code = $this->registry->default()['code'] ?? '';
		$plan     = array(
			'kind'        => $kind,
			'id'          => $id,
			'from'        => $from,
			'to'          => is_scalar( $def_code ) ? (string) $def_code : '',
			'fingerprint' => '',
			'refused'     => '',
			'surfaces'    => array(),
			'units'       => array(),
			'unsupported' => array(),
			'seen'        => 0,
			'elsewhere'   => 0,
			'shared'      => array(),
			'missing'     => 0,
			'complete'    => false,
			'at'          => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( self::KIND_POST !== $kind && self::KIND_TERM !== $kind ) {
			return array( 'refused' => sprintf( '"%s" is not an object that swaps roles; a post ("%s") and a term ("%s") do', $kind, self::KIND_POST, self::KIND_TERM ) ) + $plan;
		}
		$object = self::KIND_TERM === $kind ? SwapSources::term( $id ) : get_post( $id );
		if ( ! is_object( $object ) ) {
			return array( 'refused' => sprintf( self::KIND_TERM === $kind ? 'there is no term %d' : 'there is no post %d', $id ) ) + $plan;
		}
		if ( '' === $from || '' === $plan['to'] || $from === $plan['to'] || ! $this->registry->isEnabled( $from ) ) {
			return array( 'refused' => sprintf( '"%s" is not one of this site\'s languages other than its default, "%s"', $from, $plan['to'] ) ) + $plan;
		}
		$plan['fingerprint'] = self::fingerprintOf( $kind, $object );

		$read             = self::KIND_TERM === $kind ? $this->termUnits( $object ) : $this->units( $object );
		$plan['surfaces'] = $read['surfaces'];
		$plan['units']    = $read['units'];
		// What the page shows and does not own (a Bricks component, a template): listed, never a
		// refusal, and described only for a plan somebody will read — available() asks no detector.
		$plan['shared'] = $propose ? SwapSources::shared( $read['shared'] ) : $read['shared'];
		if ( '' !== $read['refused'] ) {
			return array( 'refused' => $read['refused'] ) + $plan;
		}
		$left = array_values( array_diff( ( $this->owned )( $kind, $id ), array_keys( $plan['units'] ) ) );
		// A row only the seam ever produced has no document behind it — a theme's comment form,
		// a share button, a footer line seen on this post's page. Nothing can write it, its
		// language is the theme's, and refusing over it would make almost every visited post
		// unswappable.
		$seen           = $this->tm->ownership()->onlySeenAmong( $left );
		$plan['seen']   = count( $seen );
		$left           = array_values( array_diff( $left, $seen ) );
		// A field value that is no language of this post — a choice's key or label, what an
		// attachment field expands into — is not a text to move (SwapWriter::METABOX_NOT_TEXT).
		$elsewhere         = array_values( array_intersect( $left, $read['elsewhere'] ) );
		$plan['elsewhere'] = count( $elsewhere );
		$left              = array_values( array_diff( $left, $elsewhere ) );
		if ( array() !== $left ) {
			$plan['unsupported'] = ( self::KIND_POST === $kind ? ( $this->surface_of )( $id, $left ) : array() ) + array_fill_keys( $left, 'other' );
			$labels              = array_count_values( array_values( $plan['unsupported'] ) );
			ksort( $labels );
			$named = array();
			foreach ( $labels as $label => $n ) {
				$named[] = $label . ' (' . $n . ')';
			}
			return array( 'refused' => sprintf( '%d text(s) of this %s live where the swap does not write yet: %s. Nothing is swapped rather than half the page', count( $left ), self::KIND_TERM === $kind ? 'term' : 'post', implode( ', ', $named ) ) ) + $plan;
		}
		if ( $propose ) {
			$plan['units'] = $this->propose( $plan['units'], $from, $plan['to'], $texts, $drafts, $unattended );
		}
		$plan['missing']  = self::missing( $plan );
		$plan['complete'] = 0 === $plan['missing'];
		return $plan;
	}

	/** Would a plan for this object be refused for a surface the swap cannot write? */
	public function available( string $kind, int $id, string $lang ): bool {
		return '' === $this->build( $kind, $id, $lang, array(), false, false )['refused'];
	}

	/**
	 * How many units still have no D text. A link is no language and never counts.
	 *
	 * @param array<string,mixed> $plan
	 */
	public static function missing( array $plan ): int {
		$n = 0;
		foreach ( (array) ( $plan['units'] ?? array() ) as $unit ) {
			if ( is_array( $unit ) && empty( $unit['url'] ) && ! is_string( $unit['proposal'] ?? null ) ) {
				++$n;
			}
		}
		return $n;
	}

	/* ----------------------------------------------------------------- units == */

	/**
	 * The units of the surfaces this swap writes, read by the writers themselves: a map that writes nothing and
	 * remembers what it was asked.
	 *
	 * @return array{surfaces:array<string,list<string>>,units:array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}>,refused:string,elsewhere:list<string>,shared:list<array{kind:string,id:string}>}
	 */
	private function units( object $post ): array {
		// Every value a writer is asked about, in the order it asks. An ArrayObject rather than a
		// reference so what the closure appends is a value with a type, here and for a reader.
		/** @var \ArrayObject<int,array{0:string,1:bool}> $seen */
		$seen   = new \ArrayObject();
		$record = static function ( string $value, bool $is_url = false ) use ( $seen ): ?string {
			$seen[] = array( $value, $is_url );
			return null;
		};
		/** @var array<string,list<string>> $surfaces */
		$surfaces = array();
		/** @var array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}> $units */
		$units     = array();
		$id        = (int) ( $post->ID ?? 0 );
		$refused   = '';
		$elsewhere = array();
		$shared    = array();
		$el_state  = ( $this->elementor_state )( $id );
		foreach ( self::SURFACES as $surface ) {
			$seen->exchangeArray( array() );
			$foreign = array();
			if ( 'title' === $surface ) {
				if ( AdminLabels::titleIsAdminLabel( $post ) ) {
					continue;
				}
				$this->writer->text( (string) ( $post->post_title ?? '' ), $record );
			} elseif ( 'excerpt' === $surface ) {
				if ( ! ClassicContent::excerptIsContent( $post ) ) {
					continue;
				}
				$this->writer->text( (string) ( $post->post_excerpt ?? '' ), $record );
			} elseif ( 'fields' === $surface ) {
				$read      = $this->writer->fields( SwapSources::fieldsOfPost( $id ), $record, SwapSources::fieldSchema( 'post', $id ) );
				$foreign   = $read['foreign'];
				$elsewhere = $read['elsewhere'];
			} elseif ( 'seo' === $surface ) {
				if ( null === $this->status ) {
					continue;
				}
				$seo     = SwapSources::seoOf( $id, $this->status );
				$foreign = $this->writer->seo( $seo['leaves'], $seo['owned'], $record )['foreign'];
			} elseif ( 'bricks' === $surface ) {
				// The mirror of the `content` branch below: a post Bricks renders owns its tree,
				// and a post it does not render has no tree to own.
				if ( ! BricksDocuments::rendersInsteadOfBlocks( $id ) ) {
					continue;
				}
				// Below the supported Bricks version, refuse rather than fall silent:
				// `rendersInsteadOfBlocks` answers yes there too, but the integration is off, so the
				// tree is neither collected nor served and must not be written. The page is still
				// made of that tree, so a swap of only the title and SEO would leave everything a
				// visitor reads in L.
				if ( ! BricksDocuments::active() ) {
					$refused = sprintf( self::REFUSALS['bricks'], sprintf( 'the Bricks integration is off on this site — it needs Bricks %s — so nothing here reads or writes this page\'s tree', BricksDocuments::MIN_VERSION ) );
					break;
				}
				$read    = $this->writer->bricks( SwapSources::bricksTrees( $id ), $record );
				$foreign = $read['foreign'];
				$shared  = $read['shared'];
			} elseif ( 'elementor' === $surface ) {
				if ( '' === $el_state ) {
					continue;
				}
				if ( 'below_floor' === $el_state ) {
					$refused = sprintf( self::REFUSALS['elementor'], sprintf( 'the Elementor integration is off on this site — it needs Elementor %s — so nothing here reads or writes this page\'s tree', ElementorDocuments::MIN_VERSION ) );
					break;
				}
				$read    = $this->writer->elementor( SwapSources::elementorTree( $id ), $record );
				$foreign = $read['foreign'];
				$shared  = array_merge( $shared, $read['shared'] );
			} elseif ( 'attributes' === $surface ) {
				$woo  = SwapSources::attributesOf( $post );
				$read = $this->writer->attributes( $woo['meta'], $woo['variations'], $record );
				if ( null === $read ) {
					$refused = sprintf( self::REFUSALS['attributes'], 'this product has variations, and a variation stores the value it was made with, not a reference to it' );
					break;
				}
			} else {
				// A post Bricks or Elementor renders owns its tree, not `post_content` (Status::ownHashes()).
				if ( BricksDocuments::rendersInsteadOfBlocks( $id ) || '' !== $el_state ) {
					continue;
				}
				$body = $this->writer->content( (string) ( $post->post_content ?? '' ), $record );
				if ( null === $body ) {
					$refused = 'the body does not come back byte for byte through WordPress\' block serializer, so it cannot be rewritten safely';
					break;
				}
				$foreign = $body['foreign'];
				// A writer splices from the end, so it is asked last unit first: read in document order.
				$document = (string) ( $post->post_content ?? '' );
				$at       = static fn( string $value ): int => false === strpos( $document, $value ) ? PHP_INT_MAX : (int) strpos( $document, $value );
				$ordered  = (array) $seen;
				usort( $ordered, static fn( array $a, array $b ): int => $at( (string) $a[0] ) <=> $at( (string) $b[0] ) );
				$seen->exchangeArray( $ordered );
			}
			if ( array() !== $foreign ) {
				$refused = sprintf( self::REFUSALS[ $surface ] ?? '%s', implode( ', ', $foreign ) );
				break;
			}
			$this->harvest( $surface, (array) $seen, $surfaces, $units );
		}
		// The excerpt nobody wrote: with no excerpt of its own, a template that prints the post's
		// excerpt (Etch's `this.excerpt`) prints the one WordPress derives from the body, and the
		// field walk collects it as the post's. It is no document text — the swapped body derives
		// the next one — so it must not refuse the swap. Hashed by the collector's own derivation.
		if ( $post instanceof \WP_Post ) {
			$derived = $this->extractor->unit( DynamicFields::generatedExcerpt( $post ) );
			if ( null !== $derived ) {
				$elsewhere[] = (string) $derived['hash'];
			}
		}
		return array(
			'surfaces'  => $surfaces,
			'units'     => $units,
			'refused'   => $refused,
			'elsewhere' => $elsewhere,
			'shared'    => $shared,
		);
	}

	/**
	 * The units of one term, read by the same writers that will write them: its name, its
	 * description and its own custom fields (Frontend\TaxonomyTranslator's set, the fields
	 * through the walk DynamicFields collects them with).
	 *
	 * The name and the description are one unit each, never spans of a body: that is how the
	 * term collector hashes them and how `get_term` serves them back.
	 *
	 * @return array{surfaces:array<string,list<string>>,units:array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}>,refused:string,elsewhere:list<string>,shared:list<array{kind:string,id:string}>}
	 */
	private function termUnits( object $term ): array {
		/** @var \ArrayObject<int,array{0:string,1:bool}> $seen */
		$seen   = new \ArrayObject();
		$record = static function ( string $value, bool $is_url = false ) use ( $seen ): ?string {
			$seen[] = array( $value, $is_url );
			return null;
		};
		/** @var array<string,list<string>> $surfaces */
		$surfaces = array();
		/** @var array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}> $units */
		$units     = array();
		$id        = (int) ( $term->term_id ?? 0 );
		$refused   = '';
		$elsewhere = array();
		foreach ( self::TERM_SURFACES as $surface ) {
			$seen->exchangeArray( array() );
			if ( 'fields' === $surface ) {
				$read      = $this->writer->fields( SwapSources::fieldsOfTerm( $id ), $record, SwapSources::fieldSchema( 'term', $id ) );
				$foreign   = $read['foreign'];
				$elsewhere = $read['elsewhere'];
				if ( array() !== $foreign ) {
					$refused = sprintf( self::REFUSALS['fields'], implode( ', ', $foreign ) );
					break;
				}
			} else {
				$this->writer->text( (string) ( $term->$surface ?? '' ), $record );
			}
			$this->harvest( $surface, (array) $seen, $surfaces, $units );
		}
		return array(
			'surfaces'  => $surfaces,
			'units'     => $units,
			'refused'   => $refused,
			'elsewhere' => $elsewhere,
			'shared'    => array(),
		);
	}

	/**
	 * What one surface's writer was asked about, as units of the plan — the half both readers
	 * above share, so a unit of a post and a unit of a term are the same shape by construction.
	 *
	 * @param list<array{0:string,1:bool}>                                                   $seen
	 * @param array<string,list<string>>                                                     $surfaces
	 * @param array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}> $units
	 */
	private function harvest( string $surface, array $seen, array &$surfaces, array &$units ): void {
		foreach ( $seen as [ $value, $is_url ] ) {
			$unit = $this->extractor->unit( (string) $value, (bool) $is_url );
			if ( null === $unit ) {
				continue;
			}
			$surfaces[ $surface ][]          = (string) $unit['hash'];
			$units[ (string) $unit['hash'] ] ??= array(
				'text'     => (string) $unit['skeleton'],
				// A link, or a unit with no words at all, is no language: kept as it is,
				// neither proposed nor required (noWords()).
				'url'      => (bool) $is_url || self::noWords( (string) $unit['skeleton'] ),
				'proposal' => null,
				'by'       => '',
				'why'      => '',
			);
		}
		if ( array() !== ( $surfaces[ $surface ] ?? array() ) ) {
			$surfaces[ $surface ] = array_values( array_unique( $surfaces[ $surface ] ) );
		}
	}

	/**
	 * A unit with no words: nothing but ⟦n⟧ tokens (dynamic tags, shortcodes) and markup —
	 * `<p>⟦0⟧</p> <p>⟦1⟧</p>`, `⟦0⟧ <span style="…">⟦1⟧</span> ⟦2⟧`. It has no language, so it is
	 * the same in every one and is never asked for nor counted as missing. Pure.
	 */
	public static function noWords( string $skeleton ): bool {
		$bare = (string) preg_replace( Hasher::TOKEN_RE, '', $skeleton );
		return 0 === Script::letterCount( (string) preg_replace( '/<[^>]*>/', '', $bare ) );
	}

	/**
	 * @param array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}> $units
	 * @param array<string,string>                                                           $texts
	 * @return array<string,array{text:string,url:bool,proposal:?string,by:string,why:string}>
	 */
	private function propose( array $units, string $from, string $to, array $texts, bool $drafts, bool $unattended ): array {
		// Every unit's memory match in one read (sourcesForTranslations()), not one per unit:
		// `text` has no index, so each lookup scans the translations table.
		$words = array();
		foreach ( $units as $hash => $unit ) {
			if ( ! $unit['url'] ) {
				$words[ $hash ] = $unit['text'];
			}
		}
		$sources = $this->tm->rows()->sourcesForTranslations( $words, $from );
		$ask     = array();
		foreach ( $units as $hash => $unit ) {
			if ( $unit['url'] ) {
				continue;
			}
			$source = $sources[ $hash ] ?? null;
			// The unit's own row answering with itself is no D text: its source is this L text.
			if ( null !== $source && ! Hasher::sameIdentity( $source, $unit['text'] ) ) {
				$units[ $hash ] = $this->offer( $unit, $source, self::BY_MEMORY );
			}
			if ( null === $units[ $hash ]['proposal'] ) {
				$ask[] = $hash;
			}
		}
		if ( $drafts && null !== $this->drafts && array() !== $ask ) {
			$answers = ( $this->drafts )( array_map( static fn( string $hash ): string => $units[ $hash ]['text'], $ask ), $from, $to, $unattended );
			foreach ( $ask as $i => $hash ) {
				$draft = $answers[ $i ] ?? null;
				if ( is_string( $draft ) ) {
					$units[ $hash ] = $this->offer( $units[ $hash ], $draft, self::BY_AI );
				}
			}
		}
		foreach ( $units as $hash => $unit ) {
			if ( $unit['url'] || null !== $unit['proposal'] ) {
				continue;
			}
			$text = $texts[ $hash ] ?? $texts[ $unit['text'] ] ?? null;
			if ( is_string( $text ) ) {
				$units[ $hash ] = $this->offer( $unit, $text, self::BY_CALLER );
			}
		}
		return $units;
	}

	/**
	 * @param array{text:string,url:bool,proposal:?string,by:string,why:string} $unit
	 * @return array{text:string,url:bool,proposal:?string,by:string,why:string}
	 */
	private function offer( array $unit, string $text, string $by ): array {
		[ $fitted, $why ] = self::fit( $this->extractor, $this->hasher, $unit['text'], $text );
		if ( null === $fitted ) {
			return array( 'why' => $by . ': ' . $why ) + $unit;
		}
		return array(
			'proposal' => $fitted,
			'by'       => $by,
			'why'      => '',
		) + $unit;
	}

	/**
	 * May this D text stand for this L text in the canonical document? The D text dressed in the
	 * L text's own tag bytes, or null and why. Pure.
	 *
	 * @return array{0:?string,1:string}
	 */
	public static function fit( Extractor $extractor, Hasher $hasher, string $source, string $proposal ): array {
		$text = trim( $proposal );
		if ( '' === $text ) {
			return array( null, 'empty' );
		}
		if ( str_contains( $text, '<!--' ) || str_contains( $text, '-->' ) ) {
			return array( null, 'an HTML comment has no place in a text' );
		}
		if ( array() !== $hasher->skeleton( $text )[1] ) {
			return array( null, 'an expression or a shortcode is written out; keep the source\'s ⟦n⟧ tokens instead' );
		}
		preg_match_all( Hasher::TOKEN_RE, $source, $want );
		preg_match_all( Hasher::TOKEN_RE, $text, $have );
		if ( $want[1] !== $have[1] ) {
			return array( null, 'the ⟦n⟧ tokens are not the source\'s, in the source\'s order' );
		}
		// A `{{binding}}` or a shortcode is already a ⟦n⟧ token (Hasher's EXPR_RE). A
		// `%%variable%%` is not: SEO plugins expand it after the template is handed back, so a
		// swapped SEO title must keep the source's variables. Same multiset rule as the memory's
		// save door (Seo\MetaTemplateTranslator), so the document never stores what the memory
		// would refuse.
		if ( ! MetaTemplateTranslator::variablesSurvive( $source, $text ) ) {
			return array( null, 'the %%variables%% are not the source\'s' );
		}
		$openers = null;
		$dressed = InlineHtml::withSourceTags( $source, $text, InlineHtml::parseOrder( InlineHtml::markOrder( $source, $text ) ), $openers );
		if ( null === $dressed || ! InlineHtml::structureSurvives( $source, $dressed ) ) {
			return array( null, 'the marks are not the source\'s' );
		}
		// The words a source marks `translate="no"` (or `notranslate`, `zl-notranslate`) inside a
		// sentence are written back as the source writes them, as the served page does
		// (InlineHtml::keepWritten()): the document keeps its brand, not the brand's translation.
		$dressed = InlineHtml::keepWritten( $source, $dressed, $openers );
		if ( null === $extractor->unit( $dressed ) ) {
			return array( null, 'not a text the plugin translates' );
		}
		return array( $dressed, '' );
	}

	/* -------------------------------------------------------- the proposal == */

	/**
	 * What the document is now: a proposal and an undo are only good for these bytes. Every surface the
	 * swap writes, the slug included, so an undo never overwrites a later edit. `_edit_lock` is left out:
	 * it changes whenever the editor opens, and would expire every proposal.
	 */
	public static function fingerprint( object $post ): string {
		return md5( (string) ( $post->post_title ?? '' ) . "\0" . (string) ( $post->post_excerpt ?? '' ) . "\0" . (string) ( $post->post_content ?? '' ) . "\0" . (string) ( $post->post_name ?? '' ) . "\0" . self::surfacePrint( $post ) );
	}

	/** The fingerprint of whichever object this kind names. */
	public static function fingerprintOf( string $kind, object $object ): string {
		return self::KIND_TERM === $kind ? self::termFingerprint( $object ) : self::fingerprint( $object );
	}

	/**
	 * What a term is now: its name, its description, its slug and its own field rows — the four
	 * things a term swap writes, and therefore the four an undo would put back.
	 */
	public static function termFingerprint( object $term ): string {
		return md5(
			(string) ( $term->name ?? '' ) . "\0" . (string) ( $term->description ?? '' ) . "\0" . (string) ( $term->slug ?? '' ) . "\0"
			. md5( serialize( SwapSources::fieldRows( 'term', (int) ( $term->term_id ?? 0 ) ) ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashed, never read back; see surfacePrint().
		);
	}

	/** The meta surfaces of fingerprint(), read the way the writers read them. */
	private static function surfacePrint( object $post ): string {
		$id = (int) ( $post->ID ?? 0 );
		return md5(
			serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashed, never read back; unlike wp_json_encode() it cannot answer false on a byte sequence that is not UTF-8, and a fingerprint that silently became '' would stop expiring anything.
				array(
					SwapSources::fieldRows( 'post', $id ),
					SwapSources::seoLeaves( $id ),
					SwapSources::attributeMeta( $post ),
					// The Bricks trees, like every surface here: an undo puts them back, and must
					// not do so over a builder save made since the swap.
					SwapSources::bricksTrees( $id ),
					SwapSources::elementorRaw( $id ),
				)
			)
		);
	}

	public static function optionName( string $kind, int $id ): string {
		return Persisted::SWAP . $kind . '_' . $id;
	}

	/**
	 * Keep a plan for review. Not autoloaded: it is read on one screen, for one object.
	 *
	 * @param array<string,mixed> $plan
	 */
	public static function store( array $plan ): bool {
		$refused = isset( $plan['refused'] ) && is_scalar( $plan['refused'] ) ? (string) $plan['refused'] : '';
		$id      = isset( $plan['id'] ) && is_numeric( $plan['id'] ) ? (int) $plan['id'] : 0;
		if ( '' !== $refused || $id <= 0 ) {
			return false;
		}
		$kind = isset( $plan['kind'] ) && is_scalar( $plan['kind'] ) ? (string) $plan['kind'] : '';
		return update_option( self::optionName( $kind, $id ), $plan, false );
	}

	/**
	 * The kept proposal for an object, or null: none, or its document changed since (and then
	 * it is gone). What the notice shows.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function proposal( string $kind, int $id ): ?array {
		$plan = get_option( self::optionName( $kind, $id ), null );
		if ( ! is_array( $plan ) ) {
			return null;
		}
		$object = self::KIND_TERM === $kind ? SwapSources::term( $id ) : ( self::KIND_POST === $kind ? get_post( $id ) : null );
		if ( ! is_object( $object ) || self::fingerprintOf( $kind, $object ) !== (string) ( $plan['fingerprint'] ?? '' ) ) {
			self::forget( $kind, $id );
			return null;
		}
		return $plan;
	}

	public static function forget( string $kind, int $id ): void {
		delete_option( self::optionName( $kind, $id ) );
	}

	/* ------------------------------------------------------ the refusal's words == */

	/**
	 * What each text the swap cannot write is — for the refusal, so a person knows what stands
	 * in the way. The production `$surface_of`.
	 *
	 * @param list<string> $hashes
	 * @return array<string,string> hash => seo | fields | attributes | observed | bricks | other
	 */
	public static function surfacesOf( int $post_id, array $hashes, Status $status, TranslationMemory $tm, Extractor $extractor ): array {
		$post    = get_post( $post_id );
		$default = BricksDocuments::rendersInsteadOfBlocks( $post_id )
			? 'bricks'
			: ( '' !== self::elementorState( $post_id ) ? 'elementor' : 'other' );
		$out     = array_fill_keys( $hashes, $default );
		$named = array(
			'observed'   => $tm->ownership()->observedForPost( $post_id ),
			'fields'     => array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', (array) get_post_meta( $post_id, DynamicFields::HASHES_META, true ) ),
			'attributes' => $post instanceof \WP_Post ? array_keys( WooAttributes::productUnits( $post, $extractor ) ) : array(),
			'seo'        => array_keys( $status->seoRoles( $post_id ) ),
		);
		foreach ( $named as $label => $found ) {
			foreach ( $found as $hash ) {
				if ( isset( $out[ (string) $hash ] ) ) {
					$out[ (string) $hash ] = $label;
				}
			}
		}
		return $out;
	}
}

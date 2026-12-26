<?php
/**
 * A finished page cut into the units a reader sees, as spans (so a descending splice leaves the rest byte for
 * byte).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\NoTranslate;

/**
 * @phpstan-type BoxFields array{start:int,end:int,first:?int,last:?int,letters:bool,tokens:list<string>}
 * @phpstan-type KidBox array{start:int,end:int,first:?int,last:?int,letters:bool,tokens:list<string>,depth:int,loose:bool,kids:list<mixed>,kid:null}
 * @phpstan-type RunBox array{start:int,end:int,first:?int,last:?int,letters:bool,tokens:list<string>,depth:int,loose:bool,kids:list<KidBox>,kid:?KidBox}
 */
final class Segmenter {

	/** Block-level tags a PAGE has and a classic body does not. Added to `ClassicContent::boundaryTags()`; see the class docblock, point 2. */
	private const PAGE_BREAK_TAGS = array(
		'html', 'head', 'body', 'title', 'meta', 'link', 'base',
		'legend', 'button', 'label', 'option', 'optgroup', 'select', 'datalist',
		'iframe', 'canvas', 'object', 'embed', 'dialog', 'menu', 'hgroup', 'search',
		'video', 'audio', 'picture', 'track',
	);

	/** Opaque on a page as well as in a body: `ClassicContent::opaqueTags()` plus these. */
	private const PAGE_OPAQUE_TAGS = array( 'noscript', 'template', 'math' );

	/**
	 * Opaque tags whose text lives INSIDE the tag token (RAWTEXT / RCDATA), so the tokenizer never emits a `#text`
	 * for them and there is no subtree to skip past.
	 *
	 * @var array<string,true>
	 */
	private const SELF_CONTAINED = array( 'script' => true, 'style' => true, 'textarea' => true, 'title' => true );

	/** Refused by id, not through the exclusion list (L12174): the admin bar is not the site's text (menus, our chip, the editor's name). */
	private const REFUSED_IDS = array( 'wpadminbar' => true );

	/**
	 * HTML void elements: an opener with no closer, so they never open a subtree.
	 *
	 * @var array<string,true>
	 */
	public const VOID = array(
		'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true, 'hr' => true, 'img' => true,
		'input' => true, 'link' => true, 'meta' => true, 'source' => true, 'track' => true, 'wbr' => true,
	);

	/** The attributes a reader reads. */
	public const ATTRS = array( 'alt', 'title', 'placeholder', 'aria-label' );

	/**
	 * EVERY ATTRIBUTE THIS PASS READS, and the only ones read(): the refusals (`translate`,
	 * `class`, `id`), the hidden input's `type`, a prose meta's `property`, `name` and
	 * `content`, and ATTRS.
	 */
	private const READ = array(
		'translate'   => true,
		'class'       => true,
		'id'          => true,
		'type'        => true,
		'property'    => true,
		'name'        => true,
		'content'     => true,
		'alt'         => true,
		'title'       => true,
		'placeholder' => true,
		'aria-label'  => true,
		'itemprop'    => true,
		'itemtype'    => true,
	);

	/** `<meta>` keys whose `content` is prose. */
	private const PROSE_META = '/^(og:(description|site_name|image:alt)|twitter:description|description)$/i';

	/**
	 * The shipped exclusions — screen-reader and skip-link chrome, under the class names
	 * WordPress, themes and the big CSS frameworks print it with. Deliberately generic:
	 * every one means «this text is here for the machine, not for the reader» on every site.
	 */
	public const DEFAULT_EXCLUSIONS = array(
		'.skip-link',
		'.screen-reader-text',
		'.sr-only',
		'.visually-hidden',
	);

	/**
	 * Cookie-banner cells that print raw technical cookie names (e.g. `bmsession`, `mhcookie`,
	 * `PHPSESSID`). Checked alongside REFUSED_IDS without cluttering Settings → Content's list.
	 *
	 * @var array<string,true>
	 */
	private const COOKIE_NAME_CLASSES = array(
		'mhcookie-group--list-name' => true,
		'cmplz-cookie-name'         => true,
		'cky-cookie-des-table-name' => true,
		'cli-cookie-name'           => true,
		'moove-gdpr-cookie-name'    => true,
	);

	/** Elements that hold what visitors wrote (comment lists, review widgets, plus schema.org microdata via isUserContentRegion()). */
	public const USER_CONTENT_CLASSES = array( 'comment-list', 'commentlist', 'wp-block-comment-template', 'wpsr-review-template', 'ti-review-item', 'glsr-review' );

	/** A body element that holds paragraphs, rather than being one (Seam\SeeOriginal goes inside it). */
	public const USER_CONTENT_CONTAINERS = array( 'div', 'section', 'article', 'li', 'blockquote', 'figure' );

	/** The body of one review or comment, inside a USER_CONTENT_CLASSES element. */
	public const USER_CONTENT_BODIES = array( 'comment-content', 'wp-block-comment-content', 'description', 'wpsr-review-content', 'ti-review-content', 'glsr-review-content' );

	/** @var array<string,true> */
	private const USER_CONTENT_CLASS_MAP = array(
		'comment-list' => true, 'commentlist' => true, 'wp-block-comment-template' => true,
		'wpsr-review-template' => true, 'ti-review-item' => true, 'glsr-review' => true,
	);

	/** @var array<string,true> */
	private const USER_CONTENT_CONTAINER_MAP = array( 'div' => true, 'section' => true, 'article' => true, 'li' => true, 'blockquote' => true, 'figure' => true );

	/** @var array<string,true> */
	private const USER_CONTENT_BODY_MAP = array(
		'comment-content' => true, 'wp-block-comment-content' => true, 'description' => true,
		'wpsr-review-content' => true, 'ti-review-content' => true, 'glsr-review-content' => true,
	);

	/**
	 * [tag ('' = any), class] — null until a pass first asks (resolved()).
	 *
	 * @var array<int,array{0:string,1:string}>|null
	 */
	private ?array $exclusions = null;

	/** @var array<string,true> Excluded classes matching any tag, built alongside $exclusions. */
	private array $excl_any = array();

	/** @var array<string,array<string,true>> tag => excluded classes, built alongside $exclusions. */
	private array $excl_by_tag = array();

	/**
	 * The list the caller handed over, or null: the site's, asked when a pass first needs it.
	 *
	 * @var array<int,string>|null
	 */
	private readonly ?array $given;

	/** Whether what visitors wrote is told apart (USER_CONTENT_CLASSES, isUserContentRegion()). */
	private bool $user_content = true;

	/** @var array<string,true> */
	private array $break;

	/** @var array<string,true> */
	private array $opaque;

	/**
	 * @param array<int,string>|null $exclusions `tag.class` / `.class` entries;
	 *                                          null asks the filter for the site's list.
	 */
	public function __construct( ?array $exclusions = null ) {
		$this->break  = array_fill_keys( array_merge( ClassicContent::boundaryTags(), self::PAGE_BREAK_TAGS ), true );
		$this->opaque = array_fill_keys( array_merge( ClassicContent::opaqueTags(), self::PAGE_OPAQUE_TAGS ), true );
		$this->given  = $exclusions;
	}

	/**
	 * The exclusions this segmenter applies, as parsed — an input of every pass, so the
	 * HTML seam's memo keys on it (Seam\PassMemo).
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public function exclusions(): array {
		return $this->resolved();
	}

	/**
	 * The site's exclusion and visitor-content filters, asked at the first pass, not at build:
	 * the seam is built at `plugins_loaded`, before the theme's functions.php (L20980).
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private function resolved(): array {
		if ( null !== $this->exclusions ) {
			return $this->exclusions;
		}
		$exclusions = self::parseExclusions( $this->given ?? self::siteExclusions() );
		if ( null === $this->given && function_exists( 'apply_filters' ) ) {
			/**
			 * Whether the HTML seam tells what visitors wrote — reviews and comments — apart from the page's own text:
			 * collected site-wide, counted by no page, translated by the AI from the language each is written in.
			 *
			 * @param bool $apart True by default.
			 */
			$this->user_content = (bool) Hooks::filter( 'zero_lingua/html_seam_visitor_content', \ZeroLingua\Core\SiteOptions::visitorApart() );
		}
		$this->excl_any    = array();
		$this->excl_by_tag = array();
		foreach ( $exclusions as $entry ) {
			if ( '' === $entry[0] ) {
				$this->excl_any[ $entry[1] ] = true;
			} else {
				$this->excl_by_tag[ $entry[0] ][ $entry[1] ] = true;
			}
		}
		if ( $this->user_content ) {
			// Part of what a pass is keyed on (Seam\PassMemo), as the class entries are.
			$exclusions[] = array( '', '@user-content' );
		}
		return $this->exclusions = $exclusions;
	}

	/**
	 * The site's exclusion list.
	 *
	 * @return array<int,string>
	 */
	public static function siteExclusions(): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return self::DEFAULT_EXCLUSIONS;
		}
		/**
		 * Elements the HTML seam neither translates nor collects, as `tag.class` or `.class` entries. NOT a CSS
		 * selector engine — see Seam\Segmenter's docblock. An entry excludes the element AND its whole subtree.
		 *
		 * @param array<int,string> $exclusions The shipped defaults.
		 */
		// The site owner's own entries (Settings → content, Core\SiteOptions) ride on top of
		// the shipped list, so a switch in the drawer can never re-open the chrome.
		$shipped = function_exists( 'get_option' ) ? array_merge( self::DEFAULT_EXCLUSIONS, \ZeroLingua\Core\SiteOptions::seamExclusions() ) : self::DEFAULT_EXCLUSIONS;
		/** @var mixed $list A filter answers whatever somebody wrote; the guard below is real. */
		$list = Hooks::filter( 'zero_lingua/html_seam_exclusions', $shipped );
		if ( ! is_array( $list ) ) {
			// A filter that answered something that is not a list has not narrowed the
			// seam, it has broken its own return contract — so the SHIPPED defaults
			// stand. Casting instead would turn a stray string into a one-entry list
			// that matches nothing, i.e. silently drop the chrome exclusions too.
			return self::DEFAULT_EXCLUSIONS;
		}
		return array_values( array_filter( array_map( 'strval', $list ) ) );
	}

	/**
	 * Every segment of the page, in document order.
	 *
	 * @param (\Closure(Tokens):void)|null $on_link
	 * @return array<int,array<string,mixed>>
	 */
	public function segments( string $html, ?\Closure $on_link = null ): array {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return array();
		}
		$this->resolved(); // …and with them, whether visitors' words go apart
		$has_zl_text = str_contains( $html, 'data-zl-text-' );
		$processor   = new Tokens( $html );
		$segments    = array();
		/** @var RunBox|null $run */
		$run       = null;
		$skip      = null;
		$open      = '';
		$in_head   = false;
		// What visitors wrote: the element that holds reviews or comments, and the body of one
		// inside it — each [tag, depth by name], and for the body where its segments begin.
		$region = null;
		$body   = null;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#tag' === $type ) {
				$tag    = strtolower( (string) $processor->get_tag() );
				$closer = $processor->is_tag_closer();
				$void   = isset( self::VOID[ $tag ] );

				if ( null !== $on_link && ! $closer && ( 'a' === $tag || 'area' === $tag ) ) {
					$on_link( $processor );
				}

				if ( null !== $skip ) {
					// Depth by NAME rather than by a real element stack: the tag processor
					// does not balance, and a name counter is exact for the shape that
					// matters (a `div` inside an excluded `div`) and harmless otherwise.
					if ( $tag === $skip['tag'] ) {
						if ( $closer ) {
							if ( 0 === $skip['depth'] ) {
								$skip = null;
							} else {
								--$skip['depth'];
							}
						} elseif ( ! $void ) {
							++$skip['depth'];
						}
					}
					continue;
				}

				if ( 'head' === $tag ) {
					self::flush( $html, $run, $open, $segments );
					$in_head = ! $closer;
					continue;
				}
				if ( 'body' === $tag && ! $closer ) {
					$in_head = false;
				}

				// THE BODY AND THE REGION CLOSE (or nest) by name, before anything else reads the tag.
				if ( null !== $body && $tag === $body['tag'] && ! $void ) {
					if ( ! $closer ) {
						++$body['depth'];
					} elseif ( 0 === $body['depth'] ) {
						self::flush( $html, $run, $open, $segments );
						// Where the body ends — past its closing tag — for what the page adds after
						// a translated one (Seam\SeeOriginal).
						[ $close_at, $close_len ] = $processor->span();
						for ( $k = $body['from']; $k < count( $segments ); $k++ ) {
							$segments[ $k ]['ugc']       = true;
							$segments[ $k ]['ugc_after'] = $close_at + $close_len;
							// …and inside it, before its closing tag, when the body is a container
							// whose paragraphs the theme styles: what is added there wears them.
							if ( isset( self::USER_CONTENT_CONTAINER_MAP[ $tag ] ) ) {
								$segments[ $k ]['ugc_inside'] = $close_at;
							}
						}
						$body = null;
					} else {
						--$body['depth'];
					}
				}
				if ( null !== $region && $tag === $region['tag'] && ! $void ) {
					if ( ! $closer ) {
						++$region['depth'];
					} elseif ( 0 === $region['depth'] ) {
						self::flush( $html, $run, $open, $segments );
						$region = null;
					} else {
						--$region['depth'];
					}
				}

				if ( $closer ) {
					if ( isset( $this->break[ $tag ] ) ) {
						self::flush( $html, $run, $open, $segments );
						continue;
					}
					[ $start, $length ] = $processor->span();
					if ( $start >= 0 ) {
						self::inline( $run, $start, $length, true, $void );
					}
					continue;
				}

				if ( isset( $this->opaque[ $tag ] ) ) {
					self::flush( $html, $run, $open, $segments );
					if ( ! $void && ! isset( self::SELF_CONTAINED[ $tag ] ) ) {
						$skip = array(
							'tag'   => $tag,
							'depth' => 0,
						);
					}
					continue;
				}

				// ONE READ OF THE TAG'S ATTRIBUTES, and only of the ones it carries: asking
				// get_attribute() per rule on every opening tag dominates the segmentation.
				$read = self::read( $processor, $has_zl_text );

				if ( array() !== $read ) {
					$classes = isset( $read['class'] ) ? self::classMap( $read ) : array();
					if (
						self::refuses( $read )
						|| self::refusedById( $read )
						|| ( array() !== $classes && ( self::hasClass( $classes, self::COOKIE_NAME_CLASSES ) || $this->isExcluded( $classes, $tag ) ) )
					) {
						self::flush( $html, $run, $open, $segments );
						if ( ! $void && ! isset( self::SELF_CONTAINED[ $tag ] ) ) {
							$skip = array(
								'tag'   => $tag,
								'depth' => 0,
							);
						}
						continue;
					}

					// …AND OPEN: a region (the element that holds reviews), a body inside it, or a body
					// marked on its own (`itemprop="reviewBody"`), which is both at once.
					if ( ! $void && $this->user_content && null === $body && ( array() !== $classes || isset( $read['itemprop'] ) || isset( $read['itemtype'] ) ) ) {
						$is_body = self::isUserContentBody( $read, $classes, null !== $region );
						if ( null === $region && ( $is_body || $this->isUserContentRegion( $read, $classes ) ) ) {
							self::flush( $html, $run, $open, $segments );
							$region = array(
								'tag'   => $tag,
								'depth' => 0,
							);
						}
						if ( $is_body ) {
							self::flush( $html, $run, $open, $segments );
							$body = array(
								'tag'   => $tag,
								'depth' => 0,
								'from'  => count( $segments ),
							);
						}
					}
				}

				if ( isset( $this->break[ $tag ] ) ) {
					self::flush( $html, $run, $open, $segments );
					$open = $tag;
					if ( array() === $read ) {
						continue;
					}
					if ( 'meta' === $tag ) {
						if ( isset( $read['content'] ) && ( isset( $read['property'] ) || isset( $read['name'] ) ) ) {
							[ $start, $length ] = $processor->span();
							if ( $start >= 0 ) {
								self::pushMeta( $read, $html, $start, $length, $segments );
							}
						}
						continue;
					}
					if ( ! $in_head && ( null === $region || null !== $body ) && ( 'input' !== $tag || ! isset( $read['type'] ) || 'hidden' !== strtolower( (string) $read['type'] ) ) ) {
						self::pushTagAttrs( $read, $processor, $html, $tag, $has_zl_text, $segments );
					}
					continue;
				}

				[ $start, $length ] = $processor->span();
				if ( $start < 0 ) {
					continue;
				}
				self::inline( $run, $start, $length, false, $void );

				if ( array() !== $read && ! $in_head && ( null === $region || null !== $body ) && ( 'input' !== $tag || ! isset( $read['type'] ) || 'hidden' !== strtolower( (string) $read['type'] ) ) ) {
					self::pushTagAttrs( $read, $processor, $html, $tag, $has_zl_text, $segments, $start, $length );
				}
				continue;
			}

			if ( '#text' === $type ) {
				if ( null !== $skip || $in_head || ( null !== $region && null === $body ) ) {
					continue;
				}
				[ $start, $length ] = $processor->span();
				if ( $start >= 0 ) {
					self::text( $run, $html, $start, $length );
				}
				continue;
			}

			if ( null !== $skip ) {
				continue;
			}
			// An HTML COMMENT does not break a unit — `ClassicContent` masks comments at
			// their own length precisely so the text on both sides stays one piece, and
			// the two cutters have to agree. Everything else that is neither a tag nor
			// text (a doctype, CDATA, a funky comment) closes the run.
			if ( '#comment' === $type ) {
				[ $start, $length ] = $processor->span();
				if ( $start >= 0 ) {
					self::inline( $run, $start, $length, false, true );
				}
				continue;
			}
			self::flush( $html, $run, $open, $segments );
		}
		self::flush( $html, $run, $open, $segments );

		return $segments;
	}

	/**
	 * The attributes of the current opening tag this pass reads (READ), each as
	 * get_attribute() answers it — a string, or true for a bare attribute — and only
	 * the ones the tag carries: an attribute it does not carry is absent here, which
	 * is what get_attribute()'s null said. Names come back lower-cased, the form
	 * get_attribute() compares in.
	 *
	 * @return array<string,string|true>
	 */
	private static function read( Tokens $processor, bool $has_zl_text ): array {
		$names = $processor->get_attribute_names_with_prefix( '' );
		if ( null === $names || array() === $names ) {
			return array();
		}
		$out = array();
		foreach ( $names as $name ) {
			$key = (string) $name;
			if ( isset( self::READ[ $key ] ) || ( $has_zl_text && str_starts_with( $key, 'data-zl-text-' ) && \ZeroLingua\Translate\Extractor::isZlTextAttr( $key ) ) ) {
				$value = $processor->get_attribute( $key );
				if ( null !== $value ) {
					$out[ $key ] = $value;
				}
			}
		}
		return $out;
	}

	/**
	 * `translate="no"`, or the `notranslate` class Google's translator reads beside it, or the
	 * plugin's own `zl-notranslate` — the one reading the block walkers ask of a stored tree too
	 * (Translate\NoTranslate::says()), so the finished page and the tree it was rendered from
	 * cannot disagree about what is out.
	 *
	 * @param array<string,string|true> $read
	 */
	private static function refuses( array $read ): bool {
		return NoTranslate::says( $read['translate'] ?? null, $read['class'] ?? null );
	}

	/**
	 * One of the ids the seam refuses outright — see `REFUSED_IDS`. Asked of every opening tag, and it costs
	 * nothing to: a lookup in the attributes read() has already read for the tag.
	 *
	 * @param array<string,string|true> $read
	 */
	private static function refusedById( array $read ): bool {
		$id = $read['id'] ?? null;
		return is_string( $id ) && isset( self::REFUSED_IDS[ strtolower( trim( $id ) ) ] );
	}

	/**
	 * Lower-cased class tokens of an opening tag, split once and shared by every class rule.
	 *
	 * @param array<string,string|true> $read
	 * @return array<string,true>
	 */
	private static function classMap( array $read ): array {
		$class = is_string( $read['class'] ?? null ) ? trim( $read['class'] ) : '';
		if ( '' === $class ) {
			return array();
		}
		$lower = strtolower( $class );
		if ( false === strpbrk( $lower, " \t\n\r\f\v" ) ) {
			return array( $lower => true );
		}
		$parts = false === strpbrk( $lower, "\t\n\r\f\v" ) ? explode( ' ', $lower ) : ( preg_split( '/\s+/', $lower, -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		$map   = array();
		foreach ( $parts as $t ) {
			if ( '' !== $t ) {
				$map[ $t ] = true;
			}
		}
		return $map;
	}

	/**
	 * Does this opening tag match one of the site's `tag.class` / `.class` entries?
	 *
	 * @param array<string,true> $classes
	 */
	private function isExcluded( array $classes, string $tag ): bool {
		if ( array() !== $this->excl_any && self::hasClass( $classes, $this->excl_any ) ) {
			return true;
		}
		return isset( $this->excl_by_tag[ $tag ] ) && self::hasClass( $classes, $this->excl_by_tag[ $tag ] );
	}

	/**
	 * A REGION OF WHAT VISITORS WROTE: one of USER_CONTENT_CLASSES, or schema.org microdata that
	 * says «review» or «comment» — `itemtype="…schema.org/Review"` (or `Comment`), `itemprop=
	 * "review"` / `"comment"` — the one signal that holds across plugins, including the next one.
	 *
	 * @param array<string,string|true> $read
	 * @param array<string,true>        $classes
	 */
	private function isUserContentRegion( array $read, array $classes ): bool {
		if ( isset( $read['itemtype'] ) && is_string( $read['itemtype'] ) && 1 === preg_match( '#schema\.org/(?:user)?(?:review|comment)\b#i', $read['itemtype'] ) ) {
			return true;
		}
		if ( isset( $read['itemprop'] ) && is_string( $read['itemprop'] ) && 1 === preg_match( '/(?:^|\s)(?:review|comment)(?:\s|$)/i', $read['itemprop'] ) ) {
			return true;
		}
		return array() !== $classes && self::hasClass( $classes, self::USER_CONTENT_CLASS_MAP );
	}

	/**
	 * THE BODY OF ONE REVIEW OR COMMENT: `itemprop="reviewBody"` / `"commentText"` anywhere, and
	 * inside a region also `itemprop="text"` / `"description"` or one of USER_CONTENT_BODIES.
	 *
	 * @param array<string,string|true> $read
	 * @param array<string,true>        $classes
	 */
	private static function isUserContentBody( array $read, array $classes, bool $in_region ): bool {
		if ( isset( $read['itemprop'] ) && is_string( $read['itemprop'] ) && 1 === preg_match( $in_region ? '/(?:^|\s)(?:reviewbody|commenttext|text|description)(?:\s|$)/i' : '/(?:^|\s)(?:reviewbody|commenttext)(?:\s|$)/i', $read['itemprop'] ) ) {
			return true;
		}
		return $in_region && array() !== $classes && self::hasClass( $classes, self::USER_CONTENT_BODY_MAP );
	}

	/**
	 * @param array<string,true> $classes
	 * @param array<string,true> $target
	 */
	private static function hasClass( array $classes, array $target ): bool {
		foreach ( $classes as $token => $_ ) {
			if ( isset( $target[ $token ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int,string> $entries
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function parseExclusions( array $entries ): array {
		$out = array();
		foreach ( $entries as $entry ) {
			// Exactly two shapes, and anything else is DROPPED rather than
			// half-honoured: an entry somebody wrote as a real CSS selector
			// (`.card > .label`) must not silently match something wider than they
			// asked for.
			if ( 1 === preg_match( '/^([a-z][a-z0-9-]*)?\.([a-z0-9_-]+)$/', strtolower( trim( $entry ) ), $m ) ) {
				$out[] = array( $m[1], $m[2] );
			}
		}
		return $out;
	}

	/**
	 * Extend the current inline run, keeping the depth-0 child bookkeeping rule 4 needs.
	 *
	 * @param RunBox|null $run
	 * @param-out RunBox  $run
	 */
	private static function inline( ?array &$run, int $start, int $length, bool $closer, bool $void ): void {
		$run ??= self::newBox( $start );
		$end   = $start + $length;

		$run['end'] = $end;
		if ( $void ) {
			if ( null !== $run['kid'] ) {
				$run['kid']['end'] = $end;
			}
			return;
		}
		if ( ! $closer ) {
			if ( 0 === $run['depth'] ) {
				$run['kid'] = self::newBox( $start );
			}
			++$run['depth'];
			if ( null !== $run['kid'] ) {
				$run['kid']['end'] = $end;
			}
			return;
		}
		$run['depth'] = max( 0, $run['depth'] - 1 );
		if ( null !== $run['kid'] ) {
			$run['kid']['end'] = $end;
			if ( 0 === $run['depth'] ) {
				$run['kids'][] = $run['kid'];
				$run['kid']    = null;
			}
		}
	}

	/**
	 * Fold one text token into the run — and into the depth-0 child that contains
	 * it, if any.
	 *
	 * @param RunBox|null $run
	 * @param-out RunBox  $run
	 */
	private static function text( ?array &$run, string $html, int $start, int $length ): void {
		$run ??= self::newBox( $start );
		$raw   = substr( $html, $start, $length );
		$end   = $start + $length;

		$run['end'] = $end;
		if ( null !== $run['kid'] ) {
			$run['kid']['end'] = $end;
		}
		$ltrimmed = ltrim( $raw );
		if ( '' === $ltrimmed ) {
			return;
		}
		$rtrimmed = rtrim( $raw );
		$lead     = $length - strlen( $ltrimmed );
		$trail    = $length - strlen( $rtrimmed );
		$first    = $start + $lead;
		$last     = $end - $trail;
		$trimmed  = ( 0 === $lead && 0 === $trail ) ? $raw : substr( $raw, $lead, $length - $lead - $trail );
		// Decoded once: `&mdash;` spells letters only as bytes, and served texts are characters.
		$token = str_contains( $trimmed, '&' ) ? trim( html_entity_decode( $trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : $trimmed;
		$needs = ! $run['letters'] || ( null !== $run['kid'] && ! $run['kid']['letters'] );
		$alpha = $needs && ( false !== strpbrk( $token, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ' ) || 1 === preg_match( '/\p{L}/u', $token ) );

		if ( null === $run['kid'] ) {
			// Non-blank text OUTSIDE every inline element: this run is prose, so rule 4
			// does not apply to it however many elements it also contains.
			$run['loose'] = true;
		} else {
			$run['kid']['first']   ??= $first;
			$run['kid']['last']      = $last;
			$run['kid']['letters']   = $run['kid']['letters'] || $alpha;
			$run['kid']['tokens'][]  = $token;
		}
		// The run's own bounds widen either way: they are what a single-unit run is
		// trimmed to, and `last` is the last NON-BLANK token, not the last one
		// bearing letters (class docblock, point 5).
		$run['first']   ??= $first;
		$run['last']      = $last;
		$run['letters']   = $run['letters'] || $alpha;
		$run['tokens'][]  = $token;
	}

	/** @return array{start:int,end:int,first:null,last:null,letters:false,tokens:array{},depth:0,loose:false,kids:array{},kid:null} */
	private static function newBox( int $start ): array {
		return array(
			'start'   => $start,
			'end'     => $start,
			'first'   => null,
			'last'    => null,
			'letters' => false,
			'tokens'  => array(),
			'depth'   => 0,
			'loose'   => false,
			'kids'    => array(),
			'kid'     => null,
		);
	}

	/**
	 * Close the current run: one unit, or — under rule 4 — one unit per inline
	 * child.
	 *
	 * @param RunBox|null                    $run
	 * @param-out null                       $run
	 * @param array<int,array<string,mixed>> $segments
	 */
	private static function flush( string $html, ?array &$run, string $open, array &$segments ): void {
		if ( null === $run ) {
			return;
		}
		$closed = $run;
		$run    = null;

		if ( null !== $closed['kid'] ) {
			// An inline element the document never closed. Take what it holds anyway —
			// dropping it would lose real text to somebody else's stray `<span>`.
			$closed['kids'][] = $closed['kid'];
		}
		if ( ! $closed['loose'] && count( $closed['kids'] ) >= 2 ) {
			foreach ( $closed['kids'] as $kid ) {
				self::push( $segments, $open, $html, $kid );
			}
			return;
		}
		self::push( $segments, $open, $html, $closed );
	}

	/**
	 * @param array<int,array<string,mixed>> $segments
	 * @param BoxFields                      $box
	 */
	private static function push( array &$segments, string $tag, string $html, array $box ): void {
		if ( null === $box['first'] || null === $box['last'] || ! $box['letters'] ) {
			return;
		}
		$piece   = substr( $html, $box['start'], $box['end'] - $box['start'] );
		$ltrim   = ltrim( $piece );
		$lead    = strlen( $piece ) - strlen( $ltrim );
		$v_raw   = rtrim( $ltrim );
		$m_start = $box['first'];
		$m_len   = $box['last'] - $m_start;
		if ( '' === $v_raw || $m_len <= 0 ) {
			return;
		}
		$segments[] = array(
			'kind'    => 'text',
			'tag'     => $tag,
			'v_start' => $box['start'] + $lead,
			'v_len'   => strlen( $v_raw ),
			'm_start' => $m_start,
			'm_len'   => $m_len,
			'tokens'  => $box['tokens'],
		);
	}

	/**
	 * @param array<string,string|true>      $read
	 * @param array<int,array<string,mixed>> $segments
	 */
	private static function pushTagAttrs( array $read, Tokens $processor, string $html, string $tag, bool $has_zl_text, array &$segments, int $start = -1, int $length = 0 ): void {
		$has_attr = isset( $read['alt'] ) || isset( $read['title'] ) || isset( $read['placeholder'] ) || isset( $read['aria-label'] );
		if ( ! $has_attr && ! $has_zl_text ) {
			return;
		}
		if ( $start < 0 ) {
			[ $start, $length ] = $processor->span();
			if ( $start < 0 ) {
				return;
			}
		}
		if ( $has_attr ) {
			foreach ( self::ATTRS as $attr ) {
				if ( isset( $read[ $attr ] ) ) {
					self::pushAttr( $read[ $attr ], $html, $start, $length, $tag, $attr, $segments );
				}
			}
		}
		if ( $has_zl_text ) {
			foreach ( $read as $attr => $val ) {
				$attr_name = (string) $attr;
				if ( str_starts_with( $attr_name, 'data-zl-text-' ) && \ZeroLingua\Translate\Extractor::isZlTextAttr( $attr_name ) ) {
					self::pushAttr( $val, $html, $start, $length, $tag, $attr_name, $segments );
				}
			}
		}
	}

	/**
	 * @param array<string,string|true>      $read
	 * @param array<int,array<string,mixed>> $segments
	 */
	private static function pushMeta( array $read, string $html, int $start, int $length, array &$segments ): void {
		$key = (string) ( ( $read['property'] ?? null ) ?: ( $read['name'] ?? null ) );
		if ( 1 === preg_match( self::PROSE_META, $key ) ) {
			self::pushAttr( $read['content'] ?? null, $html, $start, $length, 'meta', 'content', $segments );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $segments
	 */
	private static function pushAttr( string|bool|null $value, string $html, int $start, int $length, string $tag, string $attr, array &$segments ): void {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}
		$where = self::attrValueSpan( substr( $html, $start, $length ), $attr );
		if ( null === $where ) {
			return;
		}
		$segments[] = array(
			'kind'    => 'attr',
			'tag'     => $tag,
			'attr'    => $attr,
			'value'   => $value,
			'v_start' => $start + $where[0],
			'v_len'   => $where[1],
		);
	}

	/**
	 * [offset, length] of an attribute's RAW value inside one tag token's bytes. Read attribute by attribute from
	 * the tag's name (`\G`), so an `alt=` inside another attribute's value is never taken; odd bytes stop the read.
	 *
	 * @return array{0:int,1:int}|null
	 */
	private static function attrValueSpan( string $token, string $attr ): ?array {
		preg_match_all( '/\G[\s\/]*([^\s"\'>\/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', $token, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $all as $m ) {
			if ( 0 !== strcasecmp( $m[1][0], $attr ) ) {
				continue;
			}
			if ( ! isset( $m[2] ) ) {
				return null;
			}
			$value = $m[2][0];
			$at    = (int) $m[2][1];
			return ( '"' === $value[0] || "'" === $value[0] )
				? array( $at + 1, strlen( $value ) - 2 )
				: array( $at, strlen( $value ) );
		}
		return null;
	}
}

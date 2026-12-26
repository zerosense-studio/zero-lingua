<?php
/**
 * The dry run: what migrating from WPML would do, without doing it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Translate\AdminLabels;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\InlineHtml;

final class Plan {

	/** Examples kept per list in the report; counts are always complete. */
	private const EXAMPLES = 15;

	/** Post types that are not content to merge (their own sections, or WPML's bookkeeping). */
	public const NOT_CONTENT = array( 'nav_menu_item', 'attachment', 'shop_order', 'shop_order_placehold', 'shop_coupon' );

	/**
	 * hash => lang => target skeleton => list of post ids that say it.
	 *
	 * @var array<string,array<string,array<string,list<string>>>>
	 */
	private array $translations = array();

	/** @var array<string,string> hash => source skeleton */
	private array $sources = array();

	/** @var array<string,string> hash => WPML original language code (when known) */
	private array $source_langs = array();

	/** @var array<string,array<string,list<string>>> hash => lang => ids whose copy left the text as its source */
	private array $same = array();

	/**
	 * hash => lang => target skeleton => whether EVERY pair that brought that text was paired by
	 * length (Align::byLength()): the mark follows the text the memory writes.
	 *
	 * @var array<string,array<string,array<string,bool>>>
	 */
	private array $by_length = array();

	/** @var array<int,array<string,int>> original post id => lang => texts paired by length */
	private array $length_pages = array();

	/** @var array<int,array<string,int>> the same, of the texts nothing paired: to translate */
	private array $unpaired_pages = array();

	/** @var array<int,array<string,array{mine:list<mixed>,langs:array<string,list<mixed>>}>> original post id => meta key => its values and each copy's (perLanguage()) */
	private array $lang_values = array();

	/** @var array<int,true> attachment copies that only duplicate their original's file (media()) */
	private array $same_file = array();

	/** @var array<string,array<int,int>> kind (`post`/`term`) => copy id => canonical id */
	private array $aliases = array();

	/** @var array<string,array<int,string>> kind => copy id => type */
	private array $alias_types = array();

	/** @var array<string,array<int,string>> kind => copy id => WPML language */
	private array $alias_langs = array();

	/** @var array{order:array<string,string>,post:array<string,string>} meta key => kind (`post`/`term`) of the copies it holds */
	private array $id_columns = array( 'order' => array(), 'post' => array() );

	/** @var array<string,list<array<string,mixed>>> */
	private array $unresolved = array();

	/** @var array<int,array<string,string>> canonical post id => lang => copy slug */
	private array $post_slugs = array();

	/** @var array<int,array<string,string>> canonical term id => lang => copy slug */
	private array $term_slugs = array();

	/** @var array<int,array<string,mixed>> product => what merging it into its original moves (products()) */
	private array $merged = array();

	/** @var array<string,int>|null copy id => the open run's close trashed it (closed()) */
	private ?array $closed = null;

	/**
	 * Where a post exists and what it is written in, for L17270 (`_zl_langs`, `_zl_written_in`).
	 *
	 * @var array<int,array{langs:?list<string>,written_in:string,why:string}> post id => presence
	 */
	private array $presence = array();

	/** @var array<int,list<string>> term id => the languages WPML had it in, where not in every one */
	private array $term_presence = array();

	/** @var array<string,array<string,array<string,string>>> hash => lang => slot => target skeleton (menus & Bricks) */
	private array $slotted = array();

	/** @var array<string,array<string,array<string,true>>> hash => lang => a text some place of WPML's has that no slot holds */
	private array $placeless = array();

	/** @var list<array{0:string,1:string,2:string}> hash, language, the title a copied file has where its alt speaks (media()) */
	private array $file_titles = array();

	/** @var array<string,int> hash|copy => how many times its body has said it (pair()) */
	private array $said = array();

	/** Where a post's own words for a text go, by channel: read by the page before the shared translation (ServingReader). */
	private const PLACES = array( 'title' => 'title', 'excerpt' => 'excerpt', 'content' => '#', 'fields' => 'field' );

	public function __construct(
		private readonly Source $wpml,
		private readonly Extractor $extractor
	) {}

	/**
	 * The plan an import of these steps reads. The close step alone builds only what it reads (which ids are
	 * copies, and their type): the whole dry run held in memory can exhaust a large site's memory.
	 *
	 * @param list<string> $steps
	 * @return array<string,mixed>
	 */
	public function buildFor( array $steps ): array {
		if ( array( 'close' ) !== array_values( array_unique( $steps ) ) ) {
			return $this->build();
		}
		if ( ! $this->wpml->present() ) {
			return array( 'error' => 'WPML tables not found.' );
		}
		// The post groups and the media groups, for their aliases and by the same rules as the
		// full walk: the same copies are trashed and the same attachments left.
		$this->content( false );
		$this->products();
		$this->media( false );
		return array(
			'generated' => gmdate( 'c' ),
			'aliases'   => $this->aliasSummary(),
		);
	}

	/** @return array<string,mixed> */
	public function build(): array {
		if ( ! $this->wpml->present() ) {
			return array( 'error' => 'WPML tables not found.' );
		}
		$report = array(
			'generated' => gmdate( 'c' ),
			'languages' => $this->languages(),
			'content'   => $this->content(),
			'products'  => $this->products(),
			'reviews'   => ProductMerge::reviewCounts( $this->aliasMap()['post'] ?? array() ),
			'media'     => $this->media(),
			'terms'     => $this->terms(),
			'menus'     => $this->menus(),
			'original_only' => $this->originalOnly(),
		);
		$this->sameAsVariants();
		$report['conflicts']  = $this->conflicts();
		$report['aliases']    = $this->aliasSummary();
		$report['references'] = $this->references();
		$report['urls']       = ( new PlanUrls( $this->wpml ) )->compare( $this->post_slugs, $this->term_slugs, fn( string $kind, array $item ) => $this->note( $kind, $item ) );
		$report['strings']    = $this->strings();
		$report['options']    = $this->options();
		$report['unresolved'] = $this->unresolvedSummary();
		$report['to_translate'] = self::pages( $this->unpaired_pages );
		// WPML's language switchers the `switchers` step replaces, and the ones it leaves to a person.
		$report['switchers']  = ( new Switchers() )->plan();
		$report['asks_wpml']  = \ZeroLingua\Compat\BridgeScan::stored(); // the site's own code, before the close turns WPML off
		return $report;
	}

	// ------------------------------------------------------------- languages ==

	/** @return array<string,mixed> */
	private function languages(): array {
		$wplang = get_option( 'WPLANG' );
		return array(
			'default'   => $this->wpml->defaultLanguage(),
			'active'    => $this->wpml->languages(),
			'here'      => array_diff_key( Import::languageRows( ( new \ZeroLingua\Lang\Registry() )->all(), $this->wpml->languages() ), array( 'rows' => true ) ),
			'url_mode'  => $this->wpml->urlMode(),
			'wp_locale' => is_scalar( $wplang ) ? (string) $wplang : '',
		);
	}

	// --------------------------------------------------------------- content ==

	/**
	 * @param bool $pair false: only the aliases — which copies exist of what (buildFor())
	 * @return array<string,mixed> type => stats
	 */
	private function content( bool $pair = true ): array {
		$default = $this->wpml->defaultLanguage();
		$modes   = $this->wpml->fieldModes();
		$fields  = array_keys( array_filter( $modes, static fn( int $mode ): bool => Source::FIELD_TRANSLATE === $mode ) );
		$out     = array();

		foreach ( $this->wpml->groups( 'post_' ) as $type => $groups ) {
			if ( in_array( $type, self::NOT_CONTENT, true ) ) {
				continue;
			}
			$stats = array(
				'mode'                => $this->wpml->postTypeMode( $type ),
				'groups'              => count( $groups ),
				'copies'              => 0,
				'pairs'               => 0,
				'translations'        => 0,
				'same_as_source'      => 0,
				'lost_marks'          => 0,
				'target_not_text'     => 0,
				'unpaired_source'     => 0,
				'unpaired_target'     => 0,
				'paired_by_length'      => 0,
				'bricks_by_position'    => 0,
				'elementor_by_position' => 0,
				'copies_fully_paired'   => 0,
				'by_channel'          => array(),
			);
			foreach ( $groups as $trid => $group ) {
				$original = $this->originalPost( $type, (int) $trid, $group );
				if ( null === $original || null === $group['original'] ) {
					continue;
				}
				// A type WPML does not translate has no «original language»: its posts are
				// whatever language they were written in, and nothing is migrated.
				if ( $group['original']['lang'] !== $default && $stats['mode'] > 0 ) {
					$this->note(
						'original_not_default_language',
						array(
							'type'   => $type,
							'id'     => $original->ID,
							'lang'   => $group['original']['lang'],
							'title'  => $original->post_title,
							'status' => $original->post_status,
							'copies' => array_map( static fn( array $c ): string => $c['lang'] . ':' . $c['id'], $group['copies'] ),
						)
					);
					// Merging a default-language copy INTO a post written in another language
					// would store translations into the default language, which the memory never
					// holds, and trash the one version in it. The role swap decides that group.
					if ( in_array( $default, array_column( $group['copies'], 'lang' ), true ) ) {
						$this->note( 'original_not_default_with_default_copy', array( 'type' => $type, 'id' => $original->ID, 'lang' => $group['original']['lang'] ) );
						continue;
					}
				}
				if ( $pair && $stats['mode'] > 0 ) {
					$this->presenceOf( $original, $group, $default, $stats['mode'] );
				}
				foreach ( $group['copies'] as $member ) {
					if ( ! $pair ) {
						// Every copy of a merged group is an alias — live, trashed or deleted — and
						// its id is WPML's own: nothing of the copy needs reading to name it.
						$this->alias( 'post', $member['id'], $original->ID, $type, $member['lang'] );
						continue;
					}
					$copy = get_post( $member['id'] );
					if ( ! $copy instanceof \WP_Post ) {
						// Deleted before the migration, and maybe still named by old orders. A post
						// id is never reused, so the alias can only ever answer for this copy.
						$this->note( 'copy_missing', array( 'type' => $type, 'id' => $member['id'], 'lang' => $member['lang'], 'original' => $original->ID ) );
						$this->alias( 'post', $member['id'], $original->ID, $type, $member['lang'] );
						continue;
					}
					$this->alias( 'post', $copy->ID, $original->ID, $type, $member['lang'] );
					if ( ( 'trash' === $copy->post_status && ! $this->closed( $copy->ID ) ) || 'auto-draft' === $copy->post_status ) {
						continue;
					}
					++$stats['copies'];
					$slug_val = 'trash' === $copy->post_status ? get_post_meta( $copy->ID, Rows::DESIRED_SLUG, true ) : $copy->post_name;
					$this->post_slugs[ $original->ID ][ $member['lang'] ] = is_scalar( $slug_val ) ? (string) $slug_val : '';

					$post_fields = PlanContentTexts::postFields( $original->ID, $fields, $modes );
					$post_fields = array_merge( $post_fields, PlanContentTexts::ownFields( $original->ID, $copy->ID, $post_fields, fn( string $text ): bool => null !== $this->extractor->unit( $text ) ) );
					$unpaired    = 0;
					foreach ( $this->channels( $original, $copy, $post_fields ) as $channel => $aligned ) {
						// A leftover that is not text (a number, a flag, an empty setting) is
						// nothing to translate and nothing lost.
						$aligned['source_only'] = array_filter( $aligned['source_only'], fn( string $text ): bool => null !== $this->extractor->unit( $text ) );
						$aligned['target_only'] = array_filter( $aligned['target_only'], fn( string $text ): bool => null !== $this->extractor->unit( $text ) );
						$stats['by_channel'][ $channel ] ??= array( 'pairs' => 0, 'translations' => 0, 'unpaired_source' => 0, 'unpaired_target' => 0 );
						$stats['pairs']                                  += count( $aligned['pairs'] );
						$stats['by_channel'][ $channel ]['pairs']        += count( $aligned['pairs'] );
						$stats['unpaired_source']                        += count( $aligned['source_only'] );
						$stats['unpaired_target']                        += count( $aligned['target_only'] );
						$stats['by_channel'][ $channel ]['unpaired_source'] += count( $aligned['source_only'] );
						$stats['by_channel'][ $channel ]['unpaired_target'] += count( $aligned['target_only'] );
						if ( 'bricks' === $channel ) {
							$stats['bricks_by_position'] += (int) ( $aligned['by_position'] ?? 0 );
						} elseif ( 'elementor' === $channel ) {
							$stats['elementor_by_position'] += (int) ( $aligned['by_position'] ?? 0 );
						}
						$unpaired += count( $aligned['source_only'] );
						$near      = ! empty( $aligned['by_length'] ) ? count( $aligned['pairs'] ) : count( array_column( $aligned['pairs'], 'by_length' ) );
						if ( $near > 0 ) {
							$stats['paired_by_length']                              += $near;
							$this->length_pages[ $original->ID ][ $member['lang'] ] = $near + ( $this->length_pages[ $original->ID ][ $member['lang'] ] ?? 0 );
						}
						foreach ( $aligned['pairs'] as $pair ) {
							$slot = self::PLACES[ $channel ] ?? '';
							$slot = '' === $slot ? '' : 'post:' . $original->ID . ':' . $slot;
							if ( 'bricks' === $channel || 'elementor' === $channel ) {
								$el_id = explode( '|', (string) $pair['key'], 2 )[0];
								if ( '' !== $el_id && ! str_starts_with( $el_id, '#' ) ) {
									$slot = 'bricks' === $channel
										? \ZeroLingua\Bricks\Documents::elementSlot( $original->ID, $el_id )
										: \ZeroLingua\Elementor\Documents::elementSlot( $original->ID, $el_id );
								}
							}
							$verdict = $this->pair( $pair, $member['lang'], $copy->ID, ! empty( $aligned['by_length'] ) || ! empty( $pair['by_length'] ), $slot, (string) $group['original']['lang'] );
							if ( 'translation' === $verdict || 'lost_mark' === $verdict ) {
								++$stats['translations'];
								++$stats['by_channel'][ $channel ]['translations'];
							}
							if ( 'lost_mark' === $verdict ) {
								++$stats['lost_marks'];
							} elseif ( 'same' === $verdict ) {
								++$stats['same_as_source'];
							} elseif ( 'not_text' === $verdict ) {
								++$stats['target_not_text'];
							}
						}
						if ( array() !== $aligned['source_only'] ) {
							$this->note(
								'unpaired_texts',
								array(
									'type'        => $type,
									'channel'     => $channel,
									'original'    => $original->ID,
									'copy'        => $copy->ID,
									'lang'        => $member['lang'],
									'source_only' => count( $aligned['source_only'] ),
									'target_only' => count( $aligned['target_only'] ),
									'first'       => mb_substr( (string) reset( $aligned['source_only'] ), 0, 80 ),
								)
							);
						}
					}
					if ( 0 === $unpaired ) {
						++$stats['copies_fully_paired'];
					} else {
						$this->unpaired_pages[ $original->ID ][ $member['lang'] ] = $unpaired;
					}
					$this->perLanguage( $original, $copy, $post_fields, $member['lang'] );
				}
			}
			$out[ $type ] = $stats;
		}
		return $out;
	}

	/**
	 * The original post of a group, or null after noting why there is none.
	 *
	 * @param array{type:string,original:?array{id:int,lang:string},copies:list<array{id:int,lang:string}>} $group
	 */
	private function originalPost( string $type, int $trid, array $group ): ?\WP_Post {
		if ( null === $group['original'] ) {
			$this->note( 'group_without_original', array( 'type' => $type, 'trid' => $trid, 'copies' => array_map( static fn( array $c ): string => $c['lang'] . ':' . $c['id'], $group['copies'] ) ) );
			return null;
		}
		$post = get_post( $group['original']['id'] );
		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
			// A trashed original with no copy is WPML's bookkeeping of a deleted post,
			// not a translation anyone would lose.
			if ( array() !== $group['copies'] ) {
				$this->note( 'original_missing_or_trashed', array( 'type' => $type, 'id' => $group['original']['id'], 'copies' => array_map( static fn( array $c ): string => $c['lang'] . ':' . $c['id'], $group['copies'] ) ) );
			}
			// A live copy of a gone original stays its own content, written in its language
			// and existing only in it (DECISIONS, «Las tres preguntas», answer 2).
			if ( $this->wpml->postTypeMode( $type ) > 0 ) {
				foreach ( $group['copies'] as $member ) {
					$copy = get_post( $member['id'] );
					if ( $copy instanceof \WP_Post && ! in_array( $copy->post_status, array( 'trash', 'auto-draft' ), true ) ) {
						$this->presence[ $copy->ID ] = array(
							'langs'      => array( (string) $member['lang'] ),
							'written_in' => (string) $member['lang'],
							'why'        => 'original_gone',
						);
					}
				}
			}
			// A copy deleted along with its original may still have old orders naming it (a
			// product whose every language is gone): they point at the original, so its sales
			// count once. A copy that still exists stays its own content.
			foreach ( $group['copies'] as $member ) {
				if ( ! $post instanceof \WP_Post && ! get_post( $member['id'] ) instanceof \WP_Post ) {
					$this->alias( 'post', $member['id'], $group['original']['id'], $type, $member['lang'] );
				}
			}
			return null;
		}
		return $post;
	}

	/**
	 * The languages a merged post exists in, and the one it is written in. Written in: the original's language
	 * when it is not the default one.
	 *
	 * @param array{type:string,original:array{id:int,lang:string},copies:list<array{id:int,lang:string}>} $group
	 */
	private function presenceOf( \WP_Post $original, array $group, string $default, int $mode ): void {
		$langs = array( (string) $group['original']['lang'] );
		foreach ( $group['copies'] as $member ) {
			$status = get_post_status( $member['id'] );
			if ( false !== $status && ( 'trash' !== $status || $this->closed( $member['id'] ) ) && 'auto-draft' !== $status ) {
				$langs[] = (string) $member['lang'];
			}
		}
		$langs   = array_values( array_unique( $langs ) );
		$active  = array_column( $this->wpml->languages(), 'code' );
		$partial = Source::MODE_TRANSLATE === $mode && array() !== array_diff( $active, $langs );
		$written = $group['original']['lang'] !== $default ? (string) $group['original']['lang'] : '';
		if ( $partial || '' !== $written ) {
			$this->presence[ $original->ID ] = array(
				'langs'      => $partial ? $langs : null,
				'written_in' => $written,
				'why'        => '' !== $written ? 'original_not_default' : 'missing_languages',
			);
		}
	}

	/** A copy the OPEN run's close trashed is still WPML's copy: a step run again before the confirm reads it as the first time. */
	private function closed( int $id ): bool {
		$this->closed ??= array_flip( ( new \ZeroLingua\Store\WriteLog() )->refs( \ZeroLingua\Core\WpmlCompat::openRun(), 'close', 'trash' ) );
		return isset( $this->closed[ (string) $id ] );
	}

	/**
	 * Every place a text can live in a post, paired between original and copy.
	 *
	 * @param list<string> $fields meta keys WPML translates
	 * @return array<string,array{pairs:list<array{key:string,source:string,target:string,by_length?:true}>,source_only:array<int|string,string>,target_only:array<int|string,string>,by_position?:int,by_length?:bool}>
	 */
	private function channels( \WP_Post $original, \WP_Post $copy, array $fields ): array {
		$out = array();

		if ( ! AdminLabels::titleIsAdminLabel( $original ) ) {
			$out['title'] = Align::byKey( array( 'title' => (string) $original->post_title ), array( 'title' => (string) $copy->post_title ) );
		}
		if ( ClassicContent::excerptIsContent( $original ) && '' !== trim( (string) $original->post_excerpt ) ) {
			$out['excerpt'] = Align::byKey( array( 'excerpt' => (string) $original->post_excerpt ), array( 'excerpt' => (string) $copy->post_excerpt ) );
		}

		if ( BricksDocuments::has( $original->ID ) ) {
			$out['bricks'] = Align::bricks( BricksDocuments::nodes( $original->ID ), BricksDocuments::nodes( $copy->ID ) );
		} elseif ( 'builder' === get_post_meta( $original->ID, ElementorDocuments::META_EDIT_MODE, true ) && ElementorDocuments::has( $original->ID ) ) {
			$out['elementor'] = Align::elementor( ElementorDocuments::tree( $original->ID ), ElementorDocuments::tree( $copy->ID ) );
		} elseif ( '' !== trim( (string) $original->post_content ) ) {
			$out['content'] = Align::byShape( self::contentTexts( (string) $original->post_content ), self::contentTexts( (string) $copy->post_content ) );
		}

		$seo = \ZeroLingua\Seo\SeoPlugin::active();
		if ( null !== $seo && array() === array_filter( array_intersect( $seo->metaKeys, $fields ), static fn( string $k ): bool => ! str_starts_with( $k, '_' ) ) ) {
			$out['seo'] = PlanContentTexts::seo( $seo, $original->ID, $copy->ID );
		}

		$source = array();
		$target = array();
		foreach ( $fields as $key ) {
			if ( str_starts_with( $key, '_' ) || \ZeroLingua\Frontend\DynamicFields::isNoTextMeta( 'meta', $key ) ) {
				continue;
			}
			$raw_mine       = get_post_meta( $original->ID, $key, false );
			$raw_its        = get_post_meta( $copy->ID, $key, false );
			[ $mine, $its ] = Align::rows( is_array( $raw_mine ) ? array_values( $raw_mine ) : array(), is_array( $raw_its ) ? array_values( $raw_its ) : array() );
			$source        += PlanContentTexts::prefixed( $key, $mine );
			$target        += PlanContentTexts::prefixed( $key, $its );
		}
		if ( array() !== $source || array() !== $target ) {
			$out['fields'] = Align::byKey( $source, $target );
		}
		return $out;
	}

	/**
	 * A translated field whose value is no text (an attachment id, ids, an address) is held per
	 * language (Frontend\PerLanguageMeta) where the copy's values differ and no leaf is text; merged
	 * copies' ids read as their originals (langValue()). Only fields WPML TRANSLATES ($fields) or
	 * the site declares (`zero_lingua/per_language_meta`); `_` keys left out.
	 *
	 * @param list<string> $fields meta keys WPML translates
	 */
	private function perLanguage( \WP_Post $original, \WP_Post $copy, array $fields, string $lang ): void {
		foreach ( array_unique( array_merge( $fields, \ZeroLingua\Frontend\PerLanguageMeta::keys() ) ) as $key ) {
			$raw_mine = str_starts_with( $key, '_' ) ? array() : get_post_meta( $original->ID, $key, false );
			$raw_its  = str_starts_with( $key, '_' ) ? array() : get_post_meta( $copy->ID, $key, false );
			$mine     = is_array( $raw_mine ) ? $raw_mine : array();
			$its      = is_array( $raw_its ) ? $raw_its : array();
			if ( array() === $its || $its === $mine ) {
				continue;
			}
			foreach ( array_merge( Align::leaves( $mine ), Align::leaves( $its ) ) as $leaf ) {
				if ( null !== $this->extractor->unit( (string) $leaf ) ) {
					continue 2; // a text: the memory's (channels())
				}
			}
			$this->lang_values[ $original->ID ][ $key ]['mine']           = array_values( $mine );
			$this->lang_values[ $original->ID ][ $key ]['langs'][ $lang ] = array_values( $its );
		}
	}

	/**
	 * The copy's values as its language's: a leaf naming a merged copy reads as its original (as references()
	 * rewrites them). Null when the result equals the original's. Which leaves are ids is $canonical's word. Pure.
	 *
	 * @param list<mixed>        $mine      the original's values
	 * @param list<mixed>        $its       the copy's
	 * @param callable(int):?int $canonical the original a copy's id stands for, null for none
	 * @return list<mixed>|null
	 */
	/**
	 * @param list<mixed>        $mine
	 * @param list<mixed>        $its
	 * @param callable(int):?int $canonical
	 * @return list<mixed>|null
	 */
	public static function langValue( array $mine, array $its, callable $canonical ): ?array {
		return PlanContentTexts::langValue( $mine, $its, $canonical );
	}

	/** @return list<array{0:string,1:string}> */
	public static function contentTexts( string $content ): array {
		return PlanContentTexts::contentTexts( $content );
	}

	/**
	 * Judge one pair and remember the translation it carries.
	 *
	 * @param array{key:string,source:string,target:string} $pair
	 * @param bool                                           $by_length paired by Align::byLength(): served unreviewed
	 * @return string `skip` (source is not text), `not_text`, `same`, `lost_mark` (written unreviewed), `translation`
	 */
	private function pair( array $pair, string $lang, int|string $copy_id, bool $by_length = false, string $slot = '', string $source_lang = '' ): string {
		$source = $this->extractor->unit( $pair['source'] );
		if ( null === $source ) {
			return 'skip';
		}
		$target = $this->extractor->unit( self::sourceTags( $pair['source'], $pair['target'] ) );
		if ( null === $target ) {
			return 'not_text';
		}
		$hash                   = (string) $source['hash'];
		$this->sources[ $hash ] = (string) $source['skeleton'];
		if ( '' !== $source_lang ) {
			$this->source_langs[ $hash ] ??= $source_lang;
		}
		if ( str_ends_with( $slot, ':#' ) ) { // the body's: which time the page says it, as the page counts them
			$nth  = $this->said[ $hash . '|' . $copy_id ] = ( $this->said[ $hash . '|' . $copy_id ] ?? 0 ) + 1;
			$slot = substr( $slot, 0, -1 ) . $nth;
		}
		$text = (string) $target['skeleton'];
		if ( '' !== $slot && '' !== \ZeroLingua\Store\Gates::slotContext( $slot ) ) {
			$this->slotted[ $hash ][ $lang ][ $slot ] ??= $text;
		}
		if ( ( $this->slotted[ $hash ][ $lang ][ $slot ] ?? null ) !== $text ) {
			$this->placeless[ $hash ][ $lang ][ $text ] = true;
		}
		if ( $target['skeleton'] === $source['skeleton'] ) {
			$this->same[ $hash ][ $lang ][] = (string) $copy_id;
			return 'same';
		}
		$this->translations[ $hash ][ $lang ][ (string) $target['skeleton'] ][] = (string) $copy_id;
		$this->by_length[ $hash ][ $lang ][ (string) $target['skeleton'] ] = $by_length && ( $this->by_length[ $hash ][ $lang ][ (string) $target['skeleton'] ] ?? true );
		return InlineHtml::structureSurvives( (string) $source['skeleton'], (string) $target['skeleton'] ) ? 'translation' : 'lost_mark';
	}

	/**
	 * Decodes a dynamic tag WPML's copy URL-encoded in an attribute (`%7Bsome_tag%7D`) where the
	 * source has that very tag, so the pair keeps its placeholders. A `<br>` the source lacks is
	 * dropped: it would never serve (InlineHtml::withSourceTags()). Pure.
	 */
	public static function sourceTags( string $source, string $target ): string {
		return PlanContentTexts::sourceTags( $source, $target );
	}

	/**
	 * Products WPML lost track of (ProductMerge): aliases of their originals, with their own copies.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function products(): array {
		$found = ProductMerge::find();
		foreach ( ProductMerge::aliases( $found['merge'] ) as $id => [ $original, $type, $lang ] ) {
			foreach ( array_keys( $this->aliases['post'] ?? array(), $id, true ) as $copy ) {
				$this->aliases['post'][ $copy ] = $original;
			}
			$this->alias( 'post', $id, $original, $type, $lang );
		}
		array_map( fn( array $item ) => $this->note( 'product_copy_by_hand', $item ), $found['by_hand'] );
		return $this->merged = $found['merge'];
	}

	/** @return array<int,array<string,mixed>> product => what merging it into its original moves */
	public function merged(): array {
		return $this->merged;
	}

	private function alias( string $kind, int $copy, int $canonical, string $type, string $lang = '' ): void {
		$this->aliases[ $kind ][ $copy ]     = $canonical;
		$this->alias_types[ $kind ][ $copy ] = $type;
		$this->alias_langs[ $kind ][ $copy ] = $lang;
	}

	// ------------------------------------------------------ what import writes ==
	// Read after build(): the same pairing the report counted is what the import writes.

	/** @return array<string,array<string,array<string,list<string>>>> hash => lang => target skeleton => ids */
	public function translations(): array {
		return $this->translations;
	}

	/** @return array<string,list<string>> hash => languages whose copy left it as the source, and no other text */
	public function same(): array {
		return array_filter( array_map( 'array_keys', $this->same ) );
	}

	/** @return array<string,string> hash => source skeleton */
	public function sources(): array {
		return $this->sources;
	}

	/** WPML's original language code for a source hash, or '' when unset. */
	public function sourceLang( string $hash ): string {
		return $this->source_langs[ $hash ] ?? '';
	}

	/** @return array<string,array<string,array<string,string>>> hash => lang => slot => target skeleton */
	public function slotted(): array {
		return $this->slotted;
	}

	/** @return list<array{0:string,1:string,2:string}> hash, language, a file's own title: set aside, never served (media()) */
	public function fileTitles(): array {
		return $this->file_titles;
	}

	/** @return list<string> the texts some place of WPML's had that cannot keep words of its own: a term, a menu label, an image's caption */
	public function placeless( string $hash, string $lang ): array {
		return array_map( 'strval', array_keys( $this->placeless[ $hash ][ $lang ] ?? array() ) );
	}

	/** @return array<int,array<string,array<string,list<mixed>>>> original post id => meta key => lang => its values (langValue()) */
	public function langValues(): array {
		$originals = array(); // kind => an original with copies => their type
		foreach ( $this->aliases as $kind => $copies ) {
			foreach ( $copies as $copy => $original ) {
				$originals[ $kind ][ $original ][ (string) ( $this->alias_types[ $kind ][ $copy ] ?? '' ) ] = true;
			}
		}
		$out = array();
		foreach ( $this->lang_values as $post_id => $by_key ) {
			foreach ( $by_key as $key => $values ) {
				// A number is no id because it matches one (idColumns()): a copy's id reads as its original
				// only where the original's own value names an original of that kind and type.
				$named = array();
				array_walk_recursive(
					$values['mine'],
					static function ( $leaf ) use ( &$named, $originals ): void {
						foreach ( is_int( $leaf ) || ( is_string( $leaf ) && 1 === preg_match( '/^\d+(,\d+)*$/', $leaf ) ) ? explode( ',', (string) $leaf ) : array() as $id ) {
							foreach ( $originals as $kind => $of ) {
								$named[ $kind ] = ( $named[ $kind ] ?? array() ) + ( $of[ (int) $id ] ?? array() );
							}
						}
					}
				);
				$canonical = function ( int $id ) use ( $named ): ?int {
					foreach ( $named as $kind => $types ) {
						$type = $this->alias_types[ $kind ][ $id ] ?? null;
						if ( null !== $type && isset( $types[ $type ] ) && ( 'attachment' !== $type || isset( $this->same_file[ $id ] ) ) ) {
							return $this->aliases[ $kind ][ $id ];
						}
					}
					return null;
				};
				foreach ( $values['langs'] as $lang => $its ) {
					$own = self::langValue( $values['mine'], $its, $canonical );
					if ( null !== $own ) {
						$out[ $post_id ][ $key ][ $lang ] = $own;
					}
				}
			}
		}
		return $out;
	}

	/** The copies that brought this text, by name: «About us (1217)»; a text of the theme or a plugin has none. */
	public function pagesOf( string $hash, string $lang, string $text ): string {
		$variants = $this->translations[ $hash ][ $lang ] ?? array();
		$ids      = array_unique( $variants[ $text ] ?? array_merge( array(), ...array_values( $variants ) ) );
		return array() === $ids ? 'theme or plugin text' : implode( ', ', array_map( array( PlanContentTexts::class, 'copyName' ), array_slice( $ids, 0, 6 ) ) );
	}

	/** A text's first words, without tags. Pure. */
	public static function words( string $text ): string {
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return '«' . mb_substr( $plain, 0, 60 ) . ( mb_strlen( $plain ) > 60 ? '…' : '' ) . '»';
	}

	/**
	 * Was a picture's text left whole in more pictures than it was cut in («Foto: Alejandro» once, «Foto: Alejandro
	 * Ardila» 25 times)? Then the whole one is the translation: a photo credit is the same in every language.
	 */
	public function wholeCaption( string $hash, string $lang ): bool {
		$source   = $this->sources[ $hash ] ?? '';
		$variants = array_map( 'array_unique', $this->translations[ $hash ][ $lang ] ?? array() ); // a picture says it in its title and its caption
		$pictures = fn( array $ids ): array => array_filter( $ids, fn( string $id ): bool => 'attachment' === ( $this->alias_types['post'][ $id ] ?? '' ) );
		$whole    = count( $pictures( $variants[ $source ] ?? array() ) );
		unset( $variants[ $source ] );
		foreach ( $variants as $text => $ids ) {
			if ( ! str_contains( $source, (string) $text ) || count( $ids ) >= $whole || $pictures( $ids ) !== $ids ) {
				return false;
			}
		}
		return array() !== $variants;
	}

	/** Was every pair that brought this text, as a translation, paired by length (Align::byLength())? */
	public function byLength( string $hash, string $lang, string $text ): bool {
		return $this->by_length[ $hash ][ $lang ][ $text ] ?? false;
	}

	/**
	 * The pages paired by length, for a person to read: «<title> (<id>), pairs: ca 56, en 44».
	 *
	 * @return list<string>
	 */
	public function lengthPages(): array {
		return self::pages( $this->length_pages, 'pairs: ' );
	}

	/**
	 * @param array<int,array<string,int>> $pages original id => language => how many texts
	 * @return list<string>
	 */
	private static function pages( array $pages, string $what = '' ): array {
		$out = array();
		foreach ( $pages as $id => $langs ) {
			$out[] = sprintf( '%s (%d), %s%s', get_the_title( $id ), $id, $what, implode( ', ', array_map( static fn( string $l, int $n ): string => "{$l} {$n}", array_keys( $langs ), $langs ) ) );
		}
		return $out;
	}

	/**
	 * @return array<string,array<int,array{canonical:int,type:string,lang:string}>> kind (`post`/`term`) => copy id => …
	 */
	public function aliasMap(): array {
		$out = array();
		foreach ( $this->aliases as $kind => $copies ) {
			foreach ( $copies as $copy => $canonical ) {
				$out[ $kind ][ $copy ] = array(
					'canonical' => $canonical,
					'type'      => $this->alias_types[ $kind ][ $copy ] ?? '',
					'lang'      => $this->alias_langs[ $kind ][ $copy ] ?? '',
				);
			}
		}
		return $out;
	}

	/** @return array{order:array<string,string>,post:array<string,string>} meta key => kind of the copies it holds */
	public function idColumnKeys(): array {
		return $this->id_columns;
	}

	/** @return array<int,array<string,string>> canonical post id => lang => the copy's slug */
	public function postSlugs(): array {
		return $this->post_slugs;
	}

	/**
	 * What WPML did not translate, and has no translations of (Seo\OriginalOnly's keys): the public types and
	 * taxonomies with something in them. Its own four it always translates unless it says otherwise.
	 *
	 * @return list<string>
	 */
	public function originalOnly(): array {
		$out  = array();
		$sure = array( 'post:post', 'post:page', 'tax:category', 'tax:post_tag' );
		foreach ( array_column( \ZeroLingua\Core\SiteOptions::originalOnlyChoices(), 'key' ) as $key ) {
			[ $group, $name ] = explode( ':', $key, 2 );
			$mode             = 'post' === $group ? $this->wpml->postTypeMode( $name ) : $this->wpml->taxonomyMode( $name );
			if ( 0 !== $mode || in_array( $key, $sure, true ) ) {
				continue;
			}
			$groups = $this->wpml->groups( 'post' === $group ? 'post_' : 'tax_' )[ $name ] ?? array();
			$copied = array_filter( $groups, static fn( array $g ): bool => array() !== $g['copies'] );
			$any    = 'post' === $group ? get_posts( array( 'post_type' => $name, 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'suppress_filters' => true ) ) : get_terms( array( 'taxonomy' => $name, 'hide_empty' => false, 'number' => 1, 'fields' => 'ids', 'suppress_filter' => true ) );
			if ( array() === $copied && is_array( $any ) && array() !== $any ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/** @return array<int,list<string>> term id => the only languages it exists in */
	public function termPresence(): array {
		return $this->term_presence;
	}

	/** @return array<int,array{langs:?list<string>,written_in:string,why:string}> post id => where it exists and what it is written in */
	public function presence(): array {
		return $this->presence;
	}

	/** @return array<int,array<string,string>> canonical term id => lang => the copy's slug */
	public function termSlugs(): array {
		return $this->term_slugs;
	}

	/** @param array<string,mixed> $item */
	private function note( string $kind, array $item ): void {
		$this->unresolved[ $kind ][] = $item;
	}

	// ----------------------------------------------------------------- media ==

	/**
	 * @param bool $pair false: only the aliases of the copies that exist (buildFor())
	 * @return array<string,int>
	 */
	private function media( bool $pair = true ): array {
		$groups = $this->wpml->groups( 'post_' )['attachment'] ?? array();
		$stats  = array( 'groups' => count( $groups ), 'copies' => 0, 'same_file' => 0, 'alt_translations' => 0, 'title_translations' => 0, 'caption_translations' => 0 );
		foreach ( $groups as $trid => $group ) {
			$original = $this->originalPost( 'attachment', (int) $trid, $group );
			if ( null === $original || null === $group['original'] ) {
				continue;
			}
			$raw_file = $pair ? get_post_meta( $original->ID, '_wp_attached_file', true ) : '';
			$file     = is_scalar( $raw_file ) ? (string) $raw_file : '';
			foreach ( $group['copies'] as $member ) {
				$copy = get_post( $member['id'] );
				if ( ! $copy instanceof \WP_Post ) {
					continue;
				}
				++$stats['copies'];
				$this->alias( 'post', $copy->ID, $original->ID, 'attachment', $member['lang'] );
				if ( ! $pair ) {
					continue;
				}
				$copy_file = get_post_meta( $copy->ID, '_wp_attached_file', true );
				if ( ( is_scalar( $copy_file ) ? (string) $copy_file : '' ) === $file ) {
					++$stats['same_file'];
					$this->same_file[ $copy->ID ] = true;
				}
				$orig_alt = get_post_meta( $original->ID, '_wp_attachment_image_alt', true );
				$copy_alt = get_post_meta( $copy->ID, '_wp_attachment_image_alt', true );
				$pairs    = array(
					'alt'     => array( is_scalar( $orig_alt ) ? (string) $orig_alt : '', is_scalar( $copy_alt ) ? (string) $copy_alt : '' ),
					'title'   => array( (string) $original->post_title, (string) $copy->post_title ),
					'caption' => array( (string) $original->post_excerpt, (string) $copy->post_excerpt ),
				);
				// One text as alt and title is what the alt says: a visitor reads it, the title is the library's.
				if ( $pairs['title'][0] === $pairs['alt'][0] && '' !== $pairs['alt'][1] ) {
					[ $mine, $its ] = array_map( array( $this->extractor, 'unit' ), $pairs['title'] );
					if ( null !== $mine && null !== $its && ! in_array( $pairs['title'][1], $pairs['alt'], true ) ) {
						$this->file_titles[] = array( (string) $mine['hash'], $member['lang'], (string) $its['skeleton'] );
					}
					unset( $pairs['title'] );
				}
				foreach ( $pairs as $what => $texts ) {
					$verdict = $this->pair( array( 'key' => $what, 'source' => $texts[0], 'target' => $texts[1] ), $member['lang'], $copy->ID, false, '', (string) $group['original']['lang'] );
					if ( 'translation' === $verdict || 'lost_mark' === $verdict ) {
						++$stats[ $what . '_translations' ];
					}
				}
			}
		}
		return $stats;
	}

	// ----------------------------------------------------------------- terms ==

	/** @return array<string,mixed> */
	private function terms(): array {
		$default = $this->wpml->defaultLanguage();
		$active  = array_column( $this->wpml->languages(), 'code' );
		$out     = array();
		$copies  = array_diff_key( $this->aliases['post'] ?? array(), array_filter( $this->alias_types['post'] ?? array(), static fn( string $t ): bool => 'attachment' === $t ) );
		foreach ( $this->wpml->groups( 'tax_' ) as $taxonomy => $groups ) {
			if ( 'nav_menu' === $taxonomy ) {
				continue;
			}
			$stats = array( 'mode' => $this->wpml->taxonomyMode( $taxonomy ), 'groups' => count( $groups ), 'copies' => 0, 'name_translations' => 0, 'description_translations' => 0, 'field_translations' => 0, 'slugs' => 0 );
			foreach ( $groups as $trid => $group ) {
				if ( null === $group['original'] ) {
					$this->note( 'group_without_original', array( 'type' => 'tax:' . $taxonomy, 'trid' => $trid ) );
					continue;
				}
				// icl_translations stores term_taxonomy_id for terms.
				$original = self::termByTaxonomyId( $group['original']['id'] );
				if ( null === $original ) {
					$this->note( 'original_missing_or_trashed', array( 'type' => 'tax:' . $taxonomy, 'id' => $group['original']['id'] ) );
					continue;
				}
				if ( $group['original']['lang'] !== $default ) {
					$this->note( 'original_not_default_language', array( 'type' => 'tax:' . $taxonomy, 'id' => $original->term_id, 'lang' => $group['original']['lang'], 'title' => $original->name ) );
				}
				$langs = array_values( array_unique( array_merge( array( (string) $group['original']['lang'] ), array_column( $group['copies'], 'lang' ) ) ) );
				if ( Source::MODE_TRANSLATE === $stats['mode'] && ! str_starts_with( $taxonomy, 'pa_' ) && 'translation_priority' !== $taxonomy && array() !== array_diff( $active, $langs ) ) {
					$this->term_presence[ $original->term_id ] = $langs; // not an attribute's: a variation is chosen by it
				}
				foreach ( $group['copies'] as $member ) {
					$copy = self::termByTaxonomyId( $member['id'] );
					if ( null === $copy ) {
						continue;
					}
					++$stats['copies'];
					$this->alias( 'term', $copy->term_id, $original->term_id, $taxonomy, $member['lang'] );
					// A post that is not a copy (a product WPML has only in English) holds the copy: the close
					// moves it to the original (ImportRows::moveTermCopies()), but an attribute's stays by hand.
					$held = 'translation_priority' === $taxonomy ? array() : array_values( array_diff( PlanContentTexts::postsHolding( $member['id'] ), array_keys( $copies ) ) );
					if ( array() !== $held ) {
						$item = array( 'type' => 'tax:' . $taxonomy, 'id' => $copy->term_id, 'lang' => $member['lang'], 'original' => $original->term_id, 'title' => $copy->name, 'posts' => $held );
						str_starts_with( $taxonomy, 'pa_' ) ? $this->note( 'term_copy_in_use', $item ) : $stats['moved_at_close'][] = $item;
					}
					$this->term_slugs[ $original->term_id ][ $member['lang'] ] = (string) $copy->slug;
					if ( $copy->slug !== $original->slug ) {
						++$stats['slugs'];
					}
					$pairs = array(
						'name'        => array( (string) $original->name, (string) $copy->name ),
						'description' => array( (string) $original->description, (string) $copy->description ),
					);
					foreach ( $pairs as $what => $texts ) {
						$verdict = $this->pair( array( 'key' => $what, 'source' => $texts[0], 'target' => $texts[1] ), $member['lang'], 'term ' . $copy->term_id, false, '', (string) $group['original']['lang'] );
						if ( 'translation' === $verdict || 'lost_mark' === $verdict ) {
							++$stats[ $what . '_translations' ];
						}
					}
					// Each copy keeps its own term meta (Slim SEO's `slim_seo` title and description
					// among them), paired by path as the collector reads the original's.
					foreach ( Align::byKey( PlanContentTexts::termFields( $original->term_id ), PlanContentTexts::termFields( $copy->term_id ) )['pairs'] as $pair ) {
						$verdict = $this->pair( $pair, $member['lang'], 'term ' . $copy->term_id, false, '', (string) $group['original']['lang'] );
						$stats['field_translations'] += (int) ( 'translation' === $verdict || 'lost_mark' === $verdict );
					}
				}
			}
			$out[ $taxonomy ] = $stats;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array<string,string>
	 */
	public static function fieldTexts( array $meta ): array {
		return PlanContentTexts::fieldTexts( $meta );
	}

	/**
	 * @return object{term_id:int,name:string,slug:string,taxonomy:string,description:string,parent:int|string}|null
	 */
	public static function termByTaxonomyId( int $tt_id ): ?object {
		return PlanContentTexts::termByTaxonomyId( $tt_id );
	}

	// ----------------------------------------------------------------- menus ==

	/**
	 * Menus are compared, not merged: a menu whose copies have a different number of items is a different menu,
	 * and one menu with labels translated cannot say it.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function menus(): array {
		$out = array();
		foreach ( $this->wpml->groups( 'tax_' )['nav_menu'] ?? array() as $group ) {
			$members = array_merge( null === $group['original'] ? array() : array( $group['original'] ), $group['copies'] );
			$row        = array();
			$labels     = array();
			$orig_slots = array();
			foreach ( $members as $member ) {
				$menu = self::termByTaxonomyId( $member['id'] );
				if ( null === $menu ) {
					continue;
				}
				do_action( 'wpml_switch_language', $member['lang'] ); // WPML swaps a copy's id for the current language's menu
				$items = wp_get_nav_menu_items( $menu->term_id ) ?: array();
				do_action( 'wpml_switch_language', null );
				$labels[ $member['lang'] ] = self::menuLabels( $items );
				if ( null !== $group['original'] && $member === $group['original'] ) {
					$orig_slots = array_map( static fn( object $i ): string => \ZeroLingua\Frontend\MenuTranslator::slotOf( $i ), array_values( $items ) );
				}
				// Labels paired by position where the copy has the original's shape (Marco, chat 11-10).
				if ( null !== $group['original'] && $member !== $group['original'] ) {
					$source = $labels[ $group['original']['lang'] ] ?? null;
					foreach ( null === $source ? array() : Align::byPosition( $source, $labels[ $member['lang'] ] )['pairs'] as $pair ) {
						$this->pair( $pair, $member['lang'], 'term ' . $menu->term_id, false, $orig_slots[ (int) $pair['key'] ] ?? '', (string) $group['original']['lang'] );
					}
				}
				$row[ $member['lang'] ] = array(
					'menu'   => $menu->term_id,
					'name'   => $menu->name,
					'items'  => count( $items ),
					'labels' => array_slice( $labels[ $member['lang'] ], 0, 30 ),
				);
				if ( null !== $group['original'] && $member !== $group['original'] ) {
					$this->alias( 'term', $menu->term_id, self::termByTaxonomyId( $group['original']['id'] )?->term_id ?? 0, 'nav_menu', (string) $member['lang'] );
				}
			}
			$counts = array_unique( array_column( $row, 'items' ) );
			$out[]  = array( 'languages' => $row, 'same_shape' => count( $counts ) <= 1 );
			if ( count( $counts ) > 1 ) {
				$first = reset( $row );
				if ( false !== $first ) {
					$this->note( 'menu_differs_per_language', array( 'menu' => $first['name'], 'id' => $first['menu'], 'items' => array_map( static fn( array $r ): int => $r['items'], $row ), 'menus' => array_slice( array_map( static fn( array $r ): int => $r['menu'], $row ), 1, null, true ) ) );
				}
			}
		}
		return $out;
	}

	/** L25547: a text a copy left as its source is a variant where the phrase has another translation; the rest waits in same(). */
	private function sameAsVariants(): void {
		foreach ( $this->same as $hash => $langs ) {
			foreach ( array_intersect_key( $langs, $this->translations[ $hash ] ?? array() ) as $lang => $ids ) {
				$this->translations[ $hash ][ $lang ][ $this->sources[ $hash ] ] = array_merge( $this->translations[ $hash ][ $lang ][ $this->sources[ $hash ] ] ?? array(), $ids );
				unset( $this->same[ $hash ][ $lang ] );
			}
		}
	}

	/**
	 * @param array<int,object> $items
	 * @return list<string>
	 */
	public static function menuLabels( array $items ): array {
		return PlanContentTexts::menuLabels( $items );
	}

	// ------------------------------------------------------------- conflicts ==

	/** @return array<string,mixed> */
	private function conflicts(): array {
		$count    = 0;
		$examples = array();
		$rows     = 0;
		$own      = 0;
		foreach ( $this->translations as $hash => $langs ) {
			foreach ( $langs as $lang => $variants ) {
				++$rows;
				if ( count( $variants ) < 2 ) {
					continue;
				}
				if ( count( array_intersect_key( $variants, $this->placeless[ $hash ][ $lang ] ?? array() ) ) < 2 ) {
					++$own; // each page keeps its own (ImportAside::writeSlots())
					continue;
				}
				++$count;
				if ( count( $examples ) < self::EXAMPLES ) {
					$shown = array();
					foreach ( $variants as $text => $ids ) {
						$shown[] = array( 'text' => mb_substr( (string) $text, 0, 120 ), 'in' => array_slice( array_unique( $ids ), 0, 6 ), 'pages' => $this->pagesOf( (string) $hash, (string) $lang, (string) $text ) );
					}
					$examples[] = array( 'source' => mb_substr( $this->sources[ $hash ], 0, 120 ), 'lang' => $lang, 'variants' => $shown );
				}
			}
		}
		return array( 'memory_rows' => $rows, 'sources' => count( $this->translations ), 'conflicting_rows' => $count, 'own_rows' => $own, 'examples' => $examples );
	}

	// --------------------------------------------------------------- aliases ==

	/** @return array<string,array<string,int>> kind => type => copies */
	private function aliasSummary(): array {
		$out = array();
		foreach ( $this->alias_types as $kind => $types ) {
			foreach ( $types as $type ) {
				$out[ $kind ][ $type ] = ( $out[ $kind ][ $type ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private function references(): array {
		return PlanReferences::scan( $this->wpml, $this->aliases, $this->alias_types, $this->id_columns );
	}

	/**
	 * @param array<int|string,mixed> $tree
	 * @param array<int,int>          $posts
	 * @return array{tree:array<int|string,mixed>,ids:list<int>,changed:int}
	 */
	public static function repointElementorTree( array $tree, array $posts ): array {
		return PlanReferences::repointElementorTree( $tree, $posts );
	}

	// --------------------------------------------------------------- strings ==

	/**
	 * String Translation: per context, how much is a person's work and how much a `.mo`
	 * file's; and the manual translations by where the import writes them
	 * (Source::stringKind()), counted the way the strings step counts them.
	 *
	 * @return array{contexts:list<array<string,mixed>>,by_kind:array<string,array{translations:int,default_language_to_swap:int}>}
	 */
	private function strings(): array {
		$contexts = array();
		foreach ( $this->wpml->stringContexts() as $context ) {
			if ( 0 === array_sum( $context['manual'] ) && 0 === array_sum( $context['mo'] ) ) {
				continue;
			}
			$contexts[] = $context;
		}
		$default = $this->wpml->defaultLanguage();
		$by_kind = array();
		foreach ( $this->wpml->manualStringRows() as $row ) {
			$kind              = Source::stringKind( $row );
			$by_kind[ $kind ] ??= array( 'translations' => 0, 'default_language_to_swap' => 0 );
			++$by_kind[ $kind ]['translations'];
			if ( $row['lang'] === $default && $row['source_language'] !== $default && $row['text'] !== $row['source'] && in_array( $kind, array( Source::STRING_OPTION, Source::STRING_REGISTERED ), true ) ) {
				++$by_kind[ $kind ]['default_language_to_swap'];
			}
		}
		return array(
			'contexts' => $contexts,
			'by_kind'  => $by_kind,
		);
	}

	// --------------------------------------------------------------- options ==

	/**
	 * WPML's multilingual options and admin texts, as the `options` step would list them
	 * (Options): per multilingual option, the paths that are texts and
	 * addresses and what is left to a person; and how many admin-text paths come along.
	 *
	 * @return array{multilingual:array<string,array{texts:int,addresses:int,by_hand:list<string>}>,admin_texts:int}
	 */
	private function options(): array {
		$default = $this->wpml->defaultLanguage();
		$langs   = array_values( array_diff( array_column( $this->wpml->languages(), 'code' ), array( $default ) ) );
		$home_opt = get_option( 'home' );
		$home     = is_scalar( $home_opt ) ? (string) $home_opt : '';
		$is_text = fn( string $text ): bool => null !== $this->extractor->unit( $text ) && ! Options::isToken( $text );
		$out     = array(
			'multilingual' => array(),
			'admin_texts'  => 0,
		);
		foreach ( $this->wpml->multilingualOptions( $langs ) as $option => $found ) {
			if ( Options::servedElsewhere( (string) $option ) ) {
				continue;
			}
			$read = Options::read( (string) $option, $found['value'], $found['copies'], $is_text, static fn( string $text ): bool => Options::isAddress( $text, $home ) );
			if ( array() === $read['paths'] && array() === $read['by_hand'] ) {
				continue;
			}
			$kinds                          = array_count_values( $read['paths'] );
			$out['multilingual'][ $option ] = array(
				'texts'     => (int) ( $kinds[ \ZeroLingua\Frontend\OptionTexts::TEXT ] ?? 0 ),
				'addresses' => (int) ( $kinds[ \ZeroLingua\Frontend\OptionTexts::URL ] ?? 0 ),
				'by_hand'   => array_slice( $read['by_hand'], 0, self::EXAMPLES ),
			);
		}
		$seen = array();
		foreach ( $this->wpml->manualStringRows() as $row ) {
			if ( Source::STRING_OPTION !== Source::stringKind( $row ) || $row['lang'] === $default || 'admin_texts_woocommerce_gateways' === $row['context'] ) {
				continue;
			}
			$where = ImportStrings::optionPath( $row['context'], $row['name'] );
			if ( null !== $where && ! Options::servedElsewhere( $where[0] ) ) {
				$seen[ $where[0] . "\0" . implode( "\0", $where[1] ) ] = true;
			}
		}
		$out['admin_texts'] = count( $seen );
		return $out;
	}

	// ------------------------------------------------------------ unresolved ==

	/** @return array<string,array{count:int,examples:list<array<string,mixed>>}> */
	private function unresolvedSummary(): array {
		$out = array();
		foreach ( $this->unresolved as $kind => $items ) {
			$out[ $kind ] = array( 'count' => count( $items ), 'examples' => array_slice( $items, 0, self::EXAMPLES ) );
		}
		ksort( $out );
		return $out;
	}
}

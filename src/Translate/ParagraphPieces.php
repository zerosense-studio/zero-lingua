<?php
/**
 * Which composed paragraphs a piece belongs to, read from the trees (nothing in the store ties a
 * run's tombstone to its composed copy), so removing an unowned row (PLAN-DEUDA D1, `/source-rows/forget`)
 * cannot cost another paragraph. Trees: posts whose membership has an inline row, posts the pass
 * skipped, and trashed posts with Etch blocks. Refused while the site is not settled. Written to
 * Store\ParagraphRuns (DB_VERSION 13) and read from there once filled; never asked on a render.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Store\ParagraphRuns;
use ZeroLingua\Store\StringMembership;

final class ParagraphPieces {

	/** Posts whose content is read per query. */
	private const CHUNK = 200;

	public function __construct( private readonly Extractor $extractor ) {}

	/** Can the trees be trusted to be the whole answer right now? No pass pending, and the carry settled. */
	public static function settled(): bool {
		return false === get_option( Recollector::CURSOR_OPTION, false ) && ParagraphCarry::settled();
	}

	/**
	 * The paragraphs that hold these runs: run hash => every occurrence of every paragraph with it as a run (with
	 * its block). A run no paragraph holds is absent; null while not settled.
	 *
	 * @param string[] $runs
	 * @return array<string,array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}>>|null
	 */
	public function holding( array $runs ): ?array {
		if ( ! self::settled() ) {
			return null;
		}
		$wanted = array_fill_keys( array_map( 'strval', $runs ), true );
		/** @var array<string,array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}>> $out */
		$out = array();
		if ( ParagraphRuns::authoritative() ) {
			// The table names the posts; their trees are read again for the blocks (what a
			// page prints is asked of the block), and the posts the pass skipped are read
			// whatever the table says of them.
			$posts = array_keys( Recollector::skipped() );
			foreach ( ( new ParagraphRuns() )->postsHolding( array_keys( $wanted ) ) as $ids ) {
				$posts = array_merge( $posts, $ids );
			}
			foreach ( $this->occurrences( $posts ) as $occurrence ) {
				foreach ( $occurrence['runs'] as $run ) {
					if ( isset( $wanted[ $run ] ) ) {
						$out[ $run ][] = $occurrence;
					}
				}
			}
			return $out;
		}
		$this->scan(
			static function ( array $occurrence ) use ( $wanted, &$out ): void {
				foreach ( $occurrence['runs'] as $run ) {
					if ( isset( $wanted[ $run ] ) ) {
						$out[ $run ][] = $occurrence;
					}
				}
			}
		);
		return $out;
	}

	/**
	 * WHICH OF THESE HASHES ARE A RUN OF SOME PARAGRAPH — the same answer as holding(), as a set, and without
	 * keeping a single block: the list of tombstones asks it about every row it has.
	 *
	 * @param string[] $hashes
	 * @return array<int,string>|null
	 */
	public function piecesAmong( array $hashes ): ?array {
		if ( ! self::settled() ) {
			return null;
		}
		$wanted = array_fill_keys( array_map( 'strval', $hashes ), true );
		$found  = array();
		$keep   = static function ( array $occurrence ) use ( $wanted, &$found ): void {
			foreach ( $occurrence['runs'] as $run ) {
				if ( isset( $wanted[ $run ] ) ) {
					$found[ $run ] = true;
				}
			}
		};
		if ( ParagraphRuns::authoritative() ) {
			$found = array_fill_keys( array_keys( ( new ParagraphRuns() )->postsHolding( array_keys( $wanted ) ) ), true );
			foreach ( $this->occurrences( array_keys( Recollector::skipped() ) ) as $occurrence ) {
				$keep( $occurrence );
			}
			return array_keys( $found );
		}
		$this->scan( $keep );
		return array_keys( $found );
	}

	/**
	 * FOR A QUERY THAT HAS TO LEAVE THE PIECES OUT BY ITSELF — the list of tombstones, whose
	 * rows are mostly pieces on a site that composed its paragraphs: a predicate over the
	 * strings alias `$alias` that drops every row the table knows as a run, or '' while the
	 * table is not authoritative. It is a first cut, not the answer: the caller still asks
	 * piecesAmong() of what is left (the posts the pass skipped are not in the table).
	 */
	public function notAPieceSql( string $alias ): string {
		return ParagraphRuns::authoritative() ? ParagraphRuns::notAPieceSql( $alias ) : '';
	}

	/**
	 * THE WRITE — a post's rows in Store\ParagraphRuns, from its own tree, where membership is written (save_post,
	 * the re-collect pass).
	 *
	 * @param mixed $post
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$store = new ParagraphRuns();
		if ( 'auto-draft' === $post->post_status ) {
			$store->forgetPost( $post_id );
			return;
		}
		$rows = array();
		$out  = array();
		if ( is_string( $post->post_content ) && '' !== $post->post_content && str_contains( $post->post_content, 'wp:etch/' ) ) {
			$this->walk( parse_blocks( $post->post_content ), $post_id, new EtchParagraph( $this->extractor ), $out );
		}
		foreach ( $out as $occurrence ) {
			foreach ( $occurrence['runs'] as $run ) {
				$rows[] = array(
					'run'       => $run,
					'paragraph' => $occurrence['hash'],
				);
			}
		}
		$store->replacePost( $post_id, $rows );
	}

	/** The trash, at the end of the fill: the pass leaves it out, but its rows must be in the table before it may answer. */
	public function fillTrash( float $deadline = PHP_FLOAT_MAX ): bool {
		global $wpdb;
		$shape = Recollector::shape();
		$state = get_option( Persisted::PARAGRAPH_TRASH_FILL, array() );
		// Another shape's walk is not this one's: it starts again from the first post.
		$state = is_array( $state ) && ( $state['shape'] ?? '' ) === $shape ? $state : array();
		if ( ! empty( $state['done'] ) ) {
			return true;
		}
		$after = (int) ( $state['after'] ?? 0 );
		if ( ! empty( $state['in'] ) ) {
			// A RUN DIED INSIDE THIS TRASHED POST (a fatal, a time limit): it is not entered
			// again. Its rows are written the day it is restored (`untrashed_post`).
			$after = max( $after, (int) $state['in'] );
			error_log( '[ZeroLingua] Re-collect pass: the trashed post ' . (int) $state['in'] . ' killed the run that filled its paragraph rows; it is skipped, and filled when it is restored.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a skipped post is a real defect somebody has to see.
		}
		$save = static function ( array $fields ) use ( $shape ): void {
			update_option( Persisted::PARAGRAPH_TRASH_FILL, array( 'shape' => $shape ) + $fields, false );
		};
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_content LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d", '%' . $wpdb->esc_like( 'wp:etch/' ) . '%', $after, self::CHUNK ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $ids as $id ) {
				$save( array( 'after' => $after, 'in' => $id ) );
				try {
					$post = get_post( $id );
					if ( $post instanceof \WP_Post ) {
						$this->onSave( $id, $post );
					}
				} catch ( \Throwable $e ) {
					error_log( '[ZeroLingua] Re-collect pass: the paragraph rows of the trashed post ' . $id . ' could not be filled (' . $e->getMessage() . '); it is skipped, and filled when it is restored.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a skipped post is a real defect somebody has to see.
				}
				$after = $id;
				if ( microtime( true ) >= $deadline ) {
					$save( array( 'after' => $after, 'in' => 0 ) );
					return false;
				}
			}
			if ( count( $ids ) < self::CHUNK ) {
				$save( array( 'after' => $after, 'in' => 0, 'done' => true ) );
				return true;
			}
			$save( array( 'after' => $after, 'in' => 0 ) );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/** The fill of the trash is over for this pass: its record goes (a later pass walks it again). */
	public static function forgetTrashFill(): void {
		delete_option( Persisted::PARAGRAPH_TRASH_FILL );
	}

	/**
	 * The post is deleted for good: its rows go.
	 *
	 * @param int $post_id
	 */
	public function onDelete( $post_id ): void {
		( new ParagraphRuns() )->forgetPost( (int) $post_id );
	}

	/**
	 * Every candidate tree walked once, each paragraph handed to $visit and let go: nothing
	 * the size of the site is held, only what the visitor keeps.
	 *
	 * @param callable(array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}):void $visit
	 */
	private function scan( callable $visit ): void {
		foreach ( array_chunk( $this->candidates(), self::CHUNK ) as $chunk ) {
			foreach ( $this->occurrences( $chunk ) as $occurrence ) {
				$visit( $occurrence );
			}
		}
	}

	/**
	 * The posts whose trees can hold a paragraph that matters — see the class docblock.
	 *
	 * @return array<int,int>
	 */
	public function candidates(): array {
		global $wpdb;
		$held    = ( new StringMembership() )->postsWithMarkup();
		$trash   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_content LIKE %s", '%' . $wpdb->esc_like( 'wp:etch/' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$to_int = static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0;
		$ids    = array_merge( array_map( $to_int, $held ), array_map( $to_int, array_keys( Recollector::skipped() ) ), array_map( $to_int, $trash ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * THE COMPOSED PARAGRAPHS OF THESE POSTS' TREES, one entry per OCCURRENCE (the same sentence twice is two
	 * blocks, and each is served on its own): the composed row's hash and html, the block, and its runs' hashes.
	 *
	 * @param int[] $post_ids
	 * @return array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}>
	 */
	public function occurrences( array $post_ids ): array {
		global $wpdb;
		$post_ids  = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		$paragraph = new EtchParagraph( $this->extractor );
		$out       = array();
		foreach ( array_chunk( $post_ids, self::CHUNK ) as $chunk ) {
			// The content only, a chunk at a time: priming WordPress' post cache for every
			// Etch page of a site would hold them all in memory at once.
			$rows = (array) $wpdb->get_results( 'SELECT ID, post_content FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', $chunk ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- integers, cast above
			foreach ( $rows as $row ) {
				$content = (string) $row['post_content'];
				if ( '' === $content ) {
					continue;
				}
				$this->walk( parse_blocks( $content ), (int) $row['ID'], $paragraph, $out );
			}
		}
		return $out;
	}

	/**
	 * @param array<int|string,mixed>                                                                                    $nodes
	 * @param array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}> $out
	 */
	private function walk( array $nodes, int $post_id, EtchParagraph $paragraph, array &$out ): void {
		foreach ( $nodes as $node ) {
			// A `translate="no"` subtree holds no paragraph of the page's: none of its rows is
			// collected (Extractor::walk), so none of its runs is a piece of one (NoTranslate).
			if ( ! is_array( $node ) || NoTranslate::block( $node ) ) {
				continue;
			}
			$composed = $paragraph->compose( $node );
			if ( null !== $composed ) {
				$unit = $this->extractor->unit( (string) $composed['html'] );
				if ( null !== $unit ) {
					$runs = array();
					foreach ( $composed['runs'] as $run ) {
						$run_unit = $this->extractor->unit( (string) $run['text'] );
						if ( null !== $run_unit ) {
							$runs[] = (string) $run_unit['hash'];
						}
					}
					$out[] = array(
						'post'  => $post_id,
						'hash'  => (string) $unit['hash'],
						'html'  => (string) $composed['html'],
						'block' => $node,
						'runs'  => array_values( array_unique( $runs ) ),
					);
				}
				continue; // the runs are inside; nothing below is a paragraph of its own
			}
			if ( ! empty( $node['innerBlocks'] ) && is_array( $node['innerBlocks'] ) ) {
				$this->walk( $node['innerBlocks'], $post_id, $paragraph, $out );
			}
		}
	}
}

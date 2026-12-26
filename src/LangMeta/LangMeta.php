<?php
/**
 * Per-language non-text field wiring (active only when lang_meta or its filter lists keys):
 * registers the editor metabox, delete cleanup, post-list states, media-library usage note
 * and the deleted-file admin notice.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Frontend\PerLanguageMeta;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;

final class LangMeta {

	/** @var array<int,list<array{key:string,label:string,lang:string,type:string}>>|null */
	private ?array $screen_broken = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly ?ContentLanguages $languages = null
	) {}

	/** True only when at least one post-meta key is held per language. */
	public static function active(): bool {
		return array() !== PerLanguageMeta::keys();
	}

	public function register(): void {
		add_action( 'delete_attachment', array( Integrity::class, 'onDeletePost' ), 10, 2 );
		add_action( 'before_delete_post', array( Integrity::class, 'onDeletePost' ), 10, 2 );
		if ( ! is_admin() ) {
			return;
		}
		( new ValuesBox( $this->registry, $this->languages ) )->register();
		( new GoneNotice( $this->registry ) )->register();
		add_filter( 'display_post_states', array( $this, 'postStates' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'attachmentUses' ), 10, 2 );
	}

	/**
	 * Append a plain-language post state on edit.php when a post has a missing/trashed file.
	 *
	 * @param mixed $states array<string,string>
	 * @param mixed $post   \WP_Post
	 * @return mixed
	 */
	public function postStates( $states, $post ) {
		if ( ! is_array( $states ) || ! $post instanceof \WP_Post ) {
			return $states;
		}
		if ( null === $this->screen_broken ) {
			$posts = (array) ( $GLOBALS['wp_query']->posts ?? array() );
			$ids   = array_values(
				array_unique(
					array_filter(
						array_map(
							static fn( $p ): int => is_object( $p ) && isset( $p->ID ) ? (int) $p->ID : ( is_numeric( $p ) ? (int) $p : 0 ),
							$posts
						)
					)
				)
			);
			if ( array() === $ids ) {
				$ids = array( $post->ID );
			}
			$this->screen_broken = Integrity::brokenForPosts( $ids );
		}
		$broken = $this->screen_broken[ $post->ID ] ?? array();
		if ( array() === $broken ) {
			return $states;
		}
		$langs = array();
		$file  = false;
		foreach ( $broken as $item ) {
			$lang                   = $this->registry->get( $item['lang'] );
			$raw_lname              = $lang['native_name'] ?? $lang['english_name'] ?? $item['lang'];
			$langs[ $item['lang'] ] = is_scalar( $raw_lname ) ? (string) $raw_lname : $item['lang'];
			if ( Fields::TYPE_ATTACHMENT === $item['type'] ) {
				$file = true;
			}
		}
		$list                           = esc_html( implode( ', ', array_values( $langs ) ) );
		$states['zl_lang_meta_missing'] = $file
			/* translators: %s: comma-separated list of language names whose file is missing. */
			? sprintf( __( 'Missing file (%s)', 'zero-lingua' ), $list )
			/* translators: %s: comma-separated list of language names whose linked item is missing. */
			: sprintf( __( 'Missing item (%s)', 'zero-lingua' ), $list );
		return $states;
	}

	/**
	 * Show where an attachment is used as a per-language version in the Media Library modal/screen.
	 *
	 * @param mixed $fields     array<string,array<string,mixed>>
	 * @param mixed $attachment \WP_Post
	 * @return mixed
	 */
	public function attachmentUses( $fields, $attachment ) {
		if ( ! is_array( $fields ) || ! $attachment instanceof \WP_Post ) {
			return $fields;
		}
		$uses = Integrity::usesOf( $attachment->ID );
		if ( array() === $uses ) {
			return $fields;
		}
		$items = array();
		foreach ( $uses as $use ) {
			if ( ! current_user_can( 'edit_post', $use['post'] ) ) {
				continue;
			}
			$lang      = $this->registry->get( $use['lang'] );
			$raw_lname = $lang['native_name'] ?? $lang['english_name'] ?? $use['lang'];
			$lname     = is_scalar( $raw_lname ) ? (string) $raw_lname : $use['lang'];
			$url   = get_edit_post_link( $use['post'], 'raw' );
			$title = '' !== $use['title'] ? $use['title'] : '#' . $use['post'];
			$link  = $url ? sprintf( '<a href="%s">%s</a>', esc_url( $url . '#zl-lm-field-' . sanitize_html_class( $use['key'] ) ), esc_html( $title ) ) : esc_html( $title );
			/* translators: 1: language name, 2: linked post title, 3: human field label. */
			$items[] = sprintf( __( '%1$s version of %2$s (%3$s)', 'zero-lingua' ), esc_html( $lname ), $link, esc_html( $use['label'] ) );
		}
		if ( array() === $items ) {
			return $fields;
		}
		$fields['zl_lang_meta_uses'] = array(
			'label' => __( 'Zerø Lingua', 'zero-lingua' ),
			'input' => 'html',
			'html'  => '<div class="zl-lm__uses">' . implode( '<br>', $items ) . '</div>',
		);
		return $fields;
	}
}

<?php
/**
 * Per-post sidebar box: read-only per-language status, a door into each language, and optional SEO
 * title/description overrides. Visibility is per language (`live`), so there are no publish checkboxes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\Authz;
use ZeroLingua\Seo\MetaApplier;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\Status;

final class PostMetabox {

	public const SEO_TITLE = '_zl_seo_title';
	public const SEO_DESC  = '_zl_seo_desc';

	/**
	 * Statuses whose URL exists but leads nowhere useful. Only `trash` qualifies: a trashed post keeps its slug
	 * (core suffixes it `__trashed`), so the path test below would happily build a link to it.
	 */
	private const NO_URL_STATUSES = array( 'trash' );

	/**
	 * Which languages the post exists in and is written in. Null leaves the
	 * «Languages» control out of the box and out of the save. Not promoted, so an
	 * instance built without the constructor (the save tests) reads null, not an error.
	 */
	private ?ContentLanguages $languages = null;

	/**
	 * «This content looks written in English» (Admin\LanguageNotice). Null while the
	 * plugin is dormant, and in an instance built without the constructor.
	 */
	private ?LanguageNotice $written = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly Authz $authz,
		/**
		 * Null while the plugin is DORMANT (WPML active): Hub is not constructed at
		 * all there, and a box without doors is exactly right — under WPML the
		 * translations are not ours to open.
		 */
		private readonly ?Hub $hub = null,
		?ContentLanguages $languages = null,
		?LanguageNotice $written = null
	) {
		$this->languages = $languages;
		$this->written   = $written;
	}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/** Status-row + unified box styling and interactive controls + block-editor refresh. */
	public function enqueueAssets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$ver = static fn( string $f ): string => (string) ( @filemtime( ZERO_LINGUA_DIR . $f ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		wp_enqueue_style( 'zl-tokens', ZERO_LINGUA_URL . 'assets/zl-tokens.css', array(), $ver( 'assets/zl-tokens.css' ) );
		wp_enqueue_style( 'zl-admin-posts', ZERO_LINGUA_URL . 'assets/admin-posts.css', array( 'zl-tokens' ), $ver( 'assets/admin-posts.css' ) );

		// Runs in both block editor (interactive controls + post-save REST refresh via lazy wp.data)
		// and classic editor (interactive All/Selected switches and popovers).
		wp_enqueue_script( 'zl-admin-posts', ZERO_LINGUA_URL . 'assets/admin-posts.js', array(), $ver( 'assets/admin-posts.js' ), true );
		wp_localize_script(
			'zl-admin-posts',
			'ZL_POSTBOX',
			array(
				'rest'         => esc_url_raw( rest_url( 'zero-lingua/v1/postbox-rows' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'lastLangMsg'  => __( 'At least one language must stay on.', 'zero-lingua' ),
				'redirectPref' => '→ 301 ',
				/* translators: 1: excluded language name, 2: target redirect language name. */
				'pop301Tpl'    => __( '%1$s is off for this post. Its URL sends a permanent redirect (301) to %2$s and leaves %1$s menus, listings, sitemap and switcher.', 'zero-lingua' ),
			)
		);
	}

	/** The refresh seam. */
	public function registerRoutes(): void {
		register_rest_route(
			'zero-lingua/v1',
			'/postbox-rows',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restRows' ),
				'permission_callback' => static function ( $request ): bool {
					$post_id = (int) $request->get_param( 'post_id' );
					return $post_id > 0 && current_user_can( 'edit_post', $post_id );
				},
				'args'                => array(
					'post_id' => array( 'required' => true, 'type' => 'integer' ),
				),
			)
		);
	}

	/** @param \WP_REST_Request $request */
	public function restRows( $request ): \WP_REST_Response {
		$raw_id = $request->get_param( 'post_id' );
		$post   = get_post( is_numeric( $raw_id ) ? (int) $raw_id : 0 );
		return rest_ensure_response(
			array( 'html' => $post ? wp_kses( $this->rowsHtml( $post ), self::allowedHtml() ) : '' )
		);
	}

	public function add(): void {
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			add_meta_box( 'zl_box', 'Zerø Lingua', array( $this, 'render' ), $type, 'side' );
		}
	}

	public function render( \WP_Post $post ): void {
		wp_nonce_field( 'zl_metabox', 'zl_metabox_nonce' );

		// Wrapped so the block-editor REST refresh patches only this block and leaves
		// unsaved SEO inputs below it untouched (post-metabox-refresh.spec.js).
		echo '<div class="zl-pb zl-admin" data-zl-postbox-rows>';
		echo wp_kses( $this->rowsHtml( $post ), self::allowedHtml() );
		echo '</div>';

		$this->renderSeo( $post );
	}

	/**
	 * Unified per-language box: 3px micro progress bar, All/Selected segmented control,
	 * one row per language (Source badge separate from Written in; native switch only in
	 * Selected; clickable translation-bar link; inline 301 with `?` popover), Written in
	 * selector and console door. Also the exact markup returned by /postbox-rows.
	 */
	private function rowsHtml( \WP_Post $post ): string {
		$enabled = $this->registry->enabled();
		$default = $this->registry->default();
		$targets = array_values( array_filter( $enabled, static fn( array $l ): bool => empty( $l['default'] ) ) );

		$out = null !== $this->written ? $this->written->html( PostAbsent::POST, $post->ID ) : '';
		if ( array() === $targets ) {
			return $out . '<p class="description">' . esc_html__( 'No target languages enabled yet.', 'zero-lingua' ) . '</p>';
		}

		$source_code = self::str( $default['code'] ?? '' );
		$source_name = self::str( $default['native_name'] ?? $default['english_name'] ?? $source_code );
		$langs_store = count( $enabled ) >= 2 ? $this->languages : null;
		$has_ctrl    = null !== $langs_store;
		$set         = null !== $langs_store ? $langs_store->setOf( PostAbsent::POST, $post->ID ) : null;
		$redirects   = null !== $langs_store ? $langs_store->redirectsOf( PostAbsent::POST, $post->ID ) : array();
		$written     = null !== $langs_store ? $langs_store->writtenIn( PostAbsent::POST, $post->ID ) : '';
		$only        = null !== $set;

		$can_go_live = $this->authz->canApproveOwnerless();
		$panel_door  = BuilderPanel::postUrl( $post->ID );
		$hub         = $this->hub;
		$linkable    = null !== $hub && self::hasResolvablePath( $post->post_status, (string) get_page_uri( $post->ID ) );

		$this->status->primeRows( array( $post->ID ), array_map( static fn( array $l ): string => self::str( $l['code'] ?? '' ), $targets ) );

		[ $active_codes, $lang_names ] = LanguagesField::activeAndNames( $enabled, $set );
		$redirect_code                 = ContentLanguages::defaultRedirectTarget( $active_codes, $this->registry ) ?: $source_code;
		$can_pick                      = $has_ctrl && count( $active_codes ) >= 2;
		/* translators: 1: excluded language name, 2: target redirect language name. */
		$pop_tpl = __( '%1$s is off for this post. Its URL sends a permanent redirect (301) to %2$s and leaves %1$s menus, listings, sitemap and switcher.', 'zero-lingua' );

		$segs       = '';
		$rows_html  = '';
		$n_review   = 0;
		$n_left     = 0;
		$n_off      = 0;
		$is_last_on = 1 === count( $active_codes );
		$own_hashes = $this->status->postHashes( $post->ID );

		foreach ( $enabled as $lang ) {
			$code = self::str( $lang['code'] ?? '' );
			if ( '' === $code ) {
				continue;
			}
			$name     = $lang_names[ $code ];
			$is_src   = $code === $source_code;
			$is_on    = ! $only || in_array( $code, (array) $set, true );
			$is_w_oth = '' !== $written && $code === $written && ! $is_src;
			$is_live  = ! empty( $lang['live'] );

			if ( ! $is_on ) {
				++$n_off;
			}

			$c     = null;
			$shown = '';
			$label = '';
			if ( ! $is_src ) {
				$c     = $this->status->completenessOf( $own_hashes, $code, $post->ID );
				$label = Status::label( $c );
				$shown = Status::shown( $c );
				if ( ! $is_w_oth ) {
					$base = ( 'translated' === $shown || 'none' === $label ) ? 'done' : ( in_array( $shown, array( 'needs_review', 'review' ), true ) ? 'clay' : 'sky' );
					if ( ! $is_on ) {
						$segcls = 'zl-pb__seg--off';
					} else {
						$segcls = 'zl-pb__seg--' . $base;
						if ( 'clay' === $base ) {
							++$n_review;
						} elseif ( 'sky' === $base ) {
							++$n_left;
						}
					}
					$segs .= sprintf( '<span class="zl-pb__seg %s" data-zl-pb-seg="%s" data-base="%s" title="%s"></span>', esc_attr( $segcls ), esc_attr( $code ), esc_attr( $base ), esc_attr( $name ) );
				}
			}

			/* translators: %s: language name (e.g. Español). */
			$sw = $has_ctrl ? LanguagesField::switchHtml( $code, $is_on, $is_last_on, sprintf( __( 'Show this post in %s', 'zero-lingua' ), $name ) ) : '';

			$can_bar = $linkable && ! $is_src && ! $is_w_oth && 'none' !== $label;
			$nm_html = $can_bar && null !== $hub
				? sprintf(
					'<a class="zl-pb__name" href="%s" target="_blank" rel="noopener" title="%s"><span>%s</span><span class="zl-pb__arr" aria-hidden="true">↗</span></a>',
					esc_url( $hub->rows()->esUrl( $post->ID, $lang ) . '#zl-es=' . rawurlencode( $code ) ),
					/* translators: %s: language name (e.g. Español). */
					esc_attr( sprintf( __( 'Open %s page in translation bar', 'zero-lingua' ), $name ) ),
					esc_html( $name )
				)
				: '<span class="zl-pb__name"><span>' . esc_html( $name ) . '</span></span>';

			$tag = $is_src
				? '<span class="zl-pb__tag" title="' . esc_attr__( 'Site source language', 'zero-lingua' ) . '">' . esc_html__( 'Source', 'zero-lingua' ) . '</span>'
				: '';

			$offline = '';
			if ( ! $is_src && ! $is_live ) {
				$offline = $can_go_live
					? sprintf(
						'<a class="zl-postbox__offline zl-postbox__offline--door" href="%s" target="_blank" rel="noopener" title="%s">%s</a>',
						esc_url( $panel_door ),
						esc_attr__( 'Not reaching visitors. Open the console to take this language live.', 'zero-lingua' ),
						esc_html__( 'not live', 'zero-lingua' )
					)
					: sprintf(
						'<span class="zl-postbox__offline" title="%s">%s</span>',
						esc_attr__( 'Not reaching visitors. An editor can take this language live.', 'zero-lingua' ),
						esc_html__( 'not live', 'zero-lingua' )
					);
			}

			$active_st = '';
			if ( ! $is_src ) {
				if ( 'none' === $label ) {
					$active_st = '<span class="zl-postbox__row--muted">—</span>';
				} else {
					$slug_st   = str_replace( '_', '-', $shown );
					$active_st = sprintf(
						'<span class="zl-pb__st"><span class="zl-pb__dot zl-pb__dot--%s" aria-hidden="true"></span><span class="zl-postbox__status zl-postbox__status--%s" title="%s">%s</span></span>',
						esc_attr( $slug_st ),
						esc_attr( $slug_st ),
						esc_attr( Status::stateWord( $shown ) . ' · ' . Status::figures( $c ) ),
						esc_html( Status::leftWords( $c ) )
					);
				}
			}

			$r301_html     = LanguagesField::redirectHtml( $has_ctrl, $active_codes, $lang_names, $source_name, $redirects, $code, $name, $redirect_code, $is_on, $can_pick, $pop_tpl );
			$written_badge = ! $is_src ? '<span class="zl-pb__written">' . esc_html__( 'Written in', 'zero-lingua' ) . '</span>' : '';
			$row_cls       = 'zl-pb__row' . ( $is_src ? ' is-source' : '' ) . ( $is_on ? '' : ' is-off' ) . ( $is_w_oth ? ' is-written' : '' );
			$rows_html    .= sprintf(
				'<li class="%s" data-zl-pb-row="%s" data-name="%s" data-live="%s">%s%s%s%s<span class="zl-pb__rt"><span class="zl-pb__stwrap">%s</span>%s%s</span></li>',
				esc_attr( $row_cls ),
				esc_attr( $code ),
				esc_attr( $name ),
				( $is_src || $is_live ) ? '1' : '0',
				$sw,
				$nm_html,
				$tag,
				$offline,
				$active_st,
				$written_badge,
				$r301_html
			);
		}

		$scope_note = __( 'Counts this post’s own text, matching the Pages list. Open the translation bar on the page to translate shared header, menu and footer texts too.', 'zero-lingua' );
		$out       .= '<div class="zl-pb__bar" aria-hidden="true">' . $segs . '</div>';
		$out       .= '<div class="zl-pb__mbt"><span class="zl-pb__mbt-txt" data-zl-pb-summary>' . LanguagesField::summaryHtml( $n_review, $n_left, $n_off ) . '</span>'
			. LanguagesField::popButton( 'zl-pop-scope', __( 'What these counts cover', 'zero-lingua' ), __( 'Translation counts', 'zero-lingua' ), $scope_note )
			. '</div>';

		if ( $has_ctrl ) {
			$out .= LanguagesField::modeControlHtml(
				$set,
				$written,
				$redirects,
				__( 'Where this post exists', 'zero-lingua' ),
				/* translators: %s: site source language name. */
				sprintf( __( 'All languages includes new site languages automatically. Selected lets you switch off languages for this post — turned-off URLs send a permanent 301 redirect to %s (or to the first active language).', 'zero-lingua' ), $source_name )
			);
		}

		$is_big = count( $enabled ) > 6;
		if ( $is_big ) {
			$pending = $n_review + $n_left;
			$out    .= sprintf(
				'<button type="button" class="zl-pb__fold" data-zl-pb-fold aria-expanded="false"><span class="zl-pb__chev" aria-hidden="true">▸</span><span>%s</span><span class="zl-pb__fold-sub">· %s</span></button>',
				/* translators: %d: total number of site languages. */
				esc_html( sprintf( __( '%d languages', 'zero-lingua' ), count( $enabled ) ) ),
				/* translators: 1: excluded languages count, 2: languages needing work count. */
				esc_html( sprintf( __( '%1$d off · %2$d to do', 'zero-lingua' ), $n_off, $pending ) )
			);
		}

		$out .= sprintf(
			'<ul class="zl-pb__rows" data-zl-pb-list data-mode="%s" data-source="%s"%s>%s</ul>',
			$only ? 'only' : 'all',
			esc_attr( $source_code ),
			$is_big ? ' hidden' : '',
			$rows_html
		);

		if ( $has_ctrl ) {
			$out .= LanguagesField::writtenControlHtml(
				$enabled,
				$source_code,
				$source_name,
				$lang_names,
				$written,
				/* translators: %s: site source language name. */
				sprintf( __( 'Usually the site’s source language (%s). Pick another if you wrote this post directly in that language — nothing is translated into it.', 'zero-lingua' ), $source_name )
			);
		}

		$out .= $linkable
			? LanguagesField::consoleDoorHtml( $panel_door )
			: '<p class="description zl-pb__note">' . esc_html__( 'Save this post to open it for translation.', 'zero-lingua' ) . '</p>';

		return $out;
	}

	/**
	 * Tight wp_kses() allowlist shared by render() and restRows() so form controls, switches,
	 * native popovers and the Brand Ø SVG survive identically on initial render and REST refresh.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowedHtml(): array {
		$common = array( 'class' => true, 'id' => true, 'title' => true, 'hidden' => true, 'role' => true, 'aria-label' => true, 'aria-hidden' => true, 'aria-expanded' => true, 'aria-pressed' => true, 'aria-disabled' => true );
		return array(
			'div'    => $common + array( 'popover' => true, 'data-zl-postbox-rows' => true ),
			'p'      => $common,
			'ul'     => $common + array( 'data-zl-pb-list' => true, 'data-mode' => true, 'data-source' => true ),
			'li'     => $common + array( 'data-zl-pb-row' => true, 'data-name' => true, 'data-live' => true ),
			'span'   => $common + array( 'data-zl-pb-seg' => true, 'data-base' => true, 'data-zl-pb-summary' => true, 'data-zl-pb-301' => true, 'data-zl-pb-pop-body' => true ),
			'strong' => $common,
			'b'      => $common,
			'em'     => $common,
			'a'      => $common + array( 'href' => true, 'target' => true, 'rel' => true ),
			'button' => $common + array( 'type' => true, 'commandfor' => true, 'command' => true, 'data-zl-pb-mode' => true, 'data-zl-pb-fold' => true, 'data-zl-written' => true ),
			'label'  => $common + array( 'for' => true ),
			'input'  => $common + array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'switch' => true, 'data-zl-pb-lang' => true, 'data-zl-pb-mode-input' => true ),
			'select' => $common + array( 'name' => true, 'disabled' => true, 'data-zl-pb-written' => true, 'data-zl-pb-301-sel' => true ),
			'option' => array( 'value' => true, 'selected' => true, 'data-code' => true ),
			'svg'    => array( 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'aria-hidden' => true, 'focusable' => true, 'class' => true ),
			'path'   => array( 'd' => true, 'fill' => true, 'fill-rule' => true, 'transform' => true ),
		);
	}

	/** Whether the own SEO fields are worth showing. */
	public static function seoFieldsVisible( ?string $owner, string $title, string $desc ): bool {
		return null === $owner || '' !== $title || '' !== $desc;
	}

	/**
	 * Can an honest per-language link be built for this post? Asks the PATH: with no route, Hub::esUrl() falls
	 * back to get_page_uri(), and an empty one yields `/es`, the language home, under this post's name.
	 */
	public static function hasResolvablePath( string $status, string $page_uri ): bool {
		return ! in_array( $status, self::NO_URL_STATUSES, true ) && '' !== trim( $page_uri, '/' );
	}

	/**
	 * The source-language SEO overrides: absent while empty, collapsed behind a summary naming the owner once they
	 * hold text, never cleared, when another SEO plugin owns the output.
	 */
	private function renderSeo( \WP_Post $post ): void {
		$owner     = MetaApplier::activeSeoPlugin();
		$seo_title = self::str( get_post_meta( $post->ID, self::SEO_TITLE, true ) );
		$seo_desc  = self::str( get_post_meta( $post->ID, self::SEO_DESC, true ) );

		if ( ! self::seoFieldsVisible( $owner, $seo_title, $seo_desc ) ) {
			return;
		}

		if ( null !== $owner ) {
			printf(
				'<details class="zl-postbox__seo"><summary>%s</summary>',
				esc_html(
					sprintf(
						/* translators: %s: the active SEO plugin's name (e.g. Yoast SEO). */
						__( '%s manages the SEO title and description', 'zero-lingua' ),
						$owner
					)
				)
			);
		} else {
			echo '<p class="zl-postbox__subhead"><strong>' . esc_html__( 'SEO (source language)', 'zero-lingua' ) . '</strong></p>';
		}

		printf( '<p><label class="screen-reader-text" for="zl-seo-title">%2$s</label><input id="zl-seo-title" type="text" name="zl_seo_title" value="%1$s" placeholder="%2$s" class="zl-postbox__field"></p>', esc_attr( $seo_title ), esc_attr__( 'SEO title', 'zero-lingua' ) );
		printf( '<p><label class="screen-reader-text" for="zl-seo-desc">%1$s</label><textarea id="zl-seo-desc" name="zl_seo_desc" rows="3" placeholder="%1$s" class="zl-postbox__field">%2$s</textarea></p>', esc_attr__( 'Meta description', 'zero-lingua' ), esc_textarea( $seo_desc ) );

		if ( null !== $owner ) {
			printf(
				'<p class="description">%s</p></details>',
				esc_html(
					sprintf(
						/* translators: %s: the active SEO plugin's name (e.g. Yoast SEO). */
						__( 'Not used while %s is active — it is translated instead. These fields still apply on post types where you have turned that plugin off.', 'zero-lingua' ),
						$owner
					)
				)
			);
		} else {
			echo '<p class="description">' . esc_html__( 'Left blank → falls back to the active SEO plugin. Translations are managed in the console.', 'zero-lingua' ) . '</p>';
		}
	}

	/** @param mixed $post See Translate\Collector::onSave() — core can hand null. */
	public function save( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! isset( $_POST['zl_metabox_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['zl_metabox_nonce'] ) ), 'zl_metabox' ) ) {
			return;
		}
		// Only the post the form was rendered for: save_post fires for every
		// wp_insert_post() in the request, and a plugin creating a related post
		// mid-save would otherwise get this post's SEO and phantom hashes.
		if ( absint( wp_unslash( $_POST['post_ID'] ?? 0 ) ) !== $post_id ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// An absent key means "the form did not carry it", never "empty it".
		if ( array_key_exists( 'zl_seo_title', $_POST ) ) {
			update_post_meta( $post_id, self::SEO_TITLE, wp_slash( sanitize_text_field( wp_unslash( $_POST['zl_seo_title'] ) ) ) );
		}
		if ( array_key_exists( 'zl_seo_desc', $_POST ) ) {
			update_post_meta( $post_id, self::SEO_DESC, wp_slash( sanitize_textarea_field( wp_unslash( $_POST['zl_seo_desc'] ) ) ) );
		}

		// The same presence rule for «Languages», and one more: a half that did not
		// change writes nothing (LanguagesField::submitted()), so saving a post whose box
		// nobody touched writes nothing for it.
		if ( null !== $this->languages && array_key_exists( 'zl_langs', $_POST ) ) {
			LanguagesField::saveSubmitted( $this->languages, PostAbsent::POST, $post_id, wp_unslash( $_POST['zl_langs'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to language codes in LanguagesField::submitted().
		}
	}

	/** Narrow a mixed value to string for strict casting. */
	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}

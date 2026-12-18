<?php
/**
 * The product's own section on wp-admin's term editor: what exists in each language,
 * its state and address, and one click to the panel, which stays the only editor of
 * translations (two editors of one value drift apart). The one thing it writes is not a
 * translation: which languages the term exists in and is written in (Lang\ContentLanguages).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Status;

final class TermEditSection {

	public function __construct(
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly TermRoutes $routes,
		private readonly ?ContentLanguages $languages = null,
		private readonly ?LanguageNotice $written = null
	) {}

	public function register(): void {
		if ( empty( $this->targets() ) ) {
			return;
		}
		// `admin_init`, for the same reason TermListColumn defers: at `plugins_loaded`
		// the only taxonomies that exist are the two WordPress registers from
		// wp-settings.php, so every taxonomy a site actually defined would be missed.
		add_action( 'admin_init', array( $this, 'hookTaxonomies' ) );
		if ( null !== $this->languages ) {
			add_action( 'edited_term', array( $this, 'saveLanguages' ), 10, 3 );
		}
	}

	public function hookTaxonomies(): void {
		foreach ( TaxonomyTranslator::panelTaxonomies() as $taxonomy ) {
			add_action( "{$taxonomy}_edit_form", array( $this, 'render' ), 10, 2 );
		}
	}

	/** @return array<int,array<string,mixed>> */
	private function targets(): array {
		return array_values( array_filter( $this->registry->enabled(), static fn( $l ) => empty( $l['default'] ) ) );
	}

	/**
	 * @param \WP_Term|mixed $term
	 */
	public function render( $term, string $taxonomy = '' ): void {
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$unit = $this->extractor->unit( (string) $term->name );
		if ( ! $unit ) {
			return;
		}
		$hash         = (string) $unit['hash'];
		$translations = $this->tm->rows()->translationsFor( $hash );
		$meta         = $this->tm->rows()->translationMetaFor( $hash );
		$enabled      = $this->registry->enabled();
		$default      = $this->registry->default();
		$source_code  = isset( $default['code'] ) && is_scalar( $default['code'] ) ? (string) $default['code'] : '';
		$source_raw   = $default['native_name'] ?? $default['english_name'] ?? $source_code;
		$source_name  = is_scalar( $source_raw ) ? (string) $source_raw : $source_code;
		$term_id      = (int) $term->term_id;
		$langs_store  = count( $enabled ) >= 2 ? $this->languages : null;
		$has_ctrl     = null !== $langs_store;
		$set          = null !== $langs_store ? $langs_store->setOf( PostAbsent::TERM, $term_id ) : null;
		$redirects    = null !== $langs_store ? $langs_store->redirectsOf( PostAbsent::TERM, $term_id ) : array();
		$written      = null !== $langs_store ? $langs_store->writtenIn( PostAbsent::TERM, $term_id ) : '';
		$only         = null !== $set;
		$panel_door   = TermListColumn::panelUrl( $term_id );

		if ( function_exists( 'wp_enqueue_style' ) ) {
			PostListColumn::chipStyles(); // only on `term.php`, and only when there is a term to show
		}
		/* translators: 1: excluded language name, 2: target redirect language name. */
		$pop_tpl = __( '%1$s is off for this term. Its archive sends a permanent redirect (301) to %2$s and menu items pointing at it leave %1$s menus.', 'zero-lingua' );
		if ( $has_ctrl && function_exists( 'wp_enqueue_script' ) ) {
			$ver = (string) ( @filemtime( ZERO_LINGUA_DIR . 'assets/admin-posts.js' ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			wp_enqueue_script( 'zl-admin-posts', ZERO_LINGUA_URL . 'assets/admin-posts.js', array(), $ver, true );
			wp_localize_script(
				'zl-admin-posts',
				'ZL_POSTBOX',
				array(
					'lastLangMsg'  => __( 'At least one language must stay on.', 'zero-lingua' ),
					'redirectPref' => '→ 301 ',
					'pop301Tpl'    => $pop_tpl,
				)
			);
		}

		[ $active_codes, $lang_names ] = LanguagesField::activeAndNames( $enabled, $set );
		$redirect_code                 = ContentLanguages::defaultRedirectTarget( $active_codes, $this->registry ) ?: $source_code;
		$can_pick                      = $has_ctrl && count( $active_codes ) >= 2;
		$is_last_on                    = 1 === count( $active_codes );

		$segs      = '';
		$rows_html = '';
		$n_review  = 0;
		$n_left    = 0;
		$n_off     = 0;

		foreach ( $enabled as $lang ) {
			$code = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			if ( '' === $code ) {
				continue;
			}
			$name     = $lang_names[ $code ];
			$is_src   = $code === $source_code;
			$is_on    = ! $only || in_array( $code, (array) $set, true );
			$is_w_oth = '' !== $written && $code === $written && ! $is_src;
			$is_live  = $is_src || ! empty( $lang['live'] );
			if ( ! $is_on ) {
				++$n_off;
			}

			$text    = $is_src ? '' : (string) ( $translations[ $code ] ?? '' );
			$state   = $is_src ? '' : (string) ( $meta[ $code ]['review'] ?? '' );
			$path    = $is_src ? '' : (string) ( $this->routes->pathFor( $term_id, $code ) ?? '' );
			$shown   = $is_src ? '' : ( '' === $text ? 'untranslated' : ( TranslationMemory::REVIEW_AUTO === $state ? 'review' : ( TranslationMemory::isApprovedState( $state ) ? 'translated' : 'needs_review' ) ) );
			$slug_st = str_replace( '_', '-', $shown );

			if ( ! $is_src && ! $is_w_oth ) {
				$base = 'translated' === $shown ? 'done' : ( in_array( $shown, array( 'needs_review', 'review' ), true ) ? 'clay' : 'sky' );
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

			/* translators: %s: language name (e.g. Español). */
			$sw = $has_ctrl ? LanguagesField::switchHtml( $code, $is_on, $is_last_on, sprintf( __( 'Show this term in %s', 'zero-lingua' ), $name ) ) : '';

			$nm_html = ( ! $is_src && ! $is_w_oth )
				? sprintf(
					'<a class="zl-pb__name" href="%s" target="_blank" rel="noopener" title="%s"><span>%s</span><span class="zl-pb__arr" aria-hidden="true">↗</span></a>',
					esc_url( $panel_door ),
					/* translators: %s: language name (e.g. Español). */
					esc_attr( sprintf( __( 'Edit %s in Zerø Lingua', 'zero-lingua' ), $name ) ),
					esc_html( $name )
				)
				: '<span class="zl-pb__name"><span>' . esc_html( $name ) . '</span></span>';

			$tag     = $is_src ? '<span class="zl-pb__tag" title="' . esc_attr__( 'Site source language', 'zero-lingua' ) . '">' . esc_html__( 'Source', 'zero-lingua' ) . '</span>' : '';
			$offline = ( ! $is_src && ! $is_live )
				? '<span class="zl-postbox__offline" title="' . esc_attr__( 'Not reaching visitors — an editor can take this language live.', 'zero-lingua' ) . '">' . esc_html__( 'not live', 'zero-lingua' ) . '</span>'
				: '';

			$termval = '';
			if ( ! $is_src ) {
				$val_span = '' !== $text ? '<span class="zl-termi18n__val">' . esc_html( $text ) . '</span>' : '';
				$path_tag = '' !== $path ? '<code class="zl-termi18n__path">/' . esc_html( $path ) . '/</code>' : '';
				$termval  = ( '' !== $val_span || '' !== $path_tag ) ? '<span class="zl-pb__termval">' . $val_span . $path_tag . '</span>' : '';
			}

			$active_st = ! $is_src ? sprintf(
				'<span class="zl-pb__st"><span class="zl-pb__dot zl-pb__dot--%s" aria-hidden="true"></span><span class="zl-postbox__status zl-postbox__status--%s">%s</span></span>',
				esc_attr( $slug_st ),
				esc_attr( $slug_st ),
				esc_html( Status::stateWord( $shown ) )
			) : '';

			$r301_html     = LanguagesField::redirectHtml( $has_ctrl, $active_codes, $lang_names, $source_name, $redirects, $code, $name, $redirect_code, $is_on, $can_pick, $pop_tpl );
			$written_badge = ! $is_src ? '<span class="zl-pb__written">' . esc_html__( 'Written in', 'zero-lingua' ) . '</span>' : '';
			$row_cls       = 'zl-pb__row' . ( $is_src ? ' is-source' : '' ) . ( $is_on ? '' : ' is-off' ) . ( $is_w_oth ? ' is-written' : '' );

			$rows_html .= sprintf(
				'<li class="%s" data-zl-pb-row="%s" data-name="%s" data-live="%s">%s%s%s%s%s<span class="zl-pb__rt"><span class="zl-pb__stwrap">%s</span>%s%s</span></li>',
				esc_attr( $row_cls ),
				esc_attr( $code ),
				esc_attr( $name ),
				$is_live ? '1' : '0',
				$sw,
				$nm_html,
				$tag,
				$offline,
				$termval,
				$active_st,
				$written_badge,
				$r301_html
			);
		}

		echo '<div class="zl-admin zl-termi18n">';
		printf(
			'<h2 class="zl-termi18n__h">%s</h2>',
			wp_kses_post( Brand::markedLabel( esc_html__( 'Zerø Lingua', 'zero-lingua' ) ) )
		);
		if ( null !== $this->written ) {
			echo wp_kses_post( $this->written->html( PostAbsent::TERM, $term_id ) );
		}
		echo '<div class="zl-pb zl-pb--term" data-zl-postbox-rows>';
		echo '<div class="zl-pb__bar" aria-hidden="true">' . $segs . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '<div class="zl-pb__mbt"><span class="zl-pb__mbt-txt" data-zl-pb-summary>' . LanguagesField::summaryHtml( $n_review, $n_left, $n_off ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

		if ( $has_ctrl ) {
			echo wp_nonce_field( 'zl_term_langs_' . $term_id, 'zl_term_langs_nonce', false, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core nonce field.
			/* translators: %s: site source language name. */
			$mode_help = sprintf( __( 'All languages includes new site languages automatically. Selected lets you switch off languages for this term — turned-off archives send a permanent 301 redirect to %s (or the active language you choose).', 'zero-lingua' ), $source_name );
			$mode_html = LanguagesField::modeControlHtml( $set, $written, $redirects, __( 'Where this term exists', 'zero-lingua' ), $mode_help );
			echo $mode_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside modeControlHtml().
		}

		printf(
			'<ul class="zl-pb__rows" data-zl-pb-list data-mode="%s" data-source="%s">%s</ul>',
			$only ? 'only' : 'all',
			esc_attr( $source_code ),
			$rows_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped per row above.
		);

		if ( $has_ctrl ) {
			/* translators: %s: site source language name. */
			$written_help = sprintf( __( 'Usually the site’s source language (%s). Pick another if you wrote this term directly in that language — nothing is translated into it.', 'zero-lingua' ), $source_name );
			$written_html = LanguagesField::writtenControlHtml( $enabled, $source_code, $source_name, $lang_names, $written, $written_help );
			echo $written_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside writtenControlHtml().
		}

		echo LanguagesField::consoleDoorHtml( $panel_door ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside consoleDoorHtml().
		echo '</div>';
		printf(
			'<p class="zl-termi18n__warn">%s</p>',
			esc_html__( 'Translations are edited in Zerø Lingua, so there is one place they can change from. Opening it never disturbs anything unsaved on this screen — it opens in a new tab.', 'zero-lingua' )
		);
		echo '</div>';
	}

	/**
	 * `edited_term`: the «Languages» row, behind its own nonce and `edit_term` — the
	 * capability core's own term form asks. Only the half that changed is written.
	 *
	 * @param mixed $term_id
	 * @param mixed $tt_id
	 * @param mixed $taxonomy
	 */
	public function saveLanguages( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		$term_id = is_numeric( $term_id ) ? (int) $term_id : 0;
		if ( null === $this->languages || ! isset( $_POST['zl_term_langs_nonce'], $_POST['zl_langs'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['zl_term_langs_nonce'] ) ), 'zl_term_langs_' . $term_id ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		LanguagesField::saveSubmitted( $this->languages, PostAbsent::TERM, $term_id, wp_unslash( $_POST['zl_langs'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to language codes in LanguagesField::submitted().
	}
}

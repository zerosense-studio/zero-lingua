<?php
/**
 * Editor UI for per-language non-text fields: renders inline right below Meta Box / ACF fields
 * (inside the host metabox, never separable from it) and falls back to a `side` metabox only
 * for fields without an inline host. Saves as a cell-level patch to `_zl_by_lang` without ever
 * touching the original meta key, and purges page cache when changed.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Frontend\PerLanguageMeta;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;

final class ValuesBox {

	public const BOX_ID = 'zl_lang_values';
	public const NONCE  = 'zl_lang_values_nonce';

	/** @var array<int,list<array<string,mixed>>> fields resolved in add() so render() does not re-walk. */
	private array $resolved = array();

	/** @var array<int,array<string,array<string,mixed>>> per-post key => resolved field for O(1) inline lookup. */
	private array $by_key = array();

	/** @var array<int,list<array<string,mixed>>> unhosted fields rendered in the fallback side metabox. */
	private array $fallback = array();

	private readonly FieldHost $host;

	public function __construct(
		private readonly Registry $registry,
		private readonly ?ContentLanguages $languages = null,
		?FieldHost $host = null
	) {
		$this->host = $host ?? new FieldHost();
	}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 20, 2 );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
		$this->host->register( fn( int $post_id, string $key ): string => $this->renderInline( $post_id, $key ) );
	}

	/**
	 * Prime resolved fields, register the fallback `side` metabox only for unhosted fields, and
	 * enqueue assets whenever the post has any per-language field (inline or fallback).
	 *
	 * @param mixed $post
	 */
	public function add( string $post_type, $post ): void {
		if ( 'attachment' === $post_type || ! $post instanceof \WP_Post ) {
			return;
		}
		$pt = get_post_type_object( $post_type );
		if ( ! $pt || ! $pt->show_ui || count( $this->registry->enabled() ) < 2 ) {
			return;
		}
		$fields = Fields::forPost( $post );
		if ( array() === $fields ) {
			return;
		}
		$this->resolved[ $post->ID ] = $fields;
		$this->by_key[ $post->ID ]   = array();
		foreach ( $fields as $f ) {
			$this->by_key[ $post->ID ][ (string) $f['key'] ] = $f;
		}
		$hosted                      = $this->host->hostedKeys( $post, $fields );
		$unhosted                    = array_values( array_filter( $fields, static fn( array $f ): bool => empty( $hosted[ (string) $f['key'] ] ) ) );
		$this->fallback[ $post->ID ] = $unhosted;
		if ( array() !== $unhosted ) {
			add_meta_box( self::BOX_ID, __( 'Language versions', 'zero-lingua' ), array( $this, 'render' ), $post_type, 'side', 'default' );
		}

		$ver = static fn( string $f ): string => (string) ( @filemtime( ZERO_LINGUA_DIR . $f ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		wp_enqueue_style( 'zl-tokens', ZERO_LINGUA_URL . 'assets/zl-tokens.css', array(), $ver( 'assets/zl-tokens.css' ) );
		wp_enqueue_style( 'zl-admin-posts', ZERO_LINGUA_URL . 'assets/admin-posts.css', array( 'zl-tokens' ), $ver( 'assets/admin-posts.css' ) );
		$has_editable   = false;
		$has_attachment = false;
		foreach ( $fields as $f ) {
			if ( $f['editable'] ) {
				$has_editable = true;
				if ( Fields::TYPE_ATTACHMENT === $f['type'] ) {
					$has_attachment = true;
				}
			}
		}
		if ( $has_editable ) {
			$deps = array();
			if ( $has_attachment ) {
				wp_enqueue_media( array( 'post' => $post->ID ) );
				$deps[] = 'media-views';
			}
			if ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
				$deps[] = 'wp-data';
			}
			wp_enqueue_script( 'zl-lang-values', ZERO_LINGUA_URL . 'assets/admin-lang-values.js', $deps, $ver( 'assets/admin-lang-values.js' ), true );
		}
	}

	/** Render per-language versions inline inside a Meta Box / ACF field wrapper. */
	public function renderInline( int $post_id, string $key ): string {
		if ( $post_id <= 0 || '' === $key || count( $this->registry->enabled() ) < 2 ) {
			return '';
		}
		$field = $this->fieldFor( $post_id, $key );
		if ( null === $field ) {
			return '';
		}
		$default = $this->registry->default();
		$targets = $this->targets();
		if ( array() === $targets ) {
			return '';
		}
		$raw_def = $default['native_name'] ?? $default['english_name'] ?? $default['code'] ?? '';
		$defname = is_scalar( $raw_def ) ? (string) $raw_def : '';
		$r301    = null !== $this->languages ? $this->languages->redirectLabels( PostAbsent::POST, $post_id ) : array();
		$solo    = count( $this->resolved[ $post_id ] ?? array() ) <= 1;
		$sum     = $this->summary( $post_id, $field, $targets, true, $solo );
		$anchor  = 'zl-lm-field-' . sanitize_html_class( $key );

		ob_start();
		echo '<div class="zl-lm zl-lm--inline zl-admin" id="' . esc_attr( $anchor ) . '" data-zl-lm-box>';
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::NONCE ), esc_attr( wp_create_nonce( self::BOX_ID ) ) );
		echo '<details class="zl-lm__inline"' . ( $sum['open'] ? ' open' : '' ) . '>';
		echo '<summary class="zl-lm__signal"><span>' . wp_kses_post( $sum['html'] ) . '</span></summary>';
		echo '<div class="zl-lm__rows">';
		$this->renderTargetRows( $post_id, $field, $targets, $r301 );
		echo '</div>';
		/* translators: %s: site default language name (e.g. Español). */
		echo '<p class="zl-lm__orig-hint">' . esc_html( sprintf( __( '%s is changed in the field above.', 'zero-lingua' ), $defname ) ) . '</p>';
		echo '</details></div>';
		return (string) ob_get_clean();
	}

	public function render( \WP_Post $post ): void {
		$fields  = $this->fallback[ $post->ID ] ?? $this->resolved[ $post->ID ] ?? Fields::forPost( $post );
		$default = $this->registry->default();
		$targets = $this->targets();
		if ( array() === $fields || array() === $targets ) {
			return;
		}
		$r301 = null !== $this->languages ? $this->languages->redirectLabels( PostAbsent::POST, $post->ID ) : array();
		$solo = count( $fields ) <= 1;
		wp_nonce_field( self::BOX_ID, self::NONCE );
		echo '<div class="zl-lm zl-admin" data-zl-lm-box>';
		foreach ( $fields as $field ) {
			$this->renderField( $post, $field, $default, $targets, $r301, $solo );
		}
		echo '</div>';
	}

	/**
	 * Plain-language summary and default-open state for one field (no technical jargon).
	 *
	 * @param array<string,mixed>       $field
	 * @param list<array<string,mixed>> $targets
	 * @return array{html:string,open:bool}
	 */
	public function summary( int $post_id, array $field, array $targets, bool $inline = false, bool $solo = true ): array {
		$type   = is_scalar( $field['type'] ?? null ) ? (string) $field['type'] : '';
		$fvals  = is_array( $field['values'] ?? null ) ? $field['values'] : array();
		$own    = 0;
		$broken = 0;
		foreach ( $targets as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( '' === $code || $this->off( $post_id, $code ) ) {
				continue;
			}
			$vals = isset( $fvals[ $code ] ) && is_array( $fvals[ $code ] ) ? array_values( $fvals[ $code ] ) : array();
			$sc   = Fields::scalarOf( $vals );
			if ( '' === $sc && array() === $vals ) {
				continue;
			}
			if ( Fields::TYPE_ATTACHMENT === $type && ctype_digit( $sc ) && (int) $sc > 0 ) {
				$att = get_post( (int) $sc );
				if ( $att instanceof \WP_Post && 'attachment' === $att->post_type && 'trash' !== $att->post_status ) {
					++$own;
				} else {
					++$broken;
				}
			} else {
				++$own;
			}
		}

		$bits = array();
		if ( $broken > 0 ) {
			/* translators: %d: number of languages whose file is missing. */
			$bits[] = '<em>' . esc_html( sprintf( _n( 'Missing file in %d language', 'Missing file in %d languages', $broken, 'zero-lingua' ), $broken ) ) . '</em>';
		}
		if ( $own > 0 ) {
			if ( Fields::TYPE_ATTACHMENT === $type ) {
				if ( self::isPdfField( $field ) ) {
					/* translators: %d: number of languages with their own PDF file. */
					$bits[] = esc_html( sprintf( _n( '%d language with its own PDF', '%d languages with their own PDF', $own, 'zero-lingua' ), $own ) );
				} else {
					/* translators: %d: number of languages with their own file. */
					$bits[] = esc_html( sprintf( _n( '%d language with its own file', '%d languages with their own file', $own, 'zero-lingua' ), $own ) );
				}
			} else {
				/* translators: %d: number of languages with their own value. */
				$bits[] = esc_html( sprintf( _n( 'Own value in %d language', 'Own value in %d languages', $own, 'zero-lingua' ), $own ) );
			}
		}
		if ( array() !== $bits ) {
			return array( 'html' => implode( ' · ', $bits ), 'open' => $broken > 0 || $solo );
		}
		if ( $inline ) {
			return array( 'html' => esc_html__( 'Language versions', 'zero-lingua' ), 'open' => false );
		}
		return array( 'html' => esc_html__( 'All languages use the original', 'zero-lingua' ), 'open' => $solo );
	}

	/**
	 * @param array<string,mixed>       $field
	 * @param array<string,mixed>       $default
	 * @param list<array<string,mixed>> $targets
	 * @param array<string,string>      $r301
	 */
	private function renderField( \WP_Post $post, array $field, array $default, array $targets, array $r301 = array(), bool $solo = true ): void {
		$key     = is_scalar( $field['key'] ?? null ) ? (string) $field['key'] : '';
		$type    = is_scalar( $field['type'] ?? null ) ? (string) $field['type'] : '';
		$label   = is_scalar( $field['label'] ?? null ) ? (string) $field['label'] : '';
		$defcode = is_scalar( $default['code'] ?? null ) ? (string) $default['code'] : '';
		$raw_def = $default['native_name'] ?? $default['english_name'] ?? $defcode;
		$defname = is_scalar( $raw_def ) ? (string) $raw_def : $defcode;
		$orig    = is_array( $field['original'] ?? null ) ? array_values( $field['original'] ) : array();
		$sum     = $this->summary( $post->ID, $field, $targets, false, $solo );
		$anchor  = 'zl-lm-field-' . sanitize_html_class( $key );

		echo '<details class="zl-lm__field" id="' . esc_attr( $anchor ) . '"' . ( $sum['open'] ? ' open' : '' ) . '>';
		echo '<summary class="zl-lm__head"><span class="zl-lm__label">' . esc_html( $label ) . '</span>';
		echo '<small class="zl-lm__sum">' . wp_kses_post( $sum['html'] ) . '</small></summary>';
		echo '<div class="zl-lm__rows">';

		$src_off = $this->off( $post->ID, $defcode );
		echo '<div class="zl-lm__row zl-lm__row--orig' . ( $src_off ? ' is-off' : '' ) . '" data-zl-lm-lang="' . esc_attr( $defcode ) . '">';
		echo '<span class="zl-lm__lang"><span>' . esc_html( $defname ) . '</span><span class="zl-lm__muted zl-lm__orig-tag">' . esc_html__( 'Original field', 'zero-lingua' ) . '</span></span>';
		echo '<span class="zl-lm__val">' . wp_kses_post( $this->readOnlyHtml( $type, $orig ) ) . '</span>';
		echo '<span class="zl-lm__val zl-lm__off-note">' . esc_html__( 'Not in this language', 'zero-lingua' ) . ' <span class="zl-pb__r301-txt" data-zl-lm-301>' . esc_html( $r301[ $defcode ] ?? '' ) . '</span></span>';
		echo '</div>';

		$this->renderTargetRows( $post->ID, $field, $targets, $r301 );
		echo '</div></details>';
	}

	/**
	 * @param array<string,mixed>       $field
	 * @param list<array<string,mixed>> $targets
	 * @param array<string,string>      $r301
	 */
	private function renderTargetRows( int $post_id, array $field, array $targets, array $r301 ): void {
		$key   = is_scalar( $field['key'] ?? null ) ? (string) $field['key'] : '';
		$type  = is_scalar( $field['type'] ?? null ) ? (string) $field['type'] : '';
		$label = is_scalar( $field['label'] ?? null ) ? (string) $field['label'] : '';
		$mime  = is_scalar( $field['mime'] ?? null ) ? (string) $field['mime'] : '';
		$fvals = is_array( $field['values'] ?? null ) ? $field['values'] : array();
		foreach ( $targets as $lang ) {
			$code     = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$raw_name = $lang['native_name'] ?? $lang['english_name'] ?? $code;
			$name     = is_scalar( $raw_name ) ? (string) $raw_name : $code;
			$ref      = null === $this->languages ? null : $this->languages->refusal( PostAbsent::POST, $post_id, $code );
			$vals     = isset( $fvals[ $code ] ) && is_array( $fvals[ $code ] ) ? array_values( $fvals[ $code ] ) : array();
			if ( ! $field['editable'] ) {
				$cls = 'zl-lm__row' . ( ContentLanguages::NOT_IN_LANGUAGE === $ref ? ' is-off' : '' ) . ( ContentLanguages::WRITTEN_IN === $ref ? ' is-written' : '' );
				echo '<div class="' . esc_attr( $cls ) . '" data-zl-lm-lang="' . esc_attr( $code ) . '"><span class="zl-lm__lang"><span>' . esc_html( $name ) . '</span></span>';
				echo '<span class="zl-lm__val">' . wp_kses_post( $this->readOnlyHtml( $type, $vals, true ) );
				if ( Fields::TYPE_POST !== $type ) {
					echo ' <span class="zl-lm__muted">(' . esc_html__( 'Cannot be edited here', 'zero-lingua' ) . ')</span>';
				}
				echo '</span>';
				echo '<span class="zl-lm__val zl-lm__off-note">' . esc_html__( 'Not in this language', 'zero-lingua' ) . ' <span class="zl-pb__r301-txt" data-zl-lm-301>' . esc_html( $r301[ $code ] ?? '' ) . '</span></span>';
				echo '<span class="zl-lm__val zl-lm__written-note">' . esc_html__( 'Written in this language', 'zero-lingua' ) . '</span>';
				echo '</div>';
				continue;
			}
			$this->renderEditableRow( $key, $type, $label, $mime, $code, $name, Fields::scalarOf( $vals ), $ref, $r301[ $code ] ?? '' );
		}
	}

	/** Is a language's version of this post none of this box's? One kept in the original is seen in every language, each with its own file or link. */
	private function off( int $post_id, string $code ): bool {
		return ! in_array( $this->languages?->refusal( PostAbsent::POST, $post_id, $code ), array( null, ContentLanguages::ORIGINAL_ONLY ), true );
	}

	/** @return list<array<string,mixed>> */
	private function targets(): array {
		return array_values( array_filter( $this->registry->enabled(), static fn( array $l ): bool => empty( $l['default'] ) ) );
	}

	/** @return array<string,mixed>|null */
	private function fieldFor( int $post_id, string $key ): ?array {
		if ( ! isset( $this->by_key[ $post_id ] ) ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				return null;
			}
			$fields                     = Fields::forPost( $post );
			$this->resolved[ $post_id ] = $fields;
			$this->by_key[ $post_id ]   = array();
			foreach ( $fields as $f ) {
				$this->by_key[ $post_id ][ (string) $f['key'] ] = $f;
			}
		}
		return $this->by_key[ $post_id ][ $key ] ?? null;
	}

	/** @param array<string,mixed> $field */
	private static function isPdfField( array $field ): bool {
		$mime = is_scalar( $field['mime'] ?? null ) ? (string) $field['mime'] : '';
		if ( 'application/pdf' === strtolower( $mime ) ) {
			return true;
		}
		$orig = is_array( $field['original'] ?? null ) ? array_values( $field['original'] ) : array();
		$ids  = array( Fields::scalarOf( $orig ) );
		foreach ( is_array( $field['values'] ?? null ) ? $field['values'] : array() as $vals ) {
			if ( is_array( $vals ) ) {
				$ids[] = Fields::scalarOf( array_values( $vals ) );
			}
		}
		foreach ( $ids as $id ) {
			if ( ctype_digit( $id ) && (int) $id > 0 && function_exists( 'get_post_mime_type' ) && 'application/pdf' === (string) get_post_mime_type( (int) $id ) ) {
				return true;
			}
		}
		return false;
	}

	private function renderEditableRow( string $key, string $type, string $label, string $mime, string $code, string $name, string $val, ?string $ref = null, string $r301_txt = '' ): void {
		$in_name  = sprintf( 'zl_lang_meta[%s][%s]', $key, $code );
		$was_name = sprintf( 'zl_lang_meta_was[%s][%s]', $key, $code );
		$cls      = 'zl-lm__row' . ( ContentLanguages::NOT_IN_LANGUAGE === $ref ? ' is-off' : '' ) . ( ContentLanguages::WRITTEN_IN === $ref ? ' is-written' : '' );

		$in_id    = Fields::TYPE_ATTACHMENT === $type ? '' : 'zl-lm-' . sanitize_html_class( $key . '-' . $code );

		echo '<div class="' . esc_attr( $cls ) . '" data-zl-lm-row data-zl-lm-lang="' . esc_attr( $code ) . '">';
		if ( '' !== $in_id ) {
			echo '<label class="zl-lm__lang" for="' . esc_attr( $in_id ) . '"><span>' . esc_html( $name ) . '</span></label>';
		} else {
			echo '<span class="zl-lm__lang"><span>' . esc_html( $name ) . '</span></span>';
		}
		printf( '<input type="hidden" name="%s" value="%s" data-zl-lm-was>', esc_attr( $was_name ), esc_attr( $val ) );

		if ( Fields::TYPE_ATTACHMENT === $type ) {
			$att    = ctype_digit( $val ) && (int) $val > 0 ? get_post( (int) $val ) : null;
			$alive  = $att instanceof \WP_Post && 'attachment' === $att->post_type && 'trash' !== $att->post_status;
			$broken = '' !== $val && ! $alive;
			$url    = $alive ? (string) wp_get_attachment_url( $att->ID ) : '';
			$fname  = $alive ? ( wp_basename( (string) get_attached_file( $att->ID ) ) ?: $att->post_title ) : '';

			echo '<span class="zl-lm__val">';
			printf( '<input type="hidden" name="%s" value="%s" data-zl-lm-input>', esc_attr( $in_name ), esc_attr( $val ) );
			printf( '<a class="zl-lm__link" href="%s" title="%s" target="_blank" rel="noopener" data-zl-lm-link%s>%s</a>', esc_url( $url ), esc_attr( $fname ), $alive ? '' : ' hidden', esc_html( $fname ) );
			printf( '<span class="zl-lm__muted" data-zl-lm-empty%s>%s</span>', '' === $val ? '' : ' hidden', esc_html__( 'Uses the original', 'zero-lingua' ) );
			printf(
				'<span class="zl-lm__broken" data-zl-lm-broken%s>%s</span>',
				$broken ? '' : ' hidden',
				esc_html__( 'That file was deleted — the page shows the original.', 'zero-lingua' )
			);
			echo '</span><span class="zl-lm__acts">';
			/* translators: 1: human field label, 2: target language name. */
			$modal = sprintf( __( '%1$s (%2$s)', 'zero-lingua' ), $label, $name );
			printf(
				'<button type="button" class="button button-small" data-zl-lm-pick data-mime="%s" data-title="%s" data-button="%s" data-label-choose="%s" data-label-change="%s">%s</button>',
				esc_attr( $mime ),
				esc_attr( $modal ),
				esc_attr__( 'Use this file', 'zero-lingua' ),
				esc_attr__( 'Choose file', 'zero-lingua' ),
				esc_attr__( 'Change', 'zero-lingua' ),
				esc_html( $alive ? __( 'Change', 'zero-lingua' ) : __( 'Choose file', 'zero-lingua' ) )
			);
			printf(
				' <button type="button" class="button-link zl-lm__clear" title="%s" data-zl-lm-clear%s>%s</button>',
				esc_attr__( 'Remove this file and use the original', 'zero-lingua' ),
				'' !== $val ? '' : ' hidden',
				esc_html__( 'Remove', 'zero-lingua' )
			);
			echo '</span>';
		} else {
			$extra = Fields::TYPE_URL === $type ? ' inputmode="url" spellcheck="false"' : '';
			echo '<span class="zl-lm__val zl-lm__val--input">';
			printf(
				'<input id="%s" type="text"%s name="%s" value="%s" placeholder="%s" class="regular-text zl-lm__input" data-zl-lm-input>',
				esc_attr( $in_id ),
				$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant HTML attributes.
				esc_attr( $in_name ),
				esc_attr( $val ),
				esc_attr__( 'Uses the original', 'zero-lingua' )
			);
			if ( Fields::TYPE_URL === $type && '' !== $val ) {
				printf( ' <a class="zl-lm__open" href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $val ), esc_html__( 'Open', 'zero-lingua' ) . ' ↗' );
			}
			echo '</span>';
		}
		echo '<span class="zl-lm__val zl-lm__off-note">' . esc_html__( 'Not in this language', 'zero-lingua' ) . ' <span class="zl-pb__r301-txt" data-zl-lm-301>' . esc_html( $r301_txt ) . '</span></span>';
		echo '<span class="zl-lm__val zl-lm__written-note">' . esc_html__( 'Written in this language', 'zero-lingua' ) . '</span>';
		echo '</div>';
	}

	/** @param list<mixed> $values */
	private function readOnlyHtml( string $type, array $values, bool $is_target = false ): string {
		$scalar = Fields::scalarOf( $values );
		if ( '' === $scalar ) {
			if ( array() === $values ) {
				return '<span class="zl-lm__muted">' . esc_html( $is_target ? __( 'Uses the original', 'zero-lingua' ) : __( 'Empty', 'zero-lingua' ) ) . '</span>';
			}
			/* translators: %d: number of stored items in a multi-value field. */
			return '<span class="zl-lm__muted">' . esc_html( sprintf( _n( '%d item', '%d items', count( $values ), 'zero-lingua' ), count( $values ) ) ) . '</span>';
		}
		if ( Fields::TYPE_ATTACHMENT === $type && ctype_digit( $scalar ) && (int) $scalar > 0 ) {
			$att = get_post( (int) $scalar );
			if ( $att instanceof \WP_Post && 'attachment' === $att->post_type && 'trash' !== $att->post_status ) {
				$url   = (string) wp_get_attachment_url( $att->ID );
				$fname = wp_basename( (string) get_attached_file( $att->ID ) ) ?: $att->post_title;
				return '' !== $url ? sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $url ), esc_html( $fname ) ) : esc_html( $fname );
			}
			return '<span class="zl-lm__broken">' . esc_html__( 'Missing file', 'zero-lingua' ) . '</span>';
		}
		if ( Fields::TYPE_POST === $type && ctype_digit( $scalar ) && (int) $scalar > 0 ) {
			$p = get_post( (int) $scalar );
			if ( $p instanceof \WP_Post && 'trash' !== $p->post_status ) {
				$edit = get_edit_post_link( $p->ID, 'raw' );
				$t    = '' !== $p->post_title ? $p->post_title : '#' . $p->ID;
				return $edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $t ) ) : esc_html( $t );
			}
			return '<span class="zl-lm__broken">' . esc_html__( 'That item was deleted — the page shows the original.', 'zero-lingua' ) . '</span>';
		}
		if ( Fields::TYPE_URL === $type ) {
			return sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $scalar ), esc_html( $scalar ) );
		}
		return esc_html( $scalar );
	}

	/**
	 * Patch only the submitted cells in `_zl_by_lang`, preserving every untouched key/language.
	 *
	 * @param mixed $post
	 */
	public function save( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified right below.
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::BOX_ID ) ) {
			return;
		}
		if ( absint( wp_unslash( $_POST['post_ID'] ?? 0 ) ) !== $post_id ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['zl_lang_meta'] ) || ! is_array( $_POST['zl_lang_meta'] ) ) {
			return;
		}
		$submitted = $_POST['zl_lang_meta']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each leaf is unslashed and sanitized per type below.
		$was_all   = isset( $_POST['zl_lang_meta_was'] ) && is_array( $_POST['zl_lang_meta_was'] ) ? $_POST['zl_lang_meta_was'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable

		$allowed_keys  = array_fill_keys( PerLanguageMeta::keys(), true );
		$allowed_langs = array();
		foreach ( $this->registry->enabled() as $lang ) {
			if ( empty( $lang['default'] ) && is_scalar( $lang['code'] ?? null ) && '' !== (string) $lang['code'] ) {
				$allowed_langs[ (string) $lang['code'] ] = true;
			}
		}
		$fields  = array();
		foreach ( Fields::forPost( $post ) as $f ) {
			$fields[ (string) $f['key'] ] = $f;
		}
		$had     = get_post_meta( $post_id, PerLanguageMeta::MAP, true );
		$after   = is_array( $had ) ? $had : array();
		$changed = false;
		$types   = array();

		foreach ( $submitted as $key => $langs ) {
			$key = (string) $key;
			if ( ! isset( $allowed_keys[ $key ] ) || ! is_array( $langs ) ) {
				continue;
			}
			$f = $fields[ $key ] ?? null;
			if ( null !== $f ) {
				if ( empty( $f['editable'] ) ) {
					continue;
				}
				$type   = (string) $f['type'];
				$source = (string) $f['typeSource'];
				$mime   = (string) $f['mime'];
			} else {
				$meta   = Fields::resolveForPost( $key, $post );
				$type   = $meta['type'];
				$source = $meta['source'];
				$mime   = $meta['mime'];
				if ( Fields::TYPE_POST === $type ) {
					continue;
				}
			}
			if ( in_array( $source, array( 'metabox', 'acf' ), true ) && ( Fields::TYPE_ATTACHMENT === $type || Fields::TYPE_POST === $type ) ) {
				$types[ $key ] = $type;
			}
			foreach ( $langs as $lang => $raw_val ) {
				$lang = (string) $lang;
				if ( ! isset( $allowed_langs[ $lang ] ) || ! is_scalar( $raw_val ) ) {
					continue;
				}
				if ( $this->off( $post_id, $lang ) ) {
					continue;
				}
				$was     = isset( $was_all[ $key ][ $lang ] ) && is_scalar( $was_all[ $key ][ $lang ] ) ? trim( (string) wp_unslash( (string) $was_all[ $key ][ $lang ] ) ) : null;
				$raw_str = trim( (string) wp_unslash( (string) $raw_val ) );
				if ( null !== $was && $raw_str === $was ) {
					continue;
				}
				$clean = self::sanitize( $raw_str, $type, $mime );
				if ( '' !== $raw_str && '' === $clean ) {
					continue;
				}
				if ( '' === $clean ) {
					if ( isset( $after[ $key ][ $lang ] ) ) {
						unset( $after[ $key ][ $lang ] );
						if ( array() === $after[ $key ] ) {
							unset( $after[ $key ] );
						}
						$changed = true;
					}
				} else {
					$after[ $key ][ $lang ] = Fields::packValue( $clean, 'scalar' );
					$changed                = true;
					GoneNotice::forget( $post_id, $key, $lang );
				}
			}
		}

		if ( ! $changed ) {
			return;
		}
		if ( array() === $after ) {
			delete_post_meta( $post_id, PerLanguageMeta::MAP );
		} else {
			update_post_meta( $post_id, PerLanguageMeta::MAP, wp_slash( $after ) );
		}
		if ( array() !== $types ) {
			SiteOptions::saveLangMetaTypes( $types );
		}
		do_action( 'zero_lingua/translation_purge', array( $post_id ), array() );
	}

	/** Sanitize one submitted value according to its resolved field type and optional MIME constraint. */
	public static function sanitize( string $raw, string $type, string $mime = '' ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( Fields::TYPE_ATTACHMENT === $type ) {
			if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
				return '';
			}
			$id = (int) $raw;
			if ( function_exists( 'get_post_type' ) && 'attachment' !== get_post_type( $id ) ) {
				return '';
			}
			if ( function_exists( 'current_user_can' ) && ! current_user_can( 'read_post', $id ) ) {
				return '';
			}
			if ( '' !== $mime && function_exists( 'wp_match_mime_types' ) && function_exists( 'get_post_mime_type' ) ) {
				$actual = (string) get_post_mime_type( $id );
				if ( '' !== $actual && array() === wp_match_mime_types( $mime, array( $actual ) ) ) {
					return '';
				}
			}
			return (string) $id;
		}
		if ( Fields::TYPE_URL === $type ) {
			if ( str_starts_with( $raw, '#' ) || str_starts_with( $raw, '/' ) ) {
				return sanitize_text_field( $raw );
			}
			return esc_url_raw( $raw );
		}
		return sanitize_text_field( $raw );
	}
}

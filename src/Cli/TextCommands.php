<?php
/**
 * `wp zero-lingua text …`: the text corrections from a shell, over Translate\TextCorrections.
 *
 * `--domain` (with `--msgctxt`) names a gettext correction; `--group` a string code registers. Every
 * verb asks `manage_options`, list included: a correction is the site's configuration. Registered
 * outside the dormancy gate: corrections can be imported while WPML still routes the site.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\TextCorrections;

/**
 * Correct the texts plugins and themes print, and translate strings registered under a group.
 */
final class TextCommands {

	public function __construct( private readonly TextCorrections $corrections ) {}

	public static function register( TextCorrections $corrections ): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua text', new self( $corrections ) );
	}

	/**
	 * Every corrected text, one row per language.
	 *
	 * ## OPTIONS
	 *
	 * [--domain=<domain>]
	 * : Only this text domain's corrections.
	 *
	 * [--group=<group>]
	 * : Only the strings registered under this group.
	 *
	 * [--lang=<code>]
	 * : Only this language.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua text list
	 *     wp --user=1 zero-lingua text list --domain=woocommerce --lang=es --format=json
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function list_( array $args, array $assoc ): void {
		$this->requireManage( 'list the text corrections' );
		$rows = self::filter( $this->corrections->all(), (string) ( $assoc['domain'] ?? '' ), (string) ( $assoc['group'] ?? '' ), (string) ( $assoc['lang'] ?? '' ) );
		if ( array() === $rows ) {
			\WP_CLI::success( 'No corrected text matches.' );
			return;
		}
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( 'json' === $format ) {
			\WP_CLI::log( (string) wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$table = array_map(
			static fn( array $row ): array => array(
				'kind'    => $row['kind'],
				'scope'   => $row['scope'],
				'context' => $row['context'],
				'source'  => $row['source'],
				'lang'    => $row['lang'],
				// A plural's forms, side by side: a NUL byte prints as nothing in a terminal.
				'text'    => str_replace( "\0", ' | ', $row['text'] ),
				'review'  => $row['review'],
				'served'  => $row['served'] ? 'yes' : 'no',
			),
			$rows
		);
		\WP_CLI\Utils\format_items( 'csv' === $format ? 'csv' : 'table', $table, array( 'kind', 'scope', 'context', 'source', 'lang', 'text', 'review', 'served' ) );
	}

	/**
	 * Correct a text in one language.
	 *
	 * ## OPTIONS
	 *
	 * <lang>
	 * : The language code. The site's default language is accepted: correcting a plugin's words in the language the site is written in is the point.
	 *
	 * <source>
	 * : The text exactly as the plugin passes it to __() (the singular, for a plural), or as code passes it to zero_lingua_text().
	 *
	 * [<text>]
	 * : The correction. Omit it only with --forms.
	 *
	 * [--domain=<domain>]
	 * : A gettext correction of this text domain. Exactly one of --domain and --group.
	 *
	 * [--msgctxt=<context>]
	 * : The gettext context the plugin passes to _x() / _nx() — `msgctxt`, as a .po file calls
	 * it. Not `--context`: that is WP-CLI's own global parameter and never reaches a command.
	 * Only with --domain.
	 *
	 * [--group=<group>]
	 * : A string registered under this group.
	 *
	 * [--forms=<json>]
	 * : A plural's forms as a JSON list, the form for one first: '["%s artículo","%s artículos"]'. Only with --domain.
	 *
	 * [--draft]
	 * : Store it without serving it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua text set es "Add to cart" "Añadir a la cesta" --domain=woocommerce
	 *     wp --user=1 zero-lingua text set es "%s item" --domain=woocommerce --forms='["%s artículo","%s artículos"]'
	 *     wp --user=1 zero-lingua text set en "Leer más" "Read more" --group=theme
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function set( array $args, array $assoc ): void {
		$this->requireManage( 'correct a text' );
		$scope = self::scope( $assoc );
		if ( is_string( $scope ) ) {
			\WP_CLI::error( $scope );
		}
		$lang   = (string) ( $args[0] ?? '' );
		$source = (string) ( $args[1] ?? '' );
		$text   = self::text( $args[2] ?? null, isset( $assoc['forms'] ) ? (string) $assoc['forms'] : null, TextCorrections::KIND_GETTEXT === $scope['kind'] );
		if ( is_string( $text ) ) {
			\WP_CLI::error( $text );
		}
		$review  = isset( $assoc['draft'] ) ? TranslationMemory::REVIEW_DRAFT : TranslationMemory::REVIEW_APPROVED;
		$refusal = TextCorrections::KIND_GETTEXT === $scope['kind']
			? $this->corrections->setGettext( $scope['scope'], $scope['context'], $source, $lang, 1 === count( $text ) ? $text[0] : $text, $review )
			: $this->corrections->setGroup( $scope['scope'], $source, $lang, $text[0], $review );
		if ( null !== $refusal ) {
			\WP_CLI::error( 'Not written: ' . $refusal );
		}
		\WP_CLI::success( sprintf( '%s «%s» in %s: %s.', TextCorrections::KIND_GETTEXT === $scope['kind'] ? 'Corrected' : 'Translated', $source, $lang, TranslationMemory::REVIEW_DRAFT === $review ? 'stored as a draft, not served' : 'served from the next request, and the page cache is purged' ) );
	}

	/**
	 * Remove a text's correction in one language.
	 *
	 * ## OPTIONS
	 *
	 * <lang>
	 * : The language code.
	 *
	 * <source>
	 * : The text exactly as the plugin or code passes it.
	 *
	 * [--domain=<domain>]
	 * : A gettext correction of this text domain. Exactly one of --domain and --group.
	 *
	 * [--msgctxt=<context>]
	 * : The gettext context (as a .po file calls it). Only with --domain.
	 *
	 * [--group=<group>]
	 * : A string registered under this group.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua text delete es "Add to cart" --domain=woocommerce
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function delete( array $args, array $assoc ): void {
		$this->requireManage( 'remove a text correction' );
		$scope = self::scope( $assoc );
		if ( is_string( $scope ) ) {
			\WP_CLI::error( $scope );
		}
		$lang   = (string) ( $args[0] ?? '' );
		$source = (string) ( $args[1] ?? '' );
		$gone   = TextCorrections::KIND_GETTEXT === $scope['kind']
			? $this->corrections->deleteGettext( $scope['scope'], $scope['context'], $source, $lang )
			: $this->corrections->deleteGroup( $scope['scope'], $source, $lang );
		if ( ! $gone ) {
			\WP_CLI::error( sprintf( 'Nothing to remove: «%s» has no correction in %s there.', $source, $lang ) );
		}
		\WP_CLI::success( sprintf( 'Removed. «%s» serves what it served before the correction.', $source ) );
	}

	/* ------------------------------------------------------- pure helpers -- */

	/**
	 * Which kind of text the flags name, or why they name none. Exactly one of --domain and
	 * --group, and a gettext context only beside a domain — a group has no context, and a
	 * flag that silently meant nothing would write a correction nobody asked for.
	 *
	 * @param array<string,mixed> $assoc
	 * @return array{kind:string,scope:string,context:string}|string
	 */
	public static function scope( array $assoc ): array|string {
		$domain  = trim( is_scalar( $assoc['domain'] ?? null ) ? (string) $assoc['domain'] : '' );
		$group   = trim( is_scalar( $assoc['group'] ?? null ) ? (string) $assoc['group'] : '' );
		// `msgctxt`, not `context`: WP-CLI claims `--context` for itself (admin, frontend…)
		// and answers «Unknown context» before any command runs.
		$context = is_scalar( $assoc['msgctxt'] ?? null ) ? (string) $assoc['msgctxt'] : '';
		if ( '' !== $domain && '' !== $group ) {
			return '--domain and --group name two different texts. Pass one.';
		}
		if ( '' === $domain && '' === $group ) {
			return 'Name the text: --domain=<text domain> for a plugin\'s or theme\'s text, --group=<group> for a string registered under a group.';
		}
		if ( '' !== $group && isset( $assoc['msgctxt'] ) ) {
			return '--msgctxt is a gettext context, and a group has none. Drop it, or pass --domain.';
		}
		return '' !== $domain
			? array( 'kind' => TextCorrections::KIND_GETTEXT, 'scope' => $domain, 'context' => $context )
			: array( 'kind' => TextCorrections::KIND_GROUP, 'scope' => $group, 'context' => '' );
	}

	/**
	 * The correction's forms from the positional text or --forms, or why neither is usable.
	 *
	 * @param mixed $text
	 * @return list<string>|string
	 */
	public static function text( $text, ?string $forms, bool $gettext ): array|string {
		if ( null !== $forms ) {
			if ( ! $gettext ) {
				return '--forms is a plural of a gettext text; a string registered under a group has one form.';
			}
			if ( null !== $text ) {
				return 'Pass the correction once: as <text>, or as --forms.';
			}
			$decoded = json_decode( $forms, true );
			if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) || array() === $decoded || count( array_filter( $decoded, 'is_string' ) ) !== count( $decoded ) ) {
				return '--forms must be a JSON list of strings, the form for one first.';
			}
			return $decoded;
		}
		if ( ! is_string( $text ) || '' === $text ) {
			return 'No correction given: pass <text>, or --forms for a plural.';
		}
		return array( $text );
	}

	/**
	 * @param list<array{kind:string,scope:string,context:string,source:string,lang:string,text:string,review:string,origin:string,served:bool}> $rows
	 * @return list<array{kind:string,scope:string,context:string,source:string,lang:string,text:string,review:string,origin:string,served:bool}>
	 */
	private static function filter( array $rows, string $domain, string $group, string $lang ): array {
		return array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => ( '' === $domain || ( TextCorrections::KIND_GETTEXT === $row['kind'] && $domain === $row['scope'] ) )
					&& ( '' === $group || ( TextCorrections::KIND_GROUP === $row['kind'] && $group === $row['scope'] ) )
					&& ( '' === $lang || $lang === $row['lang'] )
			)
		);
	}

	private function requireManage( string $verb ): void {
		$refusal = Commands::capRefusal( 'manage_options', $verb );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
	}
}

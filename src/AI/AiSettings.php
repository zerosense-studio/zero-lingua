<?php
/**
 * AI provider configuration + API key storage. Keys may come from wp-config constants (preferred) or the
 * encrypted option.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Plugin;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\PublicHttp;
use ZeroLingua\Security\Secret;
use ZeroLingua\Store\TranslationMemory;

final class AiSettings {

	private const OPTION = Persisted::AI;

	/** Maximum length of the site-wide AI context brief (characters, multibyte-safe). */
	public const CONTEXT_MAX = 4000;

	/** Supported providers. claude/openai/gemini/wp are LLMs; deepl is a dedicated MT API. */
	public const PROVIDERS = array( 'claude', 'openai', 'gemini', 'deepl', 'wp' );

	private string $last_refusal = '';

	public function lastRefusal(): string {
		return $this->last_refusal;
	}

	/** @return array<string,mixed> Stored option for THIS site alone (unmerged, used by all writes). */
	public function rawAll(): array {
		$value = get_option( self::OPTION );
		return is_array( $value ) ? $value : array();
	}

	/** @return array<string,mixed> Effective AI settings (including read-time multisite network defaults). */
	public function all(): array {
		$raw = $this->rawAll();
		return function_exists( 'is_multisite' ) && is_multisite() && class_exists( \ZeroLingua\Multisite\Network::class )
			? \ZeroLingua\Multisite\Network::inheritedAi( $raw )
			: $raw;
	}

	/**
	 * The configured provider, coerced to a registered id. Defaulting is right here (unlike
	 * AiClient::builderFor(), which refuses): it normalises stored config, and the value is both the
	 * one the UI shows and the one called, so one vendor is never shown while another is billed.
	 */
	public function provider(): string {
		$raw = $this->all()['provider'] ?? 'claude';
		$p   = is_scalar( $raw ) ? (string) $raw : 'claude';
		return in_array( $p, self::PROVIDERS, true ) ? $p : 'claude';
	}

	public function model(): string {
		$raw   = $this->all()['model'] ?? '';
		$model = is_scalar( $raw ) ? (string) $raw : '';
		return '' !== $model ? $model : self::defaultModel( $this->provider() );
	}

	/** The bulk model: what the queue (Core\AiQueue) and site-wide runs translate with; what a person triggers keeps model(). */
	public function bulkModel(): string {
		$raw   = $this->all()['bulk_model'] ?? '';
		$model = is_scalar( $raw ) ? (string) $raw : '';
		return '' !== $model ? $model : self::defaultBulkModel( $this->model() );
	}

	/**
	 * The pairs: flagship → its small sibling.
	 *
	 * @var array<string,string>
	 */
	private const BULK_OF = array(
		'claude-sonnet-5-5' => 'claude-haiku-5-5',
		'claude-opus-5-5'   => 'claude-sonnet-5-5',
		'claude-opus-5'     => 'claude-sonnet-5',
		'gpt-6.2-sol'       => 'gpt-6-luna',
		'gpt-6.3-astra'     => 'gpt-6.2-sol',
		'gpt-4o'            => 'gpt-4o-mini',
		'gpt-4.1'           => 'gpt-4.1-mini',
		'gemini-4-neon'     => 'gemini-3.8-flash',
		'gemini-4-carbon'   => 'gemini-4-neon',
	);

	public static function defaultBulkModel( string $model ): string {
		return self::BULK_OF[ $model ] ?? $model;
	}

	/** The values the reasoning-effort setting takes; anything else is 'auto'. */
	public const EFFORTS = array( 'auto', 'low', 'medium', 'high' );

	/** THE REASONING EFFORT: how hard a model that thinks may think. */
	public function effort(): string {
		return self::effortOf( $this->all()['effort'] ?? null );
	}

	/**
	 * The level a request asks for. A chosen level applies to everything; 'auto' is low for the
	 * queue's work and medium for what a person triggers. Only low/medium/high ever come out.
	 *
	 * @param bool $bulk true = the queue's work (a texts job's draft too), false = what a person triggers
	 */
	public function effortFor( bool $bulk ): string {
		$effort = $this->effort();
		if ( 'auto' !== $effort ) {
			return $effort;
		}
		return $bulk ? 'low' : 'medium';
	}

	/** A stored or submitted value, coerced to one of EFFORTS. */
	private static function effortOf( mixed $value ): string {
		return is_string( $value ) && in_array( $value, self::EFFORTS, true ) ? $value : 'auto';
	}

	/** THE MONTHLY CAP, in that provider's own unit (tokens; characters for DeepL). 0 = no cap. Never euros: see AI\Usage. */
	public function budgetCap( ?string $provider = null ): int {
		$raw = $this->budgetRow( $provider )['cap'] ?? 0;
		return max( 0, is_numeric( $raw ) ? (int) $raw : 0 );
	}

	/** Optional euro price per MILLION units, to PAINT a figure beside the counter. 0 = not given. */
	public function budgetPrice( ?string $provider = null ): float {
		$raw = $this->budgetRow( $provider )['price'] ?? 0;
		return max( 0.0, is_numeric( $raw ) ? (float) $raw : 0.0 );
	}

	/** The name of the unit the cap counts: what the provider bills by. */
	public function budgetUnit( ?string $provider = null ): string {
		return 'deepl' === ( $provider ?? $this->provider() ) ? __( 'characters', 'zero-lingua' ) : __( 'tokens', 'zero-lingua' );
	}

	/** @return array<string,mixed> the stored cap/price pair of a provider, or [] */
	private function budgetRow( ?string $provider ): array {
		$budgets = $this->all()['budgets'] ?? null;
		$row     = is_array( $budgets ) ? ( $budgets[ $provider ?? $this->provider() ] ?? null ) : null;
		return is_array( $row ) ? $row : array();
	}

	/** May the HTML seam's observations spend money? Off unless the owner said yes. */
	public function queueObserved(): bool {
		return ! empty( $this->all()['queue_observed'] );
	}

	/** Same single-field write as setAutoApprove, for the observed-text switch. */
	public function setQueueObserved( bool $on ): void {
		$all                   = $this->rawAll();
		$all['queue_observed'] = $on;
		update_option( self::OPTION, $all );
	}

	public function autoApprove(): bool {
		return ! empty( $this->all()['auto_approve'] );
	}

	/**
	 * Post types whose AI translations may skip the review gate (the per-type auto-approve toggles). Stored as a
	 * plain list of post type names; unknown or since-unregistered types simply never match a live run.
	 *
	 * @return string[]
	 */
	public function autoApproveTypes(): array {
		$types = $this->all()['auto_approve_types'] ?? array();
		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : array();
	}

	/**
	 * May AI output for a run scoped to $post_type skip review? The global toggle grants it
	 * everywhere, a per-type toggle only to runs that know their type; null (loose hashes, menus,
	 * terms, site strings) only by the global one, so the trust never leaks onto unnamed content.
	 */
	public function autoApproveFor( ?string $post_type ): bool {
		if ( $this->autoApprove() ) {
			return true;
		}
		return null !== $post_type && in_array( $post_type, $this->autoApproveTypes(), true );
	}

	/**
	 * Set the global auto-approve toggle without disturbing the rest of the AI
	 * config (the bare save() path would re-derive provider/model). Used by the
	 * Settings "automation" tab.
	 */
	public function setAutoApprove( bool $on ): void {
		$all                 = $this->rawAll();
		$all['auto_approve'] = $on;
		if ( ! $on ) {
			$all['auto_approve_types'] = array();
		}
		update_option( self::OPTION, $all );
	}

	/**
	 * Same single-field write as setAutoApprove, for the per-type list.
	 *
	 * @param string[] $types
	 */
	public function setAutoApproveTypes( array $types ): void {
		$all                       = $this->rawAll();
		$all['auto_approve_types'] = array_values( array_filter( array_map( 'strval', $types ) ) );
		update_option( self::OPTION, $all );
	}

	/** Whether newly published posts in `autoQueueTypes()` enqueue AI drafts when a budget cap is set. */
	public function autoQueue(): bool {
		return ! empty( $this->all()['auto_queue'] );
	}

	/**
	 * Post types queued as drafts on publish (`auto_queue`), falling back to `auto_approve_types` when unset.
	 *
	 * @return string[]
	 */
	public function autoQueueTypes(): array {
		$all = $this->all();
		if ( ! array_key_exists( 'auto_queue_types', $all ) || ! is_array( $all['auto_queue_types'] ) ) {
			return $this->autoApproveTypes();
		}
		return array_values( array_filter( array_map( 'strval', $all['auto_queue_types'] ) ) );
	}

	public function setAutoQueue( bool $on ): void {
		$all               = $this->rawAll();
		$all['auto_queue'] = $on;
		update_option( self::OPTION, $all );
	}

	/** @param string[] $types */
	public function setAutoQueueTypes( array $types ): void {
		$all                     = $this->rawAll();
		$all['auto_queue_types'] = array_values( array_filter( array_map( 'strval', $types ) ) );
		update_option( self::OPTION, $all );
	}

	/** Review ceiling (`approved` | `draft`) to enqueue when a post of `$post_type` publishes, or null. */
	public function publishCeilingFor( string $post_type ): ?string {
		if ( '' === $post_type || ( function_exists( 'is_post_type_viewable' ) && ! is_post_type_viewable( $post_type ) ) ) {
			return null;
		}
		if ( in_array( $post_type, $this->autoApproveTypes(), true ) ) {
			return TranslationMemory::REVIEW_APPROVED;
		}
		if ( $this->autoQueue() && $this->budgetCap() > 0 && in_array( $post_type, $this->autoQueueTypes(), true ) ) {
			return $this->autoApprove() ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
		}
		return null;
	}

	/** Free-text description of the site (domain, tone, audience) sent to the AI on every translation to improve register and disambiguation. */
	public function context(): string {
		$raw = $this->all()['context'] ?? '';
		return is_scalar( $raw ) ? (string) $raw : '';
	}

	/**
	 * Register/formality preference applied to every AI translation: '' = auto (the
	 * model decides), 'formal' or 'informal'. A single global choice per
	 * site; each language renders it in its own forms (usted/Sie/vous, tú/du/tu, …).
	 */
	public function formality(): string {
		$raw = $this->all()['formality'] ?? '';
		$f   = is_scalar( $raw ) ? (string) $raw : '';
		return in_array( $f, array( 'formal', 'informal' ), true ) ? $f : '';
	}

	/** Custom OpenAI-compatible base URL (no trailing slash), e.g. a local Ollama / LM Studio / llama.cpp server. Empty = the real OpenAI API. */
	public function baseUrl(): string {
		if ( defined( 'ZERO_LINGUA_OPENAI_BASE_URL' ) && constant( 'ZERO_LINGUA_OPENAI_BASE_URL' ) ) {
			$const = constant( 'ZERO_LINGUA_OPENAI_BASE_URL' );
			return rtrim( is_scalar( $const ) ? (string) $const : '', '/' );
		}
		$raw = $this->all()['base_url'] ?? '';
		return rtrim( is_scalar( $raw ) ? (string) $raw : '', '/' );
	}

	/** A subsite endpoint never receives the wp-config key, even when a network admin saved it. */
	public function subsiteBaseUrl(): bool {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) || ( defined( 'ZERO_LINGUA_OPENAI_BASE_URL' ) && constant( 'ZERO_LINGUA_OPENAI_BASE_URL' ) ) ) {
			return false;
		}
		$raw = $this->rawAll()['base_url'] ?? '';
		return is_scalar( $raw ) && '' !== trim( (string) $raw );
	}

	/** Trust the exact endpoint a network administrator saved, never a client-supplied flag. */
	public function trustedBaseUrl(): bool {
		$raw = $this->rawAll();
		return ! empty( $raw['base_url'] ) && ( $raw['network_base_url'] ?? null ) === $raw['base_url'];
	}

	public function apiKey( ?string $provider = null ): string {
		$provider = $provider ?? $this->provider();
		if ( 'wp' === $provider ) {
			return '';
		}
		// e.g. ZERO_LINGUA_CLAUDE_API_KEY / ZERO_LINGUA_OPENAI_API_KEY / ZERO_LINGUA_GEMINI_API_KEY /
		// ZERO_LINGUA_DEEPL_API_KEY — wp-config constant wins over the encrypted option.
		$constant = 'ZERO_LINGUA_' . strtoupper( $provider ) . '_API_KEY';
		// …but never to a server one subsite chose on a network (M3): there its own key serves.
		if ( defined( $constant ) && constant( $constant ) && ! ( 'openai' === $provider && $this->subsiteBaseUrl() ) ) {
			$val = constant( $constant );
			return is_scalar( $val ) ? (string) $val : '';
		}
		$keys = $this->all()['keys'] ?? array();
		$enc  = is_array( $keys ) && isset( $keys[ $provider ] ) && is_scalar( $keys[ $provider ] ) ? (string) $keys[ $provider ] : '';
		return Secret::decrypt( $enc );
	}

	public function hasKey( ?string $provider = null ): bool {
		$provider = $provider ?? $this->provider();
		if ( 'wp' === $provider ) {
			return function_exists( 'wp_supports_ai' ) && \ZeroLingua\WpAi\WpAiBridge::ready();
		}
		// A custom OpenAI-compatible endpoint (local model) usually needs no key.
		if ( 'openai' === $provider && '' !== $this->baseUrl() ) {
			return true;
		}
		return '' !== $this->apiKey( $provider );
	}

	/** Reject non-HTTPS or loopback/private `base_url` on Multisite subsites without `manage_network_options`. */
	private static function isBlockedMultisiteBaseUrl( string $url ): bool {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() && ! current_user_can( 'manage_network_options' ) ) ) {
			return false;
		}
		return 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
			|| ! PublicHttp::validHost( PublicHttp::hostOf( $url ) );
	}

	/** Validate a site-wide AI context brief; returns an error message or null when valid. */
	public static function validateContext( string $context ): ?string {
		if ( 1 === preg_match( '/<\/?[a-z][^>]*>/i', $context ) ) {
			return __( 'Site context cannot contain HTML tags.', 'zero-lingua' );
		}
		if ( mb_strlen( $context ) > self::CONTEXT_MAX ) {
			/* translators: %d: maximum character length for site context */
			return sprintf( __( 'Site context cannot exceed %d characters.', 'zero-lingua' ), self::CONTEXT_MAX );
		}
		return null;
	}

	/**
	 * Validate a writable AI setting field; returns null when valid or an error record.
	 *
	 * @return array{code:string,message:string}|null
	 */
	public static function validateField( string $field, mixed $value ): ?array {
		if ( 'context' === $field ) {
			if ( ! is_string( $value ) ) {
				return array( 'code' => 'invalid_value', 'message' => __( 'Site context must be a string.', 'zero-lingua' ) );
			}
			$error = self::validateContext( $value );
			return null !== $error ? array( 'code' => 'invalid_value', 'message' => $error ) : null;
		}
		if ( 'formality' === $field ) {
			if ( ! is_string( $value ) || ! in_array( $value, Registry::FORMALITIES, true ) ) {
				return array( 'code' => 'invalid_value', 'message' => __( 'Formality must be empty, formal, or informal.', 'zero-lingua' ) );
			}
			return null;
		}
		return array( 'code' => 'unknown_field', 'message' => __( 'Unknown AI setting field.', 'zero-lingua' ) );
	}

	/** Whether a model id clearly belongs to another provider's catalog or naming prefix. */
	public static function belongsToOtherProvider( string $model, string $provider ): bool {
		if ( '' === $model || 'wp' === $provider ) {
			return false;
		}
		if ( 'deepl' === $provider ) {
			return true;
		}
		$choices = self::modelChoices();
		if ( isset( $choices[ $provider ][ $model ] ) ) {
			return false;
		}
		foreach ( $choices as $other => $list ) {
			if ( $other !== $provider && isset( $list[ $model ] ) ) {
				return true;
			}
		}
		$low = strtolower( $model );
		return ( 'claude' !== $provider && str_starts_with( $low, 'claude-' ) )
			|| ( 'gemini' !== $provider && str_starts_with( $low, 'gemini-' ) )
			|| ( 'openai' !== $provider && ( str_starts_with( $low, 'gpt-' ) || 1 === preg_match( '/^o[134](?:-|$)/', $low ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public function save( array $input ): void {
		$this->last_refusal = '';
		$all                = $this->rawAll();
		$had                = $all;
		$before_provider    = $this->provider();
		$before_base_url    = isset( $all['base_url'] ) && is_scalar( $all['base_url'] ) ? (string) $all['base_url'] : '';
		$before_budgets     = is_array( $all['budgets'] ?? null ) ? $all['budgets'] : array();
		// Each field is updated ONLY when present in $input, so the split Settings
		// forms never clobber each other: the "context" tab saves context+formality,
		// the "engine" tab saves provider/model/base_url/keys.
		if ( array_key_exists( 'provider', $input ) ) {
			// Same reasoning as provider(): this is input normalisation on untrusted
			// form data, and the stored result is what the UI then displays, so a
			// rejected value cannot become a silent mismatch between shown and billed.
			$all['provider'] = in_array( $input['provider'], self::PROVIDERS, true ) ? $input['provider'] : 'claude';
		}
		if ( array_key_exists( 'model', $input ) || array_key_exists( 'model_custom', $input ) ) {
			// A custom model id (free text) overrides the dropdown selection.
			$raw_custom   = is_scalar( $input['model_custom'] ?? null ) ? (string) $input['model_custom'] : '';
			$raw_model    = is_scalar( $input['model'] ?? null ) ? (string) $input['model'] : '';
			$custom       = trim( $raw_custom );
			$all['model'] = sanitize_text_field( '' !== $custom ? $custom : $raw_model );
		}
		// The bulk model, same two-field shape. An empty pair stores '' — «decide for
		// me», which bulkModel() answers with the default pairing — and is how the
		// field is cleared.
		if ( array_key_exists( 'bulk_model', $input ) || array_key_exists( 'bulk_model_custom', $input ) ) {
			$raw_custom        = is_scalar( $input['bulk_model_custom'] ?? null ) ? (string) $input['bulk_model_custom'] : '';
			$raw_bulk          = is_scalar( $input['bulk_model'] ?? null ) ? (string) $input['bulk_model'] : '';
			$custom            = trim( $raw_custom );
			$all['bulk_model'] = sanitize_text_field( '' !== $custom ? $custom : $raw_bulk );
		}
		if ( array_key_exists( 'effort', $input ) ) {
			$all['effort'] = self::effortOf( $input['effort'] );
		}
		if ( array_key_exists( 'context', $input ) && is_scalar( $input['context'] ) ) {
			// Refuse changed context above CONTEXT_MAX without truncating an unchanged legacy value.
			$incoming = (string) $input['context'];
			$existing = isset( $all['context'] ) && is_scalar( $all['context'] ) ? (string) $all['context'] : '';
			if ( $incoming !== $existing ) {
				$clean = sanitize_textarea_field( $incoming );
				if ( mb_strlen( $clean ) <= self::CONTEXT_MAX ) {
					$all['context'] = $clean;
				}
			}
		}
		if ( array_key_exists( 'formality', $input ) ) {
			$formality        = is_scalar( $input['formality'] ) ? (string) $input['formality'] : '';
			$all['formality'] = in_array( $formality, array( 'formal', 'informal' ), true ) ? $formality : '';
		}
		// auto_approve is not a UI field (review is per-language), but the review
		// migration seeds from it — only overwrite when explicitly sent,
		// so a normal AI-settings save never wipes the value the seed depends on.
		if ( array_key_exists( 'auto_approve', $input ) ) {
			$all['auto_approve'] = ! empty( $input['auto_approve'] );
			if ( ! $all['auto_approve'] && ! array_key_exists( 'auto_approve_types', $input ) ) {
				$all['auto_approve_types'] = array();
			}
		}
		if ( array_key_exists( 'auto_approve_types', $input ) && is_array( $input['auto_approve_types'] ) ) {
			$all['auto_approve_types'] = array_values( array_filter( array_map( 'strval', array_filter( $input['auto_approve_types'], 'is_scalar' ) ) ) );
		}
		if ( array_key_exists( 'auto_queue', $input ) ) {
			$all['auto_queue'] = ! empty( $input['auto_queue'] );
		}
		if ( array_key_exists( 'auto_queue_types', $input ) && is_array( $input['auto_queue_types'] ) ) {
			$all['auto_queue_types'] = array_values( array_filter( array_map( 'strval', array_filter( $input['auto_queue_types'], 'is_scalar' ) ) ) );
		}
		// Only touch base_url when the form actually submits it, so saving AI
		// settings from a form without the field doesn't wipe a configured
		// local endpoint (also settable via the ZERO_LINGUA_OPENAI_BASE_URL constant).
		if ( array_key_exists( 'base_url', $input ) && is_scalar( $input['base_url'] ) ) {
			$candidate = esc_url_raw( trim( (string) $input['base_url'] ) );
			if ( '' === $candidate || ! self::isBlockedMultisiteBaseUrl( $candidate ) ) {
				$all['base_url'] = $candidate;
				if ( '' !== $candidate && is_multisite() && current_user_can( 'manage_network_options' ) ) {
					$all['network_base_url'] = $candidate;
				} elseif ( $candidate !== $before_base_url || '' === $candidate ) {
					unset( $all['network_base_url'] );
				}
			}
		}

		// Never let another provider's model stick after switching provider (L2978).
		$target_provider = in_array( $all['provider'] ?? null, self::PROVIDERS, true ) ? (string) $all['provider'] : $before_provider;
		if ( $target_provider !== $before_provider ) {
			if ( self::belongsToOtherProvider( is_scalar( $all['model'] ?? null ) ? (string) $all['model'] : '', $target_provider ) ) {
				$all['model'] = '';
			}
			if ( self::belongsToOtherProvider( is_scalar( $all['bulk_model'] ?? null ) ? (string) $all['bulk_model'] : '', $target_provider ) ) {
				$all['bulk_model'] = '';
			}
		}

		// Only overwrite a key when a new value is provided (blank field keeps it); clear_keys removes explicitly.
		$keys_changed = array();
		$input_keys   = is_array( $input['keys'] ?? null ) ? $input['keys'] : array();
		$clear_keys   = is_array( $input['clear_keys'] ?? null ) ? $input['clear_keys'] : array();
		$stored_keys  = is_array( $all['keys'] ?? null ) ? $all['keys'] : array();
		foreach ( self::PROVIDERS as $provider ) {
			if ( 'wp' === $provider ) {
				continue;
			}
			if ( in_array( $provider, $clear_keys, true ) && isset( $stored_keys[ $provider ] ) ) {
				unset( $stored_keys[ $provider ] );
				$all['keys']    = $stored_keys;
				$keys_changed[] = $provider;
				continue;
			}
			$key = is_scalar( $input_keys[ $provider ] ?? null ) ? trim( (string) $input_keys[ $provider ] ) : '';
			if ( '' !== $key ) {
				$encrypted = Secret::encrypt( $key );
				// Fail closed when libsodium is missing and surface a clear refusal instead of silent drop.
				if ( '' !== $encrypted ) {
					$stored_keys[ $provider ] = $encrypted;
					$all['keys']              = $stored_keys;
					$keys_changed[]           = $provider;
				} else {
					$this->last_refusal = __( 'Could not encrypt the API key on this server (libsodium missing). Define the wp-config.php constant instead.', 'zero-lingua' );
				}
			}
		}
		// THE MONTHLY BUDGET, saved with the engine it limits: the pair belongs to the
		// provider this same form names (or the stored one), because the cap is
		// counted in that provider's unit. Only when the form sends it, like every
		// field above — a context save must not reset a cap to 0, which is «no cap».
		if ( array_key_exists( 'budget_cap', $input ) || array_key_exists( 'budget_price', $input ) ) {
			$provider             = in_array( $all['provider'] ?? null, self::PROVIDERS, true ) ? (string) $all['provider'] : $this->provider();
			$budgets              = is_array( $all['budgets'] ?? null ) ? $all['budgets'] : array();
			$row                  = is_array( $budgets[ $provider ] ?? null ) ? $budgets[ $provider ] : array();
			$budgets[ $provider ] = array(
				'cap'   => max( 0, is_scalar( $input['budget_cap'] ?? null ) ? (int) $input['budget_cap'] : (int) ( $row['cap'] ?? 0 ) ),
				'price' => max( 0.0, is_scalar( $input['budget_price'] ?? null ) ? (float) $input['budget_price'] : (float) ( $row['price'] ?? 0 ) ),
			);
			$all['budgets']       = $budgets;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && class_exists( \ZeroLingua\Multisite\Network::class ) ) {
			$all = \ZeroLingua\Multisite\Network::stripUnchangedAi( $had, $all );
		}
		update_option( self::OPTION, $all );

		$after_provider   = $this->provider();
		$provider_changed = $after_provider !== $before_provider;
		$after_base_url   = isset( $all['base_url'] ) && is_scalar( $all['base_url'] ) ? (string) $all['base_url'] : '';
		$base_url_changed = $after_base_url !== $before_base_url;
		$budget_changed   = ( is_array( $all['budgets'] ?? null ) ? $all['budgets'] : array() ) !== $before_budgets;

		// Wake queue and forget model cache only when engine credentials, endpoint, or budget change.
		if ( $provider_changed || array() !== $keys_changed || $base_url_changed || $budget_changed ) {
			$queue = Plugin::aiQueue();
			if ( null !== $queue ) {
				$queue->wake();
			}
		}
		$forget = $keys_changed;
		if ( $provider_changed || $base_url_changed ) {
			$forget[] = $after_provider;
		}
		if ( array() !== $forget && function_exists( 'delete_transient' ) ) {
			foreach ( array_unique( $forget ) as $p ) {
				ModelCatalog::forget( $p );
			}
		}
	}

	/**
	 * The default model per provider. Every PROVIDERS entry has its own arm (a unit test checks it,
	 * and that modelChoices() offers it), so a new provider cannot inherit Claude's id. `default` is
	 * only a config coercion: this labels a dropdown; AiClient::builderFor() decides the vendor.
	 */
	public static function defaultModel( string $provider ): string {
		return match ( $provider ) {
			'claude'      => 'claude-sonnet-5-5',
			'openai'      => 'gpt-6.2-sol',
			'gemini'      => 'gemini-4-neon',
			'deepl', 'wp' => '', // DeepL has no model parameter; WordPress AI defaults to Automatic.
			default       => 'claude-sonnet-5-5',
		};
	}

	/**
	 * Selectable models with friendly labels, grouped by provider.
	 *
	 * @return array<string,array<string,string>> provider => (model id => label)
	 */
	public static function modelChoices(): array {
		return array(
			// Recommended default first (head of list = defaultModel()), followed by highest quality
			// and fast/cheap tiers; legacy models remain selectable for sites already pinned to them.
			'claude' => array(
				'claude-sonnet-5-5'         => __( 'Claude Sonnet 5.5 — balanced', 'zero-lingua' ),
				'claude-opus-5-5'           => __( 'Claude Opus 5.5 — most capable', 'zero-lingua' ),
				'claude-haiku-5-5'          => __( 'Claude Haiku 5.5 — fast & cheap', 'zero-lingua' ),
				'claude-fable-5-2'          => __( 'Claude Fable 5.2', 'zero-lingua' ),
				'claude-opus-5'             => __( 'Claude Opus 5 (legacy)', 'zero-lingua' ),
				'claude-sonnet-5'           => __( 'Claude Sonnet 5 (legacy)', 'zero-lingua' ),
				'claude-haiku-4-5-20251001' => __( 'Claude Haiku 4.5 (legacy)', 'zero-lingua' ),
				'claude-sonnet-4-6'         => __( 'Claude Sonnet 4.6 (legacy)', 'zero-lingua' ),
			),
			'openai' => array(
				'gpt-6.2-sol'   => __( 'GPT-6.2 Sol — balanced', 'zero-lingua' ),
				'gpt-6.3-astra' => __( 'GPT-6.3 Astra — most capable', 'zero-lingua' ),
				'gpt-6-luna'    => __( 'GPT-6 Luna — fast & cheap', 'zero-lingua' ),
				'gpt-6.1-terra' => __( 'GPT-6.1 Terra', 'zero-lingua' ),
				'gpt-4.1'       => __( 'GPT-4.1 (legacy)', 'zero-lingua' ),
				'gpt-4o'        => __( 'GPT-4o (legacy)', 'zero-lingua' ),
			),
			'gemini' => array(
				'gemini-4-neon'     => __( 'Gemini 4 Neon — balanced', 'zero-lingua' ),
				'gemini-4-carbon'   => __( 'Gemini 4 Carbon — most capable', 'zero-lingua' ),
				'gemini-3.8-flash'  => __( 'Gemini 3.8 Flash — fast & cheap', 'zero-lingua' ),
				'gemini-4-hydrogen' => __( 'Gemini 4 Hydrogen', 'zero-lingua' ),
				'gemini-helium'     => __( 'Gemini Helium', 'zero-lingua' ),
			),
			// DeepL has no model parameter on /translate — the key alone configures it.
			'deepl' => array(),
			// WordPress AI discovers models from active Connectors (WpAiBridge::models()).
			'wp'    => array(),
		);
	}
}

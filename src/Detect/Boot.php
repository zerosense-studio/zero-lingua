<?php
/**
 * Lazy composition of the written-language detector and role swap (`src/Detect/`).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\AI\AiClient;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Cli\LanguageCommands;
use ZeroLingua\Cli\SwapCommands;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\Verdicts;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Status;

final class Boot {

	private ?SwapWriter $swap_writer       = null;
	private ?SwapPlan $swap_plans          = null;
	private ?RoleSwap $role_swap           = null;
	private ?SiteProfiles $profiles        = null;
	private ?WrittenLanguage $written      = null;
	private ?Judge $judge                  = null;
	private ?Scan $scan                    = null;
	private ?SaveDetection $save_detection = null;
	private ?AiOpinion $opinion            = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly Hasher $hasher,
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Status $status,
		private readonly Verdicts $verdicts,
		private readonly ContentLanguages $content_languages,
		private readonly AiTranslator $ai_translator,
		private readonly AiSettings $ai_settings,
		private readonly Glossary $glossary,
		private readonly License $license,
		private readonly RoutesCollector $routes_collector,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly ?Recollector $recollector,
		private readonly bool $dormant
	) {}

	public function opinion(): AiOpinion {
		return $this->opinion ??= new AiOpinion( new AiClient( $this->ai_settings ), $this->ai_settings, $this->license, $this->registry );
	}

	private function swapWriter(): SwapWriter {
		return $this->swap_writer ??= new SwapWriter( $this->extractor );
	}

	public function swapPlans(): SwapPlan {
		$swap_drafts = fn( array $texts, string $from, string $to, bool $unattended = false ): array => $this->ai_translator->draftTexts( $texts, $from, $to, null, false, $unattended )['texts'];
		return $this->swap_plans ??= new SwapPlan(
			$this->extractor,
			$this->hasher,
			$this->tm,
			$this->registry,
			$this->swapWriter(),
			function ( string $kind, int $id ): array {
				if ( SwapPlan::KIND_TERM === $kind ) {
					$term = SwapSources::term( $id );
					return null === $term ? array() : SwapSources::termHashes( $term );
				}
				$owned = $this->status->postHashes( $id );
				return array_values( array_diff( $owned, $this->tm->ownership()->globalAmong( $owned ) ) );
			},
			$swap_drafts,
			fn( int $post_id, array $hashes ): array => SwapPlan::surfacesOf( $post_id, $hashes, $this->status, $this->tm, $this->extractor ),
			$this->status
		);
	}

	public function roleSwap(): RoleSwap {
		if ( null !== $this->role_swap ) {
			return $this->role_swap;
		}
		$swap = new RoleSwap(
			$this->swapPlans(),
			$this->swapWriter(),
			$this->extractor,
			$this->hasher,
			$this->tm,
			new WriteLog(),
			$this->context,
			function ( string $kind, int $post_id ): void {
				if ( SwapPlan::KIND_TERM === $kind ) {
					$term = \WP_Term::get_instance( $post_id );
					if ( $term instanceof \WP_Term ) {
						$this->taxonomies->stringsFor( $term );
					}
					$this->term_routes_collector->onEditTerm( $post_id );
					return;
				}
				$post = get_post( $post_id );
				if ( $post instanceof \WP_Post ) {
					$this->status->forgetPost( $post_id );
					$this->recollector?->collectPost( $post );
					$this->routes_collector->onSave( $post_id, $post );
				}
			},
			function ( string $kind, int $post_id ): void {
				$purge = new CachePurge( $this->registry, $this->tm );
				SwapPlan::KIND_TERM === $kind ? $purge->purgeAll() : $purge->onTranslationsChanged( array( $post_id ) );
			}
		);
		$swap->deferTo(
			fn( string $kind, int $id, string $fingerprint ): bool => $this->judge()->stillDue( $kind, $id, $fingerprint ),
			function ( string $kind, int $id ): void { $this->judge()->judge( $kind, $id ); }
		);
		return $this->role_swap = $swap;
	}

	public function profiles(): SiteProfiles {
		return $this->profiles ??= new SiteProfiles( $this->tm, $this->registry, $this->hasher );
	}

	public function written(): WrittenLanguage {
		if ( null !== $this->written ) {
			return $this->written;
		}
		$sample = new Sample( $this->status, $this->tm, $this->hasher, $this->glossary );
		return $this->written = new WrittenLanguage( array( $sample, 'forPost' ), array( $this->profiles(), 'kept' ), $this->registry, null, array( $sample, 'forTerm' ) );
	}

	public function judge(): Judge {
		return $this->judge ??= new Judge( $this->written(), $this->verdicts, $this->registry, $this->content_languages, null, fn(): bool => ! $this->dormant );
	}

	/** @return \Closure():list<string> */
	private static function postTypes(): \Closure {
		return static fn(): array => array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	}

	/** @return \Closure():list<string> */
	private static function taxonomies(): \Closure {
		return static fn(): array => TaxonomyTranslator::panelTaxonomies();
	}

	public function scan(): Scan {
		return $this->scan ??= new Scan( $this->judge(), $this->verdicts, $this->registry, self::postTypes(), self::taxonomies(), array( $this->profiles(), 'all' ) );
	}

	public function saveDetection(): SaveDetection {
		return $this->save_detection ??= new SaveDetection( $this->judge(), $this->scan(), $this->verdicts, $this->registry, self::postTypes(), self::taxonomies() );
	}

	public function registerCli(): void {
		LanguageCommands::register( $this->written(), $this->profiles(), $this->judge(), $this->scan(), $this->verdicts, $this->content_languages, $this->registry );
		SwapCommands::register( $this->swapPlans(), $this->roleSwap() );
	}
}

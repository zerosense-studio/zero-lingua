<?php
/**
 * Which of the site's languages a post is written in: the detector wired (docs/LANGUAGE-DETECT-DESIGN.md
 * §1–§4). Sample → Detector → the site's own code (Families::onSite) → SiteProfiles as the second opinion.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Lang\Registry;

final class WrittenLanguage {

	private readonly Detector $detector;

	/** @var \Closure(int):list<string> post id → its sample (Detect\Sample::forPost) */
	private \Closure $sample;

	/** @var \Closure():array<string,array{letters:int,trigrams:array<string,float>}> the site's profiles (Detect\SiteProfiles::all) */
	private \Closure $profiles;

	/** @var \Closure(int):list<string> term id → its sample (Detect\Sample::forTerm); none by default */
	private \Closure $term_sample;

	/**
	 * @param callable(int):list<string>                                                 $sample
	 * @param callable():array<string,array{letters:int,trigrams:array<string,float>}> $profiles
	 * @param callable(int):list<string>|null                                            $term_sample
	 */
	public function __construct( callable $sample, callable $profiles, private readonly Registry $registry, ?Detector $detector = null, ?callable $term_sample = null ) {
		$this->sample      = \Closure::fromCallable( $sample );
		$this->profiles    = \Closure::fromCallable( $profiles );
		$this->detector    = $detector ?? new Detector( NgramEngine::callable( $this->profiles ) );
		$this->term_sample = null !== $term_sample ? \Closure::fromCallable( $term_sample ) : static fn( int $id ): array => array();
	}

	/**
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool},site_language:?string,profile:array<string,float>}
	 */
	public function ofPost( int $post_id ): array {
		return $this->ofTexts( ( $this->sample )( $post_id ) );
	}

	/**
	 * The sample of a post (`p`) or a term (`t`), for a caller that keeps it — the fingerprint
	 * of a verdict is the fingerprint of what was read.
	 *
	 * @return list<string>
	 */
	public function sampleOf( string $kind, int $id ): array {
		if ( $id <= 0 ) {
			return array();
		}
		return array_values( 't' === $kind ? ( $this->term_sample )( $id ) : ( 'p' === $kind ? ( $this->sample )( $id ) : array() ) );
	}

	/**
	 * @param list<string> $texts a cleaned sample
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool},site_language:?string,profile:array<string,float>}
	 */
	public function ofTexts( array $texts ): array {
		$codes  = array_values( array_map( static fn( array $l ): string => isset( $l['code'] ) && is_scalar( $l['code'] ) ? (string) $l['code'] : '', $this->registry->enabled() ) );
		$result = $this->detector->detect( $texts );
		$site   = '' !== $result['language'] ? Families::onSite( $result['language'], $codes ) : null;
		$scores = array() !== $texts ? SiteProfile::score( $texts, ( $this->profiles )() ) : array();
		if ( null !== $site && ! $result['mixed'] && SiteProfile::agreesAmong( $scores, $site, $codes ) ) {
			$result = Detector::withSecondOpinion( $result );
		}
		$result['site_language'] = $site;
		$result['profile']       = $scores;
		return $result;
	}
}

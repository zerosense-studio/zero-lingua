<?php
/**
 * The Router's verdict as a value: resolve() computes it, apply() performs it. none() (not
 * ours), redirect() (target + 301, or 308 for non-GET), routed() (context language, pre-rewrite
 * URI, arrival fact, rewritten REQUEST_URI). `arrived_as` is a privacy boundary: the path
 * ASKED for, never the resolved one (RouterResolveTest).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

final class RouteResolution {

	/**
	 * @param array{target:string,reason:string,status:int}|null $redirect
	 * @param array{code:string,path:string}|null                $arrived_as
	 */
	private function __construct(
		public readonly ?array $redirect,
		public readonly ?string $context_code,
		public readonly ?string $requested_uri,
		public readonly ?array $arrived_as,
		public readonly ?string $rewrite_uri
	) {}

	/** Not our request: WordPress parses it exactly as it arrived. */
	public static function none(): self {
		return new self( null, null, null, null, null );
	}

	/**
	 * Send the visitor to $target (absolute) with $status — a 301, or a 308 where a
	 * 301 would lose the request's body (see Router::redirectStatus()). $reason names
	 * which rule decided; it is for tests, not control flow.
	 */
	public static function redirect( string $target, string $reason, int $status = 301 ): self {
		return new self(
			array(
				'target' => $target,
				'reason' => $reason,
				'status' => $status,
			),
			null,
			null,
			null,
			null
		);
	}

	/**
	 * A language matched and the request stays here. $context_code / $requested_uri
	 * are null together when the REST/live guard withholds the context — the
	 * rewrite still happens so /<prefix>/wp-json/… keeps resolving, it just
	 * answers in the source language.
	 *
	 * @param array{code:string,path:string} $arrived_as
	 */
	public static function routed( ?string $context_code, ?string $requested_uri, array $arrived_as, string $rewrite_uri ): self {
		return new self( null, $context_code, $requested_uri, $arrived_as, $rewrite_uri );
	}
}

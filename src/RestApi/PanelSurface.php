<?php
/**
 * The panel's REST surface (panel, selector, MCP, settings, texts routes), built on `rest_api_init` or when
 * the AI queue's refill first needs it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Selector\SetRoutes;

final class PanelSurface {

	/** @var array{0:PanelRoutes,1:SetRoutes}|null */
	private ?array $built = null;

	/**
	 * @param \Closure():array{0:PanelRoutes,1:SetRoutes} $build the two the queue may need outside REST
	 * @param \Closure(PanelRoutes,SetRoutes):list<object> $more  the other route objects, each with routes()
	 */
	public function __construct(
		private readonly \Closure $build,
		private readonly \Closure $more
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		[ $panel, $set ] = $this->built();
		$panel->routes();
		$set->routes();
		foreach ( ( $this->more )( $panel, $set ) as $routes ) {
			if ( method_exists( $routes, 'routes' ) ) {
				$routes->routes();
			}
		}
	}

	/**
	 * The AI queue's selector refill (AiQueue::useSelectorRefill).
	 *
	 * @param array<string,mixed> $job
	 * @return array<string,mixed>
	 */
	public function refill( array $job ): array {
		return $this->built()[1]->refill( $job );
	}

	/** @return array{0:PanelRoutes,1:SetRoutes} */
	private function built(): array {
		return $this->built ??= ( $this->build )();
	}
}

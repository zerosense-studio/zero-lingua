<?php
/**
 * WPGraphQL language integration: `language` arg on root queries, `?lang=` and host/prefix
 * fallback, per-branch Context switching, translated slugs, and Availability filtering.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\GraphQL;

use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\RouteTable;
use ZeroLingua\Store\Routes;

final class GraphqlLang {

	/** Root connection `where` input types receiving the `language: String` field. */
	public const CONNECTION_WHERE_TYPES = array(
		'RootQueryToContentNodeConnectionWhereArgs',
		'RootQueryToPostConnectionWhereArgs',
		'RootQueryToPageConnectionWhereArgs',
		'RootQueryToTermNodeConnectionWhereArgs',
		'RootQueryToMenuConnectionWhereArgs',
	);

	/** Single-node fields on `RootQuery` receiving the `language: String` argument. */
	public const SINGLE_NODE_FIELDS = array(
		'post',
		'page',
		'contentNode',
		'termNode',
		'menu',
	);

	/** Output interfaces/types exposing the resolved `language: String` field. */
	public const NODE_TYPES = array(
		'ContentNode',
		'TermNode',
		'Menu',
	);

	private ?string $request_lang = null;

	/** @var array<string,string> root field alias/name => live language code */
	private array $branch_langs = array();

	private bool $switched = false;

	private bool $armed = false;

	private bool $where_hooked = false;

	private int $types_registered_at = -1;

	/** @var \WeakMap<object,array<mixed>>|null */
	private ?\WeakMap $model_fields = null;

	/** @var \WeakMap<object,string>|null */
	private ?\WeakMap $model_langs = null;

	/** @var array<string,?\ReflectionProperty> */
	private static array $fields_props = array();

	/**
	 * @param (\Closure():void)|null $arm RenderAdapter::armPageCall() for translated block renders.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Router $router,
		private readonly Availability $avail,
		private readonly Routes $routes,
		private readonly RouteTable $term_routes,
		private readonly ?\Closure $arm = null
	) {}

	public static function active(): bool {
		return class_exists( 'WPGraphQL' )
			|| ( function_exists( 'did_action' ) && ( did_action( 'graphql_init' ) > 0 || did_action( 'init_graphql_request' ) > 0 || did_action( 'graphql_register_types' ) > 0 ) );
	}

	public function register(): void {
		add_action( 'graphql_register_types', array( $this, 'registerTypes' ) );
		if ( function_exists( 'did_action' ) && did_action( 'graphql_register_types' ) > 0 ) {
			$this->registerTypes();
		}
		add_filter( 'graphql_RootQuery_fields', array( $this, 'rootQueryFields' ), 99 );
		add_filter( 'graphql_input_fields', array( $this, 'inputFields' ), 99, 2 );
		add_filter( 'graphql_is_graphql_http_request', array( $this, 'isGraphqlHttpRequest' ), 10, 1 );
		add_filter( 'graphql_request_data', array( $this, 'onRequestData' ), 10, 1 );
		add_action( 'graphql_before_resolve_field', array( $this, 'beforeResolveField' ), 10, 4 );
		add_filter( 'graphql_post_object_connection_query_args', array( $this, 'postQueryArgs' ), 10, 5 );
		add_filter( 'graphql_term_object_connection_query_args', array( $this, 'termQueryArgs' ), 10, 5 );
		add_filter( 'graphql_resolve_field', array( $this, 'afterResolveField' ), 10, 5 );
		add_filter( 'graphql_request_results', array( $this, 'finishRequest' ), 99, 1 );
		add_filter( 'the_posts', array( $this, 'primePosts' ) );
	}

	public function registerTypes(): void {
		if ( ! function_exists( 'register_graphql_field' ) ) {
			return;
		}
		$pass = function_exists( 'did_action' ) ? (int) did_action( 'graphql_register_types' ) : 0;
		if ( $pass > 0 && $this->types_registered_at === $pass ) {
			return;
		}
		$this->types_registered_at = $pass;
		$arg = array(
			'type'        => 'String',
			'description' => 'Zerø Lingua language code (live languages only).',
		);
		foreach ( self::CONNECTION_WHERE_TYPES as $where_type ) {
			register_graphql_field( $where_type, 'language', $arg );
		}
		$out = array(
			'type'        => 'String',
			'description' => 'Language code this node is served in.',
			'resolve'     => fn(): string => $this->context->code(),
		);
		foreach ( self::NODE_TYPES as $node_type ) {
			register_graphql_field( $node_type, 'language', $out );
		}
	}

	/** Add `language: String` argument to single-node RootQuery fields (`post`, `page`, CPTs, taxonomies). */
	public function rootQueryFields( mixed $fields ): mixed {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		$names = self::SINGLE_NODE_FIELDS;
		$cls = 'WPGraphQL';
		if ( class_exists( $cls ) ) {
			foreach ( array( 'get_allowed_post_types', 'get_allowed_taxonomies' ) as $getter ) {
				$fn = array( $cls, $getter );
				if ( is_callable( $fn ) ) {
					foreach ( (array) $fn( 'objects' ) as $obj ) {
						if ( is_object( $obj ) && ! empty( $obj->graphql_single_name ) && is_string( $obj->graphql_single_name ) ) {
							$names[] = $obj->graphql_single_name;
						}
					}
				}
			}
		}
		foreach ( array_unique( $names ) as $name ) {
			if ( isset( $fields[ $name ] ) && is_array( $fields[ $name ] ) ) {
				$fields[ $name ]['args']             = is_array( $fields[ $name ]['args'] ?? null ) ? $fields[ $name ]['args'] : array();
				$fields[ $name ]['args']['language'] = array(
					'type'        => 'String',
					'description' => 'Zerø Lingua language code (live languages only).',
				);
			}
		}
		return $fields;
	}

	/** Add `language: String` to every GraphQL post/term/menu connection `where` input type. */
	public function inputFields( mixed $fields, mixed $type_name = '' ): mixed {
		if ( ! is_array( $fields ) || ! is_string( $type_name ) || isset( $fields['language'] ) ) {
			return $fields;
		}
		if ( str_ends_with( $type_name, 'ConnectionWhereArgs' )
			&& ( str_starts_with( $type_name, 'RootQueryTo' ) || str_starts_with( $type_name, 'ContentNodeTo' ) || str_starts_with( $type_name, 'TermNodeTo' ) ) ) {
			$fields['language'] = array(
				'type'        => 'String',
				'description' => 'Zerø Lingua language code (live languages only).',
			);
		}
		return $fields;
	}

	/** Recognize language-prefixed GraphQL HTTP endpoints (e.g. `/es/graphql`) after URI restore. */
	public function isGraphqlHttpRequest( mixed $is ): bool {
		if ( true === $is ) {
			return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $uri ) {
			return false;
		}
		$endpoint = function_exists( 'graphql_get_endpoint' ) ? trim( (string) graphql_get_endpoint(), '/' ) : 'graphql';
		$path     = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$home     = trim( (string) wp_parse_url( HomeUrl::root(), PHP_URL_PATH ), '/' );
		if ( '' !== $home && ( $path === $home || str_starts_with( $path, $home . '/' ) ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		$parts = '' !== $path ? explode( '/', $path ) : array();
		if ( count( $parts ) >= 2 && null !== $this->registry->byPrefix( strtolower( $parts[0] ) ) ) {
			array_shift( $parts );
			$path = implode( '/', $parts );
		}
		return '' !== $endpoint && $path === $endpoint;
	}

	/** Request-level language from GraphQL variables, `?lang=`, or routed prefix/host. */
	public function onRequestData( mixed $data ): mixed {
		$this->unwind();
		$this->branch_langs = array();
		$this->request_lang = null;
		$this->model_fields = null;
		$this->model_langs  = null;
		if ( $this->context->adminSide() ) {
			return $data;
		}
		$vars = is_array( $data ) && is_array( $data['variables'] ?? null ) ? $data['variables'] : array();
		$from = $this->liveCode( $vars['language'] ?? ( $vars['lang'] ?? null ) )
			?? $this->queryLangFallback()
			?? $this->routedLangFallback();
		if ( null !== $from ) {
			$this->request_lang = $from;
			$this->applyLanguage( $from );
		} elseif ( ! $this->context->isDefault() && ! $this->registry->isLive( $this->context->code() ) ) {
			$this->request_lang = $this->defaultCode();
			$this->applyLanguage( $this->request_lang );
		}
		return $data;
	}

	/** Switch Context before each field according to its root branch's `language` arg or request default. */
	public function beforeResolveField( mixed $source, mixed $args, mixed $context, mixed $info ): void {
		unset( $context );
		if ( $this->context->adminSide() ) {
			return;
		}
		$root  = self::rootKey( $info );
		$depth = self::pathDepth( $info );
		$asked = null;
		if ( is_array( $args ) ) {
			$asked = $args['language'] ?? ( is_array( $args['where'] ?? null ) ? ( $args['where']['language'] ?? null ) : null );
		}
		$live = $this->liveCode( $asked );
		if ( null !== $live && '' !== $root && $depth <= 1 ) {
			$this->branch_langs[ $root ] = $live;
		}
		$target = $live ?? ( '' !== $root && isset( $this->branch_langs[ $root ] ) ? $this->branch_langs[ $root ] : $this->request_lang );
		if ( null !== $target ) {
			$this->applyLanguage( $target );
		} else {
			$this->unwind();
			$this->guardLiveContext();
		}
		$this->syncModelLanguage( $source, $this->context->code() );
	}

	/** Map translated slugs in `where: { name / nameIn }` back to source `post_name` and mark absent filter. */
	public function postQueryArgs( mixed $query_args, mixed $source = null, mixed $args = array(), mixed $context = null, mixed $info = null ): mixed {
		unset( $source, $context );
		if ( ! is_array( $query_args ) ) {
			return $query_args;
		}
		$code = $this->branchCode( $args, $info );
		if ( null === $code ) {
			$this->unwind();
			$this->guardLiveContext();
			return $query_args;
		}
		$this->applyLanguage( $code );
		if ( $this->avail->restricts() ) {
			$query_args[ \ZeroLingua\Frontend\ContentPresence::QUERY_VAR ] = $code;
			$this->hookPostsWhere();
		}
		if ( $code === $this->defaultCode() ) {
			return $query_args;
		}
		$slugs = array();
		if ( ! empty( $query_args['name'] ) && is_string( $query_args['name'] ) ) {
			$slugs[] = $query_args['name'];
		}
		if ( ! empty( $query_args['post_name__in'] ) && is_array( $query_args['post_name__in'] ) ) {
			$slugs = array_merge( $slugs, array_map( 'strval', $query_args['post_name__in'] ) );
		}
		if ( array() !== $slugs ) {
			$mapped = $this->sourceSlugs( $code, $slugs, false );
			if ( isset( $query_args['name'] ) ) {
				unset( $query_args['name'] );
			}
			$query_args['post_name__in'] = $mapped;
		}
		return $query_args;
	}

	/** Map translated term slugs in `where: { slug }` back to source term slugs on target languages. */
	public function termQueryArgs( mixed $query_args, mixed $source = null, mixed $args = array(), mixed $context = null, mixed $info = null ): mixed {
		unset( $source, $context );
		if ( ! is_array( $query_args ) ) {
			return $query_args;
		}
		$code = $this->branchCode( $args, $info );
		if ( null === $code ) {
			$this->unwind();
			$this->guardLiveContext();
			return $query_args;
		}
		$this->applyLanguage( $code );
		if ( $code !== $this->defaultCode() && ! empty( $query_args['slug'] ) ) {
			$slugs              = array_map( 'strval', (array) $query_args['slug'] );
			$query_args['slug'] = $this->sourceSlugs( $code, $slugs, true );
		}
		return $query_args;
	}

	/** Apply PostAbsent anti-join for switched GraphQL WP_Query connections when ContentPresence stood down. */
	public function postsWhere( mixed $where, mixed $query ): mixed {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || str_contains( $where, 'zl_absent' ) ) {
			return $where;
		}
		$raw_lang = $query->get( \ZeroLingua\Frontend\ContentPresence::QUERY_VAR );
		$lang     = is_scalar( $raw_lang ) ? (string) $raw_lang : '';
		if ( '' === $lang ) {
			return $where;
		}
		global $wpdb;
		$p  = $wpdb->posts;
		$id = in_array( 'product_variation', (array) $query->get( 'post_type' ), true ) ? "IF( {$p}.post_type = 'product_variation', {$p}.post_parent, {$p}.ID )" : "{$p}.ID";
		return $where . ( new PostAbsent() )->antiJoin( $id, $lang, PostAbsent::POST );
	}

	/** Hide objects absent in the active language and serve translated `slug` fields. */
	public function afterResolveField( mixed $result, mixed $source = null, mixed $args = array(), mixed $context = null, mixed $info = null ): mixed {
		unset( $args, $context );
		if ( ! $this->switched && null === $this->request_lang ) {
			return $result;
		}
		$code  = $this->context->code();
		$field = is_object( $info ) && isset( $info->fieldName ) ? (string) $info->fieldName : '';
		if ( $this->avail->restricts() ) {
			if ( is_object( $result ) && is_callable( array( $result, 'then' ) ) && self::isDeferred( $result ) ) {
				return call_user_func(
					array( $result, 'then' ),
					fn( mixed $resolved ): mixed => $this->filterResolved( $resolved, $code, $field )
				);
			}
			$result = $this->filterResolved( $result, $code, $field );
			if ( null === $result ) {
				return null;
			}
		}
		if ( 'slug' === $field && is_string( $result ) && $code !== $this->defaultCode() ) {
			$parent = self::entityOf( $source );
			if ( null !== $parent ) {
				$path = ( PostAbsent::TERM === $parent[1] ? $this->term_routes : $this->routes )->pathFor( $parent[0], $code );
				if ( null !== $path && '' !== $path ) {
					return basename( $path );
				}
			}
		}
		return $result;
	}

	/** Unwind any active GraphQL language switch when execution finishes. */
	public function finishRequest( mixed $results ): mixed {
		$this->unwind();
		$this->branch_langs = array();
		$this->request_lang = null;
		$this->model_fields = null;
		$this->model_langs  = null;
		return $results;
	}

	/** Prime post absences and routes in one read for GraphQL post connection queries. */
	public function primePosts( mixed $posts ): mixed {
		if ( ( $this->switched || null !== $this->request_lang ) && is_array( $posts ) && array() !== $posts ) {
			$ids = array_map( static fn( $p ): int => (int) ( $p->ID ?? 0 ), $posts );
			$this->avail->prime( PostAbsent::POST, $ids );
			$this->routes->primePosts( $ids );
		}
		return $posts;
	}

	private function applyLanguage( string $code ): void {
		if ( $this->switched ) {
			if ( $this->context->code() === $code ) {
				return;
			}
			$this->context->restore();
			$this->switched = false;
		}
		$this->context->switchTo( $code );
		$this->switched = true;
		if ( ! $this->armed && null !== $this->arm && $code !== $this->defaultCode() ) {
			$this->armed = true;
			( $this->arm )();
		}
	}

	private function unwind(): void {
		if ( $this->switched ) {
			$this->context->restore();
			$this->switched = false;
		}
	}

	private function liveCode( mixed $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$code = Registry::sanitizeCode( $raw );
		return '' !== $code && $this->registry->isLive( $code ) ? $code : null;
	}

	private function queryLangFallback(): ?string {
		$asked = $this->router->languageAsked();
		if ( null !== $asked ) {
			return $asked;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and validated against live languages only.
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $args );
		if ( 'edit' === ( $args['context'] ?? null ) || self::refererIsEditor() ) {
			return null;
		}
		return $this->liveCode( $args['lang'] ?? null );
	}

	private function routedLangFallback(): ?string {
		if ( self::refererIsEditor() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Router::languageOf() validates against registry.
		$code = $this->router->languageOf( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
		return null !== $code && $this->registry->isLive( $code ) ? $code : null;
	}

	private static function refererIsEditor(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and compared only.
		$from = (string) ( $_SERVER['HTTP_REFERER'] ?? '' );
		if ( '' === $from || ! HomeUrl::owns( $from ) ) {
			return false;
		}
		$path = HomeUrl::relativeTo( trim( (string) wp_parse_url( $from, PHP_URL_PATH ), '/' ), HomeUrl::path() );
		parse_str( (string) wp_parse_url( $from, PHP_URL_QUERY ), $args );
		return in_array( 'wp-admin', array_slice( explode( '/', $path ), 0, 2 ), true )
			|| 'magic' === ( $args['etch'] ?? null )
			|| 'run' === ( $args['bricks'] ?? null );
	}

	/**
	 * @param string[] $asked
	 * @return string[]
	 */
	private function sourceSlugs( string $code, array $asked, bool $terms ): array {
		$clean = array_values( array_filter( array_map( static fn( string $s ): string => strtolower( trim( $s, " \t\n\r\0\x0B/" ) ), $asked ), static fn( string $s ): bool => '' !== $s ) );
		if ( array() === $clean ) {
			return $asked;
		}
		$found = ( $terms ? $this->term_routes : $this->routes )->idsBySlug( $code, $clean );
		$slugs = array();
		foreach ( $clean as $slug ) {
			$matched = false;
			foreach ( $found[ $slug ] ?? array() as $id ) {
				if ( $terms ) {
					$term = get_term( $id );
					$src  = $term instanceof \WP_Term ? (string) $term->slug : '';
				} else {
					$post = get_post( $id );
					$src  = $post instanceof \WP_Post && is_post_publicly_viewable( $post ) ? (string) $post->post_name : '';
				}
				if ( '' !== $src ) {
					$slugs[] = $src;
					$matched = true;
				}
			}
			if ( ! $matched ) {
				$slugs[] = $slug;
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	private function branchCode( mixed $args, mixed $info ): ?string {
		$where = is_array( $args ) && is_array( $args['where'] ?? null ) ? $args['where'] : array();
		$root  = self::rootKey( $info );
		return $this->liveCode( $where['language'] ?? null )
			?? ( '' !== $root && isset( $this->branch_langs[ $root ] ) ? $this->branch_langs[ $root ] : null )
			?? $this->request_lang;
	}

	private function guardLiveContext(): void {
		if ( ! $this->context->isDefault() && ! $this->registry->isLive( $this->context->code() ) ) {
			$this->applyLanguage( $this->defaultCode() );
		}
	}

	private function hookPostsWhere(): void {
		if ( ! $this->where_hooked ) {
			$this->where_hooked = true;
			add_filter( 'posts_where', array( $this, 'postsWhere' ), 20, 2 );
		}
	}

	private function filterResolved( mixed $value, string $code, string $field = '' ): mixed {
		$obj = self::entityOf( $value );
		if ( null !== $obj ) {
			return $this->avail->serves( $obj[0], $code, $obj[1] ) ? $value : null;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( 'nodes' === $field ) {
			return $this->filterNodeList( $value, $code );
		}
		if ( 'edges' === $field ) {
			return $this->filterEdgeList( $value, $code );
		}
		if ( isset( $value['nodes'] ) && is_array( $value['nodes'] ) ) {
			$value['nodes'] = $this->filterNodeList( $value['nodes'], $code );
		}
		if ( isset( $value['edges'] ) && is_array( $value['edges'] ) ) {
			$value['edges'] = $this->filterEdgeList( $value['edges'], $code );
		}
		return $value;
	}

	/**
	 * @param array<int|string,mixed> $nodes
	 * @return array<int,mixed>
	 */
	private function filterNodeList( array $nodes, string $code ): array {
		$out = array();
		foreach ( $nodes as $item ) {
			$obj = self::entityOf( $item );
			if ( null === $obj || $this->avail->serves( $obj[0], $code, $obj[1] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * @param array<int|string,mixed> $edges
	 * @return array<int,mixed>
	 */
	private function filterEdgeList( array $edges, string $code ): array {
		$out = array();
		foreach ( $edges as $edge ) {
			$node = is_array( $edge ) ? ( $edge['node'] ?? null ) : ( is_object( $edge ) && isset( $edge->node ) ? $edge->node : null );
			$obj  = self::entityOf( $node );
			if ( null === $obj || $this->avail->serves( $obj[0], $code, $obj[1] ) ) {
				$out[] = $edge;
			}
		}
		return $out;
	}

	/** Reset memoized WPGraphQL Model::$fields closures when the same node resolves under another language. */
	private function syncModelLanguage( mixed $source, string $lang ): void {
		if ( ! is_object( $source ) || ( null === self::entityOf( $source ) && ! is_a( $source, 'WPGraphQL\\Model\\Model' ) ) ) {
			return;
		}
		$prop = self::fieldsPropertyOf( $source );
		if ( null === $prop ) {
			return;
		}
		$fields = $prop->getValue( $source );
		if ( ! is_array( $fields ) ) {
			return;
		}
		if ( null === $this->model_fields ) {
			$this->model_fields = new \WeakMap();
		}
		if ( null === $this->model_langs ) {
			$this->model_langs = new \WeakMap();
		}
		if ( ! $this->model_fields->offsetExists( $source ) ) {
			$this->model_fields->offsetSet( $source, $fields );
			$this->model_langs->offsetSet( $source, $lang );
			return;
		}
		if ( ( $this->model_langs->offsetExists( $source ) ? $this->model_langs->offsetGet( $source ) : '' ) !== $lang ) {
			$prop->setValue( $source, $this->model_fields->offsetGet( $source ) );
			$this->model_langs->offsetSet( $source, $lang );
		}
	}

	private static function fieldsPropertyOf( object $source ): ?\ReflectionProperty {
		$class = $source::class;
		if ( array_key_exists( $class, self::$fields_props ) ) {
			return self::$fields_props[ $class ];
		}
		$ref = new \ReflectionObject( $source );
		while ( false !== $ref ) {
			if ( $ref->hasProperty( 'fields' ) ) {
				return self::$fields_props[ $class ] = $ref->getProperty( 'fields' );
			}
			$ref = $ref->getParentClass();
		}
		return self::$fields_props[ $class ] = null;
	}

	private function defaultCode(): string {
		$code = $this->registry->default()['code'] ?? '';
		return is_scalar( $code ) ? (string) $code : '';
	}

	private static function rootKey( mixed $info ): string {
		if ( is_object( $info ) && isset( $info->path ) && is_array( $info->path ) && isset( $info->path[0] ) ) {
			return (string) $info->path[0];
		}
		return is_object( $info ) && isset( $info->fieldName ) ? (string) $info->fieldName : '';
	}

	private static function pathDepth( mixed $info ): int {
		return is_object( $info ) && isset( $info->path ) && is_array( $info->path ) ? count( $info->path ) : 1;
	}

	/** @return array{0:int,1:string}|null */
	private static function entityOf( mixed $node ): ?array {
		if ( $node instanceof \WP_Post ) {
			return array( (int) $node->ID, PostAbsent::POST );
		}
		if ( $node instanceof \WP_Term ) {
			return array( (int) $node->term_id, PostAbsent::TERM );
		}
		if ( ! is_object( $node ) ) {
			return null;
		}
		$kind = self::modelKind( $node );
		if ( null === $kind ) {
			return null;
		}
		$id = $node->databaseId ?? ( PostAbsent::TERM === $kind ? ( $node->term_id ?? 0 ) : ( $node->ID ?? 0 ) );
		return is_numeric( $id ) && (int) $id > 0 ? array( (int) $id, $kind ) : null;
	}

	private static function modelKind( object $node ): ?string {
		if ( is_a( $node, 'WPGraphQL\\Model\\Post' ) || is_a( $node, 'WPGraphQL\\Model\\MenuItem' ) ) {
			return PostAbsent::POST;
		}
		return is_a( $node, 'WPGraphQL\\Model\\Term' ) ? PostAbsent::TERM : null;
	}

	private static function isDeferred( object $value ): bool {
		return is_a( $value, 'GraphQL\\Deferred' )
			|| is_a( $value, 'GraphQL\\Executor\\Promise\\Promise' )
			|| is_a( $value, 'GraphQL\\Executor\\Promise\\Adapter\\SyncPromise' );
	}
}

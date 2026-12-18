<?php
/**
 * The monthly meter, and the budget that reads it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;

final class Usage {

	private const STEM = Persisted::AI_USAGE;

	/** The share of the cap at which the panel starts warning. */
	public const WARN_AT = 0.8;

	/** The option row for a month (`Y-m`; today's when omitted), UTC so a month is the same month on every host. */
	public static function key( ?string $month = null ): string {
		return self::STEM . ( $month ?? gmdate( 'Y-m' ) );
	}

	/**
	 * Add one call's units to this month's counter for $provider.
	 *
	 * @param int $in  input tokens (or billed characters for DeepL)
	 * @param int $out output tokens
	 */
	public static function record( string $provider, int $in, int $out ): void {
		if ( $in <= 0 && $out <= 0 ) {
			return; // an answer that reported nothing is not a cost
		}
		$key  = self::key();
		$held = Lock::take( 'zl_ai_usage_', 5, MINUTE_IN_SECONDS );
		wp_cache_delete( $key, 'options' );
		$absent = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $absent ) && isset( $absent[ $key ] ) ) {
			unset( $absent[ $key ] );
			wp_cache_set( 'notoptions', $absent, 'options' );
		}
		$month = get_option( $key );
		$month = is_array( $month ) ? $month : array();
		$row   = is_array( $month[ $provider ] ?? null ) ? $month[ $provider ] : array();
		$month[ $provider ] = array(
			'in'    => (int) ( $row['in'] ?? 0 ) + max( 0, $in ),
			'out'   => (int) ( $row['out'] ?? 0 ) + max( 0, $out ),
			'calls' => (int) ( $row['calls'] ?? 0 ) + 1,
		);
		update_option( $key, $month, false );
		if ( $held ) {
			Lock::release( 'zl_ai_usage_' );
		}
	}


	/**
	 * This month's counters, every provider.
	 *
	 * @return array<string,array{in:int,out:int,calls:int}>
	 */
	public static function month( ?string $month = null ): array {
		$value = get_option( self::key( $month ) );
		$out   = array();
		foreach ( is_array( $value ) ? $value : array() as $provider => $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $provider ] = array( 'in' => (int) ( $row['in'] ?? 0 ), 'out' => (int) ( $row['out'] ?? 0 ), 'calls' => (int) ( $row['calls'] ?? 0 ) );
			}
		}
		return $out;
	}

	/** Units spent this month on $provider: input + output, in that provider's unit. */
	public static function units( string $provider ): int {
		$row = self::month()[ $provider ] ?? array( 'in' => 0, 'out' => 0 );
		return $row['in'] + $row['out'];
	}

	/**
	 * The budget as a surface reads it: spent, cap, warn (WARN_AT) and over (engine stopped). `euros` only with a
	 * price factor, else null (never a zero that reads «free»).
	 *
	 * @return array{provider:string,unit:string,used:int,in:int,out:int,calls:int,cap:int,pct:int,warn:bool,over:bool,price:float,euros:?float}
	 */
	public static function state( AiSettings $settings, ?string $provider = null ): array {
		$provider = $provider ?? $settings->provider();
		$row      = self::month()[ $provider ] ?? array( 'in' => 0, 'out' => 0, 'calls' => 0 );
		$used     = $row['in'] + $row['out'];
		$cap      = $settings->budgetCap( $provider );
		$price    = $settings->budgetPrice( $provider );
		$pct      = $cap > 0 ? (int) floor( 100 * $used / $cap ) : 0;
		return array(
			'provider' => $provider,
			'unit'     => $settings->budgetUnit( $provider ),
			'used'     => $used,
			'in'       => $row['in'],
			'out'      => $row['out'],
			'calls'    => $row['calls'],
			'cap'      => $cap,
			'pct'      => $pct,
			'warn'     => $cap > 0 && $used >= (int) ceil( $cap * self::WARN_AT ),
			'over'     => $cap > 0 && $used >= $cap,
			'price'    => $price,
			'euros'    => $price > 0 ? round( $used * $price / 1000000, 2 ) : null,
		);
	}

	/** @return array{provider:string,unit:string,used:int,in:int,out:int,calls:int,cap:int,pct:int,warn:bool,over:bool,price:float,euros:?float}|array{over:bool} */
	public static function visible( AiSettings $settings ): array {
		$state = self::state( $settings );
		return current_user_can( 'manage_options' ) ? $state : array( 'over' => $state['over'] );
	}

	/** WHAT THE MONTH STILL ALLOWS the configured provider, in its unit: `null` when there is no cap, 0 when it is spent. */
	public static function headroom( AiSettings $settings ): ?int {
		$state = self::state( $settings );
		return $state['cap'] > 0 ? max( 0, $state['cap'] - $state['used'] ) : null;
	}

	/**
	 * The first second of next month, UTC — when a spent cap has room again by
	 * itself (the counter resets by naming, see key()). The queue re-arms for it.
	 */
	public static function nextMonth( ?int $now = null ): int {
		$now = $now ?? time();
		return (int) gmmktime( 0, 0, 0, (int) gmdate( 'n', $now ) + 1, 1, (int) gmdate( 'Y', $now ) );
	}

	/** THE GUARD. The phrase to say when the month's cap is reached, or '' while there is room. */
	public static function refusal( AiSettings $settings ): string {
		$state = self::state( $settings );
		if ( ! $state['over'] ) {
			return '';
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return __( 'budget reached', 'zero-lingua' );
		}
		return sprintf(
			/* translators: 1: units spent this month, 2: the monthly cap, 3: the unit name (tokens / characters), 4: where the cap is, such as «Open console → settings → AI». */
			__( 'Monthly AI budget reached (%1$s of %2$s %3$s) — raise it in %4$s, or wait for next month.', 'zero-lingua' ),
			number_format_i18n( $state['used'] ),
			number_format_i18n( $state['cap'] ),
			$state['unit'],
			\ZeroLingua\Admin\SettingsTabs::path( 'engine' )
		);
	}
}

<?php
/**
 * The one door that writes a text correction (gettext by domain/context/msgid, or a string registered under a
 * group), default language included.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Frontend\TextGate;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TextIndex;
use ZeroLingua\Store\TranslationMemory;

final class TextCorrections {

	public const KIND_GETTEXT = 'gettext';
	public const KIND_GROUP   = 'group';

	/** The group of the site's date and time formats, as WPML names it (Frontend\SiteFormats). */
	public const FORMATS = 'Formats';

	/** The review states a correction is written in. */
	public const REVIEWS = array( TranslationMemory::REVIEW_APPROVED, TranslationMemory::REVIEW_DRAFT );

	/** Every writer's refusal of markup the sanitizer would cut (TranslationWrite::markupKept()). */
	private const UNSAFE = 'Not served as written: the site\'s HTML filter would remove part of it (a script, an on… attribute, a javascript: link, or a tag it does not allow, such as <svg> or <input>), and a correction is never served cut.';

	private bool $sweep_armed = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Hasher $hasher,
		private readonly CachePurge $purge
	) {}

	// ---------------------------------------------------------------- gettext ==

	/**
	 * Correct what $domain prints for $msgid (in gettext context $context, '' for none) in $lang. $text is one
	 * text, or a plural's forms in the language's order (the form for one first). $plural: the plural's msgid, when known.
	 *
	 * @param string|string[] $text
	 */
	public function setGettext( string $domain, string $context, string $msgid, string $lang, string|array $text, string $review = TranslationMemory::REVIEW_APPROVED, string $origin = TranslationMemory::ORIGIN_HUMAN, ?string $plural = null ): ?string {
		if ( '' === $domain ) {
			return 'No text domain given.';
		}
		if ( '' === $msgid ) {
			return 'No text given: the msgid is what the plugin passes to __().';
		}
		$forms = is_array( $text ) ? array_values( $text ) : array( $text );
		foreach ( $forms as $form ) {
			if ( ! is_string( $form ) || '' === $form ) {
				return 'An empty correction corrects nothing: delete it instead.';
			}
			if ( str_contains( $form, "\0" ) ) {
				return 'A correction cannot contain a NUL byte: it separates the forms of a plural.';
			}
			if ( ! TranslationWrite::markupKept( $form ) ) {
				return self::UNSAFE;
			}
		}
		if ( array() === $forms ) {
			return 'An empty correction corrects nothing: delete it instead.';
		}
		// Other placeholders than the source's make sprintf() throw on the page. Without its plural msgid ('')
		// a plural's forms need only never throw; TextGate checks them again where they are served.
		foreach ( $forms as $form ) {
			if ( ! TextsAi::printfFits( $form, $msgid, $plural ?? ( count( $forms ) > 1 ? '' : null ) ) ) {
				return 'Keep the placeholders of the original text (%s, %d, %1$s…): each one, as many times.';
			}
		}
		$refused = $this->refusedLangOrReview( $lang, $review );
		if ( null !== $refused ) {
			return $refused;
		}
		$hash  = $this->hasher->hash( $msgid );
		$joint = implode( "\0", $forms );
		if ( ! $this->tm->sources()->upsertSource( $hash, $msgid, true, Producer::GETTEXT )
			|| ! $this->tm->writer()->setOwnTranslation( $hash, $lang, TranslationMemory::gettextContext( $domain, $context ), $joint, $origin, $review ) ) {
			return 'The database refused the write.';
		}
		$this->mark( array( self::KIND_GETTEXT, $domain, $context, $msgid ), $lang, TranslationMemory::isApprovedState( $review ) ? 1 : 0 );
		$this->changed( $domain );
		return null;
	}

	/**
	 * What $domain's $msgid is corrected to, per language, in every state.
	 *
	 * @return array<string,array{text:string,origin:string,review:string,locked:bool,updated_at:string}>
	 */
	public function gettext( string $domain, string $context, string $msgid ): array {
		$hash    = $this->hasher->hash( $msgid );
		$context = TranslationMemory::gettextContext( $domain, $context );
		return $this->tm->rows()->ownRows( array( $hash ), array( $context ) )[ $context . '|' . $hash ] ?? array();
	}

	/** Remove $lang's correction. True when a row or a gate entry went. */
	public function deleteGettext( string $domain, string $context, string $msgid, string $lang ): bool {
		$gone = $this->tm->writer()->deleteOwnTranslation( $this->hasher->hash( $msgid ), $lang, TranslationMemory::gettextContext( $domain, $context ) );
		$gone = $this->mark( array( self::KIND_GETTEXT, $domain, $context, $msgid ), $lang, null ) || $gone;
		if ( $gone ) {
			$this->changed( $domain );
		}
		return $gone;
	}

	// ------------------------------------------------------------------ groups ==

	/**
	 * What $source is, registered under $group: a dotted date format («d.m.Y») is no language, and still each language writes its own.
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public static function groupUnit( Extractor $extractor, string $group, string $source ): ?array {
		return $extractor->unit( $source )
			?? ( self::FORMATS === $group && '' !== trim( $source ) ? array( 'skeleton' => $source, 'placeholders' => array(), 'hash' => ( new Hasher() )->hash( $source ) ) : null );
	}

	/** Translate $source, registered under $group, into $lang — the default language included. */
	public function setGroup( string $group, string $source, string $lang, string $text, string $review = TranslationMemory::REVIEW_APPROVED, string $origin = TranslationMemory::ORIGIN_HUMAN ): ?string {
		if ( '' === $group ) {
			return 'No group given: without one, translate the string like any other.';
		}
		$unit = self::groupUnit( $this->extractor, $group, $source );
		if ( null === $unit ) {
			return 'Not language: zero_lingua_text() serves this value as written and never registers it.';
		}
		if ( '' === trim( $text ) ) {
			return 'An empty translation translates nothing: delete it instead.';
		}
		if ( ! TranslationWrite::markupKept( $text ) ) {
			return self::UNSAFE;
		}
		[ $skeleton ] = $this->hasher->skeleton( trim( $text ) );
		if ( ! Hasher::placeholderParity( (string) $unit['skeleton'], $skeleton ) ) {
			return 'The translation must keep the dynamic parts of the source ({…} and shortcodes), no more and no fewer.';
		}
		$refused = $this->refusedLangOrReview( $lang, $review );
		if ( null !== $refused ) {
			return $refused;
		}
		$hash = (string) $unit['hash'];
		if ( ! $this->tm->sources()->upsertSource( $hash, (string) $unit['skeleton'], true, Producer::REGISTERED )
			|| ! $this->tm->writer()->setOwnTranslation( $hash, $lang, TranslationMemory::groupContext( $group ), $skeleton, $origin, $review ) ) {
			return 'The database refused the write.';
		}
		$this->mark( array( self::KIND_GROUP, $group, '', (string) $unit['skeleton'] ), $lang, TranslationMemory::isApprovedState( $review ) ? 1 : 0 );
		$this->changed();
		return null;
	}

	/**
	 * What $source, registered under $group, is translated to, per language.
	 *
	 * @return array<string,array{text:string,origin:string,review:string,locked:bool,updated_at:string}>
	 */
	public function group( string $group, string $source ): array {
		$unit = self::groupUnit( $this->extractor, $group, $source );
		if ( null === $unit || '' === $group ) {
			return array();
		}
		$context = TranslationMemory::groupContext( $group );
		return $this->tm->rows()->ownRows( array( (string) $unit['hash'] ), array( $context ) )[ $context . '|' . $unit['hash'] ] ?? array();
	}

	/** Remove $lang's translation of $source under $group. True when a row or a gate entry went. */
	public function deleteGroup( string $group, string $source, string $lang ): bool {
		$unit = self::groupUnit( $this->extractor, $group, $source );
		if ( null === $unit || '' === $group ) {
			return false;
		}
		$gone = $this->tm->writer()->deleteOwnTranslation( (string) $unit['hash'], $lang, TranslationMemory::groupContext( $group ) );
		$gone = $this->mark( array( self::KIND_GROUP, $group, '', (string) $unit['skeleton'] ), $lang, null ) || $gone;
		if ( $gone ) {
			$this->changed();
		}
		return $gone;
	}

	// -------------------------------------------------------------------- list ==

	/**
	 * Every correction the gate knows, one entry per language, with its stored row — in one query.
	 *
	 * @return list<array{kind:string,scope:string,context:string,source:string,lang:string,text:string,review:string,origin:string,served:bool}>
	 */
	public function all(): array {
		$gate    = TextIndex::full();
		$entries = array();
		foreach ( $gate['gettext'] as $domain => $contexts ) {
			foreach ( $contexts as $ctx => $texts ) {
				foreach ( $texts as $msgid => $langs ) {
					$entries[] = array( self::KIND_GETTEXT, (string) $domain, (string) $ctx, (string) $msgid, $this->hasher->hash( (string) $msgid ), TranslationMemory::gettextContext( (string) $domain, (string) $ctx ), $langs );
				}
			}
		}
		foreach ( $gate['group'] as $group => $texts ) {
			foreach ( $texts as $skeleton => $langs ) {
				$entries[] = array( self::KIND_GROUP, (string) $group, '', (string) $skeleton, $this->hasher->hash( (string) $skeleton ), TranslationMemory::groupContext( (string) $group ), $langs );
			}
		}
		if ( array() === $entries ) {
			return array();
		}
		$rows = $this->tm->rows()->ownRows( array_column( $entries, 4 ), array_column( $entries, 5 ) );
		$out  = array();
		foreach ( $entries as [ $kind, $scope, $ctx, $source, $hash, $context, $langs ] ) {
			foreach ( $langs as $lang => $served ) {
				$row   = $rows[ $context . '|' . $hash ][ (string) $lang ] ?? null;
				$out[] = array(
					'kind'    => $kind,
					'scope'   => $scope,
					'context' => $ctx,
					'source'  => $source,
					'lang'    => (string) $lang,
					'text'    => null === $row ? '' : $row['text'],
					'review'  => null === $row ? 'missing' : $row['review'],
					'origin'  => null === $row ? '' : $row['origin'],
					'served'  => 1 === (int) $served && null !== $row,
				);
			}
		}
		return $out;
	}

	// --------------------------------------------------------------- plumbing ==

	private function refusedLangOrReview( string $lang, string $review ): ?string {
		// The DEFAULT language is a language like any other here: that is the point.
		if ( '' === $lang || ! $this->registry->isEnabled( $lang ) ) {
			return sprintf( 'Unknown or disabled language "%s".', $lang );
		}
		if ( ! in_array( $review, self::REVIEWS, true ) ) {
			return sprintf( 'A correction is written %s, not "%s".', implode( ' or ', self::REVIEWS ), $review );
		}
		return null;
	}

	/**
	 * Put $lang of one gate entry at $served (1 serves, 0 is stored and does not), or take it out (null) and prune
	 * what is left empty. Writes the gate only when it changed. Returns whether it changed.
	 *
	 * @param array{0:string,1:string,2:string,3:string} $entry kind, domain or group, gettext context, msgid or skeleton
	 */
	private function mark( array $entry, string $lang, ?int $served ): bool {
		[ $kind, $scope, $ctx, $key ] = $entry;
		return TextIndex::mark( $kind, $scope, $ctx, $key, $lang, $served );
	}

	/**
	 * A correction changed: the published gate reads the index and the rows again, so a
	 * render later in this request serves the new text, and the page cache is purged once,
	 * when the request ends.
	 */
	private function changed( ?string $domain = null ): void {
		TextGate::published()?->refresh( $domain );
		$this->purge->purgeAll(); // asked: CachePurge purges once, when the request ends
		if ( $this->sweep_armed ) {
			return;
		}
		$this->sweep_armed = true;
		// The compiled files of a domain that lost its last correction (Frontend\TextPack).
		add_action( 'shutdown', array( TextGate::class, 'sweepFiles' ) );
	}
}

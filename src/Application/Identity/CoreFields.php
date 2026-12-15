<?php
/**
 * The data every person has, as fields the permission check can decide.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use UOP\Application\Policy\FieldDefinition;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Name and contact address are stored with the person, not as profile fields. They are personal data all the
 * same: who reads or changes them needs a way to the person and, through a responsibility, a ceiling of at
 * least "personal" (ADR 319).
 */
final class CoreFields {
	/**
	 * Keys of the fields.
	 */
	public const KEYS = array( 'display_name', 'primary_email' );

	/**
	 * The fields as the permission check takes them.
	 *
	 * The person and a delegate see them. Neither changes them: the organization entered them and answers for
	 * them, so somebody with a responsibility does.
	 *
	 * @return array<string, FieldDefinition>
	 */
	public static function definitions(): array {
		$fields = array();
		foreach ( self::KEYS as $key ) {
			$fields[ $key ] = new FieldDefinition( $key, 'personal', true, false, true, false );
		}
		return $fields;
	}
}

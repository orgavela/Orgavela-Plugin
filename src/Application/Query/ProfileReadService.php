<?php
/**
 * Reading the profile of a person, field by field as the reader may see it.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use RuntimeException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\FieldDefinition;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\ProjectionService;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\PageRequest;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\ProfileFieldRepository;
use UOP\Infrastructure\Database\ProfileValueRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** No stored value leaves this class without the projection having decided on its field. */
final class ProfileReadService {
	/**
	 * Largest number of pages of 100 that one profile is read in.
	 */
	private const MAX_PAGES = 100;

	/**
	 * Bind persistence and the projection.
	 *
	 * @param PersonRepository       $people     People of the organization.
	 * @param ProfileFieldRepository $fields     Field definitions.
	 * @param ProfileValueRepository $values     Typed values.
	 * @param ProjectionService      $projection Decides object and fields in one place.
	 */
	public function __construct(
		private PersonRepository $people,
		private ProfileFieldRepository $fields,
		private ProfileValueRepository $values,
		private ProjectionService $projection
	) {}

	/**
	 * Read the profile fields of a person that the acting account may see.
	 *
	 * A field without a value is part of the answer with null; several chosen values are a list.
	 *
	 * @param Actor    $actor Acting account: the person, a delegate or somebody responsible.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Person.
	 * @return array<string, mixed>|null Null for a person who does not exist here, is not active, or whom the account may not see.
	 * @throws RuntimeException When the profile is larger than can be read safely in one answer.
	 */
	public function profile( Actor $actor, OrgScope $scope, PublicId $uuid ): ?array {
		$person = $this->people->find( $scope, $uuid );
		if ( ! $person || 'active' !== $person['status'] || null !== $person['archived_at'] ) {
			return null;
		}
		$object = new PolicyObject( $scope->id, 'person', (int) $person['id'] );
		// Decided once before anything is read; the projection decides again for every field.
		if ( null === $this->projection->project( $actor, 'person.view', $object, $uuid, array(), array() ) ) {
			return null;
		}
		$grouped = array();
		$after   = 0;
		for ( $page = 0; ; ++$page ) {
			$rows = $this->values->for_person_page( $scope, (int) $person['id'], $after );
			if ( $rows && $page >= self::MAX_PAGES ) {
				throw new RuntimeException( 'Profile exceeds the safe value projection limit.' );
			}
			foreach ( $rows as $row ) {
				$grouped[ (int) $row['field_id'] ][ (int) $row['ordinal'] ] = $row;
				$after = (int) $row['id'];
			}
			if ( count( $rows ) < 100 ) {
				break;
			}
		}
		$definitions = array();
		$values      = array();
		$after       = 0;
		for ( $page = 0; ; ++$page ) {
			$rows = $this->fields->page( $scope, new PageRequest( 100, $after ), array( 'status' => 'active' ) );
			if ( $rows && $page >= self::MAX_PAGES ) {
				throw new RuntimeException( 'Profile exceeds the safe field projection limit.' );
			}
			foreach ( $rows as $field ) {
				$after               = (int) $field['id'];
				$key                 = (string) $field['field_key'];
				$definitions[ $key ] = new FieldDefinition( $key, (string) $field['sensitivity'], (bool) $field['subject_view'], (bool) $field['subject_edit'], (bool) $field['delegate_view'], (bool) $field['delegate_edit'] );
				$items               = $grouped[ $after ] ?? array();
				ksort( $items );
				if ( 'multiselect' === $field['data_type'] ) {
					$values[ $key ] = array_values( array_map( static fn ( array $item ): string => (string) $item['value_string'], $items ) );
				} else {
					$values[ $key ] = $items ? self::decode( (string) $field['data_type'], reset( $items ) ) : null;
				}
			}
			if ( count( $rows ) < 100 ) {
				break;
			}
		}
		return $this->projection->project( $actor, 'person.view', $object, $uuid, $definitions, $values );
	}

	/**
	 * Read the one column that holds the value of a row.
	 *
	 * @param string               $type Type of the field.
	 * @param array<string, mixed> $row  Stored row.
	 * @return string|bool|null
	 */
	private static function decode( string $type, array $row ): string|bool|null {
		$slot = match ( $type ) {
			'checkbox' => 'value_boolean',
			'number' => 'value_decimal',
			'date' => 'value_date',
			'textarea' => 'value_text',
			default => 'value_string',
		};
		if ( null === $row[ $slot ] ) {
			return null;
		}
		return 'checkbox' === $type ? 1 === (int) $row[ $slot ] : (string) $row[ $slot ];
	}
}

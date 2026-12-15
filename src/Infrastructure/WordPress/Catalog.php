<?php
/**
 * Prepared profile fields and consent texts an organization can start from.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use UOP\Domain\Conditions\ConditionEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nothing of this is stored until somebody saves it: an entry only fills in a form. A prepared consent text is a
 * starting point in the language of the website, not legal advice; the organization reads and adapts it and
 * publishes it under its own name (ADR 320 no. 6).
 */
final class Catalog {
	/**
	 * Prepared profile fields by key.
	 *
	 * @return array<string, array{type: string, label: string, sensitivity: string, subject: string, delegate: string, purpose: string, options: list<string>}>
	 */
	public static function fields(): array {
		$field = static fn ( string $type, string $label, string $sensitivity, string $subject, string $delegate, string $purpose, array $options = array() ): array => array(
			'type'        => $type,
			'label'       => $label,
			'sensitivity' => $sensitivity,
			'subject'     => $subject,
			'delegate'    => $delegate,
			'purpose'     => $purpose,
			'options'     => $options,
		);
		return array(
			ConditionEngine::BIRTH_DATE_FIELD => $field( 'date', __( 'Date of birth', 'uop-core' ), 'personal', 'view', 'view', __( 'Age rules of events', 'uop-core' ) ),
			'phone'                           => $field( 'phone', __( 'Phone number', 'uop-core' ), 'personal', 'both', 'both', __( 'Reaching the person about an event', 'uop-core' ) ),
			'postal_address'                  => $field( 'textarea', __( 'Postal address', 'uop-core' ), 'personal', 'both', 'both', __( 'Letters and invoices', 'uop-core' ) ),
			'emergency_contact'               => $field( 'textarea', __( 'Emergency contact (name and phone number)', 'uop-core' ), 'personal', 'both', 'both', __( 'Reaching somebody in an emergency during an event', 'uop-core' ) ),
			'allergies'                       => $field( 'textarea', __( 'Allergies and intolerances', 'uop-core' ), 'medical', 'both', 'both', __( 'Care and catering during an event', 'uop-core' ) ),
			'medication'                      => $field( 'textarea', __( 'Medication to be taken', 'uop-core' ), 'medical', 'both', 'both', __( 'Care during an event', 'uop-core' ) ),
			'health_notes'                    => $field( 'textarea', __( 'Illnesses and what carers have to know', 'uop-core' ), 'medical', 'both', 'both', __( 'Care during an event', 'uop-core' ) ),
			'health_insurance'                => $field( 'text', __( 'Health insurance', 'uop-core' ), 'sensitive', 'both', 'both', __( 'Medical treatment during an event', 'uop-core' ) ),
			'diet'                            => $field( 'select', __( 'Diet', 'uop-core' ), 'sensitive', 'both', 'both', __( 'Catering during an event', 'uop-core' ), array( __( 'No restriction', 'uop-core' ), __( 'Vegetarian', 'uop-core' ), __( 'Vegan', 'uop-core' ), __( 'Other, see allergies and intolerances', 'uop-core' ) ) ),
			'swimming'                        => $field( 'radio', __( 'Swimming', 'uop-core' ), 'personal', 'both', 'both', __( 'Supervision at and in the water', 'uop-core' ), array( __( 'Cannot swim', 'uop-core' ), __( 'Can swim', 'uop-core' ), __( 'Swims safely, with a badge', 'uop-core' ) ) ),
			'identity_document'               => $field( 'text', __( 'Number of the identity card or passport', 'uop-core' ), 'sensitive', 'both', 'both', __( 'Travel abroad', 'uop-core' ) ),
			'shirt_size'                      => $field( 'select', __( 'Shirt size', 'uop-core' ), 'personal', 'both', 'both', __( 'Ordering clothing for an event', 'uop-core' ), array( 'XS', 'S', 'M', 'L', 'XL', 'XXL' ) ),
			'internal_note'                   => $field( 'textarea', __( 'Internal note of the organization', 'uop-core' ), 'internal', 'default', 'none', __( 'Notes of the management about working with the person', 'uop-core' ) ),
		);
	}

	/**
	 * Prepared consent texts by key.
	 *
	 * @return array<string, array{title: string, text: string}>
	 */
	public static function consents(): array {
		return array(
			'photos'            => array(
				'title' => __( 'Photos and videos', 'uop-core' ),
				'text'  => implode( "\n\n", array( __( 'I agree that photos and videos showing the participant may be taken during the event and used by the organizer for reports about the event: on the organizer\'s website, in printed publications and in presentations for members.', 'uop-core' ), __( 'I can withdraw this consent at any time for the future. Pictures on a website can be seen and copied worldwide; pictures already printed or copied by others cannot be taken back.', 'uop-core' ) ) ),
			),
			'health_data'       => array(
				'title' => __( 'Use of health details', 'uop-core' ),
				'text'  => implode( "\n\n", array( __( 'I agree that the organizer stores the health details given with this registration (for example allergies, medication and illnesses) and passes them on to the carers of the event, so that the participant can be looked after properly.', 'uop-core' ), __( 'The details are used for the care at events of the organizer and are stored in the participant\'s profile until they are changed or deleted. I can withdraw this consent at any time for the future; taking part may then not be possible.', 'uop-core' ) ) ),
			),
			'medical_treatment' => array(
				'title' => __( 'Medical treatment in an emergency', 'uop-core' ),
				'text'  => implode( "\n\n", array( __( 'If the participant falls ill or has an accident during the event and I cannot be reached in time, the carers may arrange the medical treatment that a doctor considers urgently necessary.', 'uop-core' ), __( 'The carers will inform me as soon as possible.', 'uop-core' ) ) ),
			),
			'swimming'          => array(
				'title' => __( 'Swimming and bathing', 'uop-core' ),
				'text'  => implode( "\n\n", array( __( 'The participant may go swimming and bathing under supervision during the event.', 'uop-core' ), __( 'The carers decide on the spot, going by the swimming ability stated with the registration, where and how the participant may go into the water.', 'uop-core' ) ) ),
			),
			'small_groups'      => array(
				'title' => __( 'Free time in small groups', 'uop-core' ),
				'text'  => implode( "\n\n", array( __( 'The participant may move around during free time in a group of at least three participants without a carer, within the limits and times the carers set.', 'uop-core' ), __( 'I know that the carers cannot supervise the participant directly during this time.', 'uop-core' ) ) ),
			),
		);
	}
}

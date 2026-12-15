<?php
/**
 * REST addresses for the forms of the organization.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use UOP\Application\Form\FormService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\FormReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forms belong to the organization of the website. A form is addressed by its public id.
 *
 * The list and the creation answer 403 to who may not manage forms: that forms exist is no secret. The
 * addresses of one form are hidden: 404 for who may not manage it, as for a form that does not exist.
 */
final class FormRoutes {
	/**
	 * Bind the services.
	 *
	 * @param FormService     $forms   Changes to forms.
	 * @param FormReadService $reading Reading forms.
	 * @param Clock           $clock   Time.
	 */
	public function __construct( private FormService $forms, private FormReadService $reading, private Clock $clock ) {}

	/**
	 * Describe the addresses.
	 *
	 * @return list<Endpoint>
	 */
	public function endpoints(): array {
		$one      = '/forms/(?P<form>' . EventRoutes::UUID . ')';
		$may_all  = fn ( Actor $actor ): bool => $this->may_manage( $actor, null );
		$may_one  = fn ( Actor $actor, array $parts ): bool => $this->may_manage( $actor, (string) $parts['form'] );
		$form     = array(
			'form' => array(
				'type'        => 'string',
				'description' => 'Public id of the form.',
			),
		);
		$draft    = array(
			'type'        => 'object',
			'description' => 'Draft of the form in the format of version 1.',
		);
		$revision = array(
			'type'        => 'integer',
			'description' => 'Revision of the draft as last read.',
			'minimum'     => 0,
		);
		return array(
			new Endpoint(
				'GET',
				'/forms',
				$may_all,
				fn ( Actor $actor, array $parts, array $query ): ?array => $this->page( $actor, $query['after'] ?? null ),
				false,
				array(),
				array(
					'after' => array(
						'type'        => 'string',
						'description' => 'Public id of the last form of the page before.',
						'pattern'     => '^' . EventRoutes::UUID . '$',
					),
				)
			),
			new Endpoint(
				'POST',
				'/forms',
				$may_all,
				fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->create( $actor, $body ),
				false,
				array(),
				array(),
				array(
					'key'     => array(
						'type'        => 'string',
						'description' => 'Key of the form, unique in the organization.',
						'pattern'     => '^[a-z][a-z0-9_]{0,99}$',
						'maxLength'   => 100,
					),
					'title'   => array(
						'type'        => 'string',
						'description' => 'Title of the form.',
						'maxLength'   => 191,
					),
					'context' => array(
						'type'        => 'string',
						'description' => 'What the form is for.',
						'enum'        => array( 'event', 'organization' ),
					),
					'draft'   => $draft,
				),
				array( 'key', 'title', 'context', 'draft' ),
				201
			),
			new Endpoint( 'GET', $one, $may_one, fn ( Actor $actor, array $parts ): ?array => $this->form( $actor, (string) $parts['form'] ), true, $form ),
			new Endpoint(
				'PATCH',
				$one . '/draft',
				$may_one,
				fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->save_draft( $actor, (string) $parts['form'], $body ),
				true,
				$form,
				array(),
				array(
					'revision' => $revision,
					'draft'    => $draft,
				),
				array( 'revision', 'draft' )
			),
			new Endpoint( 'POST', $one . '/publish', $may_one, fn ( Actor $actor, array $parts, array $query, array $body ): ?array => $this->publish( $actor, (string) $parts['form'], $body ), true, $form, array(), array( 'revision' => $revision ), array( 'revision' ) ),
		);
	}

	/**
	 * The organization of the website.
	 *
	 * @return OrgScope|null Null while the website has none.
	 */
	private function home(): ?OrgScope {
		$id = (int) get_option( 'uop_default_organization_id', 0 );
		return $id > 0 ? new OrgScope( $id ) : null;
	}

	/**
	 * Tell whether the account may manage the forms, or one form.
	 *
	 * @param Actor       $actor Account.
	 * @param string|null $form  Public id of a form, or null for the forms as a whole.
	 * @return bool
	 */
	private function may_manage( Actor $actor, ?string $form ): bool {
		$scope = $this->home();
		return null !== $scope && $this->reading->may_manage( $actor, $scope, null === $form ? null : PublicId::from_string( $form ) );
	}

	/**
	 * List one page of the forms.
	 *
	 * @param Actor       $actor Account.
	 * @param string|null $after Public id of the last form of the page before.
	 * @return array<string, mixed>|null
	 */
	private function page( Actor $actor, ?string $after ): ?array {
		$scope = $this->home();
		return $scope ? $this->reading->page( $actor, $scope, null === $after ? null : PublicId::from_string( $after ) ) : null;
	}

	/**
	 * Read one form.
	 *
	 * @param Actor  $actor Account.
	 * @param string $form  Public id of the form.
	 * @return array<string, mixed>|null
	 */
	private function form( Actor $actor, string $form ): ?array {
		$scope = $this->home();
		return $scope ? $this->reading->form( $actor, $scope, PublicId::from_string( $form ) ) : null;
	}

	/**
	 * Create a form with its first draft.
	 *
	 * @param Actor                $actor Account.
	 * @param array<string, mixed> $body  Checked body.
	 * @return array<string, mixed>|null The new form.
	 */
	private function create( Actor $actor, array $body ): ?array {
		$scope = $this->home();
		if ( ! $scope ) {
			return null;
		}
		$form = $this->forms->create( $actor, $scope, (string) $body['key'], (string) $body['title'], (string) $body['context'], (array) $body['draft'], SqlTime::now( $this->clock ), CorrelationId::generate() );
		return $this->reading->form( $actor, $scope, $form );
	}

	/**
	 * Replace the draft of a form.
	 *
	 * @param Actor                $actor Account.
	 * @param string               $form  Public id of the form.
	 * @param array<string, mixed> $body  Checked body.
	 * @return array<string, mixed>|null The form as it is afterwards.
	 */
	private function save_draft( Actor $actor, string $form, array $body ): ?array {
		$scope = $this->home();
		if ( ! $scope ) {
			return null;
		}
		$this->forms->save_draft( $actor, $scope, PublicId::from_string( $form ), (int) $body['revision'], (array) $body['draft'], SqlTime::now( $this->clock ), CorrelationId::generate() );
		return $this->reading->form( $actor, $scope, PublicId::from_string( $form ) );
	}

	/**
	 * Publish the draft of a form as its next version.
	 *
	 * @param Actor                $actor Account.
	 * @param string               $form  Public id of the form.
	 * @param array<string, mixed> $body  Checked body.
	 * @return array<string, mixed>|null The form as it is afterwards.
	 */
	private function publish( Actor $actor, string $form, array $body ): ?array {
		$scope = $this->home();
		if ( ! $scope ) {
			return null;
		}
		$this->forms->publish( $actor, $scope, PublicId::from_string( $form ), (int) $body['revision'], SqlTime::now( $this->clock ), CorrelationId::generate() );
		return $this->reading->form( $actor, $scope, PublicId::from_string( $form ) );
	}
}

<?php
/**
 * The page "Forms" of the administration.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Form\FormService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\ConsentReadService;
use UOP\Application\Query\FormReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Profiles\FieldRules;
use UOP\Infrastructure\Database\DatabaseException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The form editor: a list of forms, one form with its fields, and one field (ADR 321).
 *
 * The page decides nothing. Every step replaces the draft through the service, with the revision the page showed,
 * and what the service refuses changes nothing. The page works without scripts: every step is a signed form, a
 * refused entry comes back with the message at its control, and after a step the address leads to the row it was about.
 */
final class FormScreen {
	/**
	 * Name of the page in the address.
	 */
	public const PAGE = 'uop-forms';

	/**
	 * Name the signature of a form is bound to.
	 */
	public const ACTION = 'uop_form_save';

	/**
	 * What the services say when they refuse, and the notice shown for it.
	 */
	private const REFUSALS = array(
		'Form access denied.'                        => 'denied',
		'Form unavailable.'                          => 'unavailable',
		'Stale form draft revision.'                 => 'stale',
		'The form is too large.'                     => 'too_large',
		'A form without fields cannot be published.' => 'empty',
		'Consent definition has no active immutable version.' => 'consent_gone',
		'A condition reads a profile field that does not exist.' => 'profile_missing',
		'An age rule needs a date of birth that neither the person nor a delegate may change.' => 'birth_date',
		'A comparison does not fit the type of the profile field it reads.' => 'profile_type',
	);

	/**
	 * What the rules for a draft say about one entry: the control the message belongs to, and the message.
	 */
	private const AT = array(
		'Invalid profile field identity.'             => array( 'label', 'label' ),
		'Invalid options for the field type.'         => array( 'options', 'options' ),
		'Choice fields require options.'              => array( 'options', 'options_needed' ),
		'Options must be unique short strings.'       => array( 'options', 'options' ),
		'Consent field requires a stable definition reference.' => array( 'consent', 'consent_needed' ),
		'Invalid canonical UUID v4.'                  => array( 'consent', 'consent_needed' ),
		'Only consent fields may reference consent definitions.' => array( 'consent', 'consent_type' ),
		'Duplicate field key.'                        => array( 'key', 'key_taken' ),
		'Consent definition may appear only once per form version.' => array( 'consent', 'consent_twice' ),
		'Condition references an unknown or consent form field.' => array( 'on', 'on' ),
		'Circular form condition dependency.'         => array( 'on', 'cycle' ),
		'A comparison does not fit the type of the field it reads.' => array( 'operator', 'operator_type' ),
		'Condition value does not fit the operator.'  => array( 'value', 'value' ),
		'Condition value is not a supported literal.' => array( 'value', 'value' ),
	);

	/**
	 * Notices that report a change; every other notice reports that nothing changed.
	 */
	private const DONE = array( 'created', 'added', 'saved', 'moved', 'removed', 'published', 'reset', 'pruned' );

	/**
	 * Fields a form of this page can send.
	 */
	private const FIELDS = array( 'step', 'form', 'revision', 'field', 'title', 'context', 'key', 'label', 'type', 'required', 'options', 'consent', 'mode', 'on', 'operator', 'value', 'age_operator', 'age', 'to' );

	/**
	 * A draft without fields.
	 */
	private const BLANK = array(
		'schema_version' => 1,
		'fields'         => array(),
	);

	/**
	 * Types whose answer is chosen from options.
	 */
	private const CHOICES = array( 'select', 'radio', 'multiselect' );

	/**
	 * The comparisons the page offers for the answer of another field: the operator of the condition, the kind
	 * of value it takes ("none", "one", "list", "yes" or "no"), and the types of field it fits; null fits all.
	 */
	private const COMPARISONS = array(
		'filled'   => array( 'exists', 'none', null ),
		'empty'    => array( 'empty', 'none', null ),
		'is'       => array( 'eq', 'one', array( 'text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio' ) ),
		'is_not'   => array( 'neq', 'one', array( 'text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio' ) ),
		'contains' => array( 'in', 'list', array( 'multiselect' ) ),
		'lacks'    => array( 'not_in', 'list', array( 'multiselect' ) ),
		'lt'       => array( 'lt', 'one', array( 'number' ) ),
		'lte'      => array( 'lte', 'one', array( 'number' ) ),
		'gt'       => array( 'gt', 'one', array( 'number' ) ),
		'gte'      => array( 'gte', 'one', array( 'number' ) ),
		'before'   => array( 'date_before', 'one', array( 'date' ) ),
		'after'    => array( 'date_after', 'one', array( 'date' ) ),
		'ticked'   => array( 'eq', 'yes', array( 'checkbox' ) ),
		'unticked' => array( 'eq', 'no', array( 'checkbox' ) ),
	);

	/**
	 * Outcome of a step that was refused in this request; the page shows it with what was entered.
	 *
	 * @var array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}|null
	 */
	private ?array $outcome = null;

	/**
	 * What the refused form sent.
	 *
	 * @var array<string, string>
	 */
	private array $entered = array();

	/**
	 * The question the address asks for before something is removed: "remove" on the page of a field, "prune"
	 * and "reset" on the page of a form. Nothing when no question is asked.
	 *
	 * @var string
	 */
	private string $ask = '';

	/**
	 * Bind what the page shows and changes.
	 *
	 * @param FormReadService    $reading  Reads forms.
	 * @param FormService        $forms    Creates forms, saves drafts and publishes.
	 * @param ConsentReadService $consents Lists the consent texts a form can ask for.
	 * @param Clock              $clock    Time.
	 */
	public function __construct( private FormReadService $reading, private FormService $forms, private ConsentReadService $consents, private Clock $clock ) {}

	/** Attach the page to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), AdminMenu::AT_FORMS );
	}

	/** Put the page below the menu of the plugin. What an account may do on it is decided when the page is opened. */
	public function add_page(): void {
		$hook = add_submenu_page( AdminMenu::PAGE, __( 'Forms', 'uop-core' ), __( 'Forms', 'uop-core' ), 'uop_manage_forms', self::PAGE, array( $this, 'render' ) );
		// The page receives its own forms before WordPress prints anything: a step that worked leads on, a refused one is shown with what was entered.
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'receive' ) );
		}
	}

	/**
	 * Address of the list, of one form, or of one field of a form.
	 *
	 * @param string $form  Form; nothing for the list.
	 * @param string $field Key of a field; nothing for the form.
	 * @return string
	 */
	public static function url( string $form = '', string $field = '' ): string {
		$query = array( 'page' => self::PAGE );
		if ( '' !== $form ) {
			$query['form'] = $form;
		}
		if ( '' !== $form && '' !== $field ) {
			$query['field'] = $field;
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/** Receive a form of this page, hand the step to the service, and lead on or keep the refusal for the page. */
	public function receive(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$form = isset( $_POST['form'] ) && is_scalar( $_POST['form'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the next line, with the form in the name.
		check_admin_referer( self::ACTION . '_' . $form );
		$input     = array();
		$malformed = false;
		foreach ( self::FIELDS as $name ) {
			$malformed = $malformed || ( isset( $_POST[ $name ] ) && ! is_scalar( $_POST[ $name ] ) );
			// Nothing is taken out of an entry here: the service refuses what is not valid, and a refused entry is not a changed one. Every output is escaped.
			$input[ $name ] = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? FormText::entered( wp_unslash( (string) $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above.
		}
		$outcome = $malformed ? self::outcome( 'invalid' ) : $this->process( get_current_user_id(), $input );
		if ( in_array( $outcome['notice'], self::DONE, true ) || 'unchanged' === $outcome['notice'] ) {
			$more = '' === $outcome['at'] ? array() : array( 'uop_at' => $outcome['at'] );
			wp_safe_redirect( StepNotice::to( self::url( $outcome['form'], $outcome['field'] ), self::PAGE, $outcome['notice'], $more ) . ( '' === $outcome['focus'] ? '' : '#' . $outcome['focus'] ) );
			exit;
		}
		// Nothing changed. The page is printed in this request, with the message and with everything that was entered.
		$this->outcome = $outcome;
		$this->entered = FormText::kept( $input );
	}

	/**
	 * Carry out one step for one account and name the notice to show.
	 *
	 * @param int   $account Account of WordPress that sent the form.
	 * @param array $input   Fields of the form, as text.
	 * @phpstan-param array<string, string> $input
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 *               Name of the notice; the form and the field whose page shows it, nothing for the list and for the
	 *               form; messages by control; where the page leads to after a change; and the field a notice names.
	 */
	public function process( int $account, array $input ): array {
		$actor = new Actor( $account );
		$text  = static fn ( string $name ): string => (string) ( $input[ $name ] ?? '' );
		$home  = (int) get_option( 'uop_default_organization_id', 0 );
		if ( $home < 1 ) {
			return self::outcome( 'unavailable' );
		}
		$scope = new OrgScope( $home );
		$now   = SqlTime::now( $this->clock );
		$step  = $text( 'step' );
		$shown = '';
		$view  = '';
		try {
			if ( 'create' === $step ) {
				return $this->create( $actor, $scope, $text, $now );
			}
			try {
				$uuid = PublicId::from_string( $text( 'form' ) );
			} catch ( InvalidArgumentException ) {
				$uuid = null;
			}
			$form = null === $uuid ? null : $this->reading->form( $actor, $scope, $uuid );
			if ( null === $uuid || null === $form ) {
				return self::outcome( 'unavailable' );
			}
			$shown = $uuid->to_string();
			if ( 1 !== preg_match( '/^[0-9]{1,9}$/D', $text( 'revision' ) ) ) {
				return self::outcome( 'invalid', $shown );
			}
			$revision = (int) $text( 'revision' );
			$fields   = self::usable( $form['draft'] );
			// These steps are sent from the page of the field; a move by one row is sent from the list.
			$view = in_array( $step, array( 'change', 'remove' ), true ) || ( 'move' === $step && ! in_array( $text( 'to' ), array( 'up', 'down' ), true ) ) ? $text( 'field' ) : '';
			if ( $revision !== (int) $form['revision'] ) {
				// An outdated page is told so before anything else, also when the step would have changed nothing.
				return self::outcome( 'stale', $shown, $view );
			}
			if ( 'publish' === $step ) {
				$before = $form['published']['public_id'] ?? '';
				$after  = $this->forms->publish( $actor, $scope, $uuid, $revision, $now, CorrelationId::generate() )->to_string();
				return self::outcome( $after === $before ? 'same_version' : 'published', $shown );
			}
			if ( 'reset' === $step ) {
				// Only for a draft the page cannot show: nobody empties a draft that can be repaired field by field.
				if ( null !== $fields ) {
					return self::outcome( 'invalid', $shown );
				}
				$this->forms->save_draft( $actor, $scope, $uuid, $revision, self::BLANK, $now, CorrelationId::generate() );
				return self::outcome( 'reset', $shown );
			}
			if ( null === $fields ) {
				return self::outcome( 'draft_unusable', $shown );
			}
			if ( 'prune' === $step ) {
				return $this->prune( $actor, $scope, $uuid, $revision, $fields, $now );
			}
			if ( 'add' === $step ) {
				return $this->add( $actor, $scope, $uuid, $form, $revision, $fields, $text, $now );
			}
			if ( ! in_array( $step, array( 'change', 'move', 'remove' ), true ) ) {
				return self::outcome( 'invalid', $shown );
			}
			$position = array_search( $text( 'field' ), array_column( $fields, 'key' ), true );
			if ( ! is_int( $position ) ) {
				return self::outcome( 'field_gone', $shown );
			}
			return $this->alter( $actor, $scope, $uuid, $form, $revision, $fields, $position, $step, $text, $now );
		} catch ( AccessDeniedException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'denied';
		} catch ( ConflictException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'stale';
		} catch ( DatabaseException ) {
			$notice = 'failed';
		} catch ( InvalidArgumentException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'draft_invalid';
		} catch ( RuntimeException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'unavailable';
		}
		// A form that is gone has no page to show the notice on.
		return 'unavailable' === $notice ? self::outcome( 'unavailable' ) : self::outcome( $notice, $shown, $view );
	}

	/**
	 * Put an outcome together.
	 *
	 * @param string $notice Name of the notice.
	 * @param string $form   Form whose page shows it.
	 * @param string $field  Field whose page shows it.
	 * @param array  $errors Messages by control.
	 * @phpstan-param array<string, string> $errors
	 * @param string $focus  Where the page leads to.
	 * @param string $at     Field the notice names.
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 */
	private static function outcome( string $notice, string $form = '', string $field = '', array $errors = array(), string $focus = '', string $at = '' ): array {
		return array(
			'notice' => $notice,
			'form'   => $form,
			'field'  => $field,
			'errors' => $errors,
			'focus'  => $focus,
			'at'     => $at,
		);
	}

	/**
	 * Create a form without fields.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @param callable $text  Gives a field of the form as text.
	 * @phpstan-param callable(string): string $text
	 * @param string   $now   UTC timestamp.
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 * @throws InvalidArgumentException When the service refuses for a reason this page does not know.
	 */
	private function create( Actor $actor, OrgScope $scope, callable $text, string $now ): array {
		$title = $text( 'title' );
		$given = $text( 'key' );
		$key   = '' === $given ? self::key_from( $title, array(), 'form' ) : $given;
		// A key the page made up itself gets a number when the organization has it already; a key somebody chose is theirs to change.
		for ( $attempt = 2; $attempt < 30; ++$attempt ) {
			try {
				return self::outcome( 'created', $this->forms->create( $actor, $scope, $key, $title, $text( 'context' ), self::BLANK, $now, CorrelationId::generate() )->to_string() );
			} catch ( ConflictException ) {
				if ( '' !== $given ) {
					break;
				}
				$key = self::key_from( $title, array(), 'form' ) . '_' . $attempt;
			} catch ( InvalidArgumentException $refusal ) {
				if ( 'Invalid form root properties.' !== $refusal->getMessage() ) {
					throw $refusal;
				}
				if ( ! in_array( $text( 'context' ), array( 'event', 'organization' ), true ) ) {
					return self::outcome( 'invalid' );
				}
				return self::outcome( 'check', '', '', 1 !== preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $key ) ? array( 'key' => 'key' ) : array( 'title' => 'title' ) );
			}
		}
		return self::outcome( 'check', '', '', array( 'key' => '' === $given ? 'form_key_needed' : 'form_key_taken' ) );
	}

	/**
	 * Remove every field the rules mark, when more than one is marked: with two fields that each break a rule,
	 * no step about one of them leaves a draft the service accepts.
	 *
	 * A field whose condition reads a removed field breaks a rule then and goes with it.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $uuid     Form.
	 * @param int      $revision Revision the page showed.
	 * @param array    $fields   Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param string   $now      UTC timestamp.
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 */
	private function prune( Actor $actor, OrgScope $scope, PublicId $uuid, int $revision, array $fields, string $now ): array {
		$shown = $uuid->to_string();
		$plan  = self::pruned( $fields );
		if ( null === $plan ) {
			// One field is repaired or removed on its own page.
			return self::outcome( 'invalid', $shown );
		}
		if ( null !== $plan['form'] ) {
			return self::outcome( self::REFUSALS[ $plan['form'] ] ?? 'draft_invalid', $shown );
		}
		$fields = $plan['left'];
		$this->forms->save_draft( $actor, $scope, $uuid, $revision, self::draft( $fields ), $now, CorrelationId::generate() );
		return self::outcome( 'pruned', $shown, '', array(), 'uop-field-new' );
	}

	/**
	 * Work out what removing the marked fields leaves, when more than one field is marked.
	 *
	 * The marked fields go. What is left is asked again, because a field whose condition reads a removed field
	 * breaks a rule then, and because the rules name one kind of problem at a time: fields that break another
	 * rule are only marked once the first ones are gone. This goes on until no field is marked. The question
	 * before the step names every field found this way (second review of 0.3-G, T-17).
	 *
	 * @param array $fields Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @return array{left: list<array<string, mixed>>, gone: list<array<string, mixed>>, form: ?string}|null
	 *               Fields that stay, fields that go, and the rule the rest still breaks, if any. Null when
	 *               fewer than two fields are marked.
	 */
	private static function pruned( array $fields ): ?array {
		$rules = new FormSchema();
		$found = $rules->problems( self::draft( $fields ) );
		if ( count( $found['fields'] ) < 2 ) {
			return null;
		}
		$gone = array();
		while ( $found['fields'] ) {
			$gone   = array_merge( $gone, array_values( array_intersect_key( $fields, $found['fields'] ) ) );
			$fields = array_values( array_diff_key( $fields, $found['fields'] ) );
			$found  = $rules->problems( self::draft( $fields ) );
		}
		return array(
			'left' => $fields,
			'gone' => $gone,
			'form' => $found['form'],
		);
	}

	/**
	 * Put a draft together.
	 *
	 * @param array $fields Fields.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @return array{schema_version: int, fields: list<array<string, mixed>>}
	 */
	private static function draft( array $fields ): array {
		return array(
			'schema_version' => 1,
			'fields'         => $fields,
		);
	}

	/**
	 * Add a field at the end of the draft.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $uuid     Form.
	 * @param array    $form     Form as read.
	 * @phpstan-param array<string, mixed> $form
	 * @param int      $revision Revision the page showed.
	 * @param array    $fields   Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param callable $text     Gives a field of the form as text.
	 * @phpstan-param callable(string): string $text
	 * @param string   $now      UTC timestamp.
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 */
	private function add( Actor $actor, OrgScope $scope, PublicId $uuid, array $form, int $revision, array $fields, callable $text, string $now ): array {
		$shown = $uuid->to_string();
		if ( count( $fields ) >= FormSchema::MAX_FIELDS ) {
			return self::outcome( 'limit', $shown );
		}
		$type = $text( 'type' );
		if ( ! in_array( $type, FieldRules::types(), true ) ) {
			return self::outcome( 'invalid', $shown );
		}
		$label   = $text( 'label' );
		$consent = $text( 'consent' );
		$choices = 'consent' === $type ? $this->choices( $actor, $scope ) : array();
		if ( 'consent' === $type && ! isset( $choices[ $consent ] ) ) {
			return self::outcome( 'check', $shown, '', array( 'consent' => 'consent_needed' ) );
		}
		if ( '' === $label && 'consent' === $type ) {
			// A consent field without a label of its own is called what the consent text is called.
			$label = $choices[ $consent ];
		}
		$key   = '' === $text( 'key' ) ? self::key_from( $label, array_column( $fields, 'key' ), 'field' ) : $text( 'key' );
		$field = array(
			'key'      => $key,
			'type'     => $type,
			'label'    => $label,
			'required' => '1' === $text( 'required' ),
		);
		$lines = self::lines( $text( 'options' ) );
		if ( $lines ) {
			$field['options'] = $lines;
		}
		if ( '' !== $consent ) {
			$field['consent_definition_public_id'] = $consent;
		}
		$fields[]                = $field;
		list( $notice, $errors ) = $this->store( $actor, $scope, $uuid, $form, $revision, $fields, count( $fields ) - 1, $now );
		return 'stored' === $notice ? self::outcome( 'added', $shown, '', array(), 'uop-field-' . $key, $key ) : self::outcome( $notice, $shown, '', $errors );
	}

	/**
	 * Change one field of the draft with the condition under which it is shown, move it or remove it.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $uuid     Form.
	 * @param array    $form     Form as read.
	 * @phpstan-param array<string, mixed> $form
	 * @param int      $revision Revision the page showed.
	 * @param array    $fields   Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param int      $position Position of the field in the draft, from zero.
	 * @param string   $step     "change", "move" or "remove".
	 * @param callable $text     Gives a field of the form as text.
	 * @phpstan-param callable(string): string $text
	 * @param string   $now      UTC timestamp.
	 * @return array{notice: string, form: string, field: string, errors: array<string, string>, focus: string, at: string}
	 */
	private function alter( Actor $actor, OrgScope $scope, PublicId $uuid, array $form, int $revision, array $fields, int $position, string $step, callable $text, string $now ): array {
		$shown = $uuid->to_string();
		$field = $fields[ $position ];
		$key   = (string) $field['key'];
		$last  = count( $fields ) - 1;
		$done  = self::outcome( 'saved', $shown, $key );
		$own   = $position;
		$view  = $key;
		$found = array();
		$kept  = false;
		if ( 'change' === $step ) {
			$field['label']    = $text( 'label' );
			$field['required'] = '1' === $text( 'required' );
			$lines             = self::lines( $text( 'options' ) );
			if ( $lines ) {
				$field['options'] = $lines;
			} elseif ( array() !== ( $field['options'] ?? null ) ) {
				unset( $field['options'] );
			}
			if ( 'consent' === $field['type'] ) {
				$consent = $text( 'consent' );
				// The consent text the field names stays a choice even when it is archived; publishing says what is missing.
				if ( ( $field['consent_definition_public_id'] ?? null ) !== $consent && ! isset( $this->choices( $actor, $scope )[ $consent ] ) ) {
					$found['consent'] = 'consent_needed';
				} else {
					$field['consent_definition_public_id'] = $consent;
				}
			}
			$kept = 'keep' === $text( 'mode' );
			if ( ! $kept ) {
				list( $condition, $errors ) = self::condition( $text, $fields, $position, (string) $form['context'] );
				if ( isset( $errors['mode'] ) ) {
					return self::outcome( 'invalid', $shown, $key );
				}
				$found += $errors;
				if ( ! $errors && null === $condition ) {
					unset( $field['visible_when'] );
				} elseif ( ! $errors ) {
					$field['visible_when'] = $condition;
				}
			}
			$fields[ $position ] = $field;
		} elseif ( 'move' === $step ) {
			$to     = $text( 'to' );
			$listed = in_array( $to, array( 'up', 'down' ), true );
			if ( ! $listed && ( 1 !== preg_match( '/^[1-9][0-9]{0,2}$/D', $to ) || (int) $to > $last + 1 ) ) {
				return self::outcome( 'check', $shown, $key, array( 'to' => 'to' ) );
			}
			$target = 'up' === $to ? max( 0, $position - 1 ) : ( 'down' === $to ? min( $last, $position + 1 ) : (int) $to - 1 );
			array_splice( $fields, $position, 1 );
			array_splice( $fields, $target, 0, array( $field ) );
			// After a move by one row the same button is next, as long as the field can go further that way.
			$focus = 'uop-field-' . $key;
			if ( $listed && $last > 0 ) {
				$focus = ( 'up' === $to && $target > 0 ) || ( 'down' === $to && $target === $last ) ? 'uop-up-' . $key : 'uop-down-' . $key;
			}
			$done = self::outcome( 'moved', $shown, '', array(), $focus, $key );
			$own  = -1;
			$view = $listed ? '' : $key;
		} else {
			$readers = self::readers( $fields, $key );
			if ( $readers ) {
				return self::outcome( 'referenced', $shown, $key );
			}
			array_splice( $fields, $position, 1 );
			// The page leads to the field that took the place, or to the form for a new field when none did.
			$done = self::outcome( 'removed', $shown, '', array(), isset( $fields[ $position ] ) ? 'uop-field-' . $fields[ $position ]['key'] : 'uop-field-new' );
			$own  = -1;
		}
		list( $notice, $errors ) = $this->store( $actor, $scope, $uuid, $form, $revision, $fields, $own, $now, $found, $kept );
		if ( 'stored' === $notice ) {
			return $done;
		}
		return self::outcome( $notice, $shown, $view, $errors );
	}

	/**
	 * Save a changed draft, or say which control holds what a rule refuses.
	 *
	 * The rules are those of the service, asked here once more only to put the message where the entry is.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $uuid     Form.
	 * @param array    $form     Form as read.
	 * @phpstan-param array<string, mixed> $form
	 * @param int      $revision Revision the page showed.
	 * @param array    $fields   Fields of the changed draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param int      $position Position of the field the step is about, or -1 for a step about the order.
	 * @param string   $now      UTC timestamp.
	 * @param array    $pending  Messages by control the page has already; with one, nothing is saved.
	 * @phpstan-param array<string, string> $pending
	 * @param bool     $kept     Whether the step kept the stored condition of the field as it is.
	 * @return array{0: string, 1: array<string, string>} "stored", or the name of a notice with the messages by control.
	 */
	private function store( Actor $actor, OrgScope $scope, PublicId $uuid, array $form, int $revision, array $fields, int $position, string $now, array $pending = array(), bool $kept = false ): array {
		$draft = self::draft( $fields );
		$found = ( new FormSchema() )->problems( $draft );
		// A draft that breaks a rule is not "stored like this already": the step is answered with what is wrong.
		if ( ! $pending && $draft === $form['draft'] && null === $found['form'] ) {
			return array( 'unchanged', array() );
		}
		$refusal = $found['fields'][ $position ] ?? null;
		if ( null === $refusal && $found['fields'] && ! $pending ) {
			// Another field breaks a rule. The list of fields says which one.
			return array( 'other_field', array() );
		}
		$refusal ??= $found['fields'] ? null : $found['form'];
		if ( null !== $refusal && $position >= 0 ) {
			list( $control, $message ) = self::AT[ $refusal ] ?? array( '', '' );
			$field                     = $fields[ $position ];
			if ( 'label' === $control && 1 !== preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', (string) $field['key'] ) ) {
				list( $control, $message ) = array( 'key', 'key' );
			} elseif ( 'Invalid options for the field type.' === $refusal && ! in_array( $field['type'], self::CHOICES, true ) ) {
				$message = 'options_none';
			} elseif ( $kept && array_key_exists( 'visible_when', $field ) && ( in_array( $control, array( 'on', 'operator', 'value' ), true ) || ( '' === $control && self::broken( $field['visible_when'] ) ) ) ) {
				// The stored condition itself breaks a rule. Its parts are not entries of this form; the choice above them is.
				list( $control, $message ) = array( 'mode', 'condition_broken' );
			}
			if ( '' !== $control ) {
				$pending = array( $control => $message ) + $pending;
				$refusal = null;
			}
		}
		if ( $pending ) {
			return array( 'check', $pending );
		}
		if ( null !== $refusal ) {
			return array( self::REFUSALS[ $refusal ] ?? 'draft_invalid', array() );
		}
		$this->forms->save_draft( $actor, $scope, $uuid, $revision, $draft, $now, CorrelationId::generate() );
		return array( 'stored', array() );
	}

	/**
	 * Read from a form under which condition a field is shown.
	 *
	 * @param callable $text     Gives a field of the form as text.
	 * @phpstan-param callable(string): string $text
	 * @param array    $fields   Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param int      $position Position of the field the condition is for.
	 * @param string   $context  What the form is for.
	 * @return array{0: array<string, mixed>|null, 1: array<string, string>} The condition, null for "always"; and
	 *               the messages by control. A message for "mode" means the form named a choice the page does not offer.
	 */
	private static function condition( callable $text, array $fields, int $position, string $context ): array {
		$mode = $text( 'mode' );
		if ( 'none' === $mode ) {
			return array( null, array() );
		}
		if ( 'age' === $mode && 'event' === $context && in_array( $text( 'age_operator' ), array( 'younger', 'at_least' ), true ) ) {
			if ( 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,2})$/D', $text( 'age' ) ) || (int) $text( 'age' ) > ConditionEngine::MAX_AGE ) {
				return array( null, array( 'age' => 'age' ) );
			}
			return array(
				array(
					'schema_version' => 1,
					'source'         => 'profile',
					'field'          => ConditionEngine::BIRTH_DATE_FIELD,
					'operator'       => 'younger' === $text( 'age_operator' ) ? 'age_lt_at' : 'age_gte_at',
					'value'          => (int) $text( 'age' ),
					'context'        => 'event.start',
				),
				array(),
			);
		}
		if ( 'answer' !== $mode ) {
			return array( null, array( 'mode' => 'mode' ) );
		}
		$target = null;
		foreach ( $fields as $index => $candidate ) {
			if ( $candidate['key'] === $text( 'on' ) && $index !== $position && 'consent' !== $candidate['type'] ) {
				$target = $candidate;
			}
		}
		if ( null === $target ) {
			return array( null, array( 'on' => 'on' ) );
		}
		$comparison = self::COMPARISONS[ $text( 'operator' ) ] ?? null;
		if ( null === $comparison || ( null !== $comparison[2] && ! in_array( $target['type'], $comparison[2], true ) ) ) {
			return array( null, array( 'operator' => 'operator_type' ) );
		}
		$node = array(
			'schema_version' => 1,
			'source'         => 'registration',
			'field'          => (string) $target['key'],
			'operator'       => $comparison[0],
		);
		if ( 'yes' === $comparison[1] || 'no' === $comparison[1] ) {
			$node['value'] = 'yes' === $comparison[1];
		} elseif ( 'none' !== $comparison[1] ) {
			if ( '' === $text( 'value' ) ) {
				return array( null, array( 'value' => 'value_needed' ) );
			}
			list( $value, $error ) = self::typed( $text( 'value' ), $target );
			if ( null !== $error ) {
				return array( null, array( 'value' => $error ) );
			}
			$node['value'] = 'list' === $comparison[1] ? array( $value ) : $value;
		}
		return array( $node, array() );
	}

	/**
	 * Tell whether a stored condition breaks the rules for conditions on its own.
	 *
	 * @param mixed $condition Stored condition.
	 * @return bool
	 */
	private static function broken( mixed $condition ): bool {
		try {
			( new ConditionEngine() )->validate( is_array( $condition ) ? $condition : array() );
		} catch ( InvalidArgumentException ) {
			return true;
		}
		return false;
	}

	/**
	 * Read a value to compare with in the type of the field it is compared with.
	 *
	 * @param string $raw    Value as entered.
	 * @param array  $target Field whose answer is compared.
	 * @phpstan-param array<string, mixed> $target
	 * @return array{0: string|int|float, 1: ?string} The value, and the name of a message when it does not fit.
	 */
	private static function typed( string $raw, array $target ): array {
		if ( 'number' === $target['type'] ) {
			// A decimal comma is what many people type; the stored number has a point.
			$number = str_replace( ',', '.', $raw );
			if ( 1 !== preg_match( '/^-?(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,6})?$/D', $number ) ) {
				return array( $raw, 'value_number' );
			}
			return array( str_contains( $number, '.' ) ? (float) $number : (int) $number, null );
		}
		if ( 'date' === $target['type'] ) {
			$date = $raw;
			if ( 1 === preg_match( '/^([0-9]{1,2})\.([0-9]{1,2})\.([0-9]{4})$/D', $raw, $parts ) ) {
				$date = sprintf( '%04d-%02d-%02d', (int) $parts[3], (int) $parts[2], (int) $parts[1] );
			}
			if ( 1 !== preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				return array( $raw, 'value_date' );
			}
			return array( $date, null );
		}
		if ( in_array( $target['type'], self::CHOICES, true ) && ! in_array( $raw, is_array( $target['options'] ?? null ) ? $target['options'] : array(), true ) ) {
			return array( $raw, 'value_option' );
		}
		return array( $raw, null );
	}

	/**
	 * Read a stored condition as the choices of the page, when it is one the page can offer.
	 *
	 * A condition counts as one of the page only when the page, given these choices again, writes exactly what is
	 * stored. Everything else is kept as it is: a value of another type, a group of one, an age rule where the
	 * page offers none. So saving a field as shown never rewrites its condition.
	 *
	 * @param mixed  $condition Stored condition, or null.
	 * @param array  $fields    Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param int    $position  Position of the field the condition is for.
	 * @param string $context   What the form is for.
	 * @return array{mode: string, on: string, operator: string, value: string, age_operator: string, age: string}
	 *               "mode" is "none", "answer", "age", or "keep" for every other condition.
	 */
	private static function choices_of( mixed $condition, array $fields, int $position, string $context ): array {
		$choices = self::read_choices( $condition, $fields );
		if ( 'answer' !== $choices['mode'] && 'age' !== $choices['mode'] ) {
			return $choices;
		}
		$keep = array( 'mode' => 'keep' ) + self::read_choices( null, $fields );
		foreach ( $choices as $choice ) {
			// What a form field cannot send back as it is, is not a choice of the page: blank space at the ends goes on
			// the way in, and a line of a form holds no line break or tabulator (second review of 0.3-G, T-18).
			if ( FormText::entered( $choice ) !== $choice || 1 === preg_match( '/[\x00-\x1F\x7F]/', $choice ) ) {
				return $keep;
			}
		}
		list( $written, $errors ) = self::condition( static fn ( string $name ): string => $choices[ $name ] ?? '', $fields, $position, $context );
		return ! $errors && $written === $condition ? $choices : $keep;
	}

	/**
	 * Read a stored condition as choices of the page, without asking whether the page would write it like this.
	 *
	 * @param mixed $condition Stored condition, or null.
	 * @param array $fields    Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @return array{mode: string, on: string, operator: string, value: string, age_operator: string, age: string}
	 */
	private static function read_choices( mixed $condition, array $fields ): array {
		$choices = array(
			'mode'         => 'none',
			'on'           => '',
			'operator'     => 'filled',
			'value'        => '',
			'age_operator' => 'at_least',
			'age'          => '',
		);
		if ( null === $condition ) {
			return $choices;
		}
		$choices['mode'] = 'keep';
		if ( ! is_array( $condition ) ) {
			return $choices;
		}
		$node = $condition;
		unset( $node['schema_version'] );
		$operator = $node['operator'] ?? null;
		$value    = $node['value'] ?? null;
		if ( ! is_string( $operator ) || ! is_string( $node['field'] ?? null ) || array_diff( array_keys( $node ), array( 'source', 'field', 'operator', 'value', 'context' ) ) ) {
			return $choices;
		}
		if ( 'profile' === ( $node['source'] ?? null ) ) {
			if ( in_array( $operator, ConditionEngine::AGE_OPS, true ) && ConditionEngine::BIRTH_DATE_FIELD === $node['field'] && is_int( $value ) ) {
				$choices['mode']         = 'age';
				$choices['age_operator'] = 'age_lt_at' === $operator ? 'younger' : 'at_least';
				$choices['age']          = (string) $value;
			}
			return $choices;
		}
		$type = null;
		foreach ( $fields as $candidate ) {
			if ( $candidate['key'] === $node['field'] ) {
				$type = $candidate['type'];
			}
		}
		foreach ( self::COMPARISONS as $name => $comparison ) {
			if ( $comparison[0] !== $operator || ( null !== $comparison[2] && ! in_array( $type, $comparison[2], true ) ) ) {
				continue;
			}
			$fits = match ( $comparison[1] ) {
				'none'  => ! array_key_exists( 'value', $node ),
				'yes'   => true === $value,
				'no'    => false === $value,
				'list'  => is_array( $value ) && 1 === count( $value ) && is_string( $value[0] ?? null ),
				default => is_string( $value ) || is_int( $value ) || is_float( $value ),
			};
			if ( $fits && null !== $type && 'consent' !== $type ) {
				$shown = is_array( $value ) ? $value[0] : $value;
				return array(
					'mode'     => 'answer',
					'on'       => $node['field'],
					'operator' => $name,
					'value'    => is_bool( $shown ) || null === $shown ? '' : (string) $shown,
				) + $choices;
			}
		}
		return $choices;
	}

	/**
	 * List the fields whose condition reads the answer of a field.
	 *
	 * @param array  $fields Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param string $key    Key of the field that is read.
	 * @return list<string> Labels of the fields that read it.
	 */
	private static function readers( array $fields, string $key ): array {
		$engine  = new ConditionEngine();
		$readers = array();
		foreach ( $fields as $field ) {
			foreach ( is_array( $field['visible_when'] ?? null ) ? $engine->references( $field['visible_when'] ) : array() as $reference ) {
				if ( 'registration' === $reference['source'] && $reference['field'] === $key && $field['key'] !== $key ) {
					$readers[ (string) $field['key'] ] = (string) $field['label'];
				}
			}
		}
		return array_values( $readers );
	}

	/**
	 * Read the fields of a stored draft, when the page can show them one by one.
	 *
	 * @param mixed $draft Draft as read.
	 * @return list<array<string, mixed>>|null Null for a draft of another version, with other properties than its
	 *               fields, or without a list of fields that each have a key of their own, a type and a label.
	 */
	private static function usable( mixed $draft ): ?array {
		// A draft of another version, or with something next to its fields, is not rewritten as if it were one of this page.
		if ( ! is_array( $draft ) || 2 !== count( $draft ) || 1 !== ( $draft['schema_version'] ?? null ) || ! is_array( $draft['fields'] ?? null ) || ! array_is_list( $draft['fields'] ) ) {
			return null;
		}
		$keys = array();
		foreach ( $draft['fields'] as $field ) {
			if ( ! is_array( $field ) || ! is_string( $field['key'] ?? null ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $field['key'] )
				|| isset( $keys[ $field['key'] ] ) || ! is_string( $field['type'] ?? null ) || ! is_string( $field['label'] ?? null ) ) {
				return null;
			}
			$keys[ $field['key'] ] = true;
		}
		return $draft['fields'];
	}

	/**
	 * Make a key out of a title or label.
	 *
	 * @param string $text   Title or label.
	 * @param array  $taken  Keys that exist.
	 * @phpstan-param list<string> $taken
	 * @param string $prefix Beginning of a key for a text without a letter to begin with.
	 * @return string
	 */
	private static function key_from( string $text, array $taken, string $prefix ): string {
		$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( $text ) ) ), '_' );
		if ( 1 !== preg_match( '/^[a-z]/', $base ) ) {
			$base = '' === $base ? $prefix : $prefix . '_' . $base;
		}
		$base   = rtrim( substr( $base, 0, 90 ), '_' );
		$key    = $base;
		$number = 2;
		while ( in_array( $key, $taken, true ) ) {
			$key = $base . '_' . $number;
			++$number;
		}
		return $key;
	}

	/**
	 * Read the options of a field, one per line.
	 *
	 * @param string $text What the form sent.
	 * @return list<string>
	 */
	private static function lines( string $text ): array {
		return array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "\n", $text ) ) ), static fn ( string $line ): bool => '' !== $line ) );
	}

	/**
	 * List the consent texts a form of the organization can ask for: active ones with a published version.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @return array<string, string> Public id => title.
	 */
	private function choices( Actor $actor, OrgScope $scope ): array {
		$choices = array();
		foreach ( $this->consents->definitions( $actor, $scope ) ?? array() as $item ) {
			if ( 'active' === $item['status'] && null !== $item['version'] ) {
				$choices[ (string) $item['public_id'] ] = (string) $item['title'];
			}
		}
		return $choices;
	}

	/** Print the page. */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The address only says what to show; every change is a signed form.
		$form   = isset( $_GET['form'] ) && is_scalar( $_GET['form'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['form'] ) ) : '';
		$field  = isset( $_GET['field'] ) && is_scalar( $_GET['field'] ) ? sanitize_key( wp_unslash( (string) $_GET['field'] ) ) : '';
		$notice = StepNotice::shown( self::PAGE );
		$at     = isset( $_GET['uop_at'] ) && is_scalar( $_GET['uop_at'] ) ? sanitize_key( wp_unslash( (string) $_GET['uop_at'] ) ) : '';
		$after  = isset( $_GET['after'] ) && is_scalar( $_GET['after'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['after'] ) ) : '';
		// Set by the button that leads to the question before something is removed. After a refused step the page
		// shows the refusal and no question, whatever the address says.
		$ask       = isset( $_GET['uop_ask'] ) && is_scalar( $_GET['uop_ask'] ) ? sanitize_key( wp_unslash( (string) $_GET['uop_ask'] ) ) : '';
		$this->ask = null === $this->outcome && in_array( $ask, array( 'remove', 'prune', 'reset' ), true ) ? $ask : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $this->outcome ) {
			// A refused step is shown on the page it was sent from, whatever the address says.
			$form   = $this->outcome['form'];
			$field  = $this->outcome['field'];
			$notice = $this->outcome['notice'];
			$at     = '';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Forms', 'uop-core' ) . '</h1>';
		$texts = self::notices();
		if ( isset( $texts[ $notice ] ) && 'moved' !== $notice ) {
			$failed  = ! in_array( $notice, self::DONE, true ) && ! in_array( $notice, array( 'unchanged', 'same_version' ), true );
			$message = esc_html( $texts[ $notice ] );
			$wrong   = self::errors();
			foreach ( $this->outcome['errors'] ?? array() as $control => $error ) {
				// The summary leads to the control: a screen reader announces it, and the link moves there.
				$message .= ' <a href="#uop-form-' . esc_attr( $control ) . '">' . esc_html( $wrong[ $error ] ?? $wrong['entry'] ) . '</a>';
			}
			// Announced by a screen reader when the page has loaded: a refusal at once, everything else when it is the reader's turn.
			wp_admin_notice(
				$message,
				array(
					'type'       => $failed ? 'error' : ( in_array( $notice, self::DONE, true ) ? 'success' : 'info' ),
					'attributes' => array( 'role' => $failed ? 'alert' : 'status' ),
				)
			);
		}
		$home = (int) get_option( 'uop_default_organization_id', 0 );
		if ( $home < 1 ) {
			wp_admin_notice( __( 'The organization of this website is not set up.', 'uop-core' ), array( 'type' => 'error' ) );
			echo '</div>';
			return;
		}
		$actor = new Actor( get_current_user_id() );
		$scope = new OrgScope( $home );
		if ( '' === $form ) {
			$this->render_list( $actor, $scope, $after );
		} else {
			$this->render_form( $actor, $scope, $form, $field, 'moved' === $notice ? $at : '' );
		}
		echo '</div>';
	}

	/**
	 * Print the list of forms and the form that creates one.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @param string   $after Form the page continues after, as the address names it.
	 */
	private function render_list( Actor $actor, OrgScope $scope, string $after ): void {
		try {
			$page = $this->reading->page( $actor, $scope, '' === $after ? null : PublicId::from_string( $after ) );
		} catch ( AccessDeniedException ) {
			echo '<p>' . esc_html__( 'Forms are for accounts that manage the forms of the organization. This account does not.', 'uop-core' ) . '</p>';
			return;
		} catch ( InvalidArgumentException ) {
			echo '<p>' . esc_html__( 'This part of the list is not available.', 'uop-core' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to the beginning of the list', 'uop-core' ) . '</a></p>';
			return;
		}
		echo '<p>' . esc_html__( 'A form is what somebody fills in to register. You create it here, add its fields and publish it. A published version never changes: publishing again adds the next version.', 'uop-core' ) . '</p>';
		$contexts = self::contexts();
		if ( ! $page['items'] ) {
			echo '<p>' . esc_html__( 'There is no form yet.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Forms of the organization', 'uop-core' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Title', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Key', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Used for', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'State', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $page['items'] as $item ) {
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( $item['public_id'] ) ) . '">' . esc_html( FormText::literal( $item['title'] ) ) . ' <span class="screen-reader-text">(' . esc_html( $item['key'] ) . ')</span></a></th>';
				echo '<td><code>' . esc_html( $item['key'] ) . '</code></td>';
				echo '<td>' . esc_html( $contexts[ $item['context'] ] ?? $item['context'] ) . '</td>';
				echo '<td>' . esc_html( 'published' === $item['status'] ? __( 'Published', 'uop-core' ) : __( 'Draft, not published yet', 'uop-core' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( null !== $page['next_cursor'] ) {
			echo '<p><a href="' . esc_url( add_query_arg( 'after', $page['next_cursor'], self::url() ) ) . '">' . esc_html__( 'Next forms', 'uop-core' ) . '</a></p>';
		}
		echo '<h2 id="uop-form-new">' . esc_html__( 'Create a form', 'uop-core' ) . '</h2>';
		$this->open_form( '', '', 'create', 0 );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr' . ( $this->wrong( 'title' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-title">' . esc_html__( 'Title', 'uop-core' ) . '</label></th><td><input type="text" id="uop-form-title" name="title" value="' . esc_attr( FormText::literal( $this->kept( 'create', 'title', '' ) ) ) . '" maxlength="191" required class="regular-text' . ( $this->wrong( 'title' ) ? ' form-required' : '' ) . '"' . ( $this->wrong( 'title' ) ? ' aria-invalid="true" aria-describedby="uop-form-title-error"' : '' ) . ( $this->first( 'title' ) ? ' autofocus' : '' ) . '>';
		$this->complain( 'title' );
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="uop-form-context">' . esc_html__( 'Used for', 'uop-core' ) . '</label></th><td><select id="uop-form-context" name="context" aria-describedby="uop-form-context-help">';
		foreach ( $contexts as $context => $name ) {
			echo '<option value="' . esc_attr( $context ) . '"' . selected( $context, $this->kept( 'create', 'context', 'event' ), false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description" id="uop-form-context-help">' . esc_html__( 'A form for events can show a field depending on the age at the start of the event. What a form is used for cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr' . ( $this->wrong( 'key' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-key">' . esc_html__( 'Key (optional)', 'uop-core' ) . '</label></th><td><input type="text" id="uop-form-key" name="key" value="' . esc_attr( FormText::literal( $this->kept( 'create', 'key', '' ) ) ) . '" maxlength="100" pattern="[a-z][a-z0-9_]*" title="' . esc_attr__( 'Lower-case letters, digits and underscores, beginning with a letter', 'uop-core' ) . '" class="regular-text code' . ( $this->wrong( 'key' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-key-help' . ( $this->wrong( 'key' ) ? ' uop-form-key-error' : '' ) ) . '"' . ( $this->wrong( 'key' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'key' ) ? ' autofocus' : '' ) . '>';
		$this->complain( 'key' );
		echo '<p class="description" id="uop-form-key-help">' . esc_html__( 'A short name for programs: lower-case letters, digits and underscores, beginning with a letter. Left empty, it is made from the title. The key cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Create the form', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print one form with its fields, or one of its fields.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @param string   $id    Form, as the address names it.
	 * @param string   $key   Key of a field; nothing for the form.
	 * @param string   $moved Key of the field that was moved in the request before; nothing otherwise.
	 */
	private function render_form( Actor $actor, OrgScope $scope, string $id, string $key, string $moved ): void {
		try {
			$form = $this->reading->form( $actor, $scope, PublicId::from_string( $id ) );
		} catch ( InvalidArgumentException ) {
			$form = null;
		}
		if ( null === $form ) {
			echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to all forms', 'uop-core' ) . '</a></p><p>' . esc_html__( 'This form is not available.', 'uop-core' ) . '</p>';
			return;
		}
		$fields   = self::usable( $form['draft'] );
		$position = null === $fields || '' === $key ? false : array_search( $key, array_column( $fields, 'key' ), true );
		if ( null !== $fields && is_int( $position ) ) {
			$this->render_field( $actor, $scope, $form, $fields, $position );
			return;
		}
		$contexts = self::contexts();
		$types    = self::types();
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to all forms', 'uop-core' ) . '</a></p>';
		echo '<h2>' . esc_html( FormText::literal( $form['title'] ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Key', 'uop-core' ) . ': <code>' . esc_html( $form['key'] ) . '</code> · ' . esc_html__( 'Used for', 'uop-core' ) . ': ' . esc_html( $contexts[ $form['context'] ] ?? $form['context'] ) . ' · ' . esc_html__( 'State', 'uop-core' ) . ': ';
		if ( null === $form['published'] ) {
			echo esc_html__( 'Draft, not published yet', 'uop-core' );
		} else {
			/* translators: %d: number of the published version of a form. */
			echo esc_html( sprintf( __( 'Version %d is published', 'uop-core' ), $form['published']['version'] ) );
		}
		echo '</p>';
		if ( null !== $fields && $this->reading->draft_differs( $actor, $scope, PublicId::from_string( $form['public_id'] ) ) ) {
			// Without this line the page looks as if every change were in use at once.
			echo '<p id="uop-form-pending"><strong>' . esc_html__( 'The draft below has changes that are not published yet.', 'uop-core' ) . '</strong> ' . esc_html__( 'Until you publish it, the published version stays in use.', 'uop-core' ) . '</p>';
		}
		if ( null === $fields ) {
			echo '<p>' . esc_html__( 'The stored draft of this form cannot be shown field by field: it is damaged or was written by another program in a form this page does not know. You can start again with an empty draft. A published version stays as it is.', 'uop-core' ) . '</p>';
			if ( 'reset' !== $this->ask ) {
				// The stored draft goes for good: the button leads to the question, and only the answer there empties it (ADR 322 no. 4).
				echo '<p><a class="button" href="' . esc_url( add_query_arg( 'uop_ask', 'reset', self::url( $form['public_id'] ) ) . '#uop-ask' ) . '">' . esc_html__( 'Start again with an empty draft', 'uop-core' ) . '</a></p>';
				return;
			}
			echo '<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">' . esc_html__( 'Replace the stored draft with an empty one?', 'uop-core' ) . '</h3>';
			echo '<p>' . esc_html__( 'The stored draft is lost and cannot be brought back. A published version stays as it is.', 'uop-core' ) . ' ' . esc_html__( 'Nothing has been changed yet.', 'uop-core' ) . '</p>';
			$this->open_form( $form['public_id'], '', 'reset', $form['revision'] );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, start with an empty draft', 'uop-core' ) . '</button> <a class="button" href="' . esc_url( self::url( $form['public_id'] ) ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a></p></form></div>';
			return;
		}
		$count    = count( $fields );
		$problems = ( new FormSchema() )->problems( $form['draft'] );
		if ( '' !== $moved ) {
			$now_at = array_search( $moved, array_column( $fields, 'key' ), true );
			if ( is_int( $now_at ) ) {
				wp_admin_notice(
					/* translators: 1: label of a field, 2: its position in the form, 3: number of fields of the form. */
					esc_html( sprintf( __( 'The field “%1$s” is now at position %2$d of %3$d.', 'uop-core' ), FormText::literal( (string) $fields[ $now_at ]['label'] ), $now_at + 1, $count ) ),
					array(
						'type'       => 'success',
						'attributes' => array( 'role' => 'status' ),
					)
				);
			}
		}
		if ( null !== $problems['form'] ) {
			$marked = count( $problems['fields'] );
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The draft breaks a rule for forms, possibly a rule that is newer than the draft. Until that is put right, it can be neither changed elsewhere nor published.', 'uop-core' ) . ' ';
			if ( 0 === $marked ) {
				echo esc_html__( 'The list cannot say which field it is. Removing a field can put it right.', 'uop-core' );
			} elseif ( 1 === $marked ) {
				echo esc_html__( 'The list of fields marks the field to repair or remove.', 'uop-core' );
			} else {
				echo esc_html__( 'The list of fields marks the fields in question. Where two fields break a rule together, repairing one of them is enough. Where each breaks a rule of its own, no field can be saved while the other is as it is; then remove the marked fields together.', 'uop-core' );
			}
			echo '</p>';
			$plan = $marked > 1 ? self::pruned( $fields ) : null;
			if ( null !== $plan && 'prune' !== $this->ask ) {
				// Never one click away: the button leads to the question, which names every field that goes (ADR 322 no. 4).
				echo '<p><a class="button" href="' . esc_url( add_query_arg( 'uop_ask', 'prune', self::url( $form['public_id'] ) ) . '#uop-ask' ) . '">' . esc_html__( 'Remove all marked fields from the draft', 'uop-core' ) . '</a></p>';
			}
			echo '</div>';
			if ( null !== $plan && 'prune' === $this->ask ) {
				/* translators: %d: number of form fields, two or more. */
				echo '<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">' . esc_html( sprintf( __( 'Remove these %d fields from the draft?', 'uop-core' ), count( $plan['gone'] ) ) ) . '</h3><ul class="ul-disc">';
				foreach ( $plan['gone'] as $leaving ) {
					echo '<li>' . esc_html( FormText::literal( is_string( $leaving['label'] ?? null ) && '' !== $leaving['label'] ? $leaving['label'] : (string) ( $leaving['key'] ?? '' ) ) ) . '</li>';
				}
				echo '</ul><p>' . esc_html__( 'The list names the marked fields and every field that breaks a rule once they are gone, for example because its condition reads one of them. Published versions keep their fields.', 'uop-core' ) . ' ' . esc_html__( 'Nothing has been changed yet.', 'uop-core' ) . '</p>';
				$this->open_form( $form['public_id'], '', 'prune', $form['revision'] );
				echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, remove these fields', 'uop-core' ) . '</button> <a class="button" href="' . esc_url( self::url( $form['public_id'] ) ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a></p></form></div>';
			}
		}
		echo '<h3>' . esc_html__( 'Fields', 'uop-core' ) . '</h3>';
		if ( ! $fields ) {
			echo '<p>' . esc_html__( 'The form has no field yet. Add the first one below.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Fields of the form, in the order in which they are asked', 'uop-core' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Position', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Label', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Key', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Type', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Answer', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Shown', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Move', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $fields as $index => $field ) {
				$name = FormText::literal( (string) $field['label'] );
				echo '<tr id="' . esc_attr( 'uop-field-' . $field['key'] ) . '" tabindex="-1"><td>' . esc_html( (string) ( $index + 1 ) ) . '</td>';
				echo '<th scope="row"><a href="' . esc_url( self::url( $form['public_id'], (string) $field['key'] ) ) . '">' . esc_html( $name ) . ' <span class="screen-reader-text">(' . esc_html( (string) $field['key'] ) . ')</span></a>';
				if ( isset( $problems['fields'][ $index ] ) ) {
					echo '<br><strong>' . esc_html__( 'This field breaks a rule. Open it to repair it.', 'uop-core' ) . '</strong>';
				}
				echo '</th><td><code>' . esc_html( (string) $field['key'] ) . '</code></td>';
				echo '<td>' . esc_html( $types[ $field['type'] ] ?? FormText::literal( (string) $field['type'] ) ) . '</td>';
				echo '<td>' . esc_html( true === ( $field['required'] ?? null ) ? __( 'Required', 'uop-core' ) : __( 'Optional', 'uop-core' ) ) . '</td>';
				echo '<td>' . esc_html( array_key_exists( 'visible_when', $field ) ? __( 'Under a condition', 'uop-core' ) : __( 'Always', 'uop-core' ) ) . '</td><td>';
				if ( $count > 1 ) {
					$this->open_form( $form['public_id'], '', 'move', $form['revision'] );
					echo '<input type="hidden" name="field" value="' . esc_attr( (string) $field['key'] ) . '">';
					if ( $index > 0 ) {
						/* translators: %s: label of a field. */
						echo '<button type="submit" name="to" value="up" id="' . esc_attr( 'uop-up-' . $field['key'] ) . '" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Move “%s” up', 'uop-core' ), $name ) ) . '">' . esc_html__( 'Up', 'uop-core' ) . '</button> ';
					}
					if ( $index < $count - 1 ) {
						/* translators: %s: label of a field. */
						echo '<button type="submit" name="to" value="down" id="' . esc_attr( 'uop-down-' . $field['key'] ) . '" class="button button-small" aria-label="' . esc_attr( sprintf( __( 'Move “%s” down', 'uop-core' ), $name ) ) . '">' . esc_html__( 'Down', 'uop-core' ) . '</button>';
					}
					echo '</form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$this->render_add( $actor, $scope, $form, $count );
		echo '<h3 id="uop-form-publish">' . esc_html__( 'Publish', 'uop-core' ) . '</h3>';
		echo '<p>' . esc_html__( 'Publishing stores the draft as the next version of the form. A registration uses the version that is published when it begins; older versions stay as they were. Every consent field is bound to the wording its consent text has at this moment.', 'uop-core' ) . '</p>';
		if ( ! $fields ) {
			echo '<p>' . esc_html__( 'A form without fields cannot be published.', 'uop-core' ) . '</p>';
			return;
		}
		$this->open_form( $form['public_id'], '', 'publish', $form['revision'] );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Publish the draft', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print the form that adds a field.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @param array    $form  Form as read.
	 * @phpstan-param array<string, mixed> $form
	 * @param int      $count Number of fields the draft has.
	 */
	private function render_add( Actor $actor, OrgScope $scope, array $form, int $count ): void {
		echo '<h3 id="uop-field-new" tabindex="-1">' . esc_html__( 'Add a field', 'uop-core' ) . '</h3>';
		/* translators: 1: number of fields a form has, 2: highest number of fields of a form. */
		echo '<p>' . esc_html( sprintf( __( 'The form has %1$d of at most %2$d fields.', 'uop-core' ), $count, FormSchema::MAX_FIELDS ) ) . '</p>';
		if ( $count >= FormSchema::MAX_FIELDS ) {
			return;
		}
		$choices = $this->choices( $actor, $scope );
		$this->open_form( $form['public_id'], '', 'add', $form['revision'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->label_row( 'add', '', false );
		echo '<tr><th scope="row"><label for="uop-form-type">' . esc_html__( 'Type', 'uop-core' ) . '</label></th><td><select id="uop-form-type" name="type" aria-describedby="uop-form-type-help">';
		foreach ( self::types() as $type => $name ) {
			echo '<option value="' . esc_attr( $type ) . '"' . selected( $type, $this->kept( 'add', 'type', 'text' ), false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description" id="uop-form-type-help">' . esc_html__( 'The type cannot be changed later. To change it, remove the field and add it again.', 'uop-core' ) . '</p></td></tr>';
		$this->required_row( 'add', false );
		$this->options_row( 'add', array(), true );
		$this->consent_row( $actor, $scope, 'add', '', $choices, true );
		echo '<tr' . ( $this->wrong( 'key' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-key">' . esc_html__( 'Key (optional)', 'uop-core' ) . '</label></th><td><input type="text" id="uop-form-key" name="key" value="' . esc_attr( FormText::literal( $this->kept( 'add', 'key', '' ) ) ) . '" maxlength="100" pattern="[a-z][a-z0-9_]*" title="' . esc_attr__( 'Lower-case letters, digits and underscores, beginning with a letter', 'uop-core' ) . '" class="regular-text code' . ( $this->wrong( 'key' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-key-help' . ( $this->wrong( 'key' ) ? ' uop-form-key-error' : '' ) ) . '"' . ( $this->wrong( 'key' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'key' ) ? ' autofocus' : '' ) . '>';
		$this->complain( 'key' );
		echo '<p class="description" id="uop-form-key-help">' . esc_html__( 'The name under which the answer is stored: lower-case letters, digits and underscores, beginning with a letter. Left empty, it is made from the label. The key cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Add the field', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print one field with the form that changes it and its condition, and the forms that move and remove it.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param array    $form     Form as read.
	 * @phpstan-param array<string, mixed> $form
	 * @param array    $fields   Fields of the draft.
	 * @phpstan-param list<array<string, mixed>> $fields
	 * @param int      $position Position of the field, from zero.
	 */
	private function render_field( Actor $actor, OrgScope $scope, array $form, array $fields, int $position ): void {
		$field    = $fields[ $position ];
		$key      = (string) $field['key'];
		$count    = count( $fields );
		$types    = self::types();
		$problems = ( new FormSchema() )->problems( $form['draft'] );
		$labels   = array();
		foreach ( $fields as $other ) {
			$labels[ (string) $other['key'] ] = (string) $other['label'];
		}
		echo '<p><a href="' . esc_url( self::url( $form['public_id'] ) . '#uop-field-' . $key ) . '">';
		/* translators: %s: title of a form. */
		echo esc_html( sprintf( __( 'Back to the form “%s”', 'uop-core' ), FormText::literal( (string) $form['title'] ) ) ) . '</a></p>';
		echo '<h2>' . esc_html( FormText::literal( (string) $field['label'] ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Key', 'uop-core' ) . ': <code>' . esc_html( $key ) . '</code> · ' . esc_html__( 'Type', 'uop-core' ) . ': ' . esc_html( $types[ $field['type'] ] ?? FormText::literal( (string) $field['type'] ) ) . ' · ';
		/* translators: 1: position of a field in the form, 2: number of fields of the form. */
		echo esc_html( sprintf( __( 'Position %1$d of %2$d', 'uop-core' ), $position + 1, $count ) ) . '</p>';
		if ( isset( $problems['fields'][ $position ] ) ) {
			$known = self::AT[ $problems['fields'][ $position ] ] ?? null;
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This field breaks a rule for forms:', 'uop-core' ) . ' ' . esc_html( null === $known ? __( 'It holds something this page cannot change. Remove the field and add it again.', 'uop-core' ) : self::errors()[ $known[1] ] ) . '</p></div>';
		}
		$this->open_form( $form['public_id'], $key, 'change', $form['revision'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->label_row( 'change', (string) $field['label'], true );
		$this->required_row( 'change', true === ( $field['required'] ?? null ) );
		$options = is_array( $field['options'] ?? null ) ? array_values( array_filter( $field['options'], 'is_string' ) ) : array();
		if ( in_array( $field['type'], self::CHOICES, true ) || $options || $this->wrong( 'options' ) ) {
			$this->options_row( 'change', $options, false );
		}
		if ( 'consent' === $field['type'] ) {
			$this->consent_row( $actor, $scope, 'change', is_string( $field['consent_definition_public_id'] ?? null ) ? $field['consent_definition_public_id'] : '', $this->choices( $actor, $scope ), false );
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'When the field is shown', 'uop-core' ) . '</h3>';
		$stored  = $field['visible_when'] ?? null;
		$choices = self::choices_of( $stored, $fields, $position, (string) $form['context'] );
		if ( null === $stored ) {
			echo '<p>' . esc_html__( 'The field is always shown.', 'uop-core' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'The field is shown only when this applies:', 'uop-core' ) . '</p><ul class="ul-disc">';
			$this->describe( $stored, $labels );
			echo '</ul>';
		}
		$mode = $this->kept( 'change', 'mode', $choices['mode'] );
		echo '<fieldset id="uop-form-mode" tabindex="-1"' . ( $this->wrong( 'mode' ) ? ' aria-describedby="uop-form-mode-error"' : '' ) . '><legend class="screen-reader-text">' . esc_html__( 'When the field is shown', 'uop-core' ) . '</legend>';
		$this->complain( 'mode' );
		if ( 'keep' === $choices['mode'] ) {
			echo '<p><label><input type="radio" name="mode" value="keep"' . checked( 'keep', $mode, false ) . ( $this->first( 'mode' ) ? ' autofocus' : '' ) . '> ' . esc_html__( 'Keep this condition', 'uop-core' ) . '</label></p>';
			echo '<p class="description">' . esc_html__( 'This condition is none of the choices below, for example because it has several parts, reads the profile or was written by another program. The page shows it in words and keeps it. Choosing one of the following replaces it as a whole.', 'uop-core' ) . '</p>';
		}
		echo '<p><label><input type="radio" name="mode" value="none"' . checked( 'none', $mode, false ) . '> ' . esc_html__( 'Always', 'uop-core' ) . '</label></p>';
		$others = array_filter( $fields, static fn ( array $other ): bool => $other['key'] !== $key && 'consent' !== $other['type'] );
		if ( $others ) {
			echo '<p><label><input type="radio" name="mode" value="answer"' . checked( 'answer', $mode, false ) . '> ' . esc_html__( 'Only depending on the answer to another field of this form', 'uop-core' ) . '</label></p>';
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr' . ( $this->wrong( 'on' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-on">' . esc_html__( 'Field', 'uop-core' ) . '</label></th><td><select id="uop-form-on" name="on"' . ( $this->wrong( 'on' ) ? ' class="form-required" aria-invalid="true" aria-describedby="uop-form-on-error"' : '' ) . ( $this->first( 'on' ) ? ' autofocus' : '' ) . '>';
			$on = $this->kept( 'change', 'on', $choices['on'] );
			foreach ( $others as $other ) {
				/* translators: 1: label of a field, 2: its type. */
				echo '<option value="' . esc_attr( (string) $other['key'] ) . '"' . selected( (string) $other['key'], $on, false ) . '>' . esc_html( sprintf( __( '%1$s, type: %2$s', 'uop-core' ), FormText::literal( (string) $other['label'] ), $types[ $other['type'] ] ?? FormText::literal( (string) $other['type'] ) ) ) . '</option>';
			}
			echo '</select>';
			$this->complain( 'on' );
			echo '</td></tr>';
			echo '<tr' . ( $this->wrong( 'operator' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-operator">' . esc_html__( 'Comparison', 'uop-core' ) . '</label></th><td><select id="uop-form-operator" name="operator" aria-describedby="' . esc_attr( 'uop-form-operator-help' . ( $this->wrong( 'operator' ) ? ' uop-form-operator-error' : '' ) ) . '"' . ( $this->wrong( 'operator' ) ? ' class="form-required" aria-invalid="true"' : '' ) . ( $this->first( 'operator' ) ? ' autofocus' : '' ) . '>';
			$operator = $this->kept( 'change', 'operator', $choices['operator'] );
			foreach ( self::comparisons() as $group => $names ) {
				echo '<optgroup label="' . esc_attr( $group ) . '">';
				foreach ( $names as $name => $shown ) {
					echo '<option value="' . esc_attr( $name ) . '"' . selected( $name, $operator, false ) . '>' . esc_html( $shown ) . '</option>';
				}
				echo '</optgroup>';
			}
			echo '</select>';
			$this->complain( 'operator' );
			echo '<p class="description" id="uop-form-operator-help">' . esc_html__( 'Choose a comparison that fits the type of the field. The groups say which type each comparison is for.', 'uop-core' ) . '</p></td></tr>';
			echo '<tr' . ( $this->wrong( 'value' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-value">' . esc_html__( 'Value', 'uop-core' ) . '</label></th><td><input type="text" id="uop-form-value" name="value" value="' . esc_attr( FormText::literal( $this->kept( 'change', 'value', $choices['value'] ) ) ) . '" maxlength="191" class="regular-text' . ( $this->wrong( 'value' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-value-help' . ( $this->wrong( 'value' ) ? ' uop-form-value-error' : '' ) ) . '"' . ( $this->wrong( 'value' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'value' ) ? ' autofocus' : '' ) . '>';
			$this->complain( 'value' );
			echo '<p class="description" id="uop-form-value-help">' . esc_html__( 'What the answer is compared with. For a choice, the option exactly as it is written in the field; for a date, year-month-day such as 2031-07-15. Not needed for “is filled in”, “is empty”, “is ticked” and “is not ticked”.', 'uop-core' ) . '</p></td></tr>';
			echo '</tbody></table>';
		} else {
			echo '<p class="description">' . esc_html__( 'A condition on the answer to another field becomes possible when the form has another field that is not a consent.', 'uop-core' ) . '</p>';
		}
		if ( 'event' === $form['context'] ) {
			echo '<p><label><input type="radio" name="mode" value="age"' . checked( 'age', $mode, false ) . '> ' . esc_html__( 'Only for an age at the start of the event', 'uop-core' ) . '</label></p>';
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="uop-form-age-operator">' . esc_html__( 'The person is', 'uop-core' ) . '</label></th><td><select id="uop-form-age-operator" name="age_operator">';
			$age_operator = $this->kept( 'change', 'age_operator', $choices['age_operator'] );
			echo '<option value="at_least"' . selected( 'at_least', $age_operator, false ) . '>' . esc_html__( 'at least this old', 'uop-core' ) . '</option><option value="younger"' . selected( 'younger', $age_operator, false ) . '>' . esc_html__( 'younger than this', 'uop-core' ) . '</option></select></td></tr>';
			echo '<tr' . ( $this->wrong( 'age' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-age">' . esc_html__( 'Age in years', 'uop-core' ) . '</label></th><td><input type="number" id="uop-form-age" name="age" value="' . esc_attr( $this->kept( 'change', 'age', $choices['age'] ) ) . '" min="0" max="' . esc_attr( (string) ConditionEngine::MAX_AGE ) . '" step="1" class="small-text' . ( $this->wrong( 'age' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-age-help' . ( $this->wrong( 'age' ) ? ' uop-form-age-error' : '' ) ) . '"' . ( $this->wrong( 'age' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'age' ) ? ' autofocus' : '' ) . '>';
			$this->complain( 'age' );
			echo '<p class="description" id="uop-form-age-help">' . esc_html__( 'The age is counted from the date of birth the organization entered in the profile (the profile field “date_of_birth”), on the day the event starts. A date of birth somebody types into this form does not count: use this rule for an age limit, not a comparison of dates.', 'uop-core' ) . '</p></td></tr>';
			echo '</tbody></table>';
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Conditions with several parts and conditions that read other profile fields can be written through the REST interface. The conditions of one form read at most 100 different profile fields.', 'uop-core' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save the field', 'uop-core' ) . '</button></p></form>';

		if ( $count > 1 ) {
			echo '<h3>' . esc_html__( 'Position', 'uop-core' ) . '</h3>';
			$this->open_form( $form['public_id'], $key, 'move', $form['revision'] );
			echo '<p' . ( $this->wrong( 'to' ) ? ' class="form-invalid"' : '' ) . '><label for="uop-form-to">' . esc_html__( 'Move the field to position', 'uop-core' ) . '</label> <select id="uop-form-to" name="to"' . ( $this->wrong( 'to' ) ? ' class="form-required" aria-invalid="true" aria-describedby="uop-form-to-error"' : '' ) . ( $this->first( 'to' ) ? ' autofocus' : '' ) . '>';
			for ( $place = 1; $place <= $count; ++$place ) {
				echo '<option value="' . esc_attr( (string) $place ) . '"' . selected( $place, $position + 1, false ) . '>' . esc_html( (string) $place ) . '</option>';
			}
			echo '</select> <button type="submit" class="button">' . esc_html__( 'Move', 'uop-core' ) . '</button></p>';
			$this->complain( 'to' );
			echo '</form>';
		}

		echo '<h3>' . esc_html__( 'Remove', 'uop-core' ) . '</h3>';
		$readers = self::readers( $fields, $key );
		if ( $readers ) {
			/* translators: %s: labels of fields, separated by commas. */
			echo '<p>' . esc_html( sprintf( __( 'This field cannot be removed: whether these fields are shown depends on its answer: %s. Change their conditions first.', 'uop-core' ), implode( ', ', array_map( static fn ( string $label ): string => sprintf( __( '“%s”', 'uop-core' ), FormText::literal( $label ) ), $readers ) ) ) ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Removing takes the field out of the draft, with its label, its options and its condition. Versions that are published keep it.', 'uop-core' ) . '</p>';
		if ( 'remove' !== $this->ask ) {
			// Removing is never one click away: the button leads to the question, and only the answer there removes (ADR 322 no. 4).
			echo '<p><a class="button" href="' . esc_url( add_query_arg( 'uop_ask', 'remove', self::url( $form['public_id'], $key ) ) . '#uop-ask' ) . '">' . esc_html__( 'Remove the field from the draft', 'uop-core' ) . '</a></p>';
			return;
		}
		/* translators: %s: label of a form field. */
		echo '<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h4 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">' . esc_html( sprintf( __( 'Remove the field “%s” from the draft?', 'uop-core' ), FormText::literal( (string) $field['label'] ) ) ) . '</h4>';
		echo '<p>' . esc_html__( 'Nothing has been changed yet.', 'uop-core' ) . '</p>';
		$this->open_form( $form['public_id'], $key, 'remove', $form['revision'] );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, remove the field', 'uop-core' ) . '</button> <a class="button" href="' . esc_url( self::url( $form['public_id'], $key ) ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a></p></form></div>';
	}

	/**
	 * Print the row for the label of a field.
	 *
	 * @param string $step     Step of the form the row is in.
	 * @param string $stored   Label as stored.
	 * @param bool   $required Whether the browser asks for an entry: a consent field may take the title of its consent text.
	 */
	private function label_row( string $step, string $stored, bool $required ): void {
		echo '<tr' . ( $this->wrong( 'label' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-label">' . esc_html__( 'Label', 'uop-core' ) . '</label></th><td><input type="text" id="uop-form-label" name="label" value="' . esc_attr( FormText::literal( $this->kept( $step, 'label', $stored ) ) ) . '" maxlength="191" class="regular-text' . ( $this->wrong( 'label' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-label-help' . ( $this->wrong( 'label' ) ? ' uop-form-label-error' : '' ) ) . '"' . ( $required ? ' required' : '' ) . ( $this->wrong( 'label' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'label' ) ? ' autofocus' : '' ) . '>';
		$this->complain( 'label' );
		echo '<p class="description" id="uop-form-label-help">' . esc_html( $required ? __( 'The question or name the person sees at the field.', 'uop-core' ) : __( 'The question or name the person sees at the field. A consent field without a label is called what its consent text is called.', 'uop-core' ) ) . '</p></td></tr>';
	}

	/**
	 * Print the row that says whether a field needs an answer.
	 *
	 * @param string $step   Step of the form the row is in.
	 * @param bool   $stored Whether the field needs an answer as stored.
	 */
	private function required_row( string $step, bool $stored ): void {
		$ticked = '1' === $this->kept( $step, 'required', $stored ? '1' : '' );
		echo '<tr><th scope="row">' . esc_html__( 'Answer', 'uop-core' ) . '</th><td><label><input type="checkbox" name="required" value="1"' . checked( $ticked, true, false ) . '> ' . esc_html__( 'The field has to be answered', 'uop-core' ) . '</label></td></tr>';
	}

	/**
	 * Print the row for the options of a choice.
	 *
	 * @param string $step   Step of the form the row is in.
	 * @param array  $stored Options as stored.
	 * @phpstan-param list<string> $stored
	 * @param bool   $fresh  Whether the field is new, so that its type is still open.
	 */
	private function options_row( string $step, array $stored, bool $fresh ): void {
		echo '<tr' . ( $this->wrong( 'options' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-options">' . esc_html__( 'Options', 'uop-core' ) . '</label></th><td><textarea id="uop-form-options" name="options" rows="5" class="regular-text' . ( $this->wrong( 'options' ) ? ' form-required' : '' ) . '" aria-describedby="' . esc_attr( 'uop-form-options-help' . ( $this->wrong( 'options' ) ? ' uop-form-options-error' : '' ) ) . '"' . ( $this->wrong( 'options' ) ? ' aria-invalid="true"' : '' ) . ( $this->first( 'options' ) ? ' autofocus' : '' ) . '>' . esc_textarea( $this->kept( $step, 'options', implode( "\n", $stored ) ) ) . '</textarea>';
		$this->complain( 'options' );
		echo '<p class="description" id="uop-form-options-help">' . esc_html( $fresh ? __( 'Only for the types with a choice: one option per line. Leave empty for every other type.', 'uop-core' ) : __( 'One option per line. A condition of another field that names an option names it as it is written here.', 'uop-core' ) ) . '</p></td></tr>';
	}

	/**
	 * Print the row that chooses the consent text of a consent field.
	 *
	 * @param Actor    $actor   Account.
	 * @param OrgScope $scope   Organization.
	 * @param string   $step    Step of the form the row is in.
	 * @param string   $stored  Consent text the field names; nothing for a new field.
	 * @param array    $choices Consent texts that can be chosen: public id => title.
	 * @phpstan-param array<string, string> $choices
	 * @param bool     $fresh   Whether the field is new, so that its type is still open.
	 */
	private function consent_row( Actor $actor, OrgScope $scope, string $step, string $stored, array $choices, bool $fresh ): void {
		$chosen = $this->kept( $step, 'consent', $stored );
		echo '<tr' . ( $this->wrong( 'consent' ) ? ' class="form-invalid"' : '' ) . '><th scope="row"><label for="uop-form-consent">' . esc_html__( 'Consent text', 'uop-core' ) . '</label></th><td><select id="uop-form-consent" name="consent" aria-describedby="' . esc_attr( 'uop-form-consent-help' . ( $this->wrong( 'consent' ) ? ' uop-form-consent-error' : '' ) ) . '"' . ( $this->wrong( 'consent' ) ? ' class="form-required" aria-invalid="true"' : '' ) . ( $this->first( 'consent' ) ? ' autofocus' : '' ) . '>';
		if ( $fresh ) {
			echo '<option value="">' . esc_html__( 'None: the field is not a consent', 'uop-core' ) . '</option>';
		}
		if ( '' !== $stored && ! isset( $choices[ $stored ] ) ) {
			echo '<option value="' . esc_attr( $stored ) . '"' . selected( $stored, $chosen, false ) . '>' . esc_html__( 'The consent text chosen so far: archived, or without a published version', 'uop-core' ) . '</option>';
		}
		foreach ( $choices as $id => $title ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $id, $chosen, false ) . '>' . esc_html( FormText::literal( $title ) ) . '</option>';
		}
		echo '</select>';
		$this->complain( 'consent' );
		echo '<p class="description" id="uop-form-consent-help">' . esc_html( $fresh ? __( 'Only for the type “Consent”: the consent text the person agrees to. Offered are the active consent texts that have a published version. A form asks for each consent text once.', 'uop-core' ) : __( 'The consent text the person agrees to. Offered are the active consent texts that have a published version. Publishing the form binds the field to the wording the text has then.', 'uop-core' ) );
		if ( ! $choices ) {
			echo ' ' . esc_html__( 'The organization has no such consent text yet.', 'uop-core' );
		}
		if ( $this->consents->may_manage( $actor, $scope ) ) {
			echo ' <a href="' . esc_url( ConsentScreen::url() ) . '">' . esc_html__( 'Manage the consent texts', 'uop-core' ) . '</a>';
		}
		echo '</p></td></tr>';
	}

	/**
	 * Print a condition as list items a person can read, part by part.
	 *
	 * @param mixed $condition Stored condition, with or without its version.
	 * @param array $labels    Labels of the fields of the form by key.
	 * @phpstan-param array<string, string> $labels
	 * @param int   $depth     How deep the part lies.
	 */
	private function describe( mixed $condition, array $labels, int $depth = 0 ): void {
		if ( 0 === $depth ) {
			try {
				( new ConditionEngine() )->validate( is_array( $condition ) ? $condition : array() );
			} catch ( InvalidArgumentException ) {
				echo '<li>' . esc_html__( 'A condition this page cannot read. It breaks a rule for conditions.', 'uop-core' ) . '</li>';
				return;
			}
			unset( $condition['schema_version'] );
		}
		$groups = array(
			'all' => __( 'All of these apply:', 'uop-core' ),
			'any' => __( 'At least one of these applies:', 'uop-core' ),
			'not' => __( 'This does not apply:', 'uop-core' ),
		);
		foreach ( $groups as $group => $heading ) {
			if ( isset( $condition[ $group ] ) ) {
				echo '<li>' . esc_html( $heading ) . '<ul class="ul-disc">';
				foreach ( 'not' === $group ? array( $condition['not'] ) : $condition[ $group ] as $part ) {
					$this->describe( $part, $labels, $depth + 1 );
				}
				echo '</ul></li>';
				return;
			}
		}
		$key = (string) $condition['field'];
		if ( 'profile' === $condition['source'] ) {
			/* translators: %s: key of a profile field. */
			$subject = sprintf( __( 'the profile field “%s”', 'uop-core' ), $key );
		} elseif ( isset( $labels[ $key ] ) ) {
			/* translators: %s: label of a field of the form. */
			$subject = sprintf( __( 'the answer to “%s”', 'uop-core' ), FormText::literal( $labels[ $key ] ) );
		} else {
			/* translators: %s: key of a field. */
			$subject = sprintf( __( 'the answer to the field “%s”, which this form does not have', 'uop-core' ), $key );
		}
		$value = $condition['value'] ?? null;
		$said  = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			/* translators: %s: a value a condition compares with. */
			$said[] = is_bool( $item ) ? ( $item ? __( 'yes', 'uop-core' ) : __( 'no', 'uop-core' ) ) : ( is_string( $item ) ? sprintf( __( '“%s”', 'uop-core' ), FormText::literal( $item ) ) : (string) wp_json_encode( $item ) );
		}
		$said = implode( ', ', $said );
		// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- The comment before the match holds for every sentence in it.
		/* translators: 1: what a condition reads, for example: the answer to “Diet”. 2: the value it is compared with. In the sentences about an age, %d is an age in years. */
		$sentence = match ( $condition['operator'] ) {
			'exists'      => sprintf( __( '%s is filled in', 'uop-core' ), $subject ),
			'empty'       => sprintf( __( '%s is empty', 'uop-core' ), $subject ),
			'eq'          => sprintf( __( '%1$s is %2$s', 'uop-core' ), $subject, $said ),
			'neq'         => sprintf( __( '%1$s is not %2$s', 'uop-core' ), $subject, $said ),
			'in'          => sprintf( __( '%1$s is one of: %2$s', 'uop-core' ), $subject, $said ),
			'not_in'      => sprintf( __( '%1$s is none of: %2$s', 'uop-core' ), $subject, $said ),
			'lt'          => sprintf( __( '%1$s is less than %2$s', 'uop-core' ), $subject, $said ),
			'lte'         => sprintf( __( '%1$s is at most %2$s', 'uop-core' ), $subject, $said ),
			'gt'          => sprintf( __( '%1$s is greater than %2$s', 'uop-core' ), $subject, $said ),
			'gte'         => sprintf( __( '%1$s is at least %2$s', 'uop-core' ), $subject, $said ),
			'date_before' => sprintf( __( '%1$s is before %2$s', 'uop-core' ), $subject, $said ),
			'date_after'  => sprintf( __( '%1$s is after %2$s', 'uop-core' ), $subject, $said ),
			'age_lt_at'   => sprintf( __( 'the person is younger than %d years at the start of the event', 'uop-core' ), (int) $value ),
			default       => sprintf( __( 'the person is at least %d years old at the start of the event', 'uop-core' ), (int) $value ),
		};
		// phpcs:enable WordPress.WP.I18n.MissingTranslatorsComment
		echo '<li>' . esc_html( $sentence ) . '</li>';
	}

	/**
	 * Give what the refused form sent for a control, or what is stored.
	 *
	 * @param string $step   Step of the form the control is in.
	 * @param string $name   Name of the control.
	 * @param string $stored What is stored.
	 * @return string
	 */
	private function kept( string $step, string $name, string $stored ): string {
		return null !== $this->outcome && ( $this->entered['step'] ?? '' ) === $step ? (string) ( $this->entered[ $name ] ?? '' ) : $stored;
	}

	/**
	 * Tell whether the refused step has a message for a control.
	 *
	 * @param string $control Name of the control.
	 * @return bool
	 */
	private function wrong( string $control ): bool {
		return isset( $this->outcome['errors'][ $control ] );
	}

	/**
	 * Tell whether a control is the first one with a message: the page starts there.
	 *
	 * @param string $control Name of the control.
	 * @return bool
	 */
	private function first( string $control ): bool {
		return null !== $this->outcome && array_key_first( $this->outcome['errors'] ) === $control;
	}

	/**
	 * Print the message for a control, connected to it by its id.
	 *
	 * @param string $control Name of the control.
	 */
	private function complain( string $control ): void {
		if ( $this->wrong( $control ) ) {
			$texts = self::errors();
			echo '<p class="description" id="' . esc_attr( 'uop-form-' . $control . '-error' ) . '"><strong>' . esc_html( $texts[ $this->outcome['errors'][ $control ] ] ?? $texts['entry'] ) . '</strong></p>';
		}
	}

	/**
	 * Open a signed form for one step. It is sent to the page it is on.
	 *
	 * @param string $form     Form the step is for; nothing for a new form.
	 * @param string $field    Field whose page the form is on; nothing for the page of the form.
	 * @param string $step     Step the form asks for.
	 * @param int    $revision Revision of the draft the page shows.
	 */
	private function open_form( string $form, string $field, string $step, int $revision ): void {
		echo '<form method="post" action="' . esc_url( self::url( $form, $field ) ) . '">';
		echo '<input type="hidden" name="form" value="' . esc_attr( $form ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '">';
		if ( '' !== $field ) {
			echo '<input type="hidden" name="field" value="' . esc_attr( $field ) . '">';
		}
		// Written here instead of by wp_nonce_field(): the page has several forms, and that function gives every field the same id.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $form ) ) . '">';
	}

	/**
	 * Names of the field types a form field can have.
	 *
	 * @return array<string, string>
	 */
	private static function types(): array {
		return FieldScreen::types() + array( 'consent' => __( 'Consent', 'uop-core' ) );
	}

	/**
	 * Names of what a form is used for.
	 *
	 * @return array<string, string>
	 */
	private static function contexts(): array {
		return array(
			'event'        => __( 'Registration for an event', 'uop-core' ),
			'organization' => __( 'The organization, without an event', 'uop-core' ),
		);
	}

	/**
	 * Names of the comparisons, grouped by the type of field they are for.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function comparisons(): array {
		return array(
			__( 'Every type', 'uop-core' )                => array(
				'filled' => __( 'is filled in', 'uop-core' ),
				'empty'  => __( 'is empty', 'uop-core' ),
			),
			__( 'Text, number, date, choice of one', 'uop-core' ) => array(
				'is'     => __( 'is exactly', 'uop-core' ),
				'is_not' => __( 'is not', 'uop-core' ),
			),
			__( 'Choice of several options', 'uop-core' ) => array(
				'contains' => __( 'contains the option', 'uop-core' ),
				'lacks'    => __( 'does not contain the option', 'uop-core' ),
			),
			__( 'Number', 'uop-core' )                    => array(
				'lt'  => __( 'is less than', 'uop-core' ),
				'lte' => __( 'is at most', 'uop-core' ),
				'gt'  => __( 'is greater than', 'uop-core' ),
				'gte' => __( 'is at least', 'uop-core' ),
			),
			__( 'Date', 'uop-core' )                      => array(
				'before' => __( 'is before', 'uop-core' ),
				'after'  => __( 'is after', 'uop-core' ),
			),
			__( 'Yes or no', 'uop-core' )                 => array(
				'ticked'   => __( 'is ticked', 'uop-core' ),
				'unticked' => __( 'is not ticked', 'uop-core' ),
			),
		);
	}

	/**
	 * Texts of the messages at a control.
	 *
	 * @return array<string, string>
	 */
	private static function errors(): array {
		return array(
			'title'            => __( 'Enter a title: one line of at most 191 characters that shows something.', 'uop-core' ),
			'key'              => __( 'A key has lower-case letters, digits and underscores, begins with a letter and has at most 100 characters.', 'uop-core' ),
			'form_key_taken'   => __( 'The organization already has a form with this key. Choose another key.', 'uop-core' ),
			'form_key_needed'  => __( 'The organization already has many forms with this title, so no free key could be made from it. Enter a key of your own.', 'uop-core' ),
			'key_taken'        => __( 'The form already has a field with this key. Choose another key.', 'uop-core' ),
			'label'            => __( 'Enter a label: one line of at most 191 characters that shows something.', 'uop-core' ),
			'options_needed'   => __( 'This type needs options: one per line.', 'uop-core' ),
			'options_none'     => __( 'Only the types with a choice have options. Empty this entry, or choose a type with a choice.', 'uop-core' ),
			'options'          => __( 'Each option is one line of at most 100 characters that shows something, and is listed only once. A field has at most 100 options.', 'uop-core' ),
			'consent_needed'   => __( 'Choose the consent text this field asks for.', 'uop-core' ),
			'consent_twice'    => __( 'The form already asks for this consent text. A form asks for each consent text once.', 'uop-core' ),
			'consent_type'     => __( 'Only a field of the type “Consent” names a consent text. Choose that type, or “None”.', 'uop-core' ),
			'on'               => __( 'Choose the field whose answer decides.', 'uop-core' ),
			'cycle'            => __( 'The chosen field is itself shown depending on this field. Two fields cannot depend on each other.', 'uop-core' ),
			'operator_type'    => __( 'This comparison does not fit the type of the chosen field. Choose one from the group for its type.', 'uop-core' ),
			'value_needed'     => __( 'Enter the value the answer is compared with.', 'uop-core' ),
			'value_number'     => __( 'Enter a number without a thousands separator, for example 1200 or 12.5.', 'uop-core' ),
			'value_date'       => __( 'Enter a date as year-month-day, for example 2031-07-15, or as day.month.year, for example 15.07.2031.', 'uop-core' ),
			'value_option'     => __( 'The chosen field has no option that is written exactly like this.', 'uop-core' ),
			'value'            => __( 'This value cannot be used in a condition.', 'uop-core' ),
			'age'              => __( 'Enter an age in whole years from 0 to 150.', 'uop-core' ),
			'condition_broken' => __( 'The stored condition breaks a rule for conditions and cannot be kept. Choose “Always” or set a condition here.', 'uop-core' ),
			'to'               => __( 'Choose a position the form has.', 'uop-core' ),
			'entry'            => __( 'Check this entry.', 'uop-core' ),
		);
	}

	/**
	 * Texts of the notices.
	 *
	 * @return array<string, string>
	 */
	private static function notices(): array {
		return array(
			'created'         => __( 'The form was created. Add its fields now.', 'uop-core' ),
			'added'           => __( 'The field was added at the end of the form.', 'uop-core' ),
			'saved'           => __( 'The field was saved.', 'uop-core' ),
			'moved'           => __( 'The field was moved.', 'uop-core' ),
			'removed'         => __( 'The field was removed from the draft.', 'uop-core' ),
			'published'       => __( 'The draft was published as the next version of the form.', 'uop-core' ),
			'reset'           => __( 'The form has an empty draft now.', 'uop-core' ),
			'pruned'          => __( 'The marked fields were removed from the draft.', 'uop-core' ),
			'unchanged'       => __( 'Nothing was changed: the draft is stored like this already.', 'uop-core' ),
			'same_version'    => __( 'Nothing was changed: the published version already has exactly this content.', 'uop-core' ),
			'check'           => __( 'Nothing was saved. What you entered is still in the form:', 'uop-core' ),
			'denied'          => __( 'You are not allowed to change this. Nothing was changed.', 'uop-core' ),
			'unavailable'     => __( 'This form is not available.', 'uop-core' ),
			'field_gone'      => __( 'The form no longer has this field. Nothing was changed.', 'uop-core' ),
			'stale'           => __( 'Somebody else changed the form in the meantime. Nothing was saved. The page shows the form as it is now; what you entered is still in the form, so check it and send it again.', 'uop-core' ),
			'limit'           => __( 'A form has at most 100 fields. Nothing was changed.', 'uop-core' ),
			'too_large'       => __( 'With this change the form would be larger than a form may be. Nothing was changed.', 'uop-core' ),
			'referenced'      => __( 'This field cannot be removed: whether another field is shown depends on its answer. Nothing was changed.', 'uop-core' ),
			'other_field'     => __( 'Nothing was saved: another field of the draft breaks a rule. The list of fields marks it. Repair or remove it first. When several fields are marked, the list offers to remove them together.', 'uop-core' ),
			'draft_invalid'   => __( 'The draft breaks a rule for forms. Nothing was changed.', 'uop-core' ),
			'draft_unusable'  => __( 'The stored draft cannot be changed field by field. Nothing was changed.', 'uop-core' ),
			'empty'           => __( 'A form without fields cannot be published. Nothing was changed.', 'uop-core' ),
			'consent_gone'    => __( 'Not published: a consent field names a consent text that is archived or has no published version. Choose another consent text for the field, or have the text published.', 'uop-core' ),
			'profile_missing' => __( 'Not published: a condition reads a profile field the organization does not have, or has archived. For an age rule that is the profile field “date_of_birth”.', 'uop-core' ),
			'birth_date'      => __( 'Not published: an age rule needs the profile field “date_of_birth” as a date that neither the person nor a representative may change.', 'uop-core' ),
			'profile_type'    => __( 'Not published: a condition compares a profile field in a way that does not fit its type.', 'uop-core' ),
			'invalid'         => __( 'The entry could not be read. Nothing was changed.', 'uop-core' ),
			'failed'          => __( 'Saving failed. Nothing was changed. Try again later.', 'uop-core' ),
		);
	}
}

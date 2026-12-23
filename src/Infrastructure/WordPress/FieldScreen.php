<?php
/**
 * The page "Profile fields" of the administration.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\ProfileFieldReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\DatabaseException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an organization asks about its people: one page for the list, one for a single field (ADR 320).
 *
 * The page decides nothing. Every step goes to the service, and what the service refuses changes nothing.
 * The page works without scripts.
 */
final class FieldScreen {
	/**
	 * Name of the page in the address.
	 */
	public const PAGE = 'uop-profile-fields';

	/**
	 * Name of the form action.
	 */
	public const ACTION = 'uop_profile_field_save';

	/**
	 * What the services say when they refuse, and the notice shown for it.
	 */
	private const REFUSALS = array(
		'Profile definition denied.'                   => 'denied',
		'Profile definition beyond the own protection level.' => 'reach',
		'A profile field with this key exists.'        => 'key_taken',
		'The organization has the highest number of profile fields.' => 'limit',
		'The organization is not active.'              => 'organization',
		'Profile field unavailable.'                   => 'unavailable',
		'Stale profile field.'                         => 'stale',
		'Invalid profile field identity.'              => 'identity',
		'Invalid options for the field type.'          => 'options',
		'Choice fields require options.'               => 'options',
		'Options must be unique short strings.'        => 'options',
		'An option of a profile field is not removed.' => 'option_removed',
		'A consent is not a profile field.'            => 'consent',
		'Unknown sensitivity classification.'          => 'invalid',
		'A field that can be changed can be seen.'     => 'invalid',
		'The date of birth is at least personal.'      => 'birth_level',
		'Opening a field for the own account needs a second manager.' => 'second_manager',
		'The date of birth for age rules is a date that neither the person nor a delegate may change.' => 'birth_date',
		'Invalid privacy metadata.'                    => 'notes',
		'Invalid retention class.'                     => 'retention',
	);

	/**
	 * Notices that report a change; every other notice reports that nothing changed.
	 */
	private const DONE = array( 'defined', 'saved', 'archived', 'restored' );

	/**
	 * Fields a form of this page can send.
	 */
	private const FIELDS = array( 'step', 'field', 'state', 'key', 'type', 'label', 'sensitivity', 'subject', 'delegate', 'purpose', 'retention', 'note', 'options' );

	/**
	 * Outcome of an entry that was refused in this request; the page shows it with what was entered.
	 *
	 * @var array{notice: string, field: string}|null
	 */
	private ?array $outcome = null;

	/**
	 * What the refused form sent.
	 *
	 * @var array<string, string>
	 */
	private array $entered = array();

	/**
	 * Bind what the page shows and changes.
	 *
	 * @param ProfileFieldReadService $reading  Reads the definitions.
	 * @param ProfileService          $profiles Defines and changes fields.
	 * @param Clock                   $clock    Time.
	 */
	public function __construct( private ProfileFieldReadService $reading, private ProfileService $profiles, private Clock $clock ) {}

	/** Attach the page to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), AdminMenu::AT_FIELDS );
	}

	/** Put the page below the menu of the plugin. What an account may do on it is decided when the page is opened. */
	public function add_page(): void {
		$hook = add_submenu_page( AdminMenu::PAGE, __( 'Profile fields', 'uop-core' ), __( 'Profile fields', 'uop-core' ), 'uop_manage_organization', self::PAGE, array( $this, 'render' ) );
		// The page receives its own forms before WordPress prints anything: a step that worked leads on, a refused entry is shown with what was entered.
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'receive' ) );
		}
	}

	/**
	 * Address of the page for one field, or of the list.
	 *
	 * @param string $field Profile field; nothing for the list.
	 * @return string
	 */
	public static function url( string $field = '' ): string {
		$query = array( 'page' => self::PAGE );
		if ( '' !== $field ) {
			$query['field'] = $field;
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/** Receive a form of this page, hand the step to the service, and lead on or keep a refused entry for the page. */
	public function receive(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$field = isset( $_POST['field'] ) && is_scalar( $_POST['field'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['field'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the next line, with the field in the name.
		check_admin_referer( self::ACTION . '_' . $field );
		$input     = array();
		$malformed = false;
		foreach ( self::FIELDS as $name ) {
			// A field sent as a group is not read as empty: empty options would mean "no further option".
			$malformed = $malformed || ( isset( $_POST[ $name ] ) && ! is_scalar( $_POST[ $name ] ) );
			// Nothing is taken out of an entry here: the service refuses what is not valid, and a refused entry is not a changed one. Every output is escaped.
			$input[ $name ] = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? FormText::entered( wp_unslash( (string) $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above.
		}
		$outcome = $malformed ? array(
			'notice' => 'invalid',
			'field'  => '',
		) : $this->process( get_current_user_id(), $input );
		// A refused entry stays: the page is printed in this request, with the message and with everything that was entered.
		// Not when the field is gone for this account, and not when somebody else changed it in the meantime: then
		// the page shows the field as it is stored now, so that nothing is saved over a change nobody has seen.
		if ( ! $malformed && in_array( $input['step'], array( 'define', 'change' ), true ) && ! in_array( $outcome['notice'], array_merge( self::DONE, array( 'unchanged', 'unavailable', 'stale' ) ), true ) ) {
			$this->outcome = $outcome;
			$this->entered = FormText::kept( $input );
			return;
		}
		wp_safe_redirect( StepNotice::to( self::url( $outcome['field'] ), self::PAGE, $outcome['notice'] ) );
		exit;
	}

	/**
	 * Carry out one step for one account and name the notice to show.
	 *
	 * @param int   $account Account of WordPress that sent the form.
	 * @param array $input   Fields of the form, as text.
	 * @phpstan-param array<string, string> $input
	 * @return array{notice: string, field: string} Name of the notice, and the field whose page shows it; nothing for the list.
	 */
	public function process( int $account, array $input ): array {
		$actor = new Actor( $account );
		$text  = static fn ( string $name ): string => (string) ( $input[ $name ] ?? '' );
		$now   = SqlTime::now( $this->clock );
		$home  = (int) get_option( 'uop_default_organization_id', 0 );
		$shown = '';
		if ( $home < 1 ) {
			return array(
				'notice' => 'unavailable',
				'field'  => '',
			);
		}
		$scope = new OrgScope( $home );
		try {
			$step       = $text( 'step' );
			$definition = in_array( $step, array( 'define', 'change' ), true ) ? self::definition( $text ) : array();
			if ( 'define' === $step ) {
				$created = $this->profiles->define(
					$actor,
					$scope,
					array_merge(
						array(
							'key'  => $text( 'key' ),
							'type' => $text( 'type' ),
						),
						$definition
					),
					$now,
					CorrelationId::generate()
				);
				return array(
					'notice' => 'defined',
					'field'  => $created->to_string(),
				);
			}
			try {
				$uuid = PublicId::from_string( $text( 'field' ) );
			} catch ( InvalidArgumentException ) {
				$uuid = null;
			}
			if ( null === $uuid || null === $this->reading->field( $actor, $scope, $uuid ) ) {
				return array(
					'notice' => 'unavailable',
					'field'  => '',
				);
			}
			$shown = $uuid->to_string();
			if ( 'change' === $step && ( 'default' === $text( 'subject' ) || 'default' === $text( 'delegate' ) ) ) {
				// "As the protection level says" is a choice for a new field; a field that exists has its settings.
				$notice = 'invalid';
			} elseif ( 'change' === $step ) {
				$notice = $this->profiles->change( $actor, $scope, $uuid, $text( 'state' ), $definition, $now, CorrelationId::generate() ) ? 'saved' : 'unchanged';
			} elseif ( 'archive' === $step || 'restore' === $step ) {
				$done   = $this->profiles->archive( $actor, $scope, $uuid, 'archive' === $step, $now, CorrelationId::generate() );
				$notice = $done ? ( 'archive' === $step ? 'archived' : 'restored' ) : 'unchanged';
			} else {
				$notice = 'invalid';
			}
		} catch ( AccessDeniedException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'denied';
		} catch ( ConflictException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'stale';
		} catch ( DatabaseException ) {
			$notice = 'failed';
		} catch ( InvalidArgumentException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'invalid';
		} catch ( RuntimeException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'unavailable';
		}
		return array(
			'notice' => $notice,
			'field'  => $shown,
		);
	}

	/**
	 * Read from a form what a new field and a field that exists have in common.
	 *
	 * @param callable $text Gives a field of the form as text.
	 * @phpstan-param callable(string): string $text
	 * @return array<string, mixed> Definition without key and type. A party set to "as the protection level says" is left out.
	 * @throws InvalidArgumentException When the form names a choice the page does not offer.
	 */
	private static function definition( callable $text ): array {
		$definition = array(
			'label'             => $text( 'label' ),
			'sensitivity'       => $text( 'sensitivity' ),
			'privacy_purpose'   => $text( 'purpose' ),
			'lawful_basis_note' => $text( 'note' ),
			'retention_class'   => $text( 'retention' ),
			'options'           => array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "\n", $text( 'options' ) ) ) ), static fn ( string $line ): bool => '' !== $line ) ),
		);
		$access     = array(
			'both' => array( true, true ),
			'view' => array( true, false ),
			'none' => array( false, false ),
		);
		foreach ( array( 'subject', 'delegate' ) as $party ) {
			$chosen = $text( $party );
			if ( isset( $access[ $chosen ] ) ) {
				$definition[ $party . '_view' ] = $access[ $chosen ][0];
				$definition[ $party . '_edit' ] = $access[ $chosen ][1];
			} elseif ( 'default' !== $chosen ) {
				throw new InvalidArgumentException( 'Unknown choice.' );
			}
		}
		return $definition;
	}

	/** Print the page. */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The address only says what to show; every change is a signed form.
		$field    = isset( $_GET['field'] ) && is_scalar( $_GET['field'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['field'] ) ) : '';
		$notice   = StepNotice::shown( self::PAGE );
		$template = isset( $_GET['template'] ) && is_scalar( $_GET['template'] ) ? sanitize_key( wp_unslash( (string) $_GET['template'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $this->outcome ) {
			// A refused entry is shown on the page it was sent from, whatever the address says.
			$field    = $this->outcome['field'];
			$notice   = $this->outcome['notice'];
			$template = '';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Profile fields', 'uop-core' ) . '</h1>';
		$texts = self::notices();
		if ( isset( $texts[ $notice ] ) ) {
			$failed = ! in_array( $notice, self::DONE, true ) && 'unchanged' !== $notice;
			// Announced by a screen reader when the page has loaded: a refusal at once, everything else when it is the reader's turn.
			wp_admin_notice(
				$texts[ $notice ],
				array(
					'type'       => $failed ? 'error' : ( 'unchanged' === $notice ? 'info' : 'success' ),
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
		if ( '' === $field ) {
			$this->render_list( $actor, $scope, $template );
		} else {
			$this->render_field( $actor, $scope, $field );
		}
		echo '</div>';
	}

	/**
	 * Print the list of fields, the form that adds one and the prepared fields.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param string   $template Key of a prepared field that fills the form, or nothing.
	 */
	private function render_list( Actor $actor, OrgScope $scope, string $template ): void {
		$fields = $this->reading->fields( $actor, $scope );
		if ( null === $fields ) {
			echo '<p>' . esc_html__( 'Profile fields are for accounts that manage the whole organization. This account does not.', 'uop-core' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'A profile field is something the organization asks about a person, for example a phone number or allergies. The protection level decides who in the organization reads the answers.', 'uop-core' ) . '</p>';
		$types  = self::types();
		$levels = self::levels();
		$access = self::access();
		if ( ! $fields ) {
			echo '<p>' . esc_html__( 'No profile field has been defined yet.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Profile fields of the organization', 'uop-core' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Label', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Key', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Type', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Protection level', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'The person', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'A representative', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'State', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $fields as $item ) {
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( $item['public_id'] ) ) . '">' . esc_html( FormText::literal( $item['label'] ) ) . ' <span class="screen-reader-text">(' . esc_html( $item['key'] ) . ')</span></a></th>';
				echo '<td><code>' . esc_html( $item['key'] ) . '</code></td>';
				echo '<td>' . esc_html( $types[ $item['type'] ] ?? $item['type'] ) . '</td>';
				echo '<td>' . esc_html( $levels[ $item['sensitivity'] ] ?? $item['sensitivity'] ) . '</td>';
				echo '<td>' . esc_html( $access[ self::party( $item, 'subject' ) ] ) . '</td>';
				echo '<td>' . esc_html( $access[ self::party( $item, 'delegate' ) ] ) . '</td>';
				echo '<td>' . esc_html( 'active' === $item['status'] ? __( 'Active', 'uop-core' ) : __( 'Archived', 'uop-core' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( ! $this->reading->may_define( $actor, $scope ) ) {
			return;
		}
		$reach    = $this->reading->reach( $actor, $scope );
		$catalog  = Catalog::fields();
		$prepared = $catalog[ $template ] ?? null;
		$taken    = array_column( $fields, 'key' );
		echo '<h2 id="uop-field-new">' . esc_html__( 'Add a profile field', 'uop-core' ) . '</h2>';
		if ( null !== $prepared && ! in_array( $prepared['sensitivity'], $reach, true ) ) {
			echo '<p>' . esc_html__( 'Your responsibility does not reach the protection level this prepared field needs. Somebody whose responsibility reaches it has to add it.', 'uop-core' ) . '</p>';
			$prepared = null;
		}
		// Preselected is "personal"; an account whose responsibility ends below it starts at the narrowest level it reaches, never at "public".
		$start = in_array( 'personal', $reach, true ) ? 'personal' : (string) end( $reach );
		// What a refused entry said comes back into the form.
		$kept = null !== $this->outcome && 'define' === ( $this->entered['step'] ?? '' ) ? $this->entered : null;
		$this->open_form( '', 'define' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-field-key">' . esc_html__( 'Key', 'uop-core' ) . '</label></th><td><input type="text" id="uop-field-key" name="key" value="' . esc_attr( FormText::literal( $kept['key'] ?? ( null === $prepared ? '' : $template ) ) ) . '" maxlength="100" pattern="[a-z][a-z0-9_]*" title="' . esc_attr__( 'Lower-case letters, digits and underscores, beginning with a letter', 'uop-core' ) . '" required aria-describedby="uop-field-key-help" class="regular-text code"><p class="description" id="uop-field-key-help">' . esc_html__( 'Lower-case letters, digits and underscores, beginning with a letter. The key cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-field-type">' . esc_html__( 'Type', 'uop-core' ) . '</label></th><td><select id="uop-field-type" name="type" aria-describedby="uop-field-type-help">';
		foreach ( $types as $type => $name ) {
			echo '<option value="' . esc_attr( $type ) . '"' . selected( $type, $kept['type'] ?? $prepared['type'] ?? 'text', false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description" id="uop-field-type-help">' . esc_html__( 'The type cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		$this->definition_rows(
			array(
				'label'             => $kept['label'] ?? $prepared['label'] ?? '',
				'sensitivity'       => $kept['sensitivity'] ?? $prepared['sensitivity'] ?? $start,
				'privacy_purpose'   => $kept['purpose'] ?? $prepared['purpose'] ?? '',
				'lawful_basis_note' => $kept['note'] ?? '',
				'retention_class'   => $kept['retention'] ?? '',
				'options'           => null === $kept ? ( $prepared['options'] ?? array() ) : array( $kept['options'] ),
			),
			$kept['subject'] ?? $prepared['subject'] ?? 'default',
			$kept['delegate'] ?? $prepared['delegate'] ?? 'none',
			$reach,
			true
		);
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Add the profile field', 'uop-core' ) . '</button></p></form>';
		$open = array_diff_key( $catalog, array_flip( $taken ) );
		if ( $open ) {
			echo '<h2>' . esc_html__( 'Prepared fields', 'uop-core' ) . '</h2>';
			echo '<p>' . esc_html__( 'Choosing a prepared field fills in the form above. Nothing is stored until you add the field; change whatever does not fit your organization.', 'uop-core' ) . '</p><ul>';
			foreach ( $open as $key => $entry ) {
				/* translators: 1: label of a prepared profile field, 2: its protection level. */
				echo '<li><a href="' . esc_url( add_query_arg( 'template', $key, self::url() ) . '#uop-field-new' ) . '">' . esc_html( sprintf( __( '%1$s (protection level: %2$s)', 'uop-core' ), $entry['label'], $levels[ $entry['sensitivity'] ] ) ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Print one field with the forms that change, archive and restore it.
	 *
	 * @param Actor    $actor Account.
	 * @param OrgScope $scope Organization.
	 * @param string   $id    Field, as the address names it.
	 */
	private function render_field( Actor $actor, OrgScope $scope, string $id ): void {
		try {
			$item = $this->reading->field( $actor, $scope, PublicId::from_string( $id ) );
		} catch ( InvalidArgumentException ) {
			$item = null;
		}
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to all profile fields', 'uop-core' ) . '</a></p>';
		if ( null === $item ) {
			echo '<p>' . esc_html__( 'This profile field is not available.', 'uop-core' ) . '</p>';
			return;
		}
		$types  = self::types();
		$levels = self::levels();
		$access = self::access();
		$active = 'active' === $item['status'];
		$may    = $this->reading->may_define( $actor, $scope ) && $item['may_change'];
		echo '<h2>' . esc_html( FormText::literal( $item['label'] ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Key', 'uop-core' ) . ': <code>' . esc_html( $item['key'] ) . '</code> · ' . esc_html__( 'Type', 'uop-core' ) . ': ' . esc_html( $types[ $item['type'] ] ?? $item['type'] ) . ' · ' . esc_html__( 'State', 'uop-core' ) . ': ' . esc_html( $active ? __( 'Active', 'uop-core' ) : __( 'Archived', 'uop-core' ) ) . '</p>';
		$prepared = Catalog::fields()[ $item['key'] ] ?? null;
		if ( null !== $prepared && PolicyService::level( (string) $item['sensitivity'] ) < PolicyService::level( $prepared['sensitivity'] ) ) {
			// Second review of 0.3-E, R-07: the key is the one of a prepared field that is protected more strictly.
			/* translators: 1: protection level of a prepared field, 2: protection level of the field shown. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'The prepared field with this key has the protection level “%1$s”. This field has the level “%2$s”, so more people of the organization read its answers. If it asks for the same thing, somebody whose responsibility reaches the higher level should raise it.', 'uop-core' ), $levels[ $prepared['sensitivity'] ] ?? $prepared['sensitivity'], $levels[ $item['sensitivity'] ] ?? $item['sensitivity'] ) ) . '</p></div>';
		}
		if ( ! $may || ! $active ) {
			if ( ! $may ) {
				echo '<p>' . esc_html__( 'Your responsibility does not reach the protection level of this field. You cannot change it.', 'uop-core' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'This field is archived. It takes no new answers and is not offered for new forms; the answers stored so far stay. Take it back into use to change it.', 'uop-core' ) . '</p>';
			}
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row">' . esc_html__( 'Protection level', 'uop-core' ) . '</th><td>' . esc_html( $levels[ $item['sensitivity'] ] ?? $item['sensitivity'] ) . '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'The person', 'uop-core' ) . '</th><td>' . esc_html( $access[ self::party( $item, 'subject' ) ] ) . '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'A representative', 'uop-core' ) . '</th><td>' . esc_html( $access[ self::party( $item, 'delegate' ) ] ) . '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Purpose', 'uop-core' ) . '</th><td>' . esc_html( '' === $item['privacy_purpose'] ? '–' : FormText::literal( $item['privacy_purpose'] ) ) . '</td></tr>';
			if ( $item['options'] ) {
				echo '<tr><th scope="row">' . esc_html__( 'Options', 'uop-core' ) . '</th><td>' . esc_html( FormText::literal( implode( ', ', $item['options'] ) ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		} else {
			$this->open_form( $item['public_id'], 'change' );
			echo '<input type="hidden" name="state" value="' . esc_attr( $item['state'] ) . '">';
			echo '<table class="form-table" role="presentation"><tbody>';
			// What a refused entry said comes back into the form; the heading above keeps the stored label.
			$kept  = null !== $this->outcome && 'change' === ( $this->entered['step'] ?? '' ) ? $this->entered : null;
			$shown = null === $kept ? $item : array_merge(
				$item,
				array(
					'label'             => $kept['label'],
					'sensitivity'       => $kept['sensitivity'],
					'privacy_purpose'   => $kept['purpose'],
					'lawful_basis_note' => $kept['note'],
					'retention_class'   => $kept['retention'],
					'options'           => array( $kept['options'] ),
				)
			);
			$this->definition_rows( $shown, $kept['subject'] ?? self::party( $item, 'subject' ), $kept['delegate'] ?? self::party( $item, 'delegate' ), $this->reading->reach( $actor, $scope ), false );
			echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save the profile field', 'uop-core' ) . '</button></p></form>';
		}
		if ( ! $may ) {
			return;
		}
		if ( $active ) {
			echo '<h2>' . esc_html__( 'Archive', 'uop-core' ) . '</h2><p>' . esc_html__( 'An archived field takes no new answers and is not offered for new forms. The answers stored so far stay, and the field can be taken back into use.', 'uop-core' ) . '</p>';
			$this->open_form( $item['public_id'], 'archive' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Archive the profile field', 'uop-core' ) . '</button></p></form>';
		} else {
			$this->open_form( $item['public_id'], 'restore' );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Take the profile field back into use', 'uop-core' ) . '</button></p></form>';
		}
	}

	/**
	 * Print the rows of the form that a new field and a field that exists have in common.
	 *
	 * @param array  $item     Definition to show.
	 * @param string $subject  What the person may do: "default", "both", "view" or "none".
	 * @param string $delegate What a representative may do.
	 * @param array  $reach    Protection levels the account may give.
	 * @param bool   $fresh    Whether the field is new: only then "as the protection level says" is a choice.
	 * @phpstan-param array<string, mixed> $item
	 * @phpstan-param list<string>         $reach
	 */
	private function definition_rows( array $item, string $subject, string $delegate, array $reach, bool $fresh ): void {
		$levels = self::levels();
		$access = self::access();
		echo '<tr><th scope="row"><label for="uop-field-label">' . esc_html__( 'Label', 'uop-core' ) . '</label></th><td><input type="text" id="uop-field-label" name="label" value="' . esc_attr( FormText::literal( (string) $item['label'] ) ) . '" maxlength="191" required class="regular-text"></td></tr>';
		echo '<tr><th scope="row"><label for="uop-field-level">' . esc_html__( 'Protection level', 'uop-core' ) . '</label></th><td><select id="uop-field-level" name="sensitivity" aria-describedby="uop-field-level-help">';
		foreach ( $reach as $level ) {
			echo '<option value="' . esc_attr( $level ) . '"' . selected( $level, (string) $item['sensitivity'], false ) . '>' . esc_html( $levels[ $level ] ) . '</option>';
		}
		echo '</select><p class="description" id="uop-field-level-help">' . esc_html__( 'Who works for the organization reads the answers only if their responsibility reaches this level. “Internal” is for notes of the organization about a person. Health details are “medical”. You can choose the levels your own responsibility reaches.', 'uop-core' ) . '</p></td></tr>';
		foreach ( array(
			'subject'  => array( __( 'The person', 'uop-core' ), $subject, __( 'What the person may do with their own answer. For a new internal field, “as the protection level says” means: sees nothing and changes nothing.', 'uop-core' ) ),
			'delegate' => array( __( 'A representative', 'uop-core' ), $delegate, __( 'What somebody may do who represents the person, for example a parent for a child.', 'uop-core' ) ),
		) as $party => $row ) {
			echo '<tr><th scope="row"><label for="uop-field-' . esc_attr( $party ) . '">' . esc_html( $row[0] ) . '</label></th><td><select id="uop-field-' . esc_attr( $party ) . '" name="' . esc_attr( $party ) . '" aria-describedby="uop-field-' . esc_attr( $party ) . '-help">';
			foreach ( $access as $choice => $name ) {
				if ( 'default' === $choice && ( ! $fresh || 'delegate' === $party ) ) {
					continue;
				}
				echo '<option value="' . esc_attr( $choice ) . '"' . selected( $choice, $row[1], false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</select><p class="description" id="uop-field-' . esc_attr( $party ) . '-help">' . esc_html( $row[2] ) . '</p></td></tr>';
		}
		echo '<tr><th scope="row"><label for="uop-field-options">' . esc_html__( 'Options', 'uop-core' ) . '</label></th><td><textarea id="uop-field-options" name="options" rows="5" class="regular-text" aria-describedby="uop-field-options-help">' . esc_textarea( implode( "\n", (array) $item['options'] ) ) . '</textarea><p class="description" id="uop-field-options-help">' . esc_html( $fresh ? __( 'Only for the types with a choice: one option per line. Leave empty for every other type.', 'uop-core' ) : __( 'Only for the types with a choice: one option per line. You can add options and change their order; an option that exists stays.', 'uop-core' ) ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-field-purpose">' . esc_html__( 'Purpose', 'uop-core' ) . '</label></th><td><input type="text" id="uop-field-purpose" name="purpose" value="' . esc_attr( FormText::literal( (string) $item['privacy_purpose'] ) ) . '" maxlength="255" class="regular-text" aria-describedby="uop-field-purpose-help"><p class="description" id="uop-field-purpose-help">' . esc_html__( 'What the organization needs the answer for, in a few words. Shown where the organization accounts for its data.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-field-note">' . esc_html__( 'Note on the legal basis', 'uop-core' ) . '</label></th><td><textarea id="uop-field-note" name="note" rows="3" maxlength="2000" class="regular-text">' . esc_textarea( (string) $item['lawful_basis_note'] ) . '</textarea></td></tr>';
		echo '<tr><th scope="row"><label for="uop-field-retention">' . esc_html__( 'Retention class', 'uop-core' ) . '</label></th><td><input type="text" id="uop-field-retention" name="retention" value="' . esc_attr( (string) $item['retention_class'] ) . '" maxlength="64" pattern="[a-z][a-z0-9_]*" title="' . esc_attr__( 'Lower-case letters, digits and underscores, beginning with a letter', 'uop-core' ) . '" class="regular-text code" aria-describedby="uop-field-retention-help"><p class="description" id="uop-field-retention-help">' . esc_html__( 'Optional. A short name in lower-case letters that a retention rule can refer to later.', 'uop-core' ) . '</p></td></tr>';
	}

	/**
	 * Name what a party may do with a field, from its two settings.
	 *
	 * @param array  $item  Field.
	 * @param string $party "subject" or "delegate".
	 * @phpstan-param array<string, mixed> $item
	 * @return string "both", "view" or "none".
	 */
	private static function party( array $item, string $party ): string {
		// A field that could be changed but not seen is shown as what it protects: not seen.
		return ! $item[ $party . '_view' ] ? 'none' : ( $item[ $party . '_edit' ] ? 'both' : 'view' );
	}

	/**
	 * Open a signed form for one step. It is sent to the page it is on.
	 *
	 * @param string $field Field the step is for; nothing for a new field.
	 * @param string $step  Step the form asks for.
	 */
	private function open_form( string $field, string $step ): void {
		echo '<form method="post" action="' . esc_url( self::url( $field ) ) . '">';
		echo '<input type="hidden" name="field" value="' . esc_attr( $field ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		// Written here instead of by wp_nonce_field(): the page has several forms, and that function gives every field the same id.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $field ) ) . '">';
	}

	/**
	 * Names of the field types a profile field can have. The form editor names the same types the same way.
	 *
	 * @return array<string, string>
	 */
	public static function types(): array {
		return array(
			'text'        => __( 'One line of text', 'uop-core' ),
			'textarea'    => __( 'Several lines of text', 'uop-core' ),
			'email'       => __( 'E-mail address', 'uop-core' ),
			'phone'       => __( 'Phone number', 'uop-core' ),
			'number'      => __( 'Number', 'uop-core' ),
			'date'        => __( 'Date', 'uop-core' ),
			'select'      => __( 'Choice from a list', 'uop-core' ),
			'radio'       => __( 'Choice of one option', 'uop-core' ),
			'multiselect' => __( 'Choice of several options', 'uop-core' ),
			'checkbox'    => __( 'Yes or no', 'uop-core' ),
		);
	}

	/**
	 * Names of the protection levels.
	 *
	 * @return array<string, string>
	 */
	private static function levels(): array {
		return array(
			'public'    => __( 'Public', 'uop-core' ),
			'internal'  => __( 'Internal', 'uop-core' ),
			'personal'  => __( 'Personal', 'uop-core' ),
			'sensitive' => __( 'Sensitive', 'uop-core' ),
			'medical'   => __( 'Medical', 'uop-core' ),
		);
	}

	/**
	 * Names of what a party may do with a field.
	 *
	 * @return array<string, string>
	 */
	private static function access(): array {
		return array(
			'default' => __( 'As the protection level says', 'uop-core' ),
			'both'    => __( 'Sees and changes', 'uop-core' ),
			'view'    => __( 'Sees only', 'uop-core' ),
			'none'    => __( 'Sees nothing and changes nothing', 'uop-core' ),
		);
	}

	/**
	 * Texts of the notices.
	 *
	 * @return array<string, string>
	 */
	private static function notices(): array {
		return array(
			'defined'        => __( 'The profile field was added.', 'uop-core' ),
			'saved'          => __( 'The profile field was saved.', 'uop-core' ),
			'unchanged'      => __( 'Nothing was changed: the profile field is stored like this already.', 'uop-core' ),
			'archived'       => __( 'The profile field was archived.', 'uop-core' ),
			'restored'       => __( 'The profile field is in use again.', 'uop-core' ),
			'denied'         => __( 'You are not allowed to change this. Nothing was changed.', 'uop-core' ),
			'reach'          => __( 'Your responsibility does not reach this protection level. Nothing was changed.', 'uop-core' ),
			'key_taken'      => __( 'The organization already has a profile field with this key, possibly an archived one. Nothing was changed.', 'uop-core' ),
			'organization'   => __( 'The organization is archived and gets no new profile fields.', 'uop-core' ),
			'limit'          => __( 'The organization has 500 profile fields, archived ones included. That is the highest number. Nothing was changed.', 'uop-core' ),
			'unavailable'    => __( 'This profile field is not available.', 'uop-core' ),
			'stale'          => __( 'Somebody else changed the profile field in the meantime. Check the entries and save again.', 'uop-core' ),
			'identity'       => __( 'Enter a key of lower-case letters, digits and underscores that begins with a letter, and a label of at most 191 characters in one line that shows something. Nothing was changed.', 'uop-core' ),
			'options'        => __( 'The types with a choice need options, one per line, each at most 100 characters, only once and with something that shows. Every other type has no options. Nothing was changed.', 'uop-core' ),
			'option_removed' => __( 'An option that exists cannot be removed: an answer may name it. Nothing was changed.', 'uop-core' ),
			'consent'        => __( 'A consent is not a profile field. Create it under “Consent texts”.', 'uop-core' ),
			'birth_date'     => __( 'The field “date_of_birth” is read by the age rules of events. It has to be a date, and neither the person nor a representative may change it: choose “Sees only” or “Sees nothing and changes nothing” for both. Nothing was changed.', 'uop-core' ),
			'birth_level'    => __( 'The field “date_of_birth” says how old a person is. Its protection level is at least “Personal”. Nothing was changed.', 'uop-core' ),
			'second_manager' => __( 'This change would open the field for you yourself: you are a person of this organization or represent one. A representation counts until it is taken away, also when it has run out or has not begun yet. Somebody else who manages the organization has to make the change. Nothing was changed.', 'uop-core' ),
			'notes'          => __( 'The purpose is one line of at most 255 characters, the note on the legal basis has at most 2000. Nothing was changed.', 'uop-core' ),
			'retention'      => __( 'The retention class is a short name of lower-case letters, digits and underscores. Nothing was changed.', 'uop-core' ),
			'invalid'        => __( 'The entry could not be read. Nothing was changed.', 'uop-core' ),
			'failed'         => __( 'Saving failed. Nothing was changed. Try again later.', 'uop-core' ),
		);
	}
}

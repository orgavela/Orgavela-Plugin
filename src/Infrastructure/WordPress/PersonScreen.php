<?php
/**
 * The page of the administration on which the people of the organization are entered and set up.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\Identity\AccountLinkService;
use UOP\Application\Identity\AssignmentService;
use UOP\Application\Identity\DelegationService;
use UOP\Application\Identity\PersonService;
use UOP\Application\Identity\RelationshipService;
use UOP\Application\Identity\RepresentationService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\PersonReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Core\ValidityWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\DatabaseException;
use UOP\Infrastructure\Database\EventDirectory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One page with two views: the list of people, and one person with everything that is set up for that
 * person: name and address, the account, the responsibilities of the account, and who represents whom.
 * Plain forms without scripts, one signed form per step, and after every step a fresh page that says what
 * happened. An entry that was refused stays in its form (ADR 322 no. 5).
 *
 * The page decides nothing about rights. It hands every step to the services, which ask the permission
 * check of the plugin for exactly this person and this account; the signature of the form only shows that
 * the request comes from this page. The page works in the organization of the website.
 */
final class PersonScreen {
	/**
	 * Name of the page in the address.
	 */
	public const PAGE = 'uop-people';

	/**
	 * Name in the signature of a form.
	 */
	public const ACTION = 'uop_person_save';

	/**
	 * What the services say when they refuse, and the notice shown for it.
	 */
	private const REFUSALS = array(
		'Person creation not permitted.'                  => 'denied',
		'Person access denied.'                           => 'denied',
		'Invalid person display name.'                    => 'name',
		'Invalid person e-mail address.'                  => 'email',
		'Stale person version.'                           => 'stale',
		'Person unavailable.'                             => 'unavailable',
		'Account link not permitted.'                     => 'denied',
		'Unknown WordPress account.'                      => 'account',
		'Linking the own account needs a second manager.' => 'own_account',
		'The account is linked to another person.'        => 'account_taken',
		'Person is already linked or inactive.'           => 'linked_already',
		'Person has no linked account.'                   => 'no_account',
		'Unlinking the own account needs a second manager.' => 'own_account',
		'The account still has responsibilities.'         => 'has_assignments',
		'An assignment cannot outlast the own responsibility.' => 'outlast',
		'Assignment not permitted.'                       => 'denied',
		'An assignment to the own account needs a second manager.' => 'own_account',
		'This role cannot reach sensitive data.'          => 'ceiling_role',
		'Assignment event does not belong to this organization.' => 'event',
		'Assignment no longer permitted.'                 => 'ceiling',
		'Assignment revocation not permitted.'            => 'gone',
		'Invalid validity period.'                        => 'until',
		'Representation not permitted.'                   => 'denied',
		'Invalid representation.'                         => 'representation',
		'The representative has no linked account.'       => 'representative',
		'A delegation to the own account needs a second manager.' => 'own_account',
		'Ending the relationship was denied or already processed.' => 'gone',
		'Delegation revocation denied or already processed.' => 'gone',
		'Revoking a delegation of the own account needs a second manager.' => 'own_account',
		'A person of the own account needs a second manager for this.' => 'own_account',
	);

	/**
	 * Notices that report a change; every other notice reports that nothing changed.
	 */
	private const DONE = array( 'created', 'saved', 'linked', 'unlinked', 'assigned', 'unassigned', 'represented', 'ended', 'revoked' );

	/**
	 * Fields a form of this page can send, each a single text.
	 */
	private const FIELDS = array( 'step', 'person', 'version', 'name', 'email', 'account', 'role', 'scope', 'ceiling', 'until', 'representative', 'type', 'relationship', 'delegation' );

	/**
	 * Steps whose form a person fills in; every other form is one button.
	 */
	private const ENTRIES = array( 'create', 'update', 'link', 'assign', 'represent' );

	/**
	 * Notices after which a refused entry does not come back: there is nothing to correct, or the page has to
	 * show what is stored now, so that nothing is saved over a change nobody has seen.
	 */
	private const LEAD_ON = array( 'unavailable', 'unchanged', 'stale' );

	/**
	 * Outcome of an entry that was refused in this request; the page shows it with what was entered.
	 *
	 * @var array{notice: string, person: string}|null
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
	 * @param PersonReadService     $reading        Reads people.
	 * @param PersonService         $persons        Enters and changes people.
	 * @param AccountLinkService    $links          Links people and accounts.
	 * @param AssignmentService     $assignments    Gives and withdraws responsibilities.
	 * @param RepresentationService $representation Sets up who represents whom.
	 * @param RelationshipService   $relationships  Ends relationships.
	 * @param DelegationService     $delegations    Revokes single delegations.
	 * @param EventDirectory        $directory      Organization of an event.
	 * @param Clock                 $clock          Time.
	 */
	public function __construct(
		private PersonReadService $reading,
		private PersonService $persons,
		private AccountLinkService $links,
		private AssignmentService $assignments,
		private RepresentationService $representation,
		private RelationshipService $relationships,
		private DelegationService $delegations,
		private EventDirectory $directory,
		private Clock $clock
	) {}

	/** Attach the page to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), AdminMenu::AT_PEOPLE );
		add_filter( 'removable_query_args', array( $this, 'forget_notice' ) );
	}

	/**
	 * Have WordPress take the name of a notice out of the address once the page is shown, so that
	 * loading the page again does not repeat a notice about something that happened once.
	 *
	 * @param mixed $names Names WordPress removes from the address.
	 * @return mixed
	 */
	public function forget_notice( $names ) {
		return StepNotice::forget( $names );
	}

	/** Put the page below the menu of the plugin. What an account sees on it is decided when the page is opened. */
	public function add_page(): void {
		$hook = add_submenu_page( AdminMenu::PAGE, __( 'People', 'uop-core' ), __( 'People', 'uop-core' ), 'uop_view_people', self::PAGE, array( $this, 'render' ) );
		// The page receives its own forms before WordPress prints anything: a step that worked leads on, a refused entry is shown with what was entered.
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'receive' ) );
		}
	}

	/**
	 * Address of the page for one person, or of the list of people.
	 *
	 * @param string $person Person; nothing for the list.
	 * @return string
	 */
	public static function url( string $person = '' ): string {
		$query = array( 'page' => self::PAGE );
		if ( '' !== $person ) {
			$query['person'] = $person;
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/** Receive a form of this page, hand the step to the services, and lead on or keep a refused entry for the page. */
	public function receive(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$person = isset( $_POST['person'] ) && is_scalar( $_POST['person'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['person'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the next line, with the person in the name.
		check_admin_referer( self::ACTION . '_' . $person );
		$input     = array();
		$malformed = false;
		foreach ( self::FIELDS as $name ) {
			// A field sent as a group or in another encoding is not read as empty: an empty last day would mean "until withdrawn".
			$malformed      = $malformed || ( isset( $_POST[ $name ] ) && ( ! is_scalar( $_POST[ $name ] ) || ! mb_check_encoding( (string) $_POST[ $name ], 'UTF-8' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only looked at; read in the next line.
			$input[ $name ] = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $name ] ) ) : '';
		}
		$chosen               = isset( $_POST['permissions'] ) && is_array( $_POST['permissions'] ) ? array_filter( wp_unslash( $_POST['permissions'] ), 'is_scalar' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every entry goes through sanitize_key() in the next line.
		$input['permissions'] = implode( ',', array_map( static fn ( $name ): string => sanitize_key( (string) $name ), $chosen ) );
		$outcome              = $malformed ? array(
			'notice' => 'invalid',
			'person' => '',
		) : $this->process( get_current_user_id(), $input );
		if ( ! $malformed && in_array( $input['step'], self::ENTRIES, true ) && ! in_array( $outcome['notice'], array_merge( self::DONE, self::LEAD_ON ), true ) ) {
			$this->outcome = $outcome;
			$this->entered = FormText::kept( $input );
			return;
		}
		wp_safe_redirect( StepNotice::to( self::url( $outcome['person'] ), self::PAGE, $outcome['notice'] ) );
		exit;
	}

	/**
	 * What a refused form sent for one step, or nothing.
	 *
	 * @param string $step Step of the form about to be printed.
	 * @return array<string, string>|null
	 */
	private function kept( string $step ): ?array {
		return null !== $this->outcome && ( $this->entered['step'] ?? '' ) === $step ? $this->entered : null;
	}

	/**
	 * Carry out one step for one account and name the notice to show.
	 *
	 * Who may do what is decided by the services alone. Whatever they refuse changes nothing. An account that
	 * may not see the person gets one answer, "unavailable": for every step, for a person of another
	 * organization and for an id behind which there is nothing.
	 *
	 * @param int   $account Account of WordPress that sent the form.
	 * @param array $input   Fields of the form, as text; several permission sets separated by commas.
	 * @phpstan-param array<string, string> $input
	 * @return array{notice: string, person: string} Name of the notice, and the person whose page shows it; nothing for the list.
	 */
	public function process( int $account, array $input ): array {
		$actor = new Actor( $account );
		$step  = (string) ( $input['step'] ?? '' );
		$id    = (string) ( $input['person'] ?? '' );
		$now   = SqlTime::now( $this->clock );
		$home  = (int) get_option( 'uop_default_organization_id', 0 );
		$list  = static fn ( string $notice ): array => array(
			'notice' => $notice,
			'person' => '',
		);
		if ( $home < 1 ) {
			return $list( 'unavailable' );
		}
		$scope = new OrgScope( $home );
		$shown = '';
		try {
			if ( 'create' === $step ) {
				$email   = (string) ( $input['email'] ?? '' );
				$created = $this->persons->create( $actor, $scope, (string) ( $input['name'] ?? '' ), '' === $email ? null : $email, $now, CorrelationId::generate() );
				return array(
					'notice' => 'created',
					'person' => $created->to_string(),
				);
			}
			try {
				$uuid = PublicId::from_string( $id );
			} catch ( InvalidArgumentException ) {
				return $list( 'unavailable' );
			}
			// Read first, as this account. The answer to this decides whether the account learns anything at all.
			$person = $this->reading->person( $actor, $scope, $uuid );
			if ( ! $person ) {
				return $list( 'unavailable' );
			}
			// From here on a refusal is shown on the page of the person: the account may see that person.
			$shown = $uuid->to_string();
			return array(
				'notice' => $this->step( $actor, $scope, $uuid, $person, $step, $input, $now ),
				'person' => $uuid->to_string(),
			);
		} catch ( AccessDeniedException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'denied';
		} catch ( DatabaseException ) {
			$notice = 'failed';
		} catch ( InvalidArgumentException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'invalid';
		} catch ( RuntimeException $refusal ) {
			$notice = self::REFUSALS[ $refusal->getMessage() ] ?? 'unavailable';
		}
		return array(
			'notice' => $notice,
			'person' => $shown,
		);
	}

	/**
	 * Carry out one step for a person the account may see.
	 *
	 * @param Actor    $actor  Account.
	 * @param OrgScope $scope  Organization.
	 * @param PublicId $uuid   Person.
	 * @param array    $person Person as this account reads it.
	 * @param string   $step   Step the form asks for.
	 * @param array    $input  Fields of the form, as text.
	 * @param string   $now    Time of the change in UTC.
	 * @phpstan-param array<string, mixed>  $person
	 * @phpstan-param array<string, string> $input
	 * @return string Name of the notice.
	 * @throws InvalidArgumentException When an entry cannot be read; the services refuse with more kinds of exceptions.
	 */
	private function step( Actor $actor, OrgScope $scope, PublicId $uuid, array $person, string $step, array $input, string $now ): string {
		$field = static fn ( string $name ): string => (string) ( $input[ $name ] ?? '' );
		// A number is read strictly: a mangled "this event only" must never become "the whole organization".
		$number = static function ( string $name ) use ( $field ): int {
			$digits = $field( $name );
			if ( ! ctype_digit( $digits ) || strlen( $digits ) > 18 ) {
				throw new InvalidArgumentException( 'Invalid number in the form.' );
			}
			return (int) $digits;
		};
		// The account behind the person is part of what was read only for who may link or assign.
		$user_id = is_array( $person['account'] ) ? (int) $person['account']['user_id'] : 0;
		switch ( $step ) {
			case 'update':
				if ( ! $person['may']['edit'] ) {
					return 'denied';
				}
				$email = $field( 'email' );
				return $this->persons->update( $actor, $scope, $uuid, $number( 'version' ), $field( 'name' ), '' === $email ? null : $email, $now, CorrelationId::generate() ) ? 'saved' : 'unchanged';
			case 'link':
				// An account is named exactly, by its login name or its address. The page offers no search for accounts.
				$named = $field( 'account' );
				$user  = '' === $named ? false : get_user_by( 'login', $named );
				if ( ! $user && is_email( $named ) ) {
					$user = get_user_by( 'email', $named );
				}
				// Zero is no account. The service tells that only to who may link.
				$this->links->link( $actor, $scope, $uuid, $user ? (int) $user->ID : 0, $now, CorrelationId::generate() );
				return 'linked';
			case 'unlink':
				$this->links->unlink( $actor, $scope, $uuid, $now, CorrelationId::generate() );
				return 'unlinked';
			case 'assign':
			case 'unassign':
				if ( ! $person['may']['assign'] ) {
					return 'denied';
				}
				if ( $user_id < 1 ) {
					return 'no_account';
				}
				$event = $number( 'scope' );
				$kind  = $event > 0 ? 'event' : 'organization';
				if ( 'unassign' === $step ) {
					$this->assignments->revoke_grant( $actor, $scope, $user_id, $field( 'role' ), $kind, $event, $now, CorrelationId::generate() );
					return 'unassigned';
				}
				$this->assignments->grant( $actor, $scope, $user_id, $field( 'role' ), $kind, $event, $field( 'ceiling' ), $now, CorrelationId::generate(), self::until( $field( 'until' ), $now ) );
				return 'assigned';
			case 'represent':
				$chosen = '' === $field( 'permissions' ) ? array() : explode( ',', $field( 'permissions' ) );
				$this->representation->set_up( $actor, $scope, PublicId::from_string( $field( 'representative' ) ), $uuid, $field( 'type' ), $chosen, $now, CorrelationId::generate() );
				return 'represented';
			case 'end':
				// Only what this page shows for this person can be ended from it.
				if ( ! in_array( $field( 'relationship' ), array_column( $person['relationships'] ?? array(), 'public_id' ), true ) ) {
					return 'gone';
				}
				$this->relationships->end( $actor, $scope, PublicId::from_string( $field( 'relationship' ) ), $now, CorrelationId::generate() );
				return 'ended';
			case 'revoke':
				if ( ! in_array( $field( 'delegation' ), array_column( array_merge( $person['delegations'] ?? array(), $person['represents'] ?? array() ), 'public_id' ), true ) ) {
					return 'gone';
				}
				$this->delegations->revoke( $actor, $scope, PublicId::from_string( $field( 'delegation' ) ), $now, CorrelationId::generate() );
				return 'revoked';
		}
		return 'invalid';
	}

	/**
	 * Read the last day of a responsibility as the period the services take.
	 *
	 * The day is a day of the website. The responsibility holds until that day ends there.
	 *
	 * @param string $day Day as a field for dates sends it, or nothing for "until withdrawn".
	 * @param string $now Current time in UTC.
	 * @return ValidityWindow
	 * @throws InvalidArgumentException When the day cannot be read or is over.
	 */
	private static function until( string $day, string $now ): ValidityWindow {
		if ( '' === $day ) {
			return ValidityWindow::open();
		}
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		if ( ! $start || $start->format( 'Y-m-d' ) !== $day ) {
			throw new InvalidArgumentException( 'Invalid validity period.' );
		}
		// The day ends where the next calendar day begins. Where clocks skip midnight, that is the first moment that exists.
		$next = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start->setTime( 12, 0 )->modify( '+1 day' )->format( 'Y-m-d' ), wp_timezone() );
		if ( ! $next ) {
			throw new InvalidArgumentException( 'Invalid validity period.' );
		}
		return ValidityWindow::between( null, $next->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ), $now );
	}

	/** Print the page. */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The address only says what to show; every change is a signed form.
		$person = isset( $_GET['person'] ) && is_scalar( $_GET['person'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['person'] ) ) : '';
		$notice = StepNotice::shown( self::PAGE );
		$after  = isset( $_GET['after'] ) && is_scalar( $_GET['after'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['after'] ) ) : '';
		$search = isset( $_GET['s'] ) && is_scalar( $_GET['s'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ), 0, 100 ) : '';
		$asked  = array();
		foreach ( array( 'uop_ask', 'role', 'scope', 'relationship', 'delegation' ) as $name ) {
			$asked[ $name ] = isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $this->outcome ) {
			// A refused entry is shown on the page it was sent from, whatever the address says.
			$person = $this->outcome['person'];
			$notice = $this->outcome['notice'];
			$asked  = array();
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'People', 'uop-core' ) . '</h1>';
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
		if ( '' === $person ) {
			$this->render_list( $actor, $scope, $search, $after );
		} else {
			$this->render_person( $actor, $scope, $person, $search, $asked );
		}
		echo '</div>';
	}

	/**
	 * Print the list of people and the form that adds one.
	 *
	 * @param Actor    $actor  Account.
	 * @param OrgScope $scope  Organization.
	 * @param string   $search Part of a name to look for, or nothing.
	 * @param string   $after  Person after whom the list continues, or nothing.
	 */
	private function render_list( Actor $actor, OrgScope $scope, string $search, string $after ): void {
		try {
			try {
				$page = $this->reading->people( $actor, $scope, $search, '' === $after ? null : PublicId::from_string( $after ) );
			} catch ( InvalidArgumentException ) {
				// The person the list was to continue after is gone, or the address was changed by hand: from the beginning.
				$after = '';
				$page  = $this->reading->people( $actor, $scope, $search );
			}
		} catch ( AccessDeniedException ) {
			echo '<p>' . esc_html__( 'The list of people is for accounts with a responsibility for the whole organization. This account has none.', 'uop-core' ) . '</p>';
			return;
		}
		if ( $page['names'] ) {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" role="search"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
			echo '<p><label for="uop-people-search">' . esc_html__( 'Search by name', 'uop-core' ) . '</label> <input type="search" id="uop-people-search" name="s" value="' . esc_attr( $search ) . '" maxlength="100"> <button type="submit" class="button">' . esc_html__( 'Search', 'uop-core' ) . '</button>';
			if ( '' !== $search ) {
				echo ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show all people', 'uop-core' ) . '</a>';
			}
			echo '</p></form>';
		} else {
			echo '<p>' . esc_html__( 'The responsibility of this account does not reach personal data. Names and addresses are not shown, and the list cannot be searched.', 'uop-core' ) . '</p>';
		}
		if ( ! $page['items'] ) {
			echo '<p>' . esc_html( '' !== $search && $page['names'] ? __( 'No person with such a name was found.', 'uop-core' ) : __( 'No person has been entered yet.', 'uop-core' ) ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Full name', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'E-mail address', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Account', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'State', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $page['items'] as $item ) {
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( $item['public_id'] ) ) . '">' . esc_html( self::name( $item['name'] ) ) . '</a></th>';
				echo '<td>' . esc_html( $item['email'] ?? '–' ) . '</td>';
				echo '<td>' . esc_html( $item['linked'] ? __( 'Linked', 'uop-core' ) : __( 'No account', 'uop-core' ) ) . '</td>';
				echo '<td>' . esc_html( 'active' === $item['status'] ? __( 'Active', 'uop-core' ) : __( 'Archived', 'uop-core' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( null !== $page['next_cursor'] ) {
			$more = add_query_arg( 'after', $page['next_cursor'], self::url() );
			echo '<p><a href="' . esc_url( '' === $search ? $more : add_query_arg( 's', rawurlencode( $search ), $more ) ) . '">' . esc_html__( 'More people', 'uop-core' ) . '</a></p>';
		} elseif ( '' !== $after ) {
			echo '<p><a href="' . esc_url( '' === $search ? self::url() : add_query_arg( 's', rawurlencode( $search ), self::url() ) ) . '">' . esc_html__( 'Back to the beginning of the list', 'uop-core' ) . '</a></p>';
		}
		if ( ! $this->reading->may_create( $actor, $scope ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Add a person', 'uop-core' ) . '</h2>';
		echo '<p>' . esc_html__( 'A child is entered like everybody else. It needs no account of its own: who represents it is set up on the page of the child.', 'uop-core' ) . '</p>';
		$kept = $this->kept( 'create' );
		$this->open_form( '', 'create' );
		$this->core_fields( $kept['name'] ?? '', $kept['email'] ?? '' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Add the person', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print one person.
	 *
	 * @param Actor    $actor  Account.
	 * @param OrgScope $scope  Organization.
	 * @param string   $id     Person, as the address names it.
	 * @param string   $search Part of a name to narrow the choice of a representative, or nothing.
	 * @param array    $asked  What the address asks to confirm: the step and what it is about.
	 * @phpstan-param array<string, string> $asked
	 */
	private function render_person( Actor $actor, OrgScope $scope, string $id, string $search, array $asked = array() ): void {
		try {
			$person = $this->reading->person( $actor, $scope, PublicId::from_string( $id ) );
		} catch ( InvalidArgumentException ) {
			$person = null;
		}
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'All people', 'uop-core' ) . '</a></p>';
		if ( ! $person ) {
			// One answer for a person who does not exist and for one this account may not see.
			wp_admin_notice( __( 'This person is not available.', 'uop-core' ), array( 'type' => 'error' ) );
			return;
		}
		$active = 'active' === $person['status'];
		echo '<h2>' . esc_html( self::name( $person['name'] ) ) . '</h2>';
		if ( '' !== ( $asked['uop_ask'] ?? '' ) ) {
			$this->render_question( $person, $asked );
		}
		if ( ! $active ) {
			echo '<p>' . esc_html__( 'This person is archived. Nothing about the person can be changed; access that others have can still be taken away.', 'uop-core' ) . '</p>';
		}
		echo '<h3>' . esc_html__( 'Name and address', 'uop-core' ) . '</h3>';
		if ( $person['may']['edit'] ) {
			$kept = $this->kept( 'update' );
			$this->open_form( $person['public_id'], 'update' );
			echo '<input type="hidden" name="version" value="' . esc_attr( $kept['version'] ?? (string) $person['version'] ) . '">';
			$this->core_fields( $kept['name'] ?? (string) $person['name'], $kept['email'] ?? (string) $person['email'] );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save name and address', 'uop-core' ) . '</button></p></form>';
		} else {
			$hidden = __( 'Not shown to this account', 'uop-core' );
			echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Full name', 'uop-core' ) . '</th><td>' . esc_html( $person['name'] ?? $hidden ) . '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'E-mail address', 'uop-core' ) . '</th><td>' . esc_html( $person['email_visible'] ? ( $person['email'] ?? '–' ) : $hidden ) . '</td></tr></tbody></table>';
		}
		$this->render_account( $person, $active );
		if ( null !== $person['assignments'] ) {
			$this->render_assignments( $scope, $person );
		}
		if ( null !== $person['relationships'] ) {
			$this->render_representation( $actor, $scope, $person, $search, $active );
		}
	}

	/**
	 * Write the button that leads to the question before a step that takes something away.
	 *
	 * Such a step is never one click away: the button opens the page of the person with a question, and only
	 * the answer there sends the signed form (ADR 322 no. 4).
	 *
	 * @param string $person    Person.
	 * @param string $step      Step to ask about.
	 * @param array  $named     What the step is about.
	 * @param string $label     Text of the button.
	 * @param string $spoken    Longer name of the button for a screen reader, or nothing.
	 * @param string $described Id of a text that describes the button, or nothing.
	 * @phpstan-param array<string, string> $named
	 * @return string Escaped HTML.
	 */
	private static function ask_link( string $person, string $step, array $named, string $label, string $spoken = '', string $described = '' ): string {
		$url = add_query_arg( array_map( 'rawurlencode', array( 'uop_ask' => $step ) + $named ), self::url( $person ) ) . '#uop-ask';
		return '<a class="button" href="' . esc_url( $url ) . '"' . ( '' === $spoken ? '' : ' aria-label="' . esc_attr( $spoken ) . '"' ) . ( '' === $described ? '' : ' aria-describedby="' . esc_attr( $described ) . '"' ) . '>' . esc_html( $label ) . '</a>';
	}

	/**
	 * Print the question before a step that takes something away, with the form that carries it out.
	 *
	 * What is asked about is looked up in what this account reads about the person: the address only names
	 * it. Something the page does not show to this account is answered like something that is gone.
	 *
	 * @param array $person Person as read.
	 * @param array $asked  The step and what it is about, as the address names them.
	 * @phpstan-param array<string, mixed>  $person
	 * @phpstan-param array<string, string> $asked
	 */
	private function render_question( array $person, array $asked ): void {
		$step     = $asked['uop_ask'];
		$question = '';
		$more     = '';
		$yes      = '';
		$hidden   = array();
		if ( 'unlink' === $step && $person['linked'] && $person['may']['unlink'] ) {
			$login = is_array( $person['account'] ) ? (string) $person['account']['login'] : '';
			/* translators: %s: login name of a WordPress account. */
			$question = '' === $login ? __( 'Remove the link between this person and the account?', 'uop-core' ) : sprintf( __( 'Remove the link between this person and the account “%s”?', 'uop-core' ), $login );
			$more     = __( 'The account stays in WordPress. What it may do for others because of a relationship of this person ends with the link.', 'uop-core' );
			$yes      = __( 'Yes, remove the link', 'uop-core' );
		} elseif ( 'unassign' === $step && is_array( $person['assignments'] ) && $person['may']['assign'] ) {
			$roles = self::roles();
			foreach ( $person['assignments'] as $assignment ) {
				if ( $assignment['role'] !== $asked['role'] || (string) $assignment['scope_id'] !== $asked['scope'] ) {
					continue;
				}
				$role = $roles[ $assignment['role'] ] ?? $assignment['role'];
				$for  = 'event' === $assignment['scope_type'] ? self::event_title( (int) $assignment['scope_id'] ) : __( 'Whole organization', 'uop-core' );
				/* translators: 1: name of a role, 2: what the role is for, such as the title of an event. */
				$question = sprintf( __( 'Withdraw the responsibility %1$s for %2$s?', 'uop-core' ), $role, $for );
				/* translators: %s: name of a role, such as "Staff". */
				$more   = sprintf( __( 'With its last responsibility as %s the account also loses the role of that name in WordPress.', 'uop-core' ), $role );
				$yes    = __( 'Yes, withdraw', 'uop-core' );
				$hidden = array(
					'role'  => $assignment['role'],
					'scope' => (string) $assignment['scope_id'],
				);
			}
		} elseif ( 'end' === $step && is_array( $person['relationships'] ) && $person['may']['revoke'] ) {
			foreach ( $person['relationships'] as $edge ) {
				if ( $edge['public_id'] === $asked['relationship'] ) {
					/* translators: %s: name of a person. */
					$question = sprintf( __( 'End the relationship with %s?', 'uop-core' ), $edge['other']['name'] );
					$more     = __( 'Ending a relationship also takes away what an account may do because of it.', 'uop-core' );
					$yes      = __( 'Yes, end the relationship', 'uop-core' );
					$hidden   = array( 'relationship' => $edge['public_id'] );
				}
			}
		} elseif ( 'revoke' === $step && is_array( $person['delegations'] ) && $person['may']['revoke'] ) {
			foreach ( $person['delegations'] as $grant ) {
				if ( $grant['public_id'] === $asked['delegation'] ) {
					$who = is_array( $grant['holder'] ) ? (string) $grant['holder']['name'] : __( 'An account without a person', 'uop-core' );
					/* translators: 1: what an account may do for a person, 2: name of the person or account that may do it. */
					$question = sprintf( __( 'Take away “%1$s” from %2$s?', 'uop-core' ), $this->what( $grant, self::permissions() ), $who );
					$yes      = __( 'Yes, take away', 'uop-core' );
					$hidden   = array( 'delegation' => $grant['public_id'] );
				}
			}
		}
		if ( '' === $question ) {
			wp_admin_notice(
				self::notices()['gone'],
				array(
					'type'               => 'error',
					'additional_classes' => array( 'inline' ),
					'attributes'         => array( 'role' => 'alert' ),
				)
			);
			return;
		}
		echo '<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">' . esc_html( $question ) . '</h3>';
		echo '<p>' . esc_html( trim( $more . ' ' . __( 'Nothing has been changed yet.', 'uop-core' ) ) ) . '</p>';
		$this->open_form( $person['public_id'], $step );
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<p><button type="submit" class="button button-primary">' . esc_html( $yes ) . '</button> <a class="button" href="' . esc_url( self::url( $person['public_id'] ) ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a></p></form></div>';
	}

	/**
	 * Print the two fields every person has.
	 *
	 * @param string $name  Name to start with.
	 * @param string $email Address to start with.
	 */
	private function core_fields( string $name, string $email ): void {
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-person-name">' . esc_html__( 'Full name', 'uop-core' ) . '</label></th><td><input type="text" id="uop-person-name" name="name" class="regular-text" value="' . esc_attr( FormText::literal( $name ) ) . '" maxlength="191" required></td></tr>';
		echo '<tr><th scope="row"><label for="uop-person-email">' . esc_html__( 'E-mail address', 'uop-core' ) . '</label></th><td><input type="email" id="uop-person-email" name="email" class="regular-text" value="' . esc_attr( FormText::literal( $email ) ) . '" maxlength="254" aria-describedby="uop-person-email-help">';
		echo '<p class="description" id="uop-person-email-help">' . esc_html__( 'Optional, for contact only. An address never links a person to an account.', 'uop-core' ) . '</p></td></tr></tbody></table>';
	}

	/**
	 * Print whether the person has an account, and the form that links or unlinks one.
	 *
	 * @param array $person Person as read.
	 * @param bool  $active Whether the person is active.
	 * @phpstan-param array<string, mixed> $person
	 */
	private function render_account( array $person, bool $active ): void {
		echo '<h3>' . esc_html__( 'Account', 'uop-core' ) . '</h3>';
		if ( $person['linked'] ) {
			$login = is_array( $person['account'] ) ? (string) $person['account']['login'] : '';
			/* translators: %s: login name of a WordPress account. */
			echo '<p>' . esc_html( '' === $login ? __( 'This person is linked to an account of WordPress.', 'uop-core' ) : sprintf( __( 'This person is linked to the WordPress account “%s”.', 'uop-core' ), $login ) ) . '</p>';
			if ( $person['may']['unlink'] ) {
				echo '<p>' . self::ask_link( $person['public_id'], 'unlink', array(), __( 'Remove the link', 'uop-core' ), '', 'uop-unlink-help' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ask_link().
				echo '<p class="description" id="uop-unlink-help">' . esc_html__( 'The account stays in WordPress. What it may do for others because of a relationship of this person ends with the link. While the account has a responsibility, the link stays: withdraw the responsibilities first.', 'uop-core' ) . '</p>';
			}
			return;
		}
		echo '<p>' . esc_html__( 'This person has no account. Somebody with an account can act for the person, see “Representation”.', 'uop-core' ) . '</p>';
		if ( $active && $person['may']['unlink'] && ! $person['may']['link'] ) {
			// ADR 315 no. 17: the linked account reaches data up to the highest protection level.
			echo '<p>' . esc_html__( 'With a link the account sees what the person may see, up to the protection level “medical”. Only an account whose own responsibility reaches that level links one. Ask somebody with such a responsibility, or an administrator of the website.', 'uop-core' ) . '</p>';
		}
		if ( ! $person['may']['link'] || ! $active ) {
			return;
		}
		$this->open_form( $person['public_id'], 'link' );
		echo '<p><label for="uop-person-account">' . esc_html__( 'Login name or e-mail address of the account', 'uop-core' ) . '</label><br><input type="text" id="uop-person-account" name="account" class="regular-text" value="' . esc_attr( FormText::literal( $this->kept( 'link' )['account'] ?? '' ) ) . '" required autocomplete="off" aria-describedby="uop-person-account-help"></p>';
		echo '<p class="description" id="uop-person-account-help">' . esc_html__( 'The account has to exist in WordPress; an administrator of the website creates accounts. With the link the account sees and does what the person may. Nobody links their own account.', 'uop-core' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Link the account', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print the responsibilities of the account of the person and the form that gives one.
	 *
	 * @param OrgScope $scope  Organization.
	 * @param array    $person Person as read.
	 * @phpstan-param array<string, mixed> $person
	 */
	private function render_assignments( OrgScope $scope, array $person ): void {
		$roles    = self::roles();
		$ceilings = self::ceilings();
		echo '<h3>' . esc_html__( 'Responsibilities', 'uop-core' ) . '</h3>';
		echo '<p>' . esc_html__( 'A responsibility lets the account of this person work in the administration, for the whole organization or for one event.', 'uop-core' ) . '</p>';
		if ( ! $person['linked'] ) {
			echo '<p>' . esc_html__( 'A responsibility is given to an account. Link an account first.', 'uop-core' ) . '</p>';
			return;
		}
		if ( $person['assignments'] ) {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Role', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'For', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Data up to', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Until', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'uop-core' ) . '</th></tr></thead><tbody>';
			$titles = array();
			$now    = SqlTime::now( $this->clock );
			foreach ( $person['assignments'] as $assignment ) {
				if ( 'event' === $assignment['scope_type'] ) {
					$titles[ (int) $assignment['scope_id'] ] = self::event_title( (int) $assignment['scope_id'] );
				}
			}
			$titles = self::distinct( $titles );
			foreach ( $person['assignments'] as $assignment ) {
				$role   = $roles[ $assignment['role'] ] ?? $assignment['role'];
				$for    = 'event' === $assignment['scope_type'] ? $titles[ (int) $assignment['scope_id'] ] : __( 'Whole organization', 'uop-core' );
				$begins = is_string( $assignment['valid_from'] ) && $assignment['valid_from'] > $now;
				$holds  = ! $begins && ( ! is_string( $assignment['valid_to'] ) || $assignment['valid_to'] > $now );
				echo '<tr><th scope="row">' . esc_html( $role );
				if ( $holds && ! $assignment['wordpress_role'] ) {
					// The plugin sets the role itself (ADR 322 no. 3). It is missing only when something else on the website took it away.
					/* translators: %s: name of a role, such as "Staff". */
					echo '<br><span class="description">' . esc_html( sprintf( __( 'The account lacks the role “UOP %s” in WordPress, so this responsibility has no effect at the moment. Give the responsibility once more; that sets the role again.', 'uop-core' ), $role ) ) . '</span>';
				}
				echo '</th><td>' . esc_html( $for ) . '</td><td>' . esc_html( $ceilings[ $assignment['ceiling'] ] ?? $assignment['ceiling'] ) . '</td><td>';
				if ( $begins ) {
					/* translators: %s: a date. */
					echo esc_html( sprintf( __( 'Begins on %s.', 'uop-core' ), $this->first_day( (string) $assignment['valid_from'] ) ) ) . ' ';
				}
				echo esc_html( $this->last_day( $assignment['valid_to'] ) ) . '</td><td>';
				$named = array(
					'role'  => $assignment['role'],
					'scope' => (string) $assignment['scope_id'],
				);
				/* translators: 1: name of a role, 2: what the role is for, such as the title of an event. */
				echo self::ask_link( $person['public_id'], 'unassign', $named, __( 'Withdraw', 'uop-core' ), sprintf( __( 'Withdraw the responsibility %1$s for %2$s', 'uop-core' ), $role, $for ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ask_link().
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'The account of this person has no responsibility.', 'uop-core' ) . '</p>';
		}
		if ( ! $person['ceilings'] ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Give a responsibility', 'uop-core' ) . '</h4>';
		$kept = $this->kept( 'assign' );
		$this->open_form( $person['public_id'], 'assign' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-assign-role">' . esc_html__( 'Role', 'uop-core' ) . '</label></th><td><select id="uop-assign-role" name="role" aria-describedby="uop-assign-role-help">';
		foreach ( $roles as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $kept['role'] ?? 'staff', false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description" id="uop-assign-role-help">' . esc_html__( 'The account gets the role of the same name in WordPress with it, and loses that role with its last responsibility of this kind. Giving the same role for the same scope again replaces what was given before.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-assign-scope">' . esc_html__( 'For', 'uop-core' ) . '</label></th><td><select id="uop-assign-scope" name="scope" required>';
		$events = $this->events( $scope );
		if ( $kept && '0' !== $kept['scope'] && ! isset( $events[ (int) $kept['scope'] ] ) ) {
			// The event that was chosen is not offered any more. The first entry would be the whole organization.
			self::choose_again();
		}
		echo '<option value="0">' . esc_html__( 'Whole organization', 'uop-core' ) . '</option>';
		foreach ( $events as $event_id => $title ) {
			echo '<option value="' . esc_attr( (string) $event_id ) . '"' . selected( (string) $event_id, $kept['scope'] ?? '0', false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="uop-assign-ceiling">' . esc_html__( 'Data up to', 'uop-core' ) . '</label></th><td><select id="uop-assign-ceiling" name="ceiling" aria-describedby="uop-assign-ceiling-help">';
		$preset = in_array( 'personal', $person['ceilings'], true ) ? 'personal' : end( $person['ceilings'] );
		$preset = $kept && in_array( $kept['ceiling'], $person['ceilings'], true ) ? $kept['ceiling'] : $preset;
		foreach ( $person['ceilings'] as $key ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $preset, false ) . '>' . esc_html( $ceilings[ $key ] ?? $key ) . '</option>';
		}
		echo '</select><p class="description" id="uop-assign-ceiling-help">' . esc_html__( 'The highest protection level of data the account reaches through this responsibility. Names and addresses of people are personal data. The levels above “personal” are possible for the two manager roles only.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-assign-until">' . esc_html__( 'Last day', 'uop-core' ) . '</label></th><td><input type="date" id="uop-assign-until" name="until" value="' . esc_attr( $kept['until'] ?? '' ) . '" aria-describedby="uop-assign-until-help"><p class="description" id="uop-assign-until-help">' . esc_html__( 'Leave empty for a responsibility that holds until it is withdrawn.', 'uop-core' ) . '</p></td></tr>';
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Give the responsibility', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print who represents whom, and the form that sets up a representative.
	 *
	 * @param Actor    $actor  Account.
	 * @param OrgScope $scope  Organization.
	 * @param array    $person Person as read.
	 * @param string   $search Part of a name to narrow the choice of a representative, or nothing.
	 * @param bool     $active Whether the person is active.
	 * @phpstan-param array<string, mixed> $person
	 */
	private function render_representation( Actor $actor, OrgScope $scope, array $person, string $search, bool $active ): void {
		$permissions = self::permissions();
		$kinds       = self::kinds();
		echo '<h3>' . esc_html__( 'Representation', 'uop-core' ) . '</h3>';
		echo '<p>' . esc_html__( 'Somebody with an account can act for a person, for example a parent for a child. The relationship says who stands to whom how; what the account may do for the person is listed below it.', 'uop-core' ) . '</p>';
		$reasons = array();
		echo '<h4>' . esc_html__( 'Relationships', 'uop-core' ) . '</h4>';
		if ( ! $person['relationships'] ) {
			echo '<p>' . esc_html__( 'No relationship is recorded for this person.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Other person', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Relationship', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $person['relationships'] as $edge ) {
				$kind                          = $kinds[ $edge['type'] ][ $edge['acts'] ? 'acts' : 'is' ] ?? $edge['type'];
				$reasons[ $edge['public_id'] ] = $kinds[ $edge['type'] ]['label'] ?? $edge['type'];
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( $edge['other']['public_id'] ) ) . '">' . esc_html( $edge['other']['name'] ) . '</a></th><td>' . esc_html( $kind ) . '</td><td>';
				if ( $person['may']['revoke'] ) {
					/* translators: 1: name of a person, 2: a sentence that says how the two people stand to each other. */
					echo self::ask_link( $person['public_id'], 'end', array( 'relationship' => $edge['public_id'] ), __( 'End', 'uop-core' ), sprintf( __( 'End the relationship with %1$s: %2$s', 'uop-core' ), $edge['other']['name'], $kind ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ask_link().
				}
				echo '</td></tr>';
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'Ending a relationship also takes away what an account may do because of it.', 'uop-core' ) . '</p>';
		}
		echo '<h4>' . esc_html__( 'Who may act for this person', 'uop-core' ) . '</h4>';
		if ( ! $person['delegations'] ) {
			echo '<p>' . esc_html__( 'Nobody acts for this person.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Who', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'May', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Because of', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Until', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $person['delegations'] as $grant ) {
				if ( is_array( $grant['holder'] ) ) {
					$who  = (string) $grant['holder']['name'];
					$cell = '<a href="' . esc_url( self::url( (string) $grant['holder']['public_id'] ) ) . '">' . esc_html( $who ) . '</a>';
					if ( null !== $grant['account'] ) {
						// The account has the access, whatever the person is called.
						/* translators: %s: login name of a WordPress account. */
						$cell .= ' ' . esc_html( sprintf( __( '(account “%s”)', 'uop-core' ), $grant['account'] ) );
					}
				} else {
					/* translators: %s: login name of a WordPress account. */
					$who  = null === $grant['account'] ? __( 'An account without a person', 'uop-core' ) : sprintf( __( 'Account “%s”, without a person', 'uop-core' ), $grant['account'] );
					$cell = esc_html( $who );
				}
				$what = $this->what( $grant, $permissions );
				echo '<tr><th scope="row">' . $cell . '</th><td>' . esc_html( $what ) . '</td><td>' . esc_html( null === $grant['relationship'] ? '–' : ( $reasons[ $grant['relationship'] ] ?? __( 'A relationship that has ended', 'uop-core' ) ) ) . '</td><td>' . esc_html( $this->last_day( $grant['valid_to'] ) ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts three lines above.
				if ( $person['may']['revoke'] ) {
					/* translators: 1: what an account may do for a person, 2: name of the person or account that may do it. */
					echo self::ask_link( $person['public_id'], 'revoke', array( 'delegation' => $grant['public_id'] ), __( 'Take away', 'uop-core' ), sprintf( __( 'Take away “%1$s” from %2$s', 'uop-core' ), $what, $who ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ask_link().
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $person['represents'] ) {
			echo '<h4>' . esc_html__( 'This person acts for', 'uop-core' ) . '</h4>';
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'For whom', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'May', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Until', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $person['represents'] as $grant ) {
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( (string) $grant['subject']['public_id'] ) ) . '">' . esc_html( (string) $grant['subject']['name'] ) . '</a></th><td>' . esc_html( $this->what( $grant, $permissions ) ) . '</td><td>' . esc_html( $this->last_day( $grant['valid_to'] ) ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'To take one of these away, open the page of the person it is for.', 'uop-core' ) . '</p>';
		}
		if ( ! $person['may']['delegate'] || ! $active ) {
			return;
		}
		echo '<h4 id="uop-represent">' . esc_html__( 'Set up a representative', 'uop-core' ) . '</h4>';
		if ( ! $person['may']['represent'] ) {
			// ADR 315 no. 4: a representative reaches data up to the highest protection level; nobody hands out more than they hold.
			echo '<p>' . esc_html__( 'A representative can see data of the person up to the protection level “medical”. Only an account whose own responsibility reaches that level sets one up. Ask somebody with such a responsibility, or an administrator of the website.', 'uop-core' ) . '</p>';
			return;
		}
		try {
			$candidates = $this->reading->people( $actor, $scope, $search, null, true );
		} catch ( AccessDeniedException | InvalidArgumentException ) {
			$candidates = array(
				'items'       => array(),
				'next_cursor' => null,
				'names'       => false,
			);
		}
		// A choice names the account that gets the access. Without the login name (the account is gone, or the reader may not see it) there is none.
		$choice = array_filter( $candidates['items'], static fn ( array $item ): bool => $item['public_id'] !== $person['public_id'] && null !== $item['name'] && null !== $item['login'] && '' !== $item['login'] );
		if ( null !== $candidates['next_cursor'] || '' !== $search ) {
			// More people with an account than one list holds: the list is narrowed by a part of the name.
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) . '#uop-represent' ) . '" role="search"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="person" value="' . esc_attr( $person['public_id'] ) . '">';
			echo '<p><label for="uop-represent-search">' . esc_html__( 'Narrow the list of people by name', 'uop-core' ) . '</label> <input type="search" id="uop-represent-search" name="s" value="' . esc_attr( $search ) . '" maxlength="100"> <button type="submit" class="button">' . esc_html__( 'Search', 'uop-core' ) . '</button></p></form>';
		}
		if ( ! $choice ) {
			echo '<p>' . esc_html__( 'No other person with an account was found. Whoever is to represent this person has to be entered as a person and linked to an account first.', 'uop-core' ) . '</p>';
			return;
		}
		$kept = $this->kept( 'represent' );
		// The address of the form keeps the narrowed list: a refused entry comes back with the person chosen from it.
		$this->open_form( $person['public_id'], 'represent', $search );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-represent-person">' . esc_html__( 'Person who represents', 'uop-core' ) . '</label></th><td><select id="uop-represent-person" name="representative" aria-describedby="uop-represent-person-help" required>';
		if ( $kept && ! in_array( $kept['representative'], array_column( $choice, 'public_id' ), true ) ) {
			// Whoever was chosen is not offered any more. The first entry would be somebody else.
			self::choose_again();
		}
		foreach ( $choice as $item ) {
			// The account gets the access. Its login name stands next to the name: anybody who edits people can change
			// a name, nobody changes a login name. It also tells two people of one name apart.
			/* translators: 1: name of a person, 2: login name of the WordPress account of that person. */
			$label = sprintf( __( '%1$s (account “%2$s”)', 'uop-core' ), (string) $item['name'], (string) $item['login'] );
			echo '<option value="' . esc_attr( $item['public_id'] ) . '"' . selected( $item['public_id'], $kept['representative'] ?? '', false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description" id="uop-represent-person-help">' . esc_html__( 'Only people with an account are listed, each with the login name of that account. The account gets the access, so check that it is the right one. Nobody sets up their own account as a representative.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-represent-type">' . esc_html__( 'Relationship', 'uop-core' ) . '</label></th><td><select id="uop-represent-type" name="type">';
		foreach ( $kinds as $key => $kind ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $kept['type'] ?? '', false ) . '>' . esc_html( $kind['label'] ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'The account of that person may', 'uop-core' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'The account of that person may', 'uop-core' ) . '</legend>';
		foreach ( $permissions as $key => $label ) {
			$ticked = $kept ? in_array( $key, explode( ',', $kept['permissions'] ), true ) : 'profile_view' !== $key;
			echo '<label><input type="checkbox" name="permissions[]" value="' . esc_attr( $key ) . '"' . checked( $ticked, true, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</fieldset></td></tr></tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Set up the representative', 'uop-core' ) . '</button></p></form>';
	}

	/**
	 * Print the entry of a list that stands for no choice, as the chosen one: the browser and the service refuse it.
	 */
	private static function choose_again(): void {
		echo '<option value="" selected>' . esc_html__( 'Choose again', 'uop-core' ) . '</option>';
	}

	/**
	 * Tell events of the same title apart by their number.
	 *
	 * @param array $titles Titles by post.
	 * @phpstan-param array<int, string> $titles
	 * @return array<int, string>
	 */
	private static function distinct( array $titles ): array {
		$count = array_count_values( $titles );
		foreach ( $titles as $post_id => $title ) {
			if ( $count[ $title ] > 1 ) {
				/* translators: 1: title of an event, 2: number of the event. */
				$titles[ $post_id ] = sprintf( __( '%1$s (event no. %2$d)', 'uop-core' ), $title, $post_id );
			}
		}
		return $titles;
	}

	/**
	 * Say what a delegation allows, and where when it is for one event only.
	 *
	 * @param array $grant       Delegation as read.
	 * @param array $permissions Names of the permission sets.
	 * @phpstan-param array<string, mixed>  $grant
	 * @phpstan-param array<string, string> $permissions
	 * @return string
	 */
	private function what( array $grant, array $permissions ): string {
		$what = $permissions[ $grant['permission'] ] ?? (string) $grant['permission'];
		if ( 'event' !== $grant['scope_type'] ) {
			return $what;
		}
		/* translators: 1: what an account may do for a person, 2: title of an event. */
		return sprintf( __( '%1$s (only for %2$s)', 'uop-core' ), $what, self::event_title( (int) $grant['scope_id'] ) );
	}

	/**
	 * Events of the organization that the account of the reader manages, newest change first.
	 *
	 * @param OrgScope $scope Organization.
	 * @return array<int, string> Titles by post.
	 */
	private function events( OrgScope $scope ): array {
		$query  = new \WP_Query(
			array(
				'post_type'           => EventPostType::TYPE,
				'post_status'         => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page'      => 100,
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
				'uop_manageable'      => true,
			)
		);
		$events = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post && $this->directory->organization_of( $post->ID ) === $scope->id ) {
				$events[ (int) $post->ID ] = self::event_title( (int) $post->ID );
			}
		}
		return self::distinct( $events );
	}

	/**
	 * Title of an event for a list.
	 *
	 * @param int $post_id Post of the event.
	 * @return string
	 */
	private static function event_title( int $post_id ): string {
		$post = get_post( $post_id );
		// The title as stored: no filter of a theme or another plugin adds to it here.
		$title = $post instanceof \WP_Post && EventPostType::TYPE === $post->post_type ? trim( wp_strip_all_tags( $post->post_title ) ) : '';
		/* translators: %d: number of an event whose title cannot be shown. */
		return '' === $title ? sprintf( __( 'Event no. %d', 'uop-core' ), $post_id ) : $title;
	}

	/**
	 * Write the last day of a period the way the website writes dates.
	 *
	 * @param mixed $valid_to First moment after the period in UTC, or null for "until withdrawn".
	 * @return string
	 */
	private function last_day( $valid_to ): string {
		if ( ! is_string( $valid_to ) ) {
			return __( 'Until withdrawn', 'uop-core' );
		}
		$end = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $valid_to, new \DateTimeZone( 'UTC' ) );
		if ( ! $end ) {
			return $valid_to . ' UTC';
		}
		$day = wp_date( (string) get_option( 'date_format' ), $end->getTimestamp() - 1 );
		if ( false === $day ) {
			return $valid_to . ' UTC';
		}
		/* translators: %s: a date. */
		return $valid_to <= SqlTime::now( $this->clock ) ? sprintf( __( '%s (over)', 'uop-core' ), $day ) : $day;
	}

	/**
	 * Write the first day of a period the way the website writes dates.
	 *
	 * @param string $valid_from First moment of the period in UTC.
	 * @return string
	 */
	private function first_day( string $valid_from ): string {
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $valid_from, new \DateTimeZone( 'UTC' ) );
		$day   = $start ? wp_date( (string) get_option( 'date_format' ), $start->getTimestamp() ) : false;
		return false === $day ? $valid_from . ' UTC' : $day;
	}

	/**
	 * Name of a person for a list or heading.
	 *
	 * @param mixed $name Name, or null when the reader does not get it.
	 * @return string
	 */
	private static function name( $name ): string {
		return is_string( $name ) && '' !== $name ? $name : __( '(name not shown)', 'uop-core' );
	}

	/**
	 * Open a signed form for one step. It is sent to this page itself, which receives it in receive().
	 *
	 * @param string $person Person the step is for; nothing for a new person.
	 * @param string $step   Step the form asks for.
	 * @param string $search Part of a name the list on the page is narrowed by; nothing for the whole list.
	 */
	private function open_form( string $person, string $step, string $search = '' ): void {
		$address = self::url( $person );
		echo '<form method="post" action="' . esc_url( '' === $search ? $address : add_query_arg( 's', rawurlencode( $search ), $address ) ) . '">';
		echo '<input type="hidden" name="person" value="' . esc_attr( $person ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		// Written here instead of by wp_nonce_field(): the page has several forms, and that function gives every field the same id.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $person ) ) . '">';
	}

	/**
	 * Names of the roles a responsibility can have.
	 *
	 * @return array<string, string>
	 */
	private static function roles(): array {
		return array(
			'org_manager'   => __( 'Org Manager', 'uop-core' ),
			'event_manager' => __( 'Event Manager', 'uop-core' ),
			'staff'         => __( 'Staff', 'uop-core' ),
			'viewer'        => __( 'Viewer', 'uop-core' ),
		);
	}

	/**
	 * Names of the protection levels.
	 *
	 * @return array<string, string>
	 */
	private static function ceilings(): array {
		return array(
			'public'    => __( 'Public', 'uop-core' ),
			'internal'  => __( 'Internal', 'uop-core' ),
			'personal'  => __( 'Personal', 'uop-core' ),
			'sensitive' => __( 'Sensitive', 'uop-core' ),
			'medical'   => __( 'Medical', 'uop-core' ),
		);
	}

	/**
	 * What an account can be allowed to do for a person.
	 *
	 * @return array<string, string>
	 */
	private static function permissions(): array {
		return array(
			'registration_manage' => __( 'Register the person for events and manage these registrations', 'uop-core' ),
			'profile_edit'        => __( 'Change the profile of the person', 'uop-core' ),
			'profile_view'        => __( 'See the profile of the person', 'uop-core' ),
		);
	}

	/**
	 * The kinds of relationship: their name, and what each says about the person shown, seen from either side.
	 *
	 * @return array<string, array{label: string, acts: string, is: string}>
	 */
	private static function kinds(): array {
		return array(
			'guardian_of'       => array(
				'label' => __( 'Parent or guardian', 'uop-core' ),
				'acts'  => __( 'This person is parent or guardian of the person named.', 'uop-core' ),
				'is'    => __( 'The person named is parent or guardian of this person.', 'uop-core' ),
			),
			'representative_of' => array(
				'label' => __( 'Representative', 'uop-core' ),
				'acts'  => __( 'This person represents the person named.', 'uop-core' ),
				'is'    => __( 'The person named represents this person.', 'uop-core' ),
			),
		);
	}

	/**
	 * Texts of the notices.
	 *
	 * @return array<string, string>
	 */
	private static function notices(): array {
		return array(
			'created'         => __( 'The person was added. Set up account and representation below.', 'uop-core' ),
			'saved'           => __( 'Name and address were saved.', 'uop-core' ),
			'unchanged'       => __( 'Nothing was changed: name and address are stored like this already.', 'uop-core' ),
			'linked'          => __( 'The account was linked to the person.', 'uop-core' ),
			'unlinked'        => __( 'The link to the account was removed.', 'uop-core' ),
			'assigned'        => __( 'The responsibility was given.', 'uop-core' ),
			'unassigned'      => __( 'The responsibility was withdrawn.', 'uop-core' ),
			'represented'     => __( 'The representative was set up.', 'uop-core' ),
			'ended'           => __( 'The relationship was ended. What an account could do because of it was taken away.', 'uop-core' ),
			'revoked'         => __( 'This was taken away from the account.', 'uop-core' ),
			'denied'          => __( 'You are not allowed to change this. Nothing was changed.', 'uop-core' ),
			'unavailable'     => __( 'This person is not available.', 'uop-core' ),
			'stale'           => __( 'Somebody else changed the person in the meantime. The page shows name and address as they are now. Check them and save again.', 'uop-core' ),
			'name'            => __( 'Enter a name of at most 191 characters. Nothing was changed.', 'uop-core' ),
			'email'           => __( 'This e-mail address is not valid. Nothing was changed.', 'uop-core' ),
			'account'         => __( 'No account with this login name or e-mail address was found. Nothing was changed.', 'uop-core' ),
			'account_taken'   => __( 'This account is linked to another person of the organization. Nothing was changed.', 'uop-core' ),
			'own_account'     => __( 'Nobody sets this up or takes it away for their own account. Somebody else who manages the organization has to do it. Nothing was changed.', 'uop-core' ),
			'linked_already'  => __( 'This person is linked to an account already, or is not active. Nothing was changed.', 'uop-core' ),
			'no_account'      => __( 'This person has no account. Link an account first. Nothing was changed.', 'uop-core' ),
			'has_assignments' => __( 'This account still has responsibilities. Withdraw all of them first; then the link can be removed. Nothing was changed.', 'uop-core' ),
			'outlast'         => __( 'Your own responsibility has a last day. A responsibility you give ends on that day at the latest. Nothing was changed.', 'uop-core' ),
			'ceiling_role'    => __( 'This role does not reach data above the level “personal”. Nothing was changed.', 'uop-core' ),
			'ceiling'         => __( 'You cannot give a higher protection level than your own. Nothing was changed.', 'uop-core' ),
			'event'           => __( 'This event does not belong to the organization. Nothing was changed.', 'uop-core' ),
			'until'           => __( 'The last day has to be today or later. Nothing was changed.', 'uop-core' ),
			'representation'  => __( 'Choose another person as the representative, a relationship and at least one thing the account may do. Nothing was changed.', 'uop-core' ),
			'representative'  => __( 'The person chosen as the representative has no account any more. Nothing was changed.', 'uop-core' ),
			'gone'            => __( 'This does not exist any more. Nothing was changed.', 'uop-core' ),
			'invalid'         => __( 'The entry could not be read. Nothing was changed.', 'uop-core' ),
			'failed'          => __( 'Saving failed. Nothing was changed. Try again later.', 'uop-core' ),
		);
	}
}

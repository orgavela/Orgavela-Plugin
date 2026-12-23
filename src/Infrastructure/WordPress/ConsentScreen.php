<?php
/**
 * The page "Consent texts" of the administration.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Consent\ConsentService;
use UOP\Application\Policy\Actor;
use UOP\Application\Query\ConsentReadService;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\DatabaseException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The texts people agree to: one page for the list, one for a single consent text and its versions (ADR 320).
 *
 * The page decides nothing. Every step goes to the service, and what the service refuses changes nothing.
 * The page works without scripts.
 */
final class ConsentScreen {
	/**
	 * Name of the page in the address.
	 */
	public const PAGE = 'uop-consents';

	/**
	 * Name of the form action.
	 */
	public const ACTION = 'uop_consent_save';

	/**
	 * What the services say when they refuse, and the notice shown for it.
	 */
	private const REFUSALS = array(
		'Consent text management denied.'      => 'denied',
		'A consent text with this key exists.' => 'key_taken',
		'The organization has the highest number of consent texts.' => 'limit',
		'The organization is not active.'      => 'organization',
		'Consent text unavailable.'            => 'unavailable',
		'Stale consent text.'                  => 'stale',
		'The consent text has not changed.'    => 'same_text',
		'Invalid consent key.'                 => 'key',
		'Invalid consent title.'               => 'title',
		'Invalid consent text.'                => 'text',
	);

	/**
	 * Notices that report a change; every other notice reports that nothing changed.
	 */
	private const DONE = array( 'created', 'renamed', 'published', 'archived', 'restored' );

	/**
	 * Fields a form of this page can send as one line of text. The text of a version is read on its own.
	 */
	private const LINES = array( 'step', 'consent', 'key', 'title', 'version', 'template', 'content' );

	/**
	 * Outcome of an entry that was refused in this request; the page shows it with what was entered.
	 *
	 * @var array{notice: string, consent: string}|null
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
	 * @param ConsentReadService $reading  Reads consent texts.
	 * @param ConsentService     $consents Creates consent texts and publishes versions.
	 * @param Clock              $clock    Time.
	 */
	public function __construct( private ConsentReadService $reading, private ConsentService $consents, private Clock $clock ) {}

	/** Attach the page to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), AdminMenu::AT_CONSENTS );
	}

	/** Put the page below the menu of the plugin. What an account may do on it is decided when the page is opened. */
	public function add_page(): void {
		$hook = add_submenu_page( AdminMenu::PAGE, __( 'Consent texts', 'uop-core' ), __( 'Consent texts', 'uop-core' ), 'uop_manage_privacy', self::PAGE, array( $this, 'render' ) );
		// The page receives its own forms before WordPress prints anything: a step that worked leads on, a refused entry is shown with what was entered.
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( $this, 'receive' ) );
		}
	}

	/**
	 * Address of the page for one consent text, or of the list.
	 *
	 * @param string $consent Consent text; nothing for the list.
	 * @return string
	 */
	public static function url( string $consent = '' ): string {
		$query = array( 'page' => self::PAGE );
		if ( '' !== $consent ) {
			$query['consent'] = $consent;
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/** Receive a form of this page, hand the step to the service, and lead on or keep a refused entry for the page. */
	public function receive(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$consent = isset( $_POST['consent'] ) && is_scalar( $_POST['consent'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['consent'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the next line, with the consent text in the name.
		check_admin_referer( self::ACTION . '_' . $consent );
		$input     = array();
		$malformed = false;
		foreach ( self::LINES as $name ) {
			$malformed = $malformed || ( isset( $_POST[ $name ] ) && ! is_scalar( $_POST[ $name ] ) );
			// Title and text are stored as they were written. Nothing is taken out here: the service refuses markup, control characters and a title of several lines, and a refused entry is not a changed one. Every output is escaped.
			$input[ $name ] = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? FormText::entered( wp_unslash( (string) $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above.
		}
		$outcome = $malformed ? array(
			'notice'  => 'invalid',
			'consent' => '',
		) : $this->process( get_current_user_id(), $input );
		// A refused entry stays: the page is printed in this request, with the message and with everything that was
		// entered. A text of many lines is not lost because it held one character too many. Also when somebody else
		// published a version in the meantime: the list of versions below the form shows that version.
		if ( ! $malformed && in_array( $input['step'], array( 'create', 'rename', 'publish' ), true ) && ! in_array( $outcome['notice'], array_merge( self::DONE, array( 'unchanged', 'unavailable' ) ), true ) ) {
			$this->outcome = $outcome;
			$this->entered = FormText::kept( $input );
			return;
		}
		// A consent text created from a prepared one opens with that text filled in, ready to be read and published.
		// The seal of the notice is made for the whole address, so the name of the prepared text is part of it.
		$more = 'created' === $outcome['notice'] && isset( Catalog::consents()[ $input['template'] ] ) ? array( 'template' => $input['template'] ) : array();
		wp_safe_redirect( StepNotice::to( self::url( $outcome['consent'] ), self::PAGE, $outcome['notice'], $more ) );
		exit;
	}

	/**
	 * Carry out one step for one account and name the notice to show.
	 *
	 * @param int   $account Account of WordPress that sent the form.
	 * @param array $input   Fields of the form, as text.
	 * @phpstan-param array<string, string> $input
	 * @return array{notice: string, consent: string} Name of the notice, and the consent text whose page shows it; nothing for the list.
	 */
	public function process( int $account, array $input ): array {
		$actor = new Actor( $account );
		$text  = static fn ( string $name ): string => (string) ( $input[ $name ] ?? '' );
		$now   = SqlTime::now( $this->clock );
		$home  = (int) get_option( 'uop_default_organization_id', 0 );
		$shown = '';
		$list  = array(
			'notice'  => 'unavailable',
			'consent' => '',
		);
		if ( $home < 1 ) {
			return $list;
		}
		$scope = new OrgScope( $home );
		try {
			$step = $text( 'step' );
			if ( 'create' === $step ) {
				$created = $this->consents->create( $actor, $scope, $text( 'key' ), $text( 'title' ), $now, CorrelationId::generate() );
				return array(
					'notice'  => 'created',
					'consent' => $created->to_string(),
				);
			}
			try {
				$uuid = PublicId::from_string( $text( 'consent' ) );
			} catch ( InvalidArgumentException ) {
				return $list;
			}
			// Read first, as this account: who may not manage consent texts learns nothing about one.
			if ( null === $this->reading->definition( $actor, $scope, $uuid ) ) {
				return $list;
			}
			$shown = $uuid->to_string();
			if ( 'rename' === $step ) {
				$notice = $this->consents->rename( $actor, $scope, $uuid, $text( 'title' ), $now, CorrelationId::generate() ) ? 'renamed' : 'unchanged';
			} elseif ( 'publish' === $step && 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $text( 'version' ) ) ) {
				// A number is digits and nothing else: "1abc" is not version 1.
				$notice = 'invalid';
			} elseif ( 'publish' === $step ) {
				$this->consents->publish( $actor, $scope, $uuid, (int) $text( 'version' ), $text( 'content' ), $now, CorrelationId::generate() );
				$notice = 'published';
			} elseif ( 'archive' === $step || 'restore' === $step ) {
				$done   = $this->consents->archive( $actor, $scope, $uuid, 'archive' === $step, $now, CorrelationId::generate() );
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
			'notice'  => $notice,
			'consent' => $shown,
		);
	}

	/** Print the page. */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The address only says what to show; every change is a signed form.
		$consent  = isset( $_GET['consent'] ) && is_scalar( $_GET['consent'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['consent'] ) ) : '';
		$notice   = StepNotice::shown( self::PAGE );
		$template = isset( $_GET['template'] ) && is_scalar( $_GET['template'] ) ? sanitize_key( wp_unslash( (string) $_GET['template'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $this->outcome ) {
			// A refused entry is shown on the page it was sent from, whatever the address says.
			$consent  = $this->outcome['consent'];
			$notice   = $this->outcome['notice'];
			$template = '';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Consent texts', 'uop-core' ) . '</h1>';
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
		if ( '' === $consent ) {
			$this->render_list( $actor, $scope, $template );
		} else {
			$this->render_consent( $actor, $scope, $consent, $template );
		}
		echo '</div>';
	}

	/**
	 * Print the list of consent texts, the form that adds one and the prepared texts.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param string   $template Key of a prepared consent text that fills the form, or nothing.
	 */
	private function render_list( Actor $actor, OrgScope $scope, string $template ): void {
		$list = $this->reading->may_manage( $actor, $scope ) ? $this->reading->definitions( $actor, $scope ) : null;
		if ( null === $list ) {
			echo '<p>' . esc_html__( 'Consent texts are for accounts that manage the privacy settings of the whole organization. This account does not.', 'uop-core' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'A consent text is what a person agrees to in a form, for example to photos. Every change of the text is a new version; the versions before it stay, so that it can always be shown what somebody agreed to.', 'uop-core' ) . '</p>';
		if ( ! $list ) {
			echo '<p>' . esc_html__( 'No consent text has been created yet.', 'uop-core' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Consent texts of the organization', 'uop-core' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Title', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Key', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'State', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Current version', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'Published forms with an older version', 'uop-core' ) . '</th></tr></thead><tbody>';
			foreach ( $list as $item ) {
				echo '<tr><th scope="row"><a href="' . esc_url( self::url( $item['public_id'] ) ) . '">' . esc_html( FormText::literal( $item['title'] ) ) . ' <span class="screen-reader-text">(' . esc_html( $item['key'] ) . ')</span></a></th>';
				echo '<td><code>' . esc_html( $item['key'] ) . '</code></td>';
				echo '<td>' . esc_html( self::states()[ $item['status'] ] ?? $item['status'] ) . '</td>';
				/* translators: 1: number of a version, 2: date and time. */
				echo '<td>' . esc_html( null === $item['version'] ? '–' : sprintf( __( 'Version %1$d of %2$s', 'uop-core' ), $item['version'], self::moment( (string) $item['published_at'] ) ) ) . '</td>';
				/* translators: %d: number of forms. */
				echo '<td>' . esc_html( $item['forms_more'] ? sprintf( __( 'at least %d', 'uop-core' ), $item['forms_behind'] ) : ( 0 === $item['forms_behind'] ? '–' : (string) $item['forms_behind'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$catalog  = Catalog::consents();
		$prepared = $catalog[ $template ] ?? null;
		echo '<h2 id="uop-consent-new">' . esc_html__( 'Add a consent text', 'uop-core' ) . '</h2>';
		echo '<p>' . esc_html__( 'First the consent text gets a key and a title. On the next page you write its text and publish the first version.', 'uop-core' ) . '</p>';
		// What a refused entry said comes back into the form.
		$kept = null !== $this->outcome && 'create' === ( $this->entered['step'] ?? '' ) ? $this->entered : null;
		$this->open_form( '', 'create' );
		echo '<input type="hidden" name="template" value="' . esc_attr( $kept['template'] ?? ( null === $prepared ? '' : $template ) ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="uop-consent-key">' . esc_html__( 'Key', 'uop-core' ) . '</label></th><td><input type="text" id="uop-consent-key" name="key" value="' . esc_attr( FormText::literal( $kept['key'] ?? ( null === $prepared ? '' : $template ) ) ) . '" maxlength="100" pattern="[a-z][a-z0-9_]*" title="' . esc_attr__( 'Lower-case letters, digits and underscores, beginning with a letter', 'uop-core' ) . '" required aria-describedby="uop-consent-key-help" class="regular-text code"><p class="description" id="uop-consent-key-help">' . esc_html__( 'Lower-case letters, digits and underscores, beginning with a letter. The key cannot be changed later.', 'uop-core' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="uop-consent-title">' . esc_html__( 'Title', 'uop-core' ) . '</label></th><td><input type="text" id="uop-consent-title" name="title" value="' . esc_attr( FormText::literal( $kept['title'] ?? $prepared['title'] ?? '' ) ) . '" maxlength="191" required class="regular-text"></td></tr>';
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Add the consent text', 'uop-core' ) . '</button></p></form>';
		$open = array_diff_key( $catalog, array_flip( array_column( $list, 'key' ) ) );
		if ( $open ) {
			echo '<h2>' . esc_html__( 'Prepared consent texts', 'uop-core' ) . '</h2>';
			echo '<p>' . esc_html__( 'Choosing a prepared text fills in the form above, and after adding it the text itself. A prepared text is a starting point and not legal advice: read it, adapt it to your organization and have it checked before you publish it.', 'uop-core' ) . '</p><ul>';
			foreach ( $open as $key => $entry ) {
				echo '<li><a href="' . esc_url( add_query_arg( 'template', $key, self::url() ) . '#uop-consent-new' ) . '">' . esc_html( $entry['title'] ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Print one consent text with its versions and the forms that change it.
	 *
	 * @param Actor    $actor    Account.
	 * @param OrgScope $scope    Organization.
	 * @param string   $id       Consent text, as the address names it.
	 * @param string   $template Key of a prepared text for the first version, or nothing.
	 */
	private function render_consent( Actor $actor, OrgScope $scope, string $id, string $template ): void {
		try {
			$item = $this->reading->definition( $actor, $scope, PublicId::from_string( $id ) );
		} catch ( InvalidArgumentException ) {
			$item = null;
		}
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to all consent texts', 'uop-core' ) . '</a></p>';
		if ( null === $item ) {
			echo '<p>' . esc_html__( 'This consent text is not available.', 'uop-core' ) . '</p>';
			return;
		}
		$archived = 'archived' === $item['status'];
		echo '<h2>' . esc_html( FormText::literal( $item['title'] ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Key', 'uop-core' ) . ': <code>' . esc_html( $item['key'] ) . '</code> · ' . esc_html__( 'State', 'uop-core' ) . ': ' . esc_html( self::states()[ $item['status'] ] ?? $item['status'] ) . '</p>';
		if ( $item['forms_behind'] > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'These published forms still show an older version of this text. A form shows the current version once it is published again.', 'uop-core' ) . '</p>';
			if ( $item['forms'] ) {
				echo '<ul>';
				foreach ( $item['forms'] as $form ) {
					/* translators: 1: title of a form, 2: number of a version. */
					$shows = esc_html( sprintf( __( '%1$s (shows version %2$d)', 'uop-core' ), FormText::literal( $form['title'] ), $form['version'] ) );
					// Publishing the form again is the next step, so the way there is offered to who can take it.
					echo '<li>' . ( current_user_can( 'uop_manage_forms' ) ? '<a href="' . esc_url( FormScreen::url( $form['form'] ) ) . '">' . $shows . '</a>' : $shows ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped three lines above.
				}
				echo '</ul>';
			} else {
				/* translators: %d: number of forms. */
				echo '<p>' . esc_html( sprintf( __( 'Number of forms: %d', 'uop-core' ), $item['forms_behind'] ) ) . '</p>';
			}
			echo '</div>';
		}
		if ( $item['forms_more'] ) {
			/* translators: %d: number of forms. */
			echo '<p>' . esc_html( sprintf( __( 'Only the %d forms published last were looked at. The organization has more published forms, and an older one may show an older version as well.', 'uop-core' ), ConsentReadService::FORMS_CHECKED ) ) . '</p>';
		}
		if ( $archived ) {
			echo '<p>' . esc_html__( 'This consent text is archived. It is not offered for forms, and a form that names it cannot be published. Its versions and every recorded decision stay.', 'uop-core' ) . '</p>';
			$this->open_form( $item['public_id'], 'restore' );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Take the consent text back into use', 'uop-core' ) . '</button></p></form>';
		} else {
			// What a refused entry said comes back into the form it was sent from.
			$step = null === $this->outcome ? '' : ( $this->entered['step'] ?? '' );
			$this->open_form( $item['public_id'], 'rename' );
			echo '<p><label for="uop-consent-title">' . esc_html__( 'Title', 'uop-core' ) . '</label> <input type="text" id="uop-consent-title" name="title" value="' . esc_attr( FormText::literal( 'rename' === $step ? $this->entered['title'] : $item['title'] ) ) . '" maxlength="191" required class="regular-text"> <button type="submit" class="button">' . esc_html__( 'Save the title', 'uop-core' ) . '</button></p></form>';
			$current = $item['versions'][0]['content'] ?? '';
			$draft   = '' === $current ? ( Catalog::consents()[ $template ]['text'] ?? '' ) : $current;
			if ( 'publish' === $step ) {
				$draft = $this->entered['content'];
			}
			echo '<h2>' . esc_html( 0 === $item['version'] ? __( 'Publish the first version', 'uop-core' ) : __( 'Publish a new version', 'uop-core' ) ) . '</h2>';
			if ( 0 === $item['version'] ) {
				echo '<p>' . esc_html__( 'This consent text has no version yet. It can be used in a form once the first version is published.', 'uop-core' ) . '</p>';
			}
			$this->open_form( $item['public_id'], 'publish' );
			echo '<input type="hidden" name="version" value="' . esc_attr( (string) $item['version'] ) . '">';
			echo '<p><label for="uop-consent-content">' . esc_html__( 'Text of the consent', 'uop-core' ) . '</label><br><textarea id="uop-consent-content" name="content" rows="12" class="large-text" required aria-describedby="uop-consent-content-help">' . esc_textarea( $draft ) . '</textarea></p>';
			/* translators: 1: smallest number of characters, 2: largest number of bytes. */
			echo '<p class="description" id="uop-consent-content-help">' . esc_html( sprintf( __( 'Plain text with paragraphs, at least %1$d characters and at most %2$d bytes. No formatting and no angle brackets: the text is shown exactly as you write it. A published version cannot be changed or deleted; a correction is a new version.', 'uop-core' ), ConsentRules::MIN_LENGTH, ConsentRules::MAX_BYTES ) ) . '</p>';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Publish this version', 'uop-core' ) . '</button></p></form>';
		}
		if ( $item['versions'] ) {
			echo '<h2>' . esc_html__( 'Versions', 'uop-core' ) . '</h2>';
			foreach ( $item['versions'] as $version ) {
				/* translators: 1: number of a version, 2: date and time. */
				$summary = sprintf( __( 'Version %1$d of %2$s', 'uop-core' ), $version['version'], self::moment( $version['published_at'] ) );
				if ( $version['current'] ) {
					$summary .= ' · ' . __( 'current version', 'uop-core' );
				}
				echo '<details' . ( $version['current'] ? ' open' : '' ) . '><summary>' . esc_html( $summary ) . '</summary>';
				/* translators: %s: login name of an account. */
				echo '<p>' . esc_html( null === $version['published_by'] ? __( 'Published by an account that no longer exists.', 'uop-core' ) : sprintf( __( 'Published by the account “%s”.', 'uop-core' ), $version['published_by'] ) ) . ' ';
				/* translators: %s: fingerprint of a text, a row of letters and digits. */
				echo esc_html( sprintf( __( 'Fingerprint of the text (SHA-256): %s', 'uop-core' ), $version['fingerprint'] ) ) . '</p>';
				if ( ! $version['intact'] ) {
					echo '<p><strong>' . esc_html__( 'The stored text does not match its fingerprint. It was changed outside the plugin after it was published.', 'uop-core' ) . '</strong></p>';
				}
				echo '<div style="white-space:pre-wrap;max-width:50em;padding:0.5em 1em;border-left:4px solid #c3c4c7;">' . esc_html( FormText::literal( $version['content'] ) ) . '</div></details>';
			}
		}
		if ( ! $archived ) {
			echo '<h2>' . esc_html__( 'Archive', 'uop-core' ) . '</h2><p>' . esc_html__( 'An archived consent text is not offered for forms, and a form that names it cannot be published. Published forms keep the version they show. Its versions and every recorded decision stay, and the consent text can be taken back into use.', 'uop-core' ) . '</p>';
			$this->open_form( $item['public_id'], 'archive' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Archive the consent text', 'uop-core' ) . '</button></p></form>';
		}
	}

	/**
	 * Write a moment stored in UTC the way the website writes dates and times.
	 *
	 * @param string $utc Moment as YYYY-MM-DD HH:MM:SS in UTC.
	 * @return string
	 */
	private static function moment( string $utc ): string {
		$moment = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		$text   = $moment ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $moment->getTimestamp() ) : false;
		return false === $text ? $utc . ' UTC' : $text;
	}

	/**
	 * Open a signed form for one step.
	 *
	 * @param string $consent Consent text the step is for; nothing for a new one.
	 * @param string $step    Step the form asks for.
	 */
	private function open_form( string $consent, string $step ): void {
		echo '<form method="post" action="' . esc_url( self::url( $consent ) ) . '">';
		echo '<input type="hidden" name="consent" value="' . esc_attr( $consent ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		// Written here instead of by wp_nonce_field(): the page has several forms, and that function gives every field the same id.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $consent ) ) . '">';
	}

	/**
	 * Names of the states of a consent text.
	 *
	 * @return array<string, string>
	 */
	private static function states(): array {
		return array(
			'draft'    => __( 'No version yet', 'uop-core' ),
			'active'   => __( 'Active', 'uop-core' ),
			'archived' => __( 'Archived', 'uop-core' ),
		);
	}

	/**
	 * Texts of the notices.
	 *
	 * @return array<string, string>
	 */
	private static function notices(): array {
		return array(
			'created'      => __( 'The consent text was added. Write its text below and publish the first version.', 'uop-core' ),
			'renamed'      => __( 'The title was saved.', 'uop-core' ),
			'published'    => __( 'The version was published and is now the current one. Published forms keep the version they show until they are published again.', 'uop-core' ),
			'unchanged'    => __( 'Nothing was changed: it is stored like this already.', 'uop-core' ),
			'archived'     => __( 'The consent text was archived.', 'uop-core' ),
			'restored'     => __( 'The consent text is in use again.', 'uop-core' ),
			'denied'       => __( 'You are not allowed to change this. Nothing was changed.', 'uop-core' ),
			'key_taken'    => __( 'The organization already has a consent text with this key, possibly an archived one. Nothing was changed.', 'uop-core' ),
			'organization' => __( 'The organization is archived. It gets no new consent texts and no new versions.', 'uop-core' ),
			'limit'        => __( 'The organization has 200 consent texts, archived ones included. That is the highest number. Nothing was changed.', 'uop-core' ),
			'unavailable'  => __( 'This consent text is not available.', 'uop-core' ),
			'stale'        => __( 'Somebody else published a version in the meantime. Read it below and publish again if your text is still needed. Nothing was changed.', 'uop-core' ),
			'same_text'    => __( 'This is the text of the current version. Nothing was published.', 'uop-core' ),
			'key'          => __( 'Enter a key of lower-case letters, digits and underscores that begins with a letter.', 'uop-core' ),
			'title'        => __( 'Enter a title of at most 191 characters in one line that shows something. Nothing was changed.', 'uop-core' ),
			'text'         => __( 'The text has to be plain text of at least 20 characters with something that shows, without angle brackets and without tabs or other control characters. Nothing was published.', 'uop-core' ),
			'invalid'      => __( 'The entry could not be read. Nothing was changed.', 'uop-core' ),
			'failed'       => __( 'Saving failed. Nothing was changed. Try again later.', 'uop-core' ),
		);
	}
}

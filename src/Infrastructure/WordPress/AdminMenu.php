<?php
/**
 * The one menu of the plugin in the administration, and its first page.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything the plugin offers in the administration stands under one menu, "OrgaVela" (roadmap 0.3-G,
 * ADR 322 no. 1). Each page adds itself below it and names the right of WordPress it needs; WordPress
 * shows an account only the entries it has the right for. The first page says in a sentence each what
 * the other pages are for.
 *
 * The menu decides nothing. What an account may see or do on a page is decided when the page is opened,
 * by the services behind it.
 */
final class AdminMenu {
	/**
	 * Name of the menu and of its first page in the address.
	 */
	public const PAGE = 'uop-overview';

	/**
	 * Rights of WordPress that open at least one page of the menu.
	 */
	private const RIGHTS = array( 'uop_manage_events', 'uop_view_people', 'uop_manage_forms', 'uop_manage_organization', 'uop_manage_privacy' );

	/**
	 * Places of the pages below the menu: the order in which they add themselves. The list of events is
	 * added by WordPress itself, at the usual place 10, right after the first page. The entry for a new
	 * event follows at the same place: of two callbacks at one place, the one attached later runs later,
	 * and WordPress attaches its own before any plugin is loaded.
	 */
	public const AT_OVERVIEW = 9;
	public const AT_NEW      = 10;
	public const AT_EVENT    = 11;
	public const AT_PEOPLE   = 12;
	public const AT_FORMS    = 13;
	public const AT_FIELDS   = 14;
	public const AT_CONSENTS = 15;

	/** Attach the menu to WordPress. */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), self::AT_OVERVIEW );
		add_action( 'admin_menu', array( $this, 'add_new_event' ), self::AT_NEW );
		// For every page of the menu: the notice about a step leaves the address once it was shown.
		add_filter( 'removable_query_args', array( StepNotice::class, 'forget' ) );
	}

	/**
	 * Put the menu and its first page into the administration, for an account that can open one of the pages.
	 *
	 * An account without any of the rights sees no menu. The first page needs nothing but being signed in:
	 * it shows only links, and only those the account has the right for. For an account without a right the
	 * page is made known without a menu: whoever kept its address from the time of a responsibility reads
	 * there that the account has none, instead of the answer of WordPress that the page does not exist
	 * (second review of 0.3-G, T-05).
	 */
	public function add_menu(): void {
		if ( ! self::opens_something() ) {
			add_submenu_page( '', 'OrgaVela', '', 'read', self::PAGE, array( $this, 'render' ) );
			// A page without a menu has no name WordPress could put into the title of the browser window.
			add_filter( 'admin_title', array( $this, 'title' ), 10, 2 );
			return;
		}
		add_menu_page( 'OrgaVela', 'OrgaVela', 'read', self::PAGE, array( $this, 'render' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( self::PAGE, __( 'Overview', 'uop-core' ), __( 'Overview', 'uop-core' ), 'read', self::PAGE, array( $this, 'render' ) );
	}

	/**
	 * Name the first page in the title of the browser window where WordPress finds no name for it.
	 *
	 * @param mixed $whole Title of the window as WordPress wrote it.
	 * @param mixed $title Name of the page as WordPress found it.
	 * @return mixed
	 */
	public function title( $whole, $title = '' ) {
		global $plugin_page;
		if ( is_string( $whole ) && self::PAGE === $plugin_page && ( ! is_string( $title ) || '' === trim( $title ) ) ) {
			return 'OrgaVela' . ( str_starts_with( $whole, ' ' ) ? '' : ' ' ) . $whole;
		}
		return $whole;
	}

	/**
	 * Add the entry for a new event below the list of events.
	 *
	 * WordPress adds the list of a post type that stands below the menu of a plugin, and nothing for the page
	 * on which a post of that type is written. Its access check then finds no entry for that page and falls
	 * back on "Posts, Add": an account without the right to write posts was refused, although it may create
	 * events (second review of 0.3-G, T-01). With an entry of its own the check finds this menu as the place
	 * of the page and asks for the right of the menu, which every account that sees it has. The right to create
	 * events is asked twice besides: WordPress adds the entry only for an account that has it, and the page
	 * itself asks again; EventPostType::decide() answers from the responsibilities.
	 */
	public function add_new_event(): void {
		$type = get_post_type_object( EventPostType::TYPE );
		if ( ! $type || ! self::opens_something() ) {
			return;
		}
		add_submenu_page( self::PAGE, $type->labels->add_new_item, $type->labels->add_new_item, $type->cap->create_posts, 'post-new.php?post_type=' . EventPostType::TYPE );
	}

	/**
	 * Tell whether the account that is asking has a right for at least one page of the menu.
	 *
	 * @return bool
	 */
	private static function opens_something(): bool {
		foreach ( self::RIGHTS as $right ) {
			if ( current_user_can( $right ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Address of the first page.
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
	}

	/**
	 * The pages of the menu: the right each needs, its address, its name and what it is for.
	 *
	 * @return list<array{right: string, url: string, name: string, about: string}>
	 */
	private static function pages(): array {
		return array(
			array(
				'right' => 'uop_manage_events',
				'url'   => add_query_arg( array( 'post_type' => EventPostType::TYPE ), admin_url( 'edit.php' ) ),
				'name'  => __( 'Events', 'uop-core' ),
				'about' => __( 'Title, text and picture of every event, and whether visitors of the website see it.', 'uop-core' ),
			),
			array(
				'right' => 'uop_manage_events',
				'url'   => EventScreen::url(),
				'name'  => __( 'Registration and dates', 'uop-core' ),
				'about' => __( 'When people can register for an event, with which form, and on which dates it takes place.', 'uop-core' ),
			),
			array(
				'right' => 'uop_view_people',
				'url'   => PersonScreen::url(),
				'name'  => __( 'People', 'uop-core' ),
				'about' => __( 'The people of the organization: name and address, their account, what they are responsible for, and who represents whom.', 'uop-core' ),
			),
			array(
				'right' => 'uop_manage_forms',
				'url'   => FormScreen::url(),
				'name'  => __( 'Forms', 'uop-core' ),
				'about' => __( 'The forms people fill in when they register, and the form for their profile.', 'uop-core' ),
			),
			array(
				'right' => 'uop_manage_organization',
				'url'   => FieldScreen::url(),
				'name'  => __( 'Profile fields', 'uop-core' ),
				'about' => __( 'What the organization asks about every person, and who may see the answers.', 'uop-core' ),
			),
			array(
				'right' => 'uop_manage_privacy',
				'url'   => ConsentScreen::url(),
				'name'  => __( 'Consent texts', 'uop-core' ),
				'about' => __( 'The texts people agree to, each kept in every version that was ever published.', 'uop-core' ),
			),
		);
	}

	/** Print the first page. */
	public function render(): void {
		echo '<div class="wrap"><h1>OrgaVela</h1>';
		if ( (int) get_option( 'uop_default_organization_id', 0 ) < 1 ) {
			wp_admin_notice( __( 'The organization of this website is not set up.', 'uop-core' ), array( 'type' => 'error' ) );
			echo '</div>';
			return;
		}
		$open = array_values( array_filter( self::pages(), static fn ( array $page ): bool => current_user_can( $page['right'] ) ) );
		if ( ! $open ) {
			echo '<p>' . esc_html__( 'This account has no responsibility in OrgaVela. Somebody who manages the organization gives one on the page “People”.', 'uop-core' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'These are the pages of OrgaVela this account can open. What it sees and changes there depends on its responsibilities.', 'uop-core' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Page', 'uop-core' ) . '</th><th scope="col">' . esc_html__( 'What it is for', 'uop-core' ) . '</th></tr></thead><tbody>';
		foreach ( $open as $page ) {
			echo '<tr><th scope="row"><a href="' . esc_url( $page['url'] ) . '">' . esc_html( $page['name'] ) . '</a></th><td>' . esc_html( $page['about'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( current_user_can( 'uop_manage_organization' ) && current_user_can( 'uop_manage_events' ) ) {
			echo '<h2>' . esc_html__( 'Setting up for the first time', 'uop-core' ) . '</h2>';
			echo '<p>' . esc_html__( 'This order saves going back and forth, because each step uses what the one before it made:', 'uop-core' ) . '</p><ol>';
			foreach ( array(
				__( 'Profile fields: decide what you ask about every person.', 'uop-core' ),
				__( 'Consent texts: write and publish the texts people have to agree to.', 'uop-core' ),
				__( 'Forms: build the registration form from fields and consent texts, and publish it.', 'uop-core' ),
				__( 'Events: write the event, then set its registration period, form and dates under “Registration and dates”.', 'uop-core' ),
				__( 'People: enter your team, link their accounts and give them responsibilities.', 'uop-core' ),
			) as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ol>';
		}
		echo '</div>';
	}
}

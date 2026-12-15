<?php
/**
 * One address of the REST interface with everything that is decided before a service is asked.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Rest;

use Closure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An address cannot be described without saying who may use it and what it accepts (F6-06):
 * both are arguments without a default.
 */
final readonly class Endpoint {
	/**
	 * Describe the address.
	 *
	 * The permission check gets the account and the parts of the address and answers yes or no. The handler
	 * gets the account, the parts of the address, the declared parts of the query and the checked body; it
	 * returns the answer, or null when there is nothing to show.
	 *
	 * @param string                                      $method     HTTP method.
	 * @param string                                      $path       Path under /uop/v1, with the parts of the address as named groups.
	 * @param Closure                                     $permission Who may use the address.
	 * @param Closure                                     $handler    What the address does, through a service.
	 * @param bool                                        $hidden     Whether a refused account learns nothing: 404 as for an address without content.
	 * @param array<string, array<string, mixed>>         $parts      Schema of the parts of the address.
	 * @param array<string, array<string, mixed>>         $query      Schema of what the handler gets from the query; it never gets anything else from there.
	 * @param array<string, array<string, mixed>>         $body       Schema of the attributes of the body; a body with any other attribute is refused.
	 * @param array                                       $required   Attributes of the body that have to be there.
	 * @phpstan-param list<string> $required
	 * @param int                                         $status     HTTP status of the answer.
	 * @param array<string, array{0: string, 1: ?string}> $overrides  Refusals of the service that mean something else here.
	 */
	public function __construct(
		public string $method,
		public string $path,
		public Closure $permission,
		public Closure $handler,
		public bool $hidden,
		public array $parts = array(),
		public array $query = array(),
		public array $body = array(),
		public array $required = array(),
		public int $status = 200,
		public array $overrides = array()
	) {}

	/**
	 * Everything the address accepts, in the form WordPress shows to who asks with OPTIONS.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function args(): array {
		$args = array();
		foreach ( $this->parts as $name => $schema ) {
			$args[ $name ] = $schema + array( 'required' => true );
		}
		foreach ( $this->query as $name => $schema ) {
			$args[ $name ] = $schema + array( 'required' => false );
		}
		foreach ( $this->body as $name => $schema ) {
			$args[ $name ] = $schema + array( 'required' => in_array( $name, $this->required, true ) );
		}
		return $args;
	}
}

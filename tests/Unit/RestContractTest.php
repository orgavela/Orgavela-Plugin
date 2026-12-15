<?php
namespace UOP\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use TypeError;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Infrastructure\Database\DatabaseException;
use UOP\Infrastructure\Rest\{Endpoint, ErrorContract};

/**
 * Roadmap package 0.3-C: the contract of the REST interface, checked without WordPress (ADR 318;
 * evaluation findings F6-05, F6-06, F6-12, F3-08).
 */
final class RestContractTest extends TestCase {
    /**
     * The services behind the addresses, and what they decide with. A refusal thrown in one of these files
     * reaches a caller of the interface and needs its place in the contract.
     */
    private const SERVED = [
        'src/Application/Event/EventService.php',
        'src/Application/Form/FormService.php',
        'src/Application/Query/EventReadService.php',
        'src/Application/Query/FormReadService.php',
        'src/Domain/Events/EventZone.php',
        'src/Domain/Events/OccurrenceWindow.php',
        'src/Domain/Forms/FormSchema.php',
        'src/Domain/Profiles/FieldRules.php',
        'src/Domain/PlainText.php',
        'src/Domain/Conditions/ConditionEngine.php',
        'src/Infrastructure/Database/EventRepository.php',
        'src/Infrastructure/Database/OccurrenceRepository.php',
        'src/Infrastructure/Database/FormRepository.php',
        'src/Core/PublicId.php',
    ];

    /** Refusals of the served files that no address can run into, each with the reason. */
    private const NEVER_SEEN = [
        'Invalid UUID byte length.' => 'bytes come from the database, never from a request',
    ];

    private static function root(): string {
        return dirname(__DIR__, 2);
    }

    /** @return list<Endpoint> */
    private static function endpoints(): array {
        $endpoints = [];
        foreach (self::route_files() as $path) {
            $class = 'UOP\\Infrastructure\\Rest\\' . basename($path, '.php');
            // Describing the addresses asks no service: the classes are built without their dependencies.
            foreach ((new ReflectionClass($class))->newInstanceWithoutConstructor()->endpoints() as $endpoint) $endpoints[] = $endpoint;
        }
        return $endpoints;
    }

    /** @return list<string> */
    private static function route_files(): array {
        $files = glob(self::root() . '/src/Infrastructure/Rest/*Routes.php');
        self::assertNotEmpty($files);
        return $files;
    }

    public function test_each_status_has_one_meaning_and_one_code(): void {
        self::assertSame([
            'invalid_request' => [400, 'uop_invalid_request'],
            'unauthenticated' => [401, 'uop_unauthenticated'],
            'forbidden' => [403, 'uop_forbidden'],
            'not_found' => [404, 'uop_not_found'],
            'conflict' => [409, 'uop_conflict'],
            'unprocessable' => [422, 'uop_unprocessable'],
            'rate_limited' => [429, 'uop_rate_limited'],
            'internal' => [500, 'uop_internal'],
            'unavailable' => [503, 'uop_unavailable'],
        ], ErrorContract::KINDS);
    }

    /** F6-05: a refused permission is 403 and never a conflict, whatever the refusal says. */
    public function test_a_failure_is_classified_by_what_it_is(): void {
        self::assertSame(['forbidden', null], ErrorContract::classify(new AccessDeniedException('Event access denied.')));
        self::assertSame(['forbidden', null], ErrorContract::classify(new AccessDeniedException('Stale event settings version.')));
        self::assertSame(['forbidden', null], ErrorContract::classify(new AccessDeniedException('Form unavailable.'), ['Form unavailable.' => ['unprocessable', 'form_unavailable']]));
        self::assertSame(['conflict', 'stale_version'], ErrorContract::classify(new ConflictException('Stale event settings version.')));
        self::assertSame(['conflict', null], ErrorContract::classify(new ConflictException('A refusal nobody listed.')));
        self::assertSame(['unprocessable', 'date_order'], ErrorContract::classify(new InvalidArgumentException('A date has to end after it begins.')));
        self::assertSame(['unprocessable', null], ErrorContract::classify(new InvalidArgumentException('A refusal nobody listed.')));
        self::assertSame(['not_found', null], ErrorContract::classify(new RuntimeException('Date unavailable.')));
        self::assertSame(['unprocessable', 'form_unavailable'], ErrorContract::classify(new RuntimeException('Form unavailable.'), ['Form unavailable.' => ['unprocessable', 'form_unavailable']]));
        // A failure of the database is no fault of the request, and says so even with the text of a refusal.
        self::assertSame(['unavailable', null], ErrorContract::classify(new DatabaseException('Date unavailable.')));
        // What nobody foresaw is an internal error, whatever it says.
        self::assertSame(['internal', null], ErrorContract::classify(new RuntimeException('A failure nobody listed.')));
        self::assertSame(['internal', null], ErrorContract::classify(new LogicException('Date unavailable.')));
        self::assertSame(['internal', null], ErrorContract::classify(new TypeError('Stale event settings version.')));
    }

    /** F3-08: every refusal a served service can give has its place in the contract, and the contract lists nothing stale. */
    public function test_every_refusal_of_the_served_services_has_its_place(): void {
        $thrown = [];
        foreach (self::SERVED as $file) {
            $path = self::root() . '/' . $file;
            self::assertFileExists($path);
            $code = '';
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
                $code .= is_array($token) ? $token[1] : $token;
            }
            $all = preg_match_all('/\bthrow\s+new\s/', $code);
            $literal = preg_match_all('/\bthrow\s+new\s+\\\\?(\w+)\(\s*\'([^\'\\\\]+)\'\s*\)\s*;/', $code, $matches, PREG_SET_ORDER);
            self::assertSame($all, $literal, $file . ' throws something whose text is not fixed. The contract can place fixed refusals only.');
            foreach ($matches as $match) $thrown[$match[2]][] = $match[1];
        }
        self::assertGreaterThan(70, count($thrown));
        // A served file decides with rules of other files. Their refusals reach the caller just the same.
        $followed = 0;
        foreach (self::SERVED as $file) {
            preg_match_all('/^use\s+UOP\\\\(Domain\\\\[\w\\\\]+);$/m', (string) file_get_contents(self::root() . '/' . $file), $uses);
            foreach ($uses[1] as $class) {
                $used = 'src/' . str_replace('\\', '/', $class) . '.php';
                if ('src/Domain/Organization/OrgScope.php' === $used) continue; // Built from what the database and the settings hold, never from a request.
                self::assertContains($used, self::SERVED, $file . ' decides with ' . $used . '. List it in SERVED, so that its refusals get their place in the contract.');
                ++$followed;
            }
        }
        self::assertGreaterThan(10, $followed);
        foreach ($thrown as $message => $classes) {
            $classes = array_unique($classes);
            if ($classes === ['AccessDeniedException']) {
                self::assertArrayNotHasKey($message, ErrorContract::REFUSALS, 'A refused permission needs no entry: it is 403.');
                continue;
            }
            if (isset(self::NEVER_SEEN[$message])) {
                self::assertArrayNotHasKey($message, ErrorContract::REFUSALS);
                continue;
            }
            self::assertArrayHasKey($message, ErrorContract::REFUSALS, 'A served service refuses with "' . $message . '". Say in ErrorContract::REFUSALS what that means for a caller.');
            [$kind, $reason] = ErrorContract::REFUSALS[$message];
            self::assertArrayHasKey($kind, ErrorContract::KINDS);
            foreach ($classes as $class) {
                // The kind of error fits what was thrown: a conflict stays a conflict, and no refusal turns into a missing right.
                $possible = match ($class) {
                    'ConflictException' => ['conflict'],
                    'InvalidArgumentException' => ['unprocessable', 'conflict'],
                    'RuntimeException' => ['not_found', 'unprocessable', 'internal'],
                    default => [],
                };
                self::assertContains($kind, $possible, '"' . $message . '" is thrown as ' . $class . ' and listed as ' . $kind . '.');
            }
            if ('internal' === $kind || 'not_found' === $kind) self::assertNull($reason, 'Nothing is said about "' . $message . '".');
            else self::assertMatchesRegularExpression('/^[a-z]+(?:_[a-z]+)*$/D', (string) $reason, 'A caller can do something about "' . $message . '" and needs the reason.');
        }
        self::assertSame([], array_values(array_diff(array_keys(ErrorContract::REFUSALS), array_keys($thrown))), 'The contract lists a refusal no served service gives any more.');
        self::assertSame([], array_values(array_diff(array_keys(self::NEVER_SEEN), array_keys($thrown))));
        foreach (ErrorContract::OWN_REASONS as $reason) self::assertMatchesRegularExpression('/^[a-z]+(?:_[a-z]+)*$/D', $reason);
    }

    /** The list above stays complete: a class of routes uses services of the listed files only. */
    public function test_the_routes_use_nothing_but_the_served_services(): void {
        $served = array_map(static fn(string $file): string => 'UOP\\' . str_replace('/', '\\', substr($file, 4, -4)), self::SERVED);
        $checked = 0;
        foreach (self::route_files() as $path) {
            $code = (string) file_get_contents($path);
            self::assertGreaterThan(0, preg_match_all('/^use\s+(UOP\\\\[\w\\\\]+);$/m', $code, $uses));
            foreach ($uses[1] as $class) {
                if (!preg_match('/\\\\(?:Application\\\\(?:Event|Form|Identity|Profile|Query)|Domain|Infrastructure\\\\Database)\\\\/', $class)) continue;
                if (in_array($class, ['UOP\\Application\\Event\\EventPosts', 'UOP\\Domain\\Organization\\OrgScope', 'UOP\\Infrastructure\\Database\\EventDirectory'], true)) continue; // Throw nothing a request can cause.
                self::assertContains($class, $served, basename($path) . ' uses ' . $class . '. List its file in SERVED, so that its refusals get their place in the contract.');
                ++$checked;
            }
            // Outside a class of routes nothing announces an address, and a class of routes announces through the description alone.
            self::assertStringNotContainsString('register_rest_route', $code);
            // No route reads the request itself: what it gets was checked before.
            self::assertDoesNotMatchRegularExpression('/WP_REST_Request|\$_(?:GET|POST|REQUEST|SERVER|COOKIE)|get_current_user_id|wp_get_current_user|current_user_can|php:\/\/input/', $code);
            // The time comes from the clock; a route that changes something reads it there.
            self::assertStringContainsString('SqlTime::now( $this->clock )', $code);
        }
        self::assertGreaterThan(4, $checked);
        foreach (['EventDirectory.php', 'EventPosts.php'] as $silent) {
            $path = glob(self::root() . '/src/*/*/' . $silent);
            self::assertCount(1, $path);
            self::assertStringNotContainsString('throw new', (string) file_get_contents($path[0]));
        }
        $announcing = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains((string) file_get_contents($file->getPathname()), 'register_rest_route')) $announcing[] = $file->getFilename();
        }
        self::assertSame(['RestApi.php'], $announcing, 'Every address goes through the one place that checks the right and reads the request strictly.');
    }

    /** F6-06: an address says who may use it and what it accepts; a body cannot stand in for a part of the address. */
    public function test_every_address_is_described_completely(): void {
        $endpoints = self::endpoints();
        self::assertGreaterThanOrEqual(12, count($endpoints));
        $seen = [];
        foreach ($endpoints as $endpoint) {
            $name = $endpoint->method . ' ' . $endpoint->path;
            self::assertNotContains($name, $seen, $name . ' is described twice.');
            $seen[] = $name;
            self::assertContains($endpoint->method, ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], $name);
            self::assertStringStartsWith('/', $endpoint->path);
            preg_match_all('/\(\?P<(\w+)>/', $endpoint->path, $groups);
            self::assertSame($groups[1], array_keys($endpoint->parts), $name . ' has to describe exactly the parts of its address.');
            // An address that names one thing does not tell a refused account whether the thing exists.
            if ($groups[1]) self::assertTrue($endpoint->hidden, $name . ' names an object and has to be hidden.');
            self::assertSame([], array_intersect(array_keys($endpoint->body), array_keys($endpoint->parts)), $name . ': an attribute of the body is called like a part of the address.');
            self::assertSame([], array_intersect(array_keys($endpoint->query), array_keys($endpoint->parts)), $name);
            self::assertSame([], array_intersect(array_keys($endpoint->query), array_keys($endpoint->body)), $name);
            self::assertSame([], array_diff($endpoint->required, array_keys($endpoint->body)), $name . ' requires an attribute it does not describe.');
            if (in_array($endpoint->method, ['GET', 'DELETE'], true)) self::assertSame([], $endpoint->body, $name . ' takes no body.');
            else {
                self::assertNotEmpty($endpoint->body, $name . ' changes something and has to say what it accepts.');
                self::assertSame([], $endpoint->query, $name);
            }
            foreach ($endpoint->parts + $endpoint->query + $endpoint->body as $attribute => $schema) {
                self::assertMatchesRegularExpression('/^[a-z]+(?:_[a-z]+)*$/D', (string) $attribute, $name);
                self::assertNotEmpty($schema['description'] ?? '', $name . ': ' . $attribute . ' has no description.');
                foreach ((array) ($schema['type'] ?? []) as $type) self::assertContains($type, ['string', 'integer', 'boolean', 'null', 'object', 'array'], $name . ': ' . $attribute);
                self::assertNotEmpty($schema['type'] ?? null, $name . ': ' . $attribute . ' has no type.');
                // Nothing of the caller decides who acts, for whom, or when.
                self::assertDoesNotMatchRegularExpression('/^(?:actor|account|user|user_id|organization|organization_id|scope|now|utc_now|correlation|correlation_id)$/', (string) $attribute, $name);
            }
            foreach ($endpoint->query as $attribute => $schema) self::assertSame('string', $schema['type'], $name . ': a part of the query is text.');
            foreach ($endpoint->overrides as $message => $meaning) {
                self::assertArrayHasKey($message, ErrorContract::REFUSALS, $name);
                self::assertArrayHasKey($meaning[0], ErrorContract::KINDS, $name);
                self::assertContains($meaning[1], ErrorContract::OWN_REASONS, $name);
            }
            $args = $endpoint->args();
            self::assertSame(array_keys($endpoint->parts + $endpoint->query + $endpoint->body), array_keys($args));
            foreach ($args as $attribute => $schema) self::assertSame(isset($endpoint->parts[$attribute]) || in_array($attribute, $endpoint->required, true), $schema['required'], $name . ': ' . $attribute);
        }
    }

    /** A request says what it means: no value is read as another type than it has. */
    public function test_a_value_has_the_type_it_was_sent_with(): void {
        $accepted = [
            [3, 'integer'], [0, 'integer'], ['3', 'string'], ['', 'string'], [true, 'boolean'], [false, 'boolean'], [null, 'null'],
            [null, ['string', 'null']], ['x', ['string', 'null']], [[], 'object'], [['a' => 1], 'object'], [[], 'array'], [[1, 2], 'array'],
        ];
        foreach ($accepted as [$value, $type]) self::assertTrue(ErrorContract::strict($value, ['type' => $type]), json_encode($value) . ' as ' . json_encode($type));
        $refused = [
            ['3', 'integer'], [3.0, 'integer'], [3.5, 'integer'], [true, 'integer'], [null, 'integer'], [3, 'string'], [null, 'string'], [[], 'string'],
            [1, 'boolean'], [0, 'boolean'], ['true', 'boolean'], ['false', 'boolean'], [null, 'boolean'], ['', 'null'], [0, 'null'], [false, 'null'],
            [3, ['string', 'null']], [[1, 2], 'object'], [['a' => 1], 'array'], ['{}', 'object'], [1.5, 'number'], ['x', 'text'], ['x', []],
        ];
        foreach ($refused as [$value, $type]) self::assertFalse(ErrorContract::strict($value, ['type' => $type]), json_encode($value) . ' as ' . json_encode($type));
        self::assertFalse(ErrorContract::strict('x', []));
    }

    /** F6-12: what WordPress itself notices at an address of the plugin gets the code of the plugin. */
    public function test_errors_of_wordpress_are_translated_into_the_contract(): void {
        self::assertSame(['invalid_request', 'body'], ErrorContract::foreign('rest_invalid_json', 400));
        self::assertSame(['invalid_request', 'values'], ErrorContract::foreign('rest_invalid_param', 400));
        self::assertSame(['invalid_request', 'attributes'], ErrorContract::foreign('rest_missing_callback_param', 400));
        self::assertSame(['not_found', null], ErrorContract::foreign('rest_no_route', 404));
        self::assertSame(['unauthenticated', null], ErrorContract::foreign('rest_not_logged_in', 401));
        self::assertSame(['forbidden', 'nonce'], ErrorContract::foreign('rest_cookie_invalid_nonce', 403));
        // Anything else keeps its status and gets the code that goes with it.
        self::assertSame(['forbidden', null], ErrorContract::foreign('rest_forbidden', 403));
        self::assertSame(['unauthenticated', null], ErrorContract::foreign('rest_forbidden', 401));
        self::assertSame(['rate_limited', null], ErrorContract::foreign('somebody_elses_limit', 429));
        self::assertSame(['unavailable', null], ErrorContract::foreign('maintenance', 503));
        self::assertSame(['invalid_request', null], ErrorContract::foreign('somebody_elses_refusal', 400));
        self::assertSame(['invalid_request', 'batch'], ErrorContract::foreign('rest_batch_not_allowed', 400));
        // A status the contract has no meaning for is not given another one: the error stays as it came.
        foreach ([402, 405, 406, 410, 413, 415, 451, 501, 502, 504, 200, 302, 0] as $status) self::assertNull(ErrorContract::foreign('anything', $status), (string) $status);
        foreach (ErrorContract::KINDS as $kind => [$status]) self::assertSame([$kind, null], ErrorContract::foreign('anything', $status));
        foreach (['body', 'values', 'attributes', 'nonce', 'batch'] as $reason) self::assertContains($reason, ErrorContract::OWN_REASONS);
    }
}

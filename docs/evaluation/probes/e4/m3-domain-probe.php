<?php
// E4/M3 domain probes (pure PHP, no WordPress). Usage: php domain_probe.php <worktree>
require $argv[1] . '/vendor/autoload.php';
if (!function_exists('wp_json_encode')) { function wp_json_encode($v, $f = 0, $d = 512) { return json_encode($v, $f, $d); } }
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Profiles\FieldRules;

$results = [];
function probe(string $name, callable $fn): void {
    global $results;
    try { $r = $fn(); $out = is_bool($r) ? ($r ? 'true' : 'false') : (is_scalar($r) || null === $r ? var_export($r, true) : json_encode($r)); }
    catch (\Throwable $e) { $out = 'THROWS ' . get_class($e) . ': ' . $e->getMessage(); }
    $results[] = [$name, $out];
    printf("%-78s => %s\n", $name, $out);
}
$e = new ConditionEngine();
$pred = ['source' => 'registration', 'field' => 'a', 'operator' => 'exists'];
$nest = static function (int $depth) use ($pred): array { $n = $pred; for ($i = 0; $i < $depth; $i++) { $n = ['not' => $n]; } return ['schema_version' => 1] + (isset($n['not']) ? $n : ['all' => [$n]]); };

echo "--- Conditions: limits\n";
probe('C01 depth: 8 nested not around predicate (validate)', fn() => $e->validate($nest(8)) ?? 'accepted');
probe('C02 depth: 9 nested not around predicate (validate)', fn() => $e->validate($nest(9)) ?? 'accepted');
probe('C03 depth: 10 nested not', fn() => $e->validate($nest(10)) ?? 'accepted');
probe('C04 group with 25 children', fn() => $e->validate(['schema_version' => 1, 'all' => array_fill(0, 25, $pred)]) ?? 'accepted');
probe('C05 group with 26 children', fn() => $e->validate(['schema_version' => 1, 'all' => array_fill(0, 26, $pred)]) ?? 'accepted');
$big = ['schema_version' => 1, 'all' => array_fill(0, 5, ['any' => array_fill(0, 19, $pred)])]; // 1+5+95 = 101 nodes
probe('C06 101 total nodes', fn() => $e->validate($big) ?? 'accepted');
$ok100 = ['schema_version' => 1, 'all' => array_merge(array_fill(0, 4, ['any' => array_fill(0, 19, $pred)]), [['any' => array_fill(0, 18, $pred)]])]; // 1+5+94=100
probe('C07 100 total nodes', fn() => $e->validate($ok100) ?? 'accepted');
probe('C08 in-list with 101 values', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'in', 'value' => range(1, 101)]]]) ?? 'accepted');
probe('C09 value literal > 1000 bytes', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'eq', 'value' => str_repeat('x', 1001)]]]) ?? 'accepted');
probe('C10 value literal 998 chars', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'eq', 'value' => str_repeat('x', 998)]]]) ?? 'accepted');

echo "--- Conditions: unknown / malformed\n";
foreach (['eval', 'EQ', 'regex', 'contains', '', 'eq ', "eq\n"] as $op) {
    probe('C11 unknown operator ' . json_encode($op), fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => $op, 'value' => 1]]]) ?? 'accepted');
}
probe('C12 operator as array', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => ['eq'], 'value' => 1]]]) ?? 'accepted');
probe('C13 unknown node key xor', fn() => $e->validate(['schema_version' => 1, 'xor' => [$pred]]) ?? 'accepted');
probe('C14 unknown source "user"', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'user', 'field' => 'a', 'operator' => 'exists']]]) ?? 'accepted');
probe('C15 field path traversal a.b', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a.b', 'operator' => 'exists']]]) ?? 'accepted');
probe('C16 schema_version "1" string', fn() => $e->validate(['schema_version' => '1', 'all' => [$pred]]) ?? 'accepted');
probe('C17 missing schema_version', fn() => $e->validate(['all' => [$pred]]) ?? 'accepted');
probe('C18 root predicate (spec lists predicate as node)', fn() => $e->validate(['schema_version' => 1] + $pred) ?? 'accepted');
probe('C19 group with both all and any', fn() => $e->validate(['schema_version' => 1, 'all' => [$pred], 'any' => [$pred]]) ?? 'accepted');
probe('C20 nested child both all+extra', fn() => $e->validate(['schema_version' => 1, 'all' => [['all' => [$pred], 'x' => 1]]]) ?? 'accepted');
probe('C21 child scalar', fn() => $e->validate(['schema_version' => 1, 'all' => ['php']]) ?? 'accepted');
probe('C22 evaluate() with unknown operator', fn() => $e->evaluate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'system', 'value' => 'id']]], ['profile' => ['a' => 1]]));
probe('C23 evaluate() empty AST', fn() => $e->evaluate([], []));
probe('C24 exists with value', fn() => $e->validate(['schema_version' => 1, 'all' => [$pred + ['value' => 1]]]) ?? 'accepted');
probe('C25 eq without value', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'eq']]]) ?? 'accepted');
probe('C26 eq with object-like (assoc) value', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'eq', 'value' => ['k' => 'v']]]]) ?? 'accepted');
probe('C27 lt with string value "abc"', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'lt', 'value' => 'abc']]]) ?? 'accepted');
probe('C28 date_before with non-date value', fn() => $e->validate(['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'a', 'operator' => 'date_before', 'value' => 'tomorrow']]]) ?? 'accepted');
probe('C29 json_decode of broken JSON then validate', function () use ($e) { $d = json_decode('{"schema_version":1,"all":[', true); return $d === null ? 'json_decode=null (caller must reject)' : $e->validate($d); });
probe('C30 broken JSON with JSON_THROW_ON_ERROR', fn() => json_decode('{"schema_version":1,"all":[', true, 64, JSON_THROW_ON_ERROR));

echo "--- Conditions: evaluation semantics\n";
$age = ['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'dob', 'operator' => 'age_lt_at', 'value' => 18, 'context' => 'event.start']]];
probe('E01 age_lt_at 18, dob 2010-10-25, event 2026-10-25T10:00Z', fn() => $e->evaluate($age, ['profile' => ['dob' => '2010-10-25']], ['event.start' => '2026-10-25T10:00:00+00:00']));
probe('E02 same, MISSING event.start context (expect fail-closed false)', fn() => $e->evaluate($age, ['profile' => ['dob' => '2010-10-25']], []));
probe('E03 same, context "garbage"', fn() => $e->evaluate($age, ['profile' => ['dob' => '2010-10-25']], ['event.start' => 'garbage']));
probe('E04 same, context "tomorrow" (relative string)', fn() => $e->evaluate($age, ['profile' => ['dob' => '2010-10-25']], ['event.start' => 'tomorrow']));
probe('E05 dob 2099-01-01 (future), age_lt_at 18', fn() => $e->evaluate($age, ['profile' => ['dob' => '2099-01-01']], ['event.start' => '2026-10-25T10:00:00+00:00']));
probe('E06 dob missing, age_lt_at', fn() => $e->evaluate($age, ['profile' => []], ['event.start' => '2026-10-25T10:00:00+00:00']));
$ageg = $age; $ageg['all'][0]['operator'] = 'age_gte_at';
probe('E07 18th birthday in Berlin: dob 2008-07-01, event 2026-06-30T22:30Z (=07-01 00:30 CEST), age_gte_at 18', fn() => $e->evaluate($ageg, ['profile' => ['dob' => '2008-07-01']], ['event.start' => '2026-06-30T22:30:00+00:00']));
probe('E08 same instant given with local offset 2026-07-01T00:30:00+02:00', fn() => $e->evaluate($ageg, ['profile' => ['dob' => '2008-07-01']], ['event.start' => '2026-07-01T00:30:00+02:00']));
$eq = fn($v) => ['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'n', 'operator' => 'eq', 'value' => $v]]];
probe('E09 eq 5 vs stored "5" (strict types)', fn() => $e->evaluate($eq(5), ['registration' => ['n' => '5']]));
probe('E10 eq true vs stored 1', fn() => $e->evaluate($eq(true), ['registration' => ['n' => 1]]));
$neq = ['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'n', 'operator' => 'neq', 'value' => 'x']]];
$noteq = ['schema_version' => 1, 'not' => ['source' => 'registration', 'field' => 'n', 'operator' => 'eq', 'value' => 'x']];
probe('E11 neq x with field missing', fn() => $e->evaluate($neq, ['registration' => []]));
probe('E12 not(eq x) with field missing', fn() => $e->evaluate($noteq, ['registration' => []]));
probe('E13 in [a,b] with array actual (multiselect) ["a"]', fn() => $e->evaluate(['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'n', 'operator' => 'in', 'value' => ['a', 'b']]]], ['registration' => ['n' => ['a']]]));
probe('E14 lt 10 with actual "9abc"', fn() => $e->evaluate(['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'n', 'operator' => 'lt', 'value' => 10]]], ['registration' => ['n' => '9abc']]));
probe('E15 lt 10 with actual " 9" (leading space numeric)', fn() => $e->evaluate(['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'n', 'operator' => 'lt', 'value' => 10]]], ['registration' => ['n' => ' 9']]));
probe('E16 facts source not array (string)', fn() => $e->evaluate($eq('x'), ['registration' => 'x']));

echo "--- FormSchema: types and exclusions\n";
$form = static fn(array $field): array => ['schema_version' => 1, 'fields' => [$field]];
foreach (FieldRules::types() as $type) {
    $f = ['key' => 'f', 'type' => $type, 'label' => 'L', 'required' => false];
    if (in_array($type, ['select', 'radio', 'multiselect'], true)) { $f['options'] = ['a', 'b']; }
    if ('consent' === $type) { $f['consent_definition_public_id'] = '123e4567-e89b-42d3-a456-426614174000'; }
    probe('F01 allowed type ' . $type, fn() => (new FormSchema())->validate_draft($form($f)) ?? 'accepted');
}
foreach (['html', 'HTML', 'file', 'image', 'signature', 'hidden', 'address', 'calculation', 'group', 'password', 'Text', 'text ', ''] as $type) {
    probe('F02 excluded type ' . json_encode($type), fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => $type, 'label' => 'L', 'required' => false])) ?? 'accepted');
}
probe('F03 unknown property "html"', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'html' => '<b>x</b>'])) ?? 'accepted');
probe('F04 unknown property "default"', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'default' => 'x'])) ?? 'accepted');
probe('F05 server-owned consent_version_public_id in draft', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'consent', 'label' => 'L', 'required' => false, 'consent_definition_public_id' => '123e4567-e89b-42d3-a456-426614174000', 'consent_version_public_id' => '123e4567-e89b-42d3-a456-426614174000'])) ?? 'accepted');
probe('F06 label with script tag (stored raw?)', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => '<script>alert(1)</script>', 'required' => false])) ?? 'accepted (no sanitising, output must escape)');
probe('F07 option with HTML', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'select', 'label' => 'L', 'required' => false, 'options' => ['<img src=x onerror=1>']])) ?? 'accepted (no sanitising, output must escape)');
probe('F08 options as JSON object (assoc)', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'select', 'label' => 'L', 'required' => false, 'options' => ['x' => 'a', 'y' => 'b']])) ?? 'accepted');
probe('F09 101 fields', fn() => (new FormSchema())->validate_draft(['schema_version' => 1, 'fields' => array_map(fn($i) => ['key' => 'f' . $i, 'type' => 'text', 'label' => 'L', 'required' => false], range(1, 101))]) ?? 'accepted');
probe('F10 0 fields', fn() => (new FormSchema())->validate_draft(['schema_version' => 1, 'fields' => []]) ?? 'accepted');
probe('F11 required as "true" string', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => 'true'])) ?? 'accepted');
probe('F12 extra envelope key status', fn() => (new FormSchema())->validate_draft(['schema_version' => 1, 'fields' => [['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false]], 'status' => 'published']) ?? 'accepted');
probe('F13 two consent fields, same definition (later stack rejects)', fn() => (new FormSchema())->validate_draft(['schema_version' => 1, 'fields' => [
    ['key' => 'c1', 'type' => 'consent', 'label' => 'L', 'required' => true, 'consent_definition_public_id' => '123e4567-e89b-42d3-a456-426614174000'],
    ['key' => 'c2', 'type' => 'consent', 'label' => 'L', 'required' => true, 'consent_definition_public_id' => '123e4567-e89b-42d3-a456-426614174000']]]) ?? 'accepted');
probe('F14 profile-source condition on unknown profile field (no cross-check possible)', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => ['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'does_not_exist', 'operator' => 'exists']]]])) ?? 'accepted');
probe('F15 visible_when = scalar string', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => 'true'])) ?? 'accepted');
probe('F16 visible_when = null (isset false)', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => null])) ?? 'accepted');
probe('F17 visible_when = false', fn() => (new FormSchema())->validate_draft($form(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => false])) ?? 'accepted');
// Size bound: 100 fields * 100-node conditions with ~1KB literals.
$heavyPred = ['source' => 'profile', 'field' => 'a', 'operator' => 'eq', 'value' => str_repeat('x', 990)];
$heavyAst = ['schema_version' => 1, 'all' => array_fill(0, 4, ['any' => array_fill(0, 23, $heavyPred)])]; // 1+4+92=97 nodes
$heavy = ['schema_version' => 1, 'fields' => array_map(fn($i) => ['key' => 'f' . $i, 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => $heavyAst], range(1, 100))];
probe('F18 max-size draft accepted? bytes of JSON', function () use ($heavy) { (new FormSchema())->validate_draft($heavy); return 'accepted, ' . strlen(json_encode($heavy)) . ' bytes'; });

echo "--- FieldRules\n";
probe('R01 types()', fn() => implode(',', FieldRules::types()));
probe('R02 retention_class arbitrary string', fn() => FieldRules::validate(['key' => 'a', 'type' => 'text', 'label' => 'L', 'retention_class' => 'anything goes !!']) ?? 'accepted');
probe('R03 sensitivity omitted (default personal)', fn() => FieldRules::validate(['key' => 'a', 'type' => 'text', 'label' => 'L']) ?? 'accepted');
probe('R04 profile field definition of type consent', fn() => FieldRules::validate(['key' => 'a', 'type' => 'consent', 'label' => 'L']) ?? 'accepted');
probe('R05 normalize number float 1.5', fn() => FieldRules::normalize('number', 1.5));
probe('R06 normalize number float 1e-7', fn() => FieldRules::normalize('number', 1e-7));
probe('R07 normalize checkbox null', fn() => FieldRules::normalize('checkbox', null));
probe('R08 normalize text 192 chars', fn() => FieldRules::normalize('text', str_repeat('x', 192)));
probe('R09 normalize multiselect non-list keys', fn() => FieldRules::normalize('multiselect', ['x' => 'a'], ['a']));
probe('R10 normalize multiselect empty array', fn() => FieldRules::normalize('multiselect', [], ['a']));
probe('R11 normalize email with newline', fn() => FieldRules::normalize('email', "a@example.invalid\nBcc: x@example.invalid"));

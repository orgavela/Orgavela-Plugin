<?php
namespace UOP\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UOP\Core\PublicId;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Profiles\FieldRules;

/**
 * Rules of roadmap package 0.3-A without a database: field types and values (M3-01, M3-02), conditions
 * (M3-03, ADR 311 and 312, F3-03, F3-13) and the form of a form (M3-06, M3-07, F3-06, F3-09, P4-F04, P4-F11).
 */
final class M3DomainTest extends TestCase {
    private const BERLIN = ['event.start' => '2030-05-01 10:00:00', 'event.timezone' => 'Europe/Berlin'];

    private static function refused(callable $attempt, string $what): void {
        try { $attempt(); self::fail('Accepted: ' . $what); }
        catch (InvalidArgumentException) { self::assertTrue(true); }
    }

    private static function age(string $operator, int $years): array {
        return ['source' => 'profile', 'field' => 'date_of_birth', 'operator' => $operator, 'value' => $years, 'context' => 'event.start'];
    }

    public function test_v1_type_palette_and_typed_values(): void {
        self::assertCount(11, FieldRules::types());
        self::assertSame([], FieldRules::normalize('text', null));
        self::assertSame([['slot'=>'value_boolean','value'=>0,'ordinal'=>0]], FieldRules::normalize('checkbox', false));
        self::assertSame([['slot'=>'value_string','value'=>'','ordinal'=>0]], FieldRules::normalize('text', ''));
        self::assertSame([['slot'=>'value_date','value'=>'2028-02-29','ordinal'=>0]], FieldRules::normalize('date', '2028-02-29'));
        self::assertSame([['slot'=>'value_decimal','value'=>'0.000001','ordinal'=>0]], FieldRules::normalize('number', '0.000001'));
        self::assertSame([['slot'=>'value_text','value'=>'long','ordinal'=>0]], FieldRules::normalize('textarea', 'long'));
        self::assertSame(
            [['slot'=>'value_string','value'=>'red','ordinal'=>0],['slot'=>'value_string','value'=>'blue','ordinal'=>1]],
            FieldRules::normalize('multiselect', ['red','blue'], ['red','blue'])
        );
    }

    public function test_value_validation_rejects_ambiguous_or_illegal_input(): void {
        $cases = [
            ['checkbox','false',[]],
            ['checkbox',1,[]],
            ['number','1e60',[]],
            ['number','999999999999999.0',[]],
            ['number',true,[]],
            ['date','2027-02-29',[]],
            ['date','tomorrow',[]],
            ['select','hidden',['allowed']],
            ['multiselect',['red','red'],['red']],
            ['multiselect','red',['red']],
            ['consent',true,[]],
            ['email','not-an-email',[]],
            ['phone','call me',[]],
            ['text',str_repeat('a', 192),[]],
            ['text',5,[]],
            ['hidden','x',[]],
        ];
        foreach ($cases as [$type, $value, $choices]) {
            self::refused(static fn() => FieldRules::normalize($type, $value, $choices), $type . ' ' . json_encode($value));
        }
    }

    public function test_definition_rejects_unknown_attributes_and_privacy_flags(): void {
        $valid = ['key'=>'nickname','type'=>'text','label'=>'Nickname','sensitivity'=>'personal','subject_view'=>true,'retention_class'=>'general_registration'];
        FieldRules::validate($valid);
        FieldRules::validate(['key'=>'diet','type'=>'select','label'=>'Diet','options'=>['none','vegan']]);
        foreach ([
            'unknown attribute' => $valid + ['status'=>'active'],
            'flag that is no yes/no' => array_replace($valid, ['subject_view'=>1]),
            'unknown type' => array_replace($valid, ['type'=>'hidden']),
            'unknown class' => array_replace($valid, ['sensitivity'=>'unclassified']),
            // F3-09: the retention class is a name, a consent is no profile field, options are a list.
            'retention class as free text' => array_replace($valid, ['retention_class'=>'Keep for 3 years!']),
            'retention class too long' => array_replace($valid, ['retention_class'=>str_repeat('a', 65)]),
            'consent as profile field' => ['key'=>'photos','type'=>'consent','label'=>'Photos'],
            'options as object' => ['key'=>'diet','type'=>'select','label'=>'Diet','options'=>['a'=>'none','b'=>'vegan']],
            'options on a text field' => array_replace($valid, ['options'=>['a']]),
            'choice without options' => ['key'=>'diet','type'=>'radio','label'=>'Diet'],
            'duplicate option' => ['key'=>'diet','type'=>'radio','label'=>'Diet','options'=>['a','a']],
            'more than 100 options' => ['key'=>'diet','type'=>'radio','label'=>'Diet','options'=>array_map('strval', range(1, 101))],
            'empty label' => array_replace($valid, ['label'=>'  ']),
            'key with capitals' => array_replace($valid, ['key'=>'Nick']),
        ] as $what => $bad) {
            self::refused(static fn() => FieldRules::validate($bad), $what);
        }
    }

    /** ADR 311 no. 2, ADR 312 no. 4, P4-F11: both settings have to say that the date of birth cannot be changed. */
    public function test_the_date_of_birth_for_age_rules_is_entered_by_the_organization_only(): void {
        $safe = ['key'=>'date_of_birth','type'=>'date','label'=>'Date of birth','subject_view'=>true,'subject_edit'=>false,'delegate_edit'=>false];
        FieldRules::validate($safe);
        foreach ([
            'the person may change it' => array_replace($safe, ['subject_edit'=>true]),
            'a delegate may change it' => array_replace($safe, ['delegate_edit'=>true]),
            'it is no date' => array_replace($safe, ['type'=>'text']),
            'nothing is said about changing' => ['key'=>'date_of_birth','type'=>'date','label'=>'Date of birth'],
            'only the person is excluded' => ['key'=>'date_of_birth','type'=>'date','label'=>'Date of birth','subject_edit'=>false],
            'only the delegate is excluded' => ['key'=>'date_of_birth','type'=>'date','label'=>'Date of birth','delegate_edit'=>false],
        ] as $what => $bad) {
            self::refused(static fn() => FieldRules::validate($bad), $what);
        }
        // Every other field keeps the defaults of version 1.
        FieldRules::validate(['key'=>'birthday_wish','type'=>'date','label'=>'Wish']);
    }

    public function test_conditions_age_at_event_and_missing_data(): void {
        $engine = new ConditionEngine();
        $ast = ['schema_version'=>1,'all'=>[
            self::age('age_lt_at', 18),
            ['not'=>['source'=>'registration','field'=>'participant_type','operator'=>'eq','value'=>'staff']],
        ]];
        $context = ['event.start'=>'2026-10-25T10:00:00+00:00','event.timezone'=>'UTC'];
        $facts = ['profile'=>['date_of_birth'=>'2010-10-25'],'registration'=>['participant_type'=>'guest']];
        self::assertTrue($engine->evaluate($ast, $facts, $context));
        $facts['registration']['participant_type'] = 'staff';
        self::assertFalse($engine->evaluate($ast, $facts, $context));
        self::assertFalse($engine->evaluate($ast, ['profile'=>[],'registration'=>[]], $context));
        // A single predicate is a tree of its own (F3-09).
        self::assertTrue($engine->evaluate(['schema_version'=>1] + self::age('age_gte_at', 16), ['profile'=>['date_of_birth'=>'2010-10-25']], $context));
    }

    /** ADR 312, F3-13: an unknown age is never turned into a yes, however the condition is nested. */
    public function test_an_unknown_age_stays_unknown_under_not_any_and_all(): void {
        $engine = new ConditionEngine();
        $under = self::age('age_lt_at', 18);
        $other = ['source'=>'registration','field'=>'nickname','operator'=>'eq','value'=>'known'];
        $negated = ['schema_version'=>1,'not'=>$under];
        $nested = ['schema_version'=>1,'not'=>['any'=>[$under, $other]]];
        $all = ['schema_version'=>1,'all'=>[['not'=>$under], ['not'=>$other]]];
        $twice = ['schema_version'=>1,'not'=>['not'=>['not'=>$under]]];
        foreach ([[], ['date_of_birth'=>null], ['date_of_birth'=>''], ['date_of_birth'=>'not-a-date'], ['date_of_birth'=>'2015-02-30'], ['date_of_birth'=>'2040-01-01'], ['date_of_birth'=>20150101], ['date_of_birth'=>['2015-01-01']]] as $profile) {
            $facts = ['profile'=>$profile,'registration'=>['nickname'=>'other']];
            foreach (['not' => $negated, 'not any' => $nested, 'all of nots' => $all, 'three nots' => $twice] as $shape => $ast) {
                self::assertFalse($engine->evaluate($ast, $facts, self::BERLIN), $shape . ' turned ' . json_encode($profile) . ' into a yes.');
            }
            // "any" is met by its other branch alone; the unknown age adds nothing and takes nothing away.
            self::assertTrue($engine->evaluate(['schema_version'=>1,'any'=>[$under, ['not'=>$other]]], $facts, self::BERLIN));
        }
        $adult = ['profile'=>['date_of_birth'=>'2000-01-01'],'registration'=>[]];
        $child = ['profile'=>['date_of_birth'=>'2015-01-01'],'registration'=>[]];
        self::assertTrue($engine->evaluate($negated, $adult, self::BERLIN));
        self::assertFalse($engine->evaluate($negated, $child, self::BERLIN));
        self::assertTrue($engine->evaluate($twice, $adult, self::BERLIN));
    }

    /** F3-03: without the start of the event or its time zone there is no age, and "now" is never used instead. */
    public function test_an_age_rule_needs_the_start_and_the_time_zone_of_the_event(): void {
        $engine = new ConditionEngine();
        $facts = ['profile'=>['date_of_birth'=>'1990-01-01'],'registration'=>[]];
        $adult = ['schema_version'=>1,'all'=>[self::age('age_gte_at', 18)]];
        $not_minor = ['schema_version'=>1,'not'=>self::age('age_lt_at', 18)];
        self::assertTrue($engine->evaluate($adult, $facts, self::BERLIN));
        foreach ([
            'no context' => [],
            'no start' => ['event.timezone'=>'Europe/Berlin'],
            'no time zone' => ['event.start'=>'2030-05-01 10:00:00'],
            'empty start' => ['event.start'=>'','event.timezone'=>'Europe/Berlin'],
            'relative start' => ['event.start'=>'tomorrow','event.timezone'=>'Europe/Berlin'],
            'start "now"' => ['event.start'=>'now','event.timezone'=>'Europe/Berlin'],
            'date without time' => ['event.start'=>'2030-05-01','event.timezone'=>'Europe/Berlin'],
            'day that does not exist' => ['event.start'=>'2030-02-30 10:00:00','event.timezone'=>'Europe/Berlin'],
            'offset as time zone' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>'+02:00'],
            'unknown time zone' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>'Europe/Nowhere'],
            'abbreviation as time zone' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>'CEST'],
        ] as $what => $context) {
            self::assertFalse($engine->evaluate($adult, $facts, $context), $what);
            self::assertFalse($engine->evaluate($not_minor, $facts, $context), $what . ', negated');
        }
    }

    /** F3-03: the age counts on the day of the event where the event takes place. */
    public function test_the_age_is_counted_in_the_time_zone_of_the_event(): void {
        $engine = new ConditionEngine();
        $adult = ['schema_version'=>1,'all'=>[self::age('age_gte_at', 18)]];
        $minor = ['schema_version'=>1,'all'=>[self::age('age_lt_at', 18)]];
        $born = ['profile'=>['date_of_birth'=>'2012-07-01'],'registration'=>[]];
        // 00:30 on the 18th birthday in Berlin is still the day before in UTC.
        $berlin = ['event.start'=>'2030-06-30 22:30:00','event.timezone'=>'Europe/Berlin'];
        self::assertTrue($engine->evaluate($adult, $born, $berlin));
        self::assertFalse($engine->evaluate($minor, $born, $berlin));
        // The same moment given with an offset.
        self::assertTrue($engine->evaluate($adult, $born, ['event.start'=>'2030-07-01T00:30:00+02:00','event.timezone'=>'Europe/Berlin']));
        // The same moment is still 30 June in New York: not yet 18 there.
        $new_york = ['event.start'=>'2030-06-30 22:30:00','event.timezone'=>'America/New_York'];
        self::assertFalse($engine->evaluate($adult, $born, $new_york));
        self::assertTrue($engine->evaluate($minor, $born, $new_york));
        // Late evening of the birthday in Auckland is the morning of the same day in UTC.
        self::assertTrue($engine->evaluate($adult, $born, ['event.start'=>'2030-06-30 12:30:00','event.timezone'=>'Pacific/Auckland']));
        // The evening before the birthday.
        self::assertFalse($engine->evaluate($adult, $born, ['event.start'=>'2030-06-30 21:59:59','event.timezone'=>'Europe/Berlin']));
        // Born on 29 February: the birthday is 1 March in a year without that day.
        $leap = ['profile'=>['date_of_birth'=>'2012-02-29'],'registration'=>[]];
        self::assertFalse($engine->evaluate($adult, $leap, ['event.start'=>'2030-02-28 12:00:00','event.timezone'=>'Europe/Berlin']));
        self::assertTrue($engine->evaluate($adult, $leap, ['event.start'=>'2030-03-01 12:00:00','event.timezone'=>'Europe/Berlin']));
        self::assertTrue($engine->evaluate(['schema_version'=>1,'all'=>[self::age('age_gte_at', 16)]], $leap, ['event.start'=>'2028-02-29 12:00:00','event.timezone'=>'Europe/Berlin']));
        // Born on the day of the event: age 0. Born the day after: unknown.
        $zero = ['schema_version'=>1,'all'=>[self::age('age_lt_at', 1)]];
        self::assertTrue($engine->evaluate($zero, ['profile'=>['date_of_birth'=>'2030-05-01']], self::BERLIN));
        self::assertFalse($engine->evaluate($zero, ['profile'=>['date_of_birth'=>'2030-05-02']], self::BERLIN));
    }

    /** ADR 311 no. 1, ADR 312 no. 3: an age rule reads the date of birth of the profile and nothing else. */
    public function test_age_operator_only_accepts_reserved_authoritative_profile_field(): void {
        $engine = new ConditionEngine();
        $engine->validate(['schema_version'=>1,'not'=>self::age('age_gte_at', 18)]);
        foreach ([
            'field of the registration' => array_replace(self::age('age_gte_at', 18), ['source'=>'registration']),
            'another profile field' => array_replace(self::age('age_gte_at', 18), ['field'=>'birthday']),
            'no context' => array_diff_key(self::age('age_lt_at', 18), ['context'=>1]),
            'another context' => array_replace(self::age('age_lt_at', 18), ['context'=>'now']),
            'negative age' => self::age('age_lt_at', -1),
            'age over 150' => self::age('age_lt_at', 151),
            'age as text' => array_replace(self::age('age_lt_at', 18), ['value'=>'18']),
            'context on another operator' => ['source'=>'profile','field'=>'date_of_birth','operator'=>'exists','context'=>'event.start'],
        ] as $what => $condition) {
            self::refused(static fn() => $engine->validate(['schema_version'=>1,'not'=>$condition]), $what);
        }
    }

    /** F3-09: a comparison with a value that is not there says nothing, in whichever way it is written. */
    public function test_a_comparison_without_a_value_is_unknown_and_exists_or_empty_decide(): void {
        $engine = new ConditionEngine();
        $facts = ['profile'=>[],'registration'=>['empty_text'=>'','none'=>null,'no_choice'=>[]]];
        $field = static fn(string $key, string $operator, mixed $value): array => ['source'=>'registration','field'=>$key,'operator'=>$operator,'value'=>$value];
        foreach (['missing', 'empty_text', 'none', 'no_choice'] as $key) {
            foreach ([['eq','x'], ['neq','x'], ['in',['x']], ['not_in',['x']], ['lt',5], ['gte',5], ['date_before','2030-01-01'], ['date_after','2030-01-01']] as [$operator, $value]) {
                self::assertFalse($engine->evaluate(['schema_version'=>1,'all'=>[$field($key, $operator, $value)]], $facts), $key . ' ' . $operator);
                self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>$field($key, $operator, $value)], $facts), $key . ' not ' . $operator);
            }
            self::assertTrue($engine->evaluate(['schema_version'=>1,'source'=>'registration','field'=>$key,'operator'=>'empty'], $facts), $key);
            self::assertFalse($engine->evaluate(['schema_version'=>1,'source'=>'registration','field'=>$key,'operator'=>'exists'], $facts), $key);
            self::assertTrue($engine->evaluate(['schema_version'=>1,'not'=>['source'=>'registration','field'=>$key,'operator'=>'exists']], $facts), $key);
        }
    }

    public function test_every_operator_with_a_value_that_is_there(): void {
        $engine = new ConditionEngine();
        $facts = ['profile'=>['born'=>'2010-05-01'],'registration'=>['type'=>'guest','count'=>'12.500000','whole'=>3,'agree'=>false,'meals'=>['lunch','dinner'],'word'=>'abc']];
        $is = static fn(string $key, string $operator, mixed $value = null, string $source = 'registration'): bool
            => $engine->evaluate(['schema_version'=>1,'all'=>[array_filter(['source'=>$source,'field'=>$key,'operator'=>$operator,'value'=>$value], static fn($item): bool => null !== $item)]], $facts);
        self::assertTrue($is('type', 'eq', 'guest'));
        self::assertFalse($is('type', 'eq', 'staff'));
        self::assertTrue($is('type', 'neq', 'staff'));
        self::assertFalse($is('type', 'neq', 'guest'));
        self::assertTrue($is('type', 'in', ['staff','guest']));
        self::assertFalse($is('type', 'not_in', ['staff','guest']));
        self::assertTrue($is('type', 'not_in', ['staff']));
        // A stored decimal equals the number, and a stored "no" is a value.
        self::assertTrue($is('count', 'eq', 12.5));
        self::assertTrue($is('whole', 'eq', 3));
        self::assertFalse($is('count', 'eq', '12.5'));
        self::assertTrue($is('agree', 'eq', false));
        self::assertTrue($is('agree', 'exists'));
        self::assertFalse($is('agree', 'eq', 0));
        self::assertTrue($is('count', 'gt', 12));
        self::assertTrue($is('count', 'lte', 12.5));
        self::assertFalse($is('count', 'lt', 12.5));
        self::assertTrue($is('whole', 'gte', 3));
        // Several chosen values: one of them in the list is enough; none of them for "not_in".
        self::assertTrue($is('meals', 'in', ['dinner','breakfast']));
        self::assertFalse($is('meals', 'in', ['breakfast']));
        self::assertTrue($is('meals', 'not_in', ['breakfast']));
        self::assertFalse($is('meals', 'not_in', ['lunch']));
        self::assertFalse($is('meals', 'eq', 'lunch'));
        self::assertTrue($is('born', 'date_before', '2010-05-02', 'profile'));
        self::assertFalse($is('born', 'date_before', '2010-05-01', 'profile'));
        self::assertTrue($is('born', 'date_after', '2010-04-30', 'profile'));
        // A value that cannot be compared says nothing, also under "not".
        self::assertFalse($is('word', 'lt', 5));
        self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>['source'=>'registration','field'=>'word','operator'=>'lt','value'=>5]], $facts));
        self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>['source'=>'registration','field'=>'word','operator'=>'date_before','value'=>'2030-01-01']], $facts));
        self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>['source'=>'registration','field'=>'agree','operator'=>'gt','value'=>-1]], $facts));
    }

    public function test_ast_schema_and_operator_fail_closed(): void {
        $engine = new ConditionEngine();
        $exists = ['source'=>'profile','field'=>'a','operator'=>'exists'];
        $deep = $exists;
        for ($i = 0; $i < 9; ++$i) $deep = ['not'=>$deep];
        $limit = $exists;
        for ($i = 0; $i < 8; ++$i) $limit = ['not'=>$limit];
        $engine->validate(['schema_version'=>1] + $limit);
        $engine->validate(['schema_version'=>1,'all'=>array_fill(0, 25, $exists)]);
        $engine->validate(['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>array_map('strval', range(1, 100))]);
        foreach ([
            'empty group' => ['schema_version'=>1,'all'=>[]],
            'other schema version' => ['schema_version'=>2,'all'=>[$exists]],
            'no schema version' => ['all'=>[$exists]],
            'schema version as text' => ['schema_version'=>'1','all'=>[$exists]],
            'unknown operator' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'eval'],
            'operator in capitals' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'EQ','value'=>1],
            'unknown property' => ['schema_version'=>1,'not'=>$exists + ['php'=>'system']],
            'unknown node' => ['schema_version'=>1,'xor'=>[$exists]],
            'unknown source' => ['schema_version'=>1,'source'=>'request','field'=>'a','operator'=>'exists'],
            'field with a path' => ['schema_version'=>1,'source'=>'profile','field'=>'a.b','operator'=>'exists'],
            'two nodes in one' => ['schema_version'=>1,'all'=>[$exists],'any'=>[$exists]],
            'group and predicate' => ['schema_version'=>1,'all'=>[$exists]] + $exists,
            'child that is no node' => ['schema_version'=>1,'all'=>['exists']],
            'group as object' => ['schema_version'=>1,'all'=>['a'=>$exists]],
            'nine levels' => ['schema_version'=>1] + $deep,
            '26 children' => ['schema_version'=>1,'all'=>array_fill(0, 26, $exists)],
            '101 nodes' => ['schema_version'=>1,'all'=>array_fill(0, 4, ['any'=>array_fill(0, 25, $exists)])],
            'value on exists' => ['schema_version'=>1,'all'=>[$exists + ['value'=>1]]],
            'eq without value' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'eq'],
            'eq with a list' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'eq','value'=>['x']],
            'eq with nothing' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'eq','value'=>null],
            'in with a single value' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>'x'],
            'in with an empty list' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>[]],
            'in with 101 values' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>array_map('strval', range(1, 101))],
            'in with a nested list' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>[['x']]],
            'in with an object' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'in','value'=>['k'=>'x']],
            // F3-09: the value has to fit the operator.
            'lt with text' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'lt','value'=>'abc'],
            'gte with a number as text' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'gte','value'=>'5'],
            'date_before with a relative date' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'date_before','value'=>'tomorrow'],
            'date_after with a day that does not exist' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'date_after','value'=>'2030-02-30'],
            'value over 1000 bytes' => ['schema_version'=>1,'source'=>'profile','field'=>'a','operator'=>'eq','value'=>str_repeat('a', 1000)],
            'age rule on another field' => ['schema_version'=>1,'all'=>[['source'=>'profile','field'=>'a','operator'=>'age_lt_at','value'=>18]]],
        ] as $what => $invalid) {
            self::refused(static fn() => $engine->validate($invalid), $what);
            // Evaluating checks first, so an invalid tree never decides anything.
            self::refused(static fn() => $engine->evaluate($invalid, []), $what . ' (evaluate)');
        }
    }

    public function test_form_conditions_reject_missing_consent_and_cyclic_dependencies(): void {
        $schema = new FormSchema();
        $predicate = static fn(string $reference): array => ['schema_version'=>1,'all'=>[['source'=>'registration','field'=>$reference,'operator'=>'exists']]];
        $valid = ['schema_version'=>1,'fields'=>[
            ['key'=>'first','type'=>'text','label'=>'First','required'=>false,'visible_when'=>$predicate('second')],
            ['key'=>'second','type'=>'text','label'=>'Second','required'=>false],
        ]];
        $schema->validate_draft($valid); // Forward references are legal when acyclic.
        $single = $valid;
        $single['fields'][0]['visible_when'] = ['schema_version'=>1,'source'=>'registration','field'=>'second','operator'=>'exists'];
        $schema->validate_draft($single);

        $missing = $valid;
        $missing['fields'][0]['visible_when'] = $predicate('deleted');
        $self = $valid;
        $self['fields'][0]['visible_when'] = $predicate('first');
        $cycle = $valid;
        $cycle['fields'][1]['visible_when'] = $predicate('first');
        $consent = $valid;
        $consent['fields'][1] = ['key'=>'second','type'=>'consent','label'=>'Consent','required'=>false,'consent_definition_public_id'=>PublicId::generate()->to_string()];
        $nested = $valid;
        $nested['fields'][0]['visible_when'] = ['schema_version'=>1,'not'=>['any'=>[
            ['source'=>'registration','field'=>'deleted','operator'=>'exists'],
            ['source'=>'profile','field'=>'birth_date','operator'=>'exists'],
        ]]];
        $single_missing = $valid;
        $single_missing['fields'][0]['visible_when'] = ['schema_version'=>1,'source'=>'registration','field'=>'deleted','operator'=>'exists'];
        foreach (['missing field' => $missing, 'itself' => $self, 'cycle' => $cycle, 'consent field' => $consent, 'nested missing field' => $nested, 'single predicate on a missing field' => $single_missing] as $what => $invalid) {
            self::refused(static fn() => $schema->validate_draft($invalid), $what);
        }
    }

    public function test_a_draft_accepts_known_properties_only(): void {
        $schema = new FormSchema();
        $definition = PublicId::generate()->to_string();
        $field = ['key'=>'first','type'=>'text','label'=>'First','required'=>true];
        $consent = ['key'=>'photos','type'=>'consent','label'=>'Photos','required'=>true,'consent_definition_public_id'=>$definition];
        $schema->validate_draft(['schema_version'=>1,'fields'=>[$field, $consent]]);
        $schema->validate_draft(['schema_version'=>1,'fields'=>array_map(static fn(int $i): array => ['key'=>'f' . $i,'type'=>'text','label'=>'F','required'=>false], range(1, 100))]);
        foreach ([
            'no fields' => ['schema_version'=>1,'fields'=>[]],
            '101 fields' => ['schema_version'=>1,'fields'=>array_map(static fn(int $i): array => ['key'=>'f' . $i,'type'=>'text','label'=>'F','required'=>false], range(1, 101))],
            'fields as object' => ['schema_version'=>1,'fields'=>['a'=>$field]],
            'other schema version' => ['schema_version'=>2,'fields'=>[$field]],
            'extra property of the form' => ['schema_version'=>1,'fields'=>[$field],'status'=>'published'],
            'organization in the draft' => ['schema_version'=>1,'fields'=>[$field],'organization_id'=>2],
            'field without required' => ['schema_version'=>1,'fields'=>[['key'=>'first','type'=>'text','label'=>'First']]],
            'required as number' => ['schema_version'=>1,'fields'=>[array_replace($field, ['required'=>1])]],
            'html field' => ['schema_version'=>1,'fields'=>[array_replace($field, ['type'=>'html'])]],
            'file field' => ['schema_version'=>1,'fields'=>[array_replace($field, ['type'=>'file'])]],
            'hidden field' => ['schema_version'=>1,'fields'=>[array_replace($field, ['type'=>'hidden'])]],
            'default value' => ['schema_version'=>1,'fields'=>[$field + ['default'=>'x']]],
            'profile setting on a form field' => ['schema_version'=>1,'fields'=>[$field + ['subject_edit'=>false]]],
            'pinned consent version from the author' => ['schema_version'=>1,'fields'=>[$consent + ['consent_version_public_id'=>$definition]]],
            'duplicate key' => ['schema_version'=>1,'fields'=>[$field, $field]],
            'consent without definition' => ['schema_version'=>1,'fields'=>[array_diff_key($consent, ['consent_definition_public_id'=>1])]],
            'consent definition that is no id' => ['schema_version'=>1,'fields'=>[array_replace($consent, ['consent_definition_public_id'=>'photos'])]],
            'consent definition on a text field' => ['schema_version'=>1,'fields'=>[$field + ['consent_definition_public_id'=>$definition]]],
            // One consent text can be asked once per form (taken over from the later state of the old code).
            'the same consent twice' => ['schema_version'=>1,'fields'=>[$consent, array_replace($consent, ['key'=>'photos_again'])]],
            'the same consent twice, written differently' => ['schema_version'=>1,'fields'=>[$consent, array_replace($consent, ['key'=>'photos_again','consent_definition_public_id'=>strtoupper($definition)])]],
            'condition that is no tree' => ['schema_version'=>1,'fields'=>[$field + ['visible_when'=>'always']]],
        ] as $what => $invalid) {
            self::refused(static fn() => $schema->validate_draft($invalid), $what);
        }
    }

    /** P4-F04: the rule for the date of birth of the profile does not lock a form field with the same key. */
    public function test_a_form_may_ask_for_a_date_of_birth(): void {
        $schema = new FormSchema();
        $schema->validate_draft(['schema_version'=>1,'fields'=>[
            ['key'=>'date_of_birth','type'=>'date','label'=>'Date of birth','required'=>true],
            ['key'=>'guardian','type'=>'text','label'=>'Guardian','required'=>false,'visible_when'=>['schema_version'=>1,'all'=>[self::age('age_lt_at', 18)]]],
        ]]);
        self::assertSame(['date_of_birth'=>true], $schema->profile_references(['schema_version'=>1,'fields'=>[
            ['key'=>'guardian','type'=>'text','label'=>'Guardian','required'=>false,'visible_when'=>['schema_version'=>1,'all'=>[self::age('age_lt_at', 18), ['source'=>'profile','field'=>'date_of_birth','operator'=>'exists']]]],
        ]]));
        self::assertSame(['diet'=>false, 'date_of_birth'=>false], $schema->profile_references(['schema_version'=>1,'fields'=>[
            ['key'=>'a','type'=>'text','label'=>'A','required'=>false,'visible_when'=>['schema_version'=>1,'source'=>'profile','field'=>'diet','operator'=>'eq','value'=>'vegan']],
            ['key'=>'b','type'=>'text','label'=>'B','required'=>false,'visible_when'=>['schema_version'=>1,'not'=>['source'=>'profile','field'=>'date_of_birth','operator'=>'exists']]],
            ['key'=>'c','type'=>'text','label'=>'C','required'=>false],
        ]]));
    }

    /** F3-06: a draft has a largest size. Without it a form could be saved that can never be published. */
    public function test_a_form_has_a_largest_size(): void {
        $schema = new FormSchema();
        $field = static fn(int $i, int $options, int $length): array => ['key'=>'f' . $i,'type'=>'select','label'=>'F','required'=>false,'options'=>array_map(static fn(int $o): string => str_pad((string) $o, $length, 'x'), range(1, $options))];
        $small = ['schema_version'=>1,'fields'=>array_map(static fn(int $i): array => $field($i, 20, 100), range(1, 100))];
        self::assertLessThan(FormSchema::MAX_BYTES, strlen(json_encode($small)));
        $schema->validate_draft($small);
        $large = ['schema_version'=>1,'fields'=>array_map(static fn(int $i): array => $field($i, 30, 100), range(1, 100))];
        self::assertGreaterThan(FormSchema::MAX_BYTES, strlen(json_encode($large)));
        try { $schema->validate_draft($large); self::fail('A form over the largest size was accepted.'); }
        catch (InvalidArgumentException $error) { self::assertSame('The form is too large.', $error->getMessage()); }
    }

    /** F3-04: what is stored as a version is checked as a version, whoever hands it over. */
    public function test_a_published_version_names_the_consent_version_exactly_for_consent_fields(): void {
        $schema = new FormSchema();
        $field = ['key'=>'first','type'=>'text','label'=>'First','required'=>true];
        $consent = ['key'=>'photos','type'=>'consent','label'=>'Photos','required'=>true,'consent_definition_public_id'=>PublicId::generate()->to_string()];
        $pinned = $consent + ['consent_version_public_id'=>PublicId::generate()->to_string()];
        $schema->validate_published(['schema_version'=>1,'fields'=>[$field, $pinned]]);
        $schema->validate_published(['schema_version'=>1,'fields'=>[$field]]);
        foreach ([
            'consent without a version' => ['schema_version'=>1,'fields'=>[$field, $consent]],
            'version that is no id' => ['schema_version'=>1,'fields'=>[array_replace($pinned, ['consent_version_public_id'=>'1'])]],
            'version that is no text' => ['schema_version'=>1,'fields'=>[array_replace($pinned, ['consent_version_public_id'=>7])]],
            'version on a text field' => ['schema_version'=>1,'fields'=>[$field + ['consent_version_public_id'=>PublicId::generate()->to_string()]]],
            'other schema version' => ['schema_version'=>99,'fields'=>[$field]],
            'hidden field' => ['schema_version'=>1,'fields'=>[array_replace($field, ['type'=>'hidden'])]],
            'no fields' => ['schema_version'=>1],
            'field that is no object' => ['schema_version'=>1,'fields'=>['first']],
        ] as $what => $invalid) {
            self::refused(static fn() => $schema->validate_published($invalid), $what);
        }
    }
}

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
        // ADR 321 no. 2: a draft may still be empty; a version that is published is not.
        $schema->validate_draft(['schema_version'=>1,'fields'=>[]]);
        self::refused(static fn() => $schema->validate_published(['schema_version'=>1,'fields'=>[]]), 'a published version without fields');
        foreach ([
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
            // An id has one spelling, so the same consent text cannot be named twice in two spellings.
            'consent definition in capitals' => ['schema_version'=>1,'fields'=>[array_replace($consent, ['consent_definition_public_id'=>strtoupper($definition)])]],
            // A key that is there has to carry something: null is not "left out".
            'condition null' => ['schema_version'=>1,'fields'=>[$field + ['visible_when'=>null]]],
            'options null' => ['schema_version'=>1,'fields'=>[$field + ['options'=>null]]],
            'consent definition null on a text field' => ['schema_version'=>1,'fields'=>[$field + ['consent_definition_public_id'=>null]]],
            'text that is no UTF-8' => ['schema_version'=>1,'fields'=>[array_replace($field, ['label'=>"First\xff"])]],
            'condition that is no tree' => ['schema_version'=>1,'fields'=>[$field + ['visible_when'=>'always']]],
        ] as $what => $invalid) {
            self::refused(static fn() => $schema->validate_draft($invalid), $what);
        }
    }

    /** ADR 321 no. 6 and 7 (issues 119 and 123): what a form field says is a line somebody can read, and a comparison fits what it reads. */
    public function test_form_fields_are_lines_and_comparisons_fit_the_type(): void {
        $schema = new FormSchema();
        $field = ['key'=>'first','type'=>'text','label'=>'First','required'=>false];
        $choice = ['key'=>'choice','type'=>'select','label'=>'Choice','required'=>false,'options'=>['A','B']];
        foreach ([
            'bell' => "Fi\x07rst", 'null byte' => "First\x00", 'line break' => "First\nname", 'tab' => "First\tname", 'delete' => "First\x7f",
            'direction override' => "First \u{202E}tsriF", 'isolate' => "\u{2066}First", 'blank at the end' => 'First ', 'blank in front' => ' First',
            'zero width only' => "\u{200B}", 'blanks only' => "\u{00A0}\u{2003}",
        ] as $what => $text) {
            self::refused(static fn() => $schema->validate_draft(['schema_version'=>1,'fields'=>[array_replace($field, ['label'=>$text])]]), 'label: ' . $what);
            self::refused(static fn() => $schema->validate_draft(['schema_version'=>1,'fields'=>[array_replace($choice, ['options'=>['A', $text]])]]), 'option: ' . $what);
        }
        // Markup and character references are text like any other; every page escapes them.
        $schema->validate_draft(['schema_version'=>1,'fields'=>[array_replace($field, ['label'=>'<b>First</b> &amp; "last" – 名前']) + [], array_replace($choice, ['options'=>['<i>A</i>', 'B &#8211; C']])]]);

        $types = ['text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio', 'checkbox', 'multiselect'];
        $values = ['eq'=>'x', 'neq'=>'x', 'in'=>['x'], 'not_in'=>['x'], 'lt'=>1, 'lte'=>1.5, 'gt'=>1, 'gte'=>1, 'date_before'=>'2030-01-01', 'date_after'=>'2030-01-01'];
        $fits = 0;
        foreach ($types as $type) {
            $read = ['key'=>'read','type'=>$type,'label'=>'Read','required'=>false] + (in_array($type, ['select', 'radio', 'multiselect'], true) ? ['options'=>['x']] : []);
            foreach (['exists'=>null, 'empty'=>null] + $values as $operator => $value) {
                $predicate = ['schema_version'=>1,'source'=>'registration','field'=>'read','operator'=>$operator] + (null === $value ? [] : ['value'=>$value]);
                $draft = ['schema_version'=>1,'fields'=>[$read, $field + ['visible_when'=>$predicate]]];
                $expected = match (true) {
                    in_array($operator, ['lt', 'lte', 'gt', 'gte'], true) => 'number' === $type,
                    in_array($operator, ['date_before', 'date_after'], true) => 'date' === $type,
                    default => true,
                };
                self::assertSame($expected, FormSchema::operator_fits($operator, $type), $operator . ' on ' . $type);
                if ($expected) { $schema->validate_draft($draft); ++$fits; continue; }
                try { $schema->validate_draft($draft); self::fail('Accepted: ' . $operator . ' on ' . $type); }
                catch (InvalidArgumentException $refusal) { self::assertSame('A comparison does not fit the type of the field it reads.', $refusal->getMessage()); }
                // Deep inside a tree it is the same comparison.
                $nested = ['schema_version'=>1,'any'=>[['not'=>['all'=>[array_diff_key($predicate, ['schema_version'=>1])]]]]];
                self::refused(static fn() => $schema->validate_draft(['schema_version'=>1,'fields'=>[$read, $field + ['visible_when'=>$nested]]]), 'nested ' . $operator . ' on ' . $type);
            }
        }
        self::assertSame(66, $fits);
        // What a condition reads in the profile has a type only the organization knows: checked on publishing.
        $schema->validate_draft(['schema_version'=>1,'fields'=>[$field + ['visible_when'=>['schema_version'=>1,'source'=>'profile','field'=>'first','operator'=>'lt','value'=>1]]]]);
        self::assertSame(['height'=>['lt', 'gte'], 'date_of_birth'=>['age_gte_at']], $schema->profile_operators(['schema_version'=>1,'fields'=>[
            $field + ['visible_when'=>['schema_version'=>1,'all'=>[['source'=>'profile','field'=>'height','operator'=>'lt','value'=>1], ['source'=>'profile','field'=>'height','operator'=>'gte','value'=>0], ['source'=>'profile','field'=>'height','operator'=>'lt','value'=>3]]]],
            $choice + ['visible_when'=>['schema_version'=>1,'source'=>'profile','field'=>'date_of_birth','operator'=>'age_gte_at','value'=>12,'context'=>'event.start']],
            array_replace($field, ['key'=>'plain']),
        ]]));
    }

    /** ADR 321 no. 7: for a page that lets a draft be repaired, the rules say which field breaks them. */
    public function test_the_rules_say_which_field_of_a_draft_breaks_them(): void {
        $schema = new FormSchema();
        $definition = PublicId::generate()->to_string();
        $field = static fn(string $key, array $more = []): array => $more + ['key'=>$key,'type'=>'text','label'=>'Label','required'=>false];
        $reads = static fn(string $key, string $operator = 'exists'): array => ['visible_when'=>['schema_version'=>1,'source'=>'registration','field'=>$key,'operator'=>$operator] + ('exists' === $operator ? [] : ['value'=>1])];
        self::assertSame(['form'=>null,'fields'=>[]], $schema->problems(['schema_version'=>1,'fields'=>[]]));
        self::assertSame(['form'=>null,'fields'=>[]], $schema->problems(['schema_version'=>1,'fields'=>[$field('a'), $field('b', $reads('a'))]]));
        // Every field that is invalid on its own is named, and next to them every field that reads what it cannot read:
        // an author who repairs the first one has to know what is in the way next.
        self::assertSame(
            ['form'=>'Invalid profile field identity.','fields'=>[0=>'Invalid profile field identity.', 1=>'Condition references an unknown or consent form field.', 2=>'Form field properties are not allowed.', 3=>'Choice fields require options.', 4=>'Form field properties are not allowed.']],
            $schema->problems(['schema_version'=>1,'fields'=>[$field('a', ['label'=>"\x07"]), $field('b', $reads('missing')), $field('c', ['default'=>1]), $field('d', ['type'=>'select']), 'no field']])
        );
        // A field that is invalid on its own can still be read: the type it names is the type the comparison is held against.
        self::assertSame(
            ['form'=>'Invalid profile field identity.','fields'=>[0=>'Invalid profile field identity.', 2=>'A comparison does not fit the type of the field it reads.']],
            $schema->problems(['schema_version'=>1,'fields'=>[$field('a', ['label'=>"\x07"]), $field('b', $reads('a')), $field('c', $reads('a', 'lt'))]])
        );
        // What a field says about another one, and what two fields share.
        self::assertSame(
            ['form'=>'Condition references an unknown or consent form field.','fields'=>[1=>'Condition references an unknown or consent form field.', 2=>'A comparison does not fit the type of the field it reads.']],
            $schema->problems(['schema_version'=>1,'fields'=>[$field('a'), $field('b', $reads('missing')), $field('c', $reads('a', 'lt'))]])
        );
        $consent = static fn(string $key): array => ['key'=>$key,'type'=>'consent','label'=>'Consent','required'=>true,'consent_definition_public_id'=>$definition];
        self::assertSame(
            ['form'=>'Consent definition may appear only once per form version.','fields'=>[0=>'Consent definition may appear only once per form version.', 2=>'Consent definition may appear only once per form version.']],
            $schema->problems(['schema_version'=>1,'fields'=>[$consent('one'), $field('a'), $consent('two')]])
        );
        self::assertSame(['form'=>'Duplicate field key.','fields'=>[0=>'Duplicate field key.', 1=>'Duplicate field key.']], $schema->problems(['schema_version'=>1,'fields'=>[$field('a'), $field('a'), $field('b')]]));
        // A circle of conditions is put down to every field on it, and to no field that only leads to it.
        self::assertSame(['form'=>'Circular form condition dependency.','fields'=>[0=>'Circular form condition dependency.', 1=>'Circular form condition dependency.']], $schema->problems(['schema_version'=>1,'fields'=>[$field('a', $reads('b')), $field('b', $reads('a')), $field('c', $reads('a')), $field('d')]]));
        self::assertSame(['form'=>'Circular form condition dependency.','fields'=>[1=>'Circular form condition dependency.']], $schema->problems(['schema_version'=>1,'fields'=>[$field('a'), $field('b', $reads('b'))]]));
        self::assertSame(['form'=>'Circular form condition dependency.','fields'=>[0=>'Circular form condition dependency.', 1=>'Circular form condition dependency.', 2=>'Circular form condition dependency.']], $schema->problems(['schema_version'=>1,'fields'=>[$field('a', $reads('c')), $field('b', $reads('a')), $field('c', $reads('b'))]]));
        // What belongs to no single field is said about the form.
        self::assertSame(['form'=>'Invalid V1 form draft envelope.','fields'=>[]], $schema->problems(['schema_version'=>2,'fields'=>[$field('a')]]));
        self::assertSame(['form'=>'Invalid V1 form draft envelope.','fields'=>[]], $schema->problems(['schema_version'=>1]));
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

    /** @param class-string<\Throwable> $class */
    private static function refused_with(string $message, callable $attempt, string $class = InvalidArgumentException::class): void {
        try { $attempt(); self::fail('Accepted: ' . $message); }
        catch (\Throwable $error) { self::assertSame([$class, $message], [get_class($error), $error->getMessage()]); }
    }

    /** Second review N-12: the refusal is the one for the doubled consent, not for something else. */
    public function test_the_same_consent_text_is_asked_once_per_form(): void {
        $definition = PublicId::generate()->to_string();
        $consent = ['key'=>'photos','type'=>'consent','label'=>'Photos','required'=>true,'consent_definition_public_id'=>$definition];
        self::refused_with('Consent definition may appear only once per form version.', static fn() => (new FormSchema())->validate_draft(['schema_version'=>1,'fields'=>[$consent, array_replace($consent, ['key'=>'photos_again'])]]));
        (new FormSchema())->validate_draft(['schema_version'=>1,'fields'=>[$consent, array_replace($consent, ['key'=>'photos_again','consent_definition_public_id'=>PublicId::generate()->to_string()])]]);
    }

    /** Second review N-03, N-10: a stored value of another kind than the condition compares with is unknown. */
    public function test_a_value_of_another_kind_is_unknown(): void {
        $engine = new ConditionEngine();
        $node = static fn(string $operator, mixed $value = null): array => array_filter(['source'=>'registration','field'=>'answer','operator'=>$operator,'value'=>$value], static fn($item): bool => null !== $item);
        $unknown = static function (mixed $stored, string $operator, mixed $value, string $what) use ($engine, $node): void {
            $facts = ['registration'=>['answer'=>$stored]];
            self::assertFalse($engine->evaluate(['schema_version'=>1] + $node($operator, $value), $facts), $what);
            self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>$node($operator, $value)], $facts), 'not: ' . $what);
        };
        foreach ([
            'a yes/no stored as the text the database returns' => ['1', 'eq', true],
            'a yes/no stored as a number' => [1, 'neq', true],
            'a text against yes' => ['yes', 'eq', true],
            'a yes against a text' => [true, 'eq', 'yes'],
            'a yes against a number' => [true, 'eq', 1],
            'a text with a leading zero against a number' => ['01234', 'eq', 1234],
            'a text with a blank against a number' => [' 12', 'eq', 12],
            'a text with a line break against a number' => ["12\n", 'neq', 12],
            'a text in exponent form against a number' => ['1e2', 'eq', 100],
            'the same in a comparison of amounts' => ['1e2', 'gt', 99],
            'a number against a text' => [12, 'eq', '12'],
            'an object' => [new \stdClass(), 'neq', 'x'],
            'a chosen list in a comparison with one value' => [['a', 'b'], 'neq', 'c'],
            'a yes in a list of texts' => [true, 'in', ['yes', 'no']],
            'a yes outside a list of texts' => [true, 'not_in', ['yes', 'no']],
            'a text in a list of numbers' => ['01', 'not_in', [1, 2]],
        ] as $what => [$stored, $operator, $value]) {
            $unknown($stored, $operator, $value, $what);
        }
        // A choice of nothing but empty entries is no choice.
        foreach ([[''], [null], ['', null]] as $empty) {
            $facts = ['registration'=>['answer'=>$empty]];
            self::assertFalse($engine->evaluate(['schema_version'=>1] + $node('not_in', ['x']), $facts));
            self::assertFalse($engine->evaluate(['schema_version'=>1] + $node('exists'), $facts));
            self::assertTrue($engine->evaluate(['schema_version'=>1] + $node('empty'), $facts));
        }
        // Values of the same kind still compare, and a number compares by amount in every way it is stored.
        $yes = static fn(mixed $stored, string $operator, mixed $value): bool => $engine->evaluate(['schema_version'=>1] + $node($operator, $value), ['registration'=>['answer'=>$stored]]);
        self::assertTrue($yes(true, 'eq', true));
        self::assertTrue($yes(false, 'neq', true));
        self::assertTrue($yes('172.500000', 'eq', 172.5));
        self::assertTrue($yes('-0.5', 'lt', 0));
        self::assertTrue($yes(12, 'in', [11, 12]));
        self::assertTrue($yes('b', 'not_in', ['a', 1]));
        self::assertTrue($yes(['', 'b'], 'in', ['b']));
        self::assertTrue($yes('01234', 'eq', '01234'));
    }

    /** Second review N-02: a year of birth nobody can have is unknown, and the field does not take it. */
    public function test_an_impossible_year_of_birth_is_no_proof_of_age(): void {
        $engine = new ConditionEngine();
        foreach (['0014-05-06', '0000-01-01', '1014-05-06', '1879-04-30'] as $date) {
            $facts = ['profile'=>['date_of_birth'=>$date]];
            foreach (['age_gte_at', 'age_lt_at'] as $operator) {
                self::assertFalse($engine->evaluate(['schema_version'=>1] + self::age($operator, 18), $facts, self::BERLIN), $date . ' ' . $operator);
                self::assertFalse($engine->evaluate(['schema_version'=>1,'not'=>self::age($operator, 18)], $facts, self::BERLIN), $date . ' not ' . $operator);
            }
        }
        // 150 years is the oldest age a rule can ask for, and the oldest a person can have.
        self::assertTrue($engine->evaluate(['schema_version'=>1] + self::age('age_gte_at', 150), ['profile'=>['date_of_birth'=>'1880-05-01']], self::BERLIN));
        self::assertFalse($engine->evaluate(['schema_version'=>1] + self::age('age_gte_at', 150), ['profile'=>['date_of_birth'=>'1879-05-01']], self::BERLIN));
        foreach (['0014-05-06', '0000-01-01', '0999-12-31'] as $date) {
            self::refused_with('Invalid calendar date.', static fn() => FieldRules::normalize('date', $date));
        }
        self::assertSame('1000-01-01', FieldRules::normalize('date', '1000-01-01')[0]['value']);
    }

    /** Second review N-11: the start is a real moment, the time zone a name PHP knows, and anything else is unknown. */
    public function test_the_start_and_the_time_zone_are_taken_literally(): void {
        $engine = new ConditionEngine();
        $adult = ['schema_version'=>1] + self::age('age_gte_at', 18);
        $facts = ['profile'=>['date_of_birth'=>'2000-01-01']];
        $is = static fn(array $context): bool => $engine->evaluate($adult, $facts, $context) || $engine->evaluate(['schema_version'=>1,'not'=>self::age('age_gte_at', 18)], $facts, $context);
        foreach ([
            'an offset no place has' => ['event.start'=>'2030-05-01T10:00:00+99:00','event.timezone'=>'Europe/Berlin'],
            'an offset just beyond the largest' => ['event.start'=>'2030-05-01T10:00:00+14:01','event.timezone'=>'Europe/Berlin'],
            'the 31st of April' => ['event.start'=>'2030-04-31T10:00:00+02:00','event.timezone'=>'Europe/Berlin'],
            'hour 25' => ['event.start'=>'2030-05-01T25:00:00+02:00','event.timezone'=>'Europe/Berlin'],
            'a start that is a list' => ['event.start'=>['2030-05-01 10:00:00'],'event.timezone'=>'Europe/Berlin'],
            'a start that is an object' => ['event.start'=>new \DateTimeImmutable('2030-05-01 10:00:00'),'event.timezone'=>'Europe/Berlin'],
            'a time zone that is an object' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>new \DateTimeZone('Europe/Berlin')],
            'a time zone that is a number' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>1],
            'an abbreviation that is no zone' => ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>'CEST'],
        ] as $what => $context) {
            self::assertFalse($is($context), $what);
        }
        self::assertTrue($engine->evaluate($adult, $facts, ['event.start'=>'2030-05-01T10:00:00+14:00','event.timezone'=>'Pacific/Kiritimati']));
        self::assertTrue($engine->evaluate($adult, $facts, ['event.start'=>'2030-05-01T10:00:00-12:00','event.timezone'=>'Europe/Berlin']));
        // A site keeps the name its time zone had when it was set up, also after the name was replaced.
        // Which older names a server knows depends on its time zone data, so the test asks the server.
        $known = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);
        $older = array_values(array_diff($known, \DateTimeZone::listIdentifiers()));
        foreach (['Europe/Kiev', 'Asia/Calcutta', 'US/Eastern', 'Europe/Kyiv', ...array_slice($older, 0, 5)] as $zone) {
            self::assertSame(in_array($zone, $known, true), $engine->evaluate($adult, $facts, ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>$zone]), $zone);
        }
        self::assertTrue($engine->evaluate($adult, $facts, ['event.start'=>'2030-05-01 10:00:00','event.timezone'=>'UTC']));
    }

    /** Second review N-07 to N-09 and N-12: texts are taken as texts, numbers exactly, and every length has its limit. */
    public function test_values_and_definitions_at_their_limits(): void {
        $choices = ['1', '01', '1e1', '10'];
        FieldRules::validate(['key'=>'codes','type'=>'multiselect','label'=>'Codes','options'=>$choices]);
        self::assertSame(['1', '01', '1e1', '10'], array_column(FieldRules::normalize('multiselect', $choices, $choices), 'value'), '"1" and "01" are two choices.');
        self::refused_with('Invalid multiselect values.', static fn() => FieldRules::normalize('multiselect', ['01', '01'], $choices));
        self::refused_with('Text-like input must be a string.', static fn() => FieldRules::normalize('multiselect', [1], $choices));

        self::assertSame('123456789.123456', FieldRules::normalize('number', 123456789.123456)[0]['value'], 'A float is stored as given, not rounded to the precision PHP prints with.');
        self::assertSame('172.5', FieldRules::normalize('number', 172.5)[0]['value']);
        self::assertSame('100', FieldRules::normalize('number', 100.0)[0]['value']);
        foreach ([0.1 + 0.2, 1e20, NAN, INF, '007', '1.1234567', '12345678901234', '1.', '.5', '+1'] as $number) {
            self::refused_with('Number exceeds fixed decimal precision.', static fn() => FieldRules::normalize('number', $number));
        }

        $field = ['key'=>'nickname','type'=>'text','label'=>'Nickname'];
        FieldRules::validate(array_replace($field, ['label'=>str_repeat('ä', 191)]));
        self::refused_with('Invalid profile field identity.', static fn() => FieldRules::validate(array_replace($field, ['label'=>str_repeat('ä', 192)])));
        self::refused_with('Invalid profile field identity.', static fn() => FieldRules::validate(array_replace($field, ['label'=>"Nick\xffname"])));
        $choice = ['key'=>'size','type'=>'select','label'=>'Size'];
        FieldRules::validate($choice + ['options'=>[str_repeat('x', 100)]]);
        self::refused_with('Options must be unique short strings.', static fn() => FieldRules::validate($choice + ['options'=>[str_repeat('x', 101)]]));
        self::refused_with('Options must be unique short strings.', static fn() => FieldRules::validate($choice + ['options'=>["S\xff"]]));
        self::refused_with('Invalid options for the field type.', static fn() => FieldRules::validate($choice + ['options'=>null]));
        FieldRules::validate($field + ['privacy_purpose'=>str_repeat('ä', 255), 'lawful_basis_note'=>str_repeat('ä', 2000)]);
        self::refused_with('Invalid privacy metadata.', static fn() => FieldRules::validate($field + ['lawful_basis_note'=>str_repeat('ä', 2001)]));
        self::refused_with('Invalid privacy metadata.', static fn() => FieldRules::validate($field + ['privacy_purpose'=>"care\xff"]));
        self::refused_with('Text-like input must be a string.', static fn() => FieldRules::normalize('text', "Sam\xff"));
        self::refused_with('Text-like input must be a string.', static fn() => FieldRules::normalize('textarea', "Sam\xff"));
    }
}

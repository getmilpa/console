<?php

/**
 * This file is part of Milpa Console — the projection layer that turns one declared Operation into the shape each surface speaks.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/console
 */

declare(strict_types=1);

namespace Milpa\Console\Tests;

use Milpa\Console\SchemaCoercer;
use Milpa\Console\SchemaCoercionException;
use PHPUnit\Framework\TestCase;

final class SchemaCoercerTest extends TestCase
{
    private SchemaCoercer $coercer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->coercer = new SchemaCoercer();
    }

    public function testCoercesStringsToDeclaredTypes(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'title' => ['type' => 'string'],
            'count' => ['type' => 'integer'],
            'ratio' => ['type' => 'number'],
            'live' => ['type' => 'boolean'],
        ]];

        $out = $this->coercer->coerce($schema, ['title' => 'Hi', 'count' => '7', 'ratio' => '1.5', 'live' => 'true']);

        self::assertSame('Hi', $out['title']);
        self::assertSame(7, $out['count']);
        self::assertSame(1.5, $out['ratio']);
        self::assertTrue($out['live']);
    }

    public function testAppliesDefaultsAndIgnoresUnknownRawKeys(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string', 'default' => 'draft'],
        ]];

        $out = $this->coercer->coerce($schema, ['yes' => '1']);

        self::assertSame(['status' => 'draft'], $out);
    }

    public function testExplicitlyAllowedAdditionalPropertiesRemainIgnored(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['status' => ['type' => 'string', 'default' => 'draft']],
            'additionalProperties' => true,
        ];

        $out = $this->coercer->coerce($schema, ['yes' => '1']);

        self::assertSame(['status' => 'draft'], $out);
    }

    public function testRejectsEachUnknownRawKeyWhenAdditionalPropertiesAreForbidden(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
            'additionalProperties' => false,
        ];

        try {
            $this->coercer->coerce($schema, ['title' => 'Hi', 'admin' => '1', 'role' => 'owner']);
            self::fail('expected SchemaCoercionException');
        } catch (SchemaCoercionException $e) {
            self::assertSame(["unknown field 'admin'", "unknown field 'role'"], $e->errors);
        }
    }

    public function testThrowsOnMissingRequired(): void
    {
        $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title']];

        try {
            $this->coercer->coerce($schema, []);
            self::fail('expected SchemaCoercionException');
        } catch (SchemaCoercionException $e) {
            self::assertCount(1, $e->errors);
            self::assertStringContainsString('title', $e->errors[0]);
        }
    }

    public function testThrowsOnEnumViolation(): void
    {
        $schema = ['type' => 'object', 'properties' => ['status' => ['type' => 'string', 'enum' => ['draft', 'live']]]];

        $this->expectException(SchemaCoercionException::class);
        $this->coercer->coerce($schema, ['status' => 'archived']);
    }

    // ---- the words a person actually types --------------------------------------

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleans(): iterable
    {
        yield 'a real true' => [true, true];
        yield 'a real false' => [false, false];
        yield 'the string 1' => ['1', true];
        yield 'true' => ['true', true];
        yield 'yes' => ['yes', true];
        yield 'on' => ['on', true];
        yield 'the string 0' => ['0', false];
        yield 'false' => ['false', false];
        yield 'no' => ['no', false];
        yield 'off' => ['off', false];
        yield 'an empty string' => ['', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('booleans')]
    public function testABooleanIsReadFromTheWordsAPersonActuallyTypes(mixed $raw, bool $expected): void
    {
        // PHP's own cast makes "0" true and "false" true. Either one silently
        // flips a flag the user set the other way.
        $typed = (new SchemaCoercer())->coerce(
            ['properties' => ['activo' => ['type' => 'boolean']]],
            ['activo' => $raw],
        );

        $this->assertSame($expected, $typed['activo']);
    }

    public function testAWordThatIsNotABooleanIsRefused(): void
    {
        $this->expectException(SchemaCoercionException::class);

        (new SchemaCoercer())->coerce(
            ['properties' => ['activo' => ['type' => 'boolean']]],
            ['activo' => 'quizá'],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notIntegers(): iterable
    {
        yield 'a decimal' => ['4.2'];
        yield 'a word' => ['muchos'];
        yield 'a number with a suffix' => ['42kg'];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notIntegers')]
    public function testSomethingThatIsNotAWholeNumberIsRefused(string $raw): void
    {
        // A cast would turn "42kg" into 42 and "muchos" into 0 — a limit set to
        // nothing at all, with no complaint.
        $this->expectException(SchemaCoercionException::class);

        (new SchemaCoercer())->coerce(['properties' => ['n' => ['type' => 'integer']]], ['n' => $raw]);
    }

    public function testANegativeWholeNumberIsStillAnInteger(): void
    {
        $typed = (new SchemaCoercer())->coerce(
            ['properties' => ['n' => ['type' => 'integer']]],
            ['n' => '-7'],
        );

        $this->assertSame(-7, $typed['n']);
    }

    public function testANumberAcceptsDecimalsAndWholeNumbersAlike(): void
    {
        $typed = (new SchemaCoercer())->coerce(
            ['properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number']]],
            ['a' => '4.2', 'b' => '7'],
        );

        $this->assertSame(4.2, $typed['a']);
        $this->assertSame(7.0, $typed['b']);
    }

    public function testSomethingThatIsNotANumberIsRefused(): void
    {
        $this->expectException(SchemaCoercionException::class);

        (new SchemaCoercer())->coerce(['properties' => ['a' => ['type' => 'number']]], ['a' => 'mucho']);
    }

    public function testAnArrayWhereAStringWasDeclaredIsRefused(): void
    {
        // A repeated query parameter arrives as an array. Stringifying it would
        // reach the operation as the word "Array".
        $this->expectException(SchemaCoercionException::class);

        (new SchemaCoercer())->coerce(
            ['properties' => ['nombre' => ['type' => 'string']]],
            ['nombre' => ['a', 'b']],
        );
    }

    public function testAnArrayFieldTakesTheArrayAsItIs(): void
    {
        $typed = (new SchemaCoercer())->coerce(
            ['properties' => ['tags' => ['type' => 'array']]],
            ['tags' => ['a', 'b']],
        );

        $this->assertSame(['a', 'b'], $typed['tags']);
    }

    public function testAStringWhereAnArrayWasDeclaredIsRefused(): void
    {
        $this->expectException(SchemaCoercionException::class);

        (new SchemaCoercer())->coerce(['properties' => ['tags' => ['type' => 'array']]], ['tags' => 'a,b']);
    }

    public function testAFieldWithNoDeclaredTypeIsTreatedAsAString(): void
    {
        $typed = (new SchemaCoercer())->coerce(['properties' => ['nombre' => []]], ['nombre' => 'Ana']);

        $this->assertSame('Ana', $typed['nombre']);
    }

    public function testAnOptionalFieldThatWasNotSentIsAbsentRatherThanNull(): void
    {
        // Not sent and sent empty are different, and the operation may care.
        $typed = (new SchemaCoercer())->coerce(['properties' => ['nota' => ['type' => 'string']]], []);

        $this->assertArrayNotHasKey('nota', $typed);
    }

    public function testARequiredFieldWithADefaultIsNotMissing(): void
    {
        $typed = (new SchemaCoercer())->coerce(
            ['properties' => ['limite' => ['type' => 'integer', 'default' => 5]], 'required' => ['limite']],
            [],
        );

        $this->assertSame(5, $typed['limite']);
    }

    public function testEveryProblemIsReportedAtOnceRatherThanOneAtATime(): void
    {
        // Fixing one field, re-running, and being told about the next is the
        // slowest possible way to correct a command line.
        try {
            (new SchemaCoercer())->coerce(
                [
                    'properties' => [
                        'n' => ['type' => 'integer'],
                        'activo' => ['type' => 'boolean'],
                        'nombre' => ['type' => 'string'],
                    ],
                    'required' => ['nombre'],
                ],
                ['n' => 'muchos', 'activo' => 'quizá'],
            );
            $this->fail('Expected the bad input to be refused.');
        } catch (SchemaCoercionException $e) {
            $message = $e->getMessage();

            $this->assertStringContainsString('n', $message);
            $this->assertStringContainsString('activo', $message);
            $this->assertStringContainsString('nombre', $message);
        }
    }

    public function testAnInputWithNoPropertiesDeclaredCoercesToNothing(): void
    {
        $this->assertSame([], (new SchemaCoercer())->coerce([], ['lo' => 'que sea']));
    }

    /**
     * A declared list of JSON types keeps an HTTP-decoded value as itself (greenhouse evidence/1059).
     *
     * Read as the single-type fallback, `["string", …, "object"]` was `string`: a JSON `true` became
     * `"1"`, `12` became `"12"` and an object was refused before the operation ever saw it.
     */
    public function testADeclaredTypeListKeepsDecodedJsonValuesAsThemselves(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'value' => ['type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null']],
        ]];

        foreach ([true, false, 12, 1.5, null, ['maxTurns' => 3], ['a', 'b'], [], 'Answer briefly.'] as $decoded) {
            self::assertSame(['value' => $decoded], $this->coercer->coerce($schema, ['value' => $decoded]));
        }
    }

    /** Text stays text when the list admits strings: argv has no other spelling, the operation reads it. */
    public function testADeclaredTypeListKeepsTextAsTextWhenItAdmitsStrings(): void
    {
        $schema = ['type' => 'object', 'properties' => ['value' => ['type' => ['string', 'integer', 'boolean']]]];

        self::assertSame(['value' => 'true'], $this->coercer->coerce($schema, ['value' => 'true']));
        self::assertSame(['value' => '49152'], $this->coercer->coerce($schema, ['value' => '49152']));
    }

    /** Without strings on the list, text is read as the first listed type that takes it. */
    public function testADeclaredTypeListWithoutStringsCoercesTextToTheFirstTypeThatTakesIt(): void
    {
        $schema = ['type' => 'object', 'properties' => ['value' => ['type' => ['integer', 'boolean']]]];

        self::assertSame(['value' => 7], $this->coercer->coerce($schema, ['value' => '7']));
        self::assertSame(['value' => true], $this->coercer->coerce($schema, ['value' => 'true']));
    }

    /** A value of a type the list does not name is refused, with the list in the error. */
    public function testADeclaredTypeListRefusesAValueOfAnotherType(): void
    {
        $schema = ['type' => 'object', 'properties' => ['value' => ['type' => ['integer', 'boolean']]]];

        try {
            $this->coercer->coerce($schema, ['value' => ['maxTurns' => 3]]);
            self::fail('an object is not an integer or a boolean');
        } catch (SchemaCoercionException $e) {
            self::assertSame(["field 'value': expected one of: integer, boolean"], $e->errors);
        }
    }

    /** The single-type reading is untouched: a property with no type still takes text. */
    public function testAPropertyWithNoTypeStillReadsAsText(): void
    {
        $schema = ['type' => 'object', 'properties' => ['value' => ['description' => 'no type']]];

        self::assertSame(['value' => '1'], $this->coercer->coerce($schema, ['value' => true]));
    }

    public function testValidatesPatternAndClosedSemanticFormats(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'],
                'email' => ['type' => 'string', 'format' => 'email'],
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'born' => ['type' => 'string', 'format' => 'date'],
                'seen' => ['type' => 'string', 'format' => 'date-time'],
                'site' => ['type' => 'string', 'format' => 'uri'],
            ],
        ];

        $valid = $this->coercer->coerce($schema, [
            'slug' => 'iron-gym-01',
            'email' => 'coach@example.com',
            'id' => '550e8400-e29b-41d4-a716-446655440000',
            'born' => '2026-02-28',
            'seen' => '2026-02-28T14:30:00+00:00',
            'site' => 'https://milpahq.com/docs',
        ]);
        self::assertSame('iron-gym-01', $valid['slug']);
        self::assertSame('coach@example.com', $valid['email']);

        try {
            $this->coercer->coerce($schema, [
                'slug' => 'BAD SLUG!',
                'email' => 'not-an-email',
                'id' => 'not-a-uuid',
                'born' => '2026-02-30',
                'seen' => '2026-02-28T25:00:00Z',
                'site' => 'just-text',
            ]);
            self::fail('Expected SchemaCoercionException for invalid pattern and formats.');
        } catch (SchemaCoercionException $e) {
            self::assertCount(6, $e->errors);
            self::assertSame("field 'slug': does not match pattern", $e->errors[0]);
            self::assertSame("field 'email': invalid email format", $e->errors[1]);
            self::assertSame("field 'id': invalid uuid format", $e->errors[2]);
            self::assertSame("field 'born': invalid date format", $e->errors[3]);
            self::assertSame("field 'seen': invalid date-time format", $e->errors[4]);
            self::assertSame("field 'site': invalid uri format", $e->errors[5]);
        }
    }

    public function testInvalidPatternReportsCleanConstraintError(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string', 'pattern' => '[broken'],
            ],
        ];

        try {
            $this->coercer->coerce($schema, ['code' => 'abc']);
            self::fail('Expected invalid pattern to fail coercion.');
        } catch (SchemaCoercionException $e) {
            self::assertSame(["field 'code': invalid pattern"], $e->errors);
        }
    }

    public function testPcreDelimitedPatternFailsClosedAndEscapedSlashesKeepParity(): void
    {
        $delimitedSchema = [
            'type' => 'object',
            'properties' => [
                'starts_at' => ['type' => 'string', 'pattern' => '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z\z/'],
            ],
        ];

        try {
            $this->coercer->coerce($delimitedSchema, ['starts_at' => '2026-12-24T10:00Z']);
            self::fail('Expected PCRE-delimited pattern to fail coercion.');
        } catch (SchemaCoercionException $e) {
            self::assertSame(["field 'starts_at': invalid pattern (remove outer PCRE delimiters)"], $e->errors);
        }

        $rawSchema = [
            'type' => 'object',
            'properties' => [
                'starts_at' => ['type' => 'string', 'pattern' => '\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z\z'],
                'route' => ['type' => 'string', 'pattern' => '^a\/b$'],
                'path_hint' => ['type' => 'string', 'pattern' => '/api/v1/i'],
            ],
        ];

        $out = $this->coercer->coerce($rawSchema, [
            'starts_at' => '2026-12-24T10:00Z',
            'route' => 'a/b',
            'path_hint' => '/api/v1/i',
        ]);
        self::assertSame('2026-12-24T10:00Z', $out['starts_at']);
        self::assertSame('a/b', $out['route']);
        self::assertSame('/api/v1/i', $out['path_hint']);
    }
}

<?php

declare(strict_types=1);

namespace G\Dump\Tests;

use G\Dump\Dumper;
use G\Dump\Theme\ThemeHTML;
use G\Dump\Theme\ThemeText;
use G\Dump\Type\IntegerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DumperTest extends TestCase
{
    private function text(mixed ...$vars): string
    {
        return (new Dumper(new ThemeText()))->setTraceIndex(Dumper::TRACE_DISABLED)->dump(...$vars);
    }

    private function html(mixed ...$vars): string
    {
        return (new Dumper(new ThemeHTML()))->setTraceIndex(Dumper::TRACE_DISABLED)->dump(...$vars);
    }

    #[DataProvider('scalarProvider')]
    public function testScalars(mixed $value, string $expected): void
    {
        $this->assertSame($expected, trim($this->text($value)));
    }

    /** @return array<string, array{mixed, string}> */
    public static function scalarProvider(): array
    {
        return [
            'null' => [null, 'NULL'],
            'true' => [true, 'boolean true'],
            'false' => [false, 'boolean false'],
            'int' => [-42, 'int -42'],
            'float' => [1.5, 'float 1.5'],
            'float without decimals' => [2.0, 'float 2.0'],
            'inexact float' => [0.1 + 0.2, 'float 0.30000000000000004'],
            'not a number' => [NAN, 'float NAN'],
            'string' => ['abc', "string(3) 'abc'"],
            'empty string' => ['', "string(0) ''"],
            'multibyte string' => ['été', "string(3 - size=5) 'été'"],
            'numeric string' => ['1.23', "string(4) '1.23'"],
        ];
    }

    public function testNothingToDump(): void
    {
        $this->assertSame('*EMPTY DUMP*', trim($this->text()));
    }

    public function testSeveralValuesAreSeparatedByABlankLine(): void
    {
        $this->assertSame("int 1\n\nint 2", str_replace("\r\n", "\n", trim($this->text(1, 2))));
    }

    public function testNestedArray(): void
    {
        $expected = <<<'TXT'
            array(2)
            |- 0 => int 1
            |- 'list' => array(2)
            |  |- 'a' => NULL
            |  |- 0 => boolean true
            TXT;

        $this->assertSame($expected, str_replace("\r\n", "\n", trim($this->text([1, 'list' => ['a' => null, true]]))));
    }

    public function testObjectPropertiesWithVisibility(): void
    {
        $object = new class {
            public int $id = 7;
            protected string $name = 'x';
            private ?array $tags = null;
            public static bool $shared = true;
            public string $never;
        };

        $dump = $this->text($object);

        $this->assertMatchesRegularExpression('/^object\(class@anonymous #\d+\)/', trim($dump));
        $this->assertStringContainsString('|- public $id = int 7', $dump);
        $this->assertStringContainsString("|- protected \$name = string(1) 'x'", $dump);
        $this->assertStringContainsString('|- private $tags = NULL', $dump);
        $this->assertStringContainsString('|- public static $shared = boolean true', $dump);
        $this->assertStringNotContainsString('$never', $dump, 'Uninitialized properties are skipped');
    }

    public function testObjectHeaderShowsParentAndInterfaces(): void
    {
        $dump = $this->text(new \ArrayObject());

        $this->assertMatchesRegularExpression('/^object\(ArrayObject #\d+ implements /', trim($dump));
        $this->assertStringContainsString('Countable', $dump);
    }

    public function testRecursiveObjectIsDetected(): void
    {
        $object = new \stdClass();
        $object->self = $object;
        $object->other = new \stdClass();

        $dump = $this->text($object);

        $this->assertStringContainsString('|- public $self = *RECURSION*', $dump);
        $this->assertStringContainsString('|- public $other = object(stdClass #' . spl_object_id($object->other) . ')', $dump);
    }

    public function testTheSameObjectTwiceIsNotARecursion(): void
    {
        $shared = new \stdClass();

        $this->assertStringNotContainsString('*RECURSION*', $this->text([$shared, $shared]));
    }

    public function testEqualScalarsAreNotARecursion(): void
    {
        $this->assertStringNotContainsString('*RECURSION*', $this->text(['a', ['a', ['a']]]));
    }

    public function testMaxDepthStopsTheExpansion(): void
    {
        $dumper = (new Dumper(new ThemeText(), maxDepth: 1))->setTraceIndex(Dumper::TRACE_DISABLED);

        $dump = $dumper->dump(['level1' => ['level2' => ['level3' => 'deep']]]);

        $this->assertStringContainsString("'level2' => *MAX DEPTH*", $dump);
        $this->assertStringNotContainsString('deep', $dump);
    }

    public function testClosuresAndResourcesCanBeDumped(): void
    {
        $resource = fopen('php://memory', 'r');
        $this->assertIsResource($resource);
        $closed = fopen('php://memory', 'r');
        $this->assertIsResource($closed);
        fclose($closed);

        $dump = $this->text([static fn (): int => 1, $resource, $closed]);

        $this->assertMatchesRegularExpression('/object\(Closure #\d+\)/', $dump);
        $this->assertStringNotContainsString('$0', $dump);
        $this->assertStringContainsString("'stream'", $dump);
        $this->assertStringContainsString('resource (closed)', $dump);
    }

    public function testJsonStringIsDecoded(): void
    {
        $dump = $this->text('{"name":"John","roles":["admin"]}');

        $this->assertStringStartsWith('json array(2)', trim($dump));
        $this->assertStringContainsString("'name' => string(4) 'John'", $dump);
        $this->assertStringContainsString("0 => string(5) 'admin'", $dump);
    }

    public function testSlashedJsonStringIsDecoded(): void
    {
        $this->assertStringStartsWith('json slashed array(1)', trim($this->text('{\"k\":\"v\"}')));
    }

    public function testSerializedStringIsDecoded(): void
    {
        $dump = $this->text(serialize(['a' => 1]));

        $this->assertStringStartsWith('serialized array(1)', trim($dump));
        $this->assertStringContainsString("'a' => int 1", $dump);
    }

    public function testDumpingASerializedObjectNeverInstantiatesIt(): void
    {
        WakeUpSpy::$woken = false;

        $dump = $this->text(serialize(new WakeUpSpy()));

        $this->assertFalse(WakeUpSpy::$woken, 'Dumping a string must not run __wakeup()');
        $this->assertStringContainsString('__PHP_Incomplete_Class', $dump);
    }

    public function testThrowableShowsMessageCodeAndPrevious(): void
    {
        $exception = new \RuntimeException('Outer', 12, new \LogicException('Inner'));

        $dump = $this->text($exception);

        $this->assertStringContainsString('exception(RuntimeException)', $dump);
        $this->assertStringContainsString("'Outer'", $dump);
        $this->assertStringContainsString('#12', $dump);
        $this->assertStringContainsString('previous = exception(LogicException)', $dump);
    }

    public function testTraceLinePointsToTheCaller(): void
    {
        $dump = (new Dumper(new ThemeText()))->dump(1);
        $line = __LINE__ - 1;

        $this->assertStringContainsString(__FILE__ . ':' . $line, $dump);
    }

    public function testHtmlThemeEscapesValuesKeysAndNames(): void
    {
        $object = new \stdClass();
        $object->{'<i>prop</i>'} = '<script>alert(1)</script>';

        $dump = $this->html(['<b>key</b>' => $object, 'e' => new \RuntimeException('<img src=x>')]);

        $this->assertStringNotContainsString('<script>alert', $dump);
        $this->assertStringNotContainsString('<b>key</b>', $dump);
        $this->assertStringNotContainsString('<i>prop</i>', $dump);
        $this->assertStringNotContainsString('<img', $dump);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $dump);
        $this->assertStringContainsString('&lt;b&gt;key&lt;/b&gt;', $dump);
    }

    public function testHtmlThemeWrapsTheDumpInAPreBlock(): void
    {
        $dump = trim($this->html('x'));

        $this->assertStringStartsWith('<pre', $dump);
        $this->assertStringContainsString('</pre>', $dump);
    }

    public function testCustomTypeListReplacesTheDefaultOnes(): void
    {
        $dumper = new Dumper(new ThemeText());
        $onlyIntegers = (new Dumper(new ThemeText(), [new IntegerType($dumper)]))->setTraceIndex(Dumper::TRACE_DISABLED);

        $this->assertSame('int 5', trim($onlyIntegers->dump(5)));
        $this->assertStringContainsString('*TYPE (string) NOT FOUND*', $onlyIntegers->dump('x'));
    }

    public function testDumperCanBeReusedAfterAFailingType(): void
    {
        $dumper = (new Dumper(new ThemeText()))->setTraceIndex(Dumper::TRACE_DISABLED);

        $first = $dumper->dump(['a' => ['b' => 1]]);
        $second = $dumper->dump(['a' => ['b' => 1]]);

        $this->assertSame($first, $second);
    }

    // -------------------------------------------------------------------------
    // Long strings, constants and methods, folding
    // -------------------------------------------------------------------------

    public function testLongStringIsCutButKeepsItsRealLength(): void
    {
        $dumper = (new Dumper(new ThemeText(), maxStringLength: 5))->setTraceIndex(Dumper::TRACE_DISABLED);

        $this->assertSame("string(10) 'abcde[...]'", trim($dumper->dump('abcdefghij')));
        $this->assertSame("string(5) 'abcde'", trim($dumper->dump('abcde')));
        $this->assertSame("string(6 - size=12) 'ééééé[...]'", trim($dumper->dump('éééééé')));
    }

    public function testStringsAreNotCutByDefault(): void
    {
        $long = str_repeat('x', 50_000);

        $this->assertStringContainsString($long, $this->text($long));
    }

    public function testObjectConstantsAreListed(): void
    {
        $dump = $this->text(new WithMembers());

        $this->assertStringContainsString("|- public const LABEL = string(5) 'label'", $dump);
        $this->assertStringContainsString('|- private const LIMIT = int 3', $dump);
    }

    public function testEnumCasesAreNamedWithoutBeingExpandedAgain(): void
    {
        $dump = $this->text(Suit::Hearts);

        $this->assertStringContainsString('|- public case Hearts = object(' . Suit::class . ')', $dump);
        $this->assertStringContainsString('|- public case Spades = object(' . Suit::class . ')', $dump);
        $this->assertStringContainsString("\$value = string(1) 'H'", $dump);
        $this->assertStringNotContainsString('*RECURSION*', $dump);
    }

    public function testMethodsAreListedByDefault(): void
    {
        $this->assertStringContainsString('METHODS', $this->text(new WithMembers()));
    }

    public function testMethodsCanBeHidden(): void
    {
        $dumper = (new Dumper(new ThemeText(), showMethods: false))->setTraceIndex(Dumper::TRACE_DISABLED);

        $this->assertStringNotContainsString('METHODS', $dumper->dump(new WithMembers()));
    }

    public function testMethodsAreListedWithTheirSignatures(): void
    {
        $dumper = (new Dumper(new ThemeText()))->setTraceIndex(Dumper::TRACE_DISABLED);

        $dump = $dumper->dump(new WithMembers());

        $this->assertStringContainsString('|- METHODS', $dump);
        $this->assertStringContainsString(
            "|  |- public function rename(string \$name, ?int \$times = null, string ...\$more): static",
            $dump
        );
        $this->assertStringContainsString(
            '|  |- final protected static function make(array &$options = []): int',
            $dump
        );
        $this->assertStringContainsString(
            "|  |- private function secret(bool \$flag = true, string \$mode = 'fast'): void",
            $dump
        );
    }

    public function testHtmlThemeAddsAFoldingToggleToNestedElements(): void
    {
        $dump = $this->html(['a' => [1], 'b' => 2]);

        $this->assertSame(2, substr_count($dump, 'class="gdump-toggle"'), 'One toggle per non-empty array');
        $this->assertSame(1, substr_count($dump, '<script>'));
        $this->assertStringNotContainsString('display:none', $dump, 'Arrays start unfolded');
    }

    public function testHtmlThemeHasNoToggleForEmptyOrScalarValues(): void
    {
        $this->assertStringNotContainsString('class="gdump-toggle"', $this->html([], 'text', new \stdClass()));
    }

    public function testHtmlThemeStartsWithTheMethodsFolded(): void
    {
        $dumper = (new Dumper(new ThemeHTML()))->setTraceIndex(Dumper::TRACE_DISABLED);

        $dump = $dumper->dump(new WithMembers());

        $this->assertSame(1, substr_count($dump, 'display:none'));
        $this->assertStringContainsString('METHODS', $dump);
        $this->assertStringContainsString('rename', $dump);
    }

    // -------------------------------------------------------------------------
    // Hostile or costly values
    // -------------------------------------------------------------------------

    public function testSensitiveParametersStayHidden(): void
    {
        $dump = $this->text(new \SensitiveParameterValue('hunter2'));

        $this->assertMatchesRegularExpression('/object\(SensitiveParameterValue #\d+\)/', $dump);
        $this->assertStringNotContainsString('hunter2', $dump);
    }

    public function testDebugInfoReplacesTheProperties(): void
    {
        $dump = $this->text(new class {
            public function __construct(private string $password = 'hunter2')
            {
            }

            /** @return array<string, string> */
            public function __debugInfo(): array
            {
                return ['login' => 'john', 'size' => (string) strlen($this->password)];
            }
        });

        $this->assertStringContainsString("\$login = string(4) 'john'", $dump);
        $this->assertStringNotContainsString("string(7) 'hunter2'", $dump);
    }

    public function testAFailingDebugInfoFallsBackToTheProperties(): void
    {
        $dump = $this->text(new class {
            public int $id = 7;

            /** @return array<string, string> */
            public function __debugInfo(): array
            {
                throw new \LogicException('not ready');
            }
        });

        $this->assertStringContainsString('public $id = int 7', $dump);
    }

    public function testASharedObjectIsExpandedOnce(): void
    {
        $shared = new \stdClass();
        $shared->name = 'unique';

        $dump = $this->text(['a' => $shared, 'b' => $shared]);

        $this->assertSame(1, substr_count($dump, 'unique'));
        $this->assertStringContainsString("'a' => object(stdClass #" . spl_object_id($shared) . ')', $dump);
        $this->assertStringContainsString(
            "'b' => object(stdClass #" . spl_object_id($shared) . ') *SHOWN ABOVE*',
            $dump
        );
        $this->assertStringNotContainsString('SHOWN ABOVE', $this->text($shared), 'each dump starts afresh');
    }

    public function testASharedObjectCutByTheDepthLimitIsExpandedAgainHigher(): void
    {
        $object = new \stdClass();
        $object->list = ['found'];
        $dumper = (new Dumper(new ThemeText(), maxDepth: 2))->setTraceIndex(Dumper::TRACE_DISABLED);

        $this->assertStringContainsString("'found'", $dumper->dump([[$object], $object]));
    }

    public function testAGraphOfLinkedObjectsDoesNotExplode(): void
    {
        $tags = array_map(static fn (): \stdClass => new \stdClass(), range(1, 20));
        $posts = array_map(static fn (): object => (object) ['tags' => $tags], range(1, 20));
        foreach ($tags as $tag) {
            $tag->posts = $posts;
        }

        $this->assertLessThan(200_000, strlen($this->text($posts)));
    }

    public function testAnArrayReferringToItselfIsCut(): void
    {
        $array = [];
        for ($i = 0; $i < 5; $i++) {
            $array[$i] = &$array;
        }
        $dumper = (new Dumper(new ThemeText(), maxItems: 100))->setTraceIndex(Dumper::TRACE_DISABLED);

        $dump = $dumper->dump($array);

        $this->assertStringContainsString('*TOO MANY ITEMS*', $dump);
        $this->assertLessThan(1_000, substr_count($dump, "\n"));
        $this->assertStringNotContainsString('TOO MANY', $dumper->dump(range(1, 50)), 'each dump starts afresh');
    }

    public function testPrivatePropertiesOfTheParentClassesAreListed(): void
    {
        $child = new ChildWithMembers();

        $this->assertStringContainsString('private $own = int 1', $this->text(new class {
            private int $own = 1;
        }));
        $this->assertStringContainsString('private ' . ParentWithMembers::class . '::$hidden = int 1', $this->text($child));
        $this->assertStringContainsString('private $hidden = int 2', $this->text($child));
    }

    public function testTheContentOfNativeObjectsIsShown(): void
    {
        $this->assertStringContainsString('2026-01-02 03:04:05', $this->text(new \DateTimeImmutable('2026-01-02 03:04:05')));
        $this->assertStringContainsString("'inside'", $this->text(new \ArrayObject(['inside'])));
        $this->assertStringContainsString(
            "\$message = string(5) 'hello'",
            $this->text(serialize((object) ['message' => 'hello'])),
        );
        $this->assertStringContainsString("'x'", $this->text('O:7:"Missing":1:{s:1:"a";s:1:"x";}'));
    }

    public function testAFailingTypeDoesNotShiftTheNextDumps(): void
    {
        $type = new FailingType();
        $dumper = (new Dumper(new ThemeText(), [$type]))->setTraceIndex(Dumper::TRACE_DISABLED);
        $type->dumper = $dumper;

        try {
            $dumper->dump('fail');
            $this->fail('The exception must not be swallowed.');
        } catch (\LogicException) {
            $this->assertSame('', $dumper->getIndent());
        }
    }

    public function testTextThemeDoesNotSendControlCharactersToTheTerminal(): void
    {
        $dump = $this->text("\e[2J\rspoofed\x7F", ["\e]0;title\x07" => 1], "tab\tand\nline");

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $dump);
        $this->assertStringContainsString('\x1B[2J\x0Dspoofed\x7F', $dump);
        $this->assertStringContainsString("tab\tand\nline", $dump);
    }

    public function testHtmlThemeEscapesTheCodeOfAnException(): void
    {
        $exception = new class extends \Exception {
            protected $code = '<img src=x>';
        };

        $this->assertStringNotContainsString('<img', $this->html($exception));
    }

    public function testAnExtendedHtmlThemeRestylesTheValues(): void
    {
        $theme = new class extends ThemeHTML {
            protected const STYLE_VALUE = ['integer' => 'color:hotpink'];
        };

        $this->assertStringContainsString('hotpink', (new Dumper($theme))->dump(1));
    }

    public function testPropertyHooksAreNotRun(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Property hooks need PHP 8.4.');
        }

        $dump = $this->text(require __DIR__ . '/Fixtures/hooked.php');

        $this->assertStringContainsString("\$name = string(3) 'raw'", $dump);
    }

    public function testALazyObjectIsNotInitialized(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Lazy objects need PHP 8.4.');
        }

        $lazy = (new \ReflectionClass(WithMembers::class))->newLazyGhost(static function (): void {
            throw new \LogicException('initialized');
        });

        $this->assertStringContainsString('*LAZY, NOT INITIALIZED*', $this->text($lazy));
    }

    public function testSerializedStringWithExtraBytesRaisesNoWarning(): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $dump = $this->text('O:8:"stdClass":0:{}}');
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertStringStartsWith('serialized ', trim($dump));
    }

    public function testAnEnumCaseAlreadyShownKeepsItsName(): void
    {
        $dump = $this->text([Suit::Hearts, Suit::Hearts]);

        $this->assertStringContainsString('object(' . Suit::class . '::Hearts) *SHOWN ABOVE*', $dump);
    }

    public function testNativePropertiesAreListed(): void
    {
        $document = new \DOMDocument();
        $document->loadXML('<root><child/></root>');

        $dump = $this->text($document);

        $this->assertStringContainsString("|- public \$nodeName = string(9) '#document'", $dump);
        $this->assertStringContainsString('|- public $documentElement = object(DOMElement)', $dump);
        $this->assertStringNotContainsString("'child'", $dump);
    }

    public function testEachArgumentHasItsOwnBudget(): void
    {
        $dumper = (new Dumper(new ThemeText(), maxItems: 5))->setTraceIndex(Dumper::TRACE_DISABLED);

        $dump = $dumper->dump(range(1, 50), 'second', ['third']);

        $this->assertSame(1, substr_count($dump, 'TOO MANY'));
        $this->assertStringContainsString("'third'", $dump);
    }

    public function testArgumentsAreSeparatedByABlankLine(): void
    {
        $object = new \stdClass();
        $dump = str_replace("\r\n", "\n", $this->text($object, $object));

        $this->assertMatchesRegularExpression('/\n\nobject\(stdClass #\d+\) \*SHOWN ABOVE\*/', $dump);
    }
}

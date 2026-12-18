<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Tools\QrGraphParity;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ParityChecker;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\QrGraphDump;

/**
 * The comparison on hand-built extension output: the cases a fixture app cannot produce, or cannot produce
 * without the extension changing underneath the test.
 */
final class ParityCheckerTest extends TestCase
{
    private const AXES = [
        'cacheable',
        'cacheableArguments',
        'cacheableResponse',
        'donutCache',
        'httpCache',
        'embed',
        'refresh',
        'purge',
        'collection',
    ];

    public function testAnEmptyApplicationExercisesNothing(): void
    {
        $report = $this->compare([], $this->extension([]));

        self::assertSame(0, $report->exitCode());
        self::assertSame([...self::AXES, 'layout', 'dependsOn'], $report->summary['notExercised']);
        self::assertSame(['compared' => 0, 'agree' => 0, 'diff' => 0], $report->summary['axes']['node']);
    }

    public function testAnAxisOnlyOneSideHasIsExercisedAndDiffers(): void
    {
        $dump = [$this->row('app://self/a', ['donutCache' => true])];
        $report = $this->compare($dump, $this->extension([$this->resource('app://self/a')]));

        self::assertSame(1, $report->exitCode());
        self::assertSame('donutCache', $report->findings[0]['axis']);
        self::assertSame('dump_only', $report->findings[0]['side']);
        self::assertNotContains('donutCache', $report->summary['notExercised']);
    }

    public function testDependsOnIsComparedWhenTheExtensionReportsIt(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('DependsOn', 'onGet', [$this->uri('app://self/b{?id}')]),
            $this->method('DependsOn', 'onGet', [$this->uri('app://self/c')]),
        ]);
        $row = $this->row('app://self/a', ['methods' => ['onGet' => ['source' => 'src/A.php:9', 'dependsOn' => [
            ['uri' => 'app://self/b', 'template' => 'app://self/b{?id}'],
            ['uri' => 'app://self/d'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource], ['DependsOn']));

        self::assertSame(
            [['dependsOn', 'extension_only', 'app://self/c'], ['dependsOn', 'dump_only', 'app://self/d']],
            array_map(static fn (array $f): array => [
                $f['axis'],
                $f['side'],
                $f['dump']['uri'] ?? $f['extension']['uri'],
            ], $report->findings),
        );
        self::assertSame(['compared' => 3, 'agree' => 1, 'diff' => 2], $report->summary['axes']['dependsOn']);
        self::assertNotContains('dependsOn', $report->summary['notExercised']);
        self::assertArrayNotHasKey('dependsOn', (array) $report->summary['notCompared']);
    }

    public function testDependsOnIsReadOnOnGetOnBothSides(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('DependsOn', 'onPost', [['name' => 'uri', 'type' => 'string', 'value' => 'app://self/b']]),
        ]);
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:9', 'dependsOn' => [
            ['uri' => 'app://self/b'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource], ['DependsOn']));

        // a #[DependsOn] anywhere but onGet is read by neither side, and does not make the method listed
        self::assertSame([], $report->findings);
        self::assertSame(['compared' => 0, 'agree' => 0, 'diff' => 0], $report->summary['axes']['dependsOn']);
        self::assertSame(1, $report->summary['skipped']['dependsOnOnAMethodOtherThanOnGet']);
    }

    public function testADeclarationTheExtensionCouldNotReadIsNotReportedAsMissing(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('Purge', 'onPost', [['name' => 'uri', 'type' => 'dynamic', 'value' => null]]),
        ]);
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:20', 'purge' => [
            ['uri' => 'app://self/a', 'implicit' => 'onGet'],
            ['uri' => 'app://self/b'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(
            1,
            $report->summary['skipped']['dumpEntriesBehindAnExtensionDeclarationNotComparable'],
        );
        self::assertSame(['compared' => 0, 'agree' => 0, 'diff' => 0], $report->summary['axes']['purge']);
        self::assertSame(['purge' => ['notLiteral' => 1]], (array) $report->summary['writtenArgumentsNotComparable']);
    }

    public function testOneUnreadableDeclarationMasksOneDumpEntryNotEveryOne(): void
    {
        // two #[Purge] on onPost, one of them `uri: self::X`; the extension reads that one as unreadable and
        // loses the other altogether: the dump's two entries cannot both be put down to the unreadable one
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('Purge', 'onPost', [['name' => 'uri', 'type' => 'dynamic', 'value' => null]]),
        ]);
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:20', 'purge' => [
            ['uri' => 'app://self/a', 'implicit' => 'onGet'],
            ['uri' => 'app://self/b'],
            ['uri' => 'app://self/c'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertCount(1, $report->findings);
        self::assertSame('purge', $report->findings[0]['axis']);
        self::assertSame('dump_only', $report->findings[0]['side']);
        self::assertSame(
            1,
            $report->summary['skipped']['dumpEntriesBehindAnExtensionDeclarationNotComparable'],
        );
        self::assertSame(['compared' => 1, 'agree' => 0, 'diff' => 1], $report->summary['axes']['purge']);
    }

    public function testAWrittenTargetThatIsPositionalOrPathOnlyIsNotComparableAndMasksOneDumpEntryEach(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost', 'onDelete'], [
            $this->method('Purge', 'onPost', [['name' => null, 'type' => 'string', 'value' => 'app://self/b']]),
            $this->method('Purge', 'onPost', [['name' => 'uri', 'type' => 'string', 'value' => '/c']]),
            $this->method('Refresh', 'onDelete', [['name' => 'uri', 'type' => 'string', 'value' => 'app://self/d']]),
        ]);
        $row = $this->row('app://self/a', ['methods' => [
            'onPost' => ['source' => 'src/A.php:20', 'purge' => [
                ['uri' => 'app://self/b'],
                ['uri' => 'app://self/c'],
            ]],
            'onDelete' => ['source' => 'src/A.php:30', 'refresh' => [['uri' => 'app://self/d']]],
        ]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        // the qualified `app://self/c` is the dump's; the check holds no rule that turns `/c` into it
        self::assertSame([], $report->findings);
        self::assertSame(
            2,
            $report->summary['skipped']['dumpEntriesBehindAnExtensionDeclarationNotComparable'],
        );
        self::assertSame(
            ['purge' => ['positional' => 1, 'pathOnly' => 1]],
            (array) $report->summary['writtenArgumentsNotComparable'],
        );
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $report->summary['axes']['refresh']);
    }

    public function testAPurgeAllTheDumpHasNoFieldForIsCountedAsNotComparedAndIsNoFinding(): void
    {
        // qr-graph's dump has nothing to compare #[PurgeAll] with, on a method or on the class
        $class = $this->method('PurgeAll', null, []);
        $class['target'] = 'class';
        $resource = $this->resource('app://self/a', ['onGet'], [$this->method('PurgeAll', 'onGet', []), $class]);

        $report = $this->compare([$this->row('app://self/a', [])], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(['purgeAll' => 2], (array) $report->summary['notCompared']);
        // it is on no axis: nothing about it is counted as compared or agreeing
        foreach ($report->summary['axes'] as $axis) {
            self::assertSame(0, $axis['diff']);
        }
    }

    public function testNothingIsNotComparedWhenTheExtensionReportsNoPurgeAll(): void
    {
        $report = $this->compare(
            [$this->row('app://self/a', [])],
            $this->extension([$this->resource('app://self/a')]),
        );

        self::assertArrayNotHasKey('purgeAll', (array) $report->summary['notCompared']);
    }

    public function testRefreshAndPurgeOnOnGetAreNotReadAndDoNotListTheMethod(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Purge', 'onGet', [['name' => 'uri', 'type' => 'string', 'value' => 'app://self/b']]),
            $this->method('Refresh', 'onGet', [['name' => 'uri', 'type' => 'string', 'value' => 'app://self/c']]),
        ]);

        $report = $this->compare([$this->row('app://self/a', [])], $this->extension([$resource]));

        // qr-graph reads them on onPost, onPut, onPatch and onDelete only: nothing to find, and onGet is not one
        // it would list for them
        self::assertSame([], $report->findings);
        self::assertSame(2, $report->summary['skipped']['refreshPurgeOnNonWriteMethod']);
        self::assertSame(1, $report->summary['axes']['methods']['unobservable']);
        self::assertSame(['compared' => 0, 'agree' => 0, 'diff' => 0], $report->summary['axes']['purge']);
    }

    public function testAnEmbedOnAWriteMethodIsOneQrGraphListsTheMethodBy(): void
    {
        $resource = $this->resource('app://self/a', ['onPost'], [
            $this->method('Embed', 'onPost', [['name' => 'rel', 'type' => 'string', 'value' => 'x']], 100),
        ]);
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'x',
            'method' => 'onPost',
            'targetUri' => 'app://self/b',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];

        $report = $this->compare([$this->row('app://self/a', [])], $this->extension([$resource]));

        // qr-graph reads #[Embed] on every method, so the dump should list onPost: it does not
        self::assertSame(
            [['methods', 'extension_only'], ['embed', 'extension_only']],
            array_map(static fn (array $f): array => [$f['axis'], $f['side']], $report->findings),
        );
    }

    public function testADynamicCacheableArgumentIsNotComparableAndNeverAgrees(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            ['target' => 'class'] + $this->method('Cacheable', null, [
                ['name' => 'expiry', 'type' => 'dynamic', 'value' => null],
                ['name' => 'expirySecond', 'type' => 'number', 'value' => '3_600'],
                ['name' => 'unknown', 'type' => 'string', 'value' => 'x'],
            ]),
        ]);
        $row = $this->row('app://self/a', ['cacheable' => [
            'expiry' => 'short',
            'expirySecond' => 3600,
            'expiryAt' => '',
            'type' => 'value',
        ]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        $arguments = $report->summary['axes']['cacheableArguments'];
        self::assertSame(1, $arguments['compared']);
        self::assertSame(1, $arguments['agree']);
        self::assertSame(2, $arguments['notComparable']);
        self::assertSame(1, $report->summary['skipped']['cacheableArgumentsDynamic']);
        self::assertSame(1, $report->summary['skipped']['cacheableArgumentsWithoutADumpField']);
        // the unit is listed, with the one argument that was compared and the two that were not
        self::assertSame(1, $arguments['notCompared']['units']);
        self::assertSame(0, $arguments['notCompared']['noneComparable']);
        self::assertSame(
            [
                ['argument' => 'expiry', 'reason' => 'notLiteral'],
                ['argument' => 'unknown', 'reason' => 'noDumpField'],
            ],
            $arguments['notCompared']['listed'][0]['notComparable'],
        );
    }

    public function testACacheableWhoseWrittenArgumentsAreAllUncomparableIsListedAndStillPresent(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            ['target' => 'class'] + $this->method('Cacheable', null, [
                ['name' => 'expiry', 'type' => 'dynamic', 'value' => null],
            ]),
        ]);
        $row = $this->row('app://self/a', ['cacheable' => [
            'expiry' => 'short',
            'expirySecond' => 3600,
            'expiryAt' => '',
            'type' => 'value',
        ]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $report->summary['axes']['cacheable']);
        $arguments = $report->summary['axes']['cacheableArguments'];
        self::assertSame(0, $arguments['compared']);
        self::assertSame(1, $arguments['notCompared']['noneComparable']);
        self::assertSame('app://self/a', $arguments['notCompared']['listed'][0]['uri']);
        self::assertNotContains('cacheableArguments', $report->summary['notExercised']);
    }

    public function testTwoEmbedsAtTheSameOffsetOfDifferentFilesAreEachPairedWithTheirOwnRelation(): void
    {
        // an inherited method's attribute sits in the parent's file: offset 100 there is not offset 100 here
        $own = $this->method('Embed', 'onGet', [['name' => 'rel', 'type' => 'string', 'value' => 'mine']], 100);
        $inherited = ['file' => 'src/Base.php'] + $this->method(
            'Embed',
            'onPut',
            [['name' => 'rel', 'type' => 'string', 'value' => 'theirs']],
            100,
        );
        $resource = $this->resource('app://self/a', ['onGet', 'onPut'], [$own, $inherited]);
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'mine',
            'method' => 'onGet',
            'targetUri' => 'app://self/b',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'theirs',
            'method' => 'onPut',
            'targetUri' => 'app://self/c',
            'file' => 'src/Base.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => [
            'onGet' => ['source' => 'src/A.php:14', 'embed' => [['rel' => 'mine', 'uri' => 'app://self/b']]],
            'onPut' => ['source' => 'src/Base.php:14', 'embed' => [['rel' => 'theirs', 'uri' => 'app://self/c']]],
        ]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(['compared' => 2, 'agree' => 2, 'diff' => 0], $report->summary['axes']['embed']);
    }

    public function testAnEmbedTheExtensionCouldNotResolveShowsWhy(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Embed', 'onGet', [
                ['name' => null, 'type' => 'string', 'value' => 'stock'],
                ['name' => null, 'type' => 'string', 'value' => 'app://self/b'],
            ], 100),
        ]);
        $resource['unresolved'][] = [
            'kind' => 'embed',
            'rel' => 'app://self/b',
            'method' => 'onGet',
            'argument' => 'src',
            'reason' => 'missing',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onGet' => [
            'source' => 'src/A.php:14',
            'embed' => [['rel' => 'stock', 'uri' => 'app://self/b']],
        ]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame(
            [['embed', 'extension_only', 'app://self/b'], ['embed', 'dump_only', 'stock']],
            array_map(static fn (array $f): array => [
                $f['axis'],
                $f['side'],
                ($f['dump'] ?? $f['extension'])['rel'],
            ], $report->findings),
        );
        self::assertSame('missing', $report->findings[0]['extension']['unresolved']);
        self::assertSame('src/A.php:10', $report->findings[0]['source']);
    }

    public function testAnEmbedWhoseRelTheExtensionCouldNotReadIsNotAnEmbedWithAnEmptyRel(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Embed', 'onGet', [['name' => 'src', 'type' => 'string', 'value' => 'app://self/b']], 100),
        ]);
        $resource['unresolved'][] = [
            'kind' => 'embed',
            'rel' => '',
            'method' => 'onGet',
            'argument' => 'rel',
            'reason' => 'not_literal',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onGet' => [
            'source' => 'src/A.php:14',
            'embed' => [['rel' => 'stock', 'uri' => 'app://self/b']],
        ]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        // no extension-side embed keyed by the empty rel, and the dump's one embed is not a finding either: it
        // is counted as behind a declaration the extension could not read
        self::assertSame([], $report->findings);
        self::assertSame(
            ['embed' => ['relNotLiteral' => 1]],
            (array) $report->summary['writtenArgumentsNotComparable'],
        );
        self::assertSame(1, $report->summary['skipped']['dumpEntriesBehindAnExtensionDeclarationNotComparable']);
        self::assertSame(['compared' => 0, 'agree' => 0, 'diff' => 0], $report->summary['axes']['embed']);
    }

    public function testALinkWhoseRelTheExtensionCouldNotReadMasksOneDumpCollection(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('Link', 'onGet', [['name' => 'href', 'type' => 'string', 'value' => 'app://self/b']], 100),
        ]);
        $resource['unresolved'][] = [
            'kind' => 'link',
            'rel' => '',
            'method' => 'onGet',
            'argument' => 'rel',
            'reason' => 'not_literal',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:20', 'purge' => [
            ['uri' => 'app://self/b', 'collection' => true],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(
            ['collection' => ['relNotLiteral' => 1]],
            (array) $report->summary['writtenArgumentsNotComparable'],
        );
    }

    public function testATargetNoResourceServesIsComparedByItsWrittenForm(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Embed', 'onGet', [
                ['name' => 'rel', 'type' => 'string', 'value' => 'x'],
                ['name' => 'src', 'type' => 'string', 'value' => '/gone{?id}'],
            ], 100),
        ]);
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'x',
            'method' => 'onGet',
            'targetUri' => 'app://self/gone',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onGet' => ['source' => 'src/A.php:14', 'embed' => [
            ['rel' => 'x', 'uri' => 'app://self/gone', 'template' => 'app://self/gone{?id}'],
        ]]]]);

        $same = $this->compare([$row], $this->extension([$resource]));
        $row['methods']['onGet']['embed'][0]['uri'] = 'app://self/Gone';
        $other = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $same->findings);
        self::assertSame('differs', $other->findings[0]['side']);
        self::assertSame('app://self/Gone', $other->findings[0]['dump']['uri']);
        self::assertSame('app://self/gone', $other->findings[0]['extension']['uri']);
    }

    public function testAUriTheExtensionListsMustResolveBackToTheClassItWasListedFor(): void
    {
        $resource = $this->resource('app://self/a');
        $resource['fqn'] = 'Acme\\another';

        $report = $this->compare([$this->row('app://self/a', [])], $this->extension([$resource]));

        self::assertSame(1, $report->exitCode());
        self::assertSame(['compared' => 1, 'agree' => 0, 'diff' => 1], $report->summary['axes']['nodeRoundTrip']);
        $roundTrip = array_values(array_filter(
            $report->findings,
            static fn (array $f): bool => $f['axis'] === 'nodeRoundTrip',
        ));
        self::assertCount(1, $roundTrip);
        self::assertSame('extension_only', $roundTrip[0]['side']);
        self::assertSame(
            ['uri' => 'app://self/a', 'listedFor' => 'Acme\\another', 'resolvesTo' => 'Acme\\app://self/a'],
            $roundTrip[0]['extension'],
        );
    }

    public function testTwoDumpUrisThatResolveToOneClassAreReportedNotDropped(): void
    {
        $rows = [
            $this->row('app://self/foo-bar', []),
            $this->row('app://self/foobar', ['donutCache' => true]),
        ];

        $report = $this->compare($rows, $this->extension([$this->resource('app://self/foobar')]));

        self::assertSame(
            [['node', 'app://self/foobar', 'differs']],
            array_map(static fn (array $f): array => [$f['axis'], $f['uri'], $f['side']], $report->findings),
        );
        self::assertSame(
            ['uri' => 'app://self/foobar', 'sameClassAs' => 'app://self/foo-bar'],
            $report->findings[0]['dump'],
        );
        self::assertSame(['compared' => 2, 'agree' => 1, 'diff' => 1], $report->summary['axes']['node']);
    }

    public function testAClassTheExtensionListsUnderTwoUrisIsReported(): void
    {
        $extension = $this->extension([$this->resource('app://self/a')]);
        $extension['duplicates'] = [['uri' => 'app://self/a-copy', 'of' => 'app://self/a']];

        $report = $this->compare([$this->row('app://self/a', [])], $extension);

        self::assertSame(
            [['node', 'app://self/a-copy', 'extension_only']],
            array_map(static fn (array $f): array => [$f['axis'], $f['uri'], $f['side']], $report->findings),
        );
        self::assertSame(1, $report->summary['extension']['duplicateListings']);
    }

    public function testAnHttpCacheOnAMethodIsNotReadAndAClassOneIsPresence(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            ['target' => 'class'] + $this->method('HttpCache', null, [
                ['name' => 'maxAge', 'type' => 'number', 'value' => '60'],
            ]),
            $this->method('HttpCache', 'onGet', []),
        ]);

        $same = $this->compare(
            [$this->row('app://self/a', ['httpCache' => 'max-age=60'])],
            $this->extension([$resource]),
        );
        $missing = $this->compare([$this->row('app://self/a', [])], $this->extension([$resource]));

        self::assertSame([], $same->findings);
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $same->summary['axes']['httpCache']);
        self::assertSame(1, $same->summary['skipped']['httpCacheOnAMethod']);
        self::assertSame('extension_only', $missing->findings[0]['side']);
        self::assertSame('httpCache', $missing->findings[0]['axis']);
    }

    public function testACollectionLinkTheExtensionCouldNotResolveMasksOneDumpCollection(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('Link', 'onGet', [['name' => 'rel', 'type' => 'string', 'value' => 'collection']], 100),
        ]);
        $resource['unresolved'][] = [
            'kind' => 'link',
            'rel' => 'collection',
            'method' => 'onGet',
            'argument' => 'href',
            'reason' => 'not_literal',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:20', 'purge' => [
            ['uri' => 'app://self/b', 'collection' => true],
            ['uri' => 'app://self/c', 'collection' => true],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame(
            [['collection', 'dump_only']],
            array_map(static fn (array $f): array => [$f['axis'], $f['side']], $report->findings),
        );
        self::assertSame(
            ['collection' => ['not_literal' => 1]],
            (array) $report->summary['writtenArgumentsNotComparable'],
        );
    }

    public function testALayoutPartTheExtensionReadsAsAnEmbedAtTheOffsetOfAnAttributeIsNotThatAttributesRelation(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Embed', 'onGet', [['name' => 'rel', 'type' => 'string', 'value' => 'own']], 100),
        ]);
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'own',
            'method' => 'onGet',
            'targetUri' => 'app://self/b',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
            'origin' => null,
        ];
        // a part of the layout, in the same file at the same offset (the layout class may be this very file)
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'part',
            'method' => 'onGet',
            'targetUri' => 'app://self/c',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
            'origin' => 'layout',
        ];
        $row = $this->row('app://self/a', ['methods' => [
            'onGet' => ['source' => 'src/A.php:14', 'embed' => [['rel' => 'own', 'uri' => 'app://self/b']]],
        ]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $report->summary['axes']['embed']);
    }

    /** @dataProvider layoutCases */
    public function testLayoutCasesTheFixtureCannotProduce(
        ?array $dumpLayout,
        ?array $extensionLayout,
        array $classAttributesNotRead,
        array $expectedFindings,
        array $expectedAxis,
        array $expectedNotComparable,
        int $expectedMasked,
    ): void {
        $resource = $this->resource('app://self/a');
        $resource['layout'] = $extensionLayout;
        $resource['classAttributesNotRead'] = $classAttributesNotRead;
        $fields = $dumpLayout === null ? [] : ['layout' => $dumpLayout];

        $report = $this->compare([$this->row('app://self/a', $fields)], $this->extension([$resource]));

        self::assertSame($expectedFindings, array_map(
            static fn (array $f): array => [$f['axis'], $f['side'], array_keys($f['dump'] ?? $f['extension'] ?? [])],
            $report->findings,
        ));
        self::assertSame($expectedAxis, $report->summary['axes']['layout']);
        self::assertSame($expectedNotComparable, (array) $report->summary['writtenArgumentsNotComparable']);
        self::assertSame(
            $expectedMasked,
            $report->summary['skipped']['dumpEntriesBehindAnExtensionDeclarationNotComparable'],
        );
    }

    /** @return iterable<string,array<int,mixed>> */
    public static function layoutCases(): iterable
    {
        $dump = [
            'name' => 'ContentPage',
            'class' => 'Acme\\Layout\\ContentPage',
            'source' => 'src/Layout/ContentPage.php:11',
            'embed' => [['rel' => 'header', 'uri' => 'app://self/header']],
        ];
        $extension = [
            'class' => 'Acme\\Layout\\ContentPage',
            'name' => 'ContentPage',
            'appliesToOnGet' => true,
            'parts' => [['rel' => 'header', 'uri' => 'app://self/header', 'detail' => null]],
            'embedUnresolved' => null,
            'problems' => [],
        ];
        $agree = ['compared' => 1, 'agree' => 1, 'diff' => 0];
        $differs = ['compared' => 1, 'agree' => 0, 'diff' => 1];

        yield 'both list the same layout' => [$dump, $extension, [], [], $agree, [], 0];
        yield 'a class that has no onGet is no layout of the dump, and is counted apart' => [
            null,
            ['appliesToOnGet' => false] + $extension,
            [],
            [],
            ['compared' => 0, 'agree' => 0, 'diff' => 0, 'unobservable' => 1],
            [],
            0,
        ];
        yield 'a layout the dump lists on a class the extension finds no onGet in' => [
            $dump,
            ['appliesToOnGet' => false] + $extension,
            [],
            [['layout', 'differs', ['appliesToOnGet']]],
            $differs,
            [],
            0,
        ];
        yield 'no onGet found in a class chain that could not be read is not a disagreement' => [
            $dump,
            ['appliesToOnGet' => null] + $extension,
            [],
            [],
            $agree,
            [],
            0,
        ];
        yield 'the same without a layout in the dump is counted apart' => [
            null,
            ['appliesToOnGet' => null] + $extension,
            [],
            [],
            ['compared' => 0, 'agree' => 0, 'diff' => 0, 'unobservable' => 1],
            [],
            0,
        ];
        yield 'a problem BEAR.Resource would reject is a difference' => [
            $dump,
            ['problems' => [['reason' => 'no_own_embed', 'detail' => 'X']]] + $extension,
            [],
            [['layout', 'differs', ['problems']]],
            $differs,
            [],
            0,
        ];
        yield 'an EMBED the extension could not evaluate is not agreement' => [
            $dump,
            ['embedUnresolved' => 'unsupported_expression: function_call', 'parts' => []] + $extension,
            [],
            [],
            ['compared' => 0, 'agree' => 0, 'diff' => 0],
            ['layout' => ['embedNotEvaluated' => 1]],
            1,
        ];
        yield 'a part that is not a resource URI is not agreement' => [
            $dump,
            ['parts' => [['rel' => 'header', 'uri' => null, 'detail' => 'not_a_string']]] + $extension,
            [],
            [],
            ['compared' => 0, 'agree' => 0, 'diff' => 0],
            ['layout' => ['partNotAResourceUri' => 1]],
            1,
        ];
        yield 'a class attribute that was not read may be the layout the dump lists' => [
            $dump,
            null,
            ['Acme\\Layout\\ContentPage'],
            [],
            ['compared' => 0, 'agree' => 0, 'diff' => 0],
            ['layout' => ['classAttributeNotRead' => 1]],
            1,
        ];
        yield 'a layout the dump lists and the extension does not know is a finding' => [
            $dump,
            null,
            [],
            [['layout', 'dump_only', ['class', 'name', 'parts', 'appliesToOnGet', 'problems']]],
            $differs,
            [],
            0,
        ];
        yield 'a layout only the extension lists is a finding' => [
            null,
            $extension,
            [],
            [['layout', 'extension_only', ['class', 'name', 'parts', 'appliesToOnGet', 'problems']]],
            $differs,
            [],
            0,
        ];
    }

    public function testAnEmbedSrcWrittenPositionallyHasNoTemplateToCompare(): void
    {
        $resource = $this->resource('app://self/a', ['onGet'], [
            $this->method('Embed', 'onGet', [
                ['name' => 'rel', 'type' => 'string', 'value' => 'x'],
                ['name' => null, 'type' => 'string', 'value' => 'app://self/other'],
            ], 100),
        ]);
        $resource['relations'][] = [
            'kind' => 'embed',
            'rel' => 'x',
            'method' => 'onGet',
            'targetUri' => 'app://self/b',
            'file' => 'src/A.php',
            'byteOffset' => 100,
            'line' => 12,
        ];
        $row = $this->row('app://self/a', ['methods' => ['onGet' => ['source' => 'src/A.php:14', 'embed' => [
            ['rel' => 'x', 'uri' => 'app://self/b', 'template' => 'app://self/b{?id}'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        // the target is the extension's own resolution and agrees; no constructor position is guessed for `src`
        self::assertSame([], $report->findings);
        self::assertSame(['embed' => ['positional' => 1]], (array) $report->summary['writtenArgumentsNotComparable']);
    }

    public function testTwoDeclarationsOfOneKeyAreFoldedAndCounted(): void
    {
        $resource = $this->resource('app://self/a', ['onGet', 'onPost'], [
            $this->method('Purge', 'onPost', [$this->uri('app://self/b')]),
            $this->method('Purge', 'onPost', [$this->uri('app://self/b')]),
        ]);
        $row = $this->row('app://self/a', ['methods' => ['onPost' => ['source' => 'src/A.php:20', 'purge' => [
            ['uri' => 'app://self/b'],
        ]]]]);

        $report = $this->compare([$row], $this->extension([$resource]));

        self::assertSame([], $report->findings);
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $report->summary['axes']['purge']);
        self::assertSame(1, $report->summary['skipped']['declarationsSharingAKeyInTheExtension']);
        self::assertSame(0, $report->summary['skipped']['declarationsSharingAKeyInTheDump']);
    }

    public function testAResourceTheExtensionFailedOnIsAFinding(): void
    {
        $extension = $this->extension([]);
        $extension['errors'][] = ['uri' => 'app://self/a', 'stage' => 'describe', 'status' => 'parse_error'];

        $report = $this->compare([], $extension);

        self::assertSame(1, $report->exitCode());
        self::assertSame('error', $report->findings[0]['axis']);
        self::assertSame('parse_error', $report->findings[0]['extension']['status']);
        self::assertSame(1, $report->summary['extension']['errors']);
    }

    public function testTheReportIsJsonLinesWithTheSummaryLast(): void
    {
        $report = $this->compare([$this->row('app://self/a', [])], $this->extension([]));
        $lines = explode("\n", rtrim($report->toJsonl()));

        self::assertCount(2, $lines);
        $finding = json_decode($lines[0], true);
        self::assertSame(['axis', 'uri', 'side', 'dump', 'extension', 'source'], array_keys($finding));
        self::assertSame('node', $finding['axis']);
        self::assertArrayHasKey('summary', json_decode($lines[1], true));
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $extension
     */
    private function compare(array $rows, array $extension): \Suzumaze\BearPhpactor\Tools\QrGraphParity\ParityReport
    {
        $jsonl = '{"meta":{"version":7,"namespaces":{},"dir":"src/Resource"}}';
        foreach ($rows as $row) {
            $jsonl .= "\n" . json_encode($row, JSON_UNESCAPED_SLASHES);
        }

        return (new ParityChecker())->compare(
            QrGraphDump::fromJsonl($jsonl),
            $extension,
            static fn (string $uri): ?string => str_contains($uri, 'self/gone') || str_contains($uri, 'self/Gone')
                ? null
                : 'Acme\\' . strtolower(str_replace('-', '', $uri)),
        );
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private function row(string $uri, array $fields): array
    {
        return ['uri' => $uri, 'source' => 'src/A.php:5'] + $fields;
    }

    /**
     * @param list<array<string,mixed>> $resources
     * @param list<string> $supported
     * @return array<string,mixed>
     */
    private function extension(array $resources, array $supported = []): array
    {
        return ['supportedAttributes' => $supported, 'resources' => $resources, 'duplicates' => [], 'errors' => []];
    }

    /**
     * @param list<string> $methods
     * @param list<array<string,mixed>> $attributes
     * @return array<string,mixed>
     */
    private function resource(string $uri, array $methods = ['onGet'], array $attributes = []): array
    {
        return [
            'uri' => $uri,
            'fqn' => 'Acme\\' . strtolower(str_replace('-', '', $uri)),
            'path' => 'src/A.php',
            'methods' => $methods,
            'attributes' => $attributes,
            'relations' => [],
            'unresolved' => [],
        ];
    }

    /** @return array{name:string,type:string,value:string} the `uri` argument, written by name */
    private function uri(string $value): array
    {
        return ['name' => 'uri', 'type' => 'string', 'value' => $value];
    }

    /**
     * @param list<array<string,mixed>> $arguments
     * @return array<string,mixed>
     */
    private function method(string $name, ?string $method, array $arguments, int $byteStart = 0): array
    {
        return [
            'target' => 'method',
            'method' => $method,
            'name' => $name,
            'fqn' => 'BEAR\\Annotation\\' . $name,
            'arguments' => $arguments,
            'byteRange' => ['start' => $byteStart, 'end' => $byteStart + 10],
            'file' => 'src/A.php',
            'line' => 10,
        ];
    }
}

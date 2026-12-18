<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Tools\QrGraphParity;

use PHPUnit\Framework\TestCase;

/**
 * The extension's real output for the fixture app against a hand-written dump (see the fixture's README).
 */
final class ParityFixtureTest extends TestCase
{
    public function testTheHandWrittenDumpAgreesOnEveryAxis(): void
    {
        $report = FixtureReports::report();

        self::assertSame([], $report['findings']);
        $axes = $report['summary']['axes'];
        self::assertSame(['compared' => 10, 'agree' => 10, 'diff' => 0], $axes['node']);
        self::assertSame(['compared' => 10, 'agree' => 10, 'diff' => 0], $axes['nodeRoundTrip']);
        // 11 methods the dump lists (two each of Sale's and Offer's, inherited from Product); the 5 more the
        // extension finds declare nothing qr-graph lists them by
        self::assertSame(['compared' => 11, 'agree' => 11, 'diff' => 0, 'unobservable' => 5], $axes['methods']);
        self::assertSame(3, $axes['cacheable']['agree']);
        self::assertSame(2, $axes['cacheableArguments']['agree']);
        self::assertSame(2, $axes['cacheableResponse']['agree']);
        self::assertSame(1, $axes['donutCache']['agree']);
        self::assertSame(1, $axes['httpCache']['agree']);
        // Product's two embeds, Page\Index's two (one written with a constant), and the two Sale inherits
        self::assertSame(6, $axes['embed']['agree']);
        // Product's, and the onPut Sale and Offer inherit
        self::assertSame(3, $axes['refresh']['agree']);
        self::assertSame(1, $axes['purge']['agree']);
        self::assertSame(1, $axes['collection']['agree']);
        foreach ($axes as $axis) {
            self::assertSame(0, $axis['diff']);
        }
        // Page\Index's two (one written with a constant); Product's, which Sale inherits; Offer's own and,
        // overridden, Product's
        self::assertSame(6, $axes['dependsOn']['agree']);
        // Page\Index's layout, whose two parts are not in its onGet() embed: neither in the dump nor here
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $axes['layout']);
    }

    public function testSummaryNamesWhatNeitherSideHasAndWhatItDoesNotCompare(): void
    {
        $summary = FixtureReports::report()['summary'];

        self::assertSame([], $summary['notExercised']);
        self::assertSame([], $summary['notCompared']);
        self::assertSame(10, $summary['dump']['resources']);
        self::assertSame(10, $summary['extension']['resources']);
        // the spelling pairs are printed, not only counted
        self::assertSame(
            ['count' => 1, 'examples' => [['app://self/blog-posting', 'app://self/blogPosting']]],
            $summary['normalisation']['uriSpellingDiffers']['nodes'],
        );
    }

    public function testEveryCountSaysWhatItIsACountOf(): void
    {
        $summary = FixtureReports::report()['summary'];

        self::assertSame(array_keys($summary['axes']), array_keys($summary['axisNotes']));
        self::assertStringContainsString('arguments are cacheableArguments', $summary['axisNotes']['cacheable']);
        self::assertStringContainsString('does not resolve it', $summary['axisNotes']['refresh']);
        self::assertStringContainsString('does not resolve it', $summary['axisNotes']['purge']);
        self::assertStringContainsString('own resolution', $summary['axisNotes']['collection']);
        self::assertStringContainsString('unobservable', $summary['axisNotes']['methods']);
    }

    public function testACacheableUnitIsThePresenceOfTheAttributeAndItsArgumentsAreCountedApart(): void
    {
        $summary = FixtureReports::report()['summary'];

        // Stock writes #[Cacheable('short')]: present on both sides, and nothing in it can be compared
        self::assertSame(['compared' => 3, 'agree' => 3, 'diff' => 0], $summary['axes']['cacheable']);
        $arguments = $summary['axes']['cacheableArguments'];
        self::assertSame(['compared' => 2, 'agree' => 2, 'diff' => 0, 'notComparable' => 1], [
            'compared' => $arguments['compared'],
            'agree' => $arguments['agree'],
            'diff' => $arguments['diff'],
            'notComparable' => $arguments['notComparable'],
        ]);
        self::assertSame(1, $summary['skipped']['cacheableArgumentsPositional']);
        self::assertSame(
            [
                'units' => 1,
                'noneComparable' => 1,
                'listed' => [[
                    'uri' => 'app://self/product/stock',
                    'source' => 'src/Resource/App/Product/Stock.php:10',
                    'compared' => 0,
                    'notComparable' => [['argument' => '#0', 'reason' => 'positional']],
                ]],
            ],
            $arguments['notCompared'],
        );
    }

    public function testADumpThatDisagreesWithAnArgumentTheCheckCannotReadShowsUpAsNotCompared(): void
    {
        $report = FixtureReports::report(static function (array $rows): array {
            $rows['app://self/product/stock']['cacheable']['expiry'] = 'long';

            return $rows;
        });

        // not a finding, and not quiet either: the unit is in the summary, with nothing compared in it
        self::assertSame([], $report['findings']);
        $arguments = $report['summary']['axes']['cacheableArguments'];
        self::assertSame(2, $arguments['agree']);
        self::assertSame(1, $arguments['notCompared']['noneComparable']);
        self::assertSame('app://self/product/stock', $arguments['notCompared']['listed'][0]['uri']);
    }

    public function testAPathOnlyEmbedSrcIsNotComparedAsATemplateButItsTargetIs(): void
    {
        $summary = FixtureReports::report()['summary'];
        // one in Product, and the same attribute again on Sale, which inherits the method
        self::assertSame(['embed' => ['pathOnly' => 2]], (array) $summary['writtenArgumentsNotComparable']);

        // Product embeds `/products{?q}`: the dump qualifies it, the check does not, so its template is left out...
        $template = FixtureReports::report(static function (array $rows): array {
            $rows['app://self/product']['methods']['onGet']['embed'][1]['template'] = 'app://self/products{?name}';

            return $rows;
        });
        self::assertSame([], $template['findings']);

        // ...and its target, which the extension resolved, is still compared
        $target = FixtureReports::report(static function (array $rows): array {
            $rows['app://self/product']['methods']['onGet']['embed'][1]['uri'] = 'app://self/product/stock';

            return $rows;
        });
        self::assertSame([['embed', 'differs']], array_map(
            static fn (array $f): array => [$f['axis'], $f['side']],
            $target['findings'],
        ));
    }

    /**
     * @dataProvider perturbations
     * @param callable(array<string,array<string,mixed>>):array<string,array<string,mixed>> $perturb
     * @param list<array{string,string,string}> $expected axis, uri, side of every finding
     */
    public function testEachDisagreementIsFoundOnItsAxis(callable $perturb, array $expected): void
    {
        $findings = FixtureReports::report($perturb)['findings'];

        $found = array_map(
            static fn (array $f): array => [$f['axis'], $f['uri'], $f['side']],
            $findings,
        );
        sort($found);
        sort($expected);
        self::assertSame($expected, $found);
        foreach ($findings as $finding) {
            self::assertNotSame('', $finding['source']);
            self::assertTrue($finding['dump'] !== null || $finding['extension'] !== null);
        }
    }

    /** @return iterable<string,array{callable,list<array{string,string,string}>}> */
    public static function perturbations(): iterable
    {
        yield 'node only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/ghost'] = ['uri' => 'app://self/ghost', 'source' => 'src/Resource/App/Ghost.php:9'];

                return $rows;
            },
            [['node', 'app://self/ghost', 'dump_only']],
        ];
        yield 'node only in the extension' => [
            static function (array $rows): array {
                unset($rows['page://self/donut']);

                return $rows;
            },
            [['node', 'page://self/donut', 'extension_only']],
        ];
        yield 'method only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/product']['methods']['onPatch'] = [
                    'source' => 'src/Resource/App/Product.php:30',
                    'refresh' => [['uri' => 'app://self/product', 'implicit' => 'Cacheable']],
                ];

                return $rows;
            },
            [['methods', 'app://self/product', 'dump_only']],
        ];
        yield 'write method only in the extension' => [
            static function (array $rows): array {
                unset($rows['page://self/feed']['methods']['onPost']);

                return $rows;
            },
            [['methods', 'page://self/feed', 'extension_only']],
        ];
        yield 'implicit purge on a class the extension finds no onGet in' => [
            static function (array $rows): array {
                $rows['page://self/contact']['methods']['onPost'] = [
                    'source' => 'src/Resource/Page/Contact.php:14',
                    'purge' => [['uri' => 'page://self/contact', 'implicit' => 'onGet']],
                ];

                return $rows;
            },
            [['methods', 'page://self/contact', 'dump_only']],
        ];
        yield 'cacheable argument differs' => [
            static function (array $rows): array {
                $rows['app://self/blog-posting']['cacheable']['expirySecond'] = 61;

                return $rows;
            },
            [['cacheableArguments', 'app://self/blog-posting', 'differs']],
        ];
        yield 'cacheable only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/products']['cacheable'] = [
                    'expiry' => 'never',
                    'expirySecond' => 0,
                    'expiryAt' => '',
                    'type' => 'value',
                ];

                return $rows;
            },
            [['cacheable', 'app://self/products', 'dump_only']],
        ];
        yield 'cacheable only in the extension' => [
            static function (array $rows): array {
                unset($rows['app://self/product']['cacheable']);

                return $rows;
            },
            [['cacheable', 'app://self/product', 'extension_only']],
        ];
        yield 'cacheableResponse only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/products']['cacheableResponse'] = true;

                return $rows;
            },
            [['cacheableResponse', 'app://self/products', 'dump_only']],
        ];
        yield 'cacheableResponse only in the extension' => [
            static function (array $rows): array {
                unset($rows['page://self/index']['cacheableResponse']);

                return $rows;
            },
            [['cacheableResponse', 'page://self/index', 'extension_only']],
        ];
        yield 'method cacheableResponse only in the extension, which also lists the method' => [
            static function (array $rows): array {
                unset($rows['page://self/feed']['methods']['onGet']);

                return $rows;
            },
            [
                ['cacheableResponse', 'page://self/feed', 'extension_only'],
                ['methods', 'page://self/feed', 'extension_only'],
            ],
        ];
        yield 'donutCache only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/products']['donutCache'] = true;

                return $rows;
            },
            [['donutCache', 'app://self/products', 'dump_only']],
        ];
        yield 'donutCache only in the extension' => [
            static function (array $rows): array {
                unset($rows['page://self/donut']['donutCache']);

                return $rows;
            },
            [['donutCache', 'page://self/donut', 'extension_only']],
        ];
        yield 'httpCache only in the dump (an #[NoHttpCache] the extension does not report looks the same)' => [
            static function (array $rows): array {
                $rows['app://self/product']['httpCache'] = 'no-store';

                return $rows;
            },
            [['httpCache', 'app://self/product', 'dump_only']],
        ];
        yield 'httpCache only in the extension' => [
            static function (array $rows): array {
                unset($rows['app://self/products']['httpCache']);

                return $rows;
            },
            [['httpCache', 'app://self/products', 'extension_only']],
        ];
        yield 'an implicit refresh does not say the class has an onGet' => [
            static function (array $rows): array {
                $rows['page://self/contact']['methods']['onPost'] = [
                    'source' => 'src/Resource/Page/Contact.php:14',
                    'refresh' => [['uri' => 'page://self/contact', 'implicit' => 'Cacheable']],
                ];

                return $rows;
            },
            [],
        ];
        yield 'an embed of an inherited onGet only in the extension' => [
            static function (array $rows): array {
                unset($rows['app://self/sale']['methods']['onGet']['embed'][1]);

                return $rows;
            },
            [['embed', 'app://self/sale', 'extension_only']],
        ];
        yield 'an overridden onGet\'s #[DependsOn] only in the extension' => [
            static function (array $rows): array {
                unset($rows['app://self/offer']['methods']['onGet']['dependsOn'][1]);

                return $rows;
            },
            [['dependsOn', 'app://self/offer', 'extension_only']],
        ];
        yield 'an overridden onGet\'s #[DependsOn] only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/offer']['methods']['onGet']['dependsOn'][] = ['uri' => 'app://self/sale'];

                return $rows;
            },
            [['dependsOn', 'app://self/offer', 'dump_only']],
        ];
        yield 'an inherited onGet that the dump does not list' => [
            static function (array $rows): array {
                unset($rows['app://self/sale']['methods']['onGet']);

                return $rows;
            },
            [
                ['methods', 'app://self/sale', 'extension_only'],
                ['embed', 'app://self/sale', 'extension_only'],
                ['embed', 'app://self/sale', 'extension_only'],
                ['dependsOn', 'app://self/sale', 'extension_only'],
            ],
        ];
        yield 'layout only in the dump' => [
            static function (array $rows): array {
                $rows['page://self/donut']['layout'] = [
                    'name' => 'ContentPage',
                    'class' => 'Acme\\Parity\\Layout\\ContentPage',
                    'source' => 'src/Layout/ContentPage.php:11',
                    'embed' => [],
                ];

                return $rows;
            },
            [['layout', 'page://self/donut', 'dump_only']],
        ];
        yield 'layout only in the extension' => [
            static function (array $rows): array {
                unset($rows['page://self/index']['layout']);

                return $rows;
            },
            [['layout', 'page://self/index', 'extension_only']],
        ];
        yield 'layout part target differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['embed'][0]['uri'] = 'app://self/product';

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout part rel differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['embed'][0]['rel'] = 'shop';

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout part only in the dump' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['embed'][] = ['rel' => 'extra', 'uri' => 'app://self/products'];

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout part only in the extension' => [
            static function (array $rows): array {
                array_pop($rows['page://self/index']['layout']['embed']);

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout parts in another order' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['embed'] = array_reverse(
                    $rows['page://self/index']['layout']['embed'],
                );

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout name differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['name'] = 'Other';

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'layout class differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['layout']['class'] = 'Acme\\Parity\\Layout\\Other';

                return $rows;
            },
            [['layout', 'page://self/index', 'differs']],
        ];
        yield 'embed written with a constant: the evaluated template differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['methods']['onGet']['embed'][1]['template'] = 'app://self/product/stock';

                return $rows;
            },
            [['embed', 'page://self/index', 'differs']],
        ];
        yield 'embed written with a constant: the evaluated target differs' => [
            static function (array $rows): array {
                $rows['page://self/index']['methods']['onGet']['embed'][1]['uri'] = 'app://self/products';

                return $rows;
            },
            [['embed', 'page://self/index', 'differs']],
        ];
        yield 'embed written with a constant only in the extension' => [
            static function (array $rows): array {
                array_pop($rows['page://self/index']['methods']['onGet']['embed']);

                return $rows;
            },
            [['embed', 'page://self/index', 'extension_only']],
        ];
        yield 'dependsOn written with a constant only in the extension' => [
            static function (array $rows): array {
                array_pop($rows['page://self/index']['methods']['onGet']['dependsOn']);

                return $rows;
            },
            [['dependsOn', 'page://self/index', 'extension_only']],
        ];
        yield 'dependsOn written with a constant differs from the dump' => [
            static function (array $rows): array {
                $rows['page://self/index']['methods']['onGet']['dependsOn'][1]['uri'] = 'app://self/offer';

                return $rows;
            },
            [
                ['dependsOn', 'page://self/index', 'dump_only'],
                ['dependsOn', 'page://self/index', 'extension_only'],
            ],
        ];
        yield 'embed target differs' => [
            static function (array $rows): array {
                $rows['app://self/product']['methods']['onGet']['embed'][0]['uri'] = 'app://self/products';

                return $rows;
            },
            [['embed', 'app://self/product', 'differs']],
        ];
        yield 'embed template differs' => [
            static function (array $rows): array {
                $embed = &$rows['app://self/product']['methods']['onGet']['embed'][0];
                $embed['template'] = 'app://self/product/stock{?id}';

                return $rows;
            },
            [['embed', 'app://self/product', 'differs']],
        ];
        yield 'embed only in the dump' => [
            static function (array $rows): array {
                $rows['page://self/index']['methods']['onGet']['embed'][] = [
                    'rel' => 'extra',
                    'uri' => 'app://self/products',
                ];

                return $rows;
            },
            [['embed', 'page://self/index', 'dump_only']],
        ];
        yield 'embed only in the extension' => [
            static function (array $rows): array {
                array_pop($rows['app://self/product']['methods']['onGet']['embed']);

                return $rows;
            },
            [['embed', 'app://self/product', 'extension_only']],
        ];
        yield 'refresh only in the dump' => [
            static function (array $rows): array {
                $rows['app://self/blog-posting']['methods']['onPost']['refresh'][] = ['uri' => 'app://self/products'];

                return $rows;
            },
            [['refresh', 'app://self/blog-posting', 'dump_only']],
        ];
        yield 'refresh only in the extension' => [
            static function (array $rows): array {
                array_pop($rows['app://self/product']['methods']['onPut']['refresh']);

                return $rows;
            },
            [['refresh', 'app://self/product', 'extension_only']],
        ];
        yield 'purge only in the dump' => [
            static function (array $rows): array {
                $rows['page://self/feed']['methods']['onPost']['purge'][] = ['uri' => 'page://self/index'];

                return $rows;
            },
            [['purge', 'page://self/feed', 'dump_only']],
        ];
        yield 'purge only in the extension' => [
            static function (array $rows): array {
                array_shift($rows['app://self/blog-posting']['methods']['onDelete']['purge']);

                return $rows;
            },
            [['purge', 'app://self/blog-posting', 'extension_only']],
        ];
        yield 'collection only in the dump' => [
            static function (array $rows): array {
                $rows['page://self/feed']['methods']['onPost']['purge'][] = [
                    'uri' => 'app://self/product',
                    'collection' => true,
                ];

                return $rows;
            },
            [['collection', 'page://self/feed', 'dump_only']],
        ];
        yield 'collection only in the extension' => [
            static function (array $rows): array {
                $rows['app://self/blog-posting']['methods']['onPost']['purge'] = [];
                $rows['app://self/blog-posting']['methods']['onDelete']['purge'] = [['uri' => 'app://self/products']];

                return $rows;
            },
            [['collection', 'app://self/blog-posting', 'extension_only']],
        ];
        yield 'a collection target only the dump has' => [
            static function (array $rows): array {
                $rows['app://self/blog-posting']['methods']['onPost']['purge'] = [
                    ['uri' => 'app://self/product', 'collection' => true],
                ];

                return $rows;
            },
            [['collection', 'app://self/blog-posting', 'dump_only']],
        ];
    }

    public function testADifferingCacheableArgumentShowsBothValues(): void
    {
        $findings = FixtureReports::report(static function (array $rows): array {
            $rows['app://self/blog-posting']['cacheable']['expirySecond'] = 61;

            return $rows;
        })['findings'];

        self::assertSame([[
            'axis' => 'cacheableArguments',
            'uri' => 'app://self/blog-posting',
            'side' => 'differs',
            'dump' => ['expirySecond' => 61],
            'extension' => ['expirySecond' => '60'],
            'source' => 'src/Resource/App/BlogPosting.php:13',
        ]], $findings);
    }

    public function testAFindingGivesTheExtensionsTargetAndTheWrittenTemplate(): void
    {
        $findings = FixtureReports::report(static function (array $rows): array {
            $rows['app://self/product']['methods']['onGet']['embed'][0]['template'] = 'app://self/product/stock{?id}';

            return $rows;
        })['findings'];

        self::assertSame([[
            'axis' => 'embed',
            'uri' => 'app://self/product',
            'side' => 'differs',
            'dump' => ['rel' => 'stock', 'template' => 'app://self/product/stock{?id}'],
            'extension' => ['rel' => 'stock', 'template' => 'app://self/product/stock{?code}'],
            'source' => 'src/Resource/App/Product.php:19',
        ]], $findings);
    }

    public function testALayoutPartIsNotAnEmbedOfOnGetAndIsComparedOnTheLayoutAxis(): void
    {
        $report = FixtureReports::report();

        // two parts, and the one #[Embed] Page\Index writes: the dump lists the #[Embed] under onGet.embed only
        self::assertSame([], $report['findings']);
        self::assertSame(['compared' => 1, 'agree' => 1, 'diff' => 0], $report['summary']['axes']['layout']);
        self::assertStringContainsString('parts are not under embed', $report['summary']['axisNotes']['layout']);

        // a dump that listed the parts under embed as well would disagree with the extension, which does not
        $dumped = FixtureReports::report(static function (array $rows): array {
            $rows['page://self/index']['methods']['onGet']['embed'][] = [
                'rel' => 'products',
                'uri' => 'app://self/products',
            ];

            return $rows;
        });
        self::assertSame([['embed', 'dump_only']], array_map(
            static fn (array $f): array => [$f['axis'], $f['side']],
            $dumped['findings'],
        ));
    }

    public function testAPartWrittenAsAConstantExpressionAndAPathOnlyPartAreComparedByTheirTargets(): void
    {
        // `self::SHOP . 'products{?q}'` and `/contact`, resolved under the page's scheme
        $report = FixtureReports::report(static function (array $rows): array {
            $rows['page://self/index']['layout']['embed'][1]['uri'] = 'app://self/contact';

            return $rows;
        });

        self::assertSame(
            [[
                'axis' => 'layout',
                'uri' => 'page://self/index',
                'side' => 'differs',
                'dump' => ['parts' => [
                    ['rel' => 'products', 'uri' => 'app://self/products'],
                    ['rel' => 'contact', 'uri' => 'app://self/contact'],
                ]],
                'extension' => ['parts' => [
                    ['rel' => 'products', 'uri' => 'app://self/products'],
                    ['rel' => 'contact', 'uri' => 'page://self/contact'],
                ]],
                'source' => 'src/Layout/ContentPage.php:11',
            ]],
            $report['findings'],
        );
    }

    public function testADependsOnTheDumpHasAndTheExtensionDoesNotIsAFinding(): void
    {
        $report = FixtureReports::report(static function (array $rows): array {
            $rows['page://self/index']['methods']['onGet']['dependsOn'][] = ['uri' => 'app://self/sale'];

            return $rows;
        });

        self::assertSame(
            [['dependsOn', 'page://self/index', 'dump_only', ['method' => 'onGet', 'uri' => 'app://self/sale']]],
            array_map(
                static fn (array $f): array => [$f['axis'], $f['uri'], $f['side'], $f['dump']],
                $report['findings'],
            ),
        );
        self::assertSame(['compared' => 7, 'agree' => 6, 'diff' => 1], $report['summary']['axes']['dependsOn']);
    }

    public function testAMissingResourceDoesNotCascadeIntoItsOtherAxes(): void
    {
        $report = FixtureReports::report(static function (array $rows): array {
            unset($rows['app://self/blog-posting']);

            return $rows;
        });

        self::assertSame(
            [['node', 'app://self/blogPosting', 'extension_only']],
            array_map(static fn (array $f): array => [$f['axis'], $f['uri'], $f['side']], $report['findings']),
        );
        self::assertGreaterThan(0, $report['summary']['skipped']['factsOfResourcesNotOnBothSides']);
    }
}

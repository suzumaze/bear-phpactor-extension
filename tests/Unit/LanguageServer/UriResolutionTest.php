<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\LanguageServer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaDirectoryQuery;

use function Amp\Promise\wait;
use function dirname;

/**
 * With an application context, `coverage.uriResolution` says whether that context finds Resources by BEAR's own
 * rule. The Resource itself is still found by the class convention: the application's own rule is not imitated.
 */
final class UriResolutionTest extends TestCase
{
    private const SCHEMES = 'BEAR\\Resource\\SchemeCollectionInterface';
    private const DIRECT = 'page://self/admin/admin-only';

    private SemanticQueryHandler $handler;

    protected function setUp(): void
    {
        SchemaDirectoryQuery::forgetSharedAnswers();
        $this->handler = new SemanticQueryHandler(dirname(__DIR__, 2) . '/Fixture/UriResolution');
    }

    protected function tearDown(): void
    {
        SchemaDirectoryQuery::forgetSharedAnswers();
    }

    /** @return iterable<string, array{string}> */
    public static function standardContexts(): iterable
    {
        yield 'BEAR.Resource binds the collection' => ['app'];
        yield 'BEAR.Package imports other applications' => ['import-app'];
        yield 'a collection bound under a name nothing asks for' => ['spare-app'];
    }

    #[DataProvider('standardContexts')]
    public function testAContextThatKeepsBearsRuleIsStandard(string $context): void
    {
        self::assertSame([
            'applicationContext' => $context,
            'status' => 'standard',
            'provisional' => false,
            'runtimeObserved' => false,
        ], $this->uriResolution($context));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function replacedContexts(): iterable
    {
        $provider = 'Vendor\\App\\Provider\\PrefixedSchemeCollectionProvider';
        yield 'the collection' => ['admin-app', [
            'type' => self::SCHEMES,
            'name' => '',
            'target' => $provider,
            'module' => 'Vendor\\App\\Module\\AdminModule',
            'path' => 'src/Module/AdminModule.php',
            'line' => 13,
        ]];
        yield 'the collection the import provider extends' => ['tenant-app', [
            'type' => self::SCHEMES,
            'name' => 'original',
            'target' => $provider,
            'module' => 'Vendor\\App\\Module\\TenantModule',
            'path' => 'src/Module/TenantModule.php',
            'line' => 14,
        ]];
        yield 'the factory in front of the collection' => ['factory-app', [
            'type' => 'BEAR\\Resource\\FactoryInterface',
            'name' => '',
            'target' => 'Vendor\\App\\Provider\\TenantFactory',
            'module' => 'Vendor\\App\\Module\\FactoryModule',
            'path' => 'src/Module/FactoryModule.php',
            'line' => 13,
        ]];
    }

    /** @param array<string, mixed> $replacement */
    #[DataProvider('replacedContexts')]
    public function testAnApplicationsOwnRuleIsReportedWithThePlaceItIsBound(string $context, array $replacement): void
    {
        self::assertSame([
            'applicationContext' => $context,
            'status' => 'application_defined',
            'replacedBy' => [$replacement],
            'provisional' => false,
            'runtimeObserved' => false,
        ], $this->uriResolution($context));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unknownContexts(): iterable
    {
        yield 'a collection built at runtime' => ['runtime-app', 'binding_target_unknown'];
        yield 'no such context' => ['nope-app', 'context_module_not_found'];
        yield 'not a context name' => ['../app', 'invalid_context_name'];
    }

    #[DataProvider('unknownContexts')]
    public function testWhatCannotBeReadIsUnknownAndNotStandard(string $context, string $reason): void
    {
        $actual = $this->uriResolution($context);

        self::assertSame('unknown', $actual['status']);
        self::assertSame($reason, $actual['reason']);
        self::assertTrue($actual['provisional']);
    }

    /** The application's PHP decides what a rewritten URI becomes, so a miss is reported with the same caution. */
    public function testAMissingResourceCarriesTheReportToo(): void
    {
        $missing = wait($this->handler->resolveResource('page://self/missing', applicationContext: 'admin-app'));

        self::assertSame('not_found', $missing['status']);
        self::assertSame('application_defined', $missing['coverage']['uriResolution']['status']);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function uriRequests(): iterable
    {
        yield 'resolve' => ['resolveResource', []];
        yield 'describe' => ['describeResource', []];
        yield 'attributes' => ['describeResourceAttributes', []];
        yield 'incomingRelations' => ['findIncomingResourceRelations', []];
        yield 'references' => ['findResourceReferences', []];
        yield 'followLinks' => ['followResourceLinks', ['uri' => self::DIRECT . '#link=self:next']];
        yield 'contract/compare' => ['compareContract', []];
        yield 'schema/forResource' => ['resolveResourceSchema', []];
        yield 'schema/describeForResource' => ['describeResourceSchema', []];
        yield 'template/forResource' => ['resolveResourceTemplate', ['engine' => 'qiq']];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('uriRequests')]
    public function testEveryRequestThatTakesAUriReportsItAndAnswersTheSame(string $request, array $arguments): void
    {
        $arguments += ['uri' => self::DIRECT];
        $without = wait($this->handler->$request(...$arguments));
        $with = wait($this->handler->$request(...$arguments, applicationContext: 'admin-app'));

        self::assertArrayNotHasKey('uriResolution', $without['coverage'] ?? []);
        self::assertSame('application_defined', $with['coverage']['uriResolution']['status']);
        self::assertSame($without['status'], $with['status']);
        self::assertSame($without['data']['resource'] ?? null, $with['data']['resource'] ?? null);
    }

    /** @return array<string, mixed> */
    private function uriResolution(string $context): array
    {
        $answer = wait($this->handler->resolveResource(self::DIRECT, applicationContext: $context));
        self::assertSame('ok', $answer['status']);
        self::assertSame('direct', $answer['data']['resolvedVia']);

        return $answer['coverage']['uriResolution'];
    }
}

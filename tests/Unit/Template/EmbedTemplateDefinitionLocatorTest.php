<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Template;

use Phpactor\Extension\LanguageServerBridge\Converter\LocationConverter;
use Phpactor\Extension\LanguageServerBridge\Converter\PositionConverter;
use Phpactor\Extension\LanguageServerReferenceFinder\Handler\GotoDefinitionHandler;
use Phpactor\LanguageServer\Core\Workspace\Workspace;
use Phpactor\LanguageServer\LanguageServerTesterBuilder;
use Phpactor\LanguageServerProtocol\DefinitionParams;
use Phpactor\LanguageServerProtocol\Location as LspLocation;
use Phpactor\LanguageServerProtocol\TextDocumentIdentifier;
use Phpactor\LanguageServerProtocol\TextDocumentItem;
use Phpactor\ReferenceFinder\ChainDefinitionLocationProvider;
use Phpactor\TextDocument\FilesystemTextDocumentLocator;
use Phpactor\TextDocument\TextDocumentUri;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Template\EmbedTemplateDefinitionLocator;

/**
 * Twig/Qiq の #[Embed] テンプレートジャンプを、実際の
 * textDocument/definition リクエスト経由で確認する。
 */
final class EmbedTemplateDefinitionLocatorTest extends TestCase
{
    private string $projectRoot;

    private ?string $temporaryRoot = null;

    protected function setUp(): void
    {
        $projectRoot = realpath(__DIR__ . '/../../Fixture/Template/basic');
        self::assertNotFalse($projectRoot, 'Template fixture project not found');
        $this->projectRoot = $projectRoot;
    }

    protected function tearDown(): void
    {
        if ($this->temporaryRoot !== null) {
            $this->removeTree($this->temporaryRoot);
        }
    }
    public function testTwigEmbedVariableJumpsToEmbeddedTwigTemplate(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'user',
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/templates/App/User.html.twig'), $location->uri);
    }

    public function testTwigEmbedVariableWithRawFilterJumpsToEmbeddedTwigTemplate(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'user|raw',
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/templates/App/User.html.twig'), $location->uri);
    }

    public function testTwigEmbedVariableJumpsWhenVsCodeAssociatesTwigWithPhp(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'php',
            'user|raw',
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/templates/App/User.html.twig'), $location->uri);
    }

    public function testQiqEmbedVariableJumpsToEmbeddedQiqTemplate(): void
    {
        $location = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$user',
            1,
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/qiq/template/App/User.php'), $location->uri);
    }

    public function testQiqEscapedOutputVariableJumpsToEmbeddedQiqTemplate(): void
    {
        $location = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$user',
            1,
            1,
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/qiq/template/App/User.php'), $location->uri);
    }

    public function testLegacyQiqEmbedVariableJumpsToEmbeddedQiqTemplate(): void
    {
        $location = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$this->user',
            strlen('$this->'),
        );

        self::assertInstanceOf(LspLocation::class, $location);
        self::assertSame($this->uri('var/qiq/template/App/User.php'), $location->uri);
    }

    public function testRelativeEmbedSourceUsesParentResourceScheme(): void
    {
        $twig = $this->requestDefinition(
            'var/templates/Page/Dashboard.html.twig',
            'twig',
            'user|raw',
        );
        $qiq = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$relativeUser',
            1,
        );

        self::assertInstanceOf(LspLocation::class, $twig);
        self::assertSame($this->uri('var/templates/Page/User.html.twig'), $twig->uri);
        self::assertInstanceOf(LspLocation::class, $qiq);
        self::assertSame($this->uri('var/qiq/template/App/User.php'), $qiq->uri);
    }

    public function testPositionalEmbedArgumentsJumpInBothAttributeLayouts(): void
    {
        $this->useProject([
            'src/Resource/App/Dashboard.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace TemplateFixture\Resource\App;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

final class Dashboard extends ResourceObject
{
    private const BASE = 'app://self';

    #[Embed('user', 'app://self/user')]
    #[Embed('relativeUser', '/user')]
    #[Embed('mixedUser', src: 'app://self/user')]
    #[Embed(['rel' => 'arrayUser', 'src' => 'app://self/user'])]
    #[Embed([], 'legacyUser', 'app://self/user')]
    #[Embed('dynamicUser', self::BASE . '/user')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/User.php' => "<?php\n\nnamespace TemplateFixture\\Resource\\App;\n\n"
                . "final class User extends \\BEAR\\Resource\\ResourceObject\n{\n}\n",
            'var/templates/App/Dashboard.html.twig' => "{{ user }}\n{{ relativeUser }}\n{{ mixedUser }}\n"
                . "{{ arrayUser }}\n{{ legacyUser }}\n{{ dynamicUser }}\n",
            'var/templates/App/User.html.twig' => "<p>{{ name }}</p>\n",
        ]);

        foreach (['user', 'relativeUser', 'mixedUser', 'arrayUser', 'legacyUser'] as $relation) {
            $location = $this->requestDefinition('var/templates/App/Dashboard.html.twig', 'twig', $relation);

            self::assertInstanceOf(LspLocation::class, $location, $relation);
            self::assertSame($this->uri('var/templates/App/User.html.twig'), $location->uri, $relation);
        }
        self::assertNull($this->requestDefinition('var/templates/App/Dashboard.html.twig', 'twig', 'dynamicUser'));
    }

    public function testReturnsNothingOutsideSupportedTwigReference(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'user|raw',
            strlen('user|'),
        );

        self::assertNull($location);
    }

    public function testReturnsNothingForTwigPropertyAccess(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'user.name',
        );

        self::assertNull($location);
    }

    public function testUnrelatedEmbedAttributeIsIgnored(): void
    {
        $location = $this->requestDefinition(
            'var/templates/App/Other.html.twig',
            'twig',
            'user',
        );

        self::assertNull($location);
    }

    public function testReturnsNothingForQiqCodeTagAndPropertyAccess(): void
    {
        $codeTagLocation = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '{{ $user }}',
            strlen('{{ $'),
        );
        $propertyLocation = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$user->name',
            1,
        );

        self::assertNull($codeTagLocation);
        self::assertNull($propertyLocation);
    }

    public function testReturnsNothingForMissingTraversalAndAmbiguousEmbedTargets(): void
    {
        $missing = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'missing',
        );
        $traversal = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$escape',
            1,
        );
        $relativeTraversal = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '$relativeEscape',
            1,
        );
        $ambiguous = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            'duplicate',
        );

        self::assertNull($missing);
        self::assertNull($traversal);
        self::assertNull($relativeTraversal);
        self::assertNull($ambiguous);
    }

    public function testReturnsNothingForMalformedTemplates(): void
    {
        $twig = $this->requestDefinition(
            'var/templates/App/Dashboard.html.twig',
            'twig',
            '{{ user',
        );
        $qiq = $this->requestDefinition(
            'var/qiq/template/App/Dashboard.php',
            'php',
            '{{= $user',
        );

        self::assertNull($twig);
        self::assertNull($qiq);
    }

    /** @param array<string,string> $files relative path => contents */
    private function useProject(array $files): void
    {
        $root = sys_get_temp_dir() . '/bear-embed-locator-' . bin2hex(random_bytes(8));
        $files['composer.json'] = '{"autoload":{"psr-4":{"TemplateFixture\\\\":"src/"}}}';
        foreach ($files as $relativePath => $contents) {
            $path = $root . '/' . $relativePath;
            self::assertTrue(is_dir(dirname($path)) || mkdir(dirname($path), 0777, true));
            self::assertNotFalse(file_put_contents($path, $contents));
        }
        $realRoot = realpath($root);
        self::assertNotFalse($realRoot);
        $this->temporaryRoot = $realRoot;
        $this->projectRoot = $realRoot;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    private function requestDefinition(
        string $relativePath,
        string $languageId,
        string $needle,
        int $needleOffset = 0,
        int $occurrence = 0,
    ): ?LspLocation {
        $path = $this->projectRoot . '/' . $relativePath;
        $text = (string) file_get_contents($path);
        $uri = $this->uri($relativePath);
        $needlePosition = $this->occurrenceOffset($text, $needle, $occurrence);

        $builder = LanguageServerTesterBuilder::create();
        $tester = $builder
            ->addHandler(new GotoDefinitionHandler(
                $builder->workspace(),
                new ChainDefinitionLocationProvider([new EmbedTemplateDefinitionLocator()]),
                new LocationConverter(new FilesystemTextDocumentLocator()),
                $builder->clientApi(),
            ))
            ->build();

        $this->open($builder->workspace(), $uri, $languageId, $text);

        $position = PositionConverter::intByteOffsetToPosition($needlePosition + $needleOffset, $text);
        $response = $tester->requestAndWait('textDocument/definition', new DefinitionParams(
            new TextDocumentIdentifier($uri),
            $position,
        ));
        self::assertNotNull($response);
        $tester->assertSuccess($response);

        return $response->result instanceof LspLocation ? $response->result : null;
    }

    private function open(Workspace $workspace, string $uri, string $languageId, string $text): void
    {
        $workspace->open(new TextDocumentItem($uri, $languageId, 1, $text));
    }

    private function occurrenceOffset(string $text, string $needle, int $occurrence): int
    {
        $offset = -1;
        for ($index = 0; $index <= $occurrence; $index++) {
            $offset = strpos($text, $needle, $offset + 1);
            self::assertNotFalse($offset, sprintf('Needle "%s" not found', $needle));
        }

        return $offset;
    }

    private function uri(string $relativePath): string
    {
        return TextDocumentUri::fromString($this->projectRoot . '/' . $relativePath)->__toString();
    }
}

<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceLinkChain;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceLinkChainQuery;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

final class ResourceLinkChainQueryTest extends TestCase
{
    public function testFollowsALinkAndTheLocationOfItsRedirect(): void
    {
        $chain = $this->follow('page://self/#link=self:goContact,self:doSubmit,self:goTop');

        self::assertSame(ResourceLinkChain::STATUS_OK, $chain->status);
        self::assertSame(
            ['uri' => 'page://self/index', 'file' => 'src/Resource/Page/Index.php', 'method' => 'onGet'],
            $chain->root,
        );
        $declared = $chain->walks['declared'];

        $first = $declared['hops'][0];
        self::assertSame('ok', $first['status']);
        self::assertSame('self', $first['type']);
        self::assertSame('goContact', $first['rel']);
        self::assertSame(
            [
                'uri' => 'page://self/index',
                'method' => 'onGet',
                'file' => 'src/Resource/Page/Index.php',
                'declaredIn' => 'src/Resource/Page/Index.php',
            ],
            $first['from'],
        );
        self::assertSame('page://self/contact', $first['link']['href']);
        self::assertSame('GET', $first['link']['method']);
        self::assertSame('src/Resource/Page/Index.php', $first['link']['file']);
        self::assertSame(['uri' => 'page://self/contact', 'method' => 'GET'], $first['request']);
        self::assertSame(
            ['uri' => 'page://self/contact', 'file' => 'src/Resource/Page/Contact.php'],
            $first['to'],
        );

        $second = $declared['hops'][1];
        self::assertSame(['uri' => 'page://self/contact', 'method' => 'POST'], $second['request']);
        self::assertSame('POST', $second['link']['method']);
        self::assertSame('page://self/contact/complete', $second['exits']['candidates'][0]['uri']);
        self::assertSame('location', $second['exits']['candidates'][0]['via']);
        self::assertSame(
            "'/contact/complete?ticketId=' . rawurlencode(\$email)",
            $second['exits']['candidates'][0]['expression'],
        );
        self::assertSame('src/Resource/Page/Contact.php', $second['exits']['candidates'][0]['file']);
        // 先に return しうる文 (入力が空なら reject) があるので、リダイレクトは必ずとは言えず、stay も候補
        self::assertTrue($second['exits']['candidates'][0]['conditional']);
        self::assertSame('earlier_exit', $second['exits']['candidates'][0]['conditionalBecause']);
        self::assertSame(['location', 'stay'], array_column($second['exits']['candidates'], 'via'));
        // 4xx を代入しうるメソッドでは、実行時にその場でリンクをたどるのをやめることがある
        self::assertSame(400, $second['exits']['errorCodes'][0]['code']);
        // 次の rel (goTop) を宣言するのは Location の先だけ: 推測であって、確かめた答えではない
        self::assertSame('next_rel', $second['inferred']);
        self::assertSame(
            ['uri' => 'page://self/contact/complete', 'method' => 'onGet', 'via' => 'location'],
            $second['next'],
        );
        self::assertCount(2, $second['nextCandidates']);

        self::assertSame('ok', $declared['hops'][2]['status']);
        self::assertSame('page://self/index', $declared['hops'][2]['to']['uri']);
        self::assertSame('ok', $declared['end']['status']);
        self::assertSame('page://self/index', $declared['end']['candidates'][0]['uri']);
    }

    public function testTheDefaultLinkerRequestsEveryLinkWithGetAndFollowsNoLocation(): void
    {
        $chain = $this->follow('page://self/#link=self:goContact,self:doSubmit');
        $default = $chain->walks['default'];

        self::assertSame(['uri' => 'page://self/contact', 'method' => 'GET'], $default['hops'][1]['request']);
        self::assertArrayNotHasKey('exits', $default['hops'][1]);
        self::assertSame(
            ['uri' => 'page://self/contact', 'method' => 'onGet'],
            $default['hops'][1]['next'],
        );
        self::assertSame('page://self/contact', $default['end']['candidates'][0]['uri']);
        // 宣言どおりの POST なら、303 の Location の先 (contact/complete) か、contact のまま (入力が空のとき)
        self::assertSame('ambiguous', $chain->walks['declared']['end']['status']);
        self::assertSame(
            ['page://self/contact/complete', 'page://self/contact'],
            array_column($chain->walks['declared']['end']['candidates'], 'uri'),
        );
        self::assertSame(1, $chain->divergesAt);
    }

    public function testTheLinkerParameterReturnsOnlyThatWalk(): void
    {
        $declared = $this->follow('page://self/#link=self:goContact', linker: 'declared');
        $default = $this->follow('page://self/#link=self:goContact', linker: 'default');

        self::assertSame(['declared'], array_keys($declared->walks ?? []));
        self::assertSame(['default'], array_keys($default->walks ?? []));
        self::assertNull($declared->divergesAt);
        self::assertSame(
            SemanticStatus::InvalidInput,
            $this->query('page://self/#link=self:goContact', linker: 'both')->status,
        );
        self::assertSame(
            SemanticStatus::InvalidInput,
            $this->query('page://self/#link=self:goContact', method: 'fetch')->status,
        );
    }

    public function testReportsAMissingRelWithTheRelsTheMethodDeclares(): void
    {
        $chain = $this->follow('page://self/#link=self:goItems,self:goNothing,self:goTop');

        foreach (['default', 'declared'] as $linker) {
            $hops = $chain->walks[$linker]['hops'];
            self::assertSame('ok', $hops[0]['status']);
            self::assertSame('missing_rel', $hops[1]['status']);
            self::assertSame(['goItem', 'goTop'], $hops[1]['declaredRels']);
            self::assertSame('page://self/items', $hops[1]['from']['uri']);
            self::assertSame('onGet', $hops[1]['from']['method']);
            self::assertSame('not_reached', $hops[2]['status']);
            self::assertSame('stopped', $chain->walks[$linker]['end']['status']);
            self::assertSame(1, $chain->walks[$linker]['end']['stoppedAt']);
            self::assertSame('missing_rel', $chain->walks[$linker]['end']['reason']);
        }
    }

    public function testReadsAnInheritedMethodWhereItIsDeclared(): void
    {
        $chain = $this->follow('page://self/#link=self:goCsv,self:goItems', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('ok', $hops[1]['status']);
        self::assertSame('src/Resource/Page/Upload/Csv.php', $hops[1]['from']['file']);
        self::assertSame('src/Support/AbstractUpload.php', $hops[1]['from']['declaredIn']);
        self::assertSame('src/Support/AbstractUpload.php', $hops[1]['link']['file']);
        self::assertSame('page://self/items', $hops[1]['to']['uri']);
    }

    public function testDoesNotClaimAMethodIsMissingWhenAClassUsesTraits(): void
    {
        $chain = $this->follow('page://self/#link=self:goTraits,self:goTop', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('needs_runtime', $hops[0]['status']);
        self::assertTrue($hops[0]['traitsNotRead']);
        self::assertSame('not_reached', $hops[1]['status']);
    }

    public function testFlagsATargetWithoutTheMethodTheLinkerRequests(): void
    {
        // POST しか持たない相手へ、既定のリンカーも宣言どおりのリンカー (get 宣言) も GET で要求する
        $chain = $this->follow('page://self/#link=self:goPostOnly');
        foreach (['default', 'declared'] as $linker) {
            self::assertSame('no_method', $chain->walks[$linker]['hops'][0]['status']);
            self::assertSame('page://self/post-only', $chain->walks[$linker]['hops'][0]['to']['uri']);
        }

        // PUT と宣言したリンクは、宣言どおりなら通り、既定のリンカーでは GET になって通らない
        $chain = $this->follow('page://self/#link=self:doWrite,self:goTop');
        self::assertSame('no_method', $chain->walks['default']['hops'][0]['status']);
        self::assertSame('not_reached', $chain->walks['default']['hops'][1]['status']);
        self::assertSame('ok', $chain->walks['declared']['hops'][0]['status']);
        self::assertSame('PUT', $chain->walks['declared']['hops'][0]['request']['method']);
        self::assertSame('ok', $chain->walks['declared']['hops'][1]['status']);
        self::assertSame(0, $chain->divergesAt);
    }

    public function testReportsAHrefThatIsNotAResourceUri(): void
    {
        $missing = $this->follow('page://self/#link=self:goNowhere');
        $constant = $this->follow('page://self/#link=self:goDynamic');

        self::assertSame('unresolved_href', $missing->walks['declared']['hops'][0]['status']);
        self::assertSame('unresolved_href', $constant->walks['declared']['hops'][0]['status']);
        self::assertStringContainsString('self::TARGET', $constant->walks['declared']['hops'][0]['detail']);
        self::assertSame('stopped', $constant->walks['default']['end']['status']);
    }

    public function testDoesNotFollowACrawlAndKeepsTheCurrentResource(): void
    {
        $chain = $this->follow('page://self/#link=crawl:everything,crawl:unknown,self:goItems', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('not_followed', $hops[0]['status']);
        self::assertSame('products', $hops[0]['matchingLinks'][0]['rel']);
        self::assertSame('everything', $hops[0]['matchingLinks'][0]['crawl']);
        self::assertSame('not_followed', $hops[1]['status']);
        self::assertSame([], $hops[1]['matchingLinks']);
        // 次の rel は、crawl のあとも元のリソースから読む
        self::assertSame('ok', $hops[2]['status']);
        self::assertSame('page://self/index', $hops[2]['from']['uri']);
    }

    public function testANewLinkKeepsTheCurrentResource(): void
    {
        $chain = $this->follow('page://self/#link=new:goItems,self:goItem?itemId=7', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('page://self/index', $hops[0]['next']['uri']);
        self::assertSame('ok', $hops[1]['status']);
        self::assertSame('page://self/index', $hops[1]['from']['uri']);
        self::assertSame(['itemId' => '7'], $hops[1]['query']);
        self::assertSame([['name' => 'itemId', 'source' => 'query']], $hops[1]['link']['hrefVariables']);
    }

    public function testSaysWhereEachHrefVariableComesFrom(): void
    {
        $chain = $this->follow('page://self/#link=self:goItem{?itemId},self:goItems,self:goItem', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame(['itemId'], $hops[0]['templateQuery']);
        self::assertSame([['name' => 'itemId', 'source' => 'templateQuery']], $hops[0]['link']['hrefVariables']);
        // 変数がリンクのどこにも書かれていなければ、実行時のレスポンスの body から埋まるはず (確かめられない)
        self::assertSame([['name' => 'itemId', 'source' => 'body']], $hops[2]['link']['hrefVariables']);
    }

    public function testReadsALocationFromAHelperMethodOfTheSameClass(): void
    {
        $chain = $this->follow(
            'page://self/#link=self:goItem?itemId=1,self:doDelete?itemId=1,self:goItem',
            linker: 'declared',
        );
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('DELETE', $hops[1]['request']['method']);
        self::assertSame('page://self/items', $hops[1]['exits']['candidates'][0]['uri']);
        self::assertSame("'/items'", $hops[1]['exits']['candidates'][0]['expression']);
        self::assertSame(30, $hops[1]['exits']['candidates'][0]['line']);
        self::assertSame('page://self/items', $hops[1]['next']['uri']);
        self::assertSame('ok', $hops[2]['status']);
        self::assertSame('page://self/item', $hops[2]['to']['uri']);
    }

    public function testDoesNotFollowALocationOfAnAnswerThatIsNotARedirect(): void
    {
        $chain = $this->follow('page://self/#link=self:doAccount,self:goAccountDone', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame(['stay'], array_column($hops[0]['exits']['candidates'], 'via'));
        self::assertSame(['uri' => 'page://self/account', 'method' => 'onPost', 'via' => 'stay'], $hops[0]['next']);
        self::assertSame('ok', $hops[1]['status']);
        self::assertSame('page://self/items', $hops[1]['to']['uri']);
    }

    public function testFollowsA201WithALocationAndReadsTheBeforeTheQuestionMarkOfSprintf(): void
    {
        $chain = $this->follow('page://self/#link=self:doCreate', linker: 'declared');
        $hop = $chain->walks['declared']['hops'][0];

        self::assertSame('page://self/item', $hop['exits']['candidates'][0]['uri']);
        self::assertSame('page://self/item', $chain->walks['declared']['end']['candidates'][0]['uri']);
        self::assertSame('onGet', $chain->walks['declared']['end']['candidates'][0]['method']);
    }

    public function testFlagsALocationWhoseTargetRedirectsAgain(): void
    {
        $chain = $this->follow('page://self/#link=self:doTwice', linker: 'declared');
        $candidate = $chain->walks['declared']['hops'][0]['exits']['candidates'][0];

        self::assertSame('page://self/redirecting', $candidate['uri']);
        self::assertTrue($candidate['redirectsAgain']);
    }

    public function testKeepsTheStayCandidateOfAConditionalRedirectAndPicksOneByTheNextRel(): void
    {
        $chain = $this->follow('page://self/#link=self:doMaybe,self:goMaybeAgain,self:doMaybe', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame(['location', 'stay'], array_column($hops[0]['exits']['candidates'], 'via'));
        self::assertTrue($hops[0]['exits']['candidates'][0]['conditional']);
        self::assertSame('next_rel', $hops[0]['inferred']);
        self::assertSame('stay', $hops[0]['next']['via']);
        self::assertCount(2, $hops[0]['nextCandidates']);
        self::assertSame('ok', $hops[1]['status']);

        // 最後のリンクなら、どちらも終点の候補
        $last = $this->follow('page://self/#link=self:doMaybe', linker: 'declared')->walks['declared'];
        self::assertSame('ambiguous', $last['end']['status']);
        self::assertSame(['page://self/items', 'page://self/maybe'], array_column($last['end']['candidates'], 'uri'));
    }

    public function testExpandsTheBranchesOfATernaryLocation(): void
    {
        $chain = $this->follow('page://self/#link=self:doChoice', linker: 'declared');
        $end = $chain->walks['declared']['end'];

        self::assertSame('ambiguous', $end['status']);
        self::assertSame(['page://self/items', 'page://self/item'], array_column($end['candidates'], 'uri'));
        self::assertSame([], $end['unresolved']);
    }

    public function testStopsWhenTheLocationCannotBeReadAndANextLinkNeedsIt(): void
    {
        $chain = $this->follow('page://self/#link=self:doDynamic,self:goTop', linker: 'declared');
        $hops = $chain->walks['declared']['hops'];

        self::assertSame('needs_runtime', $hops[0]['status']);
        self::assertSame('$this->safeReturnTo($returnTo)', $hops[0]['exits']['candidates'][0]['expression']);
        self::assertNull($hops[0]['exits']['candidates'][0]['uri']);
        self::assertSame('not_literal', $hops[0]['exits']['candidates'][0]['reason']);
        self::assertSame('not_reached', $hops[1]['status']);
        self::assertSame('stopped', $chain->walks['declared']['end']['status']);
        self::assertSame('needs_runtime', $chain->walks['declared']['end']['reason']);

        // 最後のリンクなら ok のまま、読めなかった出口を終点に添える
        $last = $this->follow('page://self/#link=self:doDynamic', linker: 'declared')->walks['declared'];
        self::assertSame('ok', $last['hops'][0]['status']);
        self::assertSame('ambiguous', $last['end']['status']);
        self::assertCount(1, $last['end']['unresolved']);
    }

    public function testDoesNotGuessWhenACallReceivingThisMayWriteTheLocation(): void
    {
        $chain = $this->follow('page://self/#link=self:doOpaque,self:goOpaqueNext', linker: 'declared');
        $hop = $chain->walks['declared']['hops'][0];

        self::assertSame('needs_runtime', $hop['status']);
        self::assertSame("(\$this->writer)(\$this, Code::OK, '/items')", $hop['exits']['opaque'][0]['call']);
        self::assertSame(['/items'], $hop['exits']['opaque'][0]['paths']);
        self::assertSame('src/Resource/Page/Opaque.php', $hop['exits']['opaque'][0]['file']);

        $last = $this->follow('page://self/#link=self:doOpaque', linker: 'declared')->walks['declared'];
        self::assertSame('ambiguous', $last['end']['status']);
        self::assertSame(['stay', 'opaque_path'], array_column($last['end']['candidates'], 'via'));
        self::assertCount(1, $last['end']['opaque']);
    }

    public function testStartsFromTheMethodOfTheRootRequestAndFollowsItsRedirect(): void
    {
        $chain = $this->follow('page://self/created#link=self:goItems', method: 'post');

        self::assertSame('onPost', $chain->root['method']);
        self::assertSame('page://self/item', $chain->walks['declared']['root']['next']['uri']);
        self::assertSame('page://self/created', $chain->walks['default']['root']['next']['uri']);
        self::assertSame('ok', $chain->walks['declared']['hops'][0]['status']);
        self::assertSame('page://self/item', $chain->walks['declared']['hops'][0]['from']['uri']);
        self::assertSame('missing_rel', $chain->walks['default']['hops'][0]['status']);
        self::assertSame(-1, $chain->divergesAt);
    }

    public function testReadsTemplatesAndQueryBeforeTheFragmentOfTheRoot(): void
    {
        $chain = $this->follow('page://self/item{?itemId}?x=1#link=self:goItems');

        self::assertSame('page://self/item', $chain->root['uri']);
        self::assertSame('ok', $chain->walks['declared']['hops'][0]['status']);
    }

    public function testReportsAFragmentThatLinkTypeWouldRejectBeforeWalking(): void
    {
        $chain = $this->follow('page://self/#link=self:goItems,');

        self::assertSame(ResourceLinkChain::STATUS_INVALID_FRAGMENT, $chain->status);
        self::assertSame('', $chain->segment);
        self::assertNotNull($chain->message);
        self::assertNull($chain->walks);
        self::assertNull($chain->root);
    }

    public function testFailsLikeOtherResourceQueriesWhenTheRootIsNotAResource(): void
    {
        self::assertSame(SemanticStatus::NotFound, $this->query('page://self/nope#link=self:goX')->status);
        self::assertSame(SemanticStatus::InvalidInput, $this->query('not-a-uri#link=self:goX')->status);
        self::assertSame(SemanticStatus::InvalidInput, $this->query('')->status);
        $links = array_fill(0, ResourceLinkChainQuery::MAX_LINKS + 1, 'self:goItems');
        $tooMany = 'page://self/#link=' . implode(',', $links);
        self::assertSame(SemanticStatus::InvalidInput, $this->query($tooMany)->status);
    }

    public function testReturnsEveryCandidateWhenTheRootIsAmbiguous(): void
    {
        $result = (new ResourceLinkChainQuery())->followInWorkspace(
            $this->workspace(self::fixture('Resource')),
            'page://self/x#link=self:goX',
        );

        self::assertSame(SemanticStatus::Ambiguous, $result->status);
        self::assertCount(2, $result->candidates);
        self::assertNull($result->candidates[0]->walks);
        self::assertNotSame($result->candidates[0]->root, $result->candidates[1]->root);
    }

    public function testNamesEveryFileItReadAsEvidence(): void
    {
        $result = $this->query('page://self/#link=self:goCsv,self:goItems');

        $paths = array_map(static fn ($provenance): ?string => $provenance->path, $result->provenance);
        self::assertContains('src/Resource/Page/Index.php', $paths);
        self::assertContains('src/Resource/Page/Upload/Csv.php', $paths);
        self::assertContains('src/Support/AbstractUpload.php', $paths);
    }

    // ---------------------------------------------------------------------------------------------
    // 実行 (BEAR.Resource 1.37 / DeclaredMethodLinker) と並べて確かめたプローブ。
    // 各テストの「実行では」は、同じ URI を本物のリンカーで実行したときの結果。
    // ---------------------------------------------------------------------------------------------

    public function testPairsACodeAndALocationWrittenInDifferentFunctions(): void
    {
        // 実行では split も splitb も /done へ 303 で送る。コードと Location が別の関数に書かれているので、
        // 必ずとは言えず、stay も候補。
        $split = $this->follow('page://self/split#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame(['location', 'stay'], array_column($split['hops'][0]['exits']['candidates'], 'via'));
        self::assertSame('split_writes', $split['hops'][0]['exits']['candidates'][0]['conditionalBecause']);
        self::assertSame('ambiguous', $split['end']['status']);
        self::assertSame(['page://self/done', 'page://self/split'], array_column($split['end']['candidates'], 'uri'));
        // 実行では goRetry を宣言しない Done に着いて LinkRelException。組になるか読み切れない出口は、
        // 次の rel を宣言する候補があっても推測の材料にしない。
        $retry = $this->follow('page://self/split#link=self:do,self:goRetry', linker: 'declared')->walks['declared'];
        self::assertSame('needs_runtime', $retry['hops'][0]['status']);
        self::assertArrayNotHasKey('inferred', $retry['hops'][0]);
        self::assertSame('not_reached', $retry['hops'][1]['status']);

        // Location が経路の引数 (変数) なら、行き先は読めない。それでも stay が唯一の答えにはならない。
        $splitb = $this->follow('page://self/splitb#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame('ambiguous', $splitb['end']['status']);
        self::assertSame('$path', $splitb['end']['unresolved'][0]['expression']);
        // 実行では LinkRelException (Done に goRetry が無い)。読めないので、次の rel を決めずに止まる。
        $splitb = $this->follow('page://self/splitb#link=self:do,self:goRetry', linker: 'declared')->walks['declared'];
        self::assertSame('needs_runtime', $splitb['hops'][0]['status']);
        self::assertSame('not_reached', $splitb['hops'][1]['status']);
    }

    public function testReadsALocationAssignedWithTheWholeHeadersArrayOrAConstantName(): void
    {
        // 実行では、どちらも /done へ送る (Done に goRetry は無く、goRetry を続けると LinkRelException)。
        foreach (['arr', 'konst'] as $name) {
            $walk = $this->follow('page://self/' . $name . '#link=self:do', linker: 'declared')->walks['declared'];
            self::assertSame('ok', $walk['end']['status'], $name);
            self::assertSame(['page://self/done'], array_column($walk['end']['candidates'], 'uri'), $name);

            $walk = $this->follow('page://self/' . $name . '#link=self:do,self:goRetry', linker: 'declared')
                ->walks['declared'];
            self::assertSame('missing_rel', $walk['hops'][1]['status'], $name);
            self::assertSame(['goHome'], $walk['hops'][1]['declaredRels'], $name);
        }
    }

    public function testStopsOnA303ThatNeverWritesALocation(): void
    {
        // 実行では LinkException: answered 303 with the Location (none)
        foreach (['self:do', 'self:do,self:goRetry'] as $links) {
            $walk = $this->follow('page://self/noloc#link=' . $links, linker: 'declared')->walks['declared'];
            self::assertSame('redirect_without_location', $walk['hops'][0]['status']);
            self::assertSame('stopped', $walk['end']['status']);
            self::assertSame('redirect_without_location', $walk['end']['reason']);
        }
        // 既定のリンカーは Location を見ない
        $default = $this->follow('page://self/noloc#link=self:do', linker: 'default')->walks['default'];
        self::assertSame('ok', $default['hops'][0]['status']);
    }

    public function testKeepsTheStayCandidateWhenTheRedirectIsNotOnEveryPath(): void
    {
        // 実行では、guard / tried / both / maybe はどれもパラメータなしなら stay (POST のまま) で終わる。
        foreach (['guard' => 'earlier_exit', 'tried' => 'try', 'both' => 'branch'] as $name => $because) {
            $walk = $this->follow('page://self/' . $name . '#link=self:do', linker: 'declared')->walks['declared'];
            self::assertSame('ambiguous', $walk['end']['status'], $name);
            self::assertContains('stay', array_column($walk['end']['candidates'], 'via'), $name);
            self::assertSame($because, $walk['hops'][0]['exits']['candidates'][0]['conditionalBecause'], $name);

            // stay だけが goRetry を宣言する: 推測 (inferred) として stay を読む。実行でもこの経路を通る。
            $walk = $this->follow('page://self/' . $name . '#link=self:do,self:goRetry', linker: 'declared')
                ->walks['declared'];
            self::assertSame('next_rel', $walk['hops'][0]['inferred'], $name);
            self::assertSame('stay', $walk['hops'][0]['next']['via'], $name);
            self::assertSame('ok', $walk['hops'][1]['status'], $name);
        }
        // both の else 側は、リダイレクトのコード無しで Location を書く。その行き先も候補に残る (stay の別名ではない)。
        $both = $this->follow('page://self/both#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame(
            ['page://self/done', 'page://self/other', 'page://self/both'],
            array_column($both['end']['candidates'], 'uri'),
        );
    }

    public function testPairsTheWritesOfAHelperCalledFromBothBranches(): void
    {
        // 実行では、a=false の既定で /other へ。helper の go() は1か所だけが書く。
        $walk = $this->follow('page://self/twicecalled#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame('ambiguous', $walk['end']['status']);
        $walk = $this->follow('page://self/twicecalled#link=self:do,self:goRetry', linker: 'declared')
            ->walks['declared'];
        self::assertSame('needs_runtime', $walk['hops'][0]['status']);
    }

    public function testSkipsCrawlLinksWhenChoosingWhereTheNextRelIsRead(): void
    {
        // 実行では crawled は stay (POST) のまま。crawl は読み取り先を変えないので、goRetry の持ち主で選ぶ。
        $walk = $this->follow('page://self/crawled#link=self:do,crawl:all,self:goRetry', linker: 'declared')
            ->walks['declared'];
        self::assertSame('next_rel', $walk['hops'][0]['inferred']);
        self::assertSame('not_followed', $walk['hops'][1]['status']);
        self::assertSame('ok', $walk['hops'][2]['status']);

        // crawl しか続かないなら手がかりにならず、最後のリンクと同じに候補をすべて返す。
        $walk = $this->follow('page://self/crawled#link=self:do,crawl:all', linker: 'declared')->walks['declared'];
        self::assertArrayNotHasKey('inferred', $walk['hops'][0]);
        self::assertSame('ambiguous', $walk['end']['status']);
        self::assertCount(2, $walk['end']['candidates']);
    }

    public function testNeverPicksTheFirstCandidateWhenNoneDeclaresTheNextRel(): void
    {
        // 候補 (Items の GET と Maybe の POST) がすべて読めていて、どれも nothing を宣言しない: どれから読んでも
        // missing_rel。決まった候補を装わず、候補ごとの宣言を並べる。
        $walk = $this->follow('page://self/maybe#link=self:doMaybe,self:nothing', linker: 'declared')
            ->walks['declared'];

        self::assertSame('ok', $walk['hops'][0]['status']);
        self::assertSame('missing_rel', $walk['hops'][1]['status']);
        self::assertCount(2, $walk['hops'][1]['fromCandidates']);
        self::assertSame(['goItem', 'goTop'], $walk['hops'][1]['fromCandidates'][0]['declaredRels']);
        self::assertSame('stopped', $walk['end']['status']);
        self::assertSame('missing_rel', $walk['end']['reason']);
    }

    public function testDoesNotReadAMethodThatATraitMayReplace(): void
    {
        // 実行では Traited の onGet は GetTrait のもの (fromTrait)。継承した ProbeBase::onGet (fromBase) ではない。
        foreach (['declared', 'default'] as $linker) {
            $walk = $this->follow('page://self/traited#link=self:fromTrait', linker: $linker)->walks[$linker];

            self::assertSame('needs_runtime', $walk['root']['status']);
            self::assertTrue($walk['root']['traitsNotRead']);
            self::assertSame('not_reached', $walk['hops'][0]['status']);
        }
    }

    public function testTheDefaultLinkerThrowsOnARelativeHrefAndTheDeclaredOneAddsTheContextScheme(): void
    {
        // 実行では、既定のリンカーは UriException: /done。宣言どおりのリンカーは page://self/done へ行く。
        $default = $this->follow('page://self/relhref#link=self:goRel', linker: 'default')->walks['default'];
        self::assertSame('unresolved_href', $default['hops'][0]['status']);
        self::assertSame('relative_href', $default['hops'][0]['reason']);
        self::assertSame('stopped', $default['end']['status']);

        $declared = $this->follow('page://self/relhref#link=self:goRel,self:goHome', linker: 'declared')
            ->walks['declared'];
        self::assertSame('ok', $declared['hops'][0]['status']);
        self::assertSame('page://self/done', $declared['hops'][0]['request']['uri']);
        self::assertSame('page://self/done', $declared['hops'][0]['to']['uri']);
        self::assertSame('/done', $declared['hops'][0]['link']['href']);
        self::assertSame('page://self', $declared['hops'][0]['link']['contextSchemeAssumed']);
        self::assertSame('ok', $declared['hops'][1]['status']);
    }

    public function testFollowsAnHrefWithATemplateInItsQueryAndStopsAtOneInItsPath(): void
    {
        foreach (['default', 'declared'] as $linker) {
            $walk = $this->follow('page://self/templated#link=self:goByQuery', linker: $linker)->walks[$linker];
            self::assertSame('ok', $walk['hops'][0]['status']);
            self::assertSame('page://self/item?itemId={id}', $walk['hops'][0]['request']['uri']);
            self::assertSame('page://self/item', $walk['hops'][0]['to']['uri']);
            self::assertSame([['name' => 'id', 'source' => 'body']], $walk['hops'][0]['link']['hrefVariables']);
            self::assertSame('ok', $walk['end']['status']);

            $walk = $this->follow('page://self/templated#link=self:goByPath', linker: $linker)->walks[$linker];
            self::assertSame('unresolved_href', $walk['hops'][0]['status']);
            self::assertSame('template_in_path', $walk['hops'][0]['reason']);
        }

        $walk = $this->follow('page://self/templated#link=self:goRelative', linker: 'declared')->walks['declared'];
        self::assertSame('ok', $walk['hops'][0]['status']);
        self::assertSame('page://self/item', $walk['hops'][0]['to']['uri']);
    }

    public function testStopsWhenTheLocationOfAResponseAnswersAnotherRedirect(): void
    {
        // 実行では LinkException: the Location of page://self/again, redirects again
        $walk = $this->follow('page://self/startagain#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame('redirects_again', $walk['hops'][0]['status']);
        self::assertSame('redirects_again', $walk['end']['reason']);

        // 先の GET が条件つきで再リダイレクトするなら、LinkException になるかは読めない: 確かな答えにしない
        $maybe = $this->follow('page://self/startmaybe#link=self:do', linker: 'declared')->walks['declared'];
        self::assertSame('ok', $maybe['hops'][0]['status']);
        self::assertTrue($maybe['hops'][0]['exits']['candidates'][0]['redirectsAgain']);
        self::assertSame('ambiguous', $maybe['end']['status']);
        self::assertTrue($maybe['end']['candidates'][0]['mayRedirectAgain']);
    }

    public function testStopsWhenTheRootsLocationFollowsToAnotherRedirect(): void
    {
        // 実行では /again は GET でも 303 (Location /done)。ルートの要求の Location の先がそのまま次の読み取り先。
        $walk = $this->follow('page://self/again#link=self:do', linker: 'declared')->walks['declared'];

        self::assertSame('page://self/done', $walk['root']['next']['uri']);
        self::assertSame('missing_rel', $walk['hops'][0]['status']);
    }

    public function testReadsEveryShapeOfALinkAttribute(): void
    {
        // 実行では pos / fq / grouped は通る。rel の無い #[Link] の rel は ''。afterPost は onPost のもの。
        $shapes = $this->follow('page://self/shapes#link=self:pos', linker: 'declared')->walks['declared'];
        self::assertSame('POST', $shapes['hops'][0]['request']['method']);
        foreach (['fq', 'grouped', 'legacy'] as $rel) {
            $walk = $this->follow('page://self/shapes#link=self:' . $rel, linker: 'declared')->walks['declared'];
            self::assertSame('ok', $walk['hops'][0]['status'], $rel);
            self::assertSame('page://self/done', $walk['hops'][0]['to']['uri'], $rel);
        }
        $walk = $this->follow('page://self/shapes#link=self:afterPost', linker: 'declared')->walks['declared'];
        self::assertSame('missing_rel', $walk['hops'][0]['status']);
        self::assertSame(['pos', 'fq', 'grouped', 'legacy'], $walk['hops'][0]['declaredRels']);
    }

    public function testASeeAnnotationInTheDocblockIsNotReadAndNeverBecomesMissingRel(): void
    {
        // 実行 (属性のリンカー) では docblock の @Link は無い扱いで LinkRelException。静的には、読めないと断る。
        $walk = $this->follow('page://self/norel#link=self:fromDoc', linker: 'declared')->walks['declared'];

        self::assertSame('needs_runtime', $walk['hops'][0]['status']);
        self::assertTrue($walk['hops'][0]['annotationsNotRead']);
    }

    public function testRejectsALinkQueryWithMoreVariablesThanParseStrReads(): void
    {
        $query = implode('&', array_map(static fn (int $i): string => 'a' . $i . '=1', range(1, 1001)));

        self::assertSame(
            SemanticStatus::InvalidInput,
            $this->query('page://self/#link=self:goItems?' . $query)->status,
        );
        $ok = implode('&', array_map(static fn (int $i): string => 'a' . $i . '=1', range(1, 1000)));
        self::assertSame(SemanticStatus::Ok, $this->query('page://self/#link=self:goItems?' . $ok)->status);
    }

    private function follow(string $uri, string $method = 'get', ?string $linker = null): ResourceLinkChain
    {
        $result = $this->query($uri, $method, $linker);
        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceLinkChain::class, $result->value);

        return $result->value;
    }

    /** @return \Suzumaze\BearPhpactor\Semantic\Result\SemanticResult<ResourceLinkChain|null> */
    private function query(string $uri, string $method = 'get', ?string $linker = null)
    {
        return (new ResourceLinkChainQuery())->followInWorkspace(
            $this->workspace(self::fixture('Links')),
            $uri,
            null,
            $method,
            $linker,
        );
    }

    private function workspace(string $root): WorkspaceContext
    {
        $result = WorkspaceContext::fromRoot($root);
        self::assertInstanceOf(WorkspaceContext::class, $result->value);

        return $result->value;
    }

    private static function fixture(string $name): string
    {
        $fixture = realpath(dirname(__DIR__, 4) . '/Fixture/' . $name);
        self::assertNotFalse($fixture);

        return $fixture;
    }
}

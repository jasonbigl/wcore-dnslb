<?php

namespace Wcore\Dnslb\Tests\Lifecycle;

use PHPUnit\Framework\TestCase;
use Wcore\Dnslb\Lifecycle\StateAdopter;
use Wcore\Dnslb\Operations\CheckItem;
use Wcore\Dnslb\Operations\OperationException;
use Wcore\Dnslb\Provider\Instance;
use Wcore\Dnslb\State\Meta;
use Wcore\Dnslb\State\Node;
use Wcore\Dnslb\State\OrphanInstance;
use Wcore\Dnslb\Tests\Support\FakeProvider;
use Wcore\Dnslb\Tests\Support\TestApp;

/**
 * 状态库是新建的（丢失、换了控制器机器）而云上还有本服务的机器：tick 先接管仍在 DNS 中的节点，
 * 不重复建机、不改动 DNS；无法确认现有机器时停住。
 */
final class StateAdopterTest extends TestCase
{
    private const CONFIG = [
        'dns' => ['ipv6' => false],
        'heartbeat' => ['url' => 'https://heartbeat.test/{{cmd}}'],
        'pools' => ['tokyo' => ['min' => 2, 'max' => 5], 'frankfurt' => ['min' => 0]],
    ];

    private TestApp $t;
    private FakeProvider $aws;
    private array $config = self::CONFIG;
    /** @var array<string,FakeProvider> 名称 => 云厂商，丢库后原样接到新的应用上 */
    private array $providers = [];

    protected function setUp(): void
    {
        $this->aws = new FakeProvider('aws');
        $this->providers = ['aws' => $this->aws];
        // 原来的控制器：状态库完好，节点已发布到 DNS
        $this->t = new TestApp($this->config);
    }

    protected function tearDown(): void
    {
        $this->t->app->lock('tick')->release();
    }

    public function testNewStateAdoptsPublishedNodesInsteadOfRebuildingThePool(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->serving('a', 'frankfurt', '10.0.1.1');
        $this->aws->instances['i-tokyo-b']->elasticIp = true;
        $this->loseState();
        $batches = count($this->t->network->route53->batches);
        self::assertSame(['adoption_pending' => true, 'adoption_blocked' => null], $this->t->lb()->status()['state']);

        $this->tick();

        self::assertSame([], $this->aws->callsMatching('create'), 'the pools are not rebuilt');
        self::assertCount($batches, $this->t->network->route53->batches, 'DNS is left exactly as it was');
        self::assertSame(['A web-tokyo-a 10.0.0.1', 'A web-tokyo-b 10.0.0.2'], $this->t->records('tokyo.pool.app.example.com'));
        $a = $this->t->node('web-tokyo-a');
        self::assertSame(Node::IN_SERVICE, $a->state);
        self::assertSame('i-tokyo-a', $a->instanceId);
        self::assertSame('10.0.0.1', $a->ipv4);
        self::assertSame(1600000000, $a->createdAt);
        self::assertTrue($a->v4->healthy, 'confirmed again by the next health round');
        self::assertFalse($a->elasticIp);
        self::assertTrue($this->t->node('web-tokyo-b')->elasticIp, 'its elastic IP is released when the node ends');
        self::assertSame(Node::IN_SERVICE, $this->t->node('web-frankfurt-a')->state);

        self::assertSame(['state_adopted'], $this->t->eventTypes(), 'no dns_empty_held: the empty database was never taken at face value');
        $event = $this->t->app->events()->recent(1)[0];
        self::assertSame('warning', $event->level);
        self::assertStringStartsWith('状态库是新建的（丢失或换了控制器机器）：已接管 3 个仍在 DNS 中的节点，恢复健康检查和扩缩容。', $event->message);
        self::assertSame(['web-frankfurt-a', 'web-tokyo-a', 'web-tokyo-b'], self::sorted($event->context['nodes']));
        self::assertSame(['adoption_pending' => false, 'adoption_blocked' => null], $this->t->lb()->status()['state']);
        self::assertCount(1, $this->t->network->heartbeats);

        $this->tick();
        self::assertSame(['state_adopted'], $this->t->eventTypes(), 'adopted once');
        self::assertSame(1, $this->t->app->healthRunner()->run(10, true, false), 'health checks resume');
        self::assertSame(['10.0.0.1', '10.0.0.2', '10.0.1.1'], self::sorted($this->t->network->probed));
    }

    public function testInstancesOutsideDnsAreLeftToTheOrphanSweep(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        // 仍在 DNS 中，但实例已经停止
        $this->serving('d', 'tokyo', '10.0.0.4')->status = Instance::STOPPED;
        // 丢库时还在预热、没有发布过
        $this->instance('c', 'tokyo', '10.0.0.3');
        // 池已经从配置中删除
        $this->instance('x', 'osaka', '10.0.2.1');
        $this->loseState();

        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(['A web-tokyo-a 10.0.0.1', 'A web-tokyo-b 10.0.0.2'], $this->t->records('tokyo.pool.app.example.com'), 'the stopped instance is withdrawn');
        self::assertSame([], $this->aws->callsMatching('terminate'), 'nothing is deleted automatically');
        self::assertSame([], $this->aws->callsMatching('create'));
        $event = $this->t->app->events()->recent(1)[0];
        self::assertSame('state_adopted', $event->type);
        self::assertStringContainsString('3 台带本服务标签的实例没有接管（aws/i-tokyo-d、aws/i-tokyo-c、aws/i-osaka-x），不会自动删除：约 20 分钟后由孤儿巡检告警', $event->message);
        self::assertSame(['aws/ap-northeast-1/i-tokyo-d', 'aws/ap-northeast-1/i-tokyo-c', 'aws/ap-northeast-1/i-osaka-x'], $event->context['unmanaged']);

        for ($i = 0; $i < 21; $i++) {
            $this->tick();
        }
        self::assertSame(['state_adopted', 'orphan_instance', 'orphan_instance', 'orphan_instance'], $this->t->eventTypes());
        self::assertSame([], $this->aws->callsMatching('terminate'), 'reported, still not deleted');

        $lb = $this->t->lb(['aws' => $this->aws]);
        self::assertSame(['i-osaka-x', 'i-tokyo-c', 'i-tokyo-d'], self::sorted(array_map(static function (OrphanInstance $orphan): string {
            return $orphan->instanceId;
        }, $lb->cleanupOrphans()->orphans)));
        self::assertCount(3, $lb->cleanupOrphans(false)->terminated);
        self::assertSame(['terminate i-osaka-x', 'terminate i-tokyo-c', 'terminate i-tokyo-d'], self::sorted($this->aws->callsMatching('terminate')));
        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
    }

    public function testPoolBelowMinIsToppedUpAfterAdoption(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->loseState();

        $this->tick();

        self::assertSame(Node::IN_SERVICE, $this->t->node('web-tokyo-a')->state);
        self::assertCount(1, $this->aws->callsMatching('create'), 'only the one node missing from min=2, not a whole new pool');
        self::assertSame(['A web-tokyo-a 10.0.0.1'], $this->t->records('tokyo.pool.app.example.com'));
    }

    public function testNothingHappensWhileInstancesCannotBeListed(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();
        $batches = count($this->t->network->route53->batches);
        $this->aws->listFails = true;

        $this->tick();

        self::assertSame([], $this->aws->callsMatching('create'), 'an empty database is not a reason to build');
        self::assertSame([], self::nodeIds($this->t), 'nothing is written from a partial picture');
        self::assertCount($batches, $this->t->network->route53->batches);
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());
        $event = $this->t->app->events()->recent(1)[0];
        self::assertSame('critical', $event->level);
        self::assertStringStartsWith('状态库是新建的，但无法确认云上现有的机器：无法列出 aws 的实例：API unavailable。确认之前不建机、不同步 DNS', $event->message);
        self::assertSame([], $this->t->network->heartbeats, 'the tick did not complete');

        $state = $this->t->lb()->status()['state'];
        self::assertTrue($state['adoption_pending']);
        self::assertSame('无法列出 aws 的实例：API unavailable', $state['adoption_blocked']['reason']);
        $check = self::checkItem($this->t->lb(['aws' => $this->aws])->check(), '状态库接管');
        self::assertSame(CheckItem::WARN, $check->status);
        self::assertStringContainsString('无法列出 aws 的实例', $check->message);

        // health 进程：库里没有节点，不探测、不同步 DNS、不报"没有节点可以发布"
        self::assertSame(0, $this->t->app->healthRunner()->run(10, true, false));
        self::assertSame([], $this->t->network->probed);
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());

        // 手动操作同样不能在空库上执行
        try {
            $this->t->lb(['aws' => $this->aws])->scale('tokyo', 1);
            self::fail('Expected OperationException');
        } catch (OperationException $e) {
            self::assertStringContainsString('还无法确认云上现有的机器（无法列出 aws 的实例：API unavailable）', $e->getMessage());
        }
        self::assertSame([], $this->aws->callsMatching('create'));

        // 每个 tick 重试，告警每 30 分钟重复一次
        for ($i = 0; $i < 29; $i++) {
            $this->tick();
        }
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes(), '29 minutes in');
        $this->tick();
        self::assertSame(['state_adoption_blocked', 'state_adoption_blocked'], $this->t->eventTypes());
        self::assertStringContainsString('每次 tick 重试（已持续 30 分钟）', $this->t->app->events()->recent(1)[0]->message);

        $this->aws->listFails = false;
        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame('state_adopted', $this->t->app->events()->recent(1)[0]->type);
        self::assertSame(['adoption_pending' => false, 'adoption_blocked' => null], $this->t->lb()->status()['state']);
        self::assertSame([], $this->aws->callsMatching('create'));
        self::assertCount($batches, $this->t->network->route53->batches);
        self::assertCount(1, $this->t->network->heartbeats);
    }

    public function testNothingHappensWhileDnsCannotBeRead(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();
        $this->t->network->route53->denied = true;

        $this->tick();

        self::assertSame([], $this->aws->callsMatching('create'));
        self::assertSame([], self::nodeIds($this->t), 'without DNS every instance would look unpublished');
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());
        self::assertStringContainsString('读不到 app.example.com 的 DNS 记录：', $this->t->app->events()->recent(1)[0]->message);

        $this->t->network->route53->denied = false;
        $this->tick();
        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(['state_adoption_blocked', 'state_adopted'], $this->t->eventTypes());
    }

    public function testFirstDeploymentBuildsAsBefore(): void
    {
        $this->loseState();

        $this->tick();

        self::assertCount(2, $this->aws->callsMatching('create'), 'min=2: no instances of this service exist yet');
        self::assertNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING));
        self::assertSame(['node_created', 'node_created'], $this->t->eventTypes(), 'nothing to adopt, nothing to report');
    }

    public function testRestartingInstancesAreAdoptedAndVanishedOnesAreWithdrawn(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        // 重启 / 迁移中：正常运行时这样的在线节点也不算丢失
        $this->serving('b', 'tokyo', '10.0.0.2')->status = Instance::PENDING;
        // 控制器停摆期间实例已被删除，记录还留在 DNS 中
        $this->serving('c', 'tokyo', '10.0.0.3');
        unset($this->aws->instances['i-tokyo-c']);
        $this->loseState();

        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(Node::IN_SERVICE, $this->t->node('web-tokyo-b')->state);
        self::assertSame(['A web-tokyo-a 10.0.0.1', 'A web-tokyo-b 10.0.0.2'], $this->t->records('tokyo.pool.app.example.com'));
        $event = $this->t->app->events()->recent(1)[0];
        self::assertStringContainsString('DNS 中有 1 个节点在云上找不到实例（web-tokyo-c），它们的记录会从 DNS 摘除', $event->message);
        self::assertSame('warning', $event->level, 'one vanished node out of three is ordinary attrition');
        self::assertSame(['web-tokyo-c'], $event->context['missing']);
        self::assertSame([], $this->aws->callsMatching('create'), 'min=2 is still met');
    }

    public function testManualOperationsAdoptFirst(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();

        $result = $this->t->lb(['aws' => $this->aws])->scale('tokyo', 1);

        self::assertCount(1, $result->created, 'one more on top of the two adopted nodes');
        self::assertCount(1, $this->aws->callsMatching('create'));
        self::assertSame(Node::IN_SERVICE, $this->t->node('web-tokyo-a')->state);
        self::assertSame('state_adopted', $this->t->eventTypes()[0]);
        self::assertNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING));
    }

    public function testManualRebuildCountsAsAdoption(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();

        $result = $this->t->lb(['aws' => $this->aws])->rebuildState();

        self::assertTrue($result->complete);
        self::assertCount(2, $result->restored);
        self::assertNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING));
        $this->tick();
        self::assertSame(['state_rebuilt'], $this->t->eventTypes(), 'the tick has nothing left to adopt');
    }

    public function testDryRunPreviewsAdoptionWithoutTouchingTheState(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();
        $lb = $this->t->lb(['aws' => $this->aws]);

        self::assertTrue($lb->tick(true));
        self::assertSame([], self::nodeIds($this->t));
        self::assertSame([], $this->t->eventTypes());
        self::assertNotNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING), 'still to be adopted by a real tick');
        self::assertCount(2, $lb->rebuildState(true)->restored, 'preview of the same adoption');
        self::assertSame([], self::nodeIds($this->t));
        self::assertSame([], $this->aws->callsMatching('create'), 'the dry run adopted in its own copy instead of building');

        self::assertTrue($lb->tick());
        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
    }

    public function testHealthWaitsForTheTickToAdopt(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->loseState();

        // health 和 tick 每分钟同时启动，health 可能先运行
        self::assertSame(0, $this->t->app->healthRunner()->run(10, true, false));

        self::assertSame([], $this->t->network->probed);
        self::assertSame([], $this->t->eventTypes(), 'no dns_empty_held for a database that is merely new');
        self::assertSame([], $this->t->network->heartbeats);
        self::assertSame(['A web-tokyo-a 10.0.0.1'], $this->t->records('tokyo.pool.app.example.com'));
    }

    public function testNodePublishedInAnyZoneIsAdopted(): void
    {
        $zones = ['dns' => ['zones' => [
            ['zone_id' => 'Z1', 'name' => 'app.example.com'],
            ['zone_id' => 'Z2', 'name' => 'app.example.net'],
        ]]];
        $this->t = new TestApp(array_replace_recursive(self::CONFIG, $zones));
        $net = $this->t->network->addRoute53Zone('Z2', 'example.net');
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        // 第二个区域里 b 的记录不见了（例如被手动删掉）：仍在第一个区域中，照常接管，同步时补回
        foreach ($net->records as $key => $record) {
            if ($record->setIdentifier === 'web-tokyo-b') {
                unset($net->records[$key]);
            }
        }
        $old = $this->t;
        $this->t = new TestApp(array_replace_recursive(self::CONFIG, $zones), false, null, true);
        $this->t->network->route53 = $old->network->route53;
        $this->t->network->route53Zones = $old->network->route53Zones;
        $this->t->app->providers()->set('aws', $this->aws);

        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(['A web-tokyo-a 10.0.0.1', 'A web-tokyo-b 10.0.0.2'], $this->t->records('tokyo.pool.app.example.net', $net));
        self::assertSame([], $this->aws->callsMatching('create'));
    }

    public function testNothingIsWrittenUnlessEveryProviderCanBeListed(): void
    {
        $primary = $this->twoProviders();
        $this->serving('a', 'tokyo', '10.0.0.1', $primary);
        // 用备用方式建出来的节点
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->serving('a', 'frankfurt', '10.0.1.1', $primary);
        $this->loseState();
        $batches = count($this->t->network->route53->batches);

        // 备用云厂商列不出来。主用云厂商上的节点列得出来，也不能先写进去
        $this->aws->listFails = true;
        $this->tick();

        self::assertSame([], self::nodeIds($this->t), 'adopting only what was listed would withdraw web-tokyo-b at the next sync');
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());
        self::assertCount($batches, $this->t->network->route53->batches);
        $result = $this->t->lb($this->providers)->rebuildState();
        self::assertFalse($result->complete);
        self::assertSame([], $result->restored, 'the manual rebuild follows the same rule');
        self::assertSame([], self::nodeIds($this->t));

        $this->aws->listFails = false;
        $this->tick();

        self::assertSame(['web-frankfurt-a', 'web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(['primary', 0], [$this->t->node('web-tokyo-a')->provider, $this->t->node('web-tokyo-a')->launchIndex]);
        self::assertSame(['aws', 1], [$this->t->node('web-tokyo-b')->provider, $this->t->node('web-tokyo-b')->launchIndex], 'matched to the fallback launch method');
        self::assertCount($batches, $this->t->network->route53->batches, 'DNS untouched');
        self::assertSame([], array_merge($primary->callsMatching('create'), $this->aws->callsMatching('create')));
    }

    public function testFailedWriteLeavesNothingBehind(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->serving('c', 'tokyo', '10.0.0.3');
        $this->loseState();
        $batches = count($this->t->network->route53->batches);
        $database = $this->t->app->database();
        $database->execute("CREATE TRIGGER fail_b BEFORE INSERT ON nodes WHEN NEW.node_id = 'web-tokyo-b' BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");

        $this->tick();

        self::assertSame([], self::nodeIds($this->t), 'the node written before the failure is rolled back with the rest');
        self::assertNotNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING));
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());
        self::assertStringContainsString('disk I/O error', $this->t->app->events()->recent(1)[0]->message);
        self::assertCount($batches, $this->t->network->route53->batches);
        self::assertSame([], $this->aws->callsMatching('create'));

        $database->execute('DROP TRIGGER fail_b');
        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b', 'web-tokyo-c'], self::nodeIds($this->t));
        self::assertStringContainsString('已接管 3 个仍在 DNS 中的节点', $this->t->app->events()->recent(1)[0]->message);
        self::assertNull($this->t->app->meta()->get(Meta::ADOPTION_PENDING));
        self::assertCount($batches, $this->t->network->route53->batches);
    }

    public function testTwoInstancesWithTheSameNodeIdAreNotGuessedAt(): void
    {
        $primary = $this->twoProviders();
        // 正在服务的是备用方式建出来的那台；主用方式上多建的一台（建机结果未知、换了方式之后才出现）还没有清理
        $this->serving('a', 'tokyo', '10.0.0.9');
        $this->instance('a', 'tokyo', '10.0.0.66', $primary);
        $this->serving('b', 'tokyo', '10.0.0.2', $primary);
        $this->loseState();
        $batches = count($this->t->network->route53->batches);

        $this->tick();

        self::assertSame([], self::nodeIds($this->t));
        self::assertSame(['state_adoption_blocked'], $this->t->eventTypes());
        self::assertStringContainsString(
            '节点 web-tokyo-a 有 2 台实例（primary/i-tokyo-a 10.0.0.66、aws/i-tokyo-a 10.0.0.9），无法判断 DNS 记录指向哪一台：对照记录里的 IP，删除不在 DNS 中的那台之后自动继续',
            $this->t->app->events()->recent(1)[0]->message
        );
        self::assertSame(['A web-tokyo-a 10.0.0.9', 'A web-tokyo-b 10.0.0.2'], $this->t->records('tokyo.pool.app.example.com'), 'the record keeps pointing at the instance that serves');
        self::assertCount($batches, $this->t->network->route53->batches);
        self::assertFalse($this->t->lb($this->providers)->rebuildState()->complete, 'the manual rebuild does not guess either');

        // 对照 DNS 里的 IP，删掉多余的那台
        unset($primary->instances['i-tokyo-a']);
        $this->tick();

        self::assertSame(['web-tokyo-a', 'web-tokyo-b'], self::nodeIds($this->t));
        self::assertSame(['aws', '10.0.0.9'], [$this->t->node('web-tokyo-a')->provider, $this->t->node('web-tokyo-a')->ipv4]);
        self::assertCount($batches, $this->t->network->route53->batches);
        self::assertSame([], array_merge($primary->callsMatching('terminate'), $this->aws->callsMatching('terminate')));
    }

    public function testMostNodesMissingFromTheListingIsReportedAsCritical(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->serving('c', 'tokyo', '10.0.0.3');
        $this->serving('a', 'frankfurt', '10.0.1.1');
        // 列表调用成功，但看不到 tokyo 的机器（凭证属于别的账号或权限受限、配置里少了机房）。
        // 这和"实例已被删除"分不出来，所以拦不住：记录被摘掉、池按 min 补建。至少要让人马上知道
        unset($this->aws->instances['i-tokyo-a'], $this->aws->instances['i-tokyo-b'], $this->aws->instances['i-tokyo-c']);
        $this->loseState();

        $this->tick();

        $event = array_reverse($this->t->app->events()->recent(10))[0];
        self::assertSame(['state_adopted', 'critical'], [$event->type, $event->level]);
        self::assertStringContainsString('DNS 中的 4 个节点里有 3 个在云上找不到实例（web-tokyo-a、web-tokyo-b、web-tokyo-c），比找到的还多', $event->message);
        self::assertStringContainsString('请立即核对云厂商凭证和 launch 配置', $event->message);
        self::assertSame([], $this->t->records('tokyo.pool.app.example.com'), 'not prevented: the records of the unlisted nodes are withdrawn');
        self::assertCount(2, $this->aws->callsMatching('create'), 'not prevented: tokyo is rebuilt to min');
    }

    public function testDomainTakeoverWaitsForAdoption(): void
    {
        $this->serving('a', 'tokyo', '10.0.0.1');
        $this->serving('b', 'tokyo', '10.0.0.2');
        $this->loseState();
        $lb = $this->t->lb($this->providers);

        try {
            $lb->takeover(true);
            self::fail('Expected OperationException');
        } catch (OperationException $e) {
            self::assertStringContainsString('云上现有的机器还没有接管', $e->getMessage());
        }

        $this->tick();
        self::assertFalse($lb->takeover(true)->hasChanges(), 'computed from the adopted nodes');
    }

    public function testReminderIntervalMatchesTheDocumentedHalfHour(): void
    {
        self::assertSame(1800, StateAdopter::REMIND_AFTER);
    }

    /**
     * 一个正在服务的节点：云上有带标签的实例，原控制器已把它发布到 DNS。
     */
    private function serving(string $suffix, string $pool, string $ip, ?FakeProvider $provider = null): Instance
    {
        $this->t->addNode("web-{$pool}-{$suffix}", $pool, Node::IN_SERVICE, $ip);
        $this->t->app->dnsSync()->sync();
        return $this->instance($suffix, $pool, $ip, $provider);
    }

    /**
     * 云上一台带本服务标签的实例（默认在 aws 上）。
     */
    private function instance(string $suffix, string $pool, string $ip, ?FakeProvider $provider = null): Instance
    {
        $provider = $provider ?? $this->aws;
        $nodeId = "web-{$pool}-{$suffix}";
        $region = $pool === 'frankfurt' ? 'eu-central-1' : 'ap-northeast-1';
        return $provider->instances["i-{$pool}-{$suffix}"] = new Instance($provider->name, "i-{$pool}-{$suffix}", $region, Instance::RUNNING, $ip, null, $nodeId, [
            'dnslb:service' => 'web',
            'dnslb:pool' => $pool,
            'dnslb:node' => $nodeId,
        ], 1600000000);
    }

    /**
     * 换成生产的形态：每个池先用主用云厂商建机，失败时用 aws。返回主用云厂商。
     */
    private function twoProviders(): FakeProvider
    {
        $launch = static function (string $provider, string $region): array {
            return ['provider' => $provider, 'region' => $region, 'instance_type' => 't3.micro', 'ami' => 'ami-0abc', 'subnet_id' => 'subnet-0abc'];
        };
        $this->config = array_replace_recursive(self::CONFIG, [
            'providers' => ['primary' => ['driver' => 'ec2']],
            'pools' => [
                'tokyo' => ['launch' => [$launch('primary', 'ap-northeast-1'), $launch('aws', 'ap-northeast-1')]],
                'frankfurt' => ['launch' => [$launch('primary', 'eu-central-1'), $launch('aws', 'eu-central-1')]],
            ],
        ]);
        $primary = new FakeProvider('primary');
        $this->providers = ['primary' => $primary, 'aws' => $this->aws];
        $this->t = new TestApp($this->config);
        return $primary;
    }

    /**
     * 状态库丢失、在新机器上重新启动：新建的状态库，云上的实例和 DNS 记录保持不变。
     */
    private function loseState(): void
    {
        $network = $this->t->network;
        $this->t = new TestApp($this->config, false, null, true);
        $this->t->network->route53 = $network->route53;
        $this->t->network->route53Zones = $network->route53Zones;
        foreach ($this->providers as $name => $provider) {
            $this->t->app->providers()->set($name, $provider);
        }
    }

    private function tick(): void
    {
        $this->t->app->tickRunner()->run(false);
        $this->t->clock->advance(60);
    }

    /**
     * @return string[] 状态库中存活节点的 ID
     */
    private static function nodeIds(TestApp $t): array
    {
        return self::sorted(array_map(static function (Node $node): string {
            return $node->nodeId;
        }, $t->app->nodes()->live()));
    }

    private static function checkItem($report, string $name): CheckItem
    {
        foreach ($report->items as $item) {
            if ($item->name === $name) {
                return $item;
            }
        }
        self::fail("No check item named {$name}");
    }

    /**
     * @param string[] $values
     * @return string[]
     */
    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }
}

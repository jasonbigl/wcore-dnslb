<?php

namespace Wcore\Dnslb\Lifecycle;

use Wcore\Dnslb\Config\Config;
use Wcore\Dnslb\Dns\DnsSync;
use Wcore\Dnslb\Notify\EventRecorder;
use Wcore\Dnslb\Operations\RebuildResult;
use Wcore\Dnslb\Provider\Instance;
use Wcore\Dnslb\Provider\ProviderInterface;
use Wcore\Dnslb\Provider\ProviderRegistry;
use Wcore\Dnslb\State\Meta;
use Wcore\Dnslb\State\Node;
use Wcore\Dnslb\State\NodeRepository;
use Wcore\Dnslb\Support\Clock;
use Wcore\Dnslb\Support\Logger;

/**
 * 根据云厂商实例的标签和 DNS 记录，把状态库里缺失的在线节点补回来。
 *
 * 状态库是新建的时（丢失、换了控制器机器，见 Meta::ADOPTION_PENDING），云上可能还有正在服务的机器：
 * 不先接管的话，空库会让 tick 按 min 重新建一批，旧机器无人管理，新节点上线时 DNS 一次性从旧节点切过去。
 * 所以 tick 和手动操作先调用 ensure()，接管完成之前不建机、不同步 DNS；health 进程在此期间跳过（见 pending()）。
 *
 * 规则（自动接管和手动的 Dnslb::rebuildState() 相同）：
 * - 只补充状态库中没有的节点，不修改已有节点；
 * - 仍在 DNS 中、实例在运行（或启动 / 重启中）、池在配置中的，恢复为在线，健康状态由 health 进程下一轮重新确认；
 * - 其余带本服务标签的实例不写入状态库，留给孤儿巡检告警，由人确认后用 Dnslb::cleanupOrphans() 处理；
 * - 读不到 DNS 记录、或有云厂商的实例列不出来时什么都不写：只恢复一部分的话，下一次 DNS 同步会把没列出来的
 *   旧节点从记录中删掉。
 *
 * 调用方负责持有 tick 锁（pending() / blocked() 除外）。
 */
final class StateAdopter
{
    /** 接管受阻期间，每隔这么久重复告警一次 */
    public const REMIND_AFTER = 1800;
    private const META_BLOCKED = 'adoption_blocked';
    /** 在线节点只有实例停止或消失才算丢失（Reconciler::checkServing），启动 / 重启 / 迁移中的照常接管 */
    private const ADOPTABLE_STATUSES = [Instance::RUNNING, Instance::PENDING];

    private Config $config;
    private ProviderRegistry $providers;
    private DnsSync $dnsSync;
    private NodeRepository $nodes;
    private Meta $meta;
    private EventRecorder $events;
    private Clock $clock;
    private Logger $logger;

    public function __construct(
        Config $config,
        ProviderRegistry $providers,
        DnsSync $dnsSync,
        NodeRepository $nodes,
        Meta $meta,
        EventRecorder $events,
        Clock $clock,
        Logger $logger
    ) {
        $this->config = $config;
        $this->providers = $providers;
        $this->dnsSync = $dnsSync;
        $this->nodes = $nodes;
        $this->meta = $meta;
        $this->events = $events;
        $this->clock = $clock;
        $this->logger = $logger;
    }

    /**
     * 状态库是新建的，还没有接管云上现有的机器（只读本地状态库）。
     */
    public function pending(): bool
    {
        return $this->meta->get(Meta::ADOPTION_PENDING) !== null;
    }

    /**
     * 接管受阻时的情况（只读本地状态库）；没有受阻时为 null。
     *
     * @return array{since: int, reason: string}|null
     */
    public function blocked(): ?array
    {
        $state = $this->blockedState();
        return $state === null ? null : ['since' => $state['since'], 'reason' => $state['reason']];
    }

    /**
     * 状态库是新建的时先接管现有机器；不是新建的直接返回 true，不产生任何请求。
     *
     * @return bool false 表示无法确认云上现有的机器：调用方不能建机、不能同步 DNS，下次再试
     */
    public function ensure(): bool
    {
        if (!$this->pending()) {
            return true;
        }
        try {
            $result = $this->adopt();
        } catch (\Throwable $e) {
            // 写入中途出错：已写入的节点下次会跳过，标记还在，所以仍然不会同步 DNS
            $result = new RebuildResult();
            $result->complete = false;
            $result->warnings[] = $e->getMessage();
        }
        if (!$result->complete) {
            $this->block($result->warnings);
            return false;
        }

        $wasBlocked = $this->blockedState() !== null;
        $this->settle();
        if ($result->restored === [] && $result->unmanaged === [] && $result->missing === [] && !$wasBlocked) {
            // 首次部署：云上没有本服务的机器
            $this->logger->info('State database is new; no existing instances to adopt');
            return true;
        }
        $this->events->warning('state_adopted', $this->adoptedMessage($result), null, null, self::context($result));
        return true;
    }

    /**
     * 手动重建（Dnslb::rebuildState()）：规则同上，每次执行记录一条 state_rebuilt 事件。
     */
    public function rebuild(): RebuildResult
    {
        $result = $this->adopt();
        if ($result->complete) {
            // 完整的手动重建就是一次接管
            $this->settle();
        }
        $message = '重建状态库：补充 ' . count($result->restored) . ' 个在线节点';
        if ($result->unmanaged !== []) {
            $message .= '，' . count($result->unmanaged) . ' 台带标签的实例未接管（留给孤儿巡检）';
        }
        if ($result->warnings !== []) {
            $message .= '，' . count($result->warnings) . ' 条需要确认';
        }
        if (!$result->complete) {
            $message .= '；DNS 记录或部分云厂商的实例未能读取，没有写入任何节点';
        }
        $this->events->info('state_rebuilt', $message, null, null, self::context($result));
        return $result;
    }

    /**
     * 比对云上实例、DNS 记录和状态库，写入可以接管的节点。结果不完整时什么都不写。
     */
    private function adopt(): RebuildResult
    {
        $result = new RebuildResult();
        $now = $this->clock->now();

        $inDns = [];
        try {
            $inDns = $this->dnsSync->publishedNodeIds();
        } catch (\Throwable $e) {
            $result->complete = false;
            $result->warnings[] = "读不到 {$this->config->dns->nameList()} 的 DNS 记录：{$e->getMessage()}";
        }
        $instances = [];
        foreach ($this->providers->regionsByProvider() as $provider => $regions) {
            try {
                foreach ($this->providers->get($provider)->listManaged($this->config->service, $regions) as $instance) {
                    $instances[] = $instance;
                }
            } catch (\Throwable $e) {
                $result->complete = false;
                $result->warnings[] = "无法列出 {$provider} 的实例：{$e->getMessage()}";
            }
        }
        if (!$result->complete) {
            return $result;
        }

        /** @var array<string,true> 云上有实例、或状态库里已有的节点 ID */
        $known = [];
        /** @var array<string,Instance> 节点 ID => 要接管的实例 */
        $adopting = [];
        foreach ($instances as $instance) {
            if ($instance->status === Instance::GONE) {
                continue;
            }
            $label = "实例 {$instance->provider}/{$instance->id}";
            $nodeId = (string) $instance->nodeId;
            if ($nodeId === '') {
                $result->unmanaged[] = $instance;
                $result->warnings[] = "{$label} 没有节点 ID，未接管";
                continue;
            }
            $known[$nodeId] = true;
            $existing = $this->nodes->find($nodeId);
            if ($existing !== null) {
                if ($existing->state === Node::TERMINATED) {
                    $result->warnings[] = "{$nodeId} 在状态库中已删除，但实例 {$instance->id} 仍存在（{$instance->status}），请手动确认";
                }
                continue;
            }
            $reason = isset($adopting[$nodeId])
                ? "与实例 {$adopting[$nodeId]->id} 的节点 ID 相同"
                : $this->unmanagedReason($instance, isset($inDns[$nodeId]));
            if ($reason !== null) {
                $result->unmanaged[] = $instance;
                $result->warnings[] = "{$label}（{$nodeId}）{$reason}，未接管，留给孤儿巡检；"
                    . '如果同一云账号里有另一套部署使用了相同的服务名，这可能是它的机器';
                continue;
            }
            $adopting[$nodeId] = $instance;
        }

        foreach (array_keys($inDns) as $nodeId) {
            $nodeId = (string) $nodeId;
            if (!isset($known[$nodeId]) && $this->nodes->find($nodeId) === null) {
                $result->missing[] = $nodeId;
            }
        }
        if ($result->missing !== []) {
            $result->warnings[] = sprintf(
                'DNS 中有 %d 个节点在云上找不到对应的实例（%s），下一次同步时从 DNS 摘除；'
                . '如果它们所在的机房已从配置的 launch 中删除，实例可能仍在运行，需要手动处理',
                count($result->missing),
                implode('、', $result->missing)
            );
        }

        foreach ($adopting as $nodeId => $instance) {
            $result->restored[] = $this->insert((string) $nodeId, $instance, $now);
        }
        return $result;
    }

    /**
     * 不接管的原因；可以接管时为 null。
     */
    private function unmanagedReason(Instance $instance, bool $inDns): ?string
    {
        if (!$inDns) {
            return "不在 {$this->config->dns->nameList()} 的 DNS 记录中";
        }
        if (!in_array($instance->status, self::ADOPTABLE_STATUSES, true)) {
            return "已停止（{$instance->status}）";
        }
        $pool = $instance->tags[ProviderInterface::TAG_POOL] ?? '';
        if ($pool === '') {
            return '缺少池标签';
        }
        if (!isset($this->config->pools[$pool])) {
            return "所属的池 {$pool} 不在配置中";
        }
        return null;
    }

    private function insert(string $nodeId, Instance $instance, int $now): Node
    {
        $pool = $instance->tags[ProviderInterface::TAG_POOL];
        $launchIndex = 0;
        $weight = 10;
        foreach ($this->config->pools[$pool]->launch as $spec) {
            if ($spec->provider === $instance->provider && $spec->region === $instance->region) {
                $launchIndex = $spec->index;
                $weight = $spec->weight;
                break;
            }
        }

        $node = new Node($nodeId, $pool, $instance->provider, $instance->region, $launchIndex, $weight, $instance->createdAt ?? $now);
        $node->instanceId = $instance->id;
        $node->ipv4 = $instance->ipv4;
        $node->ipv6 = $instance->ipv6;
        $node->elasticIp = $instance->elasticIp;
        $node->transition(Node::IN_SERVICE, $now);
        // 先按健康处理（它们本来就在 DNS 中），health 进程下一轮重新确认
        foreach ([$node->v4, $node->v6] as $health) {
            $health->healthy = true;
            $health->since = $now;
        }
        $this->nodes->insert($node, $now);
        $this->nodes->saveHealth($node);
        return $node;
    }

    /**
     * 接管完成：清除"新库"标记和受阻记录。
     */
    private function settle(): void
    {
        $this->meta->delete(Meta::ADOPTION_PENDING);
        $this->meta->delete(self::META_BLOCKED);
    }

    /**
     * 记录受阻：进入时告警一次，之后每 REMIND_AFTER 秒重复一次，其余时候只写日志。
     *
     * @param string[] $reasons
     */
    private function block(array $reasons): void
    {
        $now = $this->clock->now();
        $reason = implode('；', $reasons);
        $state = $this->blockedState();
        $since = $state['since'] ?? $now;
        $due = $state === null || $now - $state['reported_at'] >= self::REMIND_AFTER;
        $this->meta->set(self::META_BLOCKED, (string) json_encode([
            'since' => $since,
            'reported_at' => $due ? $now : $state['reported_at'],
            'reason' => $reason,
        ], JSON_UNESCAPED_UNICODE));
        if (!$due) {
            $this->logger->warning("Existing instances cannot be adopted yet: {$reason}", ['since' => $since]);
            return;
        }
        $this->events->critical(
            'state_adoption_blocked',
            "状态库是新建的，但无法确认云上现有的机器：{$reason}。确认之前不建机、不同步 DNS，现有记录保持不变，"
            . '现有机器没有健康检查和扩缩容；每次 tick 重试'
            . ($since < $now ? '（已持续 ' . intdiv($now - $since, 60) . ' 分钟）' : '')
            . '。请检查云厂商密钥和 DNS 权限；不再使用的云厂商从 launch 配置中删除',
            null,
            null,
            ['since' => $since, 'reasons' => $reasons]
        );
    }

    /**
     * @return array{since: int, reported_at: int, reason: string}|null
     */
    private function blockedState(): ?array
    {
        $raw = $this->meta->get(self::META_BLOCKED);
        $state = $raw === null ? null : json_decode($raw, true);
        if (!is_array($state) || !isset($state['since'], $state['reported_at'])) {
            return null;
        }
        return ['since' => (int) $state['since'], 'reported_at' => (int) $state['reported_at'], 'reason' => (string) ($state['reason'] ?? '')];
    }

    private function adoptedMessage(RebuildResult $result): string
    {
        $message = '状态库是新建的（丢失或换了控制器机器）：已接管 ' . count($result->restored) . ' 个仍在 DNS 中的节点，恢复健康检查和扩缩容。';
        if ($result->unmanaged !== []) {
            $ids = array_map(static function (Instance $instance): string {
                return "{$instance->provider}/{$instance->id}";
            }, $result->unmanaged);
            $message .= sprintf(
                '%d 台带本服务标签的实例没有接管（%s），不会自动删除：%d 分钟后由孤儿巡检告警，确认后用 Dnslb::cleanupOrphans() 处理。',
                count($ids),
                implode('、', array_slice($ids, 0, 10)) . (count($ids) > 10 ? ' 等' : ''),
                intdiv(OrphanTracker::GRACE, 60)
            );
        }
        if ($result->missing !== []) {
            $message .= sprintf(
                'DNS 中有 %d 个节点在云上找不到实例（%s），下一次同步时摘除；所在机房已从 launch 配置删除的话实例可能仍在运行。',
                count($result->missing),
                implode('、', array_slice($result->missing, 0, 10)) . (count($result->missing) > 10 ? ' 等' : '')
            );
        }
        return $message . '冷却时间、暂停状态、发布进度和事件历史没有恢复';
    }

    private static function context(RebuildResult $result): array
    {
        return [
            'nodes' => array_map(static function (Node $node): string {
                return $node->nodeId;
            }, $result->restored),
            'unmanaged' => array_map(static function (Instance $instance): string {
                return "{$instance->provider}/{$instance->region}/{$instance->id}";
            }, $result->unmanaged),
            'missing' => $result->missing,
            'warnings' => $result->warnings,
        ];
    }
}

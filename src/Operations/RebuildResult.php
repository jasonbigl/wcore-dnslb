<?php

namespace Wcore\Dnslb\Operations;

use Wcore\Dnslb\Provider\Instance;
use Wcore\Dnslb\State\Node;

/**
 * Dnslb::rebuildState() 和新建状态库自动接管（Lifecycle\StateAdopter）的结果。
 */
final class RebuildResult
{
    /** @var Node[] 补充到状态库的节点（都恢复为在线） */
    public array $restored = [];
    /** @var Instance[] 带本服务标签、但没有接管的实例（不在 DNS 中、已停止、池不在配置中等）：不写入状态库，留给孤儿巡检 */
    public array $unmanaged = [];
    /** @var string[] DNS 中有记录、云上却找不到实例的节点 ID：之后的同步会把它们从 DNS 摘除 */
    public array $missing = [];
    /** DNS 中有记录的节点数（没能读到 DNS 或列全实例时为 0） */
    public int $published = 0;
    /** @var string[] 跳过或需要人工确认的情况 */
    public array $warnings = [];
    /**
     * 能确认云上现有的机器：读到了 DNS 记录，所有云厂商都成功列出了实例，也没有哪个节点 ID 对应两台可以接管的实例。
     * 为 false 时没有写入任何节点，原因在 warnings 中
     */
    public bool $complete = true;

    /**
     * DNS 中找不到实例的节点多于找到的。个别机器在控制器停摆期间被删是正常的；多数都找不到，更像是云厂商凭证
     * 属于别的账号或权限受限、或配置里少了机房：列表调用成功，但看不到这些机器（它们其实还在运行）。
     */
    public function mostlyMissing(): bool
    {
        return count($this->missing) > $this->published - count($this->missing);
    }
}

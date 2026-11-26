# wcore-dnslb

基于 DNS 的负载均衡与自动伸缩控制器，支持 AWS Route 53（按延迟就近）和 Cloudflare（轮询，可开启代理）。纯 PHP（7.4 ~ 8.x）、零 composer 运行时依赖，以 composer 包的形式在多个项目中复用。

- Route 53：用户按延迟就近解析到最近区域的节点（latency 路由 + 每个区域一组多值回答记录）
- Cloudflare：所有区域的节点在同一个域名下轮询，适合不需要就近访问、但需要健康检查和故障恢复的服务；开启代理（橙云）时摘除节点几秒内生效
- 自建并行健康检查，故障节点自动从 DNS 摘除，不使用（也不支付）DNS 服务商的健康检查
- 按 Prometheus 兼容指标（Grafana Cloud 等）自动扩缩容，节点在 Linode / AWS EC2 上通过 cloud-init 自动部署
- 缩容先从 DNS 摘除，排空一段时间后再删除机器，避免 DNS 缓存导致用户访问到已删除的节点
- 自动修复故障节点，SES 邮件告警，心跳推送用于监控控制器本身
- 支持通配符域名（如 `*.example.com`）、多个域名（同一批节点发布到多个区域）、IPv6、从现有记录无中断切换

设计细节见 [docs/design.md](docs/design.md)。

## 工作原理

Route 53（`dns.provider` 为 `route53`，默认）：

```
app.example.com（或 *.example.com）   Latency Alias 记录，每个区域一条（A / AAAA）
 ├─ ap-northeast-1 → tokyo.pool.app.example.com       多值回答记录，每个健康节点一条
 └─ eu-central-1   → frankfurt.pool.app.example.com
```

Cloudflare（`dns.provider` 为 `cloudflare`）：

```
api.example.com（或 *.example.com）   每个健康节点一条 A / AAAA 记录（所有池），备注 "dnslb node <节点 ID>"
```

开启代理时，用户连接最近的 Cloudflare 边缘，边缘在这些记录中随机选择节点回源，失败时自动重试其他节点。

配置了多个域名（`dns.zones`）时，每个域名各有一套上面的记录，发布同一批节点，各自同步（见「编写配置」中的多个域名）。

控制器运行在一台常驻的小机器上（EC2 或 Linode 均可），通过 PHP 调用本包。由调度器（例如 Laravel scheduler）每分钟调用两个方法：

| 方法 | 职责 |
|---|---|
| `health()` | 每 10 秒并行探测所有节点的健康检查地址，连续失败摘除、连续成功加回；预热节点通过检查后立即上线（tick 正在运行时等下一轮），并同步 DNS |
| `tick()` | （状态库是新建的时先接管云上现有的机器 →）推进节点生命周期 → 自动修复 → 维持 min / max → 按指标扩缩容 → 同步 DNS → 发送通知 → 心跳 |

节点生命周期：建机（PROVISIONING）→ 启动（BOOTING）→ 预热（WARMING，健康检查通过才上线）→ 在线（IN_SERVICE）→ 排空（DRAINING）→ 删除（TERMINATED）。

## 环境要求

- PHP 7.4 及以上，扩展：curl、json、pdo_sqlite、simplexml
- 控制器机器：能访问各节点的健康检查端口；开启 IPv6（`dns.ipv6`）时必须有 IPv6 出口。使用 Route 53 时建议放在 AWS us-east-1：Route 53 接口在那里，每次调用几十毫秒；从其他地方（尤其经过代理）调用可能要 1 秒以上，每次 DNS 同步都会拖慢健康检查轮次，故障发现和新节点上线随之变慢
- 节点镜像支持 cloud-init（Linode 需选择支持 Metadata 服务的机房和镜像）
- DNS：AWS Route 53 托管区域，或 Cloudflare 上的区域（域名的 NS 已切换到 Cloudflare）
- AWS 账号：使用 Route 53、EC2 或 SES 时需要
- 可选：Linode API token、Grafana Cloud（或其他 Prometheus 兼容服务）

## 安装

```bash
composer config repositories.dnslb vcs https://github.com/jasonbigl/wcore-dnslb.git
composer require wcore/dnslb:dev-main
```

通过 `Wcore\Dnslb\Dnslb` 在 PHP 代码中使用（见「使用」）。

## 上手步骤

### 1. 准备凭证

- **AWS**：创建一个 IAM 用户，使用 [docs/iam-policy.json](docs/iam-policy.json) 中的最小权限策略（把 `ZONE_ID`、`ACCOUNT_ID`、`SERVICE`、`SES_REGION` 替换成实际值；发布到多个托管区域时，Route 53 那一段的 `Resource` 列出每个区域）。
  - EC2 只能创建带 `dnslb:service=<服务名>` 标签的实例，也只能删除带这个标签的实例、读取它们的串口输出（`ec2:GetConsoleOutput`，预热失败时保存，见 `warmup.timeout`）。
  - 配置了 `iam_instance_profile` 时，还需要对该角色的 `iam:PassRole` 权限。
  - 弹性 IP 相关的几段（`ec2:DescribeAddresses`、`AllocateAddress`、`AssociateAddress`、`DisassociateAddress`、`ReleaseAddress`）只有 launch 开启 `elastic_ip` 时才用到：只能申请带 `dnslb:service=<服务名>` 标签的弹性 IP，也只能关联、释放带这个标签的。没有开启的部署不会调用这些接口，可以不加。
  - `route53:TestDNSAnswer` 只有 `tools/verify-route53.php` 用到。
- **Cloudflare**（使用 Cloudflare DNS 时）：创建 API 令牌，只授予用到的区域 `Zone - DNS - Edit` 和 `Zone - Zone - Read`。
- **Linode**：创建 Personal Access Token，权限：Linodes 读写、Images 只读；使用 `firewall_id` 时还需要 Firewalls 读写。
- **Grafana Cloud**：一个只读 token（控制器查询指标）和一个只写 token（节点上报指标、控制器推送心跳）。
- **SES**：验证发件域名或地址，并申请移出沙箱（否则只能发给已验证的地址）。

### 2. 编写配置

复制 [examples/config.php](examples/config.php)（Route 53）或 [examples/config-cloudflare.php](examples/config-cloudflare.php)（Cloudflare），每个服务（一批节点，可以发布到一个或多个域名）一个配置文件，例如 `/etc/dnslb/web.php`。示例中每一项都有注释。要点：

- `service`：服务名，在同一个云账号内必须唯一，不同环境用不同的名字（如 `collector-staging`）。dnslb 按 `dnslb:service=<服务名>` 标签认领云上的实例，两套部署用同一个名字时会互相把对方的机器当成自己的：孤儿清理会删除对方的机器。`check()` 会列出带本服务标签、但状态库和本服务 DNS 中都没有的实例。
- `pools`：`launch` 按顺序列出建机方式，前一种被明确拒绝（容量不足、配额等）自动用下一种；结果未知（超时、限流、5xx）时先在同一方式上确认，2 分钟后仍查不到实例才换下一种，避免在两处各建一台。使用 Route 53 时每个池对应一个 AWS 区域（`latency_region`，Linode 机房映射到地理上最近的 AWS 区域）；使用 Cloudflare 时不需要 `latency_region`，池只用于分区域建机和扩缩容。
- 弹性 IP（仅 EC2）：在某个 launch 项里写 `'elastic_ip' => true`（默认 `false`），用这种方式建出的每台机器都会申请一个弹性 IP 并关联，DNS 记录用的就是它；不再分配 AWS 自动给的公网 IPv4（IPv6 不受影响）。节点删除时自动释放。详见「注意事项」中的「弹性 IP」。
- `scaling.metrics`：PromQL 查询必须按节点返回，并带 `node_id` 标签，例如 `... by (node_id)`。
- `user_data.template`：cloud-init 模板，参考 [examples/cloud-init.yaml](examples/cloud-init.yaml)。内置占位符 `{{node_id}}`、`{{service}}`、`{{pool}}`、`{{provider}}`、`{{region}}`、`{{latency_region}}`，其余在 `user_data.vars` 中定义。节点需要把指标带上 `node_id` 标签上报。
- 通配符域名：`dns.name` 写成 `'*.example.com'`，并必须配置 `health_check.host` 为一个通配符覆盖的具体域名（用于 SNI 和 Host 头）。
- 多个域名：同一批节点要发布到多个域名（可以在不同的托管区域）时，用 `dns.zones` 代替 `zone_id` / `name`：
  ```php
  'dns' => [
      'zones' => [
          ['zone_id' => 'Z0123456789ABCDEFGHIJ', 'name' => '*.example.com'],
          ['zone_id' => 'Z9876543210JIHGFEDCBA', 'name' => '*.example.net'],   // Route 53 还可以写 pool_domain
      ],
      'ttl' => 60,
      'ipv6' => true,
  ],
  ```
  - 所有区域使用同一个 `dns.provider` 和同一份凭证（AWS 密钥或 Cloudflare 令牌要有每个区域的权限）。`ttl`、`ipv6`、`pool_routing`、`proxied` 对所有区域生效。
  - 每个区域各有一整套记录：Route 53 的 latency 记录只能指向同一托管区域内的记录，所以池记录也是每个区域一份，`pool_domain` 默认按各自的 `name` 生成。
  - 各区域依次同步、互不影响：一个区域的接口出错时其他区域照常更新，下一轮重试（`tick` 记一条 `dns_sync_failed`，消息中带出错的区域）。节点要从所有区域都摘除后才开始排空计时，任何一个区域读不到记录时都延后删除机器。
  - 接管、外来记录告警、保留记录（`dns_empty_held`）按区域分别处理，邮件中写明是哪个名称，各区域分别限频。`status()` 的 `dns.zones` 列出各区域，以及是否还在等待接管（`takeover_pending`）。
  - `health_check.host` 默认取第一个区域的 `name`（它是通配符时必须配置）。节点证书要覆盖所有域名。
  - 每次同步每个区域读取 2 次 Route 53（对外名称，以及池记录所在的整棵子树），不随池数增加。Route 53 接口每个账号限 5 次/秒（遇到限流会退避重试），区域很多时同步会慢一些。
  - 从配置里删除区域之前，要先手动删除它的记录，见「注意事项」。
- 凭证建议通过 `getenv()` 读取，不要提交到代码仓库。

### 3. 检查与演练

```php
$lb = Dnslb::fromConfigFile('/etc/dnslb/web.php');
foreach ($lb->check()->items as $item) {      // 只读：凭证、DNS、建机参数、指标查询、SES、探测机出口
    echo "[{$item->status}] {$item->name}：{$item->message}\n";
}
$lb->tick(true);                              // 演练：日志中输出将要创建的机器和 DNS 变更，不做任何修改
```

### 4. 定时运行

每分钟调用一次 `tick()` 和 `health()`，Laravel 的写法见下文「Laravel 示例」。`health()` 每次运行约 55 秒，两者要并行调度，不能串行。两个方法各自有进程锁，重复启动不会并发执行。多个服务就各自一份配置、各自调度。

### 5. 从现有记录切换（如果域名已有记录）

对外域名上已有不由 dnslb 管理的 A / AAAA / CNAME 记录时，dnslb 不会修改这个名称（Route 53 只发布池记录，Cloudflare 不发布任何记录），并在日志中提示。待 `status()` 显示各池已有在线节点后：

```php
foreach ($lb->takeover(true)->changes as $change) {   // 预览将要删除和创建的记录
    echo $change->describe(), "\n";
}
$lb->takeover();                                      // 替换现有记录，解析不中断
```

- Route 53：删除旧记录和创建 latency 记录在同一个原子批次中完成。
- 未开启 IPv6（`dns.ipv6 = false`）时，旧的 AAAA 记录也会被删除：保留的话双栈客户端会优先走 IPv6，继续访问旧服务器。之后只有纯 IPv6 的客户端无法访问（Cloudflare 代理模式下边缘本身提供 IPv6，不受影响）。预览时请确认要删除的记录。
- Cloudflare：先添加节点记录，等待几秒传播后再删除旧的 A / AAAA 记录，期间新旧记录一起轮询。旧记录是 CNAME 时（不能与 A 记录并存）只能在同一批次中先删后增，各边缘节点可能有几秒不一致。
- 接管后记录 `dns_takeover` 事件。之后名称下又出现不由 dnslb 管理的记录时（它们会与节点一起分到流量），发出一次 `dns_foreign_records` 告警，删除后收到恢复通知。
- 多个域名时，`takeover()` 依次处理所有区域（没有外来记录的区域只做普通同步），每个区域单独提交。只接管其中一个时传入它的名称：`$lb->takeover(true, '*.example.net')` 预览，`$lb->takeover(false, '*.example.net')` 执行。还没接管的区域照常发布池记录（Route 53），节点上线事件会说明哪些名称在接管前不会把流量带到节点。

### 6. 监控控制器本身

控制器挂掉时，健康检查和邮件通知也会停止，所以需要外部监控心跳。`tick` 和 `health` 每次正常运行结束都会发送心跳（`heartbeat` 配置）；`tick` 有步骤失败（例如 DNS 同步失败、状态库无法写入、新建的状态库还无法接管现有机器）时不发送。`tick` 和 `health` 要分别监控，否则其中一个停止时另一个的心跳会让监控保持正常：

- **Grafana Cloud**：按示例配置推送 Influx 行协议 `dnslb_heartbeat,service=web,cmd=tick up=1`，然后建一条告警规则。指标名一般为 `dnslb_heartbeat_up`（measurement_field），可以先在 Explore 中确认。规则示例：
  ```
  absent_over_time(dnslb_heartbeat_up{service="web", cmd="tick"}[5m])
  absent_over_time(dnslb_heartbeat_up{service="web", cmd="health"}[5m])
  ```
- **healthchecks.io / Uptime Kuma 等**：`heartbeat.url` 填它们的 ping 地址（默认 GET）。地址能用 `{{cmd}}` 区分时为 `tick` 和 `health` 各建一个检查项，例如 healthchecks.io 的 slug 地址 `https://hc-ping.com/<ping key>/web-{{cmd}}`；只能配一个地址时（如 Uptime Kuma 的推送令牌），`health` 单独停止不会被发现。

## 使用

```php
use Wcore\Dnslb\Dnslb;

$lb = Dnslb::fromConfigFile('/etc/dnslb/web.php', ['logger' => $psrLogger]);   // logger 可选
// 或直接用配置数组：Dnslb::fromConfigArray($configArray, $baseDir)，$baseDir 是配置中相对路径的基准目录
```

| 方法 | 返回 | 说明 |
|---|---|---|
| `tick(bool $dryRun = false)` | `bool` | 每分钟调度：生命周期、自动修复、扩缩容、DNS、通知、心跳。上一个 tick 未结束时返回 false |
| `health(int $duration = 55, bool $once = false, bool $dryRun = false)` | `int` | 每分钟调度：每 `health_check.interval` 秒一轮健康检查，返回完成的轮数 |
| `status()` | `array` | 各池、节点状态和最近事件（只读本地状态库），结构见 `Operations\StatusReport` |
| `check()` | `CheckReport` | 校验配置和外部服务（只读）。`items` 为检查项（`status` 为 ok / warn / fail、`name`、`message`），`passed()` 表示没有失败项 |
| `takeover(bool $dryRun = false, ?string $name = null)` | `SyncResult` | 无中断地接管对外域名上的现有记录。多个域名时默认处理所有区域，传 `$name` 只接管其中一个。`changes` 为变更列表（`describe()` 可读描述），`changeIds` 为 Route 53 变更 ID（Cloudflare 为空）。状态库是新建的、tick 还没有接管云上现有的机器时抛出 `OperationException` |
| `scale(string $pool, int $delta, bool $dryRun = false)` | `ScaleResult` | 手动扩缩容。`requested` / `allowed`（受 min / max 限制后的台数，缩容后剩下的健康节点也不少于 min）、`created` / `failed` / `drained` 为节点列表 |
| `drain(string $nodeId, bool $dryRun = false)` | `Node` | 立即从 DNS 摘除并排空指定节点 |
| `replace(string $nodeId, bool $dryRun = false)` | `Node` | 先建替补（返回替补节点），上线后排空指定节点 |
| `rollout(?string $pool = null, int $batch = 1, bool $dryRun = false)` | `RolloutResult` | 发布新版本：用新机器逐台替换现有节点，由之后的 tick 逐步完成（见下方「发布新版本」）。`nodes` 为池 => 待替换节点，`warnings` 为需要注意的情况 |
| `cancelRollout(?string $pool = null)` | — | 停止发布；已开始的替换继续完成，其余旧节点保持不变 |
| `pause(?string $pool = null)` / `resume(?string $pool = null)` | — | 暂停 / 恢复自动增删机器（维护时用；健康检查和 DNS 摘除照常）。`resume` 同时解除连续启动失败造成的自动暂停；`$pool` 为 null 时作用于所有池 |
| `rebuildState(bool $dryRun = false)` | `RebuildResult` | 根据云上实例和 DNS 记录补充状态库中缺失的节点，并记录 `state_rebuilt` 事件。仍在 DNS 中且实例在运行的恢复为在线（`restored`）；其余带本服务标签的实例不写入状态库（`unmanaged`），留给孤儿巡检；`missing` 为 DNS 中有记录、云上找不到实例的节点 ID（`mostlyMissing()` 为 true 时多半是凭证或配置的问题）；`warnings` 为需要确认的情况。无法确认现有机器时什么都不写（`complete` 为 false）：读不到 DNS 记录、有云厂商的实例列不出来，或同一个节点 ID 有两台可以接管的实例。状态库是新建的时 tick 会自动做同样的事（见「注意事项」），从旧备份恢复状态库后才需要手动调用 |
| `cleanupOrphans(bool $dryRun = true, ?array $only = null)` | `OrphanCleanupResult` | 删除孤儿实例：云上带本服务标签、但连续 15 分钟没有节点引用的实例（tick 每 10 分钟检查并告警，`status()` 的 `orphans` 中列出）。**默认只预览**，`orphans` 为将要删除的孤儿；传 false 删除，`terminated` / `failed` 为结果。删除时会重新认定一次孤儿，预览之后才满 15 分钟的也在其中：把预览得到的 ID 传给 `$only`，就只处理确认过的这一批，其余列在 `skipped`。节点仍在 DNS 中（状态库里却没有这个在线节点）、或读不到 DNS 记录时不删除，列在 `skipped`（实例 ID => 原因）。状态库从备份恢复后先 `rebuildState()`，不要直接删除。没有节点引用的弹性 IP（`orphan_address` 告警）也在这里释放：条目的 `isAddress()` 为 true，`instanceId` 是它的 allocation ID；仍关联着实例的弹性 IP 只有在该实例也于本次删除时才释放，否则列在 `skipped` |
| `app()` | `Application` | 底层组件（高级用法），例如 `$lb->app()->nodes()->live()` |

- 节点对象（`Wcore\Dnslb\State\Node`）的常用属性：`nodeId`、`pool`、`state`、`provider`、`providerRegion`、`instanceId`、`ipv4`、`ipv6`、`lastError`。
- 参数错误抛出 `InvalidArgumentException`（例如池或节点不存在）；操作无法执行抛出 `Operations\OperationException`（例如节点不在线、替补建机失败）；外部服务异常原样抛出。
- 修改节点的方法持有 tick 锁，不会与 `tick()` 或其他手动操作同时执行（最多等 60 秒）。状态库是新建的时，这些方法和 tick 一样先接管云上现有的机器；还无法确认现有机器时抛出 `OperationException`，不执行操作。
- `$dryRun = true`：在状态库的内存副本上执行，云厂商写操作和 DNS 变更只记录日志，不修改任何东西。
- `logger` 可以是任意 PSR-3 风格的 logger，消息带 `[dnslb:<操作>]` 前缀；不传时按配置的 `log` 段输出到标准输出或文件。
- 每次调用都创建新的内部实例，`Dnslb` 对象可以在常驻进程中长期持有。
- 只能在一台机器上运行（锁和状态库都在本机），多台服务器部署时要固定在其中一台。

### 发布新版本

节点不在原地更新：新机器开机时自动部署"当前版本"（由 cloud-init / 你的部署脚本实现），dnslb 负责用新机器替换旧机器。

1. 发布流程先更新"当前版本"（例如镜像 tag），确认新开的机器能拿到新版本；
2. 调用 `$lb->rollout()`（或 `rollout('dallas')` 只发布一个池，`rollout(null, 2)` 每个池同时替换 2 台）。

调用时池中已有的节点（包括尚未上线的）都标记为旧版本，之后每次 tick：

- 每个池同时最多替换 `batch` 台：先建替补，替补通过健康检查上线后才排空旧节点，在线节点数不会减少，替补不占 `max` 名额；
- 发布期间因扩容、自动修复新建的节点都是新版本，不会被替换；缩容优先排空旧节点；替换不会让扩缩容等待；
- 手动 `pause()` 或健康检查冻结时等待；
- 新版本有问题、新机器通不过健康检查时：连续 `autoheal.max_warmup_failures` 台未能上线后，该池自动暂停，发布停止并发送 CRITICAL 邮件，剩余旧节点继续服务。修复后先 `resume()` 再重新 `rollout()`；
- 全部旧节点下线后记录 `rollout_completed` 事件。进度见 `status()` 中池的 `rollout`（`total`、`remaining`、`replacing`），节点的 `outdated` 表示等待替换。

耗时约为"每个池的节点数 ÷ batch × 单台从建机到上线的时间"，旧机器在排空（`drain.max`）后才删除。发布进行中再次调用 `rollout()` 会重新开始，已替换上的节点也会再替换一次。健康检查是唯一的上线门槛，健康检查路径应能反映新版本是否可用。

### Laravel 示例

```php
// AppServiceProvider::register()
$this->app->singleton(Dnslb::class, function () {
    return Dnslb::fromConfigFile(config('services.dnslb.config'), ['logger' => Log::channel('dnslb')]);
});
```

```php
// app/Console/Commands/DnslbTick.php（health 同理，调用 $lb->health()）
class DnslbTick extends Command
{
    protected $signature = 'dnslb:tick {--dry-run}';

    public function handle(Dnslb $lb): int
    {
        return $lb->tick((bool) $this->option('dry-run')) ? 0 : 1;
    }
}
```

```php
// 调度：health 每次运行约 55 秒，必须 runInBackground()，否则会阻塞同一分钟的其他任务。
// 两个命令自带进程锁，不需要 withoutOverlapping()。
$schedule->command('dnslb:tick')->everyMinute()->runInBackground();
$schedule->command('dnslb:health')->everyMinute()->runInBackground();
```

```php
// 手动扩缩容，例如 php artisan dnslb:scale dallas 1
class DnslbScale extends Command
{
    protected $signature = 'dnslb:scale {pool} {delta} {--dry-run}';

    public function handle(Dnslb $lb): int
    {
        $result = $lb->scale($this->argument('pool'), (int) $this->argument('delta'), (bool) $this->option('dry-run'));
        if ($result->allowed !== $result->requested) {
            $this->warn("受 min / max 限制，只执行 {$result->allowed} 台");
        }
        foreach ($result->created as $node) {
            $this->info("已创建 {$node->nodeId}（{$node->provider}/{$node->providerRegion}）");
        }
        foreach ($result->failed as $node) {
            $this->error("建机失败：{$node->lastError}");
        }
        foreach ($result->drained as $node) {
            $this->info("排空 {$node->nodeId}");
        }
        return $result->failed === [] ? 0 : 1;
    }
}
```

```php
// 替换单个节点，例如 php artisan dnslb:replace web-dallas-k3m9xa（节点 ID 见 status()）
// 只能替换在线（in_service）的节点；调用只负责建替补，之后由 tick 完成：替补上线后排空旧节点。
// 替补没能上线时旧节点恢复为在线，并记录 replace_failed 事件，需要再调用一次
class DnslbReplace extends Command
{
    protected $signature = 'dnslb:replace {node} {--dry-run}';

    public function handle(Dnslb $lb): int
    {
        $old = $this->argument('node');
        try {
            $new = $lb->replace($old, (bool) $this->option('dry-run'));
        } catch (\InvalidArgumentException | OperationException $e) {
            $this->error($e->getMessage());   // 节点不存在 / 不在线 / 替补建机失败
            return 1;
        }
        $this->info("已创建替补 {$new->nodeId}（{$new->provider}/{$new->providerRegion}），上线后自动排空 {$old}");
        return 0;
    }
}
```

```php
// 发布新版本，例如在发布流程更新版本号之后执行 php artisan dnslb:rollout
class DnslbRollout extends Command
{
    protected $signature = 'dnslb:rollout {pool?} {--batch=1} {--dry-run}';

    public function handle(Dnslb $lb): int
    {
        $result = $lb->rollout($this->argument('pool'), (int) $this->option('batch'), (bool) $this->option('dry-run'));
        foreach ($result->nodes as $pool => $nodes) {
            $this->info("池 {$pool}：" . count($nodes) . ' 台节点待替换');
        }
        foreach ($result->warnings as $warning) {
            $this->warn($warning);
        }
        return 0;
    }
}
```

```php
// 状态
foreach ($lb->status()['pools'] as $pool) {
    $this->line("池 {$pool['name']}" . ($pool['latency_region'] ? "（{$pool['latency_region']}）" : ''));
    $this->table(['节点', '状态', 'IPv4', 'v4', 'v6'], array_map(fn ($n) => [
        $n['node_id'], $n['state'], $n['ipv4'], $n['v4_healthy'] ? 'up' : 'down', $n['v6_healthy'] ? 'up' : 'down',
    ], $pool['nodes']));
}
```

```php
// takeover：先预览，确认后再提交
foreach ($lb->takeover(true)->changes as $change) {
    $this->line($change->describe());
}
if ($this->confirm('确认切换 DNS？')) {
    $result = $lb->takeover();
    $this->info('已提交：' . implode(', ', $result->changeIds));
}
```

```php
// 孤儿实例、孤儿弹性 IP（收到 orphan_instance / orphan_address 告警后）：先预览，确认后再删除
$preview = $lb->cleanupOrphans();
foreach ($preview->orphans as $orphan) {
    $kind = $orphan->isAddress() ? '弹性 IP' : '实例';
    $this->line("{$kind} {$orphan->provider}/{$orphan->region} {$orphan->instanceId}（节点 ID {$orphan->nodeId}）");
}
foreach ($preview->skipped as $instanceId => $reason) {
    $this->warn("{$instanceId} 不会删除：{$reason}");
}
if ($preview->orphans !== [] && $this->confirm('确认删除这些实例、释放这些弹性 IP？')) {
    // 只删除刚才列出的这些：删除时会重新认定孤儿，确认期间才满 15 分钟的留到下一次预览
    $result = $lb->cleanupOrphans(false, array_column($preview->orphans, 'instanceId'));
    foreach ($result->failed as $instanceId => $error) {
        $this->error("{$instanceId} 删除失败：{$error}");
    }
}
```

## 配置参考

| 配置 | 默认值 | 说明 |
|---|---|---|
| `dns.provider` | route53 | `route53`：按延迟就近；`cloudflare`：所有池的节点轮询（需要 `cloudflare.api_token`，池不配置 `latency_region`） |
| `dns.zone_id` / `dns.name` | 必填（或用 `dns.zones`） | 托管区域 ID 和对外域名（可以是通配符） |
| `dns.zones` | — | 多个域名：`[['zone_id' => ..., 'name' => ..., 'pool_domain' => ...], ...]`，所有区域发布同一批节点。不能与 `dns.zone_id` / `dns.name` / `dns.pool_domain` 同时使用 |
| `dns.ttl` | 60 | 节点记录 TTL。Cloudflare 代理记录固定为自动，仅 DNS 时最小 60（企业版 30） |
| `dns.ipv6` | false | 全局 IPv6 开关；开启后每个节点都必须有 IPv6，探测机也必须有 IPv6 出口。Cloudflare 代理模式下客户端始终可用 IPv6 访问边缘，节点不需要 IPv6 |
| `dns.pool_routing` | multivalue | 仅 Route 53。`multivalue`：每次返回最多 8 个 IP，客户端可自行重试；`weighted`：按 `launch[].weight` 加权，每次返回 1 个 |
| `dns.pool_domain` | `{pool}.pool.<name>`（通配符时 `{pool}.dnslb-pool.<base>`） | 仅 Route 53。池记录名，必须专用于 dnslb；多个域名时写在各区域中，不能重复 |
| `dns.proxied` | true | 仅 Cloudflare。`true`：代理（橙云）；`false`：仅 DNS（灰云） |
| `health_check.interval` | 10 | 每轮间隔（秒） |
| `health_check.fall` / `rise` | 3 / 2 | 连续失败多少次摘除 / 连续成功多少次加回 |
| `health_check.global_freeze_ratio` | 0.5 | 同一轮超过该比例的在线节点失败时冻结，不摘除任何节点。只有 1 台在线节点时不判断 |
| `health_check.pool_failover_after` | 180 | 仅 Route 53：整池故障持续多久后撤下该区域，流量转到其他区域，撤下时记录 `pool_withdrawn` 事件（不发邮件，`status()` 的最近事件中可见）。Cloudflare 下整池故障时直接撤下，由其他池承接 |
| `warmup.timeout` | 900 | 从建机到上线的最长时间。超时的 EC2 节点在删除前保存串口输出（cloud-init 日志，最近约 64 KB）到状态库旁边的 `<state>.console/`，只保留最近 50 份（文件权限 0600，可能含开机脚本打印的敏感信息），`warmup_timeout` 事件中带文件路径；Linode 没有对应接口 |
| `drain.min` / `drain.max` | 300 / 1800 | 排空时间，从确认节点已不在 DNS 中时算起：配置了 `drain.idle` 时，过了 min 且流量低于阈值即可删除；否则等满 max |
| `autoheal.unhealthy_for` | 300 | 在线节点持续不健康多久后替换 |
| `autoheal.max_unhealthy_ratio` | 0.5 | 所有在线节点中不健康比例超过此值视为系统性故障，只告警不替换。只有 1 台在线节点时不判断 |
| `autoheal.max_replacements_per_hour` | 5 | 每小时自动替换上限 |
| `autoheal.max_warmup_failures` / `pause_for` | 3 / 3600 | 连续多少台新节点未能上线就暂停该池建机，以及暂停多久 |
| `scaling.step` | 1 | 每次扩容台数（缩容固定每次 1 台，速度由 `cooldown_in` / `sustain` 决定） |
| `scaling.sustain` | 300 | 指标持续超过阈值多久才动作 |
| `scaling.cooldown_out` / `cooldown_in` | 600 / 900 | 扩容冷却 / 缩容冷却（距上次任何扩缩容） |
| `scaling.settle` | 300 | 节点上线后的稳定期（秒）：期间该节点不计入指标和 `min_coverage`，扩容或补足 `min` 新建的节点还会让该池暂缓扩缩容（发布、自动修复的替补不暂缓）。建议不小于 `rate()` 窗口 + tick 间隔 + DNS TTL；0 表示关闭 |
| `scaling.min_coverage` | 0.5 | 有指标数据的在线节点比例低于此值时不做决策 |
| `notify.throttle` | 3600 | 同一告警最小发送间隔。恢复通知不受限制：已发出的告警恢复时一定会收到恢复通知，之后再次故障立即告警 |

池可以用 `pools.<池>.scaling` 覆盖全局 `scaling` 的任意项；把某个指标设为 `null` 可在该池禁用它。

## 注意事项

- **DNS 负载均衡生效慢**：新节点只能接到新解析的流量，已缓存 IP 的客户端在 TTL 内（部分运营商 DNS 更久）仍访问旧节点。扩容要留出冷却时间，缩容依靠排空期覆盖缓存。
- **单探测点**：健康检查只从控制器一个位置发起。金丝雀地址检测探测机自身网络，全局冻结防止探测机线路问题导致大面积误摘；代价是同一轮超过半数节点真实故障时，故障节点会留在 DNS 中，需要人工介入（见下方「后续迭代」）。
- **单节点服务**：整个服务只有 1 台在线节点时，比例保护没有意义（任何故障都是 100%），因此不冻结、也不判定为系统性故障。节点故障时记录保留（没有其他节点可切），持续 `autoheal.unhealthy_for` 后建替补，替补上线后再排空旧节点。探测机到节点的线路故障也会触发替换：替补通常同样通不过检查，旧节点保留在 DNS 中；连续 `max_warmup_failures` 台失败后该池暂停建机并告警。2 台及以上时照常保护（两台同时故障仍会冻结）。
- **实例被停止或删除**（控制台关机、宿主机故障等）：在线节点视为丢失，立即从 DNS 摘除并建替补（`node_lost` 告警）。已停止的实例确认摘除后再保留 `drain.max` 才删除，避免公网 IP 释放后被分配给别人时，缓存了旧记录的用户访问到别人的机器（EC2 停机时自动分配的公网 IPv4 已经释放，只有 IPv6 受保护；使用弹性 IP 的节点停机后地址仍然保留，IPv4 也受保护）。需要维护时用 `drain()`，不要直接关机。
- **弹性 IP**（launch 的 `elastic_ip`，仅 EC2）：
  - 顺序是先申请弹性 IP、再建机、实例 running 后关联。申请不到（最常见的是配额用完，`AddressLimitExceeded`）时不会建这台机器，按建机失败处理：换 `launch` 里的下一种方式，都失败则计入连续失败并告警。
  - **配额**：AWS 默认每个区域只有 5 个弹性 IP。按该区域所有开启了 `elastic_ip` 的池的 `max` 之和，再加上发布、替换时临时多出的台数（替补先上线、旧节点后删除）申请提额。`check()` 会显示该区域已申请的数量。
  - pending 的实例不能关联弹性 IP，所以建机时会等实例 running（通常 10 ~ 20 秒，每新建一台 tick 就多等这么久）；40 秒还没 running 时先返回，由之后的 tick 关联。关联之前机器没有公网 IPv4，开机脚本的外网请求会等到关联完成。
  - 节点删除时自动释放它的弹性 IP；暂时释放不了（例如实例还在删除中）时节点保持 `terminating`，每个 tick 重试，超过 10 分钟发 `address_release_failed` 告警（多半是 IAM 权限不足）。
  - 只对新建的节点生效：打开开关后已在线的节点仍用原来的公网 IP，需要换成弹性 IP 时用 `rollout()` 逐台替换；关闭开关后，已经在用弹性 IP 的节点继续使用，删除时照常释放。
  - 没人管的弹性 IP（换建机方式、进程中途退出等情况留下的）由孤儿巡检发现并告警（`orphan_address`），用 `cleanupOrphans()` 确认后释放，不会自动释放。
  - 费用与自动分配的公网 IPv4 相同（按小时计费），没有关联到运行中实例的弹性 IP 同样收费。
- **IMDSv2**：EC2 实例强制使用 IMDSv2，cloud-init 脚本读取实例元数据时需要先申请令牌。
- **按指标不会缩容到 0 台**：缩容前会预测剩余节点的负载，剩 0 台时预测不成立。
- **容量到顶**：已达到 max 而指标仍持续超过扩容阈值时，发出 `scale_at_max` 告警（每个池每小时最多一次），需要人来决定调大 max 还是换用更大的机型。
- **节点上报指标**必须带 `node_id` 标签。查询返回同一节点多条序列，或序列缺少 `node_id` 标签时，该指标视为不可用，不做决策。
- **从 `dns.zones` 删除区域**（修改 `dns.name` 也一样）：dnslb 只管理配置中的区域，删掉的区域里的记录不会被清理，会一直指向当时的节点 IP。这些节点之后被删除时，dnslb 不会等它们从这个区域摘除，IP 被云厂商回收、分配给别人后，缓存或仍在解析这些记录的用户会访问到别人的机器。所以要先手动删除这个区域里 dnslb 的记录（或先把这个名称切到别处），再从配置中删除：
  - Route 53：先删对外名称下 SetIdentifier 以 `dnslb-` 开头的 latency 记录，再删池记录名（`pool_domain`）下 SetIdentifier 以 `<服务名>-` 开头的记录。
  - Cloudflare：删对外名称下备注以 `dnslb node <服务名>-` 开头的记录。
- **状态库丢失 / 更换控制器机器**：状态库不需要备份或迁移。库是新建的时（文件不存在），tick 先按标签列出云上本服务的实例，并读取 DNS 记录：
  - 仍在 DNS 中、实例在运行（或启动 / 重启中）、池在配置中的，恢复为在线节点，健康检查和扩缩容照常继续；不会按 `min` 重新建一批，已发布的记录不删除。完成后发出 `state_adopted` 通知。只用 IPv4、池内多值路由（默认）时 DNS 完全不变；开启 `dns.ipv6` 时，当时某个协议族已被摘除的节点会先被重新发布，等健康检查再次摘除；`pool_routing` 为 `weighted` 且同一机房配了不同权重的建机方式时，权重按第一种方式恢复。
  - 其余带本服务标签的实例不接管也不删除，约 20 分钟后由孤儿巡检告警，确认后用 `cleanupOrphans()` 处理。包括：当时正在预热、排空、作为替补还没上线的；在线但当时因健康检查不通过已被摘出 DNS 的（被整池撤下的池整池如此，池随后按 `min` 补建）；已停止的；池已从配置删除的。
  - DNS 中有记录、云上找不到实例的节点（控制器停摆期间被删除的），记录之后从 DNS 摘除（没有其他节点可以发布时保留到新节点上线）。
  - **拦不住的情况**：云厂商的列表调用成功、但没有返回这些机器。原因可能是凭证属于另一个账号或权限受限的子用户（例如 Linode 令牌），或配置的 `launch` 里少了它们所在的机房。这和"实例已被删除"分不出来：这些节点会被摘除，池按 `min` 重建，机器仍在运行却无人管理，也没有孤儿告警。找不到的节点多于找到的时，`state_adopted` 记为严重告警并写明这种可能。计划内迁移时，在新机器上启动调度之前先运行 `check()`，核对各云厂商账号"当前 N 台属于本服务"的数字。
  - 无法确认现有机器时什么都不做：不建机、不同步 DNS，现有记录保持不变，记录 `state_adoption_blocked` 严重告警，每个 tick 重试；期间 tick 不发心跳、health 不探测，`takeover()` 和修改节点的方法拒绝执行。事件每 30 分钟记录一次，邮件另受 `notify.throttle` 限频（默认每小时一封）。有三种情况：
    - 读不到 DNS 记录，或有云厂商的实例列不出来（接口报错，例如密钥无效）：修好密钥即可。确实不再使用的云厂商可以从 `launch` 配置中删除，但它上面仍在 DNS 中的节点会被当作实例已删除、从 DNS 摘除。
    - 同一个节点 ID 有两台可以接管的实例（换建机方式时多建的一台还没有清理）：告警里列出两台和各自的 IP，对照 DNS 记录，删除不在 DNS 中的那台之后自动继续。
    - 写入状态库失败：不会留下只写了一部分的状态库，下一个 tick 重试。
  - 恢复不了的内容：冷却时间、暂停状态（`pause()`）、发布进度、排空计时、事件历史，以及各协议族的健康状态、整池故障计时和全局冻结标记（这三项由健康检查重新得出）。发布到一半时丢失状态库，需要重新 `rollout()`。
  - 计划内更换机器时，**先停掉旧机器上的调度，再启动新机器**：两台控制器各用一份状态库同时运行，会互相把对方的节点从 DNS 中删掉。旧机器只是暂时失联的话，恢复后调度可能自己重新启动，要确认它已经停掉。
  - 已有的状态库（包括从旧备份恢复的）不会触发自动接管。从备份恢复时按这个顺序：停掉 tick 和 health 的调度 → 恢复文件 → `rebuildState()` → 启动调度。不停调度的话，备份之后创建的节点会先被从 DNS 摘掉，之后再运行 `rebuildState()` 也接不回来（它们成为孤儿，池另行补建）。
- **改名或替换全部池**：建议先加新池，新节点上线后再删旧池。一次换掉全部池也不会断解析：没有可以发布的节点时，对外名称保留现有记录（发出 `dns_empty_held` 告警），旧节点继续服务到新节点上线后再切换。反过来，删掉全部池并不会让域名下线，记录和旧机器会一直保留，下线整个服务需要手动删除记录（删除后收到 `dns_empty_released`，排空开始计时，之后删除机器）。

使用 Cloudflare 时：

- **不区分区域**：用户被随机分配到任一池的节点。开启代理时，Cloudflare 边缘随机选择节点回源，与用户所在区域无关。
- **接管域名之前丢失状态库**：对外名称上还有别人的记录、尚未 `takeover()` 时，Cloudflare 上没有任何本服务的记录（Route 53 这时已经有池记录）。新建的状态库因此一台都接管不了：各池按 `min` 重新建机，原来那批成为孤儿等待清理。它们这时不接流量，没有访问影响。
- **代理模式下 DNS 缓存不再是问题**：客户端解析到的是 Cloudflare 的地址，摘除节点几秒内在边缘生效，`drain` 可以设得短一些（例如 60 ~ 300 秒）。仅 DNS 模式与 Route 53 一样受客户端缓存影响。
- **节点侧配置**（代理模式）：防火墙放行 [Cloudflare 的 IP 段](https://www.cloudflare.com/ips/)（以及控制器的健康检查），真实客户端 IP 从 `CF-Connecting-IP` 头读取；SSL/TLS 加密模式建议用 Full (strict)，节点证书需覆盖对外域名。代理只支持 HTTP/HTTPS 的标准端口（443、8443、80、8080 等）。
- **记录数量**：免费版 2024-09 之后添加的区域最多 200 条记录，每个节点占 1 ~ 2 条（A / AAAA）。
- **IPv6 地址**按规范形式比较（例如 `2001:DB8:0::2` 与 `2001:db8::2` 视为同一地址）。

## 开发

```bash
composer install
vendor/bin/phpunit
# PHP 7.4 上测试（需要 pdo_sqlite）
docker run --rm -v "$PWD":/app -w /app php:7.4-cli vendor/bin/phpunit
```

`tools/verify-route53.php` 和 `tools/verify-cloudflare.php` 在真实环境中用临时名称验证记录结构与同步逻辑（会自动清理，只操作没有现有记录的测试名称）。凭证读取环境变量 `AWS_KEY`、`AWS_SECRET`、`CF_TOKEN`，未设置时读取仓库根目录的 `.env`（已在 `.gitignore` 中）：

```bash
php tools/verify-route53.php --zone <ZoneId> --domain '*.dnslb-verify.example.com'
php tools/verify-cloudflare.php --zone <区域 ID> --domain '*.dnslb-verify.example.com'
# 多个区域：--zone / --domain 按顺序成对重复，每项检查在每个区域分别验证
php tools/verify-route53.php --zone <ZoneId> --domain '*.dnslb-verify.example.com' --zone <ZoneId2> --domain '*.dnslb-verify.example.net'
```

Cloudflare 的验证使用通配符名称时，还会通过 DoH（Cloudflare，无法访问时改用 Google）解析新的子域名，确认代理记录解析到 Cloudflare 边缘、仅 DNS 记录解析到节点地址。

## 后续迭代

- **目标跟踪扩缩容模式**：第一版只支持固定步长（每次扩容 `step` 台，每次缩容 1 台）。后续增加目标跟踪模式，按 `ceil(当前台数 × 当前指标值 / 目标值)` 一次算出所需台数，并受每个池的 min/max 约束。
- **健康检查冻结优化**：目前同一轮超过 `global_freeze_ratio` 的在线节点失败就冻结，不摘除任何节点，直到比例回落；计算时也包含已被摘除的节点，故障逐个累积超过阈值时同样会冻结，之后新故障的节点会留在 DNS 中。可改进为：只统计本轮新出现的失败（原本健康的节点），并增加 `freeze_max`（例如 300 秒），金丝雀可达且冻结超时后视为真实故障、恢复正常摘除。
- **多探测点投票**：第一版健康检查只有控制器一个探测点，可能因探测机到某区域的网络问题误判。后续支持多台探测机各自探测、汇总结果投票决定节点健康状态。

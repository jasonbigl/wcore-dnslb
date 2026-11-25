<?php

namespace Wcore\Dnslb\State;

/**
 * 简单键值存储，例如全局冻结状态。
 */
final class Meta
{
    /**
     * 新建的状态库带这个键（建库时写入，见 Database）：还没有确认云上是否有本服务的机器。
     * 接管完成后删除（见 Lifecycle\StateAdopter）；已有的库升级后没有这个键。
     */
    public const ADOPTION_PENDING = 'adoption_pending';

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function get(string $key): ?string
    {
        $row = $this->db->fetchOne('SELECT value FROM meta WHERE key = ?', [$key]);
        return $row === null ? null : $row['value'];
    }

    public function set(string $key, string $value): void
    {
        $this->db->execute('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)', [$key, $value]);
    }

    public function delete(string $key): void
    {
        $this->db->execute('DELETE FROM meta WHERE key = ?', [$key]);
    }
}

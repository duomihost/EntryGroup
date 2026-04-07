<?php

namespace Plugin\EntryGroup\Services;

use Illuminate\Support\Facades\Redis;

class RedisConnection
{
    private $redis;
    private int $db;

    public function __construct(int $db = 3)
    {
        $this->db = $db;
        $this->connect();
    }

    private function connect(): void
    {
        // 获取Redis连接并切换到指定DB
        $this->redis = Redis::connection()->client();
        $this->redis->select($this->db);
    }

    public function getClient()
    {
        return $this->redis;
    }

    /**
     * 确保连接到正确的DB
     */
    public function ensureDb(): void
    {
        $this->redis->select($this->db);
    }

    /**
     * 获取当前DB编号
     */
    public function getDb(): int
    {
        return $this->db;
    }
}


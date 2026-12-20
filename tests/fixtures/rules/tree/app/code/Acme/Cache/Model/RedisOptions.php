<?php
namespace Acme\Cache\Model;

// Runtime values from PHP variables cannot be judged statically: no m249.redis-database hit.
class RedisOptions
{
    public function build(int $database): array
    {
        return ['type' => 'redis', 'database' => $database, 'db' => $this->defaultDb()];
    }

    private function defaultDb(): int
    {
        return 0;
    }
}

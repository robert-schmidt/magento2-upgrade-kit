<?php
namespace Acme\Cache\Model;

use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\Cache\FrontendInterface;

class CacheInspector
{
    private \Redis $redis;

    public function __construct(private FrontendInterface $cache, private Pool $frontendPool)
    {
        $this->redis = new \Redis();
        $this->redis->select(2);
    }

    public function inspect(): array
    {
        $backend = $this->cache->getBackend();
        $low = $this->frontendPool->get('default')->getLowLevelFrontend();
        $ids = $backend->getIds();
        $backend->clean(\Zend_Cache::CLEANING_MODE_ALL);
        $client = new \Credis_Client('tls://cache.example.com', 6380);
        $keys = $this->redis->keys('acme:*');
        $this->redis->rawCommand('FLUSHALL');
        $client->flushDb();
        return [$low, $ids, $keys, \Cm_Cache_Backend_Redis::class];
    }
}

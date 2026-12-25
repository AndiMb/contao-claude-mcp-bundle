<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Mcp;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

final class Throttle
{
    public function __construct(#[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache)
    {
    }

    public function hit(string $name, string $key, int $perMinute): void
    {
        $factory = new RateLimiterFactory(
            ['id' => 'claude_mcp_'.$name, 'policy' => 'fixed_window', 'limit' => $perMinute, 'interval' => '1 minute'],
            new CacheStorage($this->cache),
        );

        if (!$factory->create(hash('sha256', $key))->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(60, 'Zu viele Anfragen. Bitte eine Minute warten.');
        }
    }
}

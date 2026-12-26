<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Cron;

use AndiMb\ContaoClaudeMcpBundle\Mcp\ActivityLog;
use AndiMb\ContaoClaudeMcpBundle\Mcp\TokenStore;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;

/** Entfernt abgelaufene Schlüssel und alte Protokolleinträge. */
#[AsCronJob('daily')]
final class PurgeCron
{
    public function __construct(private readonly TokenStore $tokens, private readonly ActivityLog $log)
    {
    }

    public function __invoke(): void
    {
        $this->tokens->purge();
        $this->log->purge();
    }
}

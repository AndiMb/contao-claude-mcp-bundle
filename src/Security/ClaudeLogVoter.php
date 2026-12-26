<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Security;

use Contao\BackendUser;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/** Im Claude-Protokoll darf, wer kein Administrator ist, nur eigene Einträge öffnen. */
final class ClaudeLogVoter implements VoterInterface
{
    public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
    {
        if (!$subject instanceof ReadAction || !\in_array(ContaoCorePermissions::DC_PREFIX.'tl_claude_mcp_log', $attributes, true)) {
            return self::ACCESS_ABSTAIN;
        }

        $user = $token->getUser();
        $owner = $subject->getCurrent()['username'] ?? null;

        // Ohne einzelnen Eintrag geht es um die Liste, dort filtert das DCA
        if (null === $owner || !$user instanceof BackendUser || $user->isAdmin || $owner === $user->username) {
            return self::ACCESS_ABSTAIN;
        }

        return self::ACCESS_DENIED;
    }
}

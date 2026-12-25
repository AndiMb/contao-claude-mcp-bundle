<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\EventListener;

use Contao\CoreBundle\Event\MenuEvent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Menüpunkt „Claude-Zugang“ im Backend unter System, nur für Administratoren. */
#[AsEventListener(priority: -10)]
final class ClaudeMenuListener
{
    public function __construct(private readonly Security $security, private readonly UrlGeneratorInterface $urls, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(MenuEvent $event): void
    {
        $tree = $event->getTree();

        if ('mainMenu' !== $tree->getName() || !$this->security->isGranted('ROLE_ADMIN') || !$system = $tree->getChild('system')) {
            return;
        }

        $system->addChild(
            $event->getFactory()->createItem('claude-mcp')->setLabel($this->translator->trans('menu', [], 'ContaoClaudeMcp'))->setUri($this->urls->generate('claude_mcp_manage'))
                ->setLinkAttribute('class', 'navigation')->setExtra('translation_domain', false),
        );
    }
}

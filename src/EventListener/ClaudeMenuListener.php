<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\EventListener;

use AndiMb\ContaoClaudeMcpBundle\Controller\ClaudeManageController;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ClaudeLink;
use Contao\CoreBundle\Event\ContaoCoreEvents;
use Contao\CoreBundle\Event\MenuEvent;
use Knp\Menu\Util\MenuManipulator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Menüpunkt „Claude-Zugang“ für alle, die Claude verbinden dürfen, und der Knopf „Claude“ in der Kopfzeile. */
#[AsEventListener(ContaoCoreEvents::BACKEND_MENU_BUILD, priority: -20)]
final class ClaudeMenuListener
{
    public function __construct(
        private readonly ClaudeLink $link,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function __invoke(MenuEvent $event): void
    {
        $tree = $event->getTree();
        $request = $this->requestStack->getCurrentRequest();

        if (!$request || !$this->link->canManage()) {
            return;
        }

        $page = $event->getFactory()->createItem('claude-mcp')->setLabel($this->translator->trans('menu', [], 'ContaoClaudeMcp'))->setUri($this->urls->generate('claude_mcp_manage'))->setExtra('translation_domain', false);

        if ('mainMenu' === $tree->getName() && $system = $tree->getChild('system')) {
            $page->setLinkAttribute('class', 'navigation')->setCurrent(ClaudeManageController::class === $request->attributes->get('_controller'));
            $system->addChild($page);
        }

        if ('headerMenu' !== $tree->getName()) {
            return;
        }

        // Redakteure haben oft keine Rubrik „System“, das Benutzermenü aber immer
        $tree->getChild('submenu')?->addChild($page);

        if ($url = $this->link->backend($request)) {
            $button = $event->getFactory()->createItem('claude')->setLabel('Claude')->setUri($url)->setExtra('translation_domain', false)
                ->setLinkAttribute('title', $this->translator->trans('button.title', [], 'ContaoClaudeMcp'))->setLinkAttribute('target', '_blank')->setLinkAttribute('rel', 'noopener noreferrer');
            $tree->addChild($button);
            (new MenuManipulator())->moveToPosition($button, max(0, $tree->count() - 4));
        }
    }
}

<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\EventListener;

use AndiMb\ContaoClaudeMcpBundle\Mcp\ClaudeLink;
use Contao\PageModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Knopf „Claude“ in der Frontend-Vorschau. Besucher sehen ihn nie: Er erscheint nur unter der Vorschau-Adresse und mit Backend-Anmeldung. */
#[AsEventListener(priority: -10)]
final class PreviewButtonListener
{
    public function __construct(private readonly ClaudeLink $link, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        $page = $request->attributes->get('pageModel');

        if (
            !$event->isMainRequest() || !$request->attributes->get('_preview', false) || 'frontend' !== $request->attributes->get('_scope') || !$page instanceof PageModel
            || $request->isXmlHttpRequest() || !$response->isSuccessful() || !str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')
        ) {
            return;
        }

        $content = (string) $response->getContent();
        $end = strripos($content, '</body>');

        if (false === $end || !$url = $this->link->preview((int) $page->id)) {
            return;
        }

        // Ohne Skript und ohne style-Attribut, damit eine Content-Security-Policy der Website nicht im Weg ist
        $button = \sprintf('<p class="claude-mcp-preview"><a href="%s" target="_blank" rel="noopener noreferrer">Claude: %s</a></p>', htmlspecialchars($url, ENT_QUOTES), htmlspecialchars($this->translator->trans('button.title', [], 'ContaoClaudeMcp'), ENT_QUOTES));
        $response->setContent(substr($content, 0, $end).$button.substr($content, $end));
    }
}

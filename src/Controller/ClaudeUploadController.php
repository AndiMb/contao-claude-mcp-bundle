<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Controller;

use AndiMb\ContaoClaudeMcpBundle\Mcp\Access;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ActivityLog;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Config;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ContentService;
use AndiMb\ContaoClaudeMcpBundle\Mcp\FileService;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Throttle;
use AndiMb\ContaoClaudeMcpBundle\Mcp\TokenStore;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ToolError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Kurzlebige Upload-Seite: der Nutzer schickt Fotos direkt an die Website statt durch den Chat. */
final class ClaudeUploadController
{
    private const MAX_FILES = 40;

    public function __construct(
        private readonly Config $config,
        private readonly TokenStore $tokens,
        private readonly Throttle $throttle,
        private readonly FileService $files,
        private readonly ContentService $content,
        private readonly Access $access,
        private readonly ActivityLog $log,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/claude-mcp/upload/{token}', name: 'claude_mcp_upload', requirements: ['token' => 'cmcp_up_[A-Za-z0-9_-]{43}'], defaults: ['_token_check' => false], methods: ['GET', 'POST'], priority: 100)]
    public function __invoke(Request $request, string $token): Response
    {
        $this->throttle->hit('upload', (string) $request->getClientIp(), 120);

        if (!$this->config->isEnabled() || !$this->config->isOwnHost($request) || !$row = $this->tokens->find('up', $token)) {
            throw new NotFoundHttpException('Der Link ist abgelaufen.');
        }

        $locale = $request->getPreferredLanguage(['en', 'de']) ?? 'en';
        $t = fn (string $key, array $params = []) => $this->translator->trans('upload.'.$key, $params, 'ContaoClaudeMcp', $locale);

        if ($request->isMethod('POST')) {
            try {
                $this->content->login((int) $row['user'], (string) ($row['data']['cred'] ?? ''));
            } catch (ToolError $e) {
                return new JsonResponse(['error' => $e->getMessage()], 403, ['Cache-Control' => 'no-store']);
            }

            if (!$this->access->can('write')) {
                return new JsonResponse(['error' => 'Das Recht zum Hochladen über Claude wurde entzogen.'], 403, ['Cache-Control' => 'no-store']);
            }

            $file = $request->files->get('file');

            if (!$file instanceof UploadedFile || !$file->isValid()) {
                return new JsonResponse(['error' => $t('missing')], 400);
            }

            if ($this->tokens->count((int) $row['id'], 1) > self::MAX_FILES) {
                return new JsonResponse(['error' => $t('limit', ['%max%' => self::MAX_FILES])], 429);
            }

            try {
                $stored = $this->files->store($file->getPathname(), $row['data']['folder'], $file->getClientOriginalName());
                $this->log->add((int) $row['user'], (string) $row['client'], 'upload', ['path' => $stored['path']], 'done');

                return new JsonResponse($stored);
            } catch (ToolError $e) {
                $this->log->add((int) $row['user'], (string) $row['client'], 'upload', ['folder' => $row['data']['folder']], 'rejected', $e->getMessage());

                return new JsonResponse(['error' => $e->getMessage()], 422);
            }
        }

        $css = 'body{font:17px/1.5 system-ui,sans-serif;background:#f3f5f2;color:#1d2a1f;margin:0;padding:24px}main{max-width:560px;margin:auto;background:#fff;border-radius:14px;padding:24px}h1{font-size:1.4rem;margin-top:0}label{display:block;border:2px dashed #25603a;border-radius:12px;padding:36px 16px;text-align:center;cursor:pointer}label:focus-within{outline:3px solid #7ab08c}input{width:100%;margin-top:12px;font:inherit}ul{padding:0;list-style:none}li{padding:8px 0;border-top:1px solid #dde;overflow-wrap:anywhere}';
        // Fotos werden schon auf dem Gerät verkleinert; das entfernt auch Aufnahmeort und Kameradaten
        $js = <<<'JS'
            const input=document.querySelector('input'),list=document.querySelector('ul');
            async function shrink(f){
              if(f.type!=='image/jpeg'&&!/\.hei[cf]$/i.test(f.name))return f;
              try{const b=await createImageBitmap(f,{imageOrientation:'from-image'}),s=Math.min(1,2560/Math.max(b.width,b.height)),c=document.createElement('canvas');
                c.width=Math.round(b.width*s);c.height=Math.round(b.height*s);c.getContext('2d').drawImage(b,0,0,c.width,c.height);
                const o=await new Promise(r=>c.toBlob(r,'image/jpeg',.9));return o?new File([o],f.name.replace(/\.\w+$/,'')+'.jpg',{type:'image/jpeg'}):f}catch(e){return f}}
            input.addEventListener('change',async()=>{const files=[...input.files];input.disabled=true;
              for(const f of files){const li=document.createElement('li');li.textContent=f.name+' …';list.append(li);
                try{const d=new FormData();d.append('file',await shrink(f));const r=await fetch(location.href,{method:'POST',body:d}),j=await r.json();
                  li.textContent=(r.ok?'✓ '+j.path+' ('+j.kb+' KB)':'✗ '+f.name+': '+j.error)}catch(e){li.textContent='✗ '+f.name+': '+document.body.dataset.fail}}
              input.value='';input.disabled=false});
            JS;
        $hash = static fn (string $s) => "'sha256-".base64_encode(hash('sha256', $s, true))."'";
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);

        return new Response(
            '<!DOCTYPE html><html lang="'.$locale.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'.$e($t('title')).'</title><style>'.$css.'</style></head><body data-fail="'.$e($t('fail')).'"><main><h1>'.$e($t('title')).'</h1><p>'.$e($t('target')).': <strong>'.$e($row['data']['folder']).'</strong><br>'.$e($t('until', ['%time%' => date('H:i', (int) $row['expires'])])).'</p><label>'.$e($t('choose')).'<input type="file" multiple accept="image/*,application/pdf,audio/*,video/mp4,video/webm,.vtt,.docx,.xlsx,.pptx,.odt,.ods"></label><ul aria-live="polite"></ul></main><script>'.$js.'</script></body></html>',
            200,
            [
                'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex',
                'Content-Security-Policy' => "default-src 'none'; style-src ".$hash($css).'; script-src '.$hash($js)."; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            ],
        );
    }
}

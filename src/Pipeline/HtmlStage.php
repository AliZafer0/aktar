<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Exception\RejectedException;
use Aktar\Sanitize\HtmlException;
use Aktar\Sanitize\HtmlSanitizer;

/**
 * HTML temizleme aşaması: `.html`/`.htm` uzantılı ya da imzası `text/html` olan dosya izin listesiyle
 * süzülür ve karantinadaki içeriğin yerine temiz belge yazılır. Öteki türlere dokunmaz.
 *
 *     $hat = (new Pipeline($config))->withStage(new HtmlStage());
 *     $hat = (new Pipeline($config))->withStage(new HtmlStage(['images' => 'none'], rejectDangerous: true));
 *
 * Varsayılan kip temizleyip kabul eder; atılanlar dosyanın notuna yazılır. `rejectDangerous` açıksa betik,
 * olay özniteliği ya da `javascript:` adresi gibi saldırı belirtisi taşıyan belge hiç alınmaz (`html_unsafe`).
 */
final class HtmlStage implements Stage
{
    private readonly HtmlSanitizer $sanitizer;

    /** @param array<string, mixed> $options HtmlSanitizer::DEFAULTS'taki anahtarlar */
    public function __construct(array $options = [], private readonly bool $rejectDangerous = false)
    {
        $this->sanitizer = new HtmlSanitizer($options);
    }

    public function name(): string
    {
        return 'html';
    }

    public function inspect(Inspection $inspection): void
    {
        if (!in_array($inspection->extension, ['html', 'htm'], true) && $inspection->type !== 'text/html') {
            return;
        }
        $bytes = file_get_contents($inspection->file->path);
        if ($bytes === false) {
            throw new \RuntimeException('karantinadaki HTML okunamadı');
        }
        try {
            $r = $this->sanitizer->sanitize($bytes);
        } catch (HtmlException $e) {
            throw new RejectedException(
                RejectedException::HTML_UNREADABLE,
                $e->kind === 'unreadable'
                    ? 'HTML belgesi okunamadı; dosya bozuk olabilir.'
                    : 'HTML belgesi işlenemeyecek kadar büyük ya da karmaşık. Belgeyi bölerek yükle.',
                $inspection->file->clientName,
                'html ' . $e->kind,
            );
        }
        if ($this->rejectDangerous && HtmlSanitizer::dangerous($r['removed'])) {
            throw new RejectedException(
                RejectedException::HTML_UNSAFE,
                'HTML belgesinde betik ya da etkin içerik var; bu belge alınmıyor. Belgeyi düz metin ya da PDF olarak yükle.',
                $inspection->file->clientName,
                'html: ' . HtmlSanitizer::describe($r['removed'], 20),
            );
        }
        $inspection->replaceContent($r['html']);
        $atilan = HtmlSanitizer::describe($r['removed']);
        $inspection->notes[$this->name()] = $atilan === '' ? 'HTML izin listesinden geçti; atılan bir şey yok.' : "HTML temizlendi; atılanlar: {$atilan}.";
    }
}

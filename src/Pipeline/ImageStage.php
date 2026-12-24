<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Sanitize\ImageSanitizer;
use Aktar\Sanitize\MetaScan;

/**
 * Görsel temizleme aşaması: imza aşamasının bulduğu tür bir raster görselse (JPEG, PNG, GIF, WebP, BMP,
 * AVIF) dosya GD ile yeniden kodlanır ve karantinadaki içeriğin yerine yazılır. Öteki türlere dokunmaz.
 *
 *     $hat = (new Pipeline($config))->withStage(new ImageStage(['jpeg_quality' => 85]));
 *
 * Neyin atıldığı (konum, EXIF, renk profili…) dosyanın notuna yazılır; kullanıcıya gösterilebilir.
 */
final class ImageStage implements Stage
{
    private readonly ImageSanitizer $sanitizer;

    /** @param array<string, mixed> $options ImageSanitizer::DEFAULTS'taki anahtarlar */
    public function __construct(array $options = [])
    {
        $this->sanitizer = new ImageSanitizer($options);
    }

    public function name(): string
    {
        return 'görsel';
    }

    public function inspect(Inspection $inspection): void
    {
        $type = $inspection->type;
        if ($type === null || !ImageSanitizer::supports($type)) {
            return;
        }
        $bytes = file_get_contents($inspection->file->path);
        if ($bytes === false) {
            throw new \RuntimeException('karantinadaki görsel okunamadı');
        }
        $r = $this->sanitizer->reencode($bytes, $type, $inspection->file->clientName);
        $inspection->replaceContent($r['bytes']);

        $note = 'Görsel yeniden kodlandı';
        if ($r['removed'] !== []) {
            $note .= '; atılanlar: ' . MetaScan::describe($r['removed']);
        }
        if ($r['orientation'] !== 1) {
            $note .= '; yön düzeltildi: ' . ImageSanitizer::ORIENTATION[$r['orientation']];
        }
        if ($r['first_frame_only']) {
            $note .= sprintf('. Hareketli görselin yalnız ilk karesi alındı (%d kareden).', $r['frames']);
        } else {
            $note .= '.';
        }
        $inspection->notes[$this->name()] = $note;
    }
}

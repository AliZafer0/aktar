<?php

declare(strict_types=1);

namespace Aktar\Ui;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Pipeline\Report;
use Aktar\Pipeline\Result;
use Aktar\Support\Bytes;

/**
 * Sürükle-bırak yükleme alanının HTML'i. Görünümü frontend/aktar.css verir.
 *
 * Bileşen JavaScript olmadan da eksiksiz çalışır:
 * - Gerçek <input type="file"> alanın tamamını saydam olarak kaplar. Dosya alanın neresine bırakılırsa
 *   tarayıcı onu doğrudan bu girdiye koyar; tıklamak ya da Enter/Boşluk dosya seçiciyi açar.
 * - Girdi "required" olduğundan seçim yapılınca :valid olur; CSS bunu "dosya seçildi" görünümüne çevirir.
 * - Form normal bir multipart POST'tur. Sunucu raporu `report` seçeneğiyle verilirse dosya başına sonuç
 *   listesi sunucuda çizilir.
 *
 * Betik (frontend/aktar.js) aynı işaretlemeyi ele alır: data-durum ile sürükleme görünümü,
 * <template> ile satır başına ilerleme çubuğu. Sınırlar data-* olarak yazılır, betik sunucuyla aynı
 * kuralları önceden uygular; ama son söz her zaman sunucudadır.
 *
 * Üretilen her metin ve öznitelik kaçırılır; istemciden gelen ad (Result::$clientName) da öyle.
 */
final class Dropzone
{
    private const DEFAULTS = [
        'id' => 'aktar',
        'field' => 'dosyalar',
        'action' => '',
        'form' => true,
        'title' => null,
        'button' => 'Yükle',
        'csrf' => null,
        'report' => null,
        'ini' => null,
    ];

    /** Uzantıların okunur adları; tabloda olmayan uzantı büyük harfle yazılır. */
    private const LABELS = ['jpg' => 'JPG', 'jpeg' => 'JPEG', 'svg' => 'SVG', 'md' => 'Markdown', 'txt' => 'TXT'];

    /**
     * @param array{
     *   id?: string, field?: string, action?: string, form?: bool, title?: string|null, button?: string,
     *   csrf?: array{name: string, value: string}|null, report?: Report|null, ini?: array<string, string>|null
     * } $options
     *   id:     öğe kimliklerinin öneki (sayfada birden çok alan varsa farklı ver)
     *   field:  form alanı adı; birden çok dosyada "ad[]" olarak gönderilir
     *   action: formun gideceği adres (boşsa aynı sayfa)
     *   form:   false ise yalnız alan çizilir, kendi <form>'una koyarsın (enctype="multipart/form-data" unutma)
     *   title:  alandaki ana yazı (varsayılan: "Dosyaları buraya bırak ya da seç")
     *   csrf:   gizli alan olarak eklenecek CSRF belirteci
     *   report: önceki gönderimin Pipeline raporu; sonuç listesi ve özet çizilir
     *   ini:    sınamada php.ini değerleri yerine geçer (Config::effectiveMaxFileSize)
     */
    public static function render(Config $config, array $options = []): string
    {
        $unknown = array_diff_key($options, self::DEFAULTS);
        if ($unknown !== []) {
            throw new ConfigurationException('Dropzone: bilinmeyen seçenek: ' . implode(', ', array_keys($unknown)));
        }
        $o = $options + self::DEFAULTS;
        if (!preg_match('/^[A-Za-z][\w-]{0,63}$/', (string) $o['id'])) {
            throw new ConfigurationException('Dropzone: id harfle başlamalı; harf, rakam, "-" ve "_" içerebilir.');
        }
        if (!preg_match('/^[A-Za-z_][\w-]{0,63}$/', (string) $o['field'])) {
            throw new ConfigurationException('Dropzone: field yalnız harf, rakam, "-" ve "_" içerebilir.');
        }

        $id = $o['id'];
        $multiple = $config->maxFiles > 1;
        $maxFile = $config->effectiveMaxFileSize($o['ini']);
        $maxTotal = min($config->maxTotalSize, self::postMax($o['ini']) ?? PHP_INT_MAX);
        $extensions = $config->allowedExtensions;
        $accept = implode(',', array_map(static fn (string $e): string => '.' . $e, $extensions));
        $title = $o['title'] ?? ($multiple ? 'Dosyaları buraya bırak ya da seç' : 'Dosyayı buraya bırak ya da seç');

        $hint = [self::typeList($extensions), 'dosya başına en çok ' . Bytes::format($maxFile)];
        if ($multiple) {
            $hint[] = 'en çok ' . $config->maxFiles . ' dosya';
            if ($maxTotal < $maxFile * $config->maxFiles) {
                $hint[] = 'toplam ' . Bytes::format($maxTotal);
            }
        }

        /** @var Report|null $report */
        $report = $o['report'];
        $state = $report === null ? 'bos' : match ($report->status()) {
            'accepted' => 'tamam',
            'partial' => 'kismen',
            default => 'hata',
        };

        $h = [];
        if ($o['form']) {
            $h[] = sprintf(
                '<form class="aktar" id="%s" action="%s" method="post" enctype="multipart/form-data" data-aktar%s>',
                self::e($id),
                self::e($o['action']),
                self::limits($maxFile, $maxTotal, $config->maxFiles, $extensions),
            );
        } else {
            $h[] = sprintf('<div class="aktar" id="%s" data-aktar%s>', self::e($id), self::limits($maxFile, $maxTotal, $config->maxFiles, $extensions));
        }
        if (is_array($o['csrf'])) {
            $h[] = sprintf('<input type="hidden" name="%s" value="%s">', self::e($o['csrf']['name'] ?? ''), self::e($o['csrf']['value'] ?? ''));
        }
        $h[] = sprintf('<div class="aktar-alan" data-durum="%s">', $state);
        $h[] = sprintf(
            '<input class="aktar-girdi" id="%1$s-girdi" type="file" name="%2$s" accept="%3$s"%4$s required aria-describedby="%1$s-ipucu">',
            self::e($id),
            self::e($o['field'] . ($multiple ? '[]' : '')),
            self::e($accept),
            $multiple ? ' multiple' : '',
        );
        $h[] = '<svg class="aktar-simge" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path d="M12 15V4m0 0L7.5 8.5M12 4l4.5 4.5" /><path d="M4 14.5V18a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3.5" /></svg>';
        $h[] = sprintf('<label class="aktar-baslik" for="%s-girdi">%s</label>', self::e($id), self::e($title));
        $h[] = sprintf('<p class="aktar-ipucu" id="%s-ipucu">%s</p>', self::e($id), self::e(implode(' · ', $hint)));
        $h[] = sprintf('<p class="aktar-secildi" aria-hidden="true">%s</p>', $multiple ? 'Dosyalar seçildi. Değiştirmek için yeniden seç.' : 'Dosya seçildi. Değiştirmek için yeniden seç.');
        $h[] = '<p class="aktar-birak" aria-hidden="true">Bırak, yükleyelim</p>';
        $h[] = '</div>';

        if ($report !== null) {
            $h[] = self::summary($report, $id);
        }
        $h[] = sprintf('<ul class="aktar-liste" id="%s-liste" aria-label="Dosyalar"%s>', self::e($id), $report === null || $report->results === [] ? ' hidden' : '');
        foreach ($report?->results ?? [] as $result) {
            $h[] = self::row($result);
        }
        $h[] = '</ul>';

        // Betiğin her dosya için çoğaltacağı satır. İçerik metin olarak doldurulmalı (textContent).
        $h[] = '<template class="aktar-sablon">' . self::rowMarkup('bekliyor', '', '', '', true) . '</template>';

        if ($o['form']) {
            $h[] = sprintf('<div class="aktar-eylem"><button class="aktar-gonder" type="submit">%s</button></div>', self::e($o['button']));
            $h[] = '</form>';
        } else {
            $h[] = '</div>';
        }
        return implode("\n", $h) . "\n";
    }

    /** "JPG, PNG ve PDF" gibi okunur tür listesi. */
    public static function typeList(array $extensions): string
    {
        $names = array_values(array_unique(array_map(
            static fn (string $e): string => self::LABELS[$e] ?? strtoupper($e),
            $extensions,
        )));
        if (count($names) < 2) {
            return $names[0] ?? '';
        }
        $last = array_pop($names);
        return implode(', ', $names) . ' ve ' . $last;
    }

    private static function row(Result $r): string
    {
        $size = $r->file !== null ? Bytes::format($r->file->size) : '';
        return $r->isAccepted()
            ? self::rowMarkup('tamam', $r->clientName, $size, 'Yüklendi', false)
            : self::rowMarkup('reddedildi', $r->clientName, $size, (string) $r->message, false);
    }

    private static function rowMarkup(string $state, string $name, string $size, string $note, bool $template): string
    {
        return sprintf('<li class="aktar-satir" data-durum="%s">', $state)
            . '<span class="aktar-tur" aria-hidden="true"></span>'
            . sprintf('<span class="aktar-ad">%s</span>', self::e($name))
            . sprintf('<span class="aktar-boyut">%s</span>', self::e($size))
            . ($template ? '<progress class="aktar-ilerleme" max="100" value="0"></progress>' : '')
            . sprintf('<span class="aktar-not">%s</span>', self::e($note))
            . ($template ? '<button class="aktar-yeniden" type="button" hidden>Yeniden dene</button>' : '')
            . ($template ? '<button class="aktar-kaldir" type="button" aria-label="Kaldır" title="Kaldır"><span aria-hidden="true">×</span></button>' : '')
            . '</li>';
    }

    private static function summary(Report $report, string $id): string
    {
        $ok = count($report->accepted());
        $all = count($report->results);
        [$kind, $text] = match ($report->status()) {
            'accepted' => ['tamam', $all === 1 ? 'Dosya yüklendi.' : "$all dosyanın hepsi yüklendi."],
            'partial' => ['kismen', "$all dosyadan $ok tanesi yüklendi; ötekilerin nedeni aşağıda."],
            default => ['hata', $report->batchMessage ?? ($all === 1 ? 'Dosya yüklenemedi.' : 'Dosyaların hiçbiri yüklenemedi.')],
        };
        return sprintf(
            '<p class="aktar-ozet" id="%s-ozet" data-durum="%s" role="%s">%s</p>',
            self::e($id),
            $kind,
            $kind === 'tamam' ? 'status' : 'alert',
            self::e($text),
        );
    }

    private static function limits(int $maxFile, int $maxTotal, int $maxFiles, array $extensions): string
    {
        return sprintf(
            ' data-en-buyuk="%d" data-toplam="%d" data-adet="%d" data-uzantilar="%s"',
            $maxFile,
            $maxTotal,
            $maxFiles,
            self::e(implode(',', $extensions)),
        );
    }

    /** post_max_size bütün isteği sınırlar; toplam sınırı bunu aşamaz. */
    private static function postMax(?array $ini): ?int
    {
        return Bytes::fromIni($ini === null ? ini_get('post_max_size') : ($ini['post_max_size'] ?? false));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

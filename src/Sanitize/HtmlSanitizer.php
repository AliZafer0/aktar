<?php

declare(strict_types=1);

namespace Aktar\Sanitize;

/**
 * İzin listeli HTML temizleyici. Yüklenen HTML belgesini libxml ile ağaca ayrıştırır, sonra ağacı
 * kaydetmek yerine (saveHTML) çıktıyı kendisi yazar: yalnız izin verilen öğeler ve öznitelikler yazılır,
 * bütün metin ve öznitelik değerleri kaçışlanır. Böylece çıktıda ayrıştırıcıların farklı okuyabileceği bir
 * şey kalmaz (mXSS): ham metin bağlamı açan öğeler (script, style, textarea, title, xmp, noscript…) ve ad
 * alanı değiştiren öğeler (svg, math) içerikleriyle birlikte atılır, yorum ve işleme yönergesi yazılmaz.
 *
 *     $r = (new HtmlSanitizer())->sanitize($html);
 *     $r['html'];     // temiz, tam belge
 *     $r['removed'];  // ['öğe' => ['script' => 2], 'öznitelik' => ['onclick' => 1], 'adres' => ['javascript' => 1]]
 *
 * İzin listesi seçeneklerle daraltılabilir ya da genişletilebilir. Tehlikeli öğeler ve on* öznitelikleri
 * izin listesine eklense de yazılmaz.
 */
final class HtmlSanitizer
{
    public const DEFAULTS = [
        // Görseller: 'data' yalnız gömülü raster görseller (data:image/png|jpeg|gif|webp;base64), 'all' bir de
        // http(s) adresleri (görüntüleyenin IP'si dışarı sızar, izleme pikseli olabilir), 'none' hiç.
        'images' => 'data',
        // Göreli bağlantılar (/yol, sayfa.html) belgeyi sunan sitenin adreslerine gider; varsayılan kapalı.
        // Yalnız sayfa içi (#bölüm) bağlantılar her zaman serbest.
        'relative_urls' => false,
        // Çıktıya güvenlik politikası meta etiketi (betik, form, çerçeve, dış kaynak yok).
        'csp_meta' => true,
        'allowed_elements' => null,     // null = ELEMENTS
        'extra_elements' => [],         // ['öğe' => ['öznitelik', ...]]
        'max_depth' => 256,
        'max_nodes' => 200000,
        'max_bytes' => 5_000_000,
    ];

    /** Öğe → izinli öznitelikler (genel özniteliklere ek). */
    public const ELEMENTS = [
        'p' => [], 'br' => [], 'hr' => [], 'div' => [], 'span' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'blockquote' => ['cite'], 'q' => ['cite'], 'pre' => [], 'code' => [], 'kbd' => [], 'samp' => [], 'var' => [],
        'b' => [], 'strong' => [], 'i' => [], 'em' => [], 'u' => [], 's' => [], 'small' => [], 'mark' => [],
        'sub' => [], 'sup' => [], 'abbr' => [], 'cite' => [], 'dfn' => [], 'bdi' => [], 'bdo' => [],
        'del' => ['datetime', 'cite'], 'ins' => ['datetime', 'cite'], 'time' => ['datetime'],
        'ruby' => [], 'rt' => [], 'rp' => [], 'wbr' => [],
        'ul' => [], 'ol' => ['start', 'reversed', 'type'], 'li' => ['value'], 'dl' => [], 'dt' => [], 'dd' => [],
        'a' => ['href', 'target'],
        'img' => ['src', 'alt', 'width', 'height'],
        'figure' => [], 'figcaption' => [],
        'table' => [], 'caption' => [], 'colgroup' => ['span'], 'col' => ['span'], 'thead' => [], 'tbody' => [], 'tfoot' => [],
        'tr' => [], 'th' => ['colspan', 'rowspan', 'scope'], 'td' => ['colspan', 'rowspan'],
        'section' => [], 'article' => [], 'aside' => [], 'header' => [], 'footer' => [], 'nav' => [], 'main' => [],
        'address' => [], 'details' => ['open'], 'summary' => [],
    ];

    /** Her öğede izinli öznitelikler. id, name, class, style yok: DOM ezme ve CSS ile sızdırma olmasın. */
    public const GLOBAL_ATTRIBUTES = ['title', 'lang', 'dir'];

    /** İçeriğiyle birlikte atılan öğeler: betik, ham metin bağlamları, ad alanı değiştirenler, gömülü içerik, formlar. */
    public const DROP = [
        'script', 'style', 'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'listing',
        'textarea', 'title', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param',
        'svg', 'math', 'canvas', 'audio', 'video', 'source', 'track', 'picture', 'portal', 'fencedframe',
        'form', 'input', 'button', 'select', 'option', 'optgroup', 'datalist', 'output', 'keygen',
        'base', 'link', 'meta', 'head', 'dialog', 'slot', 'search', 'map', 'area', 'image',
    ];

    /** Boş öğeler: kapanış etiketi yazılmaz. */
    private const VOID = ['br', 'hr', 'img', 'wbr', 'col'];

    private const URL_ATTRIBUTES = ['href', 'src', 'cite'];

    /** @var array<string, mixed> */
    private array $options;
    /** @var array<string, list<string>> */
    private array $elements;
    /** @var array{öğe: array<string,int>, öznitelik: array<string,int>, adres: array<string,int>} */
    private array $removed;
    private int $nodes = 0;

    /** @param array<string, mixed> $options DEFAULTS'taki anahtarlar */
    public function __construct(array $options = [])
    {
        $unknown = array_diff_key($options, self::DEFAULTS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Bilinmeyen HTML temizleyici seçeneği: ' . implode(', ', array_keys($unknown)));
        }
        $this->options = $options + self::DEFAULTS;
        if (!in_array($this->options['images'], ['data', 'all', 'none'], true)) {
            throw new \InvalidArgumentException("images 'data', 'all' ya da 'none' olmalı");
        }
        $elements = $this->options['allowed_elements'] === null
            ? self::ELEMENTS
            : array_intersect_key(self::ELEMENTS, array_flip(array_map('strtolower', $this->options['allowed_elements'])));
        foreach ($this->options['extra_elements'] as $tag => $attrs) {
            $tag = strtolower((string) $tag);
            if (in_array($tag, self::DROP, true) || !preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/', $tag)) {
                throw new \InvalidArgumentException("Bu öğeye izin verilemez: {$tag}");
            }
            $elements[$tag] = array_values(array_filter(array_map('strtolower', $attrs), fn ($a) => !str_starts_with($a, 'on') && $a !== 'style' && $a !== 'srcdoc'));
        }
        if ($this->options['images'] === 'none') {
            unset($elements['img']);
        }
        $this->elements = $elements;
    }

    /**
     * @return array{html: string, removed: array{öğe: array<string,int>, öznitelik: array<string,int>, adres: array<string,int>}, title: string}
     * @throws HtmlException belge okunamıyor ya da sınırları aşıyor
     */
    public function sanitize(string $html): array
    {
        if (strlen($html) > $this->options['max_bytes']) {
            throw new HtmlException('too_large', 'HTML belgesi çok büyük.');
        }
        $this->removed = ['öğe' => [], 'öznitelik' => [], 'adres' => []];
        $this->nodes = 0;

        $html = self::toUtf8($html);
        // ASCII dışı her karakter sayısal varlığa çevrilir: libxml belgedeki <meta charset> ne derse desin
        // (windows-1254, latin1…) metni doğru okur.
        $html = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        if (trim($html) === '') {
            $html = '<body></body>';
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            // LIBXML_NONET: dış varlık ya da DTD indirilmez.
            $ok = $doc->loadHTML($html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD | LIBXML_PARSEHUGE);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if (!$ok) {
            throw new HtmlException('unreadable', 'HTML belgesi okunamadı.');
        }

        $title = '';
        $titleNode = $doc->getElementsByTagName('title')->item(0);
        if ($titleNode !== null) {
            $title = self::clean(trim(preg_replace('/\s+/u', ' ', $titleNode->textContent) ?? ''));
            $title = mb_substr($title, 0, 300);
        }
        // libxml baştaki betik, stil gibi öğeleri <head>'e taşır: yazılmazlar ama sayılırlar
        $headNode = $doc->getElementsByTagName('head')->item(0);
        if ($headNode !== null) {
            foreach ($headNode->childNodes as $h) {
                if (!$h instanceof \DOMElement) {
                    continue;
                }
                $t = strtolower($h->nodeName);
                if (in_array($t, ['script', 'style', 'link', 'base', 'noscript', 'template', 'object'], true) || ($t === 'meta' && $h->hasAttribute('http-equiv'))) {
                    $this->count('öğe', $t);
                }
            }
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        $out = '';
        if ($body !== null) {
            foreach ($body->childNodes as $child) {
                $out .= $this->node($child, 1);
            }
        }
        // body dışında kalmış (ör. html'in doğrudan çocuğu) metin ve öğeler de gezilir
        $root = $doc->documentElement;
        if ($root !== null) {
            foreach ($root->childNodes as $child) {
                if ($child instanceof \DOMElement && in_array(strtolower($child->nodeName), ['body', 'head'], true)) {
                    continue;
                }
                $out .= $this->node($child, 1);
            }
        }

        $head = '<meta charset="utf-8">';
        if ($this->options['csp_meta']) {
            $img = ['data' => 'data:', 'all' => 'data: https: http:', 'none' => "'none'"][$this->options['images']];
            $head .= '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src ' . $img
                . '; style-src \'unsafe-inline\'; form-action \'none\'; base-uri \'none\'; frame-ancestors \'none\'">';
        }
        $head .= '<meta name="referrer" content="no-referrer">';
        if ($title !== '') {
            $head .= '<title>' . self::esc($title) . '</title>';
        }

        return [
            // gövdenin çevresine boşluk konmaz: çıktı yeniden temizlenince aynı kalsın
            'html' => "<!DOCTYPE html><html><head>{$head}</head><body>{$out}</body></html>",
            'removed' => $this->removed,
            'title' => $title,
        ];
    }

    private function node(\DOMNode $n, int $depth): string
    {
        if (++$this->nodes > $this->options['max_nodes']) {
            throw new HtmlException('too_complex', 'HTML belgesinde çok fazla öğe var.');
        }
        if ($n instanceof \DOMText) {   // DOMCdataSection de DOMText'tir; içeriği metin olarak kaçışlanır
            return self::esc(self::clean($n->data));
        }
        if (!$n instanceof \DOMElement) {
            if ($n instanceof \DOMComment) {
                $this->count('öğe', 'yorum');
            } elseif ($n instanceof \DOMProcessingInstruction) {
                $this->count('öğe', 'işleme yönergesi');
            }

            return '';
        }
        if ($depth > $this->options['max_depth']) {
            throw new HtmlException('too_deep', 'HTML belgesi çok derin iç içe.');
        }
        $tag = strtolower($n->localName ?? $n->nodeName);
        if (in_array($tag, self::DROP, true) || str_contains($tag, ':')) {
            $this->count('öğe', $tag);

            return '';
        }
        $inner = '';
        foreach ($n->childNodes as $child) {
            $inner .= $this->node($child, $depth + 1);
        }
        if (!isset($this->elements[$tag])) {
            if ($tag === 'img') {
                $this->count('öğe', 'img');
                $alt = $n->getAttribute('alt');

                return $alt !== '' ? self::esc(self::clean($alt)) : '';
            }
            // tanınmayan ya da izin verilmeyen öğe: kendisi atılır, içeriği kalır (font, center, label…)
            if (!in_array($tag, ['html', 'body'], true)) {
                $this->count('öğe', $tag);
            }

            return $inner;
        }

        $attrs = '';
        $seen = [];
        $target = false;
        foreach ($n->attributes ?? [] as $a) {
            $name = strtolower($a->nodeName);
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $value = self::clean($a->nodeValue ?? '');
            if (!in_array($name, self::GLOBAL_ATTRIBUTES, true) && !in_array($name, $this->elements[$tag], true)) {
                $this->count('öznitelik', str_starts_with($name, 'on') ? 'on…' : $name);
                continue;
            }
            $value = $this->attribute($tag, $name, $value);
            if ($value === null) {
                continue;
            }
            if ($tag === 'a' && $name === 'target') {
                $target = true;
            }
            $attrs .= ' ' . $name . '="' . self::esc($value) . '"';
        }
        if ($tag === 'a' && isset($seen['href']) && str_contains($attrs, ' href="') && !str_contains($attrs, ' href="#')) {
            // dış bağlantı: açılan sayfa bizim sekmemize erişemesin, adres sızmasın, arama motoru izlemesin
            $attrs .= ' rel="noopener noreferrer nofollow ugc"';
        } elseif ($target) {
            $attrs = preg_replace('/ target="[^"]*"/', '', $attrs) ?? $attrs;
        }
        if ($tag === 'img' && !str_contains($attrs, ' src="')) {
            // kaynağı atılan görsel yerine alt metni kalır
            $alt = $n->getAttribute('alt');

            return $alt !== '' ? self::esc(self::clean($alt)) : '';
        }
        if (in_array($tag, self::VOID, true)) {
            return "<{$tag}{$attrs}>";
        }

        return "<{$tag}{$attrs}>{$inner}</{$tag}>";
    }

    /** Öznitelik değerini denetler; geçmezse null (ve sayar). */
    private function attribute(string $tag, string $name, string $value): ?string
    {
        if (in_array($name, self::URL_ATTRIBUTES, true)) {
            $url = $this->url($value, $tag === 'img' && $name === 'src');
            if ($url === null) {
                return null;
            }

            return $url;
        }
        $ok = match ($name) {
            'dir' => in_array(strtolower($value), ['ltr', 'rtl', 'auto'], true),
            'lang' => (bool) preg_match('/^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/', $value),
            'width', 'height' => (bool) preg_match('/^\d{1,4}$/', $value),
            'colspan', 'rowspan', 'span' => (bool) preg_match('/^\d{1,3}$/', $value) && (int) $value >= 1,
            'start', 'value' => (bool) preg_match('/^-?\d{1,9}$/', $value),
            'type' => in_array($value, ['1', 'a', 'A', 'i', 'I'], true),
            'scope' => in_array(strtolower($value), ['row', 'col', 'rowgroup', 'colgroup'], true),
            'reversed', 'open' => true,
            'target' => $value === '_blank',
            'datetime' => (bool) preg_match('/^[0-9T:\-+.Z ]{1,40}$/', $value),
            default => mb_strlen($value) <= 2000,
        };
        if (!$ok) {
            $this->count('öznitelik', $name);

            return null;
        }

        return in_array($name, ['reversed', 'open'], true) ? '' : $value;
    }

    /**
     * Adres denetimi. Tarayıcılar adresteki sekme ve satır sonlarını yok sayar, baştaki ve sondaki denetim
     * karakterlerini kırpar ("java\tscript:" çalışır); şema bu yüzden bu karakterler atılarak okunur.
     */
    private function url(string $value, bool $image): ?string
    {
        $u = preg_replace('/[\x00-\x20\x7F]+/', '', $value) ?? '';
        $u = str_replace('\\', '/', $u);
        if ($u === '' || strlen($u) > 8192) {
            $this->count('adres', 'boş ya da çok uzun');

            return null;
        }
        if ($image) {
            if (preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $u)) {
                return $u;
            }
            if ($this->options['images'] === 'all' && preg_match('#^https?://[^/]#i', $u)) {
                return $u;
            }
            if (str_starts_with($u, '//') && $this->options['images'] === 'all') {
                return 'https:' . $u;
            }
            $sema = preg_match('#^([a-z][a-z0-9+.\-]*):#i', $u, $m) ? strtolower($m[1]) : '';
            $this->count('adres', in_array($sema, ['', 'http', 'https'], true) ? 'dış görsel' : "{$sema}: görseli");

            return null;
        }
        if (str_starts_with($u, '#')) {
            return $u;
        }
        if (str_starts_with($u, '//')) {
            return 'https:' . $u;
        }
        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $u, $m)) {
            $scheme = strtolower($m[1]);
            if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return $u;
            }
            $this->count('adres', $scheme);

            return null;
        }
        if ($this->options['relative_urls']) {
            return $u;
        }
        $this->count('adres', 'göreli');

        return null;
    }

    /**
     * Girdiyi UTF-8'e çevirir. Geçerli UTF-8 olduğu gibi kalır (BOM atılır). Değilse belgenin bildirdiği
     * kodlamadan (meta charset) çevrilir; bildirim yoksa ya da tanınmıyorsa bozuk baytlar U+FFFD olur.
     */
    private static function toUtf8(string $html): string
    {
        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html) ?? $html;
        if (mb_check_encoding($html, 'UTF-8')) {
            return $html;
        }
        if (preg_match('/<meta[^>]+charset\s*=\s*["\']?\s*([A-Za-z0-9_\-:.]{2,40})/i', $html, $m)) {
            $from = strtolower($m[1]);
            $from = ['iso-8859-9' => 'ISO-8859-9', 'latin5' => 'ISO-8859-9', 'windows-1254' => 'Windows-1254', 'cp1254' => 'Windows-1254', 'windows-1252' => 'Windows-1252', 'iso-8859-1' => 'Windows-1252', 'latin1' => 'Windows-1252'][$from] ?? $from;
            if (in_array(strtolower($from), array_map('strtolower', mb_list_encodings()), true)) {
                return mb_convert_encoding($html, 'UTF-8', $from);
            }
        }
        $eski = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($html, 'UTF-8');
        } finally {
            mb_substitute_character($eski);
        }
    }

    private function count(string $kind, string $what): void
    {
        $this->removed[$kind][$what] = ($this->removed[$kind][$what] ?? 0) + 1;
    }

    /** Denetim karakterleri (sekme ve satır sonu dışında) ve yön değiştiren Unicode karakterleri atılır. */
    private static function clean(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\x{202A}|\x{202B}|\x{202C}|\x{202D}|\x{202E}|\x{2066}|\x{2067}|\x{2068}|\x{2069}/u', '', $s) ?? '';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Atılanları kullanıcıya gösterilebilir kısa Türkçe metne çevirir: "3 script, 2 olay özniteliği, 1 javascript: adresi".
     *
     * @param array{öğe: array<string,int>, öznitelik: array<string,int>, adres: array<string,int>} $removed
     */
    public static function describe(array $removed, int $limit = 6): string
    {
        $parts = [];
        foreach ($removed['öğe'] as $k => $n) {
            $parts[] = [$n, "{$n} {$k}" . (in_array($k, ['yorum', 'işleme yönergesi'], true) ? '' : ' öğesi')];
        }
        foreach ($removed['öznitelik'] as $k => $n) {
            $parts[] = [$n, $k === 'on…' ? "{$n} olay özniteliği (on…)" : "{$n} {$k} özniteliği"];
        }
        foreach ($removed['adres'] as $k => $n) {
            $parts[] = [$n, match (true) {
                (bool) preg_match('/^[a-z][a-z0-9+.\-]*$/', $k) => "{$n} {$k}: adresi",
                in_array($k, ['göreli', 'boş ya da çok uzun'], true) => "{$n} {$k} adres",
                default => "{$n} {$k}",
            }];
        }
        usort($parts, fn ($a, $b) => $b[0] <=> $a[0]);
        $texts = array_column($parts, 1);
        $more = count($texts) - $limit;

        return implode(', ', array_slice($texts, 0, $limit)) . ($more > 0 ? " ve {$more} tür daha" : '');
    }

    /** Atılanlar arasında betik ya da olay özniteliği gibi saldırı belirtisi var mı? */
    public static function dangerous(array $removed): bool
    {
        foreach (['script', 'iframe', 'object', 'embed', 'svg', 'math', 'base', 'meta', 'form', 'frameset', 'template', 'noscript'] as $t) {
            if (isset($removed['öğe'][$t])) {
                return true;
            }
        }
        foreach (array_keys($removed['adres']) as $k) {
            if (in_array($k, ['javascript', 'vbscript', 'data', 'livescript', 'data: görseli'], true)) {
                return true;
            }
        }

        return isset($removed['öznitelik']['on…']) || isset($removed['öznitelik']['srcdoc']) || isset($removed['öznitelik']['formaction']);
    }
}

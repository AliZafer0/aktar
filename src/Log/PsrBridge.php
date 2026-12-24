<?php

declare(strict_types=1);

namespace Aktar\Log;

use Aktar\Exception\ConfigurationException;

/**
 * Olayları PSR-3 uyumlu bir kayıtçıya (Monolog, Laravel'in `Log`'u…) iletir. Kitaplık psr/log paketine
 * bağımlı olmasın diye arayüz değil yöntem aranır: `log($seviye, $mesaj, $bağlam)`.
 * Mesaj olayın adıdır, bağlam alanlarıdır.
 */
final class PsrBridge implements Logger
{
    public function __construct(private readonly object $psr)
    {
        if (!method_exists($psr, 'log')) {
            throw new ConfigurationException('PsrBridge: verilen nesnede log($level, $message, $context) yöntemi yok');
        }
    }

    public function log(Event $event): void
    {
        $context = $event->toArray();
        unset($context['level'], $context['event'], $context['time']);
        try {
            $this->psr->log($event->level, 'aktar ' . $event->name, $context);
        } catch (\Throwable) {
            // kayıt yüklemeyi bozmaz
        }
    }
}

<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Exception\RejectedException;

/**
 * Hattın bir aşaması. Karantinadaki dosyayı denetler; geçmezse RejectedException atar.
 * Aşama dosyayı silmez ya da taşımaz; reddedilen dosyayı hat karantinadan kaldırır.
 */
interface Stage
{
    /** Raporlarda ve günlükte görünen kısa ad (ör. "imza", "virüs"). */
    public function name(): string;

    /** @throws RejectedException */
    public function inspect(Inspection $inspection): void;
}

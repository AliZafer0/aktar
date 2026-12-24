<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Inspect\Signature;

/** İçerik imzası: uzantıyla uyuşmalı, çalıştırılabilir olmamalı, içinde PHP etiketi taşımamalı. */
final class SignatureStage implements Stage
{
    /** @param array<string, list<string>> $extraTypes Signature::check'e iletilir */
    public function __construct(private readonly array $extraTypes = [])
    {
    }

    public function name(): string
    {
        return 'imza';
    }

    public function inspect(Inspection $inspection): void
    {
        $inspection->type = Signature::check($inspection->file->path, $inspection->extension, $inspection->file->clientName, $this->extraTypes);
    }
}

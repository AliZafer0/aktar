<?php

declare(strict_types=1);

// Örnek uygulamanın ayarları. Bütün yazılabilir dizinler web kökünün (public/) dışındadır.
// AKTAR_ORNEK_VAR ortam değişkeni verilirse o dizin kullanılır (testler geçici dizin verir).

use Aktar\Config;

$var = getenv('AKTAR_ORNEK_VAR') ?: __DIR__ . '/var';
foreach (['', '/karantina', '/dosyalar'] as $alt) {
    if (!is_dir($var . $alt)) {
        mkdir($var . $alt, 0750, true);
    }
}
$var = realpath($var);

$config = Config::fromArray([
    'quarantine_dir' => $var . '/karantina',
    'destination_dir' => $var . '/dosyalar',
    'document_root' => __DIR__ . '/public',
    'max_file_size' => '5M',
    'max_total_size' => '12M',
    'max_files' => 5,
    'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt'],
]);

return [$config, $var];

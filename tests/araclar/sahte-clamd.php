<?php

declare(strict_types=1);

/**
 * Testler için sahte clamd: unix soketinde dinler, clamd protokolünün bir kısmını konuşur.
 *
 *     php sahte-clamd.php /tmp/x.sock <kip> [akış sınırı]
 *
 * Kipler:
 *   dogru   PING, VERSION, INSTREAM; içerikte EICAR ya da "ZARARLI-ORNEK" varsa FOUND
 *   yavas   yanıt vermeden önce 5 sn bekler (istemcinin zaman aşımı için)
 *   kopuk   bağlantıyı kabul edip hemen kapatır
 *   bozuk   anlamsız yanıt verir
 *   hata    "Can't allocate memory ERROR" yanıtı verir
 *   tuhaf   FOUND yanıtında imza adına denetim karakterleri ve HTML koyar
 * Akış sınırı aşılınca gerçek clamd gibi "INSTREAM size limit exceeded. ERROR" yazıp bağlantıyı kapatır.
 */

[, $path, $kip] = $argv + [null, null, 'dogru'];
$sinir = (int) ($argv[3] ?? 1 << 20);
@unlink($path);
$srv = stream_socket_server("unix://$path", $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "dinlenemedi: $errstr\n");
    exit(1);
}
fwrite(STDOUT, "hazır\n");

$eicar = base64_decode('WDVPIVAlQEFQWzRcUFpYNTQoUF4pN0NDKTd9JEVJQ0FSLVNUQU5EQVJELUFOVElWSVJVUy1URVNULUZJTEUhJEgrSCo=');

while (true) {
    $c = @stream_socket_accept($srv, -1);
    if ($c === false) {
        continue;
    }
    if ($kip === 'kopuk') {
        fclose($c);
        continue;
    }
    $cmd = '';
    while (!str_contains($cmd, "\0") && !feof($c)) {
        $cmd .= fread($c, 1);
    }
    $cmd = rtrim($cmd, "\0");
    if ($kip === 'yavas') {
        sleep(5);
    }
    $yanit = match (true) {
        $kip === 'bozuk' => 'selam',
        $kip === 'hata' => "Can't allocate memory ERROR",
        $cmd === 'zPING' => 'PONG',
        $cmd === 'zVERSION' => 'ClamAV 9.9.9/1/Sahte',
        $cmd === 'zINSTREAM' => null,
        default => 'UNKNOWN COMMAND',
    };
    if ($yanit === null) {
        $veri = '';
        $asti = false;
        while (true) {
            $baslik = fread($c, 4);
            while (strlen($baslik) < 4 && !feof($c)) {
                $baslik .= fread($c, 4 - strlen($baslik));
            }
            if (strlen($baslik) < 4) {
                break;
            }
            $n = unpack('N', $baslik)[1];
            if ($n === 0) {
                break;
            }
            if (strlen($veri) + $n > $sinir) {
                $asti = true;
                break;
            }
            $parca = '';
            while (strlen($parca) < $n && !feof($c)) {
                $parca .= fread($c, $n - strlen($parca));
            }
            $veri .= $parca;
        }
        $yanit = match (true) {
            $asti => 'INSTREAM size limit exceeded. ERROR',
            $kip === 'tuhaf' => "stream: Kötü\x01<b>imza</b>\x1b[31m FOUND",
            str_contains($veri, $eicar) => 'stream: Eicar-Test-Signature FOUND',
            str_contains($veri, 'ZARARLI-ORNEK') => 'stream: Aktar.Test.Ornek-1 FOUND',
            default => 'stream: OK',
        };
    }
    @fwrite($c, "$yanit\0");
    fclose($c);
}

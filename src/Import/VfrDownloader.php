<?php

declare(strict_types=1);

namespace Viagem\Import;

use RuntimeException;

/**
 * Stahuje soubory výměnného formátu RÚIAN pro jednotlivé obce.
 *
 * ČÚZK vydává úplná data jednou měsíčně k poslednímu dni měsíce, např.
 * 20261130_OB_572659_UKSH.xml.zip. Datum v názvu proto dopočítáme
 * (poslední den minulého měsíce) a když soubor ještě není venku,
 * zkusíme o měsíc starší.
 *
 * Stažené soubory se ukládají a při dalším importu se použijí znovu.
 */
final class VfrDownloader
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $targetDir,
    ) {
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new RuntimeException("Nelze vytvořit složku $targetDir");
        }
    }

    /** Vrátí cestu k ZIP souboru obce (ze složky, nebo čerstvě stažený). */
    public function fetch(int $obecKod, bool $refresh = false): string
    {
        if (!$refresh) {
            $existing = glob($this->targetDir . "/*_OB_{$obecKod}_UKSH.xml.zip") ?: [];
            if ($existing !== []) {
                rsort($existing); // název začíná datem -> nejnovější první
                return $existing[0];
            }
        }

        $lastError = '';
        foreach ($this->candidateDates() as $date) {
            $name = "{$date}_OB_{$obecKod}_UKSH.xml.zip";
            $target = $this->targetDir . '/' . $name;
            try {
                $this->download($this->baseUrl . $name, $target);
                return $target;
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
            }
        }
        throw new RuntimeException("Nepodařilo se stáhnout data obce $obecKod: $lastError");
    }

    /** @return list<string> poslední dny tří předchozích měsíců ve formátu Ymd */
    private function candidateDates(): array
    {
        $dates = [];
        $month = new \DateTimeImmutable('first day of this month');
        for ($i = 0; $i < 3; $i++) {
            $dates[] = $month->modify('-1 day')->format('Ymd');
            $month = $month->modify('-1 month');
        }
        return $dates;
    }

    private function download(string $url, string $target): void
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 120,
                'user_agent' => 'viagem-parcely/1.0 (PHP)',
                'ignore_errors' => true,
            ],
        ]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            throw new RuntimeException("Nelze se připojit k $url");
        }
        $meta = stream_get_meta_data($in);
        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $status = (int) $m[1]; // po přesměrování platí poslední stavový řádek
            }
        }
        if ($status !== 200) {
            fclose($in);
            throw new RuntimeException("HTTP $status pro $url");
        }

        // stahujeme do dočasného souboru, aby po přerušení nezůstal napůl stažený zip
        $tmp = $target . '.part';
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        rename($tmp, $target);
    }
}

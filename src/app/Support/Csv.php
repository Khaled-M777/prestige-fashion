<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** قراءة وكتابة CSV بشكل آمن مع Excel (UTF-8 BOM، وحماية من حقن الصيغ) */
class Csv
{
    /** Windows-1256 (ترميز Excel العربي) → UTF-8، بجدول داخلي عشان مانعتمدش على mbstring/iconv */
    public const CP1256 = [
        "\x80" => "\u{20AC}",
        "\x81" => "\u{67E}",
        "\x82" => "\u{201A}",
        "\x83" => "\u{192}",
        "\x84" => "\u{201E}",
        "\x85" => "\u{2026}",
        "\x86" => "\u{2020}",
        "\x87" => "\u{2021}",
        "\x88" => "\u{2C6}",
        "\x89" => "\u{2030}",
        "\x8A" => "\u{679}",
        "\x8B" => "\u{2039}",
        "\x8C" => "\u{152}",
        "\x8D" => "\u{686}",
        "\x8E" => "\u{698}",
        "\x8F" => "\u{688}",
        "\x90" => "\u{6AF}",
        "\x91" => "\u{2018}",
        "\x92" => "\u{2019}",
        "\x93" => "\u{201C}",
        "\x94" => "\u{201D}",
        "\x95" => "\u{2022}",
        "\x96" => "\u{2013}",
        "\x97" => "\u{2014}",
        "\x98" => "\u{6A9}",
        "\x99" => "\u{2122}",
        "\x9A" => "\u{691}",
        "\x9B" => "\u{203A}",
        "\x9C" => "\u{153}",
        "\x9D" => "\u{200C}",
        "\x9E" => "\u{200D}",
        "\x9F" => "\u{6BA}",
        "\xA0" => "\u{A0}",
        "\xA1" => "\u{60C}",
        "\xA2" => "\u{A2}",
        "\xA3" => "\u{A3}",
        "\xA4" => "\u{A4}",
        "\xA5" => "\u{A5}",
        "\xA6" => "\u{A6}",
        "\xA7" => "\u{A7}",
        "\xA8" => "\u{A8}",
        "\xA9" => "\u{A9}",
        "\xAA" => "\u{6BE}",
        "\xAB" => "\u{AB}",
        "\xAC" => "\u{AC}",
        "\xAD" => "\u{AD}",
        "\xAE" => "\u{AE}",
        "\xAF" => "\u{AF}",
        "\xB0" => "\u{B0}",
        "\xB1" => "\u{B1}",
        "\xB2" => "\u{B2}",
        "\xB3" => "\u{B3}",
        "\xB4" => "\u{B4}",
        "\xB5" => "\u{B5}",
        "\xB6" => "\u{B6}",
        "\xB7" => "\u{B7}",
        "\xB8" => "\u{B8}",
        "\xB9" => "\u{B9}",
        "\xBA" => "\u{61B}",
        "\xBB" => "\u{BB}",
        "\xBC" => "\u{BC}",
        "\xBD" => "\u{BD}",
        "\xBE" => "\u{BE}",
        "\xBF" => "\u{61F}",
        "\xC0" => "\u{6C1}",
        "\xC1" => "\u{621}",
        "\xC2" => "\u{622}",
        "\xC3" => "\u{623}",
        "\xC4" => "\u{624}",
        "\xC5" => "\u{625}",
        "\xC6" => "\u{626}",
        "\xC7" => "\u{627}",
        "\xC8" => "\u{628}",
        "\xC9" => "\u{629}",
        "\xCA" => "\u{62A}",
        "\xCB" => "\u{62B}",
        "\xCC" => "\u{62C}",
        "\xCD" => "\u{62D}",
        "\xCE" => "\u{62E}",
        "\xCF" => "\u{62F}",
        "\xD0" => "\u{630}",
        "\xD1" => "\u{631}",
        "\xD2" => "\u{632}",
        "\xD3" => "\u{633}",
        "\xD4" => "\u{634}",
        "\xD5" => "\u{635}",
        "\xD6" => "\u{636}",
        "\xD7" => "\u{D7}",
        "\xD8" => "\u{637}",
        "\xD9" => "\u{638}",
        "\xDA" => "\u{639}",
        "\xDB" => "\u{63A}",
        "\xDC" => "\u{640}",
        "\xDD" => "\u{641}",
        "\xDE" => "\u{642}",
        "\xDF" => "\u{643}",
        "\xE0" => "\u{E0}",
        "\xE1" => "\u{644}",
        "\xE2" => "\u{E2}",
        "\xE3" => "\u{645}",
        "\xE4" => "\u{646}",
        "\xE5" => "\u{647}",
        "\xE6" => "\u{648}",
        "\xE7" => "\u{E7}",
        "\xE8" => "\u{E8}",
        "\xE9" => "\u{E9}",
        "\xEA" => "\u{EA}",
        "\xEB" => "\u{EB}",
        "\xEC" => "\u{649}",
        "\xED" => "\u{64A}",
        "\xEE" => "\u{EE}",
        "\xEF" => "\u{EF}",
        "\xF0" => "\u{64B}",
        "\xF1" => "\u{64C}",
        "\xF2" => "\u{64D}",
        "\xF3" => "\u{64E}",
        "\xF4" => "\u{F4}",
        "\xF5" => "\u{64F}",
        "\xF6" => "\u{650}",
        "\xF7" => "\u{F7}",
        "\xF8" => "\u{651}",
        "\xF9" => "\u{F9}",
        "\xFA" => "\u{652}",
        "\xFB" => "\u{FB}",
        "\xFC" => "\u{FC}",
        "\xFD" => "\u{200E}",
        "\xFE" => "\u{200F}",
        "\xFF" => "\u{6D2}",
    ];

    /** خلية نصية بتبدأ بـ = + - @ ممكن Excel ينفذها كصيغة؛ بنضيف ' قبلها (الأرقام السالبة الحقيقية بتفضل زي ما هي) */
    public static function safe(mixed $v): mixed
    {
        if (! is_string($v) || $v === '' || is_numeric($v)) {
            return $v;
        }

        return in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
    }

    /** @param iterable<array> $rows */
    public static function download(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        // مهم: الـ streaming بيشتغل بعد ما الـ middleware يمسح العميل الحالي، فلازم نرجّعه هنا
        // وإلا الاستعلامات (Eloquent) هتشتغل من غير عزل العملاء.
        $tenant = app(CurrentTenant::class)->get();

        return response()->streamDownload(function () use ($headers, $rows, $tenant) {
            app(CurrentTenant::class)->runAs($tenant, function () use ($headers, $rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers);
                foreach ($rows as $row) {
                    fputcsv($out, array_map([self::class, 'safe'], $row));
                }
                fclose($out);
            });
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * يقرا محتوى CSV (UTF-8 أو Windows-1256 من Excel العربي، بفاصلة أو فاصلة منقوطة أو Tab).
     * @return array{headers:string[],rows:array<int,array<string,string>>,lines:int[]}
     */
    public static function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = strtr($content, self::CP1256);   // Excel العربي القديم بيحفظ Windows-1256
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $delims = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($delims);
        $delimiter = (string) array_key_first($delims);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);

        $headers = null;
        $rows = [];
        $lines = [];
        $line = 0;
        while (($cols = fgetcsv($fh, 0, $delimiter)) !== false) {
            $line++;
            if ($cols === [null] || count(array_filter($cols, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if ($headers === null) {
                $headers = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $cols);
                continue;
            }
            $assoc = [];
            foreach ($headers as $i => $h) {
                $assoc[$h] = trim((string) ($cols[$i] ?? ''));
            }
            $rows[] = $assoc;
            $lines[] = $line;
        }
        fclose($fh);

        return ['headers' => $headers ?? [], 'rows' => $rows, 'lines' => $lines, 'delimiter' => $delimiter];
    }

    /** أرقام عربية/هندية وفاصلة عشرية → رقم عادي (أو null لو مش رقم) */
    public static function number(string $v, string $delimiter = ','): ?string
    {
        $v = strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => '', ' ' => '']);
        if ($delimiter !== ',') {
            $v = str_replace(',', '.', $v);
        }

        return is_numeric($v) ? $v : null;
    }
}

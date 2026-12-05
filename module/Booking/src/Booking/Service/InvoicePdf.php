<?php
namespace Booking\Service;

/**
 * A4 letter layout using the built-in PDF fonts. All monetary values are
 * rendered from the immutable invoice; the layout never recalculates totals.
 */
class InvoicePdf
{
    private const LEFT = 70;
    private const RIGHT = 525;
    private const TEAL = '0.00 0.52 0.48';
    private const INK = '0.10 0.14 0.17';

    /** Helvetica widths in thousandths of an em (ASCII). */
    private const WIDTHS = [
        278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,
        556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
        1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,
        667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
        333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,
        556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,
    ];

    private static function encode(string $text): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT', str_replace(["\r", "\n", "\t"], ' ', $text));
        return $encoded === false ? '' : $encoded;
    }

    private static function width(string $text, float $size, bool $bold = false): float
    {
        $width = 0;
        foreach (str_split(self::encode($text)) as $char) {
            $code = ord($char);
            $width += self::WIDTHS[$code - 32] ?? 556;
        }
        return $width * $size / 1000 * ($bold ? 1.06 : 1);
    }

    private static function text(string $text, float $x, float $y, float $size = 9, bool $bold = false, string $align = 'left', string $color = self::INK): string
    {
        if ($align !== 'left') $x -= self::width($text, $size, $bold) / ($align === 'center' ? 2 : 1);
        $encoded = str_replace(['\\','(',')'], ['\\\\','\\(','\\)'], self::encode($text));
        return sprintf("%s rg BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n", $color, $bold ? 'F2' : 'F1', $size, $x, $y, $encoded);
    }

    private static function line(float $x1, float $x2, float $y, float $weight = 0.7): string
    {
        return sprintf("0.12 0.16 0.18 RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $weight, $x1, $y, $x2, $y);
    }

    private static function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if (self::width($candidate, $size, $bold) <= $width) {
                    $line = $candidate;
                    continue;
                }
                if ($line !== '') $lines[] = $line;
                $line = '';
                // Long names, references and IBANs must not overflow a column.
                foreach (preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                    if ($line !== '' && self::width($line.$character, $size, $bold) > $width) {
                        $lines[] = $line;
                        $line = '';
                    }
                    $line .= $character;
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    private static function date(string $date): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) ? "$m[3].$m[2].$m[1]" : $date;
    }

    /**
     * Recorded descriptions carry the original booked time range. Display its
     * duration and an effective net hourly rate, not a mutable tariff. For a
     * cancellation use the charged duration and the recorded net fee.
     */
    private static function row(array $item, callable $money): array
    {
        $description = (string)$item['description'];
        $duration = '–'; $unit = '–';
        if (preg_match('/^(\d{2}):(\d{2})[–-](\d{2}):(\d{2})\s+/u', $description, $m)) {
            $minutes = (int)$m[3]*60+(int)$m[4]-(int)$m[1]*60-(int)$m[2];
            if ($minutes <= 0) $minutes += 1440;
            if ($minutes > 0 && $minutes <= 1440) {
                $duration = rtrim(rtrim(number_format($minutes/60, 2, ',', ''), '0'), ',');
                $unit = $money((int)round((int)$item['net_cents']*60/$minutes));
            }
        } elseif (preg_match('/^Stornogebühr\s+\d+%\s+\((\d+) Min\.\)/u', $description, $m)) {
            $minutes = (int)$m[1];
            $duration = rtrim(rtrim(number_format($minutes/60, 2, ',', ''), '0'), ',');
            if ($minutes > 0) $unit = $money((int)round((int)$item['net_cents']*60/$minutes));
        }
        if ((int)$item['vat_rate'] !== 0) $description .= ' (USt '.(int)$item['vat_rate'].' %)';
        return [$description, self::date($item['service_date']), $duration, $unit, $money((int)$item['net_cents'])];
    }

    public static function render(array $invoice, array $items): string
    {
        $snapshot = json_decode($invoice['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $issuer = $snapshot['issuer']; $recipient = $snapshot['recipient'];
        $money = fn($c) => ($invoice['currency'] === 'EUR' ? '€ '.BillingService::money((int)$c) : BillingService::money((int)$c).' '.$invoice['currency']);
        $preview = !empty($invoice['preview']);
        $number = BillingService::number($invoice);
        $logo = null;
        if (!empty($snapshot['logo'])) {
            $bytes = base64_decode($snapshot['logo'], true);
            if ($bytes === false) throw new \RuntimeException('Ungültiges gespeichertes Rechnungslogo.');
            $logo = InvoiceLogo::decode($bytes);
        }

        $addressLines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)$issuer['address']))));
        // The address may already start with the organization name.
        if ($addressLines && strcasecmp($addressLines[0], trim($issuer['name'])) === 0) array_shift($addressLines);
        $sender = implode(', ', array_filter(array_merge([trim($issuer['name'])], $addressLines)));
        $place = trim($issuer['place'] ?? '');
        if ($place === '' && $addressLines && preg_match('/^\d{4,5}\s+(.+)$/u', end($addressLines), $m)) $place = $m[1];
        $date = ($place !== '' ? $place.', ' : '').self::date($invoice['issued_at']);
        $title = $preview ? 'Honorarnote – Vorschau' : 'Honorarnote Nr. '.$number;

        // The footer contains only explicitly configured bank details.
        $footerBlocks = [
            'BANKVERBINDUNG' => $issuer['bank_details'] ?? '',
        ];
        $footer = '';
        $footerLines = [];
        foreach ($footerBlocks as $label=>$value) {
            if (trim((string)$value) === '') continue;
            $footerLines[] = [$label, true];
            foreach (self::wrap((string)$value, 195, 7) as $line) $footerLines[] = [$line, false];
            $footerLines[] = ['', false];
        }
        // If custom footer content is exceptionally long, move the excess to
        // the final document body instead of allowing it to overlap the table.
        $overflowFooter = [];
        if (count($footerLines) > 21) {
            $overflowFooter = array_slice($footerLines, 21);
            $footerLines = array_slice($footerLines, 0, 21);
        }
        $footerTop = 24 + count($footerLines)*8;
        $fy = $footerTop;
        foreach ($footerLines as [$line,$heading]) {
            $footer .= self::text($line, self::RIGHT, $fy, 7, $heading, 'right', $heading ? self::TEAL : self::INK);
            $fy -= 8;
        }
        $bottom = max(68, $footerTop + 18);

        $header = function (bool $first) use ($logo, $issuer, $sender, $recipient, $date, $title, $preview, $invoice, $number): array {
            $stream = '';
            if ($logo) {
                $scale = min(170/$logo['width'], 85/$logo['height']);
                $w = $logo['width']*$scale; $h = $logo['height']*$scale;
                $stream .= sprintf("q %.3F 0 0 %.3F %.3F %.3F cm /Logo Do Q\n", $w, $h, self::RIGHT-$w, 814-$h);
            } else {
                $hy = 804;
                foreach (self::wrap($issuer['name'], 230, 14, true) as $line) {
                    $stream .= self::text($line, self::RIGHT, $hy, 14, true, 'right', self::TEAL);
                    $hy -= 17;
                }
            }
            if (!$first) {
                $stream .= self::text($title.' – Fortsetzung', self::LEFT, 712, 12, true);
                return [$stream, 686];
            }
            $y = 681;
            foreach (self::wrap($sender, 455, 7) as $line) {
                $stream .= self::text($line, self::LEFT, $y, 7);
                $y -= 10;
            }
            $y -= 14;
            $stream .= self::text($date, self::RIGHT, $y, 9, false, 'right');
            $vatId = trim((string)($issuer['vat_id'] ?? ''));
            if ($vatId !== '') {
                $stream .= self::text('UID: '.$vatId, self::RIGHT, $y-13, 9, false, 'right');
            }
            $recipientY = $y;
            foreach (self::wrap(trim($recipient['name']."\n".$recipient['address']), 260, 10) as $line) {
                $stream .= self::text($line, self::LEFT, $recipientY, 10);
                $recipientY -= 13;
            }
            $y = min(550, $recipientY-23);
            $stream .= self::text($title, (self::LEFT+self::RIGHT)/2, $y, 16, false, 'center');
            $y -= 20;
            $stream .= self::text('Leistungszeitraum: '.substr($invoice['period'],5,2).'/'.substr($invoice['period'],0,4), (self::LEFT+self::RIGHT)/2, $y, 9, false, 'center');
            if ($preview) {
                $y -= 15;
                $stream .= self::text('VORSCHAU - KEINE RECHNUNG / Keine Rechnungsnummer vergeben.', (self::LEFT+self::RIGHT)/2, $y, 9, true, 'center', self::TEAL);
            }
            return [$stream, $y-24];
        };

        $pages = [];
        [$stream,$y] = $header(true);
        $nextPage = function () use (&$pages, &$stream, &$y, $header): void {
            $pages[] = $stream;
            [$stream,$y] = $header(false);
        };
        $paragraph = function (string $text, float $size = 9, float $gap = 8) use (&$stream, &$y, $bottom, $nextPage): void {
            if (trim($text) === '') return;
            foreach (self::wrap($text, self::RIGHT-self::LEFT, $size) as $line) {
                if ($y < $bottom+12) $nextPage();
                $stream .= self::text($line, self::LEFT, $y, $size);
                $y -= $size+4;
            }
            $y -= $gap;
        };
        $paragraph(BillingService::recipientSalutation($recipient));
        $paragraph(($issuer['intro'] ?? '') ?: 'Für die Nutzung der Räumlichkeiten stelle ich Ihnen folgende Leistungen in Rechnung:');
        foreach ($invoice['warnings']??[] as $warning) $paragraph('Hinweis: '.$warning);

        $tableHeader = function () use (&$stream, &$y): void {
            $stream .= self::text('Leistung', self::LEFT, $y, 9, true);
            $stream .= self::text('Datum', 315, $y, 9, true, 'right');
            $stream .= self::text('Dauer (h)', 375, $y, 9, true, 'right');
            $stream .= self::text('Netto/h', 445, $y, 9, true, 'right');
            $stream .= self::text('Netto gesamt', self::RIGHT, $y, 9, true, 'right');
            $y -= 7;
            $stream .= self::line(self::LEFT, self::RIGHT, $y);
            $y -= 14;
        };
        if ($y < $bottom+48) $nextPage();
        $tableHeader();
        $taxGroups = [];
        foreach ($items as $item) {
            [$description,$day,$duration,$unit,$total] = self::row($item,$money);
            $descriptionLines = self::wrap($description, 182, 9);
            // Break very long descriptions over pages while keeping their
            // monetary columns on the first line only.
            foreach ($descriptionLines as $i=>$line) {
                if ($y < $bottom+12) {
                    $nextPage();
                    $tableHeader();
                }
                $stream .= self::text($line, self::LEFT, $y, 9);
                if ($i === 0) {
                    $stream .= self::text($day, 315, $y, 9, false, 'right');
                    $stream .= self::text($duration, 375, $y, 9, false, 'right');
                    $stream .= self::text($unit, 445, $y, 9, false, 'right');
                    $stream .= self::text($total, self::RIGHT, $y, 9, false, 'right');
                }
                $y -= 13;
            }
            $y -= 3;
            $rate = (int)$item['vat_rate'];
            $taxGroups[$rate] = ($taxGroups[$rate]??0)+(int)$item['tax_cents'];
        }
        $stream .= self::line(self::LEFT, self::RIGHT, $y+4);
        $y -= 16;

        $taxNote = trim($issuer['tax_note'] ?? '');
        $taxLines = $taxNote === '' ? [] : self::wrap($taxNote, 295, 9);
        $totalHeight = 46+count($taxGroups)*14+count($taxLines)*13;
        if ($y-$totalHeight < $bottom) $nextPage();
        $sum = function (string $label, string $amount, bool $bold = false) use (&$stream, &$y): void {
            $stream .= self::text($label, 445, $y, 9, $bold, 'right');
            $stream .= self::text($amount, self::RIGHT, $y, 9, $bold, 'right');
            $y -= 15;
        };
        $sum('Honorarbetrag netto:', $money($invoice['net_cents']));
        ksort($taxGroups);
        foreach ($taxGroups as $rate=>$tax) {
            if ($rate !== 0 || $taxNote === '') {
                if ($y < $bottom+15) $nextPage();
                $sum('USt '.$rate.' %:', $money($tax));
            }
        }
        foreach ($taxLines as $line) {
            if ($y < $bottom+12) $nextPage();
            $stream .= self::text($line, self::RIGHT, $y, 9, false, 'right');
            $y -= 13;
        }
        if ($y < $bottom+30) $nextPage();
        $stream .= self::line(235, self::RIGHT, $y-2, 1.5);
        $y -= 17;
        $sum('Honorarsumme:', $money($invoice['total_cents']), true);
        $y -= 15;
        $paragraph($issuer['payment'] ?? '');
        $paragraph('Mit freundlichen Grüßen', 9, 2);
        $paragraph(($issuer['signature'] ?? '') ?: $issuer['name']);
        foreach ($overflowFooter as [$line,$heading]) $paragraph($line, 8, 0);
        $pages[] = $stream;

        $objects = [1=>'<< /Type /Catalog /Pages 2 0 R >>',
            3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $firstPageId = 5;
        $imageResource = '';
        if ($logo) {
            $imageId = 5;
            $maskId = $logo['mask'] !== null ? 6 : null;
            $maskRef = $maskId ? ' /SMask '.$maskId.' 0 R' : '';
            $objects[$imageId] = "<< /Type /XObject /Subtype /Image /Width ".$logo['width']." /Height ".$logo['height']." /ColorSpace /".$logo['space']." /BitsPerComponent 8 /Filter /".$logo['filter'].$maskRef." /Length ".strlen($logo['data'])." >>\nstream\n".$logo['data']."\nendstream";
            if ($maskId) {
                $objects[$maskId] = "<< /Type /XObject /Subtype /Image /Width ".$logo['width']." /Height ".$logo['height']." /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ".strlen($logo['mask'])." >>\nstream\n".$logo['mask']."\nendstream";
            }
            $firstPageId = $maskId ? 7 : 6;
            $imageResource = ' /XObject << /Logo 5 0 R >>';
        }
        $kids = [];
        foreach ($pages as $index=>$page) {
            $p = $firstPageId+$index*2; $c = $p+1; $kids[] = "$p 0 R";
            $page .= $footer;
            if (count($pages) > 1) $page .= self::text('Seite '.($index+1).' / '.count($pages), self::LEFT, 28, 8);
            $objects[$p] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>$imageResource >> /Contents $c 0 R >>";
            $objects[$c] = "<< /Length ".strlen($page)." >>\nstream\n".$page."endstream";
        }
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';
        ksort($objects); $pdf = "%PDF-1.4\n"; $offsets = [0];
        foreach ($objects as $id=>$object) { $offsets[$id] = strlen($pdf); $pdf .= "$id 0 obj\n$object\nendobj\n"; }
        $xref = strlen($pdf); $pdf .= "xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        for ($i=1;$i<count($offsets);$i++) $pdf .= sprintf("%010d 00000 n \n",$offsets[$i]);
        return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}

<?php
// OxyFit - Pure PHP Lightweight PDF Document Generator (PDF 1.4)
// Generates genuine downloadable PDF binaries with tables & headers without external dependencies.

function pdfEscapeText($text) {
    $text = (string)$text;
    // Transcode Unicode to Windows-1252 (WinAnsiEncoding) so non-ASCII text like currency symbols renders properly.
    $map = [
        '₹' => 'Rs. ',
        '–' => '-', '—' => '-', '−' => '-',
        '‘' => "'", '’' => "'", '“' => '"', '”' => '"',
        '…' => '...', '•' => '-', "\xC2\xA0" => ' ',
        '→' => '->', '←' => '<-', '≤' => '<=', '≥' => '>=', '×' => 'x', '✓' => 'v', '✔' => 'v',
        "\t" => ' ', "\r" => ' ', "\n" => ' '
    ];
    $text = strtr($text, $map);

    $converted = false;
    if (function_exists('iconv')) {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($encoded !== false) {
            $text = $encoded;
            $converted = true;
        }
    }
    if (!$converted && function_exists('mb_convert_encoding')) {
        $encoded = @mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        if (is_string($encoded)) {
            $text = $encoded;
            $converted = true;
        }
    }
    if (!$converted) {
        $text = preg_replace('/[^\x20-\x7E]/', ' ', $text);
    }

    // Strip remaining PDF control characters while preserving printable WinAnsi bytes.
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $text);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pdfTruncateText($text, $maxChars) {
    $text = (string)$text;
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxChars, 'UTF-8');
    }
    return substr($text, 0, $maxChars);
}

function generateSimpleReportPdf($title, $subtitle, array $summaryLines, array $headers, array $rows) {
    $pages = [];
    $y = 770;
    $pageStreams = [];
    $current = [];

    $addLine = function ($str, $x, $yPos, $size = 10, $bold = false) use (&$current) {
        $font = $bold ? 'F2' : 'F1';
        $escaped = pdfEscapeText($str);
        $current[] = "BT /{$font} {$size} Tf {$x} {$yPos} Td ({$escaped}) Tj ET";
    };

    $startPage = function ($isFirst = false) use (&$current, &$y, $title, $subtitle, $summaryLines, $headers, $addLine) {
        $current = [];
        $y = 780;
        // Header Bar
        $current[] = "0.85 0.02 0.16 rg 36 765 523 28 re f 0 0 0 rg";
        $current[] = "1 1 1 rg";
        $addLine($title, 44, 775, 13, true);
        $current[] = "0 0 0 rg";
        $y = 746;
        $addLine($subtitle, 36, $y, 9, false);
        $y -= 16;

        if ($isFirst && !empty($summaryLines)) {
            foreach ($summaryLines as $sl) {
                $addLine($sl, 36, $y, 9, true);
                $y -= 13;
            }
            $y -= 6;
        }

        // Table Header
        $current[] = "0.94 0.96 0.98 rg 36 " . ($y - 4) . " 523 16 re f 0 0 0 rg";
        $colCount = max(1, count($headers));
        $colWidth = 515 / $colCount;
        foreach ($headers as $i => $h) {
            $addLine(pdfTruncateText($h, 22), 40 + ($i * $colWidth), $y, 8, true);
        }
        $y -= 18;
    };

    $startPage(true);

    $colCount = max(1, count($headers));
    $colWidth = 515 / $colCount;

    foreach ($rows as $row) {
        if ($y < 52) {
            $pageStreams[] = implode("\n", $current);
            $startPage(false);
        }
        foreach ($row as $i => $cell) {
            $maxChars = max(10, (int)floor($colWidth / 5));
            $addLine(pdfTruncateText($cell, $maxChars), 40 + ($i * $colWidth), $y, 8, false);
        }
        $y -= 14;
    }

    if (empty($rows)) {
        $addLine('No records available for the selected filters.', 40, $y, 9, false);
    }

    $pageStreams[] = implode("\n", $current);

    // Build PDF object table
    $objects = [];
    $objects[] = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj";

    $pageObjIds = [];
    $nextId = 5; // 3 = F1, 4 = F2
    foreach ($pageStreams as $idx => $streamContent) {
        $pageObjId = $nextId++;
        $contentObjId = $nextId++;
        $pageObjIds[] = $pageObjId;
        $len = strlen($streamContent);
        $objects[$pageObjId] = "{$pageObjId} 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentObjId} 0 R >> endobj";
        $objects[$contentObjId] = "{$contentObjId} 0 obj << /Length {$len} >> stream\n{$streamContent}\nendstream endobj";
    }

    $kidsStr = implode(' ', array_map(fn($id) => "{$id} 0 R", $pageObjIds));
    $objects[2] = "2 0 obj << /Type /Pages /Kids [{$kidsStr}] /Count " . count($pageObjIds) . " >> endobj";
    $objects[3] = "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj";
    $objects[4] = "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >> endobj";

    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $id => $objBody) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $objBody . "\n";
    }
    $xrefOffset = strlen($pdf);
    $totalObjs = count($objects) + 1;
    $pdf .= "xref\n0 {$totalObjs}\n0000000000 65535 f \n";
    for ($i = 1; $i < $totalObjs; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    }
    $pdf .= "trailer << /Size {$totalObjs} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

    return $pdf;
}

// ============================================================================
// Branded Business Document PDF builder (invoices, payslips, statements)
// Pure PHP, zero dependencies. Layout follows the OxyFit brand kit finance
// templates (OxyFit Invoice.xlsx / OxyFit Payslip.xlsx): brand mark, red accent
// rule, structured meta, item tables, totals and legal footer.
// ============================================================================

function oxyfitPdfFindLogoFile(): ?string {
    $candidates = [
        __DIR__ . '/../../assets/oxyfit-icon.png',
        __DIR__ . '/../../assets/brandkit/logos/oxyfit-logo-dark.png',
        __DIR__ . '/../../assets/oxyfit-logo-dark.png',
    ];
    foreach ($candidates as $file) {
        if (is_file($file)) return $file;
    }
    return null;
}

function oxyfitPdfPngInfo(string $file): ?array {
    $data = @file_get_contents($file);
    if ($data === false || substr($data, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    $w = $h = $bitDepth = $colorType = 0;
    if (strlen($data) >= 29) {
        $info = unpack('Nw/Nh/Cbd/Cct', substr($data, 16, 10));
        $w = (int)$info['w']; $h = (int)$info['h']; $bitDepth = (int)$info['bd']; $colorType = (int)$info['ct'];
    }
    if ($w <= 0 || $h <= 0 || $bitDepth !== 8) return null;
    // Only RGB / grayscale PNGs are embedded without an alpha mask; RGBA falls back to icon.
    if (!in_array($colorType, [0, 2], true)) return null;
    $idat = '';
    $pos = 8;
    while ($pos + 8 <= strlen($data)) {
        $len = unpack('N', substr($data, $pos, 4))[1];
        $type = substr($data, $pos + 4, 4);
        $chunk = substr($data, $pos + 8, $len);
        if ($type === 'IDAT') $idat .= $chunk;
        if ($type === 'IEND') break;
        $pos += 12 + $len;
    }
    if ($idat === '') return null;
    return [
        'width' => $w, 'height' => $h, 'colorType' => $colorType,
        'colors' => $colorType === 0 ? 1 : 3, 'idat' => $idat,
        'colorspace' => $colorType === 0 ? 'DeviceGray' : 'DeviceRGB',
    ];
}

/**
 * Render a branded document. Returns raw PDF bytes.
 * Supported keys: title, subtitle, docNoLabel, docNo, meta (array of [label, value]),
 * fromTitle, fromLines, toTitle, toLines, sectionTitle, headers, rows, colWidths,
 * totals (array of [label, value, bold?]), notesTitle, notes (list of strings),
 * footerLines, accent (hex), currency, statusBadge.
 */
function oxyfitGenerateBrandedDocumentPdf(array $doc): string {
    $W = 595.0; $H = 842.0;
    $accentHex = preg_replace('/[^0-9A-Fa-f]/', '', (string)($doc['accent'] ?? 'DA092D')) ?: 'DA092D';
    if (strlen($accentHex) === 3) $accentHex = $accentHex[0].$accentHex[0].$accentHex[1].$accentHex[1].$accentHex[2].$accentHex[2];
    $accent = [hexdec(substr($accentHex, 0, 2)) / 255, hexdec(substr($accentHex, 2, 2)) / 255, hexdec(substr($accentHex, 4, 2)) / 255];
    $ink = [0.059, 0.090, 0.169];
    $muted = [0.392, 0.455, 0.545];
    $lineColor = [0.886, 0.910, 0.941];
    $soft = [0.973, 0.980, 0.988];

    $logo = null;
    $logoFile = oxyfitPdfFindLogoFile();
    if ($logoFile) $logo = oxyfitPdfPngInfo($logoFile);

    $pages = [];
    $current = [];
    $y = $H - 48;
    $pageNo = 1;

    $add = static function (string $cmd) use (&$current): void { $current[] = $cmd; };
    $rgb = static function (array $c): string { return sprintf('%.3F %.3F %.3F', $c[0], $c[1], $c[2]); };
    $text = static function (string $str, float $x, float $yPos, float $size = 9.0, bool $bold = false, ?array $color = null, bool $rightAlign = false) use (&$current, $rgb, $ink, $W): void {
        $font = $bold ? 'F2' : 'F1';
        $esc = pdfEscapeText($str);
        if ($rightAlign) {
            $approxWidth = (strlen($str) * $size * 0.5);
            $x = max(36.0, $x - $approxWidth);
        }
        $c = $color ?? $ink;
        $current[] = sprintf('q %s rg BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET Q', $rgb($c), $font, $size, $x, $yPos, $esc);
    };
    $rect = static function (float $x, float $yPos, float $w, float $h, array $color) use (&$current, $rgb): void {
        $current[] = sprintf('q %s rg %.2f %.2f %.2f %.2f re f Q', $rgb($color), $x, $yPos, $w, $h);
    };
    $line = static function (float $x1, float $y1, float $x2, float $y2, array $color, float $width = 0.7) use (&$current, $rgb): void {
        $current[] = sprintf('q %s RG %.2f w %.2f %.2f m %.2f %.2f l S Q', $rgb($color), $width, $x1, $y1, $x2, $y2);
    };
    $wrap = static function (string $str, int $maxChars): array {
        $str = trim(preg_replace('/\s+/', ' ', $str));
        if ($str === '') return [];
        $out = [];
        $words = explode(' ', $str);
        $lineStr = '';
        foreach ($words as $word) {
            $candidate = $lineStr === '' ? $word : ($lineStr . ' ' . $word);
            if (strlen($candidate) <= $maxChars) {
                $lineStr = $candidate;
            } else {
                if ($lineStr !== '') $out[] = $lineStr;
                if (strlen($word) > $maxChars) {
                    foreach (str_split($word, $maxChars) as $chunk) $out[] = $chunk;
                    $lineStr = '';
                } else {
                    $lineStr = $word;
                }
            }
        }
        if ($lineStr !== '') $out[] = $lineStr;
        return $out;
    };

    $drawHeader = static function (bool $first) use ($W, $H, $accent, $ink, $muted, $lineColor, $logo, $text, $rect, $line, $doc, &$current, &$y, &$pageNo): void {
        $current = [];
        $y = $H - 40;
        // Brand mark
        if ($logo && !empty($logo['imageObj'])) {
            $logoH = 30.0;
            $logoW = $logoH * ($logo['width'] / max(1, $logo['height']));
            if ($logoW > 46) { $logoW = 46; $logoH = 46 * ($logo['height'] / max(1, $logo['width'])); }
            $rect(36, $y - $logoH + 6, $logoW, $logoH, [1, 1, 1]);
            $current[] = sprintf('q %.2f 0 0 %.2f 36 %.2f cm /ImLogo Do Q', $logoW, $logoH, $y - $logoH + 6);
        }
        $brandX = 36 + 54;
        $text('OxyFit', $brandX, $y - 4, 18, true, $accent);
        $text('CONZEX GLOBAL PRIVATE LIMITED', $brandX, $y - 17, 7.2, false, $muted);
        // Title right
        $title = strtoupper((string)($doc['title'] ?? 'DOCUMENT'));
        $text($title, $W - 36, $y - 4, 20, true, $ink, true);
        $docNo = (string)($doc['docNo'] ?? '');
        if ($docNo !== '') {
            $text(($doc['docNoLabel'] ?? 'NO.') . ' ' . $docNo, $W - 36, $y - 18, 8.5, true, $accent, true);
        }
        // Accent rule
        $line(36, $y - 34, $W - 36, $y - 34, $accent, 2.2);
        $y -= 50;
        if (!$first) {
            $y -= 4;
            $text('Continued (page ' . $pageNo . ')', 36, $y, 8, false, $muted);
            $y -= 12;
        }
    };

    $flushPage = static function () use (&$pages, &$current, $drawHeader, &$pageNo, &$y, $W, $text, $muted, $line, $lineColor): void {
        // Footer rule + page number
        $line(36, 42, $W - 36, 42, $lineColor, 0.6);
        $text('Page ' . $pageNo, $W - 36, 30, 7.5, false, $muted, true);
        $pages[] = implode("\n", $current);
    };

    // Run drawHeader once logo object id known later; we store page streams then patch object ids via placeholder token.
    $drawHeader(true);

    // Meta block
    $meta = is_array($doc['meta'] ?? null) ? $doc['meta'] : [];
    if (!empty($meta)) {
        $colCount = min(4, max(1, count($meta)));
        $colW = ($W - 72) / $colCount;
        $rowCount = (int)ceil(count($meta) / $colCount);
        $boxH = $rowCount * 26 + 10;
        $rect(36, $y - $boxH + 8, $W - 72, $boxH, $soft);
        $i = 0;
        foreach ($meta as $pair) {
            $col = $i % $colCount;
            $row = intdiv($i, $colCount);
            $x = 46 + $col * $colW;
            $yy = $y - 8 - $row * 26;
            $text(strtoupper((string)($pair[0] ?? '')), $x, $yy, 6.5, true, $muted);
            $text((string)($pair[1] ?? '—'), $x, $yy - 11, 8.2, true);
            $i++;
        }
        $y -= ($boxH + 16);
    }

    // From / Bill to
    $fromLines = array_values(array_filter(array_map('strval', (array)($doc['fromLines'] ?? []))));
    $toLines = array_values(array_filter(array_map('strval', (array)($doc['toLines'] ?? []))));
    if (!empty($fromLines) || !empty($toLines)) {
        $half = ($W - 72 - 16) / 2;
        $maxLines = max(count($fromLines), count($toLines), 1);
        $boxH = 24 + $maxLines * 12;
        $rect(36, $y - $boxH + 10, $half, $boxH, $soft);
        $rect(36 + $half + 16, $y - $boxH + 10, $half, $boxH, [1, 1, 1]);
        $line(36 + $half + 16, $y - $boxH + 10, 36 + $half + 16, $y + 10, $lineColor, 0.6);
        $text(strtoupper((string)($doc['fromTitle'] ?? 'FROM')), 46, $y, 6.8, true, $accent);
        $text(strtoupper((string)($doc['toTitle'] ?? 'BILL TO')), 46 + $half + 16, $y, 6.8, true, $accent);
        $yy = $y - 14;
        if (!empty($fromLines)) $text($fromLines[0], 46, $yy, 9, true);
        $yy -= 11;
        foreach (array_slice($fromLines, 1) as $l) { $text($l, 46, $yy, 7.8, false, $muted); $yy -= 11; }
        $yy = $y - 14;
        if (!empty($toLines)) $text($toLines[0], 46 + $half + 16, $yy, 9, true);
        $yy -= 11;
        foreach (array_slice($toLines, 1) as $l) { $text($l, 46 + $half + 16, $yy, 7.8, false, $muted); $yy -= 11; }
        $y -= ($boxH + 14);
    }

    // Items table
    $headers = array_values((array)($doc['headers'] ?? []));
    $rows = array_values((array)($doc['rows'] ?? []));
    $colWidths = array_values((array)($doc['colWidths'] ?? []));
    if (!empty($headers)) {
        if (empty($colWidths) || count($colWidths) !== count($headers)) {
            $colWidths = array_fill(0, count($headers), ($W - 72) / max(1, count($headers)));
        } else {
            $sum = array_sum($colWidths);
            if ($sum <= 0) $sum = 1;
            $colWidths = array_map(static fn($cw) => ((float)$cw / $sum) * ($W - 72), $colWidths);
        }
        $drawTableHead = function () use (&$y, $headers, $colWidths, $text, $rect, $muted, $line, $lineColor, $W): void {
            $rect(36, $y - 4, $W - 72, 18, [0.953, 0.965, 0.980]);
            $line(36, $y - 4, $W - 36, $y - 4, $lineColor, 0.6);
            $x = 42;
            foreach ($headers as $i => $h) {
                $cw = $colWidths[$i] ?? 60;
                $label = strtoupper((string)$h);
                if ($i > 0 && in_array($label, ['QTY', 'RATE', 'AMOUNT', 'TOTAL', 'DEDUCTIONS', 'EARNINGS'], true)) {
                    $text($label, $x + $cw - 6, $y, 6.8, true, $muted, true);
                } else {
                    $text($label, $x, $y, 6.8, true, $muted);
                }
                $x += $cw;
            }
            $y -= 24;
        };
        $drawTableHead();
        foreach ($rows as $row) {
            if ($y < 150) {
                $flushPage();
                $pageNo++;
                $drawHeader(false);
                $drawTableHead();
            }
            $x = 42;
            $wrappedCells = [];
            $maxLines = 1;
            foreach ($headers as $i => $_) {
                $cw = $colWidths[$i] ?? 60;
                $maxChars = max(8, (int)floor($cw / 4.6));
                $cellLines = $wrap((string)($row[$i] ?? ''), $maxChars);
                if (empty($cellLines)) $cellLines = [''];
                $wrappedCells[$i] = $cellLines;
                $maxLines = max($maxLines, count($cellLines));
            }
            $rowH = max(16, $maxLines * 11 + 5);
            foreach ($headers as $i => $_) {
                $cw = $colWidths[$i] ?? 60;
                $yy = $y;
                foreach ($wrappedCells[$i] as $lineIdx => $lineStr) {
                    $isNumeric = $i > 0 && in_array(strtoupper((string)$headers[$i]), ['QTY', 'RATE', 'AMOUNT', 'TOTAL', 'DEDUCTIONS', 'EARNINGS'], true);
                    if ($isNumeric) $text($lineStr, $x + $cw - 6, $yy, 8.0, $lineIdx === 0 && $i === count($headers) - 1, null, true);
                    else $text($lineStr, $x, $yy, 8.0, $lineIdx === 0 && $i === 0);
                    $yy -= 11;
                }
                $x += $cw;
            }
            $line(36, $y - $rowH + 10, $W - 36, $y - $rowH + 10, [0.941, 0.953, 0.973], 0.5);
            $y -= $rowH;
        }
        if (empty($rows)) {
            $text('No line items.', 42, $y, 8.5, false, $muted);
            $y -= 18;
        }
        $y -= 10;
    }

    // Totals block (right aligned) and optional notes (left)
    $totals = is_array($doc['totals'] ?? null) ? $doc['totals'] : [];
    $notes = array_values(array_filter(array_map('strval', (array)($doc['notes'] ?? []))));
    if (!empty($totals)) {
        $boxW = 220.0;
        $boxX = $W - 36 - $boxW;
        $startY = $y;
        $tupleY = $y;
        foreach ($totals as $tuple) {
            $label = (string)($tuple[0] ?? '');
            $value = (string)($tuple[1] ?? '');
            $bold = !empty($tuple[2]);
            if ($bold) {
                $rect($boxX, $tupleY - 17, $boxW, 20, $soft);
                $line($boxX, $tupleY + 3, $boxX + $boxW, $tupleY + 3, $lineColor, 0.6);
                $text($label, $boxX + 8, $tupleY - 6, 9.5, true, $ink);
                $text($value, $boxX + $boxW - 8, $tupleY - 6, 10.5, true, $accent, true);
                $tupleY -= 26;
            } else {
                $text($label, $boxX + 8, $tupleY, 8.2, false, $muted);
                $text($value, $boxX + $boxW - 8, $tupleY, 8.5, true, $ink, true);
                $tupleY -= 14;
            }
        }
        if (!empty($notes)) {
            $noteX = 36;
            $maxW = $boxX - 36 - 14;
            $maxChars = max(28, (int)floor($maxW / 4.4));
            $yy = $startY;
            if (!empty($doc['notesTitle'])) {
                $text(strtoupper((string)$doc['notesTitle']), $noteX, $yy, 6.8, true, $accent);
                $yy -= 12;
            }
            foreach ($notes as $n) {
                foreach ($wrap($n, $maxChars) as $l) {
                    $text($l, $noteX, $yy, 7.8, false, $muted);
                    $yy -= 10;
                }
            }
        }
        $y = min($tupleY, $y) - 12;
    } elseif (!empty($notes)) {
        if (!empty($doc['notesTitle'])) {
            $text(strtoupper((string)$doc['notesTitle']), 36, $y, 6.8, true, $accent);
            $y -= 12;
        }
        foreach ($notes as $n) {
            foreach ($wrap($n, 105) as $l) {
                $text($l, 36, $y, 7.8, false, $muted);
                $y -= 10;
            }
        }
        $y -= 8;
    }

    // Footer legal block
    $footerLines = array_values(array_filter(array_map('strval', (array)($doc['footerLines'] ?? []))));
    if (empty($footerLines)) {
        $footerLines = function_exists('oxyfitPdfTemplateFooterLines') ? oxyfitPdfTemplateFooterLines() : [
            'CONZEX GLOBAL PRIVATE LIMITED',
            'Registered office  Flat No.D-403, Atulya Nirman, Kate Wasti, Punawale, Pune, Pune City, Maharashtra, India, 411033',
            'CIN U62090PN2024PTC233073  |  GSTIN 27AAMCC0247J1ZK',
            'www.oxyfit.org  |  enquiry@oxyfit.org',
        ];
    }
    $footerH = 12 + count($footerLines) * 10;
    if ($y < $footerH + 70) {
        $flushPage();
        $pageNo++;
        $drawHeader(false);
    }
    $fy = 60;
    $line(36, $fy + 14, $W - 36, $fy + 14, $lineColor, 0.6);
    foreach (array_reverse($footerLines) as $fl) {
        $isFirst = false;
        $text($fl, 36, $fy, $fl === $footerLines[0] ? 7.8 : 7.0, $fl === $footerLines[0], $fl === $footerLines[0] ? $ink : $muted);
        $fy -= 10;
    }
    $flushPage();

    // Build PDF objects. Object IDs: 1 catalog, 2 pages, 3 F1, 4 F2, 5 logo image (if any), then pages+contents.
    $objects = [];
    $objects[1] = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj";
    $objects[3] = "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj";
    $objects[4] = "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >> endobj";
    $nextId = 6;
    $imageRef = '';
    if ($logo) {
        $imgId = 5;
        $imageRef = "/XObject << /ImLogo {$imgId} 0 R >>";
        $idat = $logo['idat'];
        $objects[$imgId] = "{$imgId} 0 obj << /Type /XObject /Subtype /Image /Width {$logo['width']} /Height {$logo['height']} /ColorSpace /{$logo['colorspace']} /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors {$logo['colors']} /BitsPerComponent 8 /Columns {$logo['width']} >> /Length " . strlen($idat) . " >> stream\n{$idat}\nendstream endobj";
    }
    $resources = "/Font << /F1 3 0 R /F2 4 0 R >> {$imageRef}";
    $pageIds = [];
    foreach ($pages as $stream) {
        $pageId = $nextId++;
        $contentId = $nextId++;
        $pageIds[] = $pageId;
        $len = strlen($stream);
        $objects[$pageId] = "{$pageId} 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << {$resources} >> /Contents {$contentId} 0 R >> endobj";
        $objects[$contentId] = "{$contentId} 0 obj << /Length {$len} >> stream\n{$stream}\nendstream endobj";
    }
    $kids = implode(' ', array_map(static fn($id) => "{$id} 0 R", $pageIds));
    $objects[2] = "2 0 obj << /Type /Pages /Kids [{$kids}] /Count " . count($pageIds) . " >> endobj";
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    $maxObj = max(array_keys($objects));
    $offsetMap = [];
    for ($i = 1; $i <= $maxObj; $i++) {
        if (!isset($objects[$i])) continue;
        $offsetMap[$i] = strlen($pdf);
        $pdf .= $objects[$i] . "\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObj; $i++) {
        if (!isset($objects[$i])) { $pdf .= "0000000000 65535 f \n"; continue; }
        $pdf .= sprintf("%010d 00000 n \n", $offsetMap[$i]);
    }
    $pdf .= "trailer << /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
    return $pdf;
}


// ============================================================================
// Official OxyFit finance templates (assets/brandkit/finance/oxyfit-invoice.xlsx
// and oxyfit-payslip.xlsx). Pure PHP; Brand Kit source files are never modified.
// ============================================================================

function oxyfitPdfTemplateFooterLines(): array {
    return [
        'CONZEX GLOBAL PRIVATE LIMITED',
        'Registered office  Flat No.D-403, Atulya Nirman, Kate Wasti, Punawale, Pune, Pune City, Maharashtra, India, 411033',
        'CIN U62090PN2024PTC233073  |  GSTIN 27AAMCC0247J1ZK',
        'www.oxyfit.org  |  enquiry@oxyfit.org',
    ];
}

function oxyfitPdfBuildBinary(array $pageStreams, ?array $logo): string {
    $objects = [];
    $objects[1] = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj";
    $objects[3] = "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj";
    $objects[4] = "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >> endobj";
    $nextId = 6;
    $imageRef = '';
    if ($logo && !empty($logo['idat'])) {
        $imgId = 5;
        $imageRef = "/XObject << /ImLogo {$imgId} 0 R >>";
        $objects[$imgId] = "{$imgId} 0 obj << /Type /XObject /Subtype /Image /Width {$logo['width']} /Height {$logo['height']} /ColorSpace /{$logo['colorspace']} /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors {$logo['colors']} /BitsPerComponent 8 /Columns {$logo['width']} >> /Length " . strlen($logo['idat']) . " >> stream\n{$logo['idat']}\nendstream endobj";
    }
    $resources = "/Font << /F1 3 0 R /F2 4 0 R >> {$imageRef}";
    $pageIds = [];
    foreach ($pageStreams as $stream) {
        $pageId = $nextId++;
        $contentId = $nextId++;
        $pageIds[] = $pageId;
        $len = strlen($stream);
        $objects[$pageId] = "{$pageId} 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << {$resources} >> /Contents {$contentId} 0 R >> endobj";
        $objects[$contentId] = "{$contentId} 0 obj << /Length {$len} >> stream\n{$stream}\nendstream endobj";
    }
    $kids = implode(' ', array_map(static fn($id) => "{$id} 0 R", $pageIds));
    $objects[2] = "2 0 obj << /Type /Pages /Kids [{$kids}] /Count " . count($pageIds) . " >> endobj";
    ksort($objects);
    $pdf = "%PDF-1.4\n";
    $maxObj = max(array_keys($objects));
    $offsetMap = [];
    for ($i = 1; $i <= $maxObj; $i++) {
        if (!isset($objects[$i])) continue;
        $offsetMap[$i] = strlen($pdf);
        $pdf .= $objects[$i] . "\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObj; $i++) {
        if (!isset($objects[$i])) { $pdf .= "0000000000 65535 f \n"; continue; }
        $pdf .= sprintf("%010d 00000 n \n", $offsetMap[$i]);
    }
    $pdf .= "trailer << /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
    return $pdf;
}

class OxyfitPdfCanvas {
    public array $pages = [];
    public array $current = [];
    public array $ink = [0.059, 0.090, 0.169];
    public array $muted = [0.392, 0.455, 0.545];
    public array $lineColor = [0.886, 0.910, 0.941];
    public array $soft = [0.973, 0.980, 0.988];
    public array $accent = [0.855, 0.035, 0.176];
    public ?array $footerLines = null;
    public function rgb(array $c): string { return sprintf('%.3F %.3F %.3F', $c[0], $c[1], $c[2]); }
    public function text(string $str, float $x, float $y, float $size = 9.0, bool $bold = false, ?array $color = null, bool $rightAlign = false): void {
        if ($rightAlign) $x = max(28.0, $x - strlen($str) * $size * 0.5);
        $c = $color ?? $this->ink;
        $font = $bold ? 'F2' : 'F1';
        $this->current[] = sprintf('q %s rg BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET Q', $this->rgb($c), $font, $size, $x, $y, pdfEscapeText($str));
    }
    public function rect(float $x, float $y, float $w, float $h, array $color): void {
        $this->current[] = sprintf('q %s rg %.2f %.2f %.2f %.2f re f Q', $this->rgb($color), $x, $y, $w, $h);
    }
    public function line(float $x1, float $y1, float $x2, float $y2, array $color, float $width = 0.7): void {
        $this->current[] = sprintf('q %s RG %.2f w %.2f %.2f m %.2f %.2f l S Q', $this->rgb($color), $width, $x1, $y1, $x2, $y2);
    }
    public function logo(?array $logo, float $x, float $topY, float $maxH = 30.0): void {
        if (!$logo || empty($logo['idat'])) return;
        $h = $maxH;
        $w = $h * ($logo['width'] / max(1, $logo['height']));
        if ($w > 52) { $w = 52.0; $h = 52 * ($logo['height'] / max(1, $logo['width'])); }
        $this->current[] = sprintf('q 1 1 1 rg %.2f %.2f %.2f %.2f re f Q', $x, $topY - $h, $w, $h);
        $this->current[] = sprintf('q %.2f 0 0 %.2f %.2f %.2f cm /ImLogo Do Q', $w, $h, $x, $topY - $h);
    }
    public function wrap(string $str, int $maxChars): array {
        $str = trim(preg_replace('/\s+/', ' ', $str));
        if ($str === '') return [];
        $out = []; $lineStr = '';
        foreach (explode(' ', $str) as $word) {
            $cand = $lineStr === '' ? $word : ($lineStr . ' ' . $word);
            if (strlen($cand) <= $maxChars) { $lineStr = $cand; continue; }
            if ($lineStr !== '') $out[] = $lineStr;
            if (strlen($word) > $maxChars) {
                foreach (str_split($word, $maxChars) as $chunk) $out[] = $chunk;
                $lineStr = '';
            } else { $lineStr = $word; }
        }
        if ($lineStr !== '') $out[] = $lineStr;
        return $out;
    }
    public function footer(): void {
        $fl = $this->footerLines ?: oxyfitPdfTemplateFooterLines();
        $fy = 66.0;
        $this->line(36, 82, 559, 82, $this->lineColor, 0.6);
        foreach ($fl as $idx => $fline) {
            $this->text($fline, 36, $fy, $idx === 0 ? 7.8 : 7.2, $idx === 0, $idx === 0 ? $this->ink : $this->muted);
            $fy -= 10.5;
        }
    }
    public function newPage(): void {
        $this->footer();
        $this->pages[] = implode("\n", $this->current);
        $this->current = [];
    }
    public function finish(): array {
        $this->footer();
        $this->pages[] = implode("\n", $this->current);
        $this->current = [];
        return $this->pages;
    }
}

function oxyfitInvoiceTemplatePdf(array $data): string {
    $c = new OxyfitPdfCanvas();
    if (!empty($data['footerLines'])) $c->footerLines = array_values(array_map('strval', $data['footerLines']));
    $logo = null;
    $logoFile = oxyfitPdfFindLogoFile();
    if ($logoFile) $logo = oxyfitPdfPngInfo($logoFile);
    $fmt = static fn($n) => number_format((float)$n, 2);
    $fmtQty = static fn($n) => rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    $W = 595.0;

    $drawTop = static function (bool $first) use ($c, $logo, $W, $data): void {
        $y = 790.0;
        $c->logo($logo, 36, $y, 28.0);
        $title = (string)($data['documentTitle'] ?? 'INVOICE');
        $c->text($title, $W - 36, $y - 6, 22, true, $c->accent, true);
        if (!$first) {
            $c->text('Continued', 100, $y - 8, 9, false, $c->muted);
        } else {
            $c->text((string)($data['supplierName'] ?? 'CONZEX GLOBAL PRIVATE LIMITED'), 100, $y - 4, 9.5, true, $c->ink);
            $tagline = (string)($data['supplierTagline'] ?? 'Trading as Oxyfit');
            if ($tagline !== '') $c->text($tagline, 100, $y - 16, 7.8, false, $c->muted);
        }
        $c->line(36, 766, $W - 36, 766, $c->accent, 1.6);
    };
    $metaRow = static function (float $yy, string $label, string $value, float $x, float $vx) use ($c): void {
        $c->text($label, $x, $yy, 7.0, true, $c->muted);
        $c->text($value !== '' ? $value : '-', $vx, $yy, 8.8, true, $c->ink);
    };
    $tableHead = static function (float &$yy) use ($c, $W): void {
        $c->rect(36, $yy - 5, $W - 72, 20, $c->soft);
        $c->line(36, $yy + 15, $W - 36, $yy + 15, $c->lineColor, 0.5);
        $c->text('SERVICE OR ITEM', 42, $yy, 7.2, true, $c->ink);
        $c->text('QTY', 385, $yy, 7.2, true, $c->ink, true);
        $c->text('UNIT PRICE', 470, $yy, 7.2, true, $c->ink, true);
        $c->text('AMOUNT', 553, $yy, 7.2, true, $c->ink, true);
        $yy -= 22;
    };

    $drawTop(true);
    $y = 738.0;
    $metaRow($y, (string)($data['numberLabel'] ?? 'Invoice number'), (string)($data['invoiceNo'] ?? ''), 36, 145);
    $metaRow($y, 'Issue date', (string)($data['issueDate'] ?? ''), 320, 430);
    $y -= 24;
    $metaRow($y, 'Reference', (string)($data['reference'] ?? ''), 36, 145);
    $metaRow($y, (string)($data['dueDateLabel'] ?? 'Due date'), (string)($data['dueDate'] ?? ''), 320, 430);
    $y -= 24;
    $metaRow($y, 'Currency', (string)($data['currency'] ?? 'INR'), 36, 145);
    $metaRow($y, 'Supplier GSTIN', (string)($data['supplierGstin'] ?? '27AAMCC0247J1ZK'), 320, 430);
    if (!empty($data['placeOfSupply'])) {
        $y -= 24;
        $metaRow($y, 'Place of supply', (string)$data['placeOfSupply'], 36, 145);
    }

    $y -= 34;
    $fromLines = array_values(array_filter(array_map('strval', (array)($data['fromLines'] ?? []))));
    if (empty($fromLines)) $fromLines = ['CONZEX GLOBAL PRIVATE LIMITED', 'Trading as Oxyfit', 'enquiry@oxyfit.org'];
    $toLines = array_values(array_filter(array_map('strval', (array)($data['toLines'] ?? []))));
    if (empty($toLines)) $toLines = ['-'];
    $c->text('FROM', 36, $y, 7.4, true, $c->accent);
    $c->text((string)($data['billToLabel'] ?? 'BILL TO'), 310, $y, 7.4, true, $c->accent);
    $c->line(36, $y - 6, 290, $y - 6, $c->lineColor, 0.5);
    $c->line(310, $y - 6, 559, $y - 6, $c->lineColor, 0.5);
    $yy = $y - 20;
    foreach ($fromLines as $idx => $fl) {
        $c->text($fl, 36, $yy, $idx === 0 ? 9.0 : 8.0, $idx === 0, $idx === 0 ? $c->ink : $c->muted);
        $yy -= 11;
    }
    $yy2 = $y - 20;
    foreach ($toLines as $idx => $tl) {
        foreach ($c->wrap($tl, 44) as $wrapped) {
            $c->text($wrapped, 310, $yy2, $idx === 0 ? 9.0 : 8.0, $idx === 0, $idx === 0 ? $c->ink : $c->muted);
            $yy2 -= 11;
        }
    }
    $y = min($yy, $yy2) - 14;

    $tableHead($y);
    $items = array_values((array)($data['items'] ?? []));
    if (empty($items)) {
        $c->text('No line items.', 42, $y, 8.5, false, $c->muted);
        $y -= 18;
    }
    foreach ($items as $it) {
        $descLines = $c->wrap((string)($it['description'] ?? ''), 56);
        if (empty($descLines)) $descLines = [''];
        $rowH = max(18.0, count($descLines) * 11 + 7);
        if ($y - $rowH < 160) {
            $c->newPage();
            $drawTop(false);
            $y = 730.0;
            $tableHead($y);
        }
        $ly = $y;
        foreach ($descLines as $li => $dl) {
            $c->text($dl, 42, $ly, 8.4, $li === 0);
            $ly -= 11;
        }
        $c->text($fmtQty($it['quantity'] ?? 0), 385, $y, 8.4, false, null, true);
        $c->text($fmt($it['unitPrice'] ?? 0), 470, $y, 8.4, false, null, true);
        $c->text($fmt($it['amount'] ?? 0), 553, $y, 8.4, true, null, true);
        $c->line(36, $y - $rowH + 9, 559, $y - $rowH + 9, [0.941, 0.953, 0.973], 0.5);
        $y -= $rowH;
    }
    $y -= 18;

    $totalsStart = $y;
    $labels = ['Subtotal', 'Tax rate', 'Tax amount'];
    $values = [$fmt($data['subtotal'] ?? 0), (string)($data['taxRateLabel'] ?? '0%'), $fmt($data['taxAmount'] ?? 0)];
    foreach ((array)($data['taxLines'] ?? []) as $tl) {
        $labels[] = '  ' . (string)$tl[0];
        $values[] = $fmt($tl[1]);
    }
    $labels[] = (string)($data['totalLabel'] ?? 'TOTAL DUE');
    $values[] = $fmt($data['totalDue'] ?? 0);
    $ty = $totalsStart;
    foreach ($labels as $idx => $label) {
        $isTotal = $idx === count($labels) - 1;
        if ($isTotal) {
            $c->rect(340, $ty - 8, 219, 20, $c->soft);
            $c->line(340, $ty + 12, 559, $ty + 12, $c->lineColor, 0.6);
        }
        $c->text($label, 348, $ty, $isTotal ? 9.6 : 8.4, $isTotal, $isTotal ? $c->ink : $c->muted);
        $c->text($values[$idx], 553, $ty, $isTotal ? 10.6 : 8.8, true, $isTotal ? $c->accent : $c->ink, true);
        $ty -= $isTotal ? 26 : 16;
    }

    $payLines = array_values(array_filter(array_map('strval', (array)($data['paymentDetails'] ?? []))));
    $c->text('PAYMENT DETAILS', 36, $totalsStart, 7.4, true, $c->accent);
    $py = $totalsStart - 14;
    if (empty($payLines)) $payLines = ['Payment details available on request.'];
    foreach ($payLines as $pl) {
        foreach ($c->wrap($pl, 50) as $wl) {
            if ($py < 112) break;
            $c->text($wl, 36, $py, 7.8, false, $c->muted);
            $py -= 10.5;
        }
    }
    $y = min($ty, $py) - 10;
    if ($y < 120) {
        $c->newPage();
        $drawTop(false);
    }
    $pages = $c->finish();
    return oxyfitPdfBuildBinary($pages, $logo);
}

function oxyfitPayslipTemplatePdf(array $data): string {
    $c = new OxyfitPdfCanvas();
    if (!empty($data['footerLines'])) $c->footerLines = array_values(array_map('strval', $data['footerLines']));
    $logo = null;
    $logoFile = oxyfitPdfFindLogoFile();
    if ($logoFile) $logo = oxyfitPdfPngInfo($logoFile);
    $W = 595.0;
    $fmt = static fn($n) => number_format((float)$n, 2);

    $c->logo($logo, 36, 790, 28.0);
    $c->text('PAYSLIP', $W - 36, 784, 22, true, $c->accent, true);
    $c->text((string)($data['employer'] ?? 'CONZEX GLOBAL PRIVATE LIMITED'), 100, 786, 9.5, true, $c->ink);
    $employerTagline = (string)($data['employerTagline'] ?? 'Trading as Oxyfit');
    if ($employerTagline !== '') $c->text($employerTagline, 100, 774, 7.8, false, $c->muted);
    $c->line(36, 762, $W - 36, 762, $c->accent, 1.6);

    $metaRow = static function (float $yy, string $label, string $value, float $x, float $vx) use ($c): void {
        $c->text($label, $x, $yy, 7.0, true, $c->muted);
        $c->text($value !== '' ? $value : '-', $vx, $yy, 8.8, true, $c->ink);
    };
    $y = 738.0;
    $metaRow($y, 'Employer', (string)($data['employer'] ?? 'CONZEX GLOBAL PRIVATE LIMITED'), 36, 145);
    $metaRow($y, 'Pay period', (string)($data['payPeriod'] ?? ''), 320, 425);
    $y -= 24;
    $metaRow($y, 'Employee', (string)($data['employee'] ?? ''), 36, 145);
    $metaRow($y, 'Pay date', (string)($data['payDate'] ?? ''), 320, 425);
    $y -= 24;
    $metaRow($y, 'Employee ID', (string)($data['employeeId'] ?? ''), 36, 145);
    $metaRow($y, 'Currency', (string)($data['currency'] ?? 'INR'), 320, 425);
    $y -= 24;
    $metaRow($y, 'Role', (string)($data['role'] ?? ''), 36, 145);
    $metaRow($y, 'Department', (string)($data['department'] ?? ''), 320, 425);

    $y -= 30;
    $earnLabels = ['Base pay', 'Overtime', 'Bonus or commission', 'Allowance', 'Other earnings'];
    $dedLabels = ['Income tax', 'Retirement contribution', 'Insurance', 'Other deduction', 'Additional deduction'];
    $earnings = array_values((array)($data['earnings'] ?? []));
    $deductions = array_values((array)($data['deductions'] ?? []));

    $c->rect(36, $y - 5, 250, 20, $c->soft);
    $c->rect(320, $y - 5, 239, 20, $c->soft);
    $c->line(36, $y + 15, 286, $y + 15, $c->lineColor, 0.5);
    $c->line(320, $y + 15, 559, $y + 15, $c->lineColor, 0.5);
    $c->text('EARNINGS', 42, $y, 7.4, true, $c->accent);
    $c->text('DEDUCTIONS', 326, $y, 7.4, true, $c->accent);
    $y -= 22;
    $rowCount = 5;
    for ($i = 0; $i < $rowCount; $i++) {
        $rowY = $y - $i * 18;
        $c->text($earnLabels[$i], 42, $rowY, 8.4, false, $c->ink);
        $c->text($fmt($earnings[$i] ?? 0), 280, $rowY, 8.4, true, $c->ink, true);
        $c->text($dedLabels[$i], 326, $rowY, 8.4, false, $c->ink);
        $c->text($fmt($deductions[$i] ?? 0), 553, $rowY, 8.4, true, $c->ink, true);
        $c->line(36, $rowY - 6, 286, $rowY - 6, [0.941, 0.953, 0.973], 0.4);
        $c->line(320, $rowY - 6, 559, $rowY - 6, [0.941, 0.953, 0.973], 0.4);
    }
    $y -= ($rowCount - 1) * 18 + 26;

    $c->rect(36, $y - 7, 250, 20, $c->soft);
    $c->rect(320, $y - 7, 239, 20, $c->soft);
    $c->line(36, $y + 13, 286, $y + 13, $c->lineColor, 0.6);
    $c->line(320, $y + 13, 559, $y + 13, $c->lineColor, 0.6);
    $c->text('GROSS PAY', 42, $y, 9.2, true, $c->ink);
    $c->text($fmt($data['grossPay'] ?? 0), 280, $y, 9.6, true, $c->ink, true);
    $c->text('TOTAL DEDUCTIONS', 326, $y, 9.2, true, $c->ink);
    $c->text($fmt($data['totalDeductions'] ?? 0), 553, $y, 9.6, true, $c->ink, true);
    $y -= 34;

    $c->rect(320, $y - 7, 239, 24, $c->accent);
    $c->text('NET PAY', 326, $y, 10.2, true, [1, 1, 1]);
    $c->text($fmt($data['netPay'] ?? 0), 553, $y, 11.6, true, [1, 1, 1], true);
    $y -= 42;

    $c->text('PAYMENT RECORD', 36, $y, 7.4, true, $c->accent);
    $c->line(36, $y - 6, 559, $y - 6, $c->lineColor, 0.5);
    $y -= 22;
    $c->text('Method', 36, $y, 7.0, true, $c->muted);
    $c->text((string)($data['paymentMethod'] ?? '') ?: '-', 145, $y, 8.8, true, $c->ink);
    $c->text('Reference', 330, $y, 7.0, true, $c->muted);
    $c->text((string)($data['paymentReference'] ?? '') ?: '-', 440, $y, 8.8, true, $c->ink);
    $y -= 34;

    $c->text('Confidential payroll record', 36, max(100.0, min($y, 130.0)), 8.0, false, $c->muted);
    $pages = $c->finish();
    return oxyfitPdfBuildBinary($pages, $logo);
}

function oxyfitOutputPdfDownload(string $filename, string $pdfBytes, bool $inline = false): void {
    $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename);
    if ($safe === '' || !str_ends_with(strtolower($safe), '.pdf')) $safe .= '.pdf';
    if (!headers_sent()) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
    }
    echo $pdfBytes;
    exit;
}

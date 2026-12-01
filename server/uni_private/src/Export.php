<?php
declare(strict_types=1);

namespace Uni;

final class Csv
{
    /** @param array<int,array> $rows first row = headers */
    public static function build(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens Urdu/accents correctly
        foreach ($rows as $r) {
            fputcsv($fh, array_map([Util::class, 'csvSafe'], $r), ',', '"', '\\');
        }
        rewind($fh);
        $s = stream_get_contents($fh);
        fclose($fh);
        return (string)$s;
    }
}

/** Minimal .xlsx writer (inline strings, no styles) built on ZipArchive. */
final class Xlsx
{
    public static function available(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    private static function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param array<string,array<int,array>> $sheets sheet name => rows (first row headers) */
    public static function build(array $sheets): string
    {
        if (!self::available()) {
            throw new ApiException(501, 'XLSX export needs the PHP zip extension; use CSV instead.', 'not_supported');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $i = 0;
        foreach ($sheets as $name => $rows) {
            $i++;
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="' . self::esc(mb_substr(preg_replace('/[\[\]\*\?\/\\\\:]/', '_', (string)$name), 0, 31)) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
            $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach (array_values($rows) as $ri => $row) {
                $x .= '<row r="' . ($ri + 1) . '">';
                foreach (array_values($row) as $ci => $v) {
                    $ref = self::col($ci) . ($ri + 1);
                    if (is_int($v) || is_float($v) || (is_string($v) && $v !== '' && is_numeric($v) && !preg_match('/^0\d/', $v) && strlen($v) < 15)) {
                        $x .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                    } else {
                        $x .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc((string)$v) . '</t></is></c>';
                    }
                }
                $x .= '</row>';
            }
            $zip->addFromString('xl/worksheets/sheet' . $i . '.xml', $x . '</sheetData></worksheet>');
        }
        $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        $zip->addFromString('[Content_Types].xml', $ct . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $wb . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs></styleSheet>');
        $zip->close();
        $data = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $data;
    }
}

/** Tiny PDF writer: A4, Helvetica, text + simple tables with automatic page breaks. */
final class Pdf
{
    private array $pages = [];
    private string $cur = '';
    private float $w;
    private float $h;
    private float $y = 0;
    private float $margin = 36;

    public function __construct(private string $title = '', bool $landscape = false)
    {
        [$this->w, $this->h] = $landscape ? [841.89, 595.28] : [595.28, 841.89];
        $this->addPage();
    }

    public function addPage(): void
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = '';
        $this->y = $this->h - $this->margin;
        if ($this->title !== '') {
            $this->text($this->margin, $this->y, $this->title, 15, true);
            $this->y -= 24;
        }
    }

    private static function enc(string $s): string
    {
        $c = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
        $c = $c === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $c;
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], (string)$c);
    }

    public function text(float $x, float $y, string $s, float $size = 10, bool $bold = false): void
    {
        $this->cur .= sprintf("BT /%s %.1f Tf %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, self::enc($s));
    }

    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->cur .= sprintf("0.6 w %.2f %.2f m %.2f %.2f l S\n", $x1, $y1, $x2, $y2);
    }

    private function fit(string $s, float $width, float $size): string
    {
        $max = (int)floor($width / ($size * 0.5));
        return mb_strlen($s) > $max ? mb_substr($s, 0, max(1, $max - 2)) . '..' : $s;
    }

    public function heading(string $s, float $size = 12): void
    {
        $this->ensure(24);
        $this->text($this->margin, $this->y, $s, $size, true);
        $this->y -= $size + 8;
    }

    public function paragraph(string $s, float $size = 10): void
    {
        foreach (explode("\n", wordwrap($s, (int)(($this->w - 2 * $this->margin) / ($size * 0.5)), "\n", true)) as $ln) {
            $this->ensure($size + 4);
            $this->text($this->margin, $this->y, $ln, $size);
            $this->y -= $size + 4;
        }
    }

    private function ensure(float $need): void
    {
        if ($this->y - $need < $this->margin) {
            $this->addPage();
        }
    }

    public function keyValue(string $k, string $v): void
    {
        $this->ensure(16);
        $this->text($this->margin, $this->y, $k, 10, true);
        $this->text($this->margin + 130, $this->y, $v, 10);
        $this->y -= 15;
    }

    /** @param string[] $headers @param array[] $rows @param float[]|null $widths relative column widths */
    public function table(array $headers, array $rows, ?array $widths = null): void
    {
        $avail = $this->w - 2 * $this->margin;
        $n = count($headers);
        $widths ??= array_fill(0, $n, 1.0);
        $sum = array_sum($widths);
        $cw = array_map(fn($x) => $avail * $x / $sum, $widths);
        $size = 8.5;
        $drawRow = function (array $cells, bool $bold) use ($cw, $size) {
            $this->ensure(16);
            $x = $this->margin;
            foreach ($cells as $i => $c) {
                $this->text($x + 2, $this->y, $this->fit((string)$c, $cw[$i] - 4, $size), $size, $bold);
                $x += $cw[$i];
            }
            $this->y -= 4;
            $this->line($this->margin, $this->y, $this->w - $this->margin, $this->y);
            $this->y -= 11;
        };
        $drawRow($headers, true);
        foreach ($rows as $r) {
            if ($this->y - 16 < $this->margin) {
                $this->addPage();
                $drawRow($headers, true);
            }
            $drawRow(array_values($r), false);
        }
    }

    public function output(): string
    {
        $pages = $this->pages;
        $pages[] = $this->cur;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $id = 5;
        foreach ($pages as $content) {
            $pid = $id++;
            $cid = $id++;
            $kids[] = "$pid 0 R";
            $objs[$pid] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $this->w, $this->h, $cid);
            $objs[$cid] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream";
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objs);
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= "$n 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }
        $out .= 'trailer << /Size ' . (count($objs) + 1) . ' /Root 1 0 R >>' . "\nstartxref\n$xref\n%%EOF";
        return $out;
    }
}

final class Export
{
    /** Send tabular data in the requested format (json|csv|xlsx|pdf). */
    public static function table(string $format, string $title, array $headers, array $rows, ?array $pdfWidths = null): Response|array
    {
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '_', $title);
        switch ($format) {
            case 'csv':
                return Response::raw(Csv::build(array_merge([$headers], $rows)), 'text/csv; charset=utf-8', $base . '.csv');
            case 'xlsx':
                return Response::raw(Xlsx::build([$title => array_merge([$headers], $rows)]), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $base . '.xlsx');
            case 'pdf':
                $pdf = new Pdf($title . ' - ' . date('d M Y'), count($headers) > 6);
                $pdf->table($headers, $rows, $pdfWidths);
                return Response::raw($pdf->output(), 'application/pdf', $base . '.pdf');
            default:
                return ['title' => $title, 'headers' => $headers, 'rows' => $rows];
        }
    }
}

<?php
/**
 * =====================================================================
 *  OpsExport — CSV (Excel-friendly) and PDF downloads for the Part 4 ops
 *  lists (3 Dec 2026, op1, Session A Part 4).
 *
 *    csv()  UTF-8 with a BOM (Excel opens Nepali / Hindi names), header row
 *           first, every text cell through BranchCash::csvCell (a cell that
 *           starts like a formula gets a leading apostrophe; numbers stay
 *           numbers). Prints and stops.
 *    pdf()  through the existing table report generator ReportPdf (A4
 *           landscape, Devanagari face when the font file is there).
 *           Prints and stops.
 *
 *  No PDF engine of its own: ReportPdf, ChalaniPdf and CounterFormPdf are
 *  the generators; this file only lays out a list for ReportPdf.
 *  Never writes anything.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/branchcash.php';   // BranchCash::csvCell (the formula guard every ops CSV uses)

final class OpsExport
{
    /** ?format= of a list route: json (default) | csv | pdf. */
    public static function format(array $query): string
    {
        $f = strtolower(trim((string) ($query['format'] ?? 'json')));
        return in_array($f, ['csv', 'pdf'], true) ? $f : 'json';
    }

    /** A file name safe in a Content-Disposition header. */
    public static function fileName(string $stem, string $ext): string
    {
        $s = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $stem), '-');
        return ($s !== '' ? $s : 'export') . '.' . $ext;
    }

    /**
     * The CSV bytes (BOM + header + rows), so tests can read them without a server.
     *
     * @param list<string>             $header
     * @param list<array<int, mixed>>  $rows
     */
    public static function csvBytes(array $header, array $rows): string
    {
        $fh = fopen('php://temp', 'w+');
        if ($fh === false) {
            throw new RuntimeException('CSV buffer');
        }
        fwrite($fh, "\xEF\xBB\xBF");
        csv_put($fh, array_map([BranchCash::class, 'csvCell'], $header));
        foreach ($rows as $r) {
            csv_put($fh, array_map([BranchCash::class, 'csvCell'], array_values($r)));
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        return $out;
    }

    /**
     * Stream a CSV and stop.
     *
     * @param list<string>             $header
     * @param list<array<int, mixed>>  $rows
     */
    public static function csv(string $stem, array $header, array $rows): never
    {
        $bytes = self::csvBytes($header, $rows);
        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . self::fileName($stem, 'csv') . '"');
            header('Content-Length: ' . strlen($bytes));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo $bytes;
        exit;
    }

    /**
     * The PDF bytes of a plain table report (ReportPdf).
     *
     * @param list<array{0:string,1:float,2?:string}> $cols   [label, width pt, align L|R|C]
     * @param list<array<int, mixed>>                 $rows
     * @param list<array{0:string,1:string}>          $info   key / value lines above the table
     * @param list<string>|null                       $totals a totals row (column order)
     */
    public static function pdfBytes(string $title, string $subtitle, array $cols, array $rows, array $info = [], ?array $totals = null): string
    {
        require_once INCLUDE_PATH . '/pdf.php';
        require_once INCLUDE_PATH . '/reportpdf.php';
        $rpt = new ReportPdf($title, $subtitle);
        if ($info !== []) {
            $rpt->infoBlock($info, 3);
        }
        $rpt->setColumns(array_map(static fn(array $c): array => ['label' => (string) $c[0], 'width' => (float) $c[1], 'align' => (string) ($c[2] ?? 'L')], $cols));
        $rpt->tableHeader();
        $i = 0;
        foreach ($rows as $r) {
            $rpt->tableRow(array_map(static fn($v): string => is_float($v) ? number_format($v, 2, '.', '') : (string) $v, array_values($r)), ($i++ % 2) === 1);
        }
        if ($rows === []) {
            $rpt->tableRow(['-']);
        }
        if ($totals !== null) {
            $rpt->tableTotals(array_map('strval', $totals));
        }
        return $rpt->output();
    }

    /**
     * Stream a table PDF and stop.
     *
     * @param list<array{0:string,1:float,2?:string}> $cols
     * @param list<array<int, mixed>>                 $rows
     * @param list<array{0:string,1:string}>          $info
     * @param list<string>|null                       $totals
     */
    public static function pdf(string $stem, string $title, string $subtitle, array $cols, array $rows, array $info = [], ?array $totals = null): never
    {
        self::sendPdf(self::pdfBytes($title, $subtitle, $cols, $rows, $info, $totals), $stem);
    }

    /** Stream PDF bytes made by any of the existing generators and stop. */
    public static function sendPdf(string $bytes, string $stem): never
    {
        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . self::fileName($stem, 'pdf') . '"');
            header('Content-Length: ' . strlen($bytes));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo $bytes;
        exit;
    }
}

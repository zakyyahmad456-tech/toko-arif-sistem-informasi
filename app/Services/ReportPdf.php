<?php

namespace App\Services;

class ReportPdf
{
    private const PAGE_WIDTH = 842;

    private const PAGE_HEIGHT = 595;

    private const MARGIN = 36;

    private const ROWS_PER_PAGE = 32;

    public function render(
        string $title,
        string $period,
        array $headings,
        iterable $rows,
        array $summaryRows = [],
    ): string {
        $pages = [];
        $pageRows = [];

        foreach ($rows as $row) {
            $pageRows[] = $row;
            if (count($pageRows) === self::ROWS_PER_PAGE) {
                $pages[] = $this->renderPage($title, $period, $headings, $pageRows, count($pages) + 1, $summaryRows);
                $pageRows = [];
            }
        }

        if ($pageRows !== [] || $pages === []) {
            $pages[] = $this->renderPage($title, $period, $headings, $pageRows, count($pages) + 1, $summaryRows);
        }

        return $this->assemble($pages);
    }

    private function renderPage(
        string $title,
        string $period,
        array $headings,
        array $rows,
        int $page,
        array $summaryRows,
    ): string {
        $columnWidth = (self::PAGE_WIDTH - 2 * self::MARGIN) / count($headings);
        $maxCharacters = max(8, (int) floor($columnWidth / 4.5));
        $content = "0.12 0.18 0.28 rg\n";
        $content .= $this->text(self::MARGIN, 558, 16, $title);
        $content .= "0.35 0.39 0.45 rg\n";
        $content .= $this->text(self::MARGIN, 540, 9, 'Periode: '.$period);
        $content .= $this->text(self::PAGE_WIDTH - 90, 540, 9, 'Halaman '.$page);

        $summaryY = 522;
        foreach ($summaryRows as [$label, $value]) {
            $content .= "0.35 0.39 0.45 rg\n";
            $content .= $this->text(self::MARGIN, $summaryY, 8, $label.': '.$value);
            $summaryY -= 11;
        }
        $headingY = $summaryY - 5;
        $this->drawRow($content, $headings, $headingY, $columnWidth, $maxCharacters, true);
        $content .= "0.78 0.81 0.85 RG 0.5 w\n".self::MARGIN.' '.($headingY - 9).' m '.(self::PAGE_WIDTH - self::MARGIN).' '.($headingY - 9)." l S\n";

        $y = $headingY - 24;
        foreach ($rows as $row) {
            $this->drawRow($content, $row, $y, $columnWidth, $maxCharacters);
            $y -= 14;
        }

        $content .= "0.55 0.58 0.63 rg\n";
        $content .= $this->text(self::MARGIN, 20, 8, 'Toko Arif - Laporan berdasarkan transaksi dan ledger stok tersimpan.');

        return $content;
    }

    private function drawRow(
        string &$content,
        array $cells,
        int $y,
        float $columnWidth,
        int $maxCharacters,
        bool $bold = false,
    ): void {
        $content .= $bold ? "0.12 0.18 0.28 rg\n" : "0.20 0.23 0.28 rg\n";
        $fontSize = $bold ? 8 : 7;

        foreach (array_values($cells) as $index => $cell) {
            $x = self::MARGIN + $index * $columnWidth;
            $value = $this->toPdfText((string) $cell);
            $value = strlen($value) > $maxCharacters
                ? substr($value, 0, $maxCharacters - 1).'...'
                : $value;
            $content .= $this->text($x, $y, $fontSize, $value);
        }
    }

    private function text(float $x, int $y, int $fontSize, string $value): string
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);

        return 'BT /F1 '.$fontSize.' Tf '.number_format($x, 2, '.', '').' '.$y.' Td ('.$escaped.") Tj ET\n";
    }

    private function toPdfText(string $value): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        if ($encoded === false) {
            throw new \RuntimeException('Teks laporan tidak dapat dikodekan untuk PDF.');
        }

        return str_replace(["\r", "\n"], ' ', $encoded);
    }

    private function assemble(array $pages): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $pageReferences = [];

        foreach ($pages as $index => $content) {
            $pageId = 4 + $index * 2;
            $contentId = $pageId + 1;
            $pageReferences[] = $pageId.' 0 R';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
                .self::PAGE_WIDTH.' '.self::PAGE_HEIGHT
                .'] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageReferences).'] /Count '.count($pages).' >>';
        ksort($objects);
        $document = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($document);
            $document .= $id." 0 obj\n".$object."\nendobj\n";
        }

        $crossReferenceOffset = strlen($document);
        $document .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        for ($id = 1; $id <= count($objects); $id++) {
            $document .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        return $document.'trailer << /Size '.(count($objects) + 1)
            ." /Root 1 0 R >>\nstartxref\n".$crossReferenceOffset."\n%%EOF";
    }
}

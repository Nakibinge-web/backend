<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Lightweight, zero-dependency OOXML (.xlsx) workbook builder using PHP's ZipArchive.
 * Generates standards-compliant Excel 2007+ workbooks with styled headers, borders,
 * numeric formatting, and auto-sized column widths.
 */
class SimpleXlsxBuilder
{
    public const STYLE_DEFAULT = 0;
    public const STYLE_TENANT_TITLE = 1;
    public const STYLE_REPORT_TITLE = 2;
    public const STYLE_METADATA = 3;
    public const STYLE_SECTION_HEADING = 4;
    public const STYLE_HEADER_LEFT = 5;
    public const STYLE_HEADER_RIGHT = 6;
    public const STYLE_HEADER_CENTER = 7;
    public const STYLE_DATA_TEXT_LEFT = 8;
    public const STYLE_DATA_TEXT_CENTER = 9;
    public const STYLE_DATA_CURRENCY = 10;
    public const STYLE_DATA_INTEGER = 11;
    public const STYLE_SUMMARY_LABEL = 12;
    public const STYLE_SUMMARY_CURRENCY = 13;
    public const STYLE_SUMMARY_TEXT = 14;
    public const STYLE_SUMMARY_INTEGER = 15;
    public const STYLE_DATA_TEXT_RIGHT = 16;
    public const STYLE_DATA_TEXT_LEFT_ALT = 17;
    public const STYLE_DATA_TEXT_CENTER_ALT = 18;
    public const STYLE_DATA_CURRENCY_ALT = 19;
    public const STYLE_DATA_INTEGER_ALT = 20;
    public const STYLE_DATA_TEXT_RIGHT_ALT = 21;

    private string $sheetName;

    /** @var array<int, array<int, array{value: mixed, type: string, style: int}>> */
    private array $rows = [];

    /** @var array<int, string> */
    private array $merges = [];

    /** @var array<int, float> */
    private array $colWidths = [];

    private int $currentRow = 1;

    public function __construct(string $sheetName = 'Report')
    {
        $clean = preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $sheetName) ?: 'Report';
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        $this->sheetName = mb_substr($clean !== '' ? $clean : 'Report', 0, 31);
    }

    public function addTitleBanner(string $tenantName, string $reportTitle, string $generatedAt, string $contacts = '', int $mergeSpan = 6): void
    {
        $span = max(2, $mergeSpan);
        $this->addMergedTextRow(strtoupper($tenantName), self::STYLE_TENANT_TITLE, $span);
        $this->addMergedTextRow($reportTitle, self::STYLE_REPORT_TITLE, $span);
        $this->addMergedTextRow('Generated: ' . $generatedAt, self::STYLE_METADATA, $span);
        if (trim($contacts) !== '') {
            $this->addMergedTextRow($contacts, self::STYLE_METADATA, $span);
        }
        $this->addBlankRow();
    }

    public function addSectionHeading(string $heading, int $mergeSpan = 6): void
    {
        $span = max(2, $mergeSpan);
        $rowIndex = $this->currentRow;
        $row = [];
        for ($c = 1; $c <= $span; $c++) {
            $row[$c] = [
                'value' => $c === 1 ? $heading : '',
                'type' => 'string',
                'style' => self::STYLE_SECTION_HEADING,
            ];
        }
        $this->rows[$rowIndex] = $row;
        $this->merges[] = 'A' . $rowIndex . ':' . $this->columnLetter($span) . $rowIndex;
        $this->currentRow++;
    }

    /**
     * @param array<int, array{label: string, value: mixed, type?: string}> $items
     */
    public function addSummaryBlock(string $heading, array $items, int $mergeSpan = 6): void
    {
        if (empty($items)) {
            return;
        }

        $this->addSectionHeading($heading, $mergeSpan);

        foreach ($items as $item) {
            $rowIndex = $this->currentRow;
            $label = (string) ($item['label'] ?? '');
            $value = $item['value'] ?? '-';
            $type = $item['type'] ?? 'text';

            $valueType = 'string';
            $valueStyle = self::STYLE_SUMMARY_TEXT;
            if ($type === 'currency' && is_numeric($value)) {
                $valueType = 'number';
                $value = (float) $value;
                $valueStyle = self::STYLE_SUMMARY_CURRENCY;
            } elseif ($type === 'integer' && is_numeric($value)) {
                $valueType = 'number';
                $value = (int) $value;
                $valueStyle = self::STYLE_SUMMARY_INTEGER;
            } else {
                $value = (string) $value;
            }

            $this->rows[$rowIndex] = [
                1 => ['value' => $label, 'type' => 'string', 'style' => self::STYLE_SUMMARY_LABEL],
                2 => ['value' => $value, 'type' => $valueType, 'style' => $valueStyle],
            ];

            $this->trackWidth(1, mb_strlen($label) + 4);
            $displayLen = $valueType === 'number'
                ? mb_strlen(number_format((float) $value, $type === 'currency' ? 2 : 0)) + 4
                : mb_strlen((string) $value) + 4;
            $this->trackWidth(2, $displayLen);

            $this->currentRow++;
        }

        $this->addBlankRow();
    }

    /**
     * @param array<int, array{key: string, label: string, align?: string, format?: string}> $columns
     * @param array<int, array<string, mixed>> $rows
     */
    public function addTable(string $heading, array $columns, array $rows): void
    {
        if (empty($columns) || empty($rows)) {
            return;
        }

        $colCount = count($columns);
        $this->addSectionHeading($heading, max(2, $colCount));

        // Header row
        $headerRowIndex = $this->currentRow;
        $headerCells = [];
        foreach ($columns as $idx => $col) {
            $colNum = $idx + 1;
            $align = $col['align'] ?? 'left';
            $style = match ($align) {
                'right' => self::STYLE_HEADER_RIGHT,
                'center' => self::STYLE_HEADER_CENTER,
                default => self::STYLE_HEADER_LEFT,
            };
            $label = (string) ($col['label'] ?? '');
            $headerCells[$colNum] = [
                'value' => $label,
                'type' => 'string',
                'style' => $style,
            ];
            $this->trackWidth($colNum, mb_strlen($label) + 5);
        }
        $this->rows[$headerRowIndex] = $headerCells;
        $this->currentRow++;

        // Data rows
        foreach ($rows as $rowOffset => $dataRow) {
            $rowIndex = $this->currentRow;
            $isAlt = ($rowOffset % 2) === 1;
            $cells = [];

            foreach ($columns as $idx => $col) {
                $colNum = $idx + 1;
                $key = $col['key'];
                $align = $col['align'] ?? 'left';
                $format = $col['format'] ?? 'text';
                $raw = $dataRow[$key] ?? '-';

                $cellType = 'string';
                $cellVal = $raw;

                if ($format === 'currency' && is_numeric($raw)) {
                    $cellType = 'number';
                    $cellVal = round((float) $raw, 2);
                    $style = $isAlt ? self::STYLE_DATA_CURRENCY_ALT : self::STYLE_DATA_CURRENCY;
                    $this->trackWidth($colNum, mb_strlen(number_format($cellVal, 2)) + 4);
                } elseif ($format === 'integer' && is_numeric($raw)) {
                    $cellType = 'number';
                    $cellVal = (int) $raw;
                    $style = $isAlt ? self::STYLE_DATA_INTEGER_ALT : self::STYLE_DATA_INTEGER;
                    $this->trackWidth($colNum, mb_strlen(number_format($cellVal)) + 4);
                } else {
                    $cellVal = (string) $raw;
                    $style = match ($align) {
                        'right' => $isAlt ? self::STYLE_DATA_TEXT_RIGHT_ALT : self::STYLE_DATA_TEXT_RIGHT,
                        'center' => $isAlt ? self::STYLE_DATA_TEXT_CENTER_ALT : self::STYLE_DATA_TEXT_CENTER,
                        default => $isAlt ? self::STYLE_DATA_TEXT_LEFT_ALT : self::STYLE_DATA_TEXT_LEFT,
                    };
                    $this->trackWidth($colNum, mb_strlen($cellVal) + 4);
                }

                $cells[$colNum] = [
                    'value' => $cellVal,
                    'type' => $cellType,
                    'style' => $style,
                ];
            }

            $this->rows[$rowIndex] = $cells;
            $this->currentRow++;
        }

        $this->addBlankRow();
    }

    public function addBlankRow(): void
    {
        $this->currentRow++;
    }

    public function save(string $filePath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create Excel (.xlsx) archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
        $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildSheetXml());

        $zip->close();
    }

    private function addMergedTextRow(string $text, int $style, int $mergeSpan): void
    {
        $rowIndex = $this->currentRow;
        $this->rows[$rowIndex] = [
            1 => ['value' => $text, 'type' => 'string', 'style' => $style],
        ];
        if ($mergeSpan > 1) {
            $this->merges[] = 'A' . $rowIndex . ':' . $this->columnLetter($mergeSpan) . $rowIndex;
        }
        $this->currentRow++;
    }

    private function trackWidth(int $colNum, int $chars): void
    {
        $clamped = (float) max(10, min(48, $chars));
        if (!isset($this->colWidths[$colNum]) || $clamped > $this->colWidths[$colNum]) {
            $this->colWidths[$colNum] = $clamped;
        }
    }

    private function columnLetter(int $colNum): string
    {
        $letter = '';
        while ($colNum > 0) {
            $rem = ($colNum - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $colNum = intdiv($colNum - 1, 26);
        }
        return $letter;
    }

    private function escapeXml(string $value): string
    {
        // Strip invalid XML 1.0 control characters
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function buildContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        $name = $this->escapeXml($this->sheetName);
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="' . $name . '" sheetId="1" r:id="rId1"/>'
            . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="#,##0.00"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0"/>'
            . '</numFmts>'
            . '<fonts count="8">'
            . '<font><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="16"/><color rgb="FF1E3A8A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="13"/><color rgb="FF374151"/><name val="Calibri"/></font>'
            . '<font><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'
            . '<font><sz val="10"/><color rgb="FF1F2937"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="5">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF2563EB"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="3">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF2563EB"/></left>'
            . '<right style="thin"><color rgb="FF2563EB"/></right>'
            . '<top style="thin"><color rgb="FF2563EB"/></top>'
            . '<bottom style="thin"><color rgb="FF2563EB"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="22">'
            // 0: default
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: tenant title
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 2: report title
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 3: metadata
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            // 4: section heading
            . '<xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 5: table header left
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 6: table header right
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 7: table header center
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 8: data text left
            . '<xf numFmtId="0" fontId="7" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 9: data text center
            . '<xf numFmtId="0" fontId="7" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 10: data currency right
            . '<xf numFmtId="164" fontId="7" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: data integer right
            . '<xf numFmtId="165" fontId="7" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12: summary label
            . '<xf numFmtId="0" fontId="6" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 13: summary currency
            . '<xf numFmtId="164" fontId="6" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 14: summary text
            . '<xf numFmtId="0" fontId="6" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 15: summary integer
            . '<xf numFmtId="165" fontId="6" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 16: data text right
            . '<xf numFmtId="0" fontId="7" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 17: data text left alt
            . '<xf numFmtId="0" fontId="7" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 18: data text center alt
            . '<xf numFmtId="0" fontId="7" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 19: data currency right alt
            . '<xf numFmtId="164" fontId="7" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 20: data integer right alt
            . '<xf numFmtId="165" fontId="7" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 21: data text right alt
            . '<xf numFmtId="0" fontId="7" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function buildSheetXml(): string
    {
        $colsXml = '';
        if (!empty($this->colWidths)) {
            ksort($this->colWidths);
            $colsXml .= '<cols>';
            foreach ($this->colWidths as $colNum => $width) {
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . number_format($width, 2, '.', '') . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $sheetData = '<sheetData>';
        ksort($this->rows);
        foreach ($this->rows as $rowIndex => $cells) {
            ksort($cells);
            $sheetData .= '<row r="' . $rowIndex . '">';
            foreach ($cells as $colNum => $cell) {
                $ref = $this->columnLetter($colNum) . $rowIndex;
                $style = (int) ($cell['style'] ?? 0);
                if (($cell['type'] ?? 'string') === 'number') {
                    $numVal = is_float($cell['value'])
                        ? rtrim(rtrim(sprintf('%.6F', $cell['value']), '0'), '.')
                        : (string) $cell['value'];
                    $sheetData .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $numVal . '</v></c>';
                } else {
                    $escaped = $this->escapeXml((string) ($cell['value'] ?? ''));
                    $sheetData .= '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . $escaped . '</t></is></c>';
                }
            }
            $sheetData .= '</row>';
        }
        $sheetData .= '</sheetData>';

        $mergeXml = '';
        if (!empty($this->merges)) {
            $mergeXml = '<mergeCells count="' . count($this->merges) . '">';
            foreach ($this->merges as $ref) {
                $mergeXml .= '<mergeCell ref="' . $ref . '"/>';
            }
            $mergeXml .= '</mergeCells>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . $sheetData
            . $mergeXml
            . '</worksheet>';
    }
}

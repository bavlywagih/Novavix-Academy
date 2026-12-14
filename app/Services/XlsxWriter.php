<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Dependency-free OOXML (.xlsx) workbook writer.
 *
 * Produces a real Excel file (Office Open XML) using the zip extension, with
 * the shared Novavix report design: branded title block, metadata and filter
 * summary, coloured RTL header, borders, zebra rows, status colours, number
 * formats, frozen header, AutoFilter and print setup. No CSV is ever named
 * .xlsx — this class emits genuine SpreadsheetML parts.
 */
final class XlsxWriter
{
    private const STATUS_STYLE = [
        'success' => 13,
        'warning' => 14,
        'danger'  => 15,
        'info'    => 16,
        'neutral' => 17,
    ];

    /**
     * Build an .xlsx binary string.
     *
     * Spec keys:
     *  - title (string), subtitle (string), meta (array<int, string>),
     *    filters (array<int, string>)
     *  - headers (array<int, string>)
     *  - rows (array<int, array<int, scalar|array{v?:scalar,type?:string,status?:string,wrap?:bool}>>)
     *  - widths (array<int, int>) in characters
     *  - types (array<int, string>) default cell types per column:
     *      text|int|percent|decimal|date
     *  - sheet_name, orientation (landscape|portrait), freeze (bool),
     *    auto_filter (bool), print_title (bool), footer (string)
     *
     * @param array<string, mixed> $spec
     */
    public static function build(array $spec): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required for XLSX export.');
        }

        if (!class_exists('XMLWriter') && !function_exists('htmlspecialchars')) {
            throw new RuntimeException('XML output is unavailable.');
        }

        $headers = array_values(array_map('strval', (array) ($spec['headers'] ?? [])));

        if ($headers === []) {
            throw new RuntimeException('XLSX export requires at least one header column.');
        }

        $columnCount = count($headers);
        $rows = array_values((array) ($spec['rows'] ?? []));
        $types = array_values((array) ($spec['types'] ?? []));
        $widths = array_values((array) ($spec['widths'] ?? []));
        $sheetName = self::sheetName((string) ($spec['sheet_name'] ?? 'Report'));
        $orientation = strtolower((string) ($spec['orientation'] ?? 'landscape')) === 'portrait' ? 'portrait' : 'landscape';
        $freeze = (bool) ($spec['freeze'] ?? true);
        $autoFilter = (bool) ($spec['auto_filter'] ?? true);
        $printTitle = (bool) ($spec['print_title'] ?? true);

        // Header rows: title, organisation line, report/date line, optional filters line.
        $title = (string) ($spec['title'] ?? 'تقرير');
        $subtitle = (string) ($spec['subtitle'] ?? 'Novavix Academy');
        $meta = array_values(array_map('strval', (array) ($spec['meta'] ?? [])));
        $filters = array_values(array_filter(array_map('strval', (array) ($spec['filters'] ?? [])), static fn (string $v): bool => trim($v) !== ''));

        $xmlRows = [];
        $rowIndex = 1;

        $xmlRows[] = self::rowXml($rowIndex, [
            ['v' => $title, 's' => 1],
        ], $columnCount, 30);
        $rowIndex++;

        $xmlRows[] = self::rowXml($rowIndex, [
            ['v' => $subtitle, 's' => 2],
        ], $columnCount, 20);
        $rowIndex++;

        $metaLine = $meta !== [] ? implode('  •  ', $meta) : ('تاريخ التقرير: ' . date('d/m/Y H:i'));
        $xmlRows[] = self::rowXml($rowIndex, [
            ['v' => $metaLine, 's' => 2],
        ], $columnCount, 19);
        $rowIndex++;

        if ($filters !== []) {
            $xmlRows[] = self::rowXml($rowIndex, [
                ['v' => 'الفلاتر: ' . implode('  |  ', $filters), 's' => 2],
            ], $columnCount, 19);
            $rowIndex++;
        }

        // Spacer row.
        $xmlRows[] = '<row r="' . $rowIndex . '" ht="8" customHeight="1"/>';
        $rowIndex++;

        $headerRow = $rowIndex;
        $headerCells = [];

        foreach ($headers as $index => $label) {
            $headerCells[] = ['v' => $label, 's' => 3];
        }

        $xmlRows[] = self::rowXml($rowIndex, $headerCells, $columnCount, 32);
        $rowIndex++;

        $firstDataRow = $rowIndex;

        foreach ($rows as $rowNumber => $row) {
            $cells = [];
            $maxLines = 1;

            for ($col = 0; $col < $columnCount; $col++) {
                $raw = is_array($row) ? ($row[$col] ?? '') : '';
                $descriptor = is_array($raw) ? $raw : ['v' => $raw];
                $value = $descriptor['v'] ?? '';
                $type = (string) ($descriptor['type'] ?? $types[$col] ?? 'text');
                $status = isset($descriptor['status']) ? (string) $descriptor['status'] : '';
                $zebra = ($rowNumber % 2) === 1;

                $style = self::styleFor($type, $status, $zebra);
                $cell = ['v' => $value, 's' => $style, 'type' => $type];

                if ($type === 'int' || $type === 'percent' || $type === 'decimal') {
                    $cell['numeric'] = true;
                }

                $cells[] = $cell;

                if ($type === 'text' && is_string($value) && $value !== '') {
                    $width = max(8, (int) ($widths[$col] ?? 18));
                    $lines = (int) ceil(max(1, mb_strlen($value, 'UTF-8')) / max(4, $width - 2));
                    if ($lines > $maxLines) {
                        $maxLines = min(4, $lines);
                    }
                }
            }

            $height = $maxLines > 1 ? 18 * $maxLines : 23;
            $xmlRows[] = self::rowXml($rowIndex, $cells, $columnCount, $height);
            $rowIndex++;
        }

        $lastDataRow = $rowIndex - 1;
        $lastCol = self::columnLetter($columnCount - 1);
        $mergeRows = [];
        $mergeRows[] = 'A1:' . $lastCol . '1';
        $mergeRows[] = 'A2:' . $lastCol . '2';
        $mergeRows[] = 'A3:' . $lastCol . '3';
        if ($filters !== []) {
            $mergeRows[] = 'A4:' . $lastCol . '4';
        } else {
            // No filters: spacer is row 4, header row 5? Actually spacer row was meta+1 = 4.
        }

        // Recompute actual merged rows from recorded positions: title rows are always 1..3
        // and filters (if any) occupy row 4. The header is the row after the spacer.
        $mergeCellsXml = '<mergeCells count="' . count($mergeRows) . '">';
        foreach ($mergeRows as $ref) {
            $mergeCellsXml .= '<mergeCell ref="' . $ref . '"/>';
        }
        $mergeCellsXml .= '</mergeCells>';

        $filterRef = 'A' . $headerRow . ':' . $lastCol . max($firstDataRow, $lastDataRow);

        $colsXml = '<cols>';
        for ($col = 0; $col < $columnCount; $col++) {
            $width = max(8, min(60, (int) ($widths[$col] ?? 18)));
            $colsXml .= '<col min="' . ($col + 1) . '" max="' . ($col + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $paneXml = '';
        if ($freeze) {
            $paneXml = '<pane ySplit="' . $headerRow . '" topLeftCell="A' . ($headerRow + 1) . '" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="A' . ($headerRow + 1) . '" sqref="A' . ($headerRow + 1) . '"/>';
        }

        $autoFilterXml = $autoFilter ? ('<autoFilter ref="' . $filterRef . '"/>') : '';
        $footer = (string) ($spec['footer'] ?? 'Novavix Academy — تقرير مُصدَّر من المنصة');
        $footerXml = htmlspecialchars($footer, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="A1:' . $lastCol . max(1, $lastDataRow) . '"/>'
            . '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0"' . ($freeze ? '' : ' tabSelected="1"') . '>'
            . $paneXml
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="23"/>'
            . $colsXml
            . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
            . $autoFilterXml
            . $mergeCellsXml
            . '<printOptions horizontalCentered="1"/>'
            . '<pageMargins left="0.3" right="0.3" top="0.55" bottom="0.55" header="0.25" footer="0.25"/>'
            . '<pageSetup paperSize="9" orientation="' . $orientation . '" fitToWidth="1" fitToHeight="0"/>'
            . '<headerFooter><oddHeader>&amp;C&amp;"Arial,Bold"&amp;12Novavix Academy</oddHeader>'
            . '<oddFooter>&amp;L&amp;"Arial"&amp;9' . $footerXml . '&amp;R&amp;"Arial"&amp;9&amp;P / &amp;N</oddFooter></headerFooter>'
            . '</worksheet>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<workbookPr date1904="0"/>'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="12000"/></bookViews>'
            . '<sheets><sheet name="' . self::xml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
            . ($printTitle ? '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\'' . self::xml(str_replace("'", "''", $sheetName)) . '\'!$1:$' . $headerRow . '</definedName></definedNames>' : '')
            . '<calcPr calcId="171027"/>'
            . '</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::xml($title) . '</dc:title>'
            . '<dc:creator>Novavix Academy</dc:creator>'
            . '<cp:lastModifiedBy>Novavix Academy</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . date('Y-m-d\TH:i:s\Z') . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . date('Y-m-d\TH:i:s\Z') . '</dcterms:modified>'
            . '</cp:coreProperties>';

        $app = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Novavix Academy</Application>'
            . '<DocSecurity>0</DocSecurity>'
            . '<Company>Novavix Academy</Company>'
            . '</Properties>';

        $temp = tempnam(sys_get_temp_dir(), 'nvxlsx');

        if ($temp === false) {
            throw new RuntimeException('Could not create a temporary file for XLSX export.');
        }

        try {
            $zip = new ZipArchive();

            if ($zip->open($temp, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open temporary XLSX archive.');
            }

            $zip->addFromString('[Content_Types].xml', $contentTypes);
            $zip->addFromString('_rels/.rels', $rootRels);
            $zip->addFromString('docProps/core.xml', $core);
            $zip->addFromString('docProps/app.xml', $app);
            $zip->addFromString('xl/workbook.xml', $workbook);
            $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
            $zip->addFromString('xl/styles.xml', self::stylesXml());
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);

            if (!$zip->close()) {
                throw new RuntimeException('Could not finalize XLSX archive.');
            }

            $binary = file_get_contents($temp);

            if ($binary === false || $binary === '') {
                throw new RuntimeException('Generated XLSX file is empty.');
            }

            return $binary;
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /** @param array<int, array{v: mixed, s: int, type?: string, numeric?: bool}> $cells */
    private static function rowXml(int $rowNumber, array $cells, int $columnCount, int $height): string
    {
        $xml = '<row r="' . $rowNumber . '" ht="' . $height . '" customHeight="1">';

        foreach ($cells as $col => $cell) {
            if ($col >= $columnCount) {
                break;
            }

            $ref = self::columnLetter($col) . $rowNumber;
            $style = (int) ($cell['s'] ?? 0);

            if (!empty($cell['numeric'])) {
                $number = is_numeric($cell['v'] ?? null) ? (float) $cell['v'] : 0.0;
                $formatted = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
                if ($formatted === '' || $formatted === '-0') {
                    $formatted = '0';
                }
                $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $formatted . '</v></c>';
            } else {
                $text = self::cleanText($cell['v'] ?? '');
                $xml .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($text) . '</t></is></c>';
            }
        }

        return $xml . '</row>';
    }

    private static function styleFor(string $type, string $status, bool $zebra): int
    {
        if ($status !== '' && isset(self::STATUS_STYLE[$status])) {
            return self::STATUS_STYLE[$status];
        }

        return match ($type) {
            'int'     => $zebra ? 7 : 6,
            'percent' => $zebra ? 9 : 8,
            'decimal' => $zebra ? 11 : 10,
            default   => $zebra ? 5 : 4,
        };
    }

    private static function columnLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $rem = ($index - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }

    private static function cleanText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = (string) $value;
        // Strip XML-invalid control characters while keeping tabs/newlines.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';

        return $text;
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function sheetName(string $name): string
    {
        $name = preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', $name) ?? 'Report';
        $name = trim($name, " '");

        if ($name === '') {
            $name = 'Report';
        }

        return mb_substr($name, 0, 31, 'UTF-8');
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="0.0&quot;%&quot;"/>'
            . '<numFmt numFmtId="165" formatCode="0.00"/>'
            . '</numFmts>'
            . '<fonts count="9">'
            . '<font><sz val="11"/><color rgb="FF1F2937"/><name val="Arial"/></font>'
            . '<font><b/><sz val="16"/><color rgb="FF1F3A5F"/><name val="Arial"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF475569"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF166534"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF92400E"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF991B1B"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF1E40AF"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF334155"/><name val="Arial"/></font>'
            . '</fonts>'
            . '<fills count="10">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F3A5F"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF3F6FA"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBEAFE"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF7"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFD1D5DB"/></left><right style="thin"><color rgb="FFD1D5DB"/></right><top style="thin"><color rgb="FFD1D5DB"/></top><bottom style="thin"><color rgb="FFD1D5DB"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="18">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="9" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="right" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="165" fontId="0" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="7" fillId="7" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '<xf numFmtId="0" fontId="8" fillId="8" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1" readingOrder="2"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/>'
            . '<tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/>'
            . '</styleSheet>';
    }
}

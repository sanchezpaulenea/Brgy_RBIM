<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Writes a plain .xlsx workbook (text cells, bold header row) straight to a
 * zip file, one row at a time. Built for the full database spreadsheet:
 * PhpSpreadsheet keeps every cell in memory and took minutes for the whole
 * database, which timed out the download.
 */
final class StreamingXlsxWriter
{
    /** @var list<array{title: string, path: string}> */
    private array $sheets = [];

    private string $workDir;

    public function __construct()
    {
        $this->workDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rbim-xlsx-'.bin2hex(random_bytes(6));

        if (! @mkdir($this->workDir, 0700, true) && ! is_dir($this->workDir)) {
            throw new RuntimeException('Could not create a temporary folder for the spreadsheet.');
        }
    }

    public function __destruct()
    {
        foreach ($this->sheets as $sheet) {
            @unlink($sheet['path']);
        }

        @rmdir($this->workDir);
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<int, list<mixed>>  $rows
     */
    public function addSheet(string $title, array $headings, iterable $rows): void
    {
        $path = $this->workDir.DIRECTORY_SEPARATOR.'sheet'.(count($this->sheets) + 1).'.xml';
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Could not write the spreadsheet.');
        }

        $widths = array_map(fn (string $heading): int => mb_strlen($heading), $headings);
        $body = '';
        $rowNumber = 1;
        $body .= $this->rowXml($rowNumber++, $headings, 1);

        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $length = mb_strlen((string) $value);

                if ($length > ($widths[$index] ?? 0)) {
                    $widths[$index] = $length;
                }
            }

            $body .= $this->rowXml($rowNumber++, $row, 0);

            if (strlen($body) > 1_048_576) {
                fwrite($handle, $body);
                $body = '';
            }
        }

        fwrite($handle, $body);
        fclose($handle);

        // Column widths go before sheetData, so the sheet is wrapped afterwards.
        $cols = '';

        foreach ($widths as $index => $width) {
            $column = $index + 1;
            $cols .= sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $column, $column, min(60, max(8, $width + 2)));
        }

        $wrapped = $path.'.full';
        $out = fopen($wrapped, 'wb');
        $in = fopen($path, 'rb');

        if ($out === false || $in === false) {
            throw new RuntimeException('Could not write the spreadsheet.');
        }

        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .($cols !== '' ? '<cols>'.$cols.'</cols>' : '')
            .'<sheetData>');
        stream_copy_to_stream($in, $out);
        fwrite($out, '</sheetData></worksheet>');
        fclose($in);
        fclose($out);
        @unlink($path);
        rename($wrapped, $path);

        $this->sheets[] = ['title' => $title, 'path' => $path];
    }

    /**
     * The finished workbook as a string.
     */
    public function contents(): string
    {
        if ($this->sheets === []) {
            $this->addSheet('Backup', ['Notice'], [['No records were available to export.']]);
        }

        $zipPath = $this->workDir.DIRECTORY_SEPARATOR.'workbook.xlsx';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not build the spreadsheet.');
        }

        $count = count($this->sheets);
        $overrides = '';
        $sheetEntries = '';
        $relationships = '';

        foreach ($this->sheets as $index => $sheet) {
            $number = $index + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetEntries .= '<sheet name="'.$this->escape($sheet['title']).'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $relationships .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            $zip->addFile($sheet['path'], 'xl/worksheets/sheet'.$number.'.xml');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$overrides
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetEntries.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships
            .'<Relationship Id="rId'.($count + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            .'</styleSheet>');

        if (! $zip->close()) {
            throw new RuntimeException('Could not build the spreadsheet.');
        }

        $contents = file_get_contents($zipPath);
        @unlink($zipPath);

        if ($contents === false) {
            throw new RuntimeException('Could not read the spreadsheet.');
        }

        return $contents;
    }

    /**
     * @param  list<mixed>  $values
     */
    private function rowXml(int $rowNumber, array $values, int $style): string
    {
        $xml = '<row r="'.$rowNumber.'">';

        foreach (array_values($values) as $index => $value) {
            $text = (string) ($value ?? '');

            if ($text === '') {
                continue;
            }

            $xml .= '<c r="'.$this->columnName($index).$rowNumber.'" t="inlineStr"'.($style ? ' s="'.$style.'"' : '').'>'
                .'<is><t xml:space="preserve">'.$this->escape($text).'</t></is></c>';
        }

        return $xml.'</row>';
    }

    private function columnName(int $index): string
    {
        $name = '';
        $index++;

        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $name = chr(65 + $remainder).$name;
            $index = intdiv($index - 1, 26);
        }

        return $name;
    }

    private function escape(string $value): string
    {
        // Drop control characters XML 1.0 does not allow.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? $value;

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

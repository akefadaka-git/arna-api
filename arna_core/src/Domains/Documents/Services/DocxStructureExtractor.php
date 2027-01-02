<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Documents\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

final class DocxStructureExtractor
{
    private const DOCUMENT_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const MAX_ENTRIES = 256;
    private const MAX_XML_BYTES = 8388608;
    private const MAIN_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    /** @return array{format:string,text:string,blocks:list<array<string,mixed>>,language_hint:string} */
    public function extract(\MaaleArna\Arna\Core\Domains\FileManagement\Models\File $file, int $tenantId): array
    {
        $admission = app(DocumentIngestionPolicy::class)->inspect($file, $tenantId);
        if ($admission['format'] !== 'docx' || $admission['mime_type'] !== self::DOCUMENT_MIME) {
            throw new InvalidArgumentException('The DOCX extractor accepts DOCX sources only.');
        }

        $temporary = tempnam(sys_get_temp_dir(), 'arna-docx-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to allocate an isolated DOCX staging file.');
        }
        @chmod($temporary, 0600);

        try {
            $this->stageSource($file->disk, $file->path, $temporary, $admission['size']);
            return $this->parsePackage($temporary);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function stageSource(string $disk, string $path, string $target, int $expectedBytes): void
    {
        $input = Storage::disk($disk)->readStream($path);
        if (! is_resource($input)) {
            throw new RuntimeException('The admitted DOCX source could not be opened from storage.');
        }
        $output = fopen($target, 'wb');
        if (! is_resource($output)) {
            fclose($input);
            throw new RuntimeException('Unable to open the isolated DOCX staging file.');
        }

        $copied = 0;
        try {
            while (! feof($input)) {
                $chunk = fread($input, 8192);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read the DOCX source stream.');
                }
                $copied += strlen($chunk);
                if ($copied > $expectedBytes || $copied > (int) config('arna_ai.documents.max_source_bytes', 26214400)) {
                    throw new InvalidArgumentException('The DOCX source exceeded its admitted byte limit.');
                }
                if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Unable to stage the complete DOCX source.');
                }
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        if ($copied !== $expectedBytes) {
            throw new InvalidArgumentException('The stored DOCX byte count does not match its metadata.');
        }
    }

    /** @return array{format:string,text:string,blocks:list<array<string,mixed>>,language_hint:string} */
    private function parsePackage(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('The DOCX package is not a valid ZIP archive.');
        }

        try {
            if ($zip->numFiles < 2 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new InvalidArgumentException('The DOCX package contains an invalid number of entries.');
            }
            $expanded = 0;
            $seen = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat) || ! isset($stat['name'], $stat['size'])) {
                    throw new InvalidArgumentException('The DOCX package contains an unreadable entry.');
                }
                $name = (string) $stat['name'];
                if ($name === '' || str_starts_with($name, '/') || str_contains($name, "\0")
                    || preg_match('~(^|/)\.\.(/|$)~', $name) === 1 || isset($seen[$name])) {
                    throw new InvalidArgumentException('The DOCX package contains an unsafe or duplicate entry name.');
                }
                $seen[$name] = true;
                $expanded += (int) $stat['size'];
                if ($expanded > min(209715200, (int) config('arna_ai.documents.max_source_bytes', 26214400) * 8)) {
                    throw new InvalidArgumentException('The DOCX package expands beyond the permitted safety limit.');
                }
                if (method_exists($zip, 'getExternalAttributesIndex')
                    && $zip->getExternalAttributesIndex($i, $opsys, $attributes)
                    && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new InvalidArgumentException('The DOCX package contains a symbolic link.');
                }
            }

            if (! isset($seen['[Content_Types].xml'], $seen['word/document.xml'])) {
                throw new InvalidArgumentException('The DOCX package is missing required OOXML parts.');
            }
            $typesXml = $zip->getFromName('[Content_Types].xml');
            if (! is_string($typesXml) || $typesXml === '' || strlen($typesXml) > 1048576
                || stripos($typesXml, '<!DOCTYPE') !== false || stripos($typesXml, '<!ENTITY') !== false) {
                throw new InvalidArgumentException('The DOCX content-type manifest is invalid.');
            }
            $typesDocument = new DOMDocument();
            if (! $typesDocument->loadXML($typesXml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw new InvalidArgumentException('The DOCX content-type manifest is malformed.');
            }
            $typesXPath = new DOMXPath($typesDocument);
            $typesXPath->registerNamespace('ct', 'http://schemas.openxmlformats.org/package/2006/content-types');
            $mainType = $typesXPath->query('/ct:Types/ct:Override[@PartName="/word/document.xml"]/@ContentType')->item(0);
            if ($mainType?->nodeValue !== self::MAIN_CONTENT_TYPE) {
                throw new InvalidArgumentException('The DOCX package does not declare a valid main document part.');
            }

            $xml = $zip->getFromName('word/document.xml');
            if (! is_string($xml) || $xml === '' || strlen($xml) > self::MAX_XML_BYTES
                || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                throw new InvalidArgumentException('The DOCX document XML is empty, oversized, or unsafe.');
            }

            $document = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                    throw new InvalidArgumentException('The DOCX document XML is malformed.');
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }

            if ($document->documentElement?->localName !== 'document'
                || $document->documentElement?->namespaceURI !== 'http://schemas.openxmlformats.org/wordprocessingml/2006/main') {
                throw new InvalidArgumentException('The DOCX main document root element is invalid.');
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $body = $xpath->query('/w:document/w:body')->item(0);
            if (! $body instanceof DOMElement) {
                throw new InvalidArgumentException('The DOCX document body is missing.');
            }

            $blocks = [];
            foreach ($body->childNodes as $child) {
                if (! $child instanceof DOMElement) {
                    continue;
                }
                if ($child->localName === 'p') {
                    $paragraph = $this->paragraph($child, $xpath);
                    if ($paragraph['text'] !== '') {
                        $blocks[] = $paragraph;
                    }
                } elseif ($child->localName === 'tbl') {
                    $table = $this->table($child, $xpath);
                    if ($table['rows'] !== []) {
                        $blocks[] = $table;
                    }
                }
            }

            return [
                'format' => 'docx',
                'text' => implode("\n", array_map(static fn (array $block): string => $block['text'], $blocks)),
                'blocks' => $blocks,
                'language_hint' => 'und',
            ];
        } finally {
            $zip->close();
        }
    }

    /** @return array{type:string,style:?string,text:string} */
    private function paragraph(DOMElement $element, DOMXPath $xpath): array
    {
        $styleNode = $xpath->query('./w:pPr/w:pStyle/@w:val', $element)->item(0);
        $runs = $xpath->query('.//w:t | .//w:tab | .//w:br', $element);
        $text = '';
        foreach ($runs as $run) {
            $text .= match ($run->localName) {
                'tab' => "\t",
                'br' => "\n",
                default => $run->textContent,
            };
        }
        return ['type' => 'paragraph', 'style' => $styleNode?->nodeValue, 'text' => trim($text)];
    }

    /** @return array{type:string,rows:list<list<string>>,text:string} */
    private function table(DOMElement $element, DOMXPath $xpath): array
    {
        $rows = [];
        foreach ($xpath->query('./w:tr', $element) as $row) {
            $cells = [];
            foreach ($xpath->query('./w:tc', $row) as $cell) {
                $paragraphs = [];
                foreach ($xpath->query('./w:p', $cell) as $paragraph) {
                    $value = $this->paragraph($paragraph, $xpath)['text'];
                    if ($value !== '') {
                        $paragraphs[] = $value;
                    }
                }
                $cells[] = implode("\n", $paragraphs);
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        return [
            'type' => 'table',
            'rows' => $rows,
            'text' => implode("\n", array_map(static fn (array $row): string => implode("\t", $row), $rows)),
        ];
    }
}

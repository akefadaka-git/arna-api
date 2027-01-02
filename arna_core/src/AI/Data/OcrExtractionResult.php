<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Data;

use InvalidArgumentException;

final readonly class OcrExtractionResult
{
    /** @param list<array{page:int,text:string,confidence:float}> $pages */
    public function __construct(
        public string $text,
        public array $pages,
        public array $languages,
        public string $workerVersion,
    ) {
        if ($workerVersion === '' || strlen($workerVersion) > 64 || count($pages) > 20) {
            throw new InvalidArgumentException('The OCR worker result metadata is invalid.');
        }
        foreach ($pages as $page) {
            if (! isset($page['page'], $page['text'], $page['confidence'])
                || ! is_int($page['page']) || $page['page'] < 1
                || ! is_string($page['text']) || ! is_numeric($page['confidence'])
                || (float) $page['confidence'] < 0 || (float) $page['confidence'] > 1) {
                throw new InvalidArgumentException('The OCR worker returned an invalid page result.');
            }
        }
        if (array_diff($languages, ['amh', 'eng']) !== []) {
            throw new InvalidArgumentException('The OCR worker returned an unsupported language.');
        }
    }
}

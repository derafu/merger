<?php

declare(strict_types=1);

/**
 * Derafu: Merger - Combine Multiple Files Into One, By Format.
 *
 * Copyright (c) 2026 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\Merger\Type;

use Derafu\Merger\Contract\FormatMergerInterface;
use Derafu\Merger\Exception\MergerException;
use Derafu\Merger\Exception\MissingOptionalDependencyException;
use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Merges PDF documents into a single one, page by page, in order. Each page
 * keeps its size and its orientation.
 *
 * Needs `mpdf/mpdf` (and its own `setasign/fpdi` dependency), which this
 * package only requires optionally (`require-dev`/`suggest`) — most
 * consumers of `derafu/merger` will never merge PDFs specifically.
 */
final class PdfMerger implements FormatMergerInterface
{
    /**
     * {@inheritDoc}
     *
     * @param array{mpdf?: array<string,mixed>} $options `mpdf`: constructor
     * configuration passed to `Mpdf` (see mPDF's own documentation).
     * @throws MissingOptionalDependencyException If `mpdf/mpdf` is not
     * installed.
     */
    public function merge(array $contents, array $options = []): string
    {
        if (empty($contents)) {
            throw new MergerException(
                'Cannot merge an empty list of contents.'
            );
        }

        if (!class_exists(Mpdf::class)) {
            throw MissingOptionalDependencyException::forFeature(
                self::class . '::merge()',
                'mpdf/mpdf'
            );
        }

        $mpdf = new Mpdf($options['mpdf'] ?? []);

        foreach ($contents as $content) {
            $pageCount = $mpdf->setSourceFile(
                StreamReader::createByString($content)
            );

            for ($page = 1; $page <= $pageCount; $page++) {
                $templateId = $mpdf->importPage($page);
                $size = $mpdf->getTemplateSize($templateId);
                if (!is_array($size)) {
                    throw new MergerException([
                        'Cannot determine the dimensions of imported PDF page {page}.',
                        'page' => $page,
                    ]);
                }

                // Each page keeps the size of the page that it comes from. mPDF
                // takes the sheet size with its short side first and turns it
                // with the orientation.
                $mpdf->AddPageByArray([
                    'orientation' => $size['width'] > $size['height']
                        ? 'L'
                        : 'P',
                    'sheet-size' => [
                        min($size['width'], $size['height']),
                        max($size['width'], $size['height']),
                    ],
                ]);
                $mpdf->useTemplate($templateId);
            }
        }

        $pdf = $mpdf->Output('', 'S');
        if (!is_string($pdf)) {
            throw new MergerException([
                'The generated PDF must be a string; {type} given.',
                'type' => get_debug_type($pdf),
            ]);
        }

        return $pdf;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(string $mimeType): bool
    {
        return $mimeType === 'application/pdf';
    }
}

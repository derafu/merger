<?php

declare(strict_types=1);

/**
 * Derafu: Merger - Combine Multiple Files Into One, By Format.
 *
 * Copyright (c) 2026 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\TestsMerger;

use Composer\Autoload\ClassLoader;
use Derafu\Merger\Exception\MergerException;
use Derafu\Merger\Exception\MissingOptionalDependencyException;
use Derafu\Merger\Translation\MergerTranslationResourceProvider;
use Derafu\Merger\Type\PdfMerger;
use Derafu\Translation\TranslatorFactory;
use Mpdf\Mpdf;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use setasign\Fpdi\PdfParser\StreamReader;

#[CoversClass(PdfMerger::class)]
#[UsesClass(MissingOptionalDependencyException::class)]
#[UsesClass(MergerTranslationResourceProvider::class)]
class PdfMergerTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testReportsAMissingOptionalDependencyBeforeReadingPdfContents(): void
    {
        $this->assertFalse(class_exists(Mpdf::class, false));
        $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
        $this->assertInstanceOf(ClassLoader::class, $loader);
        $directories = $loader->getPrefixesPsr4()['Mpdf\\'];
        $loader->setPsr4('Mpdf\\', []);

        try {
            try {
                (new PdfMerger())->merge(['Unread PDF content']);
                $this->fail('PDF merging must report the missing dependency.');
            } catch (MissingOptionalDependencyException $exception) {
                $feature = PdfMerger::class . '::merge()';
                $this->assertSame("$feature requires mpdf/mpdf, which is not installed. Run: composer require mpdf/mpdf", $exception->getMessage());
                $translator = TranslatorFactory::create('es', resourceProviders: [new MergerTranslationResourceProvider()]);
                $this->assertSame("$feature requiere mpdf/mpdf, que no está instalado. Ejecuta: composer require mpdf/mpdf", $exception->trans($translator));
            }
        } finally {
            $loader->setPsr4('Mpdf\\', $directories);
        }
    }

    public function testKeepsLandscapeAndPortraitPagesInTheirOriginalOrder(): void
    {
        $landscape = new Mpdf(['orientation' => 'L']);
        $landscape->WriteHTML('<p>Landscape page</p>');
        $portrait = new Mpdf(['orientation' => 'P']);
        $portrait->WriteHTML('<p>Portrait page</p>');

        $landscapePdf = $landscape->Output('', 'S');
        $portraitPdf = $portrait->Output('', 'S');
        $this->assertIsString($landscapePdf);
        $this->assertIsString($portraitPdf);

        $result = (new PdfMerger())->merge([
            $landscapePdf,
            $portraitPdf,
        ]);

        $reader = new Mpdf();
        $this->assertSame(2, $reader->setSourceFile(StreamReader::createByString($result)));
        $first = $reader->getTemplateSize($reader->importPage(1));
        $second = $reader->getTemplateSize($reader->importPage(2));
        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertGreaterThan($first['height'], $first['width']);
        $this->assertGreaterThan($second['width'], $second['height']);
    }

    public function testMergesMultiplePdfsPageByPage(): void
    {
        $merger = new PdfMerger();

        $pdfA = $this->makeOnePagePdf('Uno');
        $pdfB = $this->makeTwoPagePdf('Dos', 'Tres');

        $result = $merger->merge([$pdfA, $pdfB]);

        $this->assertSame(3, $this->countPages($result));
    }

    public function testMergingASinglePdfKeepsItsPageCount(): void
    {
        $merger = new PdfMerger();

        $pdf = $this->makeTwoPagePdf('Uno', 'Dos');

        $result = $merger->merge([$pdf]);

        $this->assertSame(2, $this->countPages($result));
    }

    public function testAcceptsMpdfConstructorOptions(): void
    {
        $merger = new PdfMerger();

        $pdf = $this->makeOnePagePdf('Uno');

        $result = $merger->merge(
            [$pdf],
            ['mpdf' => ['pdf_version' => '1.7']]
        );

        $this->assertStringStartsWith('%PDF-1.7', $result);
        $this->assertSame(1, $this->countPages($result));
    }

    public function testEveryPageKeepsTheSizeOfThePageThatItComesFrom(): void
    {
        $sources = [
            $this->makePdf(['format' => 'A5'], 'A5'),
            $this->makePdf(['format' => 'A3', 'orientation' => 'L'], 'A3'),
            $this->makePdf(['format' => 'Letter'], 'Letter'),
            $this->makePdf(['format' => [100, 100]], 'Square'),
        ];

        $this->assertSame(['148x210', '420x297', '216x279', '100x100'], $this->pageSizes((new PdfMerger())->merge($sources)));
    }

    public function testThePagesHaveTheContentOfTheirSources(): void
    {
        $result = (new PdfMerger())->merge([
            $this->makePdf([], 'Uno'),
            $this->makePdf([], 'Dos'),
        ]);

        // The imported pages are in the PDF, and each page draws one of them.
        $this->assertSame(['Uno', 'Dos'], $this->captured($result, '/\((.*?)\)\s*Tj/'));
        $this->assertSame(['TPL0', 'TPL1'], $this->captured($result, '/\/(TPL\d+)\s+Do\b/'));
    }

    /**
     * A PDF of one page with a text, written with the core fonts of mPDF so
     * the text is plain inside its stream.
     *
     * @param array<string,mixed> $config
     */
    private function makePdf(array $config, string $text): string
    {
        $mpdf = new Mpdf($config + ['mode' => 'c']);
        $mpdf->WriteHTML('<p>' . $text . '</p>');

        $pdf = $mpdf->Output('', 'S');
        $this->assertIsString($pdf);

        return $pdf;
    }

    /**
     * The size of each page of a PDF, in millimetres.
     *
     * @return list<string>
     */
    private function pageSizes(string $pdf): array
    {
        $reader = new Mpdf();
        $count = $reader->setSourceFile(StreamReader::createByString($pdf));
        $sizes = [];
        for ($page = 1; $page <= $count; $page++) {
            $size = $reader->getTemplateSize($reader->importPage($page));
            $this->assertIsArray($size);
            ['width' => $width, 'height' => $height] = $size;
            if (!is_float($width) || !is_float($height)) {
                $this->fail('The size of a page is in millimetres.');
            }
            $sizes[] = round($width) . 'x' . round($height);
        }

        return $sizes;
    }

    /**
     * What a pattern captures in the streams of a PDF, in order.
     *
     * @return list<string>
     */
    private function captured(string $pdf, string $pattern): array
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $matches = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content !== false && preg_match_all($pattern, $content, $found) > 0) {
                array_push($matches, ...$found[1]);
            }
        }

        return $matches;
    }

    public function testThrowsWhenMergingAnEmptyList(): void
    {
        $merger = new PdfMerger();

        $this->expectException(MergerException::class);

        $merger->merge([]);
    }

    public function testSupportsOnlyPdf(): void
    {
        $merger = new PdfMerger();

        $this->assertTrue($merger->supports('application/pdf'));
        $this->assertFalse($merger->supports('text/html'));
        $this->assertFalse($merger->supports('application/octet-stream'));
    }

    private function makeOnePagePdf(string $text): string
    {
        $mpdf = new Mpdf();
        $mpdf->WriteHTML('<p>' . $text . '</p>');

        $pdf = $mpdf->Output('', 'S');
        $this->assertIsString($pdf);

        return $pdf;
    }

    private function makeTwoPagePdf(string $textA, string $textB): string
    {
        $mpdf = new Mpdf();
        $mpdf->WriteHTML('<p>' . $textA . '</p>');
        $mpdf->AddPage();
        $mpdf->WriteHTML('<p>' . $textB . '</p>');

        $pdf = $mpdf->Output('', 'S');
        $this->assertIsString($pdf);

        return $pdf;
    }

    private function countPages(string $pdf): int
    {
        $mpdf = new Mpdf();

        return $mpdf->setSourceFile(StreamReader::createByString($pdf));
    }
}

<?php

namespace Tests\Feature\Services;

use App\Models\Publication;
use App\Services\PublicationTextExtractor;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;
use ZipArchive;

class PublicationTextExtractorTest extends TestCase
{
    private PublicationTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Http::preventStrayRequests();
        $this->extractor = app(PublicationTextExtractor::class);
    }

    public function test_docx_preserves_unicode_paragraphs_runs_and_table_cells(): void
    {
        $path = 'publications/word/paper.docx';
        $word = new PhpWord;
        $section = $word->addSection();
        $section->addText("  O‘zbekcha\u{00A0}  matn   ");
        $section->addTextBreak(3);
        $run = $section->addTextRun();
        $run->addText('Русский ');
        $run->addText('текст', ['bold' => true]);
        $section->addText("English\u{200B}    text");
        $table = $section->addTable();
        $table->addRow();
        $table->addCell()->addText('Shahar');
        $table->addCell()->addText('Город');
        $table->addRow();
        $table->addCell()->addText('Toshkent');
        $table->addCell()->addTextRun()->addText('Ташкент');
        Storage::disk('local')->makeDirectory(dirname($path));
        IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path($path));
        $hash = Storage::disk('local')->checksum($path);

        $result = $this->extractor->extract(new Publication(['word_file' => $path]), 'word_file');

        $this->assertSame([
            'status' => 'ok',
            'text' => "O‘zbekcha matn\n\nРусский текст\nEnglish text\nShahar | Город\nToshkent | Ташкент",
        ], $result);
        $this->assertSame($hash, Storage::disk('local')->checksum($path));
        $this->assertSame([$path], Storage::disk('local')->allFiles());
        Http::assertNothingSent();
    }

    public function test_word_97_translation_is_read_by_the_binary_doc_reader(): void
    {
        $path = 'publications/translations/sample.doc';
        Storage::disk('local')->put($path, $this->word97("Salom   dunyo\rПривет мир\rHello\r"));

        $result = $this->extractor->extract(new Publication(['translation_file' => $path]), 'translation_file');

        $this->assertSame(['status' => 'ok', 'text' => "Salom dunyo\nПривет мир\nHello"], $result);
    }

    public function test_pdf_text_is_normalized_and_a_blank_page_has_no_text(): void
    {
        $path = 'publications/pdf/paper.pdf';
        $paper = new Publication(['pdf_file' => $path]);
        Storage::disk('local')->put($path, $this->pdf("Sample    paper\x01"));

        $this->assertSame(['status' => 'ok', 'text' => 'Sample paper'], $this->extractor->extract($paper, 'pdf_file'));

        Storage::disk('local')->put($path, $this->pdf(''));
        $this->assertSame(['status' => 'no_text', 'text' => null], $this->extractor->extract($paper, 'pdf_file'));
    }

    public function test_only_authorized_fields_and_private_paths_are_processed(): void
    {
        Process::fake();
        $path = 'publications/pdf/public.pdf';
        Storage::disk('public')->put($path, $this->pdf('Not private'));
        $paper = new Publication(['pdf_file' => $path, 'source' => $path]);

        $this->assertSame('missing', $this->extractor->extract($paper, 'word_file')['status']);
        $this->assertSame('missing', $this->extractor->extract($paper, 'pdf_file')['status']);
        $this->assertSame('invalid_source', $this->extractor->extract($paper, 'source')['status']);
        foreach (['publications/pdf/../word/test.pdf', 'publications/word/paper.doc', 'publications/pdf/script.php', 'https://example.org/a.pdf'] as $invalid) {
            $paper->pdf_file = $invalid;
            $this->assertSame('invalid_source', $this->extractor->extract($paper, 'pdf_file')['status']);
        }
        Process::assertNothingRan();
    }

    #[TestWith(['pdf', 'not a PDF', 'invalid_type'])]
    #[TestWith(['doc', '%PDF-1.4', 'invalid_type'])]
    #[TestWith(['docx', 'plain text', 'invalid_type'])]
    #[TestWith(['pdf', '%PDF-1.4 broken', 'invalid_document'])]
    #[TestWith(['docx', "PK\x03\x04broken", 'invalid_document'])]
    #[TestWith(['doc', "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1", 'invalid_document'])]
    #[TestWith(['pdf', '', 'invalid_document'])]
    public function test_rejects_mislabeled_or_corrupt_files(string $extension, string $contents, string $status): void
    {
        $path = 'publications/translations/paper.'.$extension;
        Storage::disk('local')->put($path, $contents);
        $result = $this->extractor->extract(new Publication(['translation_file' => $path]), 'translation_file');

        $this->assertSame(['status' => $status, 'text' => null], $result);
        $this->assertSame([$path], Storage::disk('local')->allFiles());
    }

    public function test_oversized_input_is_rejected_before_starting_a_process(): void
    {
        Process::fake();
        $path = 'publications/pdf/large.pdf';
        Storage::disk('local')->put($path, '%PDF-'.str_repeat('0', 10 * 1024 * 1024));

        $result = $this->extractor->extract(new Publication(['pdf_file' => $path]), 'pdf_file');

        $this->assertSame(['status' => 'limit_exceeded', 'text' => null], $result);
        Process::assertNothingRan();
    }

    public function test_compressed_docx_exceeding_the_unpacked_limit_is_rejected(): void
    {
        $path = 'publications/word/large.docx';
        Storage::disk('local')->makeDirectory(dirname($path));
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($path), ZipArchive::CREATE);
        $entry = str_repeat('a', 1024 * 1024);
        for ($i = 0; $i < 33; $i++) {
            $zip->addFromString("word/media/{$i}.bin", $entry);
        }
        $zip->close();

        $result = $this->extractor->extract(new Publication(['word_file' => $path]), 'word_file');

        $this->assertSame(['status' => 'limit_exceeded', 'text' => null], $result);
    }

    #[TestWith(['<!DOCTYPE document [<!ENTITY name "unexpected">]><document>&name;</document>'])]
    #[TestWith(['<document><body>unclosed'])]
    public function test_unsafe_and_malformed_word_xml_are_rejected(string $xml): void
    {
        $path = 'publications/word/broken.docx';
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));
        $word = new PhpWord;
        $word->addSection()->addText('Original');
        IOFactory::createWriter($word, 'Word2007')->save($disk->path($path));
        $zip = new ZipArchive;
        $zip->open($disk->path($path));
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        $result = $this->extractor->extract(new Publication(['word_file' => $path]), 'word_file');

        $this->assertSame(['status' => 'invalid_document', 'text' => null], $result);
        $this->assertSame([], $disk->allDirectories('publication-extraction'));
        Http::assertNothingSent();
    }

    public function test_timeout_cleans_up_and_does_not_return_partial_text(): void
    {
        $path = 'publications/pdf/paper.pdf';
        Storage::disk('local')->put($path, $this->pdf('Confidential'));
        Process::fake(static function (PendingProcess $process): ProcessTimedOutException {
            $original = new SymfonyTimeout(new SymfonyProcess($process->command), SymfonyTimeout::TYPE_GENERAL);

            return new ProcessTimedOutException($original, Process::result('Confidential'));
        });

        $result = $this->extractor->extract(new Publication(['pdf_file' => $path]), 'pdf_file');

        $this->assertSame(['status' => 'timeout', 'text' => null], $result);
        $this->assertSame([], Storage::disk('local')->allDirectories('publication-extraction'));
    }

    public function test_worker_errors_are_not_returned_to_the_caller(): void
    {
        $path = 'publications/pdf/paper.pdf';
        Storage::disk('local')->put($path, $this->pdf('Confidential'));
        Process::fake(['*' => Process::result('partial', 'Confidential', 255)]);

        $result = $this->extractor->extract(new Publication(['pdf_file' => $path]), 'pdf_file');

        $this->assertSame(['status' => 'failed', 'text' => null], $result);
        Process::assertRan(static fn (PendingProcess $process): bool => $process->timeout === 15
            && in_array('memory_limit=128M', $process->command, true)
            && in_array('log_errors=0', $process->command, true)
            && in_array('allow_url_fopen=0', $process->command, true)
            && ! str_contains(implode(' ', $process->command), 'Confidential'));
    }

    private function pdf(string $text): string
    {
        $stream = "BT /F1 12 Tf 40 100 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 6\n0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        return $pdf.$xref."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    /** Synthetic Word 97 compound file with WordDocument and 1Table streams. */
    private function word97(string $text): string
    {
        $header = hex2bin('d0cf11e0a1b11ae1').str_repeat("\0", 16)
            .pack('v5', 62, 3, 0xFFFE, 9, 6).str_repeat("\0", 10)
            .pack('V9', 1, 1, 0, 4096, -2, 0, -2, 0, 0);
        $fat = pack('V*', -3, -2, ...[...range(3, 9), -2, ...range(11, 17), -2]);
        $entry = static function (string $name, int $start, int $size, int $child, int $left): string {
            $name = mb_convert_encoding($name."\0", 'UTF-16LE', 'UTF-8');

            return str_pad($name, 64, "\0").pack('vCCVVV', strlen($name), $child === 1 ? 5 : 2, 1, $left, -1, $child)
                .str_repeat("\0", 36).pack('VVV', $start, $size, 0);
        };
        $directory = $entry('Root Entry', -2, 0, 1, -1).$entry('WordDocument', 2, 4096, -1, 2).$entry('1Table', 10, 4096, -1, -1);

        $bytes = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $end = 1024 + strlen($bytes);
        $word = str_repeat("\0", 4096);
        $word = substr_replace($word, pack('vv', 0xA5EC, 0xC1), 0, 4);
        $word = substr_replace($word, pack('v', 0x0200), 10, 2);
        $word = substr_replace($word, pack('v', 93), 152, 2);
        foreach ([6 => [0, 20], 12 => [20, 12], 13 => [32, 12], 15 => [44, 4]] as $index => $location) {
            $word = substr_replace($word, pack('VV', ...$location), 154 + $index * 8, 8);
        }
        $word = substr_replace($word, $bytes, 1024, strlen($bytes));
        $word = substr_replace($word, pack('vvv', 4, 0xB01F, 12240), 1500, 6);
        foreach ([3, 4] as $sector) {
            $word = substr_replace($word, pack('VV', 1024, $end), $sector * 512, 8);
            $word[$sector * 512 + 511] = "\x01";
        }
        $table = pack('VVvVvV', 0, mb_strlen($text), 0, 1500, 0, 0).pack('V6', 1024, $end, 3, 1024, $end, 4);

        return str_pad($header, 512, "\xff").str_pad($fat, 512, "\xff").str_pad($directory, 512, "\0")
            .$word.str_pad($table, 4096, "\0");
    }
}

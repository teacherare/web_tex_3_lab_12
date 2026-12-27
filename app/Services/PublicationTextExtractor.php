<?php

namespace App\Services;

use App\Models\Publication;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use LengthException;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Link;
use PhpOffice\PhpWord\Element\ListItem;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Shared\OLERead;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;
use UnexpectedValueException;
use XMLReader;
use ZipArchive;

use function Illuminate\Support\php_binary;

class PublicationTextExtractor
{
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MAX_UNPACKED_BYTES = 32 * 1024 * 1024;

    private const MAX_TEXT_BYTES = 2 * 1024 * 1024;

    private const MAX_ENTRIES = 1024;

    private const TIMEOUT = 15;

    private const INVALID_TYPE = 2;

    private const INVALID_DOCUMENT = 3;

    private const LIMIT_EXCEEDED = 4;

    public function __construct(private readonly PublicationFileService $files) {}

    /** @return array{status: string, text: ?string} */
    public function extract(Publication $publication, string $field): array
    {
        if (! isset(PublicationFileService::DIRECTORIES[$field])) {
            return self::result('invalid_source');
        }

        $path = $publication->getAttributes()[$field] ?? null;
        if ($path === null || $path === '') {
            return self::result('missing');
        }

        try {
            if (! is_string($path) || ! $this->files->validPath($field, $path)) {
                return self::result('invalid_source');
            }

            $disk = Storage::disk('local');
            if (! $disk->fileExists($path)) {
                return self::result('missing');
            }

            $size = $disk->size($path);
            if ($size === 0) {
                return self::result('invalid_document');
            }
            if ($size > self::MAX_FILE_BYTES) {
                return self::result('limit_exceeded');
            }

            return $this->parsePrivately($disk, $path, $size);
        } catch (ProcessTimedOutException) {
            return self::result('timeout');
        } catch (Throwable) {
            return self::result('failed');
        }
    }

    /** @return array{status: string, text: ?string} */
    private function parsePrivately(FilesystemAdapter $disk, string $path, int $size): array
    {
        $workspace = 'publication-extraction/'.bin2hex(random_bytes(16));
        if (is_link($disk->path('publication-extraction')) || ! $disk->makeDirectory($workspace)) {
            return self::result('failed');
        }

        try {
            $stream = $disk->readStream($path);
            if (! is_resource($stream)) {
                return self::result('failed');
            }

            $process = Process::path(base_path())->timeout(self::TIMEOUT)->input($stream)->run([
                php_binary(), '-d', 'memory_limit=128M', '-d', 'allow_url_fopen=0',
                '-d', 'display_errors=0', '-d', 'log_errors=0',
                '-d', 'sys_temp_dir='.$disk->path($workspace),
                '-r', 'require "vendor/autoload.php"; App\Services\PublicationTextExtractor::runWorker();',
                strtolower(pathinfo($path, PATHINFO_EXTENSION)), (string) $size,
            ]);

            if ($process->successful()) {
                $text = $disk->get($workspace.'/text.txt');
                if ($text === null) {
                    return self::result('failed');
                }

                return $text === '' ? self::result('no_text') : self::result('ok', $text);
            }

            return match ($process->exitCode()) {
                self::INVALID_TYPE => self::result('invalid_type'),
                self::INVALID_DOCUMENT => self::result('invalid_document'),
                self::LIMIT_EXCEEDED => self::result('limit_exceeded'),
                default => self::result('failed'),
            };
        } finally {
            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }
            if (! $disk->deleteDirectory($workspace)) {
                throw new RuntimeException('Could not clean the private extraction directory.');
            }
        }
    }

    /** @return array{status: string, text: ?string} */
    private static function result(string $status, ?string $text = null): array
    {
        return ['status' => $status, 'text' => $text];
    }

    /** @internal Only the isolated CLI process receives document bytes on standard input. */
    public static function runWorker(): void
    {
        $workspace = str_replace('\\', '/', sys_get_temp_dir());
        if (PHP_SAPI !== 'cli' || ! preg_match('~/publication-extraction/[a-f0-9]{32}\\z~', $workspace)) {
            throw new UnexpectedValueException;
        }

        $directories = [dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'vendor', $workspace];
        if (ini_set('open_basedir', implode(PATH_SEPARATOR, $directories)) === false) {
            exit(1);
        }

        $format = $_SERVER['argv'][1] ?? '';
        if (! in_array($format, ['pdf', 'doc', 'docx'], true)) {
            exit(self::INVALID_TYPE);
        }

        ob_start(static fn (string $buffer): string => '');
        libxml_use_internal_errors(true);
        libxml_set_external_entity_loader(static fn () => null);
        try {
            $file = $workspace.'/input.'.$format;
            $output = fopen($file, 'xb');
            $size = stream_copy_to_stream(STDIN, $output, self::MAX_FILE_BYTES + 1);
            fclose($output);
            if ($size !== (int) $_SERVER['argv'][2] || $size > self::MAX_FILE_BYTES) {
                exit(self::LIMIT_EXCEEDED);
            }

            $signature = file_get_contents($file, false, null, 0, 8);
            $expected = match ($format) {
                'pdf' => '%PDF-',
                'doc' => OLERead::IDENTIFIER_OLE,
                'docx' => "PK\x03\x04",
            };
            if (! str_starts_with($signature, $expected)) {
                exit(self::INVALID_TYPE);
            }

            $text = $format === 'pdf' ? self::pdfText($file) : self::wordText($file, $format);
            $text = self::normalize($text);
        } catch (LengthException) {
            exit(self::LIMIT_EXCEEDED);
        } catch (Throwable) {
            exit(self::INVALID_DOCUMENT);
        } finally {
            ob_end_clean();
        }

        if (file_put_contents($workspace.'/text.txt', $text) !== strlen($text)) {
            exit(1);
        }
    }

    private static function pdfText(string $file): string
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::MAX_UNPACKED_BYTES);
        $config->setMaxNestingDepth(64);

        $document = (new Parser([], $config))->parseFile($file);
        $text = '';
        foreach ($document->getPages() as $page) {
            $text .= $page->getText()."\n\n";
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                throw new LengthException;
            }
        }

        return $text;
    }

    private static function wordText(string $file, string $format): string
    {
        if ($format === 'docx') {
            self::checkArchive($file);
        } else {
            if (filesize($file) < 1536 || filesize($file) % 512 !== 0) {
                throw new UnexpectedValueException;
            }
            $ole = new OLERead;
            $ole->read($file);
            if ($ole->wrkdocument === null || $ole->wrk1Table === null
                || ! str_starts_with($ole->getStream($ole->wrkdocument), "\xec\xa5")) {
                throw new UnexpectedValueException;
            }
            unset($ole);
        }

        $reader = IOFactory::createReader($format === 'docx' ? 'Word2007' : 'MsDoc');
        $reader->setImageLoading(false);
        $document = $reader->load($file);
        $text = '';
        foreach ($document->getSections() as $section) {
            $text .= self::elementText($section)."\n\n";
        }

        return $format === 'doc' ? str_replace("\x07", ' | ', $text) : $text;
    }

    private static function checkArchive(string $file): void
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new UnexpectedValueException;
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new LengthException;
            }

            $total = 0;
            $required = ['[Content_Types].xml', '_rels/.rels', 'word/document.xml'];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (! $entry || $entry['encryption_method'] !== ZipArchive::EM_NONE) {
                    throw new UnexpectedValueException;
                }

                $total += $entry['size'];
                if ($total > self::MAX_UNPACKED_BYTES) {
                    throw new LengthException;
                }

                $name = $entry['name'];
                if (! preg_match('~\.(?:xml|rels)$~i', $name)) {
                    continue;
                }

                $xml = $zip->getFromIndex($i, $entry['size'] + 1);
                if ($xml === false || strlen($xml) !== $entry['size'] || crc32($xml) !== $entry['crc']
                    || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false
                    || stripos($xml, '<!ENTITY') !== false) {
                    throw new UnexpectedValueException;
                }

                if (in_array($name, $required, true)) {
                    self::checkXml($xml, $name);
                    $required = array_diff($required, [$name]);
                }
            }

            if ($required !== []) {
                throw new UnexpectedValueException;
            }
        } finally {
            $zip->close();
        }
    }

    private static function checkXml(string $xml, string $name): void
    {
        libxml_clear_errors();
        $reader = XMLReader::XML($xml, null, LIBXML_NONET);
        $found = false;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $found = $found || match ($name) {
                'word/document.xml' => $reader->localName === 'body'
                    && $reader->namespaceURI === 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
                '_rels/.rels' => ltrim((string) $reader->getAttribute('Target'), '/') === 'word/document.xml'
                    && str_ends_with((string) $reader->getAttribute('Type'), '/officeDocument'),
                '[Content_Types].xml' => $reader->getAttribute('PartName') === '/word/document.xml'
                    && $reader->getAttribute('ContentType') === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
            };
        }
        $reader->close();

        if (! $found || libxml_get_last_error() !== false) {
            throw new UnexpectedValueException;
        }
    }

    private static function elementText(AbstractElement $element): string
    {
        if ($element instanceof Table) {
            $rows = [];
            foreach ($element->getRows() as $row) {
                $rows[] = implode(' | ', array_map(self::elementText(...), $row->getCells()));
            }

            return implode("\n", $rows);
        }

        if ($element instanceof AbstractContainer) {
            $separator = $element instanceof TextRun ? '' : "\n";

            return implode($separator, array_map(self::elementText(...), $element->getElements()));
        }

        if ($element instanceof TextBreak) {
            return "\n";
        }

        if ($element instanceof Text || $element instanceof ListItem || $element instanceof Title || $element instanceof Link) {
            $text = $element->getText();

            return $text instanceof TextRun ? self::elementText($text) : (string) $text;
        }

        return '';
    }

    private static function normalize(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            throw new LengthException;
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new UnexpectedValueException;
        }

        $text = preg_replace(
            ['~\R~u', '~(?![\n\t])[\p{Cc}\p{Cf}]~u', '~\h+~u', '~ *\n *~u', '~\n{3,}~u'],
            ["\n", '', ' ', "\n", "\n\n"],
            $text,
        );

        return trim($text);
    }
}

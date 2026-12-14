<?php

namespace APP\plugins\generic\vestnikTags\classes;

use ZipArchive;
use DOMDocument;
use DOMXPath;

class ArticleTextExtractor
{
    private const MAX_FILE_SIZE = 50 * 1024 * 1024;
    private const MAX_XML_SIZE = 10 * 1024 * 1024;
    private const MAX_TEXT_SIZE = 500000;
    private const MAX_ARCHIVE_ENTRIES = 1000;
    private const MAX_TEX_FILES = 100;

    // Определяет формат файла и извлекает текст.
    public function extract(string $path): string
    {
        if (!is_file($path) ||
            !is_readable($path) ||
            filesize($path) > self::MAX_FILE_SIZE) {
            return '';
        }

        $extension = strtolower(
            pathinfo($path, PATHINFO_EXTENSION)
        );

        $text = match ($extension) {
            'docx' => $this->extractDocx($path),
            'tex' => $this->extractTex($path),
            'zip' => $this->extractLatexZip($path),
            default => '',
        };

        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }

        return trim(
            mb_strcut($text, 0, self::MAX_TEXT_SIZE, 'UTF-8')
        );
    }

    // Извлекает текст из документа Word.
    private function extractDocx(string $path): string
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            return '';
        }

        try {
            $stat = $zip->statName('word/document.xml');

            if (!$stat || $stat['size'] > self::MAX_XML_SIZE) {
                return '';
            }

            $xml = $zip->getFromName('word/document.xml');

            if ($xml === false) {
                return '';
            }
        } finally {
            $zip->close();
        }

        // Не разрешаем XML с объявлениями DTD.
        if (stripos($xml, '<!DOCTYPE') !== false) {
            return '';
        }

        $document = new DOMDocument();

        if (!@$document->loadXML($xml, LIBXML_NONET)) {
            return '';
        }

        $xpath = new DOMXPath($document);

        $xpath->registerNamespace(
            'w',
            'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
        );

        $paragraphs = $xpath->query('//w:body//w:p');

        $text = [];

        foreach ($paragraphs as $paragraph) {
            $parts = [];

            foreach ($xpath->query('.//w:t', $paragraph) as $node) {
                $parts[] = $node->textContent;
            }

            $line = trim(implode('', $parts));

            // Не анализируем список литературы.
            if (preg_match(
                '/^(список литературы|литература|библиография|references|bibliography)\s*[:.]?$/iu',
                $line
            )) {
                break;
            }

            if ($line !== '') {
                $text[] = $line;
            }
        }

        return implode("\n", $text);
    }

    // Извлекает текст из отдельного LaTeX-файла.
    private function extractTex(string $path): string
    {
        $text = file_get_contents(
            $path,
            false,
            null,
            0,
            self::MAX_TEXT_SIZE
        );

        if ($text === false ||
            !mb_check_encoding($text, 'UTF-8')) {
            return '';
        }

        return $this->cleanLatex($text);
    }

    // Читает TEX-файлы из ZIP без распаковки на диск.
    private function extractLatexZip(string $path): string
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            return '';
        }

        try {
            if ($zip->numFiles > self::MAX_ARCHIVE_ENTRIES) {
                return '';
            }

            $texts = [];
            $totalSize = 0;
            $count = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);

                if (!$stat) {
                    continue;
                }

                $name = $stat['name'];

                if (str_starts_with($name, '__MACOSX/') ||
                    strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'tex') {
                    continue;
                }

                if ($count >= self::MAX_TEX_FILES) {
                    break;
                }

                if ($totalSize + $stat['size'] > self::MAX_TEXT_SIZE) {
                    continue;
                }

                $text = $zip->getFromIndex($i);

                if ($text === false ||
                    !mb_check_encoding($text, 'UTF-8')) {
                    continue;
                }

                $totalSize += strlen($text);
                $count++;

                $texts[] = $this->cleanLatex($text);
            }

            return implode(
                "\n",
                array_unique($texts)
            );
        } finally {
            $zip->close();
        }
    }

    // Удаляет служебные конструкции LaTeX.
    private function cleanLatex(string $text): string
    {
        // Комментарии.
        $text = preg_replace(
            '~(?<!\\\\)%[^\r\n]*~u',
            '',
            $text
        );

        // Преамбула документа.
        $text = preg_replace(
            '~\A.*?\\\\begin\s*\{document\}~su',
            '',
            $text
        );

        // Содержимое после окончания документа.
        $text = preg_replace(
            '~\\\\end\s*\{document\}.*$~su',
            '',
            $text
        );

        // Список литературы.
        $text = preg_replace(
            '~\\\\begin\s*\{thebibliography\}.*?\\\\end\s*\{thebibliography\}~su',
            ' ',
            $text
        );

        // Математические выражения.
        $text = preg_replace(
            '~\$\$.*?\$\$|\$[^$\r\n]*\$~su',
            ' ',
            $text
        );

        $text = preg_replace(
            '~\\\\\[.*?\\\\\]|\\\\\(.*?\\\\\)~su',
            ' ',
            $text
        );

        // Ссылки, метки, изображения и подключаемые файлы.
        $text = preg_replace(
            '~\\\\(?:cite\w*|ref|eqref|label|includegraphics|bibliography|bibliographystyle|addbibresource|input|include)\s*(?:\[[^\]]*\]\s*)*\{[^{}]*\}~u',
            ' ',
            $text
        );

        // Названия окружений.
        $text = preg_replace(
            '~\\\\(?:begin|end)\s*\{[^{}]*\}~u',
            ' ',
            $text
        );

        // Остальные команды, сохраняя их текстовые аргументы.
        $text = preg_replace(
            '~\\\\[a-zA-Z]+\*?(?:\[[^\]]*\])?~u',
            ' ',
            $text
        );

        $text = str_replace(
            ['{', '}', '\\', '~', '&'],
            ' ',
            $text
        );

        return trim($text);
    }
}
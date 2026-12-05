<?php

namespace APP\plugins\generic\vestnikTags\classes;

use Wamania\Snowball\StemmerFactory;

require_once __DIR__ . '/../vendor/autoload.php';

class TagNormalizer
{
    // Нормализует текст перед сопоставлением.
    public static function clean(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = preg_replace('/<[^>]*>/u', ' ', $s);
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = str_replace(['ё', 'é'], ['е', 'e'], $s);
        $s = preg_replace('/[«»"\']/u', '', $s);

        return trim(preg_replace('/[\s\-_–—]+/u', ' ', $s));
    }

    // Приводит русские слова к общей основе.
    public static function stemText(string $text): string
    {
        static $stemmer = null;

        $stemmer ??= StemmerFactory::create('ru');

        return preg_replace_callback(
            '/[\p{L}\p{N}]+/u',
            function ($match) use ($stemmer) {
                $word = $match[0];

                if (preg_match('/^[а-яё]+$/u', $word)) {
                    return $stemmer->stem($word);
                }

                return $word;
            },
            $text
        );
    }
}
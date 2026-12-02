<?php

namespace APP\plugins\generic\vestnikTags\classes;

class TagSuggester implements TagSuggesterInterface
{
    private array $tags;

    // Загружает справочник тегов.
    public function __construct(array $tags)
    {
        $this->tags = $tags;
    }

    /**
     * Ищет теги и их синонимы в названии, аннотации
     * и ключевых словах статьи, возвращает источники совпадений.

     * @return array Найденные теги и источники совпадений.
     */
    public function suggestTags(
        array $titles,
        array $abstracts,
        array $keywords
    ): array {
        $fields = [
            'title' => $titles,
            'abstract' => $abstracts,
            'keywords' => $keywords,
        ];

        $result = [];

        foreach ($this->tags as $tag) {
            $words = array_merge(
                array_values($tag['name']),
                $tag['synonyms'] ?? []
            );

            $sources = [];

            foreach ($fields as $field => $translations) {
                foreach ($translations as $locale => $value) {
                    $text = self::clean(
                        is_array($value)
                            ? implode(' ', $value)
                            : $value
                    );

                    foreach ($words as $word) {
                        $normalized = self::clean($word);

                        if ($normalized === '') {
                            continue;
                        }

                        if (self::contains($text, $normalized)) {
                            $sources[] = [
                                'field' => $field,
                                'locale' => $locale,
                                'matchedText' => $word,
                            ];
                        }
                    }
                }
            }

            if ($sources !== []) {
                $result[] = [
                    'id' => $tag['id'],
                    'name' => $tag['name'],
                    'sources' => array_values(
                        array_unique($sources, SORT_REGULAR)
                    ),
                ];
            }
        }

        return $result;
    }

    // Проверяет наличие целого слова или словосочетания в тексте.
    private static function contains(
        string $text,
        string $word
    ): bool {
        $pattern = '/(?<![\p{L}\p{N}])'
            . preg_quote($word, '/')
            . '(?![\p{L}\p{N}])/u';

        return preg_match($pattern, $text) === 1;
    }

    // Нормализует текст перед поиском совпадений.
    private static function clean(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = preg_replace('/<[^>]*>/u', ' ', $s);
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = str_replace(['ё', 'é'], ['е', 'e'], $s);
        $s = preg_replace('/[«»"\']/u', '', $s);

        return trim(preg_replace('/[\s\-_–—]+/u', ' ', $s));
    }
}
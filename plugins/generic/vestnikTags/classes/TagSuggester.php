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
     * и ключевых словах статьи с учётом словоформ.
     *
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

        // Подготавливаем тексты для поиска.
        $preparedFields = [];

        foreach ($fields as $field => $translations) {
            foreach ($translations as $locale => $value) {
                $text = TagNormalizer::clean(
                    is_array($value)
                        ? implode(' ', $value)
                        : $value
                );

                $preparedFields[$field][$locale] = [
                    'text' => $text,
                    'stemmed' => TagNormalizer::stemText($text),
                ];
            }
        }

        $result = [];

        foreach ($this->tags as $tag) {
            $words = array_merge(
                array_values($tag['name']),
                $tag['synonyms'] ?? []
            );

            $sources = [];

            foreach ($words as $word) {
                $normalized = TagNormalizer::clean($word);

                if ($normalized === '') {
                    continue;
                }

                // Определяем аббревиатуры до приведения к нижнему регистру.
                $isAbbreviation = preg_match(
                    '/^\p{Lu}{2,}$/u',
                    trim($word)
                ) === 1;
                
                $stemmedWord = TagNormalizer::stemText($normalized);

                foreach ($preparedFields as $field => $translations) {
                    foreach ($translations as $locale => $value) {

                        // Проверяем точное совпадение.
                        $exactMatch = self::contains(
                            $value['text'],
                            $normalized
                        );

                        // Проверяем совпадение по основам слов.
                        $stemMatch = !$isAbbreviation
                            && $stemmedWord !== ''
                            && self::contains(
                                $value['stemmed'],
                                $stemmedWord
                            );

                        if ($exactMatch || $stemMatch) {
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
}
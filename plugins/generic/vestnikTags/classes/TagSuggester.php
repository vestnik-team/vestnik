<?php

namespace APP\plugins\generic\vestnikTags\classes;

class TagSuggester implements TagSuggesterInterface
{
    private array $tags;

    private const FIELD_WEIGHTS = [
        'title' => 5,
        'abstract' => 3,
        'keywords' => 4,
        'fullText' => 3,
    ];

    private const MIN_SCORE = 3;
    private const MAX_TAGS = 10;

    // Загружает справочник тегов.
    public function __construct(array $tags)
    {
        $this->tags = $tags;
    }

    /**
     * Ищет теги и их синонимы в названии, аннотации,
     * ключевых словах и полном тексте статьи.
     *
     * @return array Найденные теги, баллы и источники совпадений.
     */
    public function suggestTags(
        array $titles,
        array $abstracts,
        array $keywords,
        array $articleTexts = []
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

        // Подготавливаем полный текст статьи.
        $preparedTexts = [];

        foreach ($articleTexts as $value) {
            $text = TagNormalizer::clean($value);

            $preparedTexts[] = [
                'text' => $text,
                'stemmed' => TagNormalizer::stemText($text),
            ];
        }

        $result = [];

        foreach ($this->tags as $tag) {
            $words = array_merge(
                array_values($tag['name']),
                $tag['synonyms'] ?? []
            );

            $sources = [];
            $matchedFields = [];
            $textMatches = [];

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

                            $matchedFields[$field] = true;
                        }
                    }
                }

                // Ищем упоминания в полном тексте статьи.
                foreach ($preparedTexts as $index => $value) {
                    $matches = self::findMatches(
                        $value['text'],
                        $normalized
                    );

                    if (!$isAbbreviation && $stemmedWord !== '') {
                        $matches = array_merge(
                            $matches,
                            self::findMatches(
                                $value['stemmed'],
                                $stemmedWord
                            )
                        );
                    }

                    foreach ($matches as $position) {
                        $textMatches[$index][] = $position;
                    }
                }
            }

            // Подсчитываем уникальные упоминания в тексте.
            $frequency = 0;

            foreach ($textMatches as $matches) {
                $frequency += self::countUniqueMatches($matches);
            }

            $scores = self::calculateScores($matchedFields, $frequency);

            if ($frequency > 0) {
                $sources[] = [
                    'field' => 'fullText',
                    'locale' => '',
                    'matchedText' => $frequency . ' упоминаний',
                    'count' => $frequency,
                ];
            }

            if ($scores['score'] >= self::MIN_SCORE) {
                $result[] = [
                    'id' => $tag['id'],
                    'name' => $tag['name'],
                    ...$scores,
                    'frequency' => $frequency,
                    'sources' => array_values(
                        array_unique($sources, SORT_REGULAR)
                    ),
                ];
            }
        }

        // Сортируем теги по значимости.
        usort($result, [self::class, 'compareScores']);

        return array_slice($result, 0, self::MAX_TAGS);
    }

    public static function compareScores(array $a, array $b): int
    {
        return ($b['score'] <=> $a['score'])
            ?: ($b['fieldScores']['title'] <=> $a['fieldScores']['title'])
            ?: ($b['fieldScores']['keywords'] <=> $a['fieldScores']['keywords'])
            ?: ($b['fieldScores']['abstract'] <=> $a['fieldScores']['abstract'])
            ?: strcmp($a['id'], $b['id']);
    }

    // Оценки по шкале 0–5 и взвешенная релевантность.
    // $matchedFields также принимает ненулевые fieldScores старых предложений.
    public static function calculateScores(array $matchedFields, int $frequency): array
    {
        $fieldRatings = [
            'title' => empty($matchedFields['title']) ? 0 : 5,
            'keywords' => empty($matchedFields['keywords']) ? 0 : 5,
            'abstract' => empty($matchedFields['abstract']) ? 0 : 5,
            'fullText' => match (true) {
                $frequency >= 6 => 5,
                $frequency >= 4 => 4,
                default => max(0, $frequency),
            },
        ];

        $weightedSum = 0;
        $fieldScores = [];
        foreach (self::FIELD_WEIGHTS as $field => $weight) {
            $weighted = $weight * $fieldRatings[$field];
            $weightedSum += $weighted;
            $fieldScores[$field] = $weighted / 5;
        }

        return [
            'score' => $weightedSum / 5,
            'fieldScores' => $fieldScores,
            'fieldRatings' => $fieldRatings,
            'relevancePercent' => (int) round(
                100 * $weightedSum / (5 * array_sum(self::FIELD_WEIGHTS))
            ),
        ];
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

    // Находит позиции совпадений по номерам слов.
    private static function findMatches(
        string $text,
        string $word
    ): array {
        $pattern = '/(?<![\p{L}\p{N}])'
            . preg_quote($word, '/')
            . '(?![\p{L}\p{N}])/u';

        preg_match_all(
            $pattern,
            $text,
            $matches,
            PREG_OFFSET_CAPTURE
        );

        $positions = [];

        foreach ($matches[0] as [$matched, $offset]) {
            $start = preg_match_all(
                '/[\p{L}\p{N}]+/u',
                substr($text, 0, $offset)
            );

            $length = preg_match_all(
                '/[\p{L}\p{N}]+/u',
                $matched
            );

            $positions[] = [
                $start,
                $start + $length - 1,
            ];
        }

        return $positions;
    }

    // Не учитывает одно упоминание несколько раз
    // при совпадении названия, синонима и основы слова.
    private static function countUniqueMatches(array $matches): int
    {
        usort($matches, fn($a, $b) => $a[0] <=> $b[0]);

        $count = 0;
        $lastEnd = -1;

        foreach ($matches as [$start, $end]) {
            if ($start > $lastEnd) {
                $count++;
            }

            $lastEnd = max($lastEnd, $end);
        }

        return $count;
    }
}
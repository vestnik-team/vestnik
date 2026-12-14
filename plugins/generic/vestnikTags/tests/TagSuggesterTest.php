<?php

use APP\plugins\generic\vestnikTags\classes\TagSuggester;
use PHPUnit\Framework\TestCase;

class TagSuggesterTest extends TestCase
{
    // Загружает существующий справочник тегов.
    private function createSuggester(): TagSuggester
    {
        $tags = json_decode(
            file_get_contents(__DIR__ . '/../data/tags.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return new TagSuggester($tags);
    }

    // Статья 1. Проверяем поиск тегов на русском языке.
    public function testRussianArticle(): void
    {
        $suggester = $this->createSuggester();

        $result = $suggester->suggestTags(
            ['ru' => 'Машинного обучения'],
            ['ru' => 'В работе используются нейронные сети.'],
            ['ru' => ['компьютерное зрение']]
        );

        $expected = [
            'machine_learning',
            'neural_networks',
            'computer_vision',
        ];

        self::assertEqualsCanonicalizing(
            $expected,
            array_column($result, 'id')
        );
    }

    // Статья 2. Проверяем поиск тегов на английском языке.
    public function testEnglishArticle(): void
    {
        $suggester = $this->createSuggester();

        $result = $suggester->suggestTags(
            ['en' => 'Deep learning methods'],
            ['en' => 'The proposed approach uses neural networks.'],
            ['en' => ['Computer vision']]
        );

        $expected = [
            'deep_learning',
            'neural_networks',
            'computer_vision',
        ];

        self::assertEqualsCanonicalizing(
            $expected,
            array_column($result, 'id')
        );
    }

    // Статья 3. Проверяем распознавание синонимов,
    // сокращений и независимость поиска от регистра.
    public function testArticleWithSynonyms(): void
    {
        $suggester = $this->createSuggester();

        $result = $suggester->suggestTags(
            ['en' => 'Application of ml'],
            ['en' => 'The study uses CNN and LSTM.'],
            ['en' => ['LLM']]
        );

        $expected = [
            'machine_learning',
            'neural_networks',
            'large_language_models',
        ];

        self::assertEqualsCanonicalizing(
            $expected,
            array_column($result, 'id')
        );
    }

    // Статья 4. Проверяем поиск на двух языках,
    // отсутствие дубликатов и сохранение источников совпадений.
    public function testMultilingualArticle(): void
    {
        $suggester = $this->createSuggester();

        $result = $suggester->suggestTags(
            [
                'ru' => 'Машинное обучение',
                'en' => 'Machine learning',
            ],
            [
                'ru' => 'Рассматривается машинное обучение.',
                'en' => 'The study uses machine learning.',
            ],
            [
                'ru' => ['машинное обучение'],
                'en' => ['ML', 'ML'],
            ]
        );

        // Несмотря на множество совпадений, тег должен быть один.
        self::assertSame(
            ['machine_learning'],
            array_column($result, 'id')
        );

        // Проверяем все поля, в которых найден тег.
        self::assertEqualsCanonicalizing(
            ['title', 'abstract', 'keywords'],
            array_values(array_unique(array_column(
                $result[0]['sources'],
                'field'
            )))
        );

        // Проверяем наличие источников на обоих языках.
        self::assertEqualsCanonicalizing(
            ['ru', 'en'],
            array_values(array_unique(array_column(
                $result[0]['sources'],
                'locale'
            )))
        );
    }

    // Проверяем все границы шкалы полного текста и округление процентов.
    public function testFullTextRatings(): void
    {
        foreach ([0, 1, 2, 3, 4, 4, 5, 5] as $frequency => $rating) {
            $result = TagSuggester::calculateScores([], $frequency);
            self::assertSame($rating, $result['fieldRatings']['fullText']);
            self::assertSame($rating * 4, $result['relevancePercent']);
        }
    }

    public function testWeightedScores(): void
    {
        $title = TagSuggester::calculateScores(['title' => true], 0);
        $text = TagSuggester::calculateScores([], 6);
        self::assertSame(33, $title['relevancePercent']);
        self::assertSame(20, $text['relevancePercent']);
        self::assertGreaterThan($text['score'], $title['score']);

        // Старые fieldScores тоже подходят для пересчёта.
        $combined = TagSuggester::calculateScores(
            ['title' => 0, 'keywords' => 4, 'abstract' => 3, 'fullText' => 0],
            1
        );
        self::assertSame([
            'title' => 0, 'keywords' => 5, 'abstract' => 5, 'fullText' => 1,
        ], $combined['fieldRatings']);
        self::assertSame(51, $combined['relevancePercent']);

        $max = TagSuggester::calculateScores([
            'title' => true, 'abstract' => true, 'keywords' => true,
        ], 6);
        self::assertSame(100, $max['relevancePercent']);
    }

    // Синонимы и варианты совпадения не увеличивают оценку метаданных.
    public function testRatingsWithSynonymsAndFullText(): void
    {
        $result = $this->createSuggester()->suggestTags(
            ['ru' => 'Машинное обучение', 'en' => 'ML machine learning'],
            [],
            [],
            ['ML. Machine learning.']
        );
        $tag = array_column($result, null, 'id')['machine_learning'];
        self::assertSame(2, $tag['frequency']);
        self::assertSame([
            'title' => 5, 'keywords' => 0, 'abstract' => 0, 'fullText' => 2,
        ], $tag['fieldRatings']);
        self::assertSame(41, $tag['relevancePercent']);
    }

    public function testMinimumScoreForFullTextOnly(): void
    {
        $suggester = $this->createSuggester();
        $result = $suggester->suggestTags([], [], [], [str_repeat('ML. ', 5)]);
        self::assertNotContains('machine_learning', array_column($result, 'id'));

        $result = $suggester->suggestTags([], [], [], [str_repeat('ML. ', 6)]);
        $tag = array_column($result, null, 'id')['machine_learning'];
        self::assertSame(20, $tag['relevancePercent']);
    }

    // Статья 5. Проверяем отсутствие совпадений со справочником.
    public function testArticleWithoutMatches(): void
    {
        $suggester = $this->createSuggester();

        $result = $suggester->suggestTags(
            ['ru' => 'История древнерусской живописи'],
            ['ru' => 'Исследуются произведения художников.'],
            ['ru' => ['живопись', 'искусство']]
        );

        // Если подходящих тегов нет, возвращается пустой массив.
        self::assertSame([], $result);
    }
}
<?php

namespace APP\plugins\generic\vestnikTags\classes;

use Illuminate\Support\Facades\DB;

class TagStorage implements TagStorageInterface
{
    private const TABLE = 'vestnik_article_tags';

    // Сохраняет результат работы TagSuggester.
    public function saveSuggestedTags(int $submissionId, array $tags): void
    {
        DB::table(self::TABLE)->upsert(
            [
                [
                    'submission_id' => $submissionId,
                    'suggested_tags' => json_encode(
                        array_values($tags),
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    ),
                    'suggested_at' => date('Y-m-d H:i:s'),
                ],
            ],
            ['submission_id'],
            ['suggested_tags', 'suggested_at']
        );
    }

    // Сохраняет выбранные человеком теги.
    public function saveConfirmedTags(int $submissionId, array $tagIds, int $userId): void
    {
        DB::table(self::TABLE)->upsert(
            [
                [
                    'submission_id' => $submissionId,
                    'suggested_tags' => '[]',
                    'confirmed_tags' => json_encode(
                        array_values(array_unique($tagIds)),
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    ),
                    'confirmed_at' => date('Y-m-d H:i:s'),
                    'confirmed_by' => $userId,
                ],
            ],
            ['submission_id'],
            ['confirmed_tags', 'confirmed_at', 'confirmed_by']
        );
    }

    // Получает предложенные системой теги.
    public function getSuggestedTags(int $submissionId): array
    {
        $value = DB::table(self::TABLE)
            ->where('submission_id', $submissionId)
            ->value('suggested_tags');

        return $value === null
            ? []
            : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    // Получает подтверждённые человеком теги.
    public function getConfirmedTags(int $submissionId): ?array
    {
        $value = DB::table(self::TABLE)
            ->where('submission_id', $submissionId)
            ->value('confirmed_tags');

        return $value === null
            ? null
            : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    // Определяет актуальный набор тегов для подбора.
    public function getEffectiveTags(int $submissionId): array
    {
        $confirmed = $this->getConfirmedTags($submissionId);

        if ($confirmed !== null) {
            return $confirmed;
        }

        return array_column($this->getSuggestedTags($submissionId), 'id');
    }
}

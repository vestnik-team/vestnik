<?php

namespace APP\plugins\generic\vestnikTags\classes;

interface TagStorageInterface
{
    // Сохраняет предложенные системой теги вместе с источниками.
    public function saveSuggestedTags(int $submissionId, array $tags): void;

    // Сохраняет подтверждённые человеком идентификаторы тегов.
    public function saveConfirmedTags(int $submissionId, array $tagIds, int $userId): void;

    // Возвращает предложенные системой теги.
    public function getSuggestedTags(int $submissionId): array;

    // Возвращает подтверждённые теги или null до подтверждения.
    public function getConfirmedTags(int $submissionId): ?array;

    // Возвращает идентификаторы актуальных тегов для подбора.
    public function getEffectiveTags(int $submissionId): array;
}

<?php

namespace APP\plugins\generic\vestnikTags\classes;

interface TagSuggesterInterface
{
    public function suggestTags(
        array $titles,
        array $abstracts,
        array $keywords,
        array $articleTexts = []
    ): array;
}
<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\publication\Publication;

class ArticleMetadata
{
    public static function fromPublication(Publication $publication, string $locale): array
    {
        $locale = $publication->getData('locale') ?: $locale;
        $language = str_replace('_', '-', $locale);
        $metadata = [
            'title' => self::plainText($publication->getData('title', $locale)),
            'abstract' => self::plainText($publication->getData('abstract', $locale), 16000, true),
        ];
        if (strlen($language) <= 35 && preg_match('/^[a-z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/D', $language)) {
            $metadata['language'] = $language;
        }

        $authors = [];
        foreach ($publication->getData('authors') ?? [] as $author) {
            $givenName = self::plainText($author->getLocalizedData('givenName', $locale));
            $familyName = self::plainText($author->getLocalizedData('familyName', $locale));
            if ($givenName === '' || $familyName === '') {
                continue;
            }
            $authors[] = array_filter([
                'given_names' => $givenName,
                'surname' => $familyName,
                'affiliation' => self::plainText($author->getLocalizedAffiliationNamesAsString($locale)),
            ], static fn (string $value): bool => $value !== '');
            if (count($authors) === 100) {
                break;
            }
        }

        $keywords = array_map(
            static fn ($value): string => self::plainText(is_array($value) ? ($value['name'] ?? null) : $value),
            (array) $publication->getData('keywords', $locale),
        );
        $metadata['authors'] = $authors;
        $metadata['keywords'] = array_slice(array_values(array_unique(array_filter(
            $keywords,
            static fn (string $value): bool => $value !== '',
        ))), 0, 50);
        return array_filter($metadata, static fn ($value): bool => $value !== '' && $value !== []);
    }

    private static function plainText(?string $value, int $limit = 500, bool $preserveParagraphs = false): string
    {
        $value = trim($value ?? '');
        if ($preserveParagraphs) {
            $value = preg_replace('~</(?:p|div|li|h[1-6])\s*>|<br\s*/?>~i', "\n\n", $value);
        }
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace($preserveParagraphs ? '/[^\S\n]+/u' : '/\s+/u', ' ', $text);
        return rtrim(mb_substr(trim($text), 0, $limit));
    }
}

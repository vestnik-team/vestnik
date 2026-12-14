<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\facades\Repo;
use APP\publication\Publication;
use APP\submission\Submission;
use DomainException;

class IssueLayout
{
    public static function details(Submission $submission, Publication $publication): array
    {
        $issueId = (int) $publication->getData('issueId');
        $issue = $issueId ? Repo::issue()->get($issueId, $submission->getData('contextId')) : null;
        if (!$issue) {
            throw new DomainException('issueRequired');
        }

        $year = self::number($issue->getData('year'));
        $volume = self::number($issue->getData('volume'));
        $number = self::number($issue->getData('number'));
        if ($year < 1900 || $year > 9999 || !$volume || !$number) {
            throw new DomainException('issueNumbers');
        }

        $pages = trim((string) $publication->getData('pages'));
        if (!preg_match('/^([0-9]+)(?:\s*[-–—]\s*([0-9]+))?$/uD', $pages, $matches)) {
            throw new DomainException('issuePages');
        }
        $firstPage = self::number($matches[1]);
        $lastPage = isset($matches[2]) ? self::number($matches[2]) : null;
        if (!$firstPage || ($lastPage !== null && $lastPage < $firstPage)) {
            throw new DomainException('issuePages');
        }

        $details = ['year' => $year, 'volume' => $volume, 'issue' => $number, 'first_page' => $firstPage];
        if ($lastPage !== null) {
            $details['last_page'] = $lastPage;
        }
        $doi = trim((string) $publication->getDoi());
        if ($doi !== '') {
            if (strlen($doi) > 200 || !preg_match('~^10\.[0-9]{4,}/[A-Za-z0-9._;/():+\-]+$~D', $doi)) {
                throw new DomainException('issueDoi');
            }
            $details['doi'] = $doi;
        }
        return $details;
    }

    private static function number(mixed $value): int
    {
        $value = trim((string) $value);
        if (!ctype_digit($value)) {
            return 0;
        }
        return filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    }
}

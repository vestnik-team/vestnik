<?php

namespace APP\plugins\generic\vestnikTags\classes;

use APP\facades\Repo;
use Illuminate\Support\Facades\DB;
use PKP\security\Role;

class ReviewerSuggester
{
    private TagMatcher $matcher;

    public function __construct(array $tags)
    {
        $this->matcher = new TagMatcher($tags);
    }

    // Подбирает до 10 рецензентов по тегам статьи.
    public function suggestReviewers(
        int $contextId,
        int $submissionId,
        array $articleTags,
        bool $board = false
    ): array {
        $excludedIds = $this->getExcludedIds($contextId, $submissionId, $board);
        $load = $board ? $this->getBoardLoad($contextId) : $this->getReviewerLoad();

        $reviewers = Repo::user()->getCollector()
            ->filterByContextIds([$contextId])
            ->filterByRoleIds([$board ? Role::ROLE_ID_SUB_EDITOR : Role::ROLE_ID_REVIEWER])
            ->getMany();

        $boardIds = $board ? BoardPool::memberIds($contextId) : [];
        $people = [];
        $affiliations = [];

        foreach ($reviewers as $user) {
            $id = (int) $user->getId();

            if (
                in_array($id, $excludedIds, true) ||
                ($board && !in_array($id, $boardIds, true)) ||
                $user->getData('disabled')
            ) {
                continue;
            }

            $people[] = [
                'userId' => $id,
                'name' => $user->getFullName(),
                'tags' => Repo::userInterest()->getInterestsForUser($user),
                'currentReviews' => (int) ($load[$id] ?? 0),
            ];

            $affiliations[$id] = $user->getLocalizedData('affiliation') ?? '';
        }

        $result = $this->matcher->matchTags($articleTags, $people);

        // Оставляем только кандидатов с совпавшими тегами.
        $result = array_values(array_filter(
            $result,
            fn($person) => $person['score'] > 0
        ));

        $result = array_slice($result, 0, 10);

        foreach ($result as &$person) {
            $person['affiliation'] = $affiliations[$person['userId']];
        }
        unset($person);

        return $result;
    }

    private function getBoardLoad(int $contextId): array
    {
        return BoardPool::assignments($contextId)
            ->join('submissions as s', 's.submission_id', '=', 'stage_assignments.submission_id')
            ->where('s.context_id', $contextId)
            ->where('s.status', 1)
            ->selectRaw('stage_assignments.user_id, COUNT(DISTINCT s.submission_id) AS total')
            ->groupBy('stage_assignments.user_id')
            ->pluck('total', 'stage_assignments.user_id')->all();
    }

    // Получает текущую загрузку каждого рецензента.
    private function getReviewerLoad(): array
    {
        return DB::table('review_assignments')
            ->where('declined', 0)
            ->where('cancelled', 0)
            ->whereNull('date_completed')
            ->where(function ($query) {
                $query->whereNotNull('date_notified')
                    ->orWhereNotNull('date_confirmed');
            })
            ->selectRaw('reviewer_id, COUNT(*) AS total')
            ->groupBy('reviewer_id')
            ->pluck('total', 'reviewer_id')
            ->all();
    }

    // Получает ID авторов и уже назначавшихся участников статьи.
    private function getExcludedIds(int $contextId, int $submissionId, bool $board): array
    {
        $reviewerIds = DB::table('review_assignments')
            ->where('submission_id', $submissionId)
            ->pluck('reviewer_id')
            ->all();

        $authorIds = DB::table('authors')
            ->join(
                'publications',
                'authors.publication_id',
                '=',
                'publications.publication_id'
            )
            ->join('users', 'authors.email', '=', 'users.email')
            ->where('publications.submission_id', $submissionId)
            ->pluck('users.user_id')
            ->all();

        $boardIds = $board ? BoardPool::assignments($contextId)
            ->where('stage_assignments.submission_id', $submissionId)
            ->pluck('stage_assignments.user_id')->all() : [];

        return array_values(array_unique(array_map(
            'intval',
            array_merge($reviewerIds, $authorIds, $boardIds)
        )));
    }
}
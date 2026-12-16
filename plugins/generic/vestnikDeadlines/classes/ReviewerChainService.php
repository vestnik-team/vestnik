<?php

namespace APP\plugins\generic\vestnikDeadlines\classes;

use APP\facades\Repo;
use APP\submission\Submission;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PKP\context\Context;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\log\SubmissionEmailLogEventType;
use PKP\mail\Mailable;
use PKP\mail\mailables\ReviewRemindAuto;
use PKP\mail\mailables\ReviewerUnassign;
use PKP\security\Validation;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\user\User;

class ReviewerChainService
{
    public const STAGE_NONE = 0;
    public const STAGE_FIRST = 1;
    public const STAGE_SECOND = 2;
    public const STAGE_WITHDRAWN = 3;

    public function __construct(
        private readonly DeadlineSettings $settings,
        private readonly Clock $clock
    ) {
    }

    public function processAssignment(Context $context, Submission $submission, ReviewAssignment $reviewAssignment): void
    {
        $reviewId = (int) $reviewAssignment->getId();
        $lock = Cache::lock("vestnik_deadlines_review_{$reviewId}", 60);

        if (!$lock->get()) {
            return;
        }

        try {
            $this->processAssignmentLocked($context, $submission, $reviewAssignment);
        } finally {
            $lock->release();
        }
    }

    private function processAssignmentLocked(Context $context, Submission $submission, ReviewAssignment $reviewAssignment): void
    {
        $reviewId = (int) $reviewAssignment->getId();
        $contextId = (int) $context->getId();
        $submissionId = (int) $submission->getId();

        $current = Repo::reviewAssignment()->get($reviewId, $submissionId);
        if (!$current) {
            $this->markStopped($reviewId, $submissionId, $contextId, 'assignment_deleted');
            return;
        }

        if ($this->shouldStopChain($current)) {
            $this->markStopped($reviewId, $submissionId, $contextId, 'responded_or_cancelled');
            return;
        }

        $anchorDateStr = $current->getDateNotified() ?: $current->getDateAssigned();
        if (!$anchorDateStr) {
            return;
        }

        $anchorDate = new DateTimeImmutable($anchorDateStr);
        $now = $this->clock->now();
        if ($now <= $anchorDate) {
            return;
        }

        $elapsedDays = (int) floor(($now->getTimestamp() - $anchorDate->getTimestamp()) / 86400);
        [$day1, $day2, $day3] = $this->settings->getThresholds($contextId);

        $state = $this->getOrCreateState($reviewId, $submissionId, $contextId);
        $lastStage = (int) $state->last_sent_stage;

        if ($lastStage >= self::STAGE_WITHDRAWN) {
            return;
        }

        $reviewer = Repo::user()->get($current->getReviewerId());
        if (!$reviewer) {
            return;
        }

        if ($elapsedDays >= $day3 && $lastStage < self::STAGE_WITHDRAWN) {
            if ($lastStage < self::STAGE_FIRST && $elapsedDays >= $day1) {
                $this->sendReminder($context, $submission, $current, $reviewer, 1);
                $this->updateStage($reviewId, self::STAGE_FIRST);
                $lastStage = self::STAGE_FIRST;
            }
            if ($lastStage < self::STAGE_SECOND && $elapsedDays >= $day2) {
                $this->sendReminder($context, $submission, $current, $reviewer, 2);
                $this->updateStage($reviewId, self::STAGE_SECOND);
            }
            $this->withdrawAssignmentAndNotify($context, $submission, $current, $reviewer);
            $this->updateStage($reviewId, self::STAGE_WITHDRAWN);
            return;
        }

        if ($elapsedDays >= $day2 && $lastStage < self::STAGE_SECOND) {
            if ($lastStage < self::STAGE_FIRST && $elapsedDays >= $day1) {
                $this->sendReminder($context, $submission, $current, $reviewer, 1);
                $this->updateStage($reviewId, self::STAGE_FIRST);
            }
            $this->sendReminder($context, $submission, $current, $reviewer, 2);
            $this->updateStage($reviewId, self::STAGE_SECOND);
            return;
        }

        if ($elapsedDays >= $day1 && $lastStage < self::STAGE_FIRST) {
            $this->sendReminder($context, $submission, $current, $reviewer, 1);
            $this->updateStage($reviewId, self::STAGE_FIRST);
        }
    }

    private function shouldStopChain(ReviewAssignment $assignment): bool
    {
        return (bool) $assignment->getDateConfirmed()
            || (bool) $assignment->getDeclined()
            || (bool) $assignment->getCancelled()
            || (bool) $assignment->getDateCompleted();
    }

    private function sendReminder(
        Context $context,
        Submission $submission,
        ReviewAssignment $assignment,
        User $reviewer,
        int $reminderNumber
    ): void {
        DB::transaction(function () use ($context, $submission, $assignment, $reviewer, $reminderNumber) {
            $mailable = $this->buildReminderMailable($context, $submission, $assignment, $reviewer, $reminderNumber);
            Mail::send($mailable);

            Repo::emailLogEntry()->logMailable(
                SubmissionEmailLogEventType::REVIEW_REMIND_AUTO,
                $mailable,
                $submission
            );
        });
    }

    private function withdrawAssignmentAndNotify(
        Context $context,
        Submission $submission,
        ReviewAssignment $assignment,
        User $reviewer
    ): void {
        DB::transaction(function () use ($context, $submission, $assignment, $reviewer) {
            $withdrawMailable = $this->buildWithdrawMailable($context, $submission, $assignment, $reviewer);
            Mail::send($withdrawMailable);
            Repo::emailLogEntry()->logMailable(
                SubmissionEmailLogEventType::REVIEW_CANCEL,
                $withdrawMailable,
                $submission
            );

            if ($assignment->getDateConfirmed()) {
                Repo::reviewAssignment()->edit($assignment, [
                    'cancelled' => true,
                    'dateCancelled' => Core::getCurrentDate(),
                ]);
            } else {
                Repo::reviewAssignment()->delete($assignment);
            }

            $eventLog = Repo::eventLog()->newDataObject([
                'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
                'assocId' => $submission->getId(),
                'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CLEAR,
                'userId' => Validation::loggedInAs() ?: null,
                'message' => 'log.review.reviewCleared',
                'isTranslated' => false,
                'dateLogged' => Core::getCurrentDate(),
                'reviewAssignmentId' => $assignment->getId(),
                'reviewerName' => $reviewer->getFullName(),
                'submissionId' => $submission->getId(),
                'stageId' => $assignment->getStageId(),
                'round' => $assignment->getRound(),
            ]);
            Repo::eventLog()->add($eventLog);

            foreach ($this->getAssignedEditors($context, $submission, (int) $reviewer->getId()) as $editor) {
                $editorMailable = $this->buildEditorNoticeMailable($context, $submission, $assignment, $reviewer, $editor);
                Mail::send($editorMailable);
                Repo::emailLogEntry()->logMailable(
                    SubmissionEmailLogEventType::REVIEW_CANCEL,
                    $editorMailable,
                    $submission
                );
            }
        });
    }

    private function getOrCreateState(int $reviewId, int $submissionId, int $contextId): object
    {
        $row = DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
        if ($row) {
            return $row;
        }

        DB::table('vestnik_deadline_states')->insertOrIgnore([
            'review_id' => $reviewId,
            'submission_id' => $submissionId,
            'context_id' => $contextId,
            'last_sent_stage' => self::STAGE_NONE,
            'updated_at' => Core::getCurrentDate(),
        ]);

        return DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
    }

    private function updateStage(int $reviewId, int $stage): void
    {
        DB::table('vestnik_deadline_states')
            ->where('review_id', $reviewId)
            ->update([
                'last_sent_stage' => $stage,
                'updated_at' => Core::getCurrentDate(),
            ]);
    }

    private function markStopped(int $reviewId, int $submissionId, int $contextId, string $reason): void
    {
        $this->getOrCreateState($reviewId, $submissionId, $contextId);
        DB::table('vestnik_deadline_states')
            ->where('review_id', $reviewId)
            ->whereNull('stopped_reason')
            ->update([
                'stopped_reason' => $reason,
                'updated_at' => Core::getCurrentDate(),
            ]);
    }

    /**
     * @return User[]
     */
    private function getAssignedEditors(Context $context, Submission $submission, int $excludeUserId = 0): array
    {
        $roleIds = [16, 17]; // ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR

        $userIds = DB::table('stage_assignments AS sa')
            ->join('user_groups AS ug', 'ug.user_group_id', '=', 'sa.user_group_id')
            ->where('sa.submission_id', (int) $submission->getId())
            ->whereIn('ug.role_id', $roleIds)
            ->pluck('sa.user_id')
            ->unique()
            ->all();

        if (!$userIds) {
            $userIds = DB::table('user_user_groups AS uug')
                ->join('user_groups AS ug', 'ug.user_group_id', '=', 'uug.user_group_id')
                ->where('ug.context_id', (int) $context->getId())
                ->whereIn('ug.role_id', $roleIds)
                ->pluck('uug.user_id')
                ->unique()
                ->all();
        }

        $result = [];
        foreach ($userIds as $userId) {
            if ((int) $userId === $excludeUserId) {
                continue;
            }
            $user = Repo::user()->get((int) $userId);
            if ($user instanceof User && $user->getEmail()) {
                $result[] = $user;
            }
        }

        return $result;
    }

    private function buildReminderMailable(
        Context $context,
        Submission $submission,
        ReviewAssignment $assignment,
        User $reviewer,
        int $reminderNumber
    ): Mailable {
        $locale = $context->getPrimaryLocale();
        $template = Repo::emailTemplate()->getByKey((int) $context->getId(), ReviewRemindAuto::getEmailTemplateKey());
        $mailable = new ReviewRemindAuto($context, $submission, $assignment);
        $mailable
            ->from($context->getData('contactEmail'), $context->getData('contactName'))
            ->recipients([$reviewer])
            ->subject($template?->getLocalizedData('subject', $locale) ?? "Reminder #{$reminderNumber}")
            ->body($template?->getLocalizedData('body', $locale) ?? '');

        return $mailable;
    }

    private function buildWithdrawMailable(
        Context $context,
        Submission $submission,
        ReviewAssignment $assignment,
        User $reviewer
    ): Mailable {
        $locale = $context->getPrimaryLocale();
        $template = Repo::emailTemplate()->getByKey((int) $context->getId(), ReviewerUnassign::getEmailTemplateKey());
        $mailable = new ReviewerUnassign($context, $submission, $assignment);
        $mailable
            ->sender($this->makeSenderUser($context, $locale), $locale)
            ->recipients([$reviewer])
            ->subject($template?->getLocalizedData('subject', $locale) ?? 'Review invitation withdrawn')
            ->body($template?->getLocalizedData('body', $locale) ?? '');

        return $mailable;
    }

    private function buildEditorNoticeMailable(
        Context $context,
        Submission $submission,
        ReviewAssignment $assignment,
        User $reviewer,
        User $editor
    ): Mailable {
        $locale = $context->getPrimaryLocale();
        $template = Repo::emailTemplate()->getByKey((int) $context->getId(), ReviewerUnassign::getEmailTemplateKey());
        $mailable = new ReviewerUnassign($context, $submission, $assignment);
        $mailable
            ->sender($this->makeSenderUser($context, $locale), $locale)
            ->recipients([$editor])
            ->subject(__('plugins.generic.vestnikDeadlines.editorNotice.subject', [], $locale))
            ->body($this->editorNoticeBody($context, $submission, $reviewer, $locale));

        return $mailable;
    }

    private function makeSenderUser(Context $context, string $locale): User
    {
        $sender = new User();
        $sender->setEmail((string) $context->getData('contactEmail'));
        $sender->setGivenName((string) $context->getData('contactName'), $locale);
        return $sender;
    }

    private function editorNoticeBody(Context $context, Submission $submission, User $reviewer, string $locale): string
    {
        $title = $submission->getCurrentPublication()?->getLocalizedTitle($locale) ?? '';

        return __('plugins.generic.vestnikDeadlines.editorNotice.body', [
            'reviewer' => htmlspecialchars((string) $reviewer->getFullName()),
            'title' => htmlspecialchars((string) $title),
            'submissionId' => (int) $submission->getId(),
            'days' => $this->settings->getThresholds((int) $context->getId())[2],
        ], $locale);
    }
}

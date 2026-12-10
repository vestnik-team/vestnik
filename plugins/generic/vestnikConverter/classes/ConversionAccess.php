<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\submission\Submission;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\user\User;

class ConversionAccess
{
    public const SUBMISSION_ROLES = [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR];
    public const FULL_JOURNAL_ROLES = [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN];

    public static function assignedProduction(int $userId)
    {
        return StageAssignment::withStageIds([WORKFLOW_STAGE_ID_PRODUCTION])
            ->withUserId($userId)
            ->with('userGroup');
    }

    public static function canUse(Submission $submission, User $user, array $roles): bool
    {
        $allowed = array_intersect(self::SUBMISSION_ROLES, $roles);
        if (!$allowed) {
            return false;
        }

        $assignments = self::assignedProduction($user->getId())
            ->withSubmissionIds([$submission->getId()])
            ->get();

        if ($assignments->isEmpty()) {
            return in_array(Role::ROLE_ID_MANAGER, $allowed);
        }

        return $assignments->contains(static fn (StageAssignment $assignment): bool =>
            !$assignment->recommendOnly && in_array($assignment->userGroup?->roleId, $allowed)
        );
    }
}

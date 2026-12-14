<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\facades\Repo;
use APP\handler\Handler;
use APP\plugins\generic\vestnikConverter\VestnikConverterPlugin;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use PKP\security\authorization\ContextAccessPolicy;

class ConversionJournalHandler extends Handler
{
    public $_isBackendPage = true;

    public function __construct(private VestnikConverterPlugin $plugin)
    {
        parent::__construct();
        $this->addRoleAssignment(array_unique(array_merge(
            ConversionAccess::FULL_JOURNAL_ROLES,
            ConversionAccess::SUBMISSION_ROLES,
        )), ['index']);
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        $this->setupTemplate($request);
        $context = $request->getContext();
        $status = $request->getUserVar('status');
        $statuses = ['running', 'done', 'failed'];
        $status = in_array($status, $statuses, true) ? $status : '';
        $submissionId = max(0, (int) $request->getUserVar('submissionId'));
        $page = max(1, (int) $request->getUserVar('historyPage'));
        $user = $request->getUser();
        $roles = array_map(static fn ($role) => $role->getRoleId(), array_merge(
            $user->getRoles($context->getId()),
            $user->getRoles(0),
        ));
        $query = DB::table(ConversionJobs::TABLE)->where('context_id', $context->getId());
        if (!array_intersect(ConversionAccess::FULL_JOURNAL_ROLES, $roles)) {
            $allowed = array_intersect(ConversionAccess::SUBMISSION_ROLES, $roles);
            $assigned = ConversionAccess::assignedProduction($user->getId())->get()
                ->filter(static fn ($assignment) =>
                    !$assignment->recommendOnly && in_array($assignment->userGroup?->roleId, $allowed)
                )->pluck('submissionId')->unique();
            $query->whereIn('submission_id', $assigned);
        }
        $jobs = $query
            ->when($submissionId, static fn ($query) => $query->where('submission_id', $submissionId))
            ->when($status === 'running', static fn ($query) => $query->where('active', 1))
            ->when($status && $status !== 'running', static fn ($query) => $query->where('status', $status))
            ->orderByDesc('id')->simplePaginate(25, ['*'], 'historyPage', $page);

        foreach ($jobs as $job) {
            $submission = Repo::submission()->get($job->submission_id);
            $job->source_name = ConversionJobs::sourceName($job);
            $job->title = $submission?->getLatestPublication()?->getLocalizedTitle();
            $job->articleUrl = $submission ? $request->url($context->getPath(), 'workflow', 'access', [$job->submission_id]) : null;
            $job->userName = Repo::user()->get($job->user_id)?->getFullName();
            $job->status = $job->active ? 'running' : $job->status;
        }

        $filters = ['status' => $status, 'submissionId' => $submissionId ?: ''];
        $template = TemplateManager::getManager($request);
        $template->assign([
            'pageTitle' => __('plugins.generic.vestnikConverter.journal'),
            'conversionJobs' => $jobs->items(),
            'conversionStatuses' => $statuses,
            'conversionFilters' => $filters,
            'conversionPrevious' => $page > 1 ? $request->url(null, 'vestnikConversionJournal', 'index', [], $filters + ['historyPage' => $page - 1]) : null,
            'conversionNext' => $jobs->hasMorePages() ? $request->url(null, 'vestnikConversionJournal', 'index', [], $filters + ['historyPage' => $page + 1]) : null,
        ]);
        $template->display($this->plugin->getTemplateResource('journal.tpl'));
    }
}

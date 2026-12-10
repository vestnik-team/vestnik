<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\Publication;
use APP\submission\Submission;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\authorization\UserRolesRequiredPolicy;

class ConversionController extends PKPBaseController
{
    public function getHandlerPath(): string
    {
        return 'vestnikConverter';
    }

    public function getRouteGroupMiddleware(): array
    {
        return ['has.user', 'has.context', self::roleAuthorizer(ConversionAccess::SUBMISSION_ROLES)];
    }

    public function getGroupRoutes(): void
    {
        Route::get('{submissionId}', $this->status(...))->whereNumber('submissionId');
        Route::get('{submissionId}/issueLayout', $this->issueLayout(...))->whereNumber('submissionId');
        Route::get('{submissionId}/history', $this->history(...))->whereNumber('submissionId');
        Route::post('{submissionId}', $this->start(...))->whereNumber('submissionId');
        Route::get('{submissionId}/results/{jobId}/{name}', $this->download(...))
            ->whereNumber(['submissionId', 'jobId']);
    }

    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        $this->addPolicy(new UserRolesRequiredPolicy($request), true);
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        $this->addPolicy(new SubmissionAccessPolicy($request, $args, $roleAssignments));
        if (!parent::authorize($request, $args, $roleAssignments)) {
            return false;
        }
        return ConversionAccess::canUse(
            $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION),
            $request->getUser(),
            $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES),
        );
    }

    public function status(Request $request)
    {
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        return response()->json($this->serialize(ConversionJobs::latest($submission->getId())))
            ->header('Cache-Control', 'no-store');
    }

    public function history(Request $request)
    {
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        $page = max(1, (int) $request->query('page', 1));
        $jobs = ConversionJobs::history($submission->getId(), $page);
        return response()->json([
            'items' => array_map($this->serialize(...), $jobs->items()),
            'hasMore' => $jobs->hasMorePages(),
        ])->header('Cache-Control', 'no-store');
    }

    public function issueLayout(Request $request)
    {
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        try {
            return response()->json(IssueLayout::details($submission, $this->publication($request, $submission)))
                ->header('Cache-Control', 'no-store');
        } catch (DomainException $error) {
            return $this->error($error->getMessage(), 422);
        }
    }

    private function publication(Request $request, Submission $submission): Publication
    {
        if ($request->has('publicationId')) {
            $id = filter_var($request->input('publicationId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $publication = $id ? Repo::publication()->get($id, $submission->getId()) : null;
        } else {
            $publication = $submission->getLatestPublication();
        }
        return $publication ?? throw new DomainException('invalidPublication');
    }

    public function start(Request $request)
    {
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        if ((int) $submission->getData('stageId') !== WORKFLOW_STAGE_ID_PRODUCTION) {
            return $this->error('productionOnly', 409);
        }

        $sourceId = filter_var($request->input('sourceId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $source = $sourceId ? Repo::submissionFile()->get($sourceId, $submission->getId()) : null;
        if (!$source || !in_array($sourceId, array_column(ConversionJobs::sources($submission), 'id'))) {
            return $this->error('invalidSource', 422);
        }

        $service = app()->get('file');
        $stored = $service->get($source->getData('fileId'));
        $extension = ConversionJobs::sourceExtension($source, $stored);
        if (!$extension || !$service->fs->fileExists($stored->path)) {
            return $this->error('invalidSource', 422);
        }
        if ($service->fs->fileSize($stored->path) > ConverterClient::MAX_SOURCE_BYTES) {
            return $this->error('largeSource', 413);
        }

        $mode = $request->input('mode', 'draft');
        if (!in_array($mode, ['draft', 'issue'], true)) {
            return $this->error('invalidMode', 422);
        }
        try {
            $publication = $this->publication($request, $submission);
            $details = $mode === 'issue' ? IssueLayout::details($submission, $publication) : [];
        } catch (DomainException $error) {
            return $this->error($error->getMessage(), 422);
        }

        $metadata = ArticleMetadata::fromPublication($publication, $submission->getData('locale') ?: '');
        $job = (new ConversionJobs())->start(
            $submission, $this->getRequest()->getUser()->getId(), $source, $stored, $extension,
            $metadata, $publication->getId(), $details
        );
        return response()->json($this->serialize($job), $job->active ? 202 : 200);
    }

    public function download(Request $request)
    {
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        $jobId = $request->route('jobId');
        $name = $request->route('name');
        $job = DB::table(ConversionJobs::TABLE)->where('id', $jobId)
            ->where('submission_id', $submission->getId())->where('context_id', $submission->getData('contextId'))->first();
        if (!$job) {
            return response()->json(['error' => __('api.404.endpointNotFound')], 404);
        }

        $service = app()->get('file');
        $path = null;
        if ($name === ConversionJobs::LOG_FILENAME && !$job->active) {
            $path = ConversionJobs::logPath($job);
        } elseif ($job->status === 'done' && in_array($name, ConversionJobs::ARTIFACTS, true)) {
            $id = json_decode($job->result_ids, true, flags: JSON_THROW_ON_ERROR)[$name] ?? null;
            $file = $id ? Repo::submissionFile()->get($id, $submission->getId()) : null;
            $path = $file ? $service->get($file->getData('fileId'))?->path : null;
        }
        if (!$path || !$service->fs->fileExists($path)) {
            return response()->json(['error' => __('api.404.endpointNotFound')], 404);
        }

        return response()->streamDownload(static function () use ($service, $path) {
            $stream = $service->fs->readStream($path);
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $name, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function serialize(?object $job): array
    {
        if (!$job) {
            return ['status' => 'idle'];
        }
        return [
            'id' => $job->id,
            'sourceId' => $job->source_id,
            'sourceName' => ConversionJobs::sourceName($job),
            'publicationId' => $job->publication_id,
            'createdAt' => $job->created_at ? gmdate(DATE_ATOM, $job->created_at) : null,
            'finishedAt' => $job->finished_at ? gmdate(DATE_ATOM, $job->finished_at) : null,
            'status' => $job->active ? 'running' : $job->status,
            'message' => $job->error_code ? __(
                'plugins.generic.vestnikConverter.error.' . $job->error_code
            ) : null,
            'detail' => $job->error_detail,
            'results' => $job->status === 'done' ? ConversionJobs::ARTIFACTS : [],
            'hasLog' => ConversionJobs::hasLog($job),
        ];
    }

    private function error(string $code, int $status)
    {
        return response()->json(['message' => __('plugins.generic.vestnikConverter.error.' . $code)], $status);
    }
}

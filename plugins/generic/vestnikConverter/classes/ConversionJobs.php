<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use APP\facades\Repo;
use APP\submission\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\submissionFile\SubmissionFile;
use RuntimeException;
use Throwable;
use ZipArchive;

class ConversionJobs
{
    public const TABLE = 'vestnik_conversion_jobs';
    public const ARTIFACTS = ['article.pdf', 'article.tex', 'article.xml', 'article.zip'];
    public const LOG_FILENAME = 'log.txt';
    private const INTERVALS = [5, 10, 20, 40, 60];
    private const DEADLINE_SECONDS = 1800;

    private const SOURCE_STAGES = [
        SubmissionFile::SUBMISSION_FILE_SUBMISSION,
        SubmissionFile::SUBMISSION_FILE_FINAL,
        SubmissionFile::SUBMISSION_FILE_COPYEDIT,
        SubmissionFile::SUBMISSION_FILE_PRODUCTION_READY,
    ];

    public static function sourceExtension(SubmissionFile $file, ?object $storedFile): ?string
    {
        $extension = strtolower(pathinfo($storedFile->path ?? '', PATHINFO_EXTENSION));
        return in_array((int) $file->getFileStage(), self::SOURCE_STAGES, true)
            && in_array($extension, ['docx', 'tex', 'zip'], true) ? $extension : null;
    }

    public static function sources(Submission $submission): array
    {
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByFileStages(self::SOURCE_STAGES)->getMany();
        $generatedIds = [];
        foreach (DB::table(self::TABLE)->where('submission_id', $submission->getId())->whereNotNull('result_ids')->pluck('result_ids') as $encoded) {
            array_push($generatedIds, ...array_values(json_decode($encoded, true, flags: JSON_THROW_ON_ERROR)));
        }

        $sources = [];
        foreach ($files as $file) {
            $storedFile = app()->get('file')->get($file->getData('fileId'));
            if (!in_array($file->getId(), $generatedIds) && self::sourceExtension($file, $storedFile)) {
                $sources[] = [
                    'id' => $file->getId(),
                    'name' => $file->getLocalizedData('name') ?: basename($storedFile->path),
                ];
            }
        }
        return $sources;
    }

    public static function latest(int $submissionId): ?object
    {
        return DB::table(self::TABLE)->where('submission_id', $submissionId)->orderByDesc('id')->first();
    }

    public static function history(int $submissionId, int $page)
    {
        return DB::table(self::TABLE)->where('submission_id', $submissionId)
            ->orderByDesc('id')->simplePaginate(10, ['*'], 'page', $page);
    }

    public static function sourceName(object $job): ?string
    {
        if ($job->source_name) {
            return $job->source_name;
        }
        $file = Repo::submissionFile()->get($job->source_id, $job->submission_id);
        return $file?->getLocalizedData('name');
    }

    public static function logPath(object $job): string
    {
        $directory = Repo::submissionFile()->getSubmissionDir($job->context_id, $job->submission_id);
        return $directory . "/vestnik-converter-logs/{$job->id}/" . self::LOG_FILENAME;
    }

    public static function hasLog(object $job): bool
    {
        return !$job->active && app()->get('file')->fs->fileExists(self::logPath($job));
    }

    public function start(Submission $submission, int $userId, SubmissionFile $source, object $stored, string $extension, array $metadata, ?int $publicationId = null, array $publication = []): object
    {
        $now = time();
        try {
            $id = DB::table(self::TABLE)->insertGetId([
                'submission_id' => $submission->getId(),
                'context_id' => $submission->getData('contextId'),
                'source_id' => $source->getId(),
                'source_file_id' => $source->getData('fileId'),
                'user_id' => $userId,
                'publication_id' => $publicationId,
                'source_name' => $source->getLocalizedData('name') ?: basename($stored->path),
                'created_at' => $now,
                'status' => 'submitting',
                'active' => 1,
                'deadline_at' => $now + self::DEADLINE_SECONDS,
                'next_poll_at' => $now + 30,
            ]);
        } catch (QueryException $error) {
            $active = DB::table(self::TABLE)->where('submission_id', $submission->getId())->where('active', 1)->first();
            return $active ?? throw $error;
        }

        try {
            $path = rtrim(Config::getVar('files', 'files_dir'), '/') . '/' . $stored->path;
            [$status, $body] = (new ConverterClient())->submit($path, $extension, $metadata, $publication);
            $remoteId = $body['jobId'] ?? null;
            if ($status === 202 && is_string($remoteId) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $remoteId)) {
                DB::table(self::TABLE)->where('id', $id)->where('active', 1)->update([
                    'remote_id' => $remoteId,
                    'status' => 'running',
                    'deadline_at' => time() + self::DEADLINE_SECONDS,
                    'next_poll_at' => time() + self::INTERVALS[0],
                ]);
            } else {
                $rejected = in_array($status, [400, 413, 422], true);
                $this->fail($id, $rejected ? 'rejected' : 'unconfirmed', $rejected ? ($body['detail'] ?? null) : null);
            }
        } catch (Throwable $error) {
            error_log('Vestnik conversion submission: ' . $error->getMessage());
            $this->fail($id, 'unconfirmed');
        }

        return DB::table(self::TABLE)->find($id);
    }

    public function pollDue(): void
    {
        $ids = DB::table(self::TABLE)->where('active', 1)->where('next_poll_at', '<=', time())
            ->orderBy('next_poll_at')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id) {
                    $job = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
                    if ($job && $job->active && $job->next_poll_at <= time()) {
                        $this->poll($job);
                    }
                });
            } catch (Throwable $error) {
                error_log("Vestnik conversion job {$id}: " . $error->getMessage());
                DB::table(self::TABLE)->where('id', $id)->where('active', 1)
                    ->where('next_poll_at', '<=', time())->update(['next_poll_at' => time() + 60]);
            }
        }
    }

    private function poll(object $job): void
    {
        if (!$job->remote_id) {
            $this->fail($job->id, 'unconfirmed');
            return;
        }
        if (time() >= $job->deadline_at) {
            $this->fail($job->id, 'deadline');
            return;
        }
        $submission = Repo::submission()->get($job->submission_id);
        $enabled = DB::table('plugin_settings')->where('plugin_name', 'vestnikconverterplugin')
            ->where('context_id', $job->context_id)->where('setting_name', 'enabled')->value('setting_value');
        if (!$submission || !$enabled || $submission->getData('contextId') != $job->context_id) {
            $this->fail($job->id, 'unavailable');
            return;
        }

        $client = new ConverterClient();
        [$status, $body] = $client->status($job->remote_id);
        if ($status === 404) {
            $this->fail($job->id, 'missing');
            return;
        }
        if ($status === 200 && ($body['status'] ?? null) === 'failed') {
            $this->saveLog($job, $client);
            $this->fail($job->id, 'conversion', $body['error'] ?? null);
            return;
        }
        if ($status === 200 && ($body['status'] ?? null) === 'done' && $this->import($job, $submission, $client)) {
            $this->saveLog($job, $client);
            return;
        }

        $attempt = min($job->attempt + 1, count(self::INTERVALS) - 1);
        DB::table(self::TABLE)->where('id', $job->id)->update([
            'attempt' => $attempt,
            'next_poll_at' => min(time() + self::INTERVALS[$attempt], $job->deadline_at),
        ]);
    }

    private function saveLog(object $job, ConverterClient $client): void
    {
        try {
            $log = $client->log($job->remote_id);
            if ($log !== null) {
                app()->get('file')->fs->write(self::logPath($job), $log);
            }
        } catch (Throwable $error) {
            error_log("Vestnik conversion log {$job->id}: " . $error->getMessage());
        }
    }

    private function import(object $job, Submission $submission, ConverterClient $client): bool
    {
        $archive = tempnam(sys_get_temp_dir(), 'vestnik-conversion-');
        $temporaryFiles = [$archive];
        $storedPaths = [];

        try {
            $status = $client->download($job->remote_id, $archive);
            if ($status === null || $status >= 500) {
                return false;
            }
            if (in_array($status, [404, 410], true)) {
                $this->fail($job->id, 'missing');
                return true;
            }
            if ($status !== 200) {
                throw new RuntimeException("Unexpected result HTTP status {$status}");
            }

            $zip = new ZipArchive();
            if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid conversion ZIP');
            }

            $files = ['article.zip' => $archive];
            try {
                foreach (array_slice(self::ARTIFACTS, 0, 3) as $name) {
                    $entry = $zip->statName($name);
                    if (!$entry || $entry['size'] <= 0 || $entry['size'] > ConverterClient::MAX_RESULT_BYTES) {
                        throw new RuntimeException("Missing or invalid ZIP entry {$name}");
                    }
                    $path = tempnam(sys_get_temp_dir(), 'vestnik-result-');
                    $temporaryFiles[] = $path;
                    $source = $zip->getStream($name);
                    $target = fopen($path, 'wb');
                    try {
                        if (!$source || !$target || stream_copy_to_stream($source, $target, $entry['size'] + 1) !== $entry['size']) {
                            throw new RuntimeException("Cannot extract ZIP entry {$name}");
                        }
                    } finally {
                        if ($source) {
                            fclose($source);
                        }
                        if ($target) {
                            fclose($target);
                        }
                    }
                    $files[$name] = $path;
                }
            } finally {
                $zip->close();
            }

            DB::transaction(function () use ($job, $submission, $files, &$storedPaths) {
                $ids = [];
                $directory = Repo::submissionFile()->getSubmissionDir($job->context_id, $job->submission_id);
                $source = Repo::submissionFile()->get($job->source_id, $job->submission_id);
                foreach (self::ARTIFACTS as $name) {
                    $destination = $directory . '/vestnik-' . bin2hex(random_bytes(12)) . '-' . $name;
                    $storedPaths[] = $destination;
                    $fileId = app()->get('file')->add($files[$name], $destination);
                    $file = Repo::submissionFile()->newDataObject([
                        'fileId' => $fileId,
                        'submissionId' => $job->submission_id,
                        'fileStage' => SubmissionFile::SUBMISSION_FILE_PRODUCTION_READY,
                        'genreId' => $source?->getData('genreId'),
                        'uploaderUserId' => $job->user_id,
                        'name' => [$submission->getData('locale') => $name],
                    ]);
                    $ids[$name] = Repo::submissionFile()->add($file);
                }
                DB::table(self::TABLE)->where('id', $job->id)->update([
                    'status' => 'done',
                    'finished_at' => time(),
                    'active' => null,
                    'result_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                ]);
            });
        } catch (Throwable $error) {
            foreach ($storedPaths as $path) {
                try {
                    app()->get('file')->fs->delete($path);
                } catch (Throwable $cleanupError) {
                    error_log('Vestnik conversion cleanup: ' . $cleanupError->getMessage());
                }
            }
            error_log("Vestnik conversion import {$job->id}: " . $error->getMessage());
            $this->fail($job->id, 'import');
        } finally {
            foreach ($temporaryFiles as $path) {
                if ($path && is_file($path)) {
                    unlink($path);
                }
            }
        }
        return true;
    }

    private function fail(int $id, string $code, mixed $detail = null): void
    {
        DB::table(self::TABLE)->where('id', $id)->where('active', 1)->update([
            'active' => null,
            'status' => 'failed',
            'finished_at' => time(),
            'error_code' => $code,
            'error_detail' => is_string($detail) ? mb_substr($detail, 0, 500) : null,
        ]);
    }
}

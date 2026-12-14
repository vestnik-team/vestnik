<?php

namespace APP\plugins\generic\vestnikTags;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\template\TemplateManager;
use PKP\config\Config;
use PKP\db\DAORegistry;
use PKP\submissionFile\SubmissionFile;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\Role;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\controllers\grid\users\reviewer\PKPReviewerGridHandler;
use APP\plugins\generic\vestnikTags\classes\TagSuggester;
use APP\plugins\generic\vestnikTags\classes\BoardPool;
use APP\plugins\generic\vestnikTags\classes\TagStorage;
use APP\plugins\generic\vestnikTags\classes\ReviewerSuggester;
use APP\plugins\generic\vestnikTags\classes\ArticleTextExtractor;

class VestnikTagsHandler extends Handler
{
    public VestnikTagsPlugin $plugin;

    public function __construct(VestnikTagsPlugin $plugin)
    {
        parent::__construct();
        $this->_isBackendPage = true;
        $this->plugin = $plugin;

        $this->addRoleAssignment(
            [
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_SITE_ADMIN,
            ],
            ['index']
        );
    }

    // Проверяет доступ к конкретной статье.
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(
            new SubmissionAccessPolicy($request, $args, $roleAssignments)
        );

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        $context = $request->getContext();
        $contextId = (int) $context->getId();
        $submissionId = (int) $request->getUserVar('submissionId');
        $submission = Repo::submission()->get($submissionId);

        if (!$submission ||
            (int) $submission->getData('contextId') !== $contextId) {
            http_response_code(404);
            return;
        }

        // Проверяем POST-запрос до обработки файлов.
        if ($request->isPost()) {
            if (!$request->checkCSRF() || !$request->getUser()) {
                http_response_code(403);
                return;
            }

            $action = $_POST['tagAction'] ?? '';

            if (!in_array($action, ['suggest', 'confirm', 'preview'], true)) {
                http_response_code(400);
                return;
            }
        }

        $user = $request->getUser();
        if (!$user) {
            http_response_code(403);
            return;
        }
        $boardMode = $user->hasRole([Role::ROLE_ID_MANAGER], $contextId)
            || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], 0);
        if (!$boardMode && (!in_array((int) $user->getId(), BoardPool::memberIds($contextId), true)
            || !BoardPool::assignments($contextId)
                ->where('submission_id', $submissionId)
                ->where('user_id', $user->getId())->exists())) {
            http_response_code(403);
            return;
        }

        $publication = $submission->getCurrentPublication();
        $tags = $this->plugin->getTags($contextId);
        $allowedIds = array_column($tags, 'id');

        $keywords = [];

        foreach ($publication->getData('keywords') ?? [] as $locale => $list) {
            $keywords[$locale] = array_column($list, 'name');
        }

        $suggester = new TagSuggester($tags);
        $storage = new TagStorage();
        $reviewerSuggester = new ReviewerSuggester($tags);

        $suggestedTags = $storage->getSuggestedTags($submissionId);
        $confirmedTags = $storage->getConfirmedTags($submissionId);
        $waitingForTags = !$boardMode && $confirmedTags === null;
        if ($waitingForTags && $request->isPost()) {
            http_response_code(403);
            return;
        }

        // При изменении галочек повторно не анализируем файлы.
        if ($boardMode && (!$request->isPost() || $action === 'suggest' || $action === 'confirm')) {
            $articleTexts = $this->getArticleTexts($submissionId);

            $suggestedTags = $suggester->suggestTags(
                $publication->getData('title') ?? [],
                $publication->getData('abstract') ?? [],
                $keywords,
                $articleTexts
            );
        }

        // Обработка сохранения и предварительного подбора.
        if ($request->isPost()) {
            if ($action === 'suggest') {
                if (!$boardMode) {
                    http_response_code(403);
                    return;
                }
                $storage->saveSuggestedTags($submissionId, $suggestedTags);
                http_response_code(204);
                return;
            }

            $selectedTags = $_POST['confirmedTags'] ?? [];

            if (!is_array($selectedTags)) {
                http_response_code(400);
                return;
            }

            foreach ($selectedTags as $id) {
                if (!is_string($id) || !in_array($id, $allowedIds, true)) {
                    http_response_code(400);
                    return;
                }
            }

            if ($action === 'preview') {
                header('Content-Type: application/json; charset=utf-8');

                echo json_encode(
                    $reviewerSuggester->suggestReviewers(
                        $contextId,
                        $submissionId,
                        $selectedTags,
                        $boardMode
                    ),
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                );

                return;
            }

            if ($boardMode) {
                $storage->saveSuggestedTags($submissionId, $suggestedTags);
            }

            $storage->saveConfirmedTags(
                $submissionId,
                $selectedTags,
                $request->getUser()->getId()
            );

            $request->redirect(null, 'vestnikTags', 'index', null, [
                'submissionId' => $submissionId,
            ]);

            return;
        }

        $suggestedIds = array_column($suggestedTags, 'id');
        $confirmedTags = $storage->getConfirmedTags($submissionId);

        $effectiveTags = array_values(array_intersect(
            $confirmedTags ?? ($boardMode ? $suggestedIds : []),
            $allowedIds
        ));

        $visibleIds = array_unique(array_merge(
            $boardMode ? $suggestedIds : [],
            $confirmedTags ?? []
        ));

        $reviewers = $waitingForTags ? [] : $reviewerSuggester->suggestReviewers(
            $contextId,
            $submissionId,
            $effectiveTags,
            $boardMode
        );

        // Получаем текущий раунд рецензирования.
        $stageId = (int) $submission->getData('stageId');

        $reviewRound = DAORegistry::getDAO('ReviewRoundDAO')
            ->getLastReviewRoundBySubmissionId($submissionId, $stageId);

        $inviteAction = null;

        // Секретарь открывает штатное окно назначения участника,
        // а член редколлегии — штатное окно приглашения рецензента.
        if ($boardMode && $confirmedTags !== null) {
            $url = $request->getDispatcher()->url(
                $request,
                Application::ROUTE_COMPONENT,
                $context->getPath(),
                'grid.users.stageParticipant.StageParticipantGridHandler',
                'addParticipant',
                null,
                [
                    'submissionId' => $submissionId,
                    'stageId' => $stageId,
                ]
            );

            $inviteAction = new LinkAction(
                'assignBoardMember',
                new AjaxModal($url, 'Назначить члена редколлегии'),
                'Назначить члена редколлегии'
            );
        } elseif (!$boardMode && !$waitingForTags && $reviewRound) {
            $url = $request->getDispatcher()->url(
                $request,
                Application::ROUTE_COMPONENT,
                $context->getPath(),
                'grid.users.reviewer.ReviewerGridHandler',
                'showReviewerForm',
                null,
                [
                    'submissionId' => $submissionId,
                    'stageId' => $stageId,
                    'reviewRoundId' => $reviewRound->getId(),
                    'selectionType' => PKPReviewerGridHandler::REVIEWER_SELECT_ADVANCED_SEARCH,
                ]
            );

            $inviteAction = new LinkAction(
                'inviteReviewer',
                new AjaxModal($url, 'Пригласить рецензента'),
                'Пригласить рецензента'
            );
        }

        $this->setupTemplate($request);

        $templateMgr = TemplateManager::getManager($request);

        $templateMgr->addStyleSheet(
            'vestnikReviewerStyles',
            $request->getBaseUrl() . '/'
                . $this->plugin->getPluginPath()
                . '/css/reviewerSuggestions.css',
            ['contexts' => ['backend']]
        );

        // Используем ту же формулу для предложений, сохранённых до обновления.
        foreach ($suggestedTags as $index => $tag) {
            if (!isset($tag['fieldRatings'])) {
                $suggestedTags[$index] = array_replace($tag, TagSuggester::calculateScores(
                    $tag['fieldScores'] ?? [],
                    (int) ($tag['frequency'] ?? 0)
                ));
            }
        }

        // Источники совпадений и баллы предложенных тегов.
        $tagSources = array_column($suggestedTags, 'sources', 'id');
        $tagScores = array_column($suggestedTags, 'score', 'id');
        $tagRatings = array_column($suggestedTags, 'fieldRatings', 'id');
        $tagPercents = array_column($suggestedTags, 'relevancePercent', 'id');

        $fieldNames = [
            'title' => 'Название',
            'keywords' => 'Ключевые слова',
            'abstract' => 'Аннотация',
            'fullText' => 'Полный текст',
        ];

        // Отображаем предложенные теги в порядке значимости.
        usort($suggestedTags, [TagSuggester::class, 'compareScores']);
        $tagOrder = array_flip(array_column($suggestedTags, 'id'));

        usort($tags, function ($a, $b) use ($tagOrder) {
            return ($tagOrder[$a['id']] ?? PHP_INT_MAX)
                <=> ($tagOrder[$b['id']] ?? PHP_INT_MAX);
        });

        $templateMgr->assign([
            'pageTitleTranslated' => $boardMode ? 'Подбор членов редколлегии' : 'Подбор рецензентов',
            'boardMode' => $boardMode,
            'waitingForTags' => $waitingForTags,
            'hasConfirmedTags' => $confirmedTags !== null,
            'submissionId' => $submissionId,
            'articleTitle' => $publication->getLocalizedData('title'),
            'tags' => $tags,
            'visibleIds' => $visibleIds,
            'effectiveTags' => $effectiveTags,
            'reviewersJson' => json_encode(
                $reviewers,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ),
            'needsSave' => $boardMode && $storage->getSuggestedTags($submissionId) !== $suggestedTags,
            'csrfToken' => $request->getSession()->token(),
            'inviteAction' => $inviteAction,
            'scriptUrl' => $request->getBaseUrl() . '/'
                . $this->plugin->getPluginPath()
                . '/js/reviewerSuggestions.js',
            'tagSources' => $tagSources,
            'tagScores' => $tagScores,
            'tagRatings' => $tagRatings,
            'tagPercents' => $tagPercents,
            'fieldNames' => $fieldNames,
        ]);

        $templateMgr->display(
            $this->plugin->getTemplateResource('reviewerSuggestions.tpl')
        );
    }

    // Извлекает текст из исходных файлов статьи.
    private function getArticleTexts(int $submissionId): array
    {
        $files = Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$submissionId])
            ->filterByFileStages([
                SubmissionFile::SUBMISSION_FILE_SUBMISSION,
            ])
            ->getMany();

        $extractor = new ArticleTextExtractor();
        $genreDao = DAORegistry::getDAO('GenreDAO');

        $texts = [];
        $processedIds = [];

        $filesDir = realpath(
            Config::getVar('files', 'files_dir')
        );

        if ($filesDir === false) {
            return [];
        }

        foreach ($files as $file) {
            $genre = $genreDao->getById($file->getGenreId());

            // Пропускаем дополнительные и зависимые файлы.
            if (!$genre ||
                $genre->getSupplementary() ||
                $genre->getDependent()) {
                continue;
            }

            $fileId = (int) $file->getData('fileId');

            // Не анализируем один файл несколько раз.
            if (isset($processedIds[$fileId])) {
                continue;
            }

            $processedIds[$fileId] = true;

            try {
                $storedFile = app()->get('file')->get($fileId);

                if (!$storedFile) {
                    continue;
                }

                $path = realpath(
                    $filesDir . '/' . $storedFile->path
                );

                if ($path === false ||
                    !str_starts_with(
                        $path,
                        $filesDir . DIRECTORY_SEPARATOR
                    ) ||
                    !is_file($path)) {
                    continue;
                }

                $text = $extractor->extract($path);

                if ($text !== '') {
                    $texts[] = $text;
                }
            } catch (\Exception $e) {
                error_log(
                    'VestnikTags: file extraction failed: '
                    . $fileId
                );
            }
        }

        return array_values(array_unique($texts));
    }
}
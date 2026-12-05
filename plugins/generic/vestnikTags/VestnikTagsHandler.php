<?php

namespace APP\plugins\generic\vestnikTags;

use APP\facades\Repo;
use APP\handler\Handler;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\Role;
use APP\plugins\generic\vestnikTags\classes\TagSuggester;
use APP\plugins\generic\vestnikTags\classes\TagStorage;
use APP\plugins\generic\vestnikTags\classes\TagMatcher;

class VestnikTagsHandler extends Handler
{
    public VestnikTagsPlugin $plugin;

    public function __construct(VestnikTagsPlugin $plugin)
    {
        parent::__construct();
        $this->plugin = $plugin;
        $this->addRoleAssignment(
            [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN],
            ['index']
        );
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        header('Content-Type: text/html; charset=utf-8');

        $context = $request->getContext();
        $submissionId = (int) $request->getUserVar('submissionId');
        $submission = Repo::submission()->get($submissionId);

        if (!$context || !$submission ||
            (int) $submission->getData('contextId') !== (int) $context->getId()) {
            http_response_code(404);
            echo 'Статья не найдена';
            return;
        }

        $publication = $submission->getCurrentPublication();
        $keywords = $publication->getData('keywords') ?: [];
        $tags = json_decode(
            file_get_contents(__DIR__ . '/data/tags.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $localizedKeywords = [];
        foreach ($keywords as $locale => $list) {
            $localizedKeywords[$locale] = array_column($list, 'name');
        }

        $suggester = new TagSuggester($tags);
        $storage = new TagStorage();
        $suggestedTags = $suggester->suggestTags(
            $publication->getData('title') ?? [],
            $publication->getData('abstract') ?? [],
            $localizedKeywords
        );

        // Предложения сохраняются автоматически, подтверждение — только явно.
        if ($request->isPost()) {
            if (!$request->checkCSRF() || !$request->getUser()) {
                http_response_code(403);
                return;
            }

            $action = $_POST['tagAction'] ?? '';
            if ($action === 'suggest') {
                $storage->saveSuggestedTags($submissionId, $suggestedTags);
                http_response_code(204);
                return;
            }

            if ($action !== 'confirm') {
                http_response_code(400);
                return;
            }

            $selectedTags = $_POST['confirmedTags'] ?? [];
            $allowedIds = array_column($tags, 'id');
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

            // Сохраняем предложения отдельно, даже если автосохранение не успело.
            if ($storage->getSuggestedTags($submissionId) !== $suggestedTags) {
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

        $savedSuggested = $storage->getSuggestedTags($submissionId);
        $confirmedTags = $storage->getConfirmedTags($submissionId);
        $effectiveTags = $storage->getEffectiveTags($submissionId);
        $csrfToken = htmlspecialchars($request->getSession()->token(), ENT_QUOTES, 'UTF-8');

        echo '<h2>Ключевые слова статьи ' . $submissionId . '</h2>';
        foreach ($localizedKeywords as $locale => $names) {
            echo '<p>' . htmlspecialchars((string) $locale) . ': '
                . htmlspecialchars(implode(', ', $names)) . '</p>';
        }

        $this->printJson('Предложенные теги', $suggestedTags);
        $this->printJson('Сохранённые предложенные теги', $savedSuggested);
        $this->printJson('Подтверждённые теги', $confirmedTags);
        $this->printJson('Актуальные теги для подбора', $effectiveTags);

        // Показываем только предложенные и ранее подтверждённые теги.
        $suggestedIds = array_column($suggestedTags, 'id');
        $visibleIds = array_unique(array_merge($suggestedIds, $confirmedTags ?? []));
        $selectedIds = $confirmedTags ?? $suggestedIds;

        echo '<h2>Выберите теги для подтверждения</h2>';
        echo '<form method="post" id="tag-form">';
        echo '<input type="hidden" name="csrfToken" value="' . $csrfToken . '">';
        echo '<input type="hidden" name="submissionId" value="' . $submissionId . '">';
        echo '<input type="hidden" name="tagAction" value="confirm">';
        echo '<div id="selected-tags">';
        foreach ($tags as $tag) {
            $id = $tag['id'];
            if (!in_array($id, $visibleIds, true)) {
                continue;
            }
            $checked = in_array($id, $selectedIds, true) ? ' checked' : '';
            echo '<label><input type="checkbox" name="confirmedTags[]" value="'
                . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"' . $checked . '> '
                . htmlspecialchars($tag['name']['ru']) . '</label><br>';
        }
        echo '</div>';

        echo '<p><select id="extra-tag"><option value="">Выберите другой тег</option>';
        foreach ($tags as $tag) {
            if (!in_array($tag['id'], $visibleIds, true)) {
                echo '<option value="' . htmlspecialchars($tag['id'], ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($tag['name']['ru']) . '</option>';
            }
        }
        echo '</select> <button type="button" id="add-tag">Добавить</button></p>';
        echo '<button type="submit" id="confirm-tags">Подтвердить теги</button>';
        echo '<p id="save-status" role="status"></p></form>';

        // Добавляем тег в форму без записи в базу до подтверждения.
        echo <<<'HTML'
<script>
const form = document.getElementById('tag-form');
const select = document.getElementById('extra-tag');
document.getElementById('add-tag').addEventListener('click', () => {
    if (!select.value) return;
    const option = select.selectedOptions[0];
    const label = document.createElement('label');
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.name = 'confirmedTags[]';
    checkbox.value = option.value;
    checkbox.checked = true;
    label.append(checkbox, ' ' + option.textContent);
    document.getElementById('selected-tags').append(label, document.createElement('br'));
    option.remove();
    select.value = '';
});
</script>
HTML;

        // Автосохранение через защищённый POST. При изменении предложений
        // обновляем страницу, чтобы показать данные, прочитанные из базы.
        // Пустой результат тоже сохраняем; отметка предотвращает цикл обновлений.
        $needsReload = $savedSuggested !== $suggestedTags;
        if ($needsReload || ($suggestedTags === [] && $request->getUserVar('suggestionsSaved') !== '1')) {
            echo '<script>const refreshAfterSave = ' . ($needsReload ? 'true' : 'false') . ';</script>';
            echo <<<'HTML'
<script>
(async () => {
    const status = document.getElementById('save-status');
    const confirmButton = document.getElementById('confirm-tags');
    const addButton = document.getElementById('add-tag');
    const fields = form.querySelectorAll('input[type="checkbox"], select');
    confirmButton.disabled = true;
    addButton.disabled = true;
    fields.forEach(field => field.disabled = true);
    status.textContent = 'Сохранение предложенных тегов…';
    try {
        const data = new FormData(form);
        data.set('tagAction', 'suggest');
        const response = await fetch(window.location.href, { method: 'POST', body: data });
        if (response.status !== 204) throw new Error('Save failed');
        if (refreshAfterSave) {
            const url = new URL(window.location.href);
            url.searchParams.set('suggestionsSaved', '1');
            window.location.replace(url.toString());
            return;
        }
        status.textContent = 'Предложенные теги сохранены.';
    } catch (error) {
        status.textContent = 'Не удалось сохранить предложения. Обновите страницу.';
        return;
    }
    confirmButton.disabled = false;
    addButton.disabled = false;
    fields.forEach(field => field.disabled = false);
})();
</script>
HTML;
        }

        echo '<h2>Рецензенты и их интересы</h2>';
        $reviewers = Repo::user()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByRoleIds([Role::ROLE_ID_REVIEWER])
            ->getMany();

        $people = [];
        foreach ($reviewers as $user) {
            $interests = Repo::userInterest()->getInterestsForUser($user);
            echo '<p>' . htmlspecialchars($user->getFullName()) . ': '
                . htmlspecialchars(implode(', ', $interests)) . '</p>';
            $people[] = [
                'userId' => $user->getId(),
                'name' => $user->getFullName(),
                'tags' => $interests,
                'currentReviews' => 0,
            ];
        }
        if ($people === []) {
            echo '<p>Рецензентов нет</p>';
        }

        $matcher = new TagMatcher($tags);
        $matchedReviewers = $matcher->matchTags($effectiveTags, $people);
        $matchedReviewers = array_values(array_filter(
            $matchedReviewers,
            fn($person) => $person['score'] > 0
        ));
        $this->printJson('Подходящие рецензенты', $matchedReviewers);
    }

    private function printJson(string $title, $data): void
    {
        echo '<h2>' . htmlspecialchars($title) . '</h2>';
        echo '<pre>' . htmlspecialchars(json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        )) . '</pre>';
    }
}

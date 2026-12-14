const form = document.getElementById('tag-form');
const select = document.getElementById('extra-tag');
const results = document.getElementById('reviewer-results');

const tagNames = Object.fromEntries(
    [...select.options, ...form.querySelectorAll('input[name="confirmedTags[]"]')]
        .map(element => [
            element.value,
            (element.tagName === 'OPTION'
                ? element.textContent
                : element.closest('label').querySelector('.tag-name').textContent).trim()
        ])
);

const invite = document.getElementById('native-invite');
const inviteStatus = document.getElementById('invite-status');

const boardMode = results.dataset.boardMode === '1';
let previewRequest = 0;
let tagsChanged = false;

// Ищет поле поиска в открытом штатном окне OJS.
function findCandidateSearch() {
    if (!boardMode) {
        return document.querySelector(
            '#advancedReviewerSearch input[type="search"], ' +
            '#advancedReviewerSearch input[placeholder="Найти"]'
        );
    }

    const dialogs = [...document.querySelectorAll(
        '.ui-dialog-content, [role="dialog"]'
    )].filter(dialog => dialog.getClientRects().length);

    for (const dialog of dialogs.reverse()) {
        const search = [...dialog.querySelectorAll(
            'input[type="search"], input[name="searchText"], ' +
            'input[name="searchPhrase"], input[name="search"], ' +
            'input[name="searchName"], input[name="searchTerm"], ' +
            'input[name="userName"], input[name="username"], ' +
            'input[type="text"]'
        )].find(input => {
            if (input.disabled || input.readOnly || !input.getClientRects().length) {
                return false;
            }

            return input.type === 'search'
                || /search|поиск|найти|искать|username|имя пользователя/i.test([
                    input.name, input.id, input.placeholder,
                    input.getAttribute('aria-label'),
                    ...[...(input.labels || [])].map(label => label.textContent)
                ].join(' '));
        });

        if (search) return search;
    }

    return null;
}

// Находим нужную роль по названию, а не по позиции в выпадающем списке.
function findBoardRole(search) {
    const scope = search.closest('.ui-dialog-content, [role="dialog"]');
    if (!scope) return null;

    for (const role of scope.querySelectorAll('select')) {
        if (role.disabled || !role.getClientRects().length) continue;

        const option = [...role.options].find(option =>
            !option.disabled && /^(член редколлегии|editorial board member|section editor)$/i
                .test(option.textContent.trim().replace(/\s+/g, ' '))
        );

        if (option) return { role, option };
    }

    return null;
}

// Заполняем оба фильтра до события change: OJS может сразу запустить поиск.
function setBoardSearch(search, name, boardRole) {
    const { role, option } = boardRole;
    const roleChanged = role.value !== option.value;
    role.value = option.value;
    search.value = name;

    if (roleChanged) {
        role.dispatchEvent(new Event('change', { bubbles: true }));
    }

    if (search.isConnected) {
        search.focus();
        search.dispatchEvent(new Event('input', { bubbles: true }));
    }
}

// После закрытия штатного окна повторно получаем список с сервера.
function refreshAfterAssignment(search) {
    // Следим за внешним окном, а не за полем поиска: форма может перерисовываться.
    const dialog = search.closest('.ui-dialog, [role="dialog"]') ||
        search.closest('.ui-dialog-content');
    if (!dialog) return;

    const observer = new MutationObserver(() => {
        if (dialog.isConnected && dialog.getClientRects().length &&
            !dialog.hidden && dialog.getAttribute('aria-hidden') !== 'true') return;

        observer.disconnect();
        inviteStatus.textContent = '';
        updateReviewers(false);
    });

    observer.observe(document.body, {
        childList: true,
        subtree: true
    });
    observer.observe(dialog, {
        attributes: true,
        attributeFilter: ['class', 'style', 'hidden', 'aria-hidden']
    });
}

// Общий автопоиск кандидата: роль (для редколлегии), имя, штатный поиск.
let searchObserver = null;
let searchTimeout = null;

function openCandidateSearch(link, name) {
    if (searchObserver) searchObserver.disconnect();
    clearTimeout(searchTimeout);

    const fillSearch = () => {
        let search = findCandidateSearch();
        if (!search) return;

        const boardRole = boardMode ? findBoardRole(search) : null;
        if (boardMode && !boardRole) return;

        searchObserver.disconnect();
        clearTimeout(searchTimeout);

        if (boardMode) {
            refreshAfterAssignment(search);
            setBoardSearch(search, name, boardRole);
        } else {
            search.focus();
            search.value = name;
            search.dispatchEvent(new Event('input', { bubbles: true }));
        }

        setTimeout(() => {
            if (boardMode) {
                // Смена роли может перерисовать штатную форму поиска.
                const currentSearch = findCandidateSearch();
                if (!currentSearch) return;
                const currentRole = findBoardRole(currentSearch);
                if (!currentRole) return;

                if (currentSearch !== search || currentSearch.value !== name ||
                    currentRole.role.value !== currentRole.option.value) {
                    setBoardSearch(currentSearch, name, currentRole);
                }
                search = currentSearch;
            }

            if (!search.isConnected) return;

            if (boardMode) {
                // Нажимаем только кнопку поиска, не кнопку назначения.
                const scope = search.closest('form') ||
                    search.closest('.ui-dialog-content, [role="dialog"]');

                const searchButton = scope && [...scope.querySelectorAll(
                    'button, input[type="submit"], input[type="button"], a'
                )].find(button => (
                    !button.disabled && button.getClientRects().length &&
                    [button.textContent, button.value, button.title,
                        button.getAttribute('aria-label')].some(label =>
                        /^(найти|поиск|искать|search|find|filter|фильтровать|применить фильтр)$/i
                            .test((label || '').trim())
                    )
                ));

                if (searchButton) {
                    searchButton.click();
                    return;
                }
            }

            // Как в существующем подборе рецензентов.
            search.dispatchEvent(new KeyboardEvent('keyup', {
                key: 'Enter',
                code: 'Enter',
                keyCode: 13,
                which: 13,
                bubbles: true,
                cancelable: true
            }));
        }, 300);
    };

    searchObserver = new MutationObserver(fillSearch);
    searchObserver.observe(document.body, {
        childList: true,
        subtree: true
    });

    searchTimeout = setTimeout(() => searchObserver.disconnect(), 10000);
    link.click();
    fillSearch();
}

// Выводит список рекомендованных рецензентов.
function renderReviewers(reviewers) {
    results.replaceChildren();

    if (!reviewers.length) {
        results.textContent = boardMode ? 'Подходящие члены редколлегии не найдены' : 'Подходящие рецензенты не найдены';
        return;
    }

    const table = document.createElement('table');

    table.style.width = '100%';
    table.style.borderCollapse = 'collapse';

    const header = table.insertRow();

    [
        boardMode ? 'Член редколлегии' : 'Рецензент',
        'Организация',
        'Совпавшие теги',
        'Совпадений',
        boardMode ? 'Активные статьи' : 'Загрузка',
        'Действие'
    ].forEach(title => {
        const cell = document.createElement('th');
        cell.textContent = title;
        cell.style.padding = '12px';
        header.append(cell);
    });

    reviewers.forEach(reviewer => {
        const row = table.insertRow();

        [
            reviewer.name,
            reviewer.affiliation || '—',
            reviewer.matchedTags.map(id => tagNames[id] || id).join(', '),
            reviewer.score,
            reviewer.currentReviews
        ].forEach(value => {
            const cell = row.insertCell();

            cell.textContent = value;
            cell.style.padding = '12px';
            cell.style.borderBottom = '1px solid #ddd';
        });

        const actionCell = row.insertCell();

        if (invite) {
            const button = document.createElement('button');

            button.type = 'button';
            button.className = 'pkpButton';
            button.textContent = boardMode ? 'Назначить' : 'Пригласить';
            button.disabled = boardMode && tagsChanged;

            button.addEventListener('click', () => {
                const link = invite.querySelector('a');
                if (!link) return;

                if (boardMode && tagsChanged) return;

                inviteStatus.textContent = (boardMode
                    ? 'Выбран член редколлегии: '
                    : 'Выбран рецензент: ') + reviewer.name;

                openCandidateSearch(link, reviewer.name);
            });

            actionCell.append(button);
        } else {
            actionCell.textContent = '—';
        }
    });

    results.append(table);
}

// Пересчитывает список без перезагрузки страницы.
async function updateReviewers(tagsEdited = true) {
    if (boardMode && tagsEdited) {
        tagsChanged = true;
        results.querySelectorAll('button').forEach(button => button.disabled = true);
        document.getElementById('save-status').textContent = 'Подтвердите изменения перед назначением.';
    }
    const requestId = ++previewRequest;
    const data = new FormData(form);

    data.set('tagAction', 'preview');

    try {
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: data
        });

        if (!response.ok) throw new Error();

        const reviewers = await response.json();

        if (requestId === previewRequest) {
            renderReviewers(reviewers);
        }
    } catch {
        if (requestId === previewRequest) {
            results.textContent = 'Не удалось обновить список кандидатов';
        }
    }
}

form.addEventListener('change', event => {
    if (event.target.name === 'confirmedTags[]') {
        updateReviewers();
    }
});

// Добавляет тег из справочника.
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

    document.getElementById('selected-tags')
        .append(label, document.createElement('br'));

    option.remove();
    select.value = '';

    updateReviewers();
});

// Автоматически сохраняет предложенные теги.
async function saveSuggestions() {
    if (results.dataset.needsSave !== '1') return;

    const status = document.getElementById('save-status');
    const data = new FormData(form);

    data.set('tagAction', 'suggest');

    try {
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: data
        });

        if (response.status !== 204) throw new Error();

        if (!tagsChanged) status.textContent = 'Предложенные теги сохранены';
    } catch {
        if (!tagsChanged) status.textContent = 'Не удалось сохранить предложенные теги';
    }
}

renderReviewers(JSON.parse(results.dataset.reviewers));
saveSuggestions();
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

let previewRequest = 0;

// Выводит список рекомендованных рецензентов.
function renderReviewers(reviewers) {
    results.replaceChildren();

    if (!reviewers.length) {
        results.textContent = 'Подходящие рецензенты не найдены';
        return;
    }

    const table = document.createElement('table');

    table.style.width = '100%';
    table.style.borderCollapse = 'collapse';

    const header = table.insertRow();

    [
        'Рецензент',
        'Организация',
        'Совпавшие теги',
        'Совпадений',
        'Загрузка',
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
            button.textContent = 'Пригласить';

            button.addEventListener('click', () => {
                const link = invite.querySelector('a');
                if (!link) return;

                inviteStatus.textContent =
                    'Выбран рецензент: ' + reviewer.name;

                const observer = new MutationObserver(() => {
                    const search = document.querySelector(
                        '#advancedReviewerSearch input[type="search"], ' +
                        '#advancedReviewerSearch input[placeholder="Найти"]'
                    );

                    if (!search) return;

                    observer.disconnect();

                    search.focus();
                    search.value = reviewer.name;

                    search.dispatchEvent(new Event('input', {
                        bubbles: true
                    }));

                    setTimeout(() => {
                        search.dispatchEvent(new KeyboardEvent('keyup', {
                            key: 'Enter',
                            code: 'Enter',
                            keyCode: 13,
                            which: 13,
                            bubbles: true,
                            cancelable: true
                        }));
                    }, 300);
                });

                observer.observe(document.body, {
                    childList: true,
                    subtree: true
                });

                setTimeout(() => observer.disconnect(), 10000);

                link.click();
            });

            actionCell.append(button);
        } else {
            actionCell.textContent = '—';
        }
    });

    results.append(table);
}

// Пересчитывает список без перезагрузки страницы.
async function updateReviewers() {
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
            results.textContent = 'Не удалось обновить список рецензентов';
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

        status.textContent = 'Предложенные теги сохранены';
    } catch {
        status.textContent = 'Не удалось сохранить предложенные теги';
    }
}

renderReviewers(JSON.parse(results.dataset.reviewers));
saveSuggestions();
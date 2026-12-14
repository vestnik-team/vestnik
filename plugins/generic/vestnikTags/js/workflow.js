// Добавляет кнопку подбора рецензентов в рабочий процесс статьи.
(() => {
    function addButton() {
        const submissionId = new URLSearchParams(location.search)
            .get('workflowSubmissionId');

        if (!submissionId) return;

        if (document.getElementById('vestnik-reviewer-button')) return;

        const nativeButton = [...document.querySelectorAll('button, a')]
            .find(element =>
                element.textContent.trim() === 'Добавить рецензента'
            );

        if (!nativeButton) return;

        const button = document.createElement('a');

        button.id = 'vestnik-reviewer-button';
        button.className = nativeButton.className;
        button.textContent = 'Подбор рецензентов';
        button.style.marginRight = '10px';

        button.href = location.pathname.split('/dashboard/')[0]
            + '/vestnikTags/index?submissionId=' + submissionId;

        nativeButton.before(button);
    }

    function init() {
        new MutationObserver(addButton).observe(document.body, {
            childList: true,
            subtree: true
        });

        addButton();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
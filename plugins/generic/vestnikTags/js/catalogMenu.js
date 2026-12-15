(() => {
    const catalogUrl = new URL(document.currentScript.src)
        .searchParams.get('catalogUrl');

    const queueUrl = new URL(document.currentScript.src).searchParams.get('queueUrl');
    if (!catalogUrl) return;

    function addCatalogLink() {
        if (document.getElementById('vestnik-catalog-menu')) {
            return;
        }

        const menuLink = document.querySelector(
            'a[href$="/manageIssues"]'
        );

        if (!menuLink) return;

        const link = document.createElement('a');

        link.id = 'vestnik-catalog-menu';
        link.className = menuLink.className;
        link.href = catalogUrl;
        link.textContent = 'Справочник тегов';

        menuLink.after(link);
        if (queueUrl) {
            const queue = link.cloneNode();
            queue.id = 'vestnik-board-queue-menu';
            queue.href = queueUrl;
            queue.textContent = 'Нераспределённые статьи';
            link.after(queue);
        }
    }

    function init() {
        new MutationObserver(addCatalogLink).observe(document.body, {
            childList: true,
            subtree: true
        });

        addCatalogLink();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
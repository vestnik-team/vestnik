(() => {
    const catalogUrl = new URL(document.currentScript.src)
        .searchParams.get('catalogUrl');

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
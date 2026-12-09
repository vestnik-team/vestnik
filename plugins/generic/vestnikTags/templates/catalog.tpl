{extends file="layouts/backend.tpl"}

{block name="page"}

<div class="vestnik-catalog">

    <h1>Справочник тегов</h1>

    <p class="catalog-description">
        Управление тематическими тегами и их синонимами.
        Справочник используется для анализа статей и подбора рецензентов.
    </p>

    {if $error}
        <p class="catalog-error" role="alert">
            {$error|escape}
        </p>
    {/if}

    <section class="catalog-section">

        <h2>Добавление нового тега</h2>

        <form method="post"
              action="{url page="vestnikTagsCatalog" op="save"}"
              class="catalog-form">

            <input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
            <input type="hidden" name="id" value="">

            <label>
                Название на русском
                <input name="nameRu" required>
            </label>

            <label>
                Название на английском
                <input name="nameEn" required>
            </label>

            <label>
                Синонимы
                <textarea name="synonyms"
                          placeholder="Через запятую"
                          rows="2"></textarea>
            </label>

            <button type="submit" class="catalog-button primary">
                Добавить
            </button>

        </form>

    </section>

    <section class="catalog-section">

        <h2>Теги ({$tagCount})</h2>

        <div class="catalog-header">
            <span>Название (рус.)</span>
            <span>Название (англ.)</span>
            <span>Синонимы</span>
            <span>Действия</span>
        </div>

        {foreach from=$tags item=tag}

            <form method="post"
                  action="{url page="vestnikTagsCatalog" op="save"}"
                  class="catalog-row">

                <input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
                <input type="hidden" name="id" value="{$tag.id|escape}">

                <input name="nameRu"
                       aria-label="Русское название"
                       value="{$tag.name.ru|escape}"
                       required>

                <input name="nameEn"
                       aria-label="Английское название"
                       value="{$tag.name.en|escape}"
                       required>

                <textarea name="synonyms"
                          aria-label="Синонимы"
                          rows="3">{$tag.synonymsText|escape}</textarea>

                <div class="catalog-actions">

                    <button type="submit" class="catalog-button">
                        Сохранить
                    </button>

                    <button type="submit"
                            class="catalog-button danger"
                            formaction="{url page="vestnikTagsCatalog" op="delete"}"
                            onclick="return confirm('Удалить тег?')">
                        Удалить
                    </button>

                </div>

            </form>

        {/foreach}

    </section>

</div>

{/block}
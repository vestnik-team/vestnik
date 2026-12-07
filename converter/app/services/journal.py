import re
from xml.etree.ElementTree import Element

from app.models import PublicationDetails


SUMMARY_LABELS = {
    "аннотация", "ключевые слова", "финансирование", "благодарности",
    "для цитирования", "abstract", "keywords", "funding", "acknowledgments",
    "acknowledgements", "for citation",
}
DOI = re.compile(r"10\.25205/1818-7900-[0-9xXхХ-]+")
PAGE_PLACEHOLDER = re.compile(r"[xXхХ]{2}\s*[-–—]\s*[xXхХ]{2}")
FIGURE_LABEL = re.compile(r"^(?:Рис\.|Fig\.)\s*\d+", re.IGNORECASE)
TABLE_LABEL = re.compile(r"^(?:Таблица|Table)\s*\d+[.]?$", re.IGNORECASE)
REFERENCE_HEADINGS = {"список литературы", "литература", "references", "bibliography",
                      "список литературы / references", "литература / references"}
REFERENCE_NUMBER = re.compile(r"(?:\d+[.)]|\[\d+\])")
FULL_RUSSIAN_NAME = re.compile(r"^([А-ЯЁ][а-яё-]+) ([А-ЯЁ][а-яё-]+) ([А-ЯЁ][а-яё-]+)$")


def raw(latex: str, *, inline: bool = False) -> dict:
    return {"t": "RawInline" if inline else "RawBlock", "c": ["latex", latex]}


def text_of(node) -> str:
    if isinstance(node, list):
        return "".join(text_of(child) for child in node)
    if not isinstance(node, dict):
        return ""
    kind = node["t"]
    if kind == "Str":
        return node["c"]
    if kind in {"Space", "SoftBreak", "LineBreak"}:
        return " "
    if kind in {"Note", "Image", "RawInline", "RawBlock"}:
        return ""
    return text_of(node.get("c"))


def normalized(text: str) -> str:
    return " ".join(text.split())


def centered_paragraphs(document: Element) -> set[str]:
    word = document.tag.split("}")[0] + "}"
    centered = set()
    for paragraph in document.findall(f"./{word}body/{word}p"):
        align = paragraph.find(f"./{word}pPr/{word}jc")
        if align is None or align.get(f"{word}val") != "center":
            continue
        text = []
        for part in paragraph.iter():
            if part.tag == f"{word}t":
                text.append(part.text or "")
            elif part.tag in {f"{word}tab", f"{word}br", f"{word}cr"}:
                text.append(" ")
        centered.add(normalized("".join(text)))
    return centered


def is_bold_paragraph(block: dict) -> bool:
    return block["t"] in {"Para", "Plain"} and all(
        inline["t"] in {"Strong", "Space", "SoftBreak", "LineBreak"}
        for inline in block["c"]
    )


def wrap(environment: str, blocks: list[dict]) -> list[dict]:
    if not blocks:
        return []
    return [raw(r"\begin{" + environment + "}"), *blocks, raw(r"\end{" + environment + "}")]


def inlines_with_text(text: str) -> list[dict]:
    result = []
    for word in text.split():
        if result:
            result.append({"t": "Space"})
        result.append({"t": "Str", "c": word})
    return result


def title_line(text: str, limit: int = 75) -> str:
    words = text.split()
    line = words[0] if words else ""
    for word in words[1:]:
        if len(line) + len(word) + 1 > limit:
            return line + "…"
        line += " " + word
    return line


def apply_publication(block, publication: PublicationDetails) -> None:
    """Подставляет переданный DOI и диапазон страниц на месте черновых значений."""
    if isinstance(block, list):
        for part in block:
            apply_publication(part, publication)
    elif isinstance(block, dict):
        if block["t"] == "Str":
            text = block["c"]
            if publication.doi:
                text = DOI.sub(publication.doi, text)
            if publication.last_page:
                text = PAGE_PLACEHOLDER.sub(f"{publication.first_page}–{publication.last_page}", text)
            block["c"] = text
        else:
            apply_publication(block.get("c"), publication)


def author_paragraphs(block: dict) -> list[dict]:
    if len(block["c"]) != 1 or block["c"][0]["t"] != "Strong":
        return [block]
    groups = [[]]
    for inline in block["c"][0]["c"]:
        group = groups[-1]
        if group and group[-1]["t"] == "Superscript" and inline == {"t": "Str", "c": ","}:
            groups.append([])
        elif group or inline["t"] != "Space":
            group.append(inline)
    return [{"t": "Para", "c": [{"t": "Strong", "c": group}]} for group in groups if group]


def running_author(block: dict) -> str:
    name = re.sub(r"\d+(?:,\s*\d+)*(?=\s|$)", "", normalized(text_of(block))).strip()
    match = FULL_RUSSIAN_NAME.fullmatch(name)
    if match:
        given, patronymic, family = match.groups()
        return f"{family} {given[0]}. {patronymic[0]}."
    return name


def has_footnote(node) -> bool:
    if isinstance(node, list):
        return any(has_footnote(child) for child in node)
    return isinstance(node, dict) and (node["t"] == "Note" or has_footnote(node.get("c")))


def masthead(blocks: list[dict]) -> tuple[list[dict], list[dict]]:
    end_of_authors = 1
    while end_of_authors < len(blocks) and is_bold_paragraph(blocks[end_of_authors]):
        end_of_authors += 1
    authors = [author for block in blocks[1:end_of_authors] for author in author_paragraphs(block)]
    return [
        *wrap("vestnikTitle", blocks[:1]),
        *wrap("vestnikAuthors", authors),
        *wrap("vestnikAffiliations", blocks[end_of_authors:]),
    ], authors


def summary(blocks: list[dict]) -> list[dict]:
    result = []
    text = []
    for block in blocks:
        if normalized(text_of(block)).casefold() in SUMMARY_LABELS:
            result.extend(wrap("vestnikSummaryText", text))
            text.clear()
            result.extend(wrap("vestnikSummaryLabel", [block]))
        else:
            text.append(block)
    result.extend(wrap("vestnikSummaryText", text))
    return wrap("vestnikSummary", result)


def bibliography(blocks: list[dict], pos: int) -> tuple[list[dict], int]:
    """Подхватывает список Word и записи, пронумерованные вручную."""
    first = blocks[pos]
    if first["t"] == "OrderedList":
        start, items = first["c"][0][0], first["c"][1]
        contents = [raw(rf"\begin{{vestnikBibliography}}[start={start}]")]
        for entry in items:
            contents.extend([raw(r"\item"), *entry])
        contents.append(raw(r"\end{vestnikBibliography}"))
        return contents, pos + 1

    items = []
    end = pos
    while end < len(blocks):
        block = blocks[end]
        if block["t"] not in {"Para", "Plain"} or len(block["c"]) < 3:
            break
        number, space, *entry = block["c"]
        if number["t"] != "Str" or not REFERENCE_NUMBER.fullmatch(number["c"]) or space["t"] != "Space":
            break
        label = str(int(re.search(r"\d+", number["c"])[0])) + "."
        items.extend([raw(rf"\item[{label}]"), {"t": "Para", "c": entry}])
        end += 1
    return wrap("vestnikBibliography", items), end


def format_body(blocks: list[dict], centered: set[str]) -> list[dict]:
    result = []
    pos = 0
    while pos < len(blocks):
        block = blocks[pos]
        text = normalized(text_of(block))
        if (
            text.casefold() in REFERENCE_HEADINGS
            and block["t"] in {"Header", "Para", "Plain"}
            and pos + 1 < len(blocks)
        ):
            entries, end = bibliography(blocks, pos + 1)
            if entries:
                heading = [block] if block["t"] == "Header" else wrap("vestnikSection", [block])
                result.extend([*heading, *entries])
                pos = end
                continue
        if block["t"] in {"Para", "Plain"} and len(block["c"]) == 1 and block["c"][0]["t"] == "Image":
            end = pos + 1
            while end < len(blocks) and FIGURE_LABEL.match(normalized(text_of(blocks[end]))):
                end += 1
            if end > pos + 1:
                result.extend(wrap("vestnikFigure", blocks[pos:end]))
                pos = end
                continue
        if TABLE_LABEL.match(text):
            # Word часто хранит двуязычную подпись четырьмя абзацами перед таблицей.
            # Резервируем место для подписи и первых строк многостраничной таблицы.
            table_pos = None
            for end in range(pos + 1, min(len(blocks), pos + 6)):
                if blocks[end]["t"] == "Table":
                    table_pos = end
                    break
                caption = normalized(text_of(blocks[end]))
                if not TABLE_LABEL.match(caption) and caption not in centered:
                    break
            if table_pos is not None:
                captions = []
                for caption_block in blocks[pos:table_pos]:
                    caption = normalized(text_of(caption_block))
                    style = "vestnikTableLabel" if TABLE_LABEL.match(caption) else "vestnikTableTitle"
                    captions.extend(wrap(style, [caption_block]))
                result.append({
                    "t": "Div",
                    "c": [["", ["vestnik-table-with-captions"], []], [*captions, blocks[table_pos]]],
                })
                pos = table_pos + 1
                continue
            result.extend(wrap("vestnikTableLabel", [block]))
        elif text in centered:
            style = "vestnikSection" if is_bold_paragraph(block) else "vestnikCentered"
            result.extend(wrap(style, [block]))
        else:
            result.append(block)
        pos += 1
    return result


def apply_journal_layout(
    ast: dict, document: Element, publication: PublicationDetails | None, messages: list[str],
    *, semantic: dict | None = None,
) -> bool:
    blocks = ast["blocks"]
    texts = [normalized(text_of(block)) for block in blocks]
    centered = centered_paragraphs(document)

    # Журнальную шапку распознаём по УДК, центрированному блоку Word и метке аннотации.
    udc = next((i for i, text in enumerate(texts[:12]) if re.match(r"УДК(?:\s|:)", text)), None)
    if udc is None:
        return False
    first_abstract = next((i for i in range(udc + 1, len(texts))
                           if texts[i].casefold() in {"аннотация", "abstract"}), None)
    if first_abstract is None:
        return False
    first_title = next((i for i in range(udc + 1, first_abstract) if texts[i] in centered), None)
    if first_title is None or first_abstract - first_title < 2:
        return False
    if not is_bold_paragraph(blocks[first_title]) or not is_bold_paragraph(blocks[first_title + 1]):
        return False

    other_label = "abstract" if texts[first_abstract].casefold() == "аннотация" else "аннотация"
    second_title = second_abstract = next(
        (i for i in range(first_abstract + 1, len(texts)) if texts[i].casefold() == other_label), None
    )
    if second_title is not None:
        while second_title > first_abstract + 1 and texts[second_title - 1] in centered:
            second_title -= 1
        if second_abstract - second_title < 2 or not is_bold_paragraph(blocks[second_title]):
            second_title = second_abstract = None

    summary_start = second_abstract if second_abstract is not None else first_abstract
    body_start = next(
        (i for i in range(summary_start + 1, len(blocks))
         if blocks[i]["t"] == "Header" or (texts[i] in centered and is_bold_paragraph(blocks[i]))),
        len(blocks),
    )
    if body_start == len(blocks):
        return False

    front, authors = masthead(blocks[first_title:first_abstract])
    primary_end = second_title if second_title is not None else body_start
    if semantic is not None:
        meta = semantic["meta"]
        meta["title"] = {"t": "MetaInlines", "c": blocks[first_title]["c"]}
        meta["author"] = {"t": "MetaList", "c": [
            {"t": "MetaInlines", "c": author["c"]} for author in authors
        ]}
        abstract_end = next((i for i in range(first_abstract + 1, primary_end)
                             if texts[i].casefold() in SUMMARY_LABELS), primary_end)
        meta["abstract"] = {"t": "MetaBlocks", "c": blocks[first_abstract + 1:abstract_end]}
        return True
    identification = blocks[:first_title]
    editor_note = "Исправления вносить в данный файл, изменения выделять цветом"
    removed_note = texts[0].casefold().rstrip(".") == editor_note.casefold()
    if removed_note:
        identification = identification[1:]
        messages.append("В журнальном PDF опущена инструкция об оформлении исправлений из начала DOCX.")
    if publication is not None:
        apply_publication(identification, publication)
        for i in range(first_abstract, body_start - 1):
            if texts[i].casefold() in {"для цитирования", "for citation"}:
                apply_publication(blocks[i + 1], publication)

    if len(identification) > 1 and normalized(text_of(identification[0])).casefold() in {
        "научная статья", "research article", "original article",
    }:
        identification = [identification[0], raw(r"\par\vspace{13pt}"), *identification[1:]]

    author_line = title_line(", ".join(running_author(author) for author in authors))
    title = title_line(texts[first_title])
    marks = {"t": "Plain", "c": [
        raw(r"\vestnikMarks{", inline=True),
        *inlines_with_text(author_line),
        raw("}{", inline=True),
        *inlines_with_text(title),
        raw("}", inline=True),
    ]}
    setup = []
    if publication is not None:
        setup.append(raw(
            rf"\vestnikIssue{{{publication.year}}}{{{publication.volume}}}"
            rf"{{{publication.issue}}}{{{publication.first_page}}}"
        ))
        if has_footnote(blocks[:primary_end]):
            setup.append(raw(r"\renewcommand{\vestnikcopyrightlift}{60pt}"))
    output = [*setup, marks, *wrap("vestnikIdentification", identification), *front]
    output.extend(summary(blocks[first_abstract:primary_end]))
    if second_title is not None:
        second_front, _ = masthead(blocks[second_title:second_abstract])
        output.extend([raw(r"\vestnikNextLanguage"), *second_front])
        output.extend(summary(blocks[second_abstract:body_start]))
    output.extend(format_body(blocks[body_start:], centered))
    ast["blocks"] = output
    return True

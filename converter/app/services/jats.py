import json
import re
from pathlib import Path
from urllib.parse import quote, unquote, urlsplit
from xml.etree import ElementTree

from app.models import ArticleMetadata, PublicationDetails
from app.services.docx import pandoc_nodes
from app.services.errors import ConversionError
from app.services.journal import inlines_with_text, normalized, text_of
from app.services.latex import project_file


BIBLIOGRAPHY = re.compile(r"\\(?:bibliography|addbibresource)\s*(?:\[[^\]]*\]\s*)?\{([^{}]+)\}")
MANUAL_BIB = re.compile(r"\\begin\{thebibliography\}\s*\{[^{}]*\}(.*?)\\end\{thebibliography\}", re.S)
BIBITEM = re.compile(r"\\bibitem\s*(?:\[[^\]]*\]\s*)?\{([^{}]+)\}")
GRAPHICSPATH = re.compile(r"\\graphicspath\s*\{((?:\s*\{[^{}]*\}\s*)+)\}")
IMAGE_EXTENSIONS = (".pdf", ".png", ".jpg", ".jpeg", ".eps", ".svg")
REFERENCE_HEADINGS = {"список литературы", "литература", "references", "bibliography"}


def meta_string(value) -> dict:
    return {"t": "MetaString", "c": str(value)}


def meta_inlines(value: str) -> dict:
    return {"t": "MetaInlines", "c": inlines_with_text(value)}


def meta_list(values) -> dict:
    return {"t": "MetaList", "c": list(values)}


def meta_map(**values) -> dict:
    return {"t": "MetaMap", "c": values}


def add_references(ast: dict, refs: list[dict]) -> None:
    if not refs:
        return
    ast["meta"]["references"] = meta_list(refs)
    ast["meta"]["nocite"] = {"t": "MetaInlines", "c": [{
        "t": "Cite", "c": [[{"citationId": "*", "citationPrefix": [], "citationSuffix": [],
                             "citationMode": {"t": "NormalCitation"}, "citationNoteNum": 0, "citationHash": 0}],
                           [{"t": "Str", "c": "@*"}]],
    }]}


def apply_metadata(ast: dict, metadata: ArticleMetadata | None, publication: PublicationDetails | None, log):
    meta = ast["meta"]
    if metadata:
        if metadata.title:
            meta["title"] = meta_inlines(metadata.title)
        if metadata.authors:
            authors = []
            for author in metadata.authors:
                fields = {"given-names": meta_inlines(author.given_names), "surname": meta_inlines(author.surname)}
                if author.affiliation:
                    fields["affiliation"] = meta_list([meta_map(organization=meta_inlines(author.affiliation))])
                authors.append(meta_map(**fields))
            meta["author"] = meta_list(authors)
            meta.pop("affiliation", None)
        if metadata.abstract and metadata.abstract.strip():
            meta["abstract"] = {
                "t": "MetaBlocks", "c": [
                    {"t": "Para", "c": inlines_with_text(paragraph)}
                    for paragraph in re.split(r"\n\s*\n", metadata.abstract.strip())
                ]
            }
        if metadata.keywords:
            meta["tags"] = meta_list(meta_inlines(word) for word in metadata.keywords)
    if publication:
        article = meta.setdefault("article", meta_map())["c"]
        article.update(volume=meta_string(publication.volume), issue=meta_string(publication.issue),
                       fpage=meta_string(publication.first_page))
        if publication.last_page:
            article["lpage"] = meta_string(publication.last_page)
        if publication.doi:
            article["doi"] = meta_string(publication.doi)
        meta["date"] = meta_map(year=meta_string(publication.year))
    elif meta.get("date", {}).get("t") not in {None, "MetaMap"}:
        year = re.search(r"\b(?:19|20)\d{2}\b", text_of(meta["date"]))
        if year:
            meta["date"] = meta_map(year=meta_string(year[0]))
        else:
            meta.pop("date")
    if not meta.get("title", {}).get("c"):
        heading = next((block for block in ast["blocks"] if block["t"] == "Header"), None)
        meta["title"] = meta_inlines(normalized(text_of(heading)) or "Черновик статьи")
        log.write("WARNING: Название для JATS взято из первого заголовка или заменено заглушкой. Проверьте метаданные.\n")


def update_graphics(ast: dict, latex: str, base: Path, root: Path, result_dir: Path, log):
    bases = [base]
    for match in GRAPHICSPATH.finditer(latex):
        for name in re.findall(r"\{([^{}]*)\}", match[1]):
            directory = (base / name).resolve()
            if directory.is_relative_to(root) and directory.is_dir():
                bases.append(directory)
    for node in pandoc_nodes(ast["blocks"]):
        if node.get("t") != "Image":
            continue
        link = node["c"][2]
        parts = urlsplit(link[0])
        if parts.scheme in {"http", "https"}:
            log.write(f"WARNING: JATS содержит ссылку на внешний рисунок {link[0]}\n")
            continue
        name = unquote(link[0])
        candidates = (name,) if Path(name).suffix else tuple(name + ext for ext in ("", *IMAGE_EXTENSIONS))
        image = next((found for name in candidates if (found := project_file(name, tuple(bases), root))), None)
        if image:
            link[0] = quote(image.relative_to(result_dir).as_posix(), safe="/")
        else:
            log.write(f"WARNING: В черновике JATS не найден локальный рисунок {link[0]}\n")


def bibliography_files(latex: str, base: Path, root: Path, log) -> list[Path]:
    files = []
    for match in BIBLIOGRAPHY.finditer(latex):
        for name in match[1].split(","):
            name = name.strip()
            if not name.lower().endswith(".bib"):
                name += ".bib"
            path = project_file(name, (base,), root)
            if path is None:
                log.write(f"WARNING: Для JATS не найден файл библиографии {name}\n")
            elif path not in files:
                files.append(path)
    return files


def manual_bibliography(latex: str, ast: dict) -> list[dict]:
    references = []
    for match in MANUAL_BIB.finditer(latex):
        body = match[1]
        items = list(BIBITEM.finditer(body))
        for index, item in enumerate(items):
            end = items[index + 1].start() if index + 1 < len(items) else len(body)
            title = normalized(body[item.end():end])
            references.append(meta_map(id=meta_string(item[1]), type=meta_string("document"), title=meta_inlines(title)))
    if references:
        ast["blocks"] = [
            block for block in ast["blocks"]
            if not (block["t"] == "Div" and "thebibliography" in block["c"][0][1])
        ]
    return references


def docx_reference_list(ast: dict) -> None:
    blocks = ast["blocks"]
    for index, heading in enumerate(blocks):
        if heading["t"] not in {"Header", "Para"} or normalized(text_of(heading)).casefold() not in REFERENCE_HEADINGS:
            continue
        end = next((i for i in range(index + 1, len(blocks)) if blocks[i]["t"] == "Header"), len(blocks))
        section = blocks[index + 1:end]
        if len(section) == 1 and section[0]["t"] == "OrderedList":
            entries = section[0]["c"][1]
        elif section and all(
            block["t"] == "Para" and re.match(r"^\s*(?:\d+[.)]|\[\d+\])\s", text_of(block))
            for block in section
        ):
            entries = [[block] for block in section]
        else:
            continue
        if any(not entry or any(block["t"] not in {"Plain", "Para"} for block in entry) for entry in entries):
            continue
        refs = []
        for i, entry in enumerate(entries, start=1):
            inlines = []
            for block in entry:
                if inlines:
                    inlines.append({"t": "Space"})
                inlines.extend(block["c"])
            refs.append({"t": "Div", "c": [[f"ref-{i}", [], []], [{"t": "Para", "c": inlines}]]})
        del blocks[index:end]
        title = ElementTree.Element("title")
        title.text = normalized(text_of(heading))
        title_block = {"t": "RawBlock", "c": ["jats", ElementTree.tostring(title, encoding="unicode")]}
        blocks.append({"t": "Div", "c": [["refs", ["references"], []], [title_block, *refs]]})
        return


def finish_xml(path: Path, language: str | None, log) -> None:
    xml = path.read_text(encoding="utf-8")
    if language:
        xml = xml.replace("<article ", f'<article xml:lang="{language}" ', 1)
        path.write_text(xml, encoding="utf-8")
    try:
        article = ElementTree.fromstring(xml)
    except ElementTree.ParseError as error:
        raise ConversionError("Pandoc создал некорректный XML. Подробности в журнале обработки") from error
    if article.tag != "article" or article.find("./front/article-meta/title-group/article-title") is None:
        raise ConversionError("В JATS XML отсутствует структура статьи или её название")
    body = article.find("body")
    if body is None or not list(body):
        raise ConversionError("Pandoc не смог извлечь основной текст статьи для JATS")
    log.write("INFO: Проверены синтаксис XML и основные элементы JATS Publishing 1.2.\n")

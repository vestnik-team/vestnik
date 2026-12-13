import json
import re
from collections import Counter
from pathlib import Path
from xml.etree import ElementTree
from zipfile import ZipFile

from app.models import PublicationDetails
from app.services.equations import format_numbered_equations, repair_word_math, use_pdf_symbol_fonts
from app.services.journal import apply_journal_layout
from app.services.tables import format_tables, mark_word_grids

WORD_NS = "http://schemas.openxmlformats.org/wordprocessingml/2006/main"
MATH_NS = "http://schemas.openxmlformats.org/officeDocument/2006/math"
OFFICE_NS = "urn:schemas-microsoft-com:office:office"
DRAWING_NS = "http://schemas.openxmlformats.org/drawingml/2006/main"
VML_NS = "urn:schemas-microsoft-com:vml"
FIGURE_FORMATS = {".jpeg", ".jpg", ".pdf", ".png"}
# Unicode-math уже выводит прописные греческие команды прямо в стиле TeX.
LOWERCASE_GREEK = re.compile(
    r"\\(alpha|beta|gamma|delta|epsilon|varepsilon|zeta|eta|theta|vartheta|"
    r"iota|kappa|varkappa|lambda|mu|nu|xi|pi|varpi|rho|varrho|sigma|"
    r"varsigma|tau|upsilon|phi|varphi|chi|psi|omega)(?![A-Za-z])"
)
MATH_MARKERS = {
    # Word хранит биномиальный коэффициент как дробь без черты.
    "f": ("дроби", re.compile(r"\\(?:[dt]?(?:frac|binom))\b")),
    "rad": ("корни", re.compile(r"\\sqrt\b")),
    "m": ("матрицы", re.compile(r"\\begin\{(?:[pbBvV]?matrix|smallmatrix|array)\}")),
    "bar": ("черты над и под выражением", re.compile(r"\\(?:bar|overline|underline)\b")),
    "nary": ("суммы, произведения и интегралы", re.compile(
        r"\\(?:sum|prod|coprod|i{1,4}nt|oint|oiint|oiiint|big[a-z]+)(?![A-Za-z])"
    )),
    "sSub": ("нижние индексы", re.compile(r"(?<!\\)_")),
    "sSup": ("верхние индексы", re.compile(r"(?<!\\)\^")),
}


class DocxContentError(ValueError):
    pass


def pandoc_nodes(value):
    """Обходит AST Pandoc, в том числе ячейки таблиц и сноски."""
    if isinstance(value, dict):
        yield value
        for child in value.values():
            yield from pandoc_nodes(child)
    elif isinstance(value, list):
        for child in value:
            yield from pandoc_nodes(child)


def prepare_docx_ast(
    source: Path, ast_path: Path, log_file: Path, result_dir: Path,
    publication: PublicationDetails | None = None,
    jats_ast_path: Path | None = None,
) -> tuple[str, bool]:
    """Готовит рисунки для XeLaTeX и отмечает возможные потери формул."""
    ast = json.loads(ast_path.read_text(encoding="utf-8"))
    math = []
    image_count = 0
    warnings = []
    media_dir = (result_dir / "media").resolve()
    raster_previews = {}
    for node in pandoc_nodes(ast):
        if node.get("t") == "Math":
            # Word может вернуть диакритику и основание в одном текстовом фрагменте.
            node["c"][1] = repair_word_math(node["c"][1])
            math.append(node["c"][1])
        elif node.get("t") == "Image":
            image_count += 1
            target = node["c"][2]
            image_path = (result_dir / target[0]).resolve()
            if not image_path.is_relative_to(media_dir) or not image_path.is_file():
                raise DocxContentError("Не удалось получить изображение из DOCX. Проверьте вложенные рисунки.")
            if image_path.suffix.lower() in {".tif", ".tiff"}:
                if image_path not in raster_previews:
                    raster_previews[image_path] = tiff_preview(image_path, warnings)
                target[0] = raster_previews[image_path].relative_to(result_dir).as_posix()
            elif image_path.suffix.lower() not in FIGURE_FORMATS:
                raise DocxContentError(
                    f"Формат вложенного изображения {image_path.suffix or 'без расширения'} "
                    "требует представления PNG, JPEG, TIFF или PDF внутри DOCX."
                )

    counts = Counter()
    source_images = 0
    with ZipFile(source) as archive:
        main = ElementTree.fromstring(archive.read("word/document.xml"))
        styles = (ElementTree.fromstring(archive.read("word/styles.xml"))
                  if "word/styles.xml" in archive.namelist() else None)
        for part in ("word/document.xml", "word/footnotes.xml", "word/endnotes.xml"):
            if part not in archive.namelist():
                continue
            root = main if part == "word/document.xml" else ElementTree.fromstring(archive.read(part))
            source_images += len(root.findall(f".//{{{DRAWING_NS}}}blip"))
            source_images += len(root.findall(f".//{{{VML_NS}}}imagedata"))
            for formula in root.iter(f"{{{MATH_NS}}}oMath"):
                counts.update(
                    node.tag.removeprefix(f"{{{MATH_NS}}}")
                    for node in formula.iter()
                    if node.tag.startswith(f"{{{MATH_NS}}}")
                )
            ole = root.iter(f"{{{OFFICE_NS}}}OLEObject")
            if any(obj.get("ProgID", "").lower().startswith("equation") for obj in ole):
                warnings.append("Обнаружено уравнение MathType/OLE. Проверьте изображение и редактируемость формулы.")

    if source_images > image_count:
        warnings.append(
            f"Возможно пропущен рисунок: Word — {source_images}, "
            f"Pandoc — {image_count}. Сверьте рисунки с оригиналом."
        )
    nonempty_math = [formula for formula in math if formula.strip()]
    if counts["oMath"] != len(nonempty_math):
        warnings.append(
            f"Количество формул различается: Word — {counts['oMath']}, "
            f"Pandoc — {len(nonempty_math)}. Проверьте формулы по оригиналу."
        )
    for tag, (label, pattern) in MATH_MARKERS.items():
        count = counts[tag]
        if tag in {"sSub", "sSup"}:
            count += counts["sSubSup"]
        converted = sum(len(pattern.findall(formula)) for formula in nonempty_math)
        if converted < count:
            warnings.append(
                f"Возможно потеряно оформление формул ({label}): Word — {count}, Pandoc — {converted}."
            )
    messages = []
    semantic = {"pandoc-api-version": ast.get("pandoc-api-version"), "meta": dict(ast.get("meta", {})),
                "blocks": ast["blocks"]}
    if jats_ast_path is not None:
        apply_journal_layout({"blocks": ast["blocks"]}, main, None, [], semantic=semantic)
        jats_ast_path.write_text(json.dumps(semantic, ensure_ascii=False), encoding="utf-8")
    for node in pandoc_nodes(ast):
        if node.get("t") == "Math":
            node["c"][1] = LOWERCASE_GREEK.sub(r"\\symup{\g<0>}", node["c"][1])
    mark_word_grids(ast["blocks"], main, styles, WORD_NS)
    journal_layout = apply_journal_layout(ast, main, publication, messages)
    blocks, numbered_equations = format_numbered_equations(ast["blocks"])
    ast["blocks"] = format_tables(blocks, pandoc_nodes)
    use_pdf_symbol_fonts(ast["blocks"])
    if numbered_equations:
        messages.append(f"Отдельные формулы с номерами из DOCX: {numbered_equations}.")
    if publication is not None and not journal_layout:
        warnings.append("Данные выпуска переданы, но структуру журнальной шапки в DOCX распознать не удалось.")
    if warnings or messages:
        with log_file.open("a", encoding="utf-8") as log:
            for warning in warnings:
                log.write(f"WARNING: {warning}\n")
            for message in messages:
                log.write(f"INFO: {message}\n")
    ast_path.write_text(json.dumps(ast, ensure_ascii=False), encoding="utf-8")
    text = " ".join(node.text or "" for node in main.iter(f"{{{WORD_NS}}}t"))
    russian = len(re.findall(r"[А-Яа-яЁё]", text))
    latin = len(re.findall(r"[A-Za-z]", text))
    language = "ru-RU" if russian and russian >= latin else "en-US"
    return language, journal_layout


def tiff_preview(path: Path, warnings: list[str]) -> Path:
    from PIL import Image, ImageOps

    preview = path.with_suffix(path.suffix + ".preview.png")
    try:
        with Image.open(path) as image:
            if image.n_frames > 1:
                warnings.append(f"{path.name}: в PDF взята первая страница TIFF, оригинал сохранён в ZIP.")
            frame = ImageOps.exif_transpose(image)
            if frame.mode not in {"1", "L", "LA", "P", "RGB", "RGBA", "I;16"}:
                frame = frame.convert("RGB")
            frame.save(preview, format="PNG")
    except (OSError, Image.DecompressionBombError) as error:
        raise DocxContentError(f"Не удалось подготовить рисунок TIFF ({path.name}).") from error
    return preview

import re
import shutil
import stat
from pathlib import Path, PurePosixPath
from zipfile import BadZipFile, ZipFile

from app.services.errors import ConversionError


MAX_PROJECT_BYTES = 100 * 1024 * 1024
MAX_PROJECT_ENTRIES = 512
MAX_TEX_BYTES = 20 * 1024 * 1024
DOCUMENT_CLASS = re.compile(r"\\documentclass\s*(?:\[|\{)")
COMMENT = re.compile(r"(?m)((?<!\\)(?:\\\\)*)%[^\n]*")
LITERAL_INCLUDE = re.compile(
    r"\\(?:input|include|subfile)(?![A-Za-z@])\s*(?:\{([^{}\n]+)\}|([^\s\\{}%]+))"
)
AUX_INCLUDE = re.compile(r"\\@input\{([^{}\r\n]+\.aux)\}")
AUX_CITATION = re.compile(r"\\citation\{\s*[^},\s]")


def read_tex(path: Path) -> str:
    if path.stat().st_size > MAX_TEX_BYTES:
        raise ConversionError("Файл LaTeX слишком велик")
    try:
        return path.read_text(encoding="utf-8-sig")
    except UnicodeDecodeError as error:
        raise ConversionError(f"Сохраните LaTeX-файл {path.name} в UTF-8") from error


def without_comments(text: str) -> str:
    return COMMENT.sub(r"\1", text)


def unpack_latex_project(source: Path, project: Path) -> Path:
    try:
        with ZipFile(source) as archive:
            entries = archive.infolist()
            if len(entries) > MAX_PROJECT_ENTRIES or sum(e.file_size for e in entries) > MAX_PROJECT_BYTES:
                raise ConversionError("Превышен лимит LaTeX-проекта: 512 записей или 100 МиБ после распаковки")
            seen = set()
            tex_files = []
            for entry in entries:
                path = PurePosixPath(entry.filename)
                file_type = stat.S_IFMT(entry.external_attr >> 16)
                if (
                    not path.parts or path.is_absolute() or ".." in path.parts
                    or "\\" in entry.filename or ":" in entry.filename
                    or file_type not in {0, stat.S_IFREG, stat.S_IFDIR}
                    or entry.flag_bits & 1
                ):
                    raise ConversionError("ZIP содержит недопустимый путь или тип файла")
                normalized = path.as_posix().casefold()
                if normalized in seen:
                    raise ConversionError("ZIP содержит повторяющийся путь")
                seen.add(normalized)

                target = project.joinpath(*path.parts)
                if entry.is_dir():
                    target.mkdir(parents=True, exist_ok=True)
                    continue
                target.parent.mkdir(parents=True, exist_ok=True)
                with archive.open(entry) as stream, target.open("xb") as output:
                    shutil.copyfileobj(stream, output)
                if (
                    target.suffix.lower() == ".tex"
                    and "__MACOSX" not in path.parts
                    and DOCUMENT_CLASS.search(without_comments(read_tex(target)))
                ):
                    tex_files.append(target)
    except (BadZipFile, OSError, NotImplementedError, RuntimeError, ValueError) as error:
        if isinstance(error, ConversionError):
            raise
        raise ConversionError("Не удалось распаковать LaTeX-проект. Проверьте ZIP-архив") from error

    if len(tex_files) != 1:
        if not tex_files:
            raise ConversionError(r"В ZIP не найден главный TEX-файл с \documentclass")
        candidates = ", ".join(path.relative_to(project).as_posix() for path in tex_files[:8])
        raise ConversionError(r"В ZIP найдено несколько TEX-файлов с \documentclass: " + candidates)
    return tex_files[0]


def project_file(raw_path: str, bases: tuple[Path, ...], root: Path) -> Path | None:
    relative = PurePosixPath(raw_path)
    if relative.is_absolute() or "\\" in raw_path or ":" in raw_path:
        return None
    for base in bases:
        path = (base / relative).resolve()
        if path.is_relative_to(root) and path.is_file():
            return path
    return None


def aux_has_citations(aux: Path) -> bool:
    """Follow the .aux files BibTeX reads, including those from LaTeX's \\include."""
    cwd = aux.parent
    pending = [aux]
    seen = set()
    while pending:
        path = pending.pop()
        if path in seen:
            continue
        seen.add(path)
        with path.open(encoding="utf-8", errors="replace") as stream:
            for line in stream:
                if AUX_CITATION.match(line):
                    return True
                include = AUX_INCLUDE.match(line)
                if include:
                    child = project_file(include[1], (cwd,), cwd)
                    if child is not None and child not in seen:
                        pending.append(child)
    return False


def latex_for_pandoc(entry: Path, root: Path, log) -> str:
    """Разрешает буквальные локальные включения перед запуском Pandoc в песочнице."""
    remaining = MAX_TEX_BYTES
    count = 0

    def expand(path: Path, stack: tuple[Path, ...]) -> str:
        nonlocal remaining, count
        if path in stack or len(stack) >= 32:
            raise ConversionError("Обнаружено циклическое или слишком глубокое включение LaTeX")
        remaining -= path.stat().st_size
        count += 1
        if remaining < 0 or count > MAX_PROJECT_ENTRIES:
            raise ConversionError("Превышен лимит подключаемых TEX-файлов")

        def replace(match: re.Match) -> str:
            name = (match[1] or match[2]).strip()
            if not PurePosixPath(name).suffix:
                name += ".tex"
            included = project_file(name, (entry.parent, path.parent), root)
            if included is None:
                log.write(f"WARNING: JATS не смог прочитать подключаемый TEX-файл {name}\n")
                return match[0]
            return "\n" + expand(included, (*stack, path)) + "\n"

        return LITERAL_INCLUDE.sub(replace, without_comments(read_tex(path)))

    return expand(entry, ())

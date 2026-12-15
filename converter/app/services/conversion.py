import json
import os
import re
import shutil
import signal
import subprocess
import sys
from contextlib import suppress
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import BadZipFile, ZIP_DEFLATED, ZipFile

from app.config import settings
from app.models import ArticleMetadata, PublicationDetails
from app.services import jats
from app.services.docx import DocxContentError, pandoc_nodes, prepare_docx_ast
from app.services.errors import ConversionError
from app.services.latex import aux_has_citations, latex_for_pandoc, read_tex, unpack_latex_project


STORAGE_DIR = Path(settings.storage_dir).resolve()
RESULTS_DIR = STORAGE_DIR / "results"
TIMEOUT_SECONDS = 180
JOB_TIMEOUT_SECONDS = 9 * TIMEOUT_SECONDS + 60
RESULT_FILES = ("article.tex", "article.pdf", "log.txt")
MANUSCRIPT_HEADER = Path(__file__).with_name("manuscript-header.tex")
JOURNAL_HEADER = Path(__file__).with_name("journal-header.tex")
TEX_SANDBOX = Path(__file__).with_name("tex_sandbox.py")


def build_result_archive(result_dir: Path, *, include_media: bool, require_xml: bool = False) -> Path:
    """Публикует ZIP атомарно, сохраняя относительные пути к ресурсам."""
    files = [result_dir / name for name in RESULT_FILES]
    xml_file = result_dir / "article.xml"
    if require_xml or xml_file.is_file():
        files.append(xml_file)
    for path in files:
        if path.is_symlink() or not path.is_file():
            raise FileNotFoundError(path.name)

    directories = ("media", "project") if include_media else ("project",)
    for name in directories:
        directory = result_dir / name
        if directory.is_dir() and not directory.is_symlink():
            files.extend(path for path in sorted(directory.rglob("*")) if path.is_file() and not path.is_symlink())

    archive_path = result_dir / "article.zip"
    with TemporaryDirectory(dir=result_dir) as temp_dir:
        temp_archive = Path(temp_dir) / archive_path.name
        with ZipFile(temp_archive, "w", compression=ZIP_DEFLATED) as archive:
            for path in files:
                archive.write(path, path.relative_to(result_dir).as_posix())
        temp_archive.replace(archive_path)
    return archive_path


def run_command(
    command: list[str], log_file: Path, cwd: Path,
    *, timeout: int = TIMEOUT_SECONDS, tex_work: Path | None = None,
) -> None:
    """Записывает диагностический вывод и ограничивает время внешнего процесса."""
    with log_file.open("a", encoding="utf-8") as log:
        log.write(f"\n$ {subprocess.list2cmdline(command)}\nWorking directory: {cwd}\n")
        log.flush()
        offset = log.tell()
        arguments = command
        env = None
        if tex_work is not None:
            executable = shutil.which(command[0], path=os.defpath)
            if executable is None:
                raise ConversionError(f"Инструмент {command[0]} отсутствует на воркере")
            arguments = [
                sys.executable, str(TEX_SANDBOX), str(tex_work), str(os.getpid()), str(settings.tex_memory_mb),
                executable, *command[1:],
            ]
            env = {
                "PATH": os.defpath, "HOME": str(tex_work), "TMPDIR": str(tex_work), "LANG": "C.UTF-8",
                "openin_any": "p", "openout_any": "p",
            }
        try:
            with subprocess.Popen(
                arguments, cwd=cwd, env=env, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
                start_new_session=True,
            ) as process:
                try:
                    returncode = process.wait(timeout=timeout)
                except BaseException:
                    with suppress(ProcessLookupError):
                        os.killpg(process.pid, signal.SIGKILL)
                    process.wait()
                    raise
        except subprocess.TimeoutExpired as error:
            log.write(f"ERROR: {command[0]} превысил лимит {timeout} с. Группа процессов завершена.\n")
            raise ConversionError(f"Превышено время выполнения {command[0]}") from error
        except FileNotFoundError as error:
            raise ConversionError(f"Инструмент {command[0]} отсутствует на воркере") from error

    if returncode == 0:
        return

    with log_file.open("rb") as log:
        end = log.seek(0, os.SEEK_END)
        log.seek(max(offset, end - 32768))
        output = log.read().decode("utf-8", errors="replace")
    if tex_work is not None and returncode == 125 and "Sandbox setup failed:" in output:
        raise ConversionError("Не удалось включить изоляцию LaTeX. Подробности в логе")
    if command[0] == "xelatex":
        missing = re.search(r"(?:LaTeX Error: File |I can't find file )['\x60]([^'\r\n]{1,200})'", output)
        if missing:
            name = missing[1]
            if name.endswith((".sty", ".cls")):
                raise ConversionError(f"Отсутствует пакет или класс LaTeX: {name}")
            raise ConversionError(f"Не найден файл LaTeX-проекта: {name}")
        if "Undefined control sequence" in output:
            raise ConversionError("Обнаружена неизвестная команда LaTeX. Имя команды и строка указаны в логе")
    raise ConversionError(f"{command[0]} не смог обработать документ (код {returncode}). Подробности в логе")


def convert_docx(source: Path, result_dir: Path, work: Path, log_file: Path,
                 publication: PublicationDetails | None) -> tuple[Path, str]:
    ast_path, semantic_path = work / "docx.json", work / "document.json"
    run_command(
        ["pandoc", str(source), "--from=docx", "--to=json", "--track-changes=accept",
         "--extract-media=media", f"--output={ast_path}"], log_file, cwd=result_dir,
    )
    try:
        language, journal_layout = prepare_docx_ast(source, ast_path, log_file, result_dir, publication, semantic_path)
    except (DocxContentError, BadZipFile, KeyError) as error:
        raise ConversionError(f"Не удалось обработать содержимое DOCX: {error}") from error
    layout = ["--variable=geometry:margin=2.54cm"]
    if journal_layout:
        layout = [
            f"--include-in-header={JOURNAL_HEADER}", "--variable=classoption:twoside",
        ]
    run_command(
        ["pandoc", str(ast_path), "--from=json", "--to=latex", "--standalone", "--output=article.tex",
         f"--include-in-header={MANUSCRIPT_HEADER}", f"--metadata=lang:{language}", "--variable=papersize:a4",
         "--variable=fontsize:11pt", *layout, "--variable=indent:true", "--variable=mainfont:Liberation Serif",
         "--variable=sansfont:Liberation Sans", "--variable=monofont:DejaVu Sans Mono",
         "--variable=mathfont:Latin Modern Math"], log_file, cwd=result_dir,
    )
    return semantic_path, language


def latex_ast(entry: Path, root: Path, result_dir: Path, work: Path, log_file: Path) -> Path:
    flat = work / "flattened.tex"
    with log_file.open("a", encoding="utf-8") as log:
        text = latex_for_pandoc(entry, root, log)
        bib_files = jats.bibliography_files(text, entry.parent, root, log)
    flat.write_text(text, encoding="utf-8")
    semantic_path = work / "document.json"
    run_command(
        ["pandoc", "--sandbox", "--from=latex+raw_tex", "--to=json", str(flat), f"--output={semantic_path}"],
        log_file, cwd=entry.parent,
    )
    ast = json.loads(semantic_path.read_text(encoding="utf-8"))
    ast["meta"].pop("bibliography", None)
    refs = jats.manual_bibliography(text, ast)
    if bib_files:
        bib_ast = work / "bibliography.json"
        run_command(
            ["pandoc", "--sandbox", "--from=biblatex", "--to=json", *(str(path) for path in bib_files),
             f"--output={bib_ast}"], log_file, cwd=entry.parent,
        )
        bib_meta = json.loads(bib_ast.read_text(encoding="utf-8"))["meta"]
        refs.extend(bib_meta.get("references", {}).get("c", []))
    jats.add_references(ast, refs)
    with log_file.open("a", encoding="utf-8") as log:
        jats.update_graphics(ast, text, entry.parent, root, result_dir, log)
        raw = [node["c"][1] for node in pandoc_nodes(ast["blocks"])
               if node.get("t") in {"RawBlock", "RawInline"} and node["c"][0] == "latex"]
        if raw:
            sample = ", ".join(normalize_raw(cmd) for cmd in dict.fromkeys(raw[:12]))
            log.write(f"WARNING: В JATS могут пропасть необработанные команды LaTeX: {sample}\n")
    semantic_path.write_text(json.dumps(ast, ensure_ascii=False), encoding="utf-8")
    return semantic_path


def normalize_raw(command: str) -> str:
    return " ".join(command.split())[:120]


def write_jats(ast_path: Path, result_dir: Path, log_file: Path, metadata: ArticleMetadata | None,
               publication: PublicationDetails | None, language: str | None, *, is_docx: bool) -> None:
    ast = json.loads(ast_path.read_text(encoding="utf-8"))
    with log_file.open("a", encoding="utf-8") as log:
        jats.apply_metadata(ast, metadata, publication, log)
    if is_docx:
        jats.docx_reference_list(ast)
    ast_path.write_text(json.dumps(ast, ensure_ascii=False), encoding="utf-8")
    xml_file = result_dir / "article.xml"
    citeproc = ["--citeproc"] if ast["meta"].get("references") else []
    run_command(
        ["pandoc", "--sandbox", "--from=json", "--to=jats_publishing", "--standalone", "--math-method=mathml",
         "--wrap=none",
         *citeproc, str(ast_path), f"--output={xml_file}"], log_file, cwd=result_dir,
    )
    with log_file.open("a", encoding="utf-8") as log:
        jats.finish_xml(xml_file, (metadata.language if metadata and metadata.language else language), log)


def pdf_metadata(metadata: ArticleMetadata | None, publication: PublicationDetails | None) -> str:
    fields = {}
    if metadata:
        fields.update(Title=metadata.title, Author="; ".join(f"{a.given_names} {a.surname}" for a in metadata.authors),
                      Subject=metadata.abstract, Keywords=", ".join(metadata.keywords))
    if publication:
        issue = f"{publication.year}, {publication.volume}({publication.issue}), {publication.first_page}"
        if publication.last_page:
            issue += f"–{publication.last_page}"
        if publication.doi:
            issue += f", DOI {publication.doi}"
        fields["Subject"] = "\n".join(filter(None, [fields.get("Subject"), issue]))
    values = " ".join(f"/{key} <FEFF{value.encode('utf-16-be').hex()}>" for key, value in fields.items() if value)
    return "\\AddToHook{shipout/firstpage}{\\special{pdf:docinfo << " + values + " >>}}\n" if values else ""


def compile_pdf(entry: Path, tex_root: Path, work: Path, result_dir: Path, log_file: Path,
                metadata: ArticleMetadata | None, publication: PublicationDetails | None) -> None:
    build = work / "build"
    build.mkdir()
    relative_entry = entry.relative_to(tex_root)
    if tex_root != result_dir:
        shutil.copytree(tex_root, build, dirs_exist_ok=True)
    else:
        if (tex_root / "media").is_dir():
            shutil.copytree(tex_root / "media", build / "media")
        shutil.copy2(entry, build / relative_entry)

    build_entry = build / relative_entry
    header = pdf_metadata(metadata, publication)
    if header:
        build_entry.write_text(header + read_tex(build_entry), encoding="utf-8")
    latex = ["xelatex", "-no-pdf", "-interaction=nonstopmode", "-halt-on-error", "-no-shell-escape",
             "-jobname=article", "-output-directory", ".", f"./{build_entry.name}"]
    cwd = build_entry.parent

    def compile_step(command: list[str]) -> None:
        run_command(command, log_file, cwd, timeout=settings.tex_timeout_seconds, tex_work=build)

    compile_step(latex)
    aux = cwd / "article.aux"
    if (cwd / "article.bcf").is_file():
        compile_step(["biber", "--validate-datamodel", "article"])
        compile_step(latex)
    elif aux.is_file() and r"\bibdata{" in aux.read_text(encoding="utf-8", errors="replace"):
        if aux_has_citations(aux):
            compile_step(["bibtex", "article"])
            compile_step(latex)
        else:
            with log_file.open("a", encoding="utf-8") as log:
                log.write("WARNING: Библиография подключена, но цитат нет. Запуск BibTeX пропущен.\n")
    compile_step(latex)
    compile_step(["xdvipdfmx", "-o", "article.pdf", "article.xdv"])
    pdf = cwd / "article.pdf"
    if not pdf.is_file():
        raise ConversionError("Не удалось создать PDF из результата XeLaTeX")
    shutil.copyfile(pdf, result_dir / "article.pdf")


def convert_document(job_id: str, file_path: str, publication: PublicationDetails | None = None,
                     metadata: ArticleMetadata | None = None) -> dict:
    source = Path(file_path).resolve()
    extension = source.suffix.lower()
    result_dir = RESULTS_DIR / job_id
    result_dir.mkdir(parents=True, exist_ok=True)
    tex_file, log_file = result_dir / "article.tex", result_dir / "log.txt"
    log_file.write_text(
        f"Job: {job_id}\nInput: {source.name}\nINFO: Результаты предназначены для проверки как черновики.\n",
        encoding="utf-8",
    )

    try:
        if not source.is_file():
            raise ConversionError("Загруженный файл не найден")
        with TemporaryDirectory(prefix="vestnik-tex-") as tmp:
            work = Path(tmp)
            staging = work / "output"
            staging.mkdir()
            language = None
            tex_root = staging
            staged_tex = staging / tex_file.name
            if extension == ".docx":
                ast_path, language = convert_docx(source, staging, work, log_file, publication)
                entry = staged_tex
            else:
                if extension == ".zip":
                    tex_root = staging / "project"
                    tex_root.mkdir()
                    entry = unpack_latex_project(source, tex_root)
                    with log_file.open("a", encoding="utf-8") as log:
                        log.write(f"INFO: Главный файл LaTeX: {entry.relative_to(staging).as_posix()}\n")
                elif extension == ".tex":
                    entry = staged_tex
                    shutil.copyfile(source, staged_tex)
                else:
                    raise ConversionError("Поддерживаются файлы DOCX, TEX и ZIP с LaTeX-проектом")
                if extension == ".zip":
                    shutil.copyfile(entry, staged_tex)
                ast_path = latex_ast(entry, tex_root, staging, work, log_file)

            compile_pdf(entry, tex_root, work, staging, log_file, metadata, publication)
            write_jats(ast_path, staging, log_file, metadata, publication, language, is_docx=extension == ".docx")
            for path in staging.iterdir():
                shutil.move(path, result_dir / path.name)

        archive_path = build_result_archive(result_dir, include_media=extension == ".docx", require_xml=True)
        return {
            "job_id": job_id, "status": "done", "tex_path": str(tex_file),
            "pdf_path": str(result_dir / "article.pdf"), "xml_path": str(result_dir / "article.xml"),
            "log_path": str(log_file), "archive_path": str(archive_path),
        }
    except Exception as error:
        with log_file.open("a", encoding="utf-8") as log:
            log.write(f"\nERROR: {error}\n")
        raise


import os
import shutil
import subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZIP_DEFLATED, ZipFile

from app.config import settings
from app.models import PublicationDetails
from app.services.docx import DocxContentError, prepare_docx_ast


STORAGE_DIR = Path(settings.storage_dir).resolve()
RESULTS_DIR = STORAGE_DIR / "results"
TIMEOUT_SECONDS = 180
JOB_TIMEOUT_SECONDS = 4 * TIMEOUT_SECONDS + 60
RESULT_FILES = ("article.tex", "article.pdf", "log.txt")
MANUSCRIPT_HEADER = Path(__file__).with_name("manuscript-header.tex")
JOURNAL_HEADER = Path(__file__).with_name("journal-header.tex")


class ConversionError(RuntimeError):
    """Ошибка конвертации с сообщением, которое можно показать клиенту."""


def build_result_archive(result_dir: Path, *, include_media: bool) -> Path:
    """Публикует ZIP атомарно, сохраняя относительные пути к изображениям."""
    files = [result_dir / name for name in RESULT_FILES]
    for path in files:
        if path.is_symlink() or not path.is_file():
            raise FileNotFoundError(path.name)

    media_dir = result_dir / "media"
    if include_media and media_dir.is_dir() and not media_dir.is_symlink():
        files.extend(
            path for path in sorted(media_dir.rglob("*"))
            if not path.is_symlink() and path.is_file()
        )

    archive_path = result_dir / "article.zip"
    with TemporaryDirectory(dir=result_dir) as temp_dir:
        temp_archive = Path(temp_dir) / archive_path.name
        with ZipFile(temp_archive, "w", compression=ZIP_DEFLATED) as archive:
            for path in files:
                archive.write(path, path.relative_to(result_dir).as_posix())
        temp_archive.replace(archive_path)
    return archive_path


def run_command(
    command: list[str],
    log_file: Path,
    cwd: Path,
    env: dict[str, str] | None = None,
) -> None:
    """Выполняет внешнюю команду и записывает вывод в лог."""
    with log_file.open("a", encoding="utf-8") as log:
        log.write(f"\n$ {' '.join(command)}\n")
        log.write(f"Working directory: {cwd}\n")
        log.flush()

        try:
            result = subprocess.run(
                command,
                cwd=cwd,
                env=env,
                stdout=log,
                stderr=subprocess.STDOUT,
                timeout=TIMEOUT_SECONDS,
                check=False,
            )
        except subprocess.TimeoutExpired as error:
            log.write("ERROR: command timed out\n")
            raise ConversionError(f"Превышено время выполнения {command[0]}") from error

        if result.returncode != 0:
            raise ConversionError(f"{command[0]} не смог обработать документ (код {result.returncode})")


def convert_document(job_id: str, file_path: str, publication: PublicationDetails | None = None) -> dict:
    """Преобразует DOCX или TEX в LaTeX и PDF."""
    source = Path(file_path).resolve()

    extension = source.suffix.lower()

    result_dir = RESULTS_DIR / job_id
    result_dir.mkdir(parents=True, exist_ok=True)

    tex_file = result_dir / "article.tex"
    pdf_file = result_dir / "article.pdf"
    log_file = result_dir / "log.txt"

    log_file.write_text(
        f"Job: {job_id}\nInput: {source}\n",
        encoding="utf-8",
    )

    try:
        if not source.is_file():
            raise FileNotFoundError(f"Файл не найден: {source}")
        if extension not in {".docx", ".tex"}:
            raise ValueError("Поддерживаются только DOCX и TEX")

        if extension == ".docx":
            with TemporaryDirectory(dir=result_dir) as temp_dir:
                ast_path = Path(temp_dir) / "article.json"
                run_command(
                    [
                        "pandoc",
                        str(source),
                        "--from=docx",
                        "--to=json",
                        "--extract-media=media",
                        f"--output={ast_path}",
                    ],
                    log_file,
                    cwd=result_dir,
                )
                try:
                    language, journal_layout = prepare_docx_ast(
                        source, ast_path, log_file, result_dir, publication
                    )
                except DocxContentError as error:
                    raise ConversionError(str(error)) from error
                layout = ["--variable=geometry:margin=2.54cm"]
                if journal_layout:
                    layout = [
                        f"--include-in-header={JOURNAL_HEADER}",
                        "--variable=classoption:twoside",
                        "--variable=geometry:inner=22mm,outer=32mm,top=29mm,bottom=32mm,"
                        "headheight=13pt,headsep=15pt,footskip=16pt",
                    ]
                run_command(
                    [
                        "pandoc",
                        str(ast_path),
                        "--from=json",
                        "--to=latex",
                        "--standalone",
                        "--output=article.tex",
                        f"--include-in-header={MANUSCRIPT_HEADER}",
                        f"--metadata=lang:{language}",
                        "--variable=papersize:a4",
                        "--variable=fontsize:11pt",
                        *layout,
                        "--variable=indent:true",
                        "--variable=mainfont:Liberation Serif",
                        "--variable=sansfont:Liberation Sans",
                        "--variable=monofont:DejaVu Sans Mono",
                        "--variable=mathfont:Latin Modern Math",
                    ],
                    log_file,
                    cwd=result_dir,
                )
        else:
            shutil.copy2(source, tex_file)

        # Два прохода XeLaTeX нужны для разрешения ссылок и нумерации.
        tex_env = {**os.environ, "openin_any": "p", "openout_any": "p"}
        for _ in range(2):
            run_command(
                [
                    "xelatex",
                    "-interaction=nonstopmode",
                    "-halt-on-error",
                    "-no-shell-escape",
                    "-output-directory",
                    ".",
                    "article.tex",
                ],
                log_file,
                cwd=result_dir,
                env=tex_env,
            )

        if not pdf_file.is_file():
            raise ConversionError("XeLaTeX не создал PDF")

        archive_path = build_result_archive(result_dir, include_media=extension == ".docx")
        return {
            "job_id": job_id,
            "status": "done",
            "tex_path": str(tex_file),
            "pdf_path": str(pdf_file),
            "log_path": str(log_file),
            "archive_path": str(archive_path),
        }

    except Exception as error:
        with log_file.open("a", encoding="utf-8") as log:
            log.write(f"\nERROR: {error}\n")
        raise

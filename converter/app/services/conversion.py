
import shutil
import subprocess
from pathlib import Path

from app.config import settings


STORAGE_DIR = Path(settings.storage_dir).resolve()
RESULTS_DIR = STORAGE_DIR / "results"
TIMEOUT_SECONDS = 180


def run_command(
    command: list[str],
    log_file: Path,
    cwd: Path,
) -> None:
    """Выполняет внешнюю команду и записывает вывод в лог."""
    with log_file.open("a", encoding="utf-8") as log:
        log.write(f"\n$ {' '.join(command)}\n")
        log.write(f"Working directory: {cwd}\n")

        try:
            result = subprocess.run(
                command,
                cwd=cwd,
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                text=True,
                timeout=TIMEOUT_SECONDS,
                check=False,
            )
        except subprocess.TimeoutExpired:
            log.write("ERROR: command timed out\n")
            raise RuntimeError("Превышено время выполнения команды")

        log.write(result.stdout or "")

        if result.returncode != 0:
            raise RuntimeError(
                f"Команда завершилась с кодом {result.returncode}"
            )


def convert_document(job_id: str, file_path: str) -> dict:
    """Преобразует DOCX или TEX в LaTeX и PDF."""
    source = Path(file_path).resolve()

    if not source.is_file():
        raise FileNotFoundError(f"Файл не найден: {source}")

    extension = source.suffix.lower()

    if extension not in {".docx", ".tex"}:
        raise ValueError("Поддерживаются только DOCX и TEX")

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
        if extension == ".docx":
            run_command(
                [
                    "pandoc",
                    str(source),
                    "--from=docx",
                    "--to=latex",
                    "--standalone",
                    "--extract-media=media",
                    "--output=article.tex",
                    "-V",
                    "mainfont=DejaVu Serif",
                    "-V",
                    "sansfont=DejaVu Sans",
                    "-V",
                    "monofont=DejaVu Sans Mono",
                ],
                log_file,
                cwd=result_dir,
            )
        else:
            shutil.copy2(source, tex_file)

        # Два прохода XeLaTeX нужны для разрешения ссылок и нумерации.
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
            )

        if not pdf_file.is_file():
            raise RuntimeError("XeLaTeX не создал PDF")

        return {
            "job_id": job_id,
            "status": "done",
            "tex_path": str(tex_file),
            "pdf_path": str(pdf_file),
            "log_path": str(log_file),
        }

    except Exception as error:
        with log_file.open("a", encoding="utf-8") as log:
            log.write(f"\nERROR: {error}\n")
        raise

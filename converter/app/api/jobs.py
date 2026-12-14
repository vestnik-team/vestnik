import logging
import uuid
from pathlib import Path

from fastapi import APIRouter, File, Form, HTTPException, UploadFile, status
from fastapi.responses import FileResponse
from pydantic import ValidationError
from redis.exceptions import RedisError
from rq.exceptions import NoSuchJobError
from rq.job import Job

from app.config import settings
from app.models import ArticleMetadata, JobResponse, JobStatus, PublicationDetails
from app.queue import job_queue
from app.services.conversion import JOB_TIMEOUT_SECONDS, RESULTS_DIR, build_result_archive
from app.worker.tasks import process_conversion

router = APIRouter()
logger = logging.getLogger(__name__)

UPLOAD_DIR = Path(settings.storage_dir) / "uploads"
MAX_FILE_SIZE = settings.max_file_size

ALLOWED_EXTENSIONS = {".docx", ".tex", ".zip"}


@router.post(
    "/jobs",
    response_model=JobResponse,
    response_model_exclude_none=True,
    status_code=status.HTTP_202_ACCEPTED,
)
def create_job(
    file: UploadFile = File(...),
    publication: str = Form(
        "",
        description=(
            "Для черновика оставьте поле пустым. Для журнальной нумерации "
            'передайте JSON, например {"year":2026,"volume":24,"issue":3,"first_page":15}. '
            "Можно также указать last_page и doi."
        ),
        json_schema_extra={"example": ""},
    ),
    metadata: str = Form(
        "",
        description="Необязательный JSON с полями title, authors, abstract, keywords, language. Для черновика поле можно оставить пустым.",
        json_schema_extra={"example": ""},
    ),
):
    extension = Path(file.filename or "").suffix.lower()

    if extension not in ALLOWED_EXTENSIONS:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="Поддерживаются файлы DOCX, TEX и ZIP с LaTeX-проектом",
        )

    publication_data = None
    if publication.strip():
        try:
            publication_data = PublicationDetails.model_validate_json(publication).model_dump()
        except ValidationError as error:
            raise HTTPException(
                status_code=422,
                detail="Оставьте publication пустым для черновика или передайте JSON с данными выпуска",
            ) from error

    metadata_data = None
    if metadata.strip():
        try:
            metadata_data = ArticleMetadata.model_validate_json(metadata).model_dump()
        except ValidationError as error:
            raise HTTPException(
                status_code=422,
                detail="Передайте в metadata JSON с метаданными статьи по схеме ArticleMetadata",
            ) from error

    job_id = str(uuid.uuid4())
    file_path = (UPLOAD_DIR / f"{job_id}{extension}").resolve()

    file_size = 0

    try:
        UPLOAD_DIR.mkdir(parents=True, exist_ok=True)
        with file_path.open("wb") as output_file:
            while chunk := file.file.read(1024 * 1024):
                file_size += len(chunk)

                if file_size > MAX_FILE_SIZE:
                    raise HTTPException(
                        status_code=status.HTTP_413_REQUEST_ENTITY_TOO_LARGE,
                        detail=f"Размер файла не должен превышать {MAX_FILE_SIZE} байт",
                    )

                output_file.write(chunk)

        if file_size == 0:
            raise HTTPException(status_code=400, detail="Загруженный файл пуст")

    except HTTPException:
        file_path.unlink(missing_ok=True)
        raise

    except OSError as error:
        logger.exception("Could not save input for job %s", job_id)
        try:
            file_path.unlink(missing_ok=True)
        except OSError:
            logger.exception("Could not remove incomplete input for job %s", job_id)
        raise HTTPException(status_code=500, detail="Не удалось сохранить файл") from error

    try:
        job_queue.enqueue(
            process_conversion,
            job_id,
            str(file_path),
            job_id=job_id,
            job_timeout=JOB_TIMEOUT_SECONDS,
            result_ttl=settings.job_retention_seconds,
            failure_ttl=settings.job_retention_seconds,
            publication_data=publication_data,
            metadata_data=metadata_data,
        )
    except RedisError as error:
        # При потере ответа Redis задание могло успеть попасть в очередь.
        logger.exception("Could not confirm enqueue for job %s", job_id)
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail="Не удалось добавить задание в очередь",
        ) from error

    return JobResponse(
        jobId=job_id,
        status=JobStatus.QUEUED,
    )


def read_job(job_id: str) -> JobResponse:
    try:
        if str(uuid.UUID(job_id)) != job_id:
            raise ValueError("Non-canonical job ID")
        job = Job.fetch(job_id, connection=job_queue.connection)
        rq_status = job.get_status(refresh=False)

    except (ValueError, NoSuchJobError) as error:
        raise HTTPException(
            status_code=status.HTTP_404_NOT_FOUND,
            detail="Задание не найдено",
        ) from error
    except RedisError as error:
        logger.exception("Could not read status for job %s", job_id)
        raise HTTPException(status_code=503, detail="Очередь заданий недоступна") from error

    if rq_status in {"queued", "deferred", "scheduled"}:
        job_status = JobStatus.QUEUED
    elif rq_status == "started":
        job_status = JobStatus.RUNNING
    elif rq_status == "finished":
        job_status = JobStatus.DONE
    else:
        return JobResponse(
            jobId=job_id,
            status=JobStatus.FAILED,
            error=job.meta.get("conversion_error") or "Не удалось обработать документ",
        )
    return JobResponse(jobId=job_id, status=job_status)


@router.get("/jobs/{jobId}", response_model=JobResponse, response_model_exclude_none=True)
def get_job_status(jobId: str):
    return read_job(jobId)


@router.get("/jobs/{jobId}/log", response_class=FileResponse)
def get_job_log(jobId: str):
    job = read_job(jobId)
    if job.status not in {JobStatus.DONE, JobStatus.FAILED}:
        raise HTTPException(status_code=409, detail="Лог доступен после завершения обработки")
    path = RESULTS_DIR / jobId / "log.txt"
    if not path.is_file() or path.is_symlink():
        raise HTTPException(status_code=410, detail="Лог отсутствует")
    return FileResponse(
        path, media_type="text/plain", filename=f"article-{jobId}.log.txt",
        headers={"Cache-Control": "no-store"},
    )


@router.get(
    "/jobs/{jobId}/result",
    response_class=FileResponse,
    responses={
        200: {"content": {"application/zip": {"schema": {"type": "string", "format": "binary"}}}},
        404: {"description": "Задание не найдено"},
        409: {"description": "Задание ещё не завершилось или завершилось ошибкой"},
        410: {"description": "Файлы результата отсутствуют"},
        503: {"description": "Очередь заданий недоступна"},
    },
)
def get_job_result(jobId: str):
    job = read_job(jobId)
    if job.status != JobStatus.DONE:
        raise HTTPException(
            status_code=409,
            detail=job.model_dump(mode="json", exclude_none=True),
        )

    result_dir = RESULTS_DIR / jobId
    archive_path = result_dir / "article.zip"
    try:
        if not archive_path.is_file() or archive_path.is_symlink():
            # Результаты заданий от предыдущей версии могли сохраниться без ZIP.
            archive_path = build_result_archive(
                result_dir, include_media=(UPLOAD_DIR / f"{jobId}.docx").is_file()
            )
    except FileNotFoundError as error:
        logger.warning("Result files missing for job %s", jobId)
        raise HTTPException(status_code=410, detail="Файлы результата отсутствуют") from error
    except OSError as error:
        logger.exception("Could not package result for job %s", jobId)
        raise HTTPException(status_code=500, detail="Не удалось получить результат") from error

    return FileResponse(
        archive_path,
        media_type="application/zip",
        filename=f"article-{jobId}.zip",
        headers={"Cache-Control": "no-store"},
    )

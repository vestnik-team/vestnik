import uuid
from pathlib import Path

from fastapi import APIRouter, File, HTTPException, UploadFile, status
from rq.exceptions import NoSuchJobError
from rq.job import Job

from app.config import settings
from app.models import JobResponse, JobStatus
from app.queue import job_queue
from app.worker.tasks import process_conversion

router = APIRouter()

UPLOAD_DIR = Path(settings.storage_dir) / "uploads"
MAX_FILE_SIZE = settings.max_file_size

ALLOWED_EXTENSIONS = {".docx", ".tex"}


@router.post(
    "/jobs",
    response_model=JobResponse,
    status_code=status.HTTP_202_ACCEPTED,
)
async def create_job(file: UploadFile = File(...)):
    extension = Path(file.filename or "").suffix.lower()

    if extension not in ALLOWED_EXTENSIONS:
        raise HTTPException(
            status_code=status.HTTP_400_BAD_REQUEST,
            detail="Поддерживаются только файлы DOCX и TEX",
        )

    UPLOAD_DIR.mkdir(parents=True, exist_ok=True)

    job_id = str(uuid.uuid4())
    file_path = (UPLOAD_DIR / f"{job_id}{extension}").resolve()

    file_size = 0

    try:
        with file_path.open("wb") as output_file:
            while chunk := await file.read(1024 * 1024):
                file_size += len(chunk)

                if file_size > MAX_FILE_SIZE:
                    raise HTTPException(
                        status_code=status.HTTP_413_REQUEST_ENTITY_TOO_LARGE,
                        detail="Размер файла не должен превышать 20 МБ",
                    )

                output_file.write(chunk)

    except HTTPException:
        file_path.unlink(missing_ok=True)
        raise

    except Exception:
        file_path.unlink(missing_ok=True)
        raise

    finally:
        await file.close()

    try:
        job_queue.enqueue(
            process_conversion,
            job_id,
            str(file_path),
            job_id=job_id,
        )
    except Exception:
        file_path.unlink(missing_ok=True)
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail="Не удалось добавить задание в очередь",
        )

    return JobResponse(
        jobId=job_id,
        status=JobStatus.QUEUED,
    )


@router.get(
    "/jobs/{job_id}",
    response_model=JobResponse,
)
async def get_job_status(job_id: str):
    try:
        job = Job.fetch(job_id, connection=job_queue.connection)
        rq_status = job.get_status(refresh=True)

    except NoSuchJobError:
        raise HTTPException(
            status_code=status.HTTP_404_NOT_FOUND,
            detail="Задание не найдено",
        )

    if rq_status in {"queued", "deferred", "scheduled"}:
        job_status = JobStatus.QUEUED
    elif rq_status == "started":
        job_status = JobStatus.RUNNING
    elif rq_status == "finished":
        job_status = JobStatus.DONE
    else:
        job_status = JobStatus.FAILED

    return JobResponse(
        jobId=job_id,
        status=job_status,
    )
import logging

from redis.exceptions import RedisError
from rq import get_current_job

from app.services.conversion import ConversionError, convert_document


logger = logging.getLogger(__name__)


def process_conversion(job_id: str, file_path: str):
    try:
        return convert_document(job_id, file_path)
    except ConversionError as error:
        job = get_current_job()
        if job is not None:
            job.meta["conversion_error"] = str(error)
            try:
                job.save_meta()
            except RedisError:
                logger.exception("Could not save conversion error for job %s", job_id)
        raise

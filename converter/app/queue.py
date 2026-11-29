from redis import Redis
from rq import Queue

from app.config import settings

redis_connection = Redis.from_url(
    settings.redis_url,
    decode_responses=False,
)

job_queue = Queue(
    "conversion",
    connection=redis_connection,
)
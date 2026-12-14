from redis import Redis
from redis.backoff import NoBackoff
from redis.retry import Retry
from rq import Queue

from app.config import settings

redis_connection = Redis.from_url(
    settings.redis_url,
    decode_responses=False,
    socket_connect_timeout=2,
    socket_timeout=3,
    # Повтор записи после потери ответа мог бы поставить то же задание в очередь ещё раз.
    retry=Retry(NoBackoff(), 0),
)

job_queue = Queue(
    "conversion",
    connection=redis_connection,
)

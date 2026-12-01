from pydantic import PositiveInt
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_prefix="CONVERTER_")

    redis_url: str = "redis://localhost:6379/0"
    storage_dir: str = "storage"
    max_file_size: PositiveInt = 20 * 1024 * 1024
    job_retention_seconds: PositiveInt = 24 * 60 * 60


settings = Settings()

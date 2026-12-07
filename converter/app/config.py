from pydantic import Field, PositiveInt
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_prefix="CONVERTER_")

    redis_url: str = "redis://localhost:6379/0"
    storage_dir: str = "storage"
    max_file_size: PositiveInt = 20 * 1024 * 1024
    job_retention_seconds: PositiveInt = 24 * 60 * 60
    tex_timeout_seconds: int = Field(default=60, ge=1, le=180)
    tex_memory_mb: int = Field(default=512, ge=128, le=768)


settings = Settings()

from pydantic_settings import BaseSettings


class Settings(BaseSettings):
    redis_url: str = "redis://localhost:6379/0"
    storage_dir: str = "storage"
    max_file_size: int = 20 * 1024 * 1024

    class Config:
        env_prefix = "CONVERTER_"


settings = Settings()
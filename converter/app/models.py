from enum import Enum

from pydantic import BaseModel, ConfigDict, Field, PositiveInt, model_validator


class JobStatus(str, Enum):
    QUEUED = "queued"
    RUNNING = "running"
    DONE = "done"
    FAILED = "failed"


class JobResponse(BaseModel):
    jobId: str
    status: JobStatus
    error: str | None = None


class PublicationDetails(BaseModel):
    model_config = ConfigDict(extra="forbid")

    year: int = Field(ge=1900, le=9999)
    volume: PositiveInt
    issue: PositiveInt
    first_page: PositiveInt
    last_page: PositiveInt | None = None
    doi: str | None = Field(default=None, max_length=200, pattern=r"^10\.[0-9]{4,}/[A-Za-z0-9._;/():+-]+$")

    @model_validator(mode="after")
    def check_page_range(self):
        if self.last_page is not None and self.last_page < self.first_page:
            raise ValueError("last_page must be at least first_page")
        return self

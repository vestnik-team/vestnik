from enum import Enum

from typing import Annotated

from pydantic import BaseModel, ConfigDict, Field, PositiveInt, StringConstraints, model_validator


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


ShortText = Annotated[str, StringConstraints(strip_whitespace=True, min_length=1, max_length=500)]


class ArticleAuthor(BaseModel):
    model_config = ConfigDict(extra="forbid")

    given_names: ShortText
    surname: ShortText
    affiliation: ShortText | None = None


class ArticleMetadata(BaseModel):
    model_config = ConfigDict(extra="forbid")

    title: ShortText | None = None
    authors: list[ArticleAuthor] = Field(default_factory=list, max_length=100)
    abstract: str | None = Field(default=None, max_length=16000)
    keywords: list[ShortText] = Field(default_factory=list, max_length=50)
    language: str | None = Field(default=None, pattern=r"^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$", max_length=35)

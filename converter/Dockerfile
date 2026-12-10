FROM python:3.12-slim-bookworm

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1

# Системные инструменты и шрифты
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    curl \
    lmodern \
    texlive-plain-generic \
    fontconfig \
    fonts-dejavu-core \
    fonts-liberation \
    texlive-xetex \
    texlive-latex-recommended \
    texlive-latex-extra \
    texlive-fonts-recommended \
    texlive-lang-cyrillic \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

# Установка Pandoc 3.14
RUN architecture="$(dpkg --print-architecture)" \
    && curl -fL \
    "https://github.com/jgm/pandoc/releases/download/3.14/pandoc-3.14-1-${architecture}.deb" \
    -o /tmp/pandoc.deb \
    && apt-get update \
    && apt-get install -y --no-install-recommends /tmp/pandoc.deb \
    && rm -f /tmp/pandoc.deb \
    && rm -rf /var/lib/apt/lists/*

# Python-зависимости
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

# В Debian Bookworm libseccomp уже присутствует в базовом образе.
RUN python -c "import ctypes; ctypes.CDLL('libseccomp.so.2')"

# Исходный код
COPY app ./app

# Каталоги для файлов
RUN mkdir -p storage/uploads storage/results \
    && useradd --create-home converter \
    && chown -R converter:converter /app

USER converter

EXPOSE 8000

CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8000"]

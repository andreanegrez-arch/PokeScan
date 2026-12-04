# PokeScan API for the server (docker-compose.prod.yml).
# The same image runs the scheduled jobs: python -m jobs.snapshot_prices, ...
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

# OpenCV and ONNX Runtime (OCR) need these system libraries.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libglib2.0-0 libgomp1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY requirements.txt .
RUN pip install -r requirements.txt

# app/, jobs/ and the fingerprints (see .dockerignore for what stays out).
COPY . .

EXPOSE 8000

# Caddy, in front, is the only one that reaches the API. No access log: it
# would keep every visitor's IP address (see the privacy policy).
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8000", \
     "--proxy-headers", "--forwarded-allow-ips", "*", "--no-access-log"]

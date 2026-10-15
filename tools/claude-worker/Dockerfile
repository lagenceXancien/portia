FROM python:3.12-slim-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends bash git ca-certificates unzip tar && rm -rf /var/lib/apt/lists/*
COPY requirements.txt /opt/worker/requirements.txt
RUN pip install --no-cache-dir -r /opt/worker/requirements.txt && useradd --uid 10001 --create-home agent && mkdir -p /workspace /mnt/memory /mnt/session/outputs /mnt/session/uploads && chown -R agent:agent /workspace /mnt/memory /mnt/session
COPY session.py /opt/worker/session.py
USER 10001:10001
WORKDIR /workspace
ENTRYPOINT ["python", "/opt/worker/session.py"]

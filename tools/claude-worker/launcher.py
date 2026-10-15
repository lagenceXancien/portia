"""Trusted Linux host: stages inputs, launches an isolated SDK sandbox, collects outputs.
The bridge credential stays on this host, outside the sandbox.
"""
import asyncio
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import shutil
import fcntl
import ssl
import urllib.request
import urllib.error
from anthropic import AsyncAnthropic

ID = re.compile(r"^[A-Za-z0-9_-]{1,200}$")
NAME = re.compile(r"^[A-Za-z0-9_.-]{1,150}$")
MAX_FILE = 50 * 1024 * 1024

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        raise RuntimeError("Bridge redirects are forbidden")

def bridge(session, path, data=None, binary=False):
    if not ID.fullmatch(session):
        raise ValueError("Invalid session ID")
    origin = os.environ["AVATAWORK_WORKER_URL"].rstrip("/")
    if not origin.startswith("https://"):
        raise ValueError("HTTPS bridge required")
    body = None if data is None else json.dumps(data).encode()
    request = urllib.request.Request(origin + "/" + session + "/" + path, body,
        {"Authorization": "Bearer " + os.environ["AVATAWORK_WORKER_TOKEN"], "Content-Type": "application/json"})
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    with opener.open(request, timeout=60) as response:
        payload = response.read(MAX_FILE + 1)
    if len(payload) > MAX_FILE:
        raise ValueError("Input too large")
    return payload if binary else json.loads(payload)

def output_files(directory):
    directory = directory.resolve()
    for item in directory.rglob("*"):
        if item.is_symlink():
            raise ValueError("Output symlinks are forbidden")
        if item.is_dir():
            continue
        if not item.is_file() or item.stat().st_size > MAX_FILE or not item.resolve().is_relative_to(directory):
            raise ValueError("Unsupported output path or size")
        yield item

def output_name(item, directory):
    relative = item.resolve().relative_to(directory.resolve()).as_posix()
    if "/" not in relative and NAME.fullmatch(relative):
        return relative
    # Preserve the extension while avoiding collisions across directories and Unicode names.
    safe = re.sub(r"[^A-Za-z0-9_.-]", "_", item.name)[-110:] or "output.bin"
    return hashlib.sha256(relative.encode()).hexdigest()[:16] + "-" + safe

def state_file(base, session):
    if not ID.fullmatch(session): raise ValueError("Invalid session")
    return base / (session + ".json")

def save_state(base, session, state):
    path = state_file(base, session); temp = path.with_suffix(".tmp")
    temp.write_text(json.dumps(state)); temp.chmod(0o600); temp.replace(path)

async def docker_state(name):
    p = await asyncio.create_subprocess_exec("docker", "inspect", "--format", "{{json .State}}", name,
        stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
    data, _ = await p.communicate()
    return None if p.returncode else json.loads(data)

async def collect(base, session, state):
    outputs = base / session / "outputs"
    for item in output_files(outputs):
        await asyncio.to_thread(bridge, session, "outputs", {"attempt_id": state["attempt_id"],
            "name": output_name(item, outputs), "data": base64.b64encode(item.read_bytes()).decode()})
    await asyncio.to_thread(bridge, session, "completed", {"attempt_id": state["attempt_id"]})
    state["phase"] = "retained"; save_state(base, session, state)

async def recover(base, session):
    path = state_file(base, session)
    if not path.exists(): return
    state = json.loads(path.read_text()); name = "avatawork-" + session
    manifest = await asyncio.to_thread(bridge, session, "manifest")
    remote_cleanup = manifest.get("cleanup_requested", False)
    container = await docker_state(name)
    if remote_cleanup:
        if container:
            if container["Running"]: await command("docker", "stop", "--time=45", name)
            await command("docker", "rm", name)
        root = base / session
        if root.is_symlink() or root.resolve().parent != base: raise ValueError("Unsafe cleanup target")
        if root.exists(): shutil.rmtree(root)
        await asyncio.to_thread(bridge, session, "purged", {"attempt_id": state["attempt_id"]})
        path.unlink(); return
    if container and container["Running"]:
        if manifest.get("cancelled"): await command("docker", "stop", "--time=45", name)
        else: return
        container = await docker_state(name)
    if state["phase"] == "running" and container:
        if container["ExitCode"] != 0: raise RuntimeError("Sandbox failed; operator reconciliation required")
        state["phase"] = "outputs"; save_state(base, session, state)
        await command("docker", "rm", name)
    if state["phase"] == "outputs": await collect(base, session, state)


async def command(*args, env=None):
    process = await asyncio.create_subprocess_exec(*args, env=env, stdout=asyncio.subprocess.DEVNULL, stderr=asyncio.subprocess.DEVNULL)
    if await process.wait() != 0:
        raise RuntimeError("Worker infrastructure command failed")

async def prepare(root, session, manifest):
    uploads = root / "uploads"; outputs = root / "outputs"; workdir = root / "workspace"
    for directory in (uploads, outputs, workdir):
        directory.mkdir(parents=True, exist_ok=True, mode=0o700)
    for entry in manifest["files"]:
        if not NAME.fullmatch(entry["name"]) or entry["name"] in (".", "..") or not ID.fullmatch(entry["id"]):
            raise ValueError("Invalid input reference")
        data = await asyncio.to_thread(bridge, session, "inputs/" + entry["id"], binary=True)
        if hashlib.sha256(data).hexdigest() != entry["sha256"]:
            raise ValueError("Input checksum mismatch")
        target = uploads / entry["name"]
        if target.is_symlink():
            raise ValueError("Input symlink")
        target.write_bytes(data)
    # The non-root sandbox owns only this session directory. Never share a host home or Docker socket.
    await command("chown", "-R", "-P", "--no-dereference", "10001:10001", str(root))
    return uploads, outputs, workdir

async def launch(work):
    session = work.data.id
    if not ID.fullmatch(session) or not ID.fullmatch(work.id):
        raise ValueError("Invalid work identifier")
    image = os.environ["AVATAWORK_WORKER_IMAGE"]
    if "@sha256:" not in image:
        raise ValueError("Pin the worker image by digest")
    network = os.environ["AVATAWORK_WORKER_NETWORK"]
    if network in ("host", "bridge", "default", "none", ""):
        raise ValueError("A dedicated network with an enforced egress policy is required")
    manifest = None
    for _ in range(20):
        try:
            manifest = await asyncio.to_thread(bridge, session, "manifest"); break
        except urllib.error.HTTPError as error:
            if error.code != 409: raise
            await asyncio.sleep(1)
    if manifest is None: raise RuntimeError("Session registration pending")
    if manifest.get("cleanup_requested") or manifest["cancelled"]: return
    if manifest.get("worker_image") != image: raise ValueError("Worker image differs from the published profile")
    base = Path(os.environ["AVATAWORK_WORKER_STATE"]).resolve()
    root = base / session
    if root.is_symlink(): raise ValueError("Session directory symlink")
    root.mkdir(parents=True, exist_ok=True, mode=0o700)
    if root.resolve().parent != base: raise ValueError("Session directory escaped")
    previous = state_file(base, session)
    if previous.exists():
        await recover(base, session)
        if previous.exists():
            prior = json.loads(previous.read_text())
            existing = await docker_state("avatawork-" + session)
            if existing or prior["phase"] == "outputs" or (prior["phase"] == "retained" and prior.get("work_id") == work.id): return
    uploads, outputs, workdir = await prepare(root, session, manifest)
    name = "avatawork-" + session
    forwarded = {key: os.environ[key] for key in ("PATH", "ANTHROPIC_ENVIRONMENT_KEY", "ANTHROPIC_ENVIRONMENT_ID")}
    forwarded.update(ANTHROPIC_SESSION_ID=session, ANTHROPIC_WORK_ID=work.id, ANTHROPIC_WORK_SECRET=work.secret or "")
    flags = [arg for key in forwarded if key != "PATH" for arg in ("-e", key)]
    await asyncio.to_thread(bridge, session, "started", {"attempt_id": manifest["attempt_id"], "work_id": work.id})
    # Journal precedes Docker creation; an interrupted host reconciles the named container.
    state = {"phase": "running", "attempt_id": manifest["attempt_id"], "work_id": work.id}
    save_state(base, session, state)
    await command("docker", "run", "-d", "--name", name, "--init", "--stop-timeout", "45",
        "--read-only", "--cap-drop=ALL", "--security-opt=no-new-privileges", "--pids-limit=256", "--memory=2g", "--cpus=2",
        "--network", network, "--tmpfs", "/tmp:rw,nosuid,nodev,size=256m", "--tmpfs", "/mnt/memory:rw,nosuid,nodev,size=256m,uid=10001,gid=10001",
        "-v", str(workdir) + ":/workspace", "-v", str(uploads) + ":/mnt/session/uploads:ro", "-v", str(outputs) + ":/mnt/session/outputs",
        *flags, image, env=forwarded)


async def main():
    if os.name != "posix" or os.environ.get("ANTHROPIC_API_KEY") or os.environ.get("AGENT_WORK_ANTHROPIC_API_KEY"):
        raise RuntimeError("Use a Linux worker host without an application API key")
    base = Path(os.environ["AVATAWORK_WORKER_STATE"]).resolve()
    base.mkdir(parents=True, exist_ok=True, mode=0o700)
    lock = (base / ".launcher.lock").open("w")
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGTERM, signal.SIGINT): loop.add_signal_handler(sig, stop.set)
    async def recovery_loop():
        while not stop.is_set():
            for path in base.glob("*.json"):
                if not ID.fullmatch(path.stem): continue
                try: await recover(base, path.stem)
                except Exception: print("Worker recovery pending", flush=True)
            try: await asyncio.wait_for(stop.wait(), timeout=15)
            except asyncio.TimeoutError: pass
    async def poll():
        async with AsyncAnthropic(auth_token=os.environ["ANTHROPIC_ENVIRONMENT_KEY"]) as client:
            async for work in client.beta.environments.work.poller(environment_id=os.environ["ANTHROPIC_ENVIRONMENT_ID"], environment_key=os.environ["ANTHROPIC_ENVIRONMENT_KEY"], auto_stop=False):
                if stop.is_set(): break
                try: await launch(work)
                except asyncio.CancelledError: raise
                except Exception: print("Session worker requires reconciliation", flush=True)
    recovery = asyncio.create_task(recovery_loop()); polling = asyncio.create_task(poll())
    stopped = asyncio.create_task(stop.wait())
    try:
        done, _ = await asyncio.wait([stopped, polling, recovery], return_when=asyncio.FIRST_COMPLETED)
        for task in done:
            if task is not stopped: task.result()
    finally:
        stop.set(); polling.cancel(); recovery.cancel(); stopped.cancel()
        await asyncio.gather(polling, recovery, stopped, return_exceptions=True)
        # Gracefully flush SDK memory and release leases before the host stops.
        for path in base.glob("*.json"):
            if not ID.fullmatch(path.stem): continue
            container = await docker_state("avatawork-" + path.stem)
            if container and container["Running"]: await command("docker", "stop", "--time=45", "avatawork-" + path.stem)
        lock.close()

if __name__ == "__main__":
    asyncio.run(main())

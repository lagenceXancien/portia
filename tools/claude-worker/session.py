"""One SDK worker per isolated session. No application API key is accepted."""
import asyncio
import contextlib
import os
import signal
from anthropic import AsyncAnthropic
from anthropic.lib.environments import EnvironmentWorker

async def main():
    if os.environ.get("ANTHROPIC_API_KEY") or os.environ.get("AGENT_WORK_ANTHROPIC_API_KEY"):
        raise RuntimeError("Application credentials must not enter a sandbox")
    async with AsyncAnthropic(auth_token=os.environ["ANTHROPIC_ENVIRONMENT_KEY"]) as client:
        worker = EnvironmentWorker(client, workdir="/workspace", max_idle=10, memory_sync_interval=10, memory_sync_deletions="enabled")
        task = asyncio.create_task(worker.handle_item())
        loop = asyncio.get_running_loop()
        for signum in (signal.SIGTERM, signal.SIGINT):
            loop.add_signal_handler(signum, task.cancel)
        with contextlib.suppress(asyncio.CancelledError):
            await task

if __name__ == "__main__":
    asyncio.run(main())

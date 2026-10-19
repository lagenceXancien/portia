import asyncio
import importlib.util
import json
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import patch, AsyncMock

# Host filesystem/recovery tests do not require credentials, Docker or an installed SDK.
sys.modules.setdefault("anthropic", types.SimpleNamespace(AsyncAnthropic=None))
sys.modules.setdefault("fcntl", types.SimpleNamespace())
spec = importlib.util.spec_from_file_location("launcher", Path(__file__).with_name("launcher.py"))
worker = importlib.util.module_from_spec(spec); spec.loader.exec_module(worker)

class WorkerTests(unittest.IsolatedAsyncioTestCase):
    def test_nested_output_names_are_collision_free_and_keep_extensions(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp); (root / "a").mkdir(); (root / "b").mkdir()
            for folder in ("a", "b"): (root / folder / "report.pdf").write_bytes(b"test")
            files = list(worker.output_files(root))
            names = [worker.output_name(p, root) for p in files]
            self.assertEqual(2, len(set(names)))
            self.assertTrue(all(n.endswith(".pdf") and worker.NAME.fullmatch(n) for n in names))
    def test_journal_rejects_path_traversal(self):
        with self.assertRaises(ValueError): worker.state_file(Path("/tmp"), "../escape")
    async def test_failed_collection_keeps_journal_until_acknowledged(self):
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp); (base / "sesn_1" / "outputs").mkdir(parents=True)
            (base / "sesn_1" / "outputs" / "result.txt").write_text("result")
            state = {"phase": "outputs", "attempt_id": "attempt"}; worker.save_state(base, "sesn_1", state)
            with patch.object(worker, "bridge", side_effect=RuntimeError("offline")):
                with self.assertRaises(RuntimeError): await worker.collect(base, "sesn_1", state)
            self.assertEqual("outputs", json.loads(worker.state_file(base, "sesn_1").read_text())["phase"])
            with patch.object(worker, "bridge", return_value={"status": "done"}) as bridge:
                await worker.collect(base, "sesn_1", state)
                self.assertEqual(["outputs", "completed"], [c.args[1] for c in bridge.call_args_list])
            self.assertEqual("retained", json.loads(worker.state_file(base, "sesn_1").read_text())["phase"])
    async def test_live_container_is_not_restarted_or_collected(self):
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp); worker.save_state(base, "sesn_1", {"phase": "running", "attempt_id": "a"})
            with patch.object(worker, "bridge", return_value={"cancelled": False}), patch.object(worker, "docker_state", new=AsyncMock(return_value={"Running": True})), patch.object(worker, "command", new=AsyncMock()) as cmd, patch.object(worker, "collect", new=AsyncMock()) as collect:
                await worker.recover(base, "sesn_1"); cmd.assert_not_called(); collect.assert_not_called()

if __name__ == "__main__": unittest.main()

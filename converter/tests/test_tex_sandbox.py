import os
import signal
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from app.services import conversion


class TexSandboxTest(unittest.TestCase):
    def test_kernel_allows_job_files_and_denies_other_files_and_sockets(self):
        probe = """
import ctypes
import os
import resource
import socket
import sys
from pathlib import Path
from app.services.tex_sandbox import LIBC, PR_SET_NO_NEW_PRIVS, limit_resources, restrict_files, restrict_syscalls

work, unrelated = map(Path, sys.argv[1:])
assert LIBC.prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == 0, ctypes.get_errno()
limit_resources(512)
assert resource.getrlimit(resource.RLIMIT_AS) == (512 * 1024 * 1024,) * 2
restrict_syscalls()
restrict_files(work, Path('/usr/bin/true'))

inside = work / 'reference.txt'
assert inside.read_text() == 'job data'
(work / 'output.txt').write_text('output')

for operation in (unrelated.read_text, lambda: unrelated.write_text('changed'), socket.socket):
    try:
        operation()
    except PermissionError:
        continue
    raise AssertionError('Sandbox did not deny the operation')
"""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            work = root / "job"
            work.mkdir()
            (work / "reference.txt").write_text("job data")
            unrelated = root / "unrelated.txt"
            unrelated.write_text("protected fixture")
            process = subprocess.run(
                [sys.executable, "-c", probe, str(work), str(unrelated)],
                capture_output=True, text=True, timeout=10,
            )
            self.assertEqual(process.returncode, 0, process.stderr)
            self.assertEqual(unrelated.read_text(), "protected fixture")
            self.assertEqual((work / "output.txt").read_text(), "output")

    def test_timeout_kills_process_group_and_removes_job_workspace(self):
        source_text = r"\documentclass{article}\begin{document}Valid text.\end{document}"
        run_command = conversion.run_command
        workspaces = []

        def slow_compiler(command, log, cwd, **kwargs):
            if command[0] != "xelatex":
                return run_command(command, log, cwd, **kwargs)
            workspaces.append(kwargs["tex_work"].parent)
            self.assertIn("-no-shell-escape", command)
            run_command([sys.executable, "-c", "import time; time.sleep(8)"], log, cwd, timeout=1)

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "article.tex"
            source.write_text(source_text, encoding="utf-8")
            results = root / "results"
            with (
                patch.object(conversion, "RESULTS_DIR", results),
                patch.object(conversion, "run_command", side_effect=slow_compiler),
                patch.object(conversion.os, "killpg", wraps=os.killpg) as kill,
            ):
                with self.assertRaisesRegex(conversion.ConversionError, "Превышено время"):
                    conversion.convert_document("timeout", str(source))

            self.assertEqual(len(workspaces), 1)
            self.assertFalse(workspaces[0].exists())
            kill.assert_called_once()
            self.assertEqual(kill.call_args.args[1], signal.SIGKILL)
            self.assertEqual([f.name for f in (results / "timeout").iterdir()], ["log.txt"])
            self.assertIn("Группа процессов завершена", (results / "timeout/log.txt").read_text(encoding="utf-8"))

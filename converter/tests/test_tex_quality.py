import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from zipfile import ZipFile

from app.services import conversion


class TexQualityTest(unittest.TestCase):
    def test_preserves_authored_page_style(self):
        document = r"""
\documentclass[twoside]{article}
\usepackage{fancyhdr}
\usepackage{shellesc}
\ifnum\ShellEscapeStatus=0\relax\else
  \PackageError{sandbox-check}{Shell escape must be disabled}{}
\fi
\fancypagestyle{authored}{%
  \fancyhf{}
  \fancyhead[LE,RO]{\thepage}
  \renewcommand{\headrulewidth}{0.7pt}
}
\pagestyle{authored}
\begin{document}
\thispagestyle{empty}
First page.
\newpage
Second page with a running head.
\end{document}
""".encode()
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "source.tex"
            source.write_bytes(document)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("authored", str(source))
            with ZipFile(result["archive_path"]) as archive:
                self.assertEqual(archive.read("article.tex"), document)
                self.assertTrue(archive.read("article.pdf").startswith(b"%PDF-"))

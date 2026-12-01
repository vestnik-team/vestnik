import io
import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from zipfile import ZipFile

from PIL import Image

from app.services import conversion
from app.services.docx import prepare_docx_ast


class DocxQualityTest(unittest.TestCase):
    def make_document(self, folder: Path) -> Path:
        Image.new("RGB", (450, 180), "navy").save(folder / "sample.tiff")
        Image.new("RGB", (160, 240), "maroon").save(folder / "sample.jpg")
        markdown = r"""
# Проверка оформления

[Выделенная строка с буквой ё и кириллицей]{.mark}.

~~Зачёркнутая строка на русском языке.~~

$$\frac{a_1}{b^2} + \sqrt{x^2} + \sqrt[3]{y}
+ \alpha Z + \sum_{i=1}^{n} x_i + \begin{pmatrix} a&b\\c&d \end{pmatrix}
+ \overline{x} + x_{\text{скорость}}$$

![Схема / Diagram](sample.tiff){width=8in}

![Рисунок / Figure](sample.jpg)
"""
        subprocess.run(
            ["pandoc", "--from=markdown", "--output=article.docx"],
            cwd=folder,
            input=markdown.encode(),
            check=True,
        )
        return folder / "article.docx"

    def test_docx_exports_cyrillic_math_and_images(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = self.make_document(root)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("sample", str(source))

            with ZipFile(result["archive_path"]) as archive:
                tex = archive.read("article.tex").decode()
                log = archive.read("log.txt").decode()
                self.assertTrue(archive.read("article.pdf").startswith(b"%PDF-"))
                self.assertIn(r"\hl{Выделенная строка", tex)
                self.assertIn("a4paper", tex)
                for formula in (
                    r"\frac{a_{1}}{b^{2}}",
                    r"\sqrt{x^{2}}",
                    r"\sqrt[3]{y}",
                    r"\symup{\alpha}",
                    r"\sum_{i = 1}^{n}",
                    r"\begin{pmatrix}",
                    r"\overline{x}",
                    r"\text{скорость}",
                ):
                    with self.subTest(formula=formula):
                        self.assertIn(formula, tex)
                findings = [
                    line for line in log.splitlines()
                    if line.startswith(("Missing character:", "WARNING: Возможно", r"Overfull \hbox"))
                ]
                self.assertEqual(findings, [])
                media = archive.namelist()
                tiff = next(name for name in media if name.endswith((".tiff", ".tif")))
                jpeg = next(name for name in media if name.endswith((".jpeg", ".jpg")))
                preview = tiff + ".preview.png"
                self.assertEqual(archive.read(tiff), (root / "sample.tiff").read_bytes())
                self.assertEqual(archive.read(jpeg), (root / "sample.jpg").read_bytes())
                self.assertIn(preview, tex)
                self.assertIn(jpeg, tex)
                with Image.open(io.BytesIO(archive.read(preview))) as image:
                    self.assertEqual(image.size, (450, 180))
                    self.assertEqual(image.getpixel((0, 0)), (0, 0, 128))

    def test_logs_possible_formula_and_figure_loss(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = self.make_document(root)
            ast = root / "article.json"
            log = root / "log.txt"
            ast.write_text(json.dumps({"blocks": []}), encoding="utf-8")
            self.assertEqual(prepare_docx_ast(source, ast, log, root), "ru-RU")
            warnings = log.read_text(encoding="utf-8")
            self.assertIn("Количество формул различается", warnings)
            self.assertIn("корни", warnings)
            self.assertIn("матрицы", warnings)
            self.assertIn("Возможно пропущен рисунок", warnings)


if __name__ == "__main__":
    unittest.main()

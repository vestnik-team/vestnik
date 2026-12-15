import io
import json
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from xml.etree import ElementTree
from zipfile import ZipFile

from PIL import Image

from app.models import PublicationDetails
from app.services import conversion
from app.services.docx import WORD_NS, prepare_docx_ast
from app.services.tables import has_full_grid


class DocxQualityTest(unittest.TestCase):
    def test_preserves_logic_symbols_and_word_accents(self):
        prose = "Множества и логика: ∈ ∉ ⊂ ⊆ ∅ ∀ ∃ ¬ ∧ ∨ ⇔ ↦ ∭. Акценты: x̄, A⃗, ȳ. Дроби: ⅓."
        markdown = f"# Проверка символов ∀\n\n{prose}\n\n$x$\n\n$y$\n\n"
        markdown += r"$\forall x\exists y\neg P\land Q\lor R$" + "\n"
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "source.docx"
            subprocess.run(["pandoc", "-o", str(source)], input=markdown.encode(), check=True)
            revised = root / "word-accents.docx"
            with ZipFile(source) as original, ZipFile(revised, "w") as fixture:
                for name in original.namelist():
                    contents = original.read(name)
                    if name == "word/document.xml":
                        for base, word_text in (("x", "x̄,ȳ"), ("y", "ŷ,ŷ")):
                            token = f"<m:t>{base}</m:t>".encode()
                            self.assertIn(token, contents)
                            contents = contents.replace(token, f"<m:t>{word_text}</m:t>".encode())
                    fixture.writestr(name, contents)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("symbols", str(revised))

            tex = Path(result["tex_path"]).read_text(encoding="utf-8").split(r"\begin{document}", 1)[1]
            for value in (r"\vestnikTextGlyph{∀}", r"\vestnikTextGlyph{⇔}", r"\vestnikTextAccent{A⃗}",
                          r"\bar{x}", r"\bar{y}", r"\hat{y}"):
                self.assertIn(value, tex)
            self.assertNotIn(r"\bar{}", tex)
            self.assertNotIn(r"\hat{}", tex)
            self.assertTrue(Path(result["pdf_path"]).read_bytes().startswith(b"%PDF-"))
            log = Path(result["log_path"]).read_text(encoding="utf-8")
            self.assertNotIn("Missing character:", log)
            self.assertNotIn("Could not convert TeX math", log)
            xml = ElementTree.parse(result["xml_path"])
            self.assertIn(prose, "".join(xml.find("body").itertext()))
            ns = {"math": "http://www.w3.org/1998/Math/MathML"}
            body = xml.find("body")
            movers = body.findall(".//math:mover", ns)
            accented_bases = ["".join(node[0].itertext()) for node in movers]
            self.assertIn("x", accented_bases)
            self.assertGreaterEqual(accented_bases.count("y"), 3, accented_bases)
            self.assertNotIn("", accented_bases)
            operators = {node.text for node in body.findall(".//math:mo", ns)}
            self.assertTrue({"∀", "∃", "¬", "∧", "∨"} <= operators, operators)

    def test_manual_equation_numbers_move_to_display_tags(self):
        markdown = r"""
Обычная ссылка на формулу (1).

*Precision~weak~* = TP~weak~ / (TP~weak~ + FP~weak~) (1)

$x_i = y_i$

&#40;2&#41;

Ссылка на $x_i$ в предложении (3)

*f~i~* = g(4)

$$z_i = w_i$$
"""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "formulas.docx"
            subprocess.run(["pandoc", "-o", str(source)], input=markdown.encode(), check=True)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("equations", str(source))

            tex = Path(result["tex_path"]).read_text(encoding="utf-8")
            body = tex.split(r"\begin{document}", 1)[1]
            self.assertEqual(body.count(r"\begin{equation*}"), 2, body)
            self.assertIn(r"\tag{1}", tex)
            self.assertIn(r"\tag{2}", tex)
            self.assertIn("Обычная ссылка на формулу (1).", tex)
            self.assertIn("в предложении (3)", tex)
            self.assertIn("g(4)", tex)
            self.assertTrue(Path(result["pdf_path"]).read_bytes().startswith(b"%PDF-"))

    def make_document(self, folder: Path) -> Path:
        Image.new("RGB", (450, 180), "navy").save(folder / "sample.tiff")
        Image.new("RGB", (160, 240), "maroon").save(folder / "sample.jpg")
        markdown = r"""
# Проверка оформления

[Выделенная строка с буквой ё и кириллицей]{.mark}.

~~Зачёркнутая строка на русском языке.~~

$$\frac{a_1}{b^2} + \sqrt{x^2} + \sqrt[3]{y}
+ \alpha Z + \sum_{i=1}^{n} x_i + \begin{pmatrix} a&b\\c&d \end{pmatrix}
+ \overline{x} + x_{\text{скорость}} + \binom{n}{k}$$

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
                    r"\binom{n}{k}",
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
                xml = ElementTree.fromstring(archive.read("article.xml"))
                self.assertIsNotNone(xml.find(".//{http://www.w3.org/1998/Math/MathML}mfrac"))
                links = [graphic.get("{http://www.w3.org/1999/xlink}href") for graphic in xml.findall(".//graphic")]
                self.assertIn(preview, links)
                self.assertIn(jpeg, links)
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
            self.assertEqual(prepare_docx_ast(source, ast, log, root), ("ru-RU", False))
            warnings = log.read_text(encoding="utf-8")
            self.assertIn("Количество формул различается", warnings)
            self.assertIn("корни", warnings)
            self.assertIn("матрицы", warnings)
            self.assertIn("Возможно пропущен рисунок", warnings)

    def test_accepts_word_revisions_and_exports_references(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(
                ["pandoc", "--from=markdown", "--output=original.docx"], cwd=root,
                input=b"# Draft article\n\nReviewMarker\n\n# References\n\n1. Smith. Example reference.\n",
                check=True,
            )
            source = root / "review.docx"
            with ZipFile(root / "original.docx") as original, ZipFile(source, "w") as reviewed:
                for item in original.infolist():
                    contents = original.read(item)
                    if item.filename == "word/document.xml":
                        contents, replacements = re.subn(
                            rb"<w:r>(?:(?!</w:r>).)*<w:t(?: [^>]*)?>ReviewMarker</w:t>\s*</w:r>",
                            b'<w:del w:id="1" w:author="Reviewer"><w:r><w:delText>RemovedWords</w:delText></w:r></w:del>'
                            b'<w:ins w:id="2" w:author="Reviewer"><w:r><w:t>AcceptedWords</w:t></w:r></w:ins>',
                            contents, flags=re.S,
                        )
                        self.assertEqual(replacements, 1)
                    reviewed.writestr(item, contents)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("review", str(source))
            with ZipFile(result["archive_path"]) as archive:
                for name in ("article.tex", "article.xml"):
                    article = archive.read(name).decode()
                    self.assertIn("AcceptedWords", article)
                    self.assertNotIn("RemovedWords", article)
                xml = ElementTree.fromstring(archive.read("article.xml"))
                citation = xml.find(".//ref-list/ref")
                self.assertIsNotNone(citation, archive.read("article.xml").decode())
                self.assertIn("Example reference", "".join(citation.itertext()))

    def test_preserves_word_grid_and_keeps_small_tables_together(self):
        header = "| Длина | Режим | Порог |\n|---:|:---|---:|\n"
        short_rows = "".join(f"| {i} | смешанный режим | {i} |\n" for i in range(1, 13))
        long_rows = "".join(f"| {i} | длинная таблица | {i} |\n" for i in range(1, 61))
        markdown = (
            header + short_rows + "\nСледующая таблица.\n\n" + header + long_rows
            + "\nБез сетки.\n\n" + header + "| 1 | пример | 2 |\n"
        )
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "source.docx"
            subprocess.run(["pandoc", "-o", str(source)], input=markdown.encode(), check=True)
            with ZipFile(source) as original, ZipFile(root / "grid.docx", "w") as gridded:
                xml = original.read("word/document.xml")
                for _, (prefix, namespace) in ElementTree.iterparse(io.BytesIO(xml), events=("start-ns",)):
                    ElementTree.register_namespace(prefix, namespace)
                document = ElementTree.fromstring(xml)
                word = f"{{{WORD_NS}}}"
                first, second, _ = document.findall(f"./{word}body/{word}tbl")
                for cell in first.iter(word + "tc"):
                    properties = cell.find(word + "tcPr")
                    if properties is None:
                        properties = ElementTree.Element(word + "tcPr")
                        cell.insert(0, properties)
                    borders = ElementTree.SubElement(properties, word + "tcBorders")
                    for edge in ("top", "right", "bottom", "left"):
                        ElementTree.SubElement(borders, word + edge, {word + "val": "single"})
                properties = second.find(word + "tblPr")
                borders = ElementTree.SubElement(properties, word + "tblBorders")
                for edge in ("top", "right", "bottom", "left", "insideH", "insideV"):
                    ElementTree.SubElement(borders, word + edge, {word + "val": "single"})
                patched_xml = ElementTree.tostring(document)
                for name in original.namelist():
                    content = patched_xml if name == "word/document.xml" else original.read(name)
                    gridded.writestr(name, content)
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                try:
                    result = conversion.convert_document("table", str(root / "grid.docx"))
                except conversion.ConversionError:
                    log = (root / "results/table/log.txt").read_text(encoding="utf-8")
                    self.fail("\n".join(log.splitlines()[-20:]))
            tex = Path(result["tex_path"]).read_text(encoding="utf-8").split(r"\begin{document}", 1)[1]
            self.assertIn(r"\vestnikPlaceTable{", tex)
            self.assertIn(r"\vestnikLongTable{", tex)
            self.assertEqual(tex.count(r"}{|>{"), 2)
            self.assertIn(r"\toprule", tex)
            self.assertIn(r"\tabularnewline\hline", tex)
            self.assertIn("60", tex)

    def test_cell_can_suppress_an_inherited_grid_edge(self):
        word = f"{{{WORD_NS}}}"
        inherited = {
            side: "single" for side in ("top", "right", "bottom", "left", "insideH", "insideV")
        }
        table = ElementTree.fromstring(f"""
            <w:tbl xmlns:w="{WORD_NS}">
              <w:tr><w:tc/><w:tc/></w:tr>
            </w:tbl>
        """)
        self.assertTrue(has_full_grid(table, word, inherited))
        cell = table.find(f"./{word}tr/{word}tc")
        properties = ElementTree.SubElement(cell, word + "tcPr")
        borders = ElementTree.SubElement(properties, word + "tcBorders")
        edge = ElementTree.SubElement(borders, word + "right", {word + "val": "none"})
        self.assertTrue(has_full_grid(table, word, inherited))
        edge.set(word + "val", "nil")
        self.assertFalse(has_full_grid(table, word, inherited))

    def test_journal_layout_uses_word_structure_and_explicit_issue_data(self):
        markdown = r"""
[Исправления вносить в данный файл, изменения выделять цветом]{.mark}

Научная статья

УДК 004.912

DOI 10.25205/1818-7900-2026-24-3-хх-хх

**Заголовок статьи**

**Иван Иванович Петров^1^**

*Аннотация*

Текст аннотации со сноской.[^note]

*Для цитирования*

Петров И. И. Заголовок статьи. С. xx–xx. DOI 10.25205/1818-7900-2026-24-3-хх-хх

**Article title**

**Ivan I. Petrov^1^, Jane Doe^2^**

*Abstract*

Abstract text.

# Введение

Основной текст.

# Список литературы

3. **Автор А. А.** Длинная библиографическая запись для проверки оформления списка.
4. **Другой автор Б. Б.** Ещё одна запись.

# References

\[7\] **Author A. A.** An entry entered as a Word paragraph.

# Информация об авторах

Биографические сведения.

[^note]: Текст сноски.
"""
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "source.docx"
            subprocess.run(["pandoc", "-o", str(source)], input=markdown.encode(), check=True)
            prepared = root / "aligned.docx"
            word = f"{{{WORD_NS}}}"
            # Эмулируем выравнивание заголовка и авторов в Word.
            with ZipFile(source) as original, ZipFile(prepared, "w") as aligned:
                xml = original.read("word/document.xml")
                for _, (prefix, namespace) in ElementTree.iterparse(io.BytesIO(xml), events=("start-ns",)):
                    ElementTree.register_namespace(prefix, namespace)
                document = ElementTree.fromstring(xml)
                for paragraph in document.iter(word + "p"):
                    text = "".join(item.text or "" for item in paragraph.iter(word + "t"))
                    if text.startswith(("Заголовок статьи", "Иван Иванович", "Article title", "Ivan I.")):
                        properties = paragraph.find(word + "pPr")
                        if properties is None:
                            properties = ElementTree.Element(word + "pPr")
                            paragraph.insert(0, properties)
                        ElementTree.SubElement(properties, word + "jc", {word + "val": "center"})
                for name in original.namelist():
                    content = ElementTree.tostring(document) if name == "word/document.xml" else original.read(name)
                    aligned.writestr(name, content)

            details = PublicationDetails(
                year=2026, volume=24, issue=3, first_page=15, last_page=28,
                doi="10.25205/1818-7900-2026-24-3-15-28",
            )
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                result = conversion.convert_document("journal", str(prepared), details)
            tex = Path(result["tex_path"]).read_text(encoding="utf-8")
            self.assertTrue(Path(result["pdf_path"]).read_bytes().startswith(b"%PDF-"))
            self.assertIn(r"\vestnikIssue{2026}{24}{3}{15}", tex)
            self.assertIn(r"\vestnikMarks{Петров И. И.}{Заголовок статьи}", tex)
            self.assertIn(r"\vestnikNextLanguage", tex.split(r"\begin{document}", 1)[1])
            self.assertIn(details.doi, tex)
            self.assertIn(r"\begin{vestnikBibliography}[start=3]", tex)
            self.assertIn(r"\item[7.]", tex)
            self.assertEqual(tex.count(r"\end{vestnikBibliography}"), 2)
            self.assertIn("Author A. A.", tex)
            self.assertIn("Биографические сведения.", tex)
            self.assertNotIn("хх-хх", tex)
            self.assertNotIn("Исправления вносить", tex)
            self.assertNotIn("Missing character:", Path(result["log_path"]).read_text(encoding="utf-8"))
            if shutil.which("pdftotext"):
                page = subprocess.check_output(
                    ["pdftotext", "-f", "1", "-l", "1", "-bbox", result["pdf_path"], "-"],
                )
                layout = ElementTree.fromstring(page)
                words = list(layout.iter("{http://www.w3.org/1999/xhtml}word"))
                footnote = next(word for word in words if word.text == "сноски.")
                copyright_mark = next(word for word in words if word.text == "©")
                issn = next(word for word in words if word.text == "ISSN")
                self.assertLess(float(footnote.attrib["yMax"]), float(copyright_mark.attrib["yMin"]))
                self.assertLess(float(copyright_mark.attrib["yMax"]), float(issn.attrib["yMin"]))


if __name__ == "__main__":
    unittest.main()

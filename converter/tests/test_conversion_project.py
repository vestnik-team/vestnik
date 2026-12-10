import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from xml.etree import ElementTree
from zipfile import ZipFile

from PIL import Image

from app.models import ArticleMetadata, PublicationDetails
from app.services import conversion


MAIN = r"""\documentclass{article}
\usepackage{graphicx}
\graphicspath{{figures/}}
\title{Original Title}
\begin{document}
\maketitle
\input{parts/text}
\includegraphics{sample}
\bibliographystyle{plain}
\bibliography{refs}
\end{document}
"""


class ProjectTest(unittest.TestCase):
    def test_bibtex_runs_only_for_citations_in_the_aux_tree(self):
        cases = (
            ("no-citations", "", "Included text.", False),
            ("nocite", r"\nocite{*}", "Included text.", True),
            ("included-citation", "", r"Included text and citation \cite{test}.", True),
        )
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            image = root / "sample.png"
            Image.new("RGB", (20, 10), "navy").save(image)
            for name, main_citation, included_text, expects_bibtex in cases:
                with self.subTest(case=name), patch.object(conversion, "RESULTS_DIR", root / "results"):
                    source = root / f"{name}.zip"
                    main = MAIN.replace(r"\input{parts/text}", r"\include{parts/text}")
                    main = main.replace(r"\bibliographystyle", main_citation + "\n" + r"\bibliographystyle")
                    with ZipFile(source, "w") as archive:
                        archive.writestr("B.tex", main)
                        archive.writestr("parts/text.tex", included_text)
                        archive.writestr("unrelated.aux", r"\citation{test}" + "\n")
                        archive.writestr(
                            "refs.bib", "@book{test,title={The Reference},author={Jane Smith},"
                            "year={2026},publisher={Test Press}}",
                        )
                        archive.write(image, "figures/sample.png")
                    result = conversion.convert_document(name, str(source))
                    self.assertEqual(result["status"], "done")
                    with ZipFile(result["archive_path"]) as archive:
                        self.assertTrue(archive.read("article.pdf").startswith(b"%PDF-"))
                        ElementTree.fromstring(archive.read("article.xml"))
                        log = archive.read("log.txt").decode()
                    self.assertEqual("\n$ bibtex article\n" in log, expects_bibtex)
                    self.assertEqual("Запуск BibTeX пропущен" in log, not expects_bibtex)
                    self.assertNotIn("I found no \\citation commands", log)

    def test_zip_has_structured_article_and_portable_assets(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            image = root / "sample.png"
            Image.new("RGB", (20, 10), "navy").save(image)
            source = root / "source.zip"
            with ZipFile(source, "w") as archive:
                archive.writestr("submission/paper.tex", MAIN)
                archive.writestr("submission/parts/text.tex", r"Included text, $a^2$ and citation \cite{test}.")
                archive.writestr("submission/refs.bib", "@book{test,title={The Reference},author={Smith, Jane},year={2026}}")
                archive.write(image, "submission/figures/sample.png")
            metadata = ArticleMetadata.model_validate({
                "title": "Из OJS & проверка <XML>",
                "authors": [{"given_names": "Анна", "surname": "Иванова", "affiliation": "НГУ"}],
                "abstract": "Аннотация из OJS", "keywords": ["Ключевое слово"], "language": "ru",
            })
            issue = PublicationDetails(year=2026, volume=24, issue=3, first_page=15, doi="10.25205/test")
            with patch.object(conversion, "RESULTS_DIR", root / "results"):
                try:
                    result = conversion.convert_document("project", str(source), issue, metadata)
                except conversion.ConversionError as error:
                    log = (root / "results/project/log.txt").read_text(encoding="utf-8")
                    self.fail(f"{error}\n{log[-4000:]}")
            with ZipFile(result["archive_path"]) as archive:
                expected = {"article.tex", "article.pdf", "article.xml", "log.txt", "project/submission/paper.tex",
                            "project/submission/parts/text.tex", "project/submission/refs.bib",
                            "project/submission/figures/sample.png"}
                self.assertEqual(set(archive.namelist()), expected)
                self.assertTrue(archive.read("article.pdf").startswith(b"%PDF-"))
                xml = ElementTree.fromstring(archive.read("article.xml"))
                self.assertEqual(xml.get("{http://www.w3.org/XML/1998/namespace}lang"), "ru")
                self.assertEqual(xml.findtext(".//article-title"), metadata.title)
                self.assertEqual(xml.findtext(".//surname"), "Иванова")
                self.assertIn("НГУ", "".join(xml.find(".//aff").itertext()))
                self.assertEqual(xml.findtext(".//kwd"), "Ключевое слово")
                self.assertEqual(xml.findtext(".//article-id"), issue.doi)
                self.assertEqual(xml.findtext(".//fpage"), "15")
                self.assertIn("Included text", "".join(xml.find("body").itertext()))
                self.assertIsNotNone(xml.find(".//ref-list/ref"))
                self.assertIn("The Reference", "".join(xml.find(".//ref-list").itertext()))
                graphic = xml.find(".//graphic")
                self.assertEqual(graphic.get("{http://www.w3.org/1999/xlink}href"), "project/submission/figures/sample.png")
                self.assertNotIn("undefined references", archive.read("log.txt").decode().rsplit("$ xelatex", 1)[-1])

    def test_invalid_inputs_leave_a_log(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "invalid.zip"
            source.write_bytes(b"not a zip")
            broken_tex = root / "broken.tex"
            broken_tex.write_text(r"\documentclass{article}\usepackage{missing-project-package}\begin{document}Text\end{document}")
            unknown_command = root / "unknown.tex"
            unknown_command.write_text(r"\documentclass{article}\begin{document}\unknownDraftCommand Text\end{document}")
            for file, message in ((source, "распаковать"), (broken_tex, "пакет"), (unknown_command, "неизвестная команда")):
                with self.subTest(file=file), patch.object(conversion, "RESULTS_DIR", root / "results"):
                    with self.assertRaisesRegex(conversion.ConversionError, message):
                        conversion.convert_document(file.stem, str(file))
                    log = (root / "results" / file.stem / "log.txt").read_text(encoding="utf-8")
                    self.assertIn(message, log)

import re
import unicodedata

from app.services.journal import normalized, raw, text_of


NUMBER = re.compile(r"\(\s*(?P<number>(?:[A-ZА-Я]\.)?\d{1,4}(?:\.\d{1,4}){0,2}[a-zа-я]?)\s*\)(?P<punct>[,.;]?)$")
RELATION = re.compile(r"[=≈≠≤≥]")
LEFT_SIDE = re.compile(r"[\wα-ωΑ-Ω.,+\-−*×/()[\]{}]+")
WHITESPACE = {"Space", "SoftBreak", "LineBreak"}
ACCENT_COMMANDS = {
    "\u0302": "hat", "\u0303": "tilde", "\u0304": "bar",
    "\u0307": "dot", "\u0308": "ddot", "\u20d7": "vec",
}
DETACHED_ACCENTS = "hat|widehat|bar|overline|vec|tilde|widetilde|dot|ddot"
STYLED_ACCENT = re.compile(r"\\mathit\{([A-Za-z])\\(" + DETACHED_ACCENTS + r")\{\}\}")
MATH_ACCENT = re.compile(
    r"\\(?:text|textnormal|textrm)\{[^{}]*\}|\\[A-Za-z]+|\\[^A-Za-z]|"
    r"(?P<base>[A-Za-z])\\(?P<accent>" + DETACHED_ACCENTS + r")\{\}|"
    r"[A-Za-z][" + "".join(ACCENT_COMMANDS) + r"]+|[^\x00-\x7f]"
)
TEXT_SYMBOL = re.compile(
    r"(?P<cluster>[A-Za-z][" + "".join(ACCENT_COMMANDS) + r"]+)|"
    r"[\u00b2\u00b3\u00b9\u00bc-\u00be\u2032-\u2037\u2070-\u22ff"
    r"\u27c0-\u27ff\u2900-\u2aff\U0001d400-\U0001d7ff]|"
    r"(?P<latin>[\u00c0-\u024f\u1e00-\u1eff])"
)


def latin_accent(value: str) -> tuple[str, str] | None:
    base, *marks = unicodedata.normalize("NFD", value)
    if base.isascii() and base.isalpha() and marks and all(mark in ACCENT_COMMANDS for mark in marks):
        return base, "".join(marks)
    return None


def repair_word_math(value: str) -> str:
    """Reattach accents that Pandoc emitted as empty commands or Unicode letters."""
    value = STYLED_ACCENT.sub(r"\\\2{\\mathit{\1}}", value)

    def replace(match: re.Match) -> str:
        if match["accent"]:
            return rf"\{match['accent']}{{{match['base']}}}"
        accented = latin_accent(match[0])
        if accented is None:
            return match[0]
        base, marks = accented
        for mark in marks:
            base = rf"\{ACCENT_COMMANDS[mark]}{{{base}}}"
        return base

    return MATH_ACCENT.sub(replace, value)


def use_pdf_symbol_fonts(value) -> None:
    """Add font fallbacks to prose in the LaTeX copy of the Pandoc AST."""
    if isinstance(value, dict):
        for child in value.values():
            use_pdf_symbol_fonts(child)
    elif isinstance(value, list):
        updated = []
        for child in value:
            if isinstance(child, dict) and child.get("t") == "Str":
                text = child["c"]
                start = 0
                for match in TEXT_SYMBOL.finditer(text):
                    symbol = match[0]
                    if match["latin"] and latin_accent(symbol) is None:
                        continue
                    if match.start() > start:
                        updated.append({"t": "Str", "c": text[start:match.start()]})
                    command = "vestnikTextAccent" if match["cluster"] else "vestnikTextGlyph"
                    updated.append(raw(rf"\{command}{{{symbol}}}", inline=True))
                    start = match.end()
                if start < len(text) or not text:
                    updated.append({"t": "Str", "c": text[start:]})
            else:
                use_pdf_symbol_fonts(child)
                updated.append(child)
        value[:] = updated


def split_number(inlines: list[dict]) -> tuple[list[dict], re.Match | None]:
    """Отделяет номер, записанный текстом после формулы."""
    end = len(inlines)
    while end and inlines[end - 1]["t"] in WHITESPACE:
        end -= 1
    tail = ""
    for index in range(end - 1, max(-1, end - 7), -1):
        node = inlines[index]
        if node["t"] not in WHITESPACE | {"Str"}:
            break
        token = text_of(node)
        tail = token + tail
        match = NUMBER.search(tail)
        if match:
            if token[:match.start()].strip():
                break
            content = inlines[:index]
            while content and content[-1]["t"] in WHITESPACE:
                content.pop()
            return content, match
    return inlines, None


def is_formatted_formula(inlines: list[dict]) -> bool:
    """Проверяет, похоже ли уравнение из форматированных символов на формулу."""
    if any(node["t"] in {"LineBreak", "SoftBreak", "Math", "Image", "Note"} for node in inlines):
        return False
    left, *right = RELATION.split(normalized(text_of(inlines)), maxsplit=1)
    compact_left = re.sub(r"\s*([+\-−*/×])\s*", r"\1", left.strip())
    if not right or not right[0].strip() or not LEFT_SIDE.fullmatch(compact_left):
        return False

    def has_index(nodes: list[dict]) -> bool:
        return any(node["t"] in {"Subscript", "Superscript"}
                   or (node["t"] in {"Emph", "Strong", "Underline"} and has_index(node["c"]))
                   for node in nodes)

    return has_index(inlines) or bool(re.search(r"[+\-−*/×÷^]", right[0]))


def format_numbered_equations(blocks: list[dict]) -> tuple[list[dict], int]:
    """Использует ручной номер DOCX как правую метку отдельной формулы."""
    result = []
    count = 0
    pos = 0
    while pos < len(blocks):
        block = blocks[pos]
        pos += 1
        if block["t"] != "Para":
            result.append(block)
            continue
        # Pandoc DOCX может добавлять после OMML нулевой пробел для переноса.
        inlines = [node for node in block["c"] if node != {"t": "Str", "c": "\u200b"}]
        formula, number = split_number(inlines)
        next_is_number = False
        if number is None and pos < len(blocks) and blocks[pos]["t"] == "Para":
            number = NUMBER.fullmatch(normalized(text_of(blocks[pos])))
            next_is_number = number is not None
        if number is None or not formula:
            result.append(block)
            continue

        native_math = formula[0]["t"] == "Math" and (
            len(formula) == 1 or (len(formula) == 2 and formula[1]["t"] == "Str" and formula[1]["c"] in ",.;")
        )
        if native_math:
            contents = [raw(formula[0]["c"][1] + text_of(formula[1:]), inline=True)]
        elif is_formatted_formula(formula):
            contents = [raw(r"\text{", inline=True), *formula, raw("}", inline=True)]
        else:
            result.append(block)
            continue

        result.append({"t": "Plain", "c": [
            raw(r"\begin{equation*}", inline=True), *contents,
            raw(number["punct"] + rf"\tag{{{number['number']}}}\end{{equation*}}", inline=True),
        ]})
        count += 1
        pos += next_is_number
    return result, count

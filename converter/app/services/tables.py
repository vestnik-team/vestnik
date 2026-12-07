"""Сохраняет сетку и рассчитывает перенос простых таблиц Word."""

from app.services.journal import raw


def border_values(element, word):
    if element is None:
        return {}
    aliases = {"start": "left", "end": "right"}
    sides = {}
    for edge in element:
        name = edge.tag.removeprefix(word)
        value = edge.get(f"{word}val")
        if value is not None:
            sides[aliases.get(name, name)] = value
    return sides


def has_full_grid(table, word, table_borders):
    rows = []
    for row in table.findall(f"./{word}tr"):
        row_borders = {
            **table_borders,
            **border_values(row.find(f"./{word}tblPrEx/{word}tblBorders"), word),
        }
        rows.append([
            (row_borders, border_values(cell.find(f"./{word}tcPr/{word}tcBorders"), word))
            for cell in row.findall(f"./{word}tc")
        ])
    if not rows or not rows[0] or any(len(row) != len(rows[0]) for row in rows):
        return False

    def side(cell, name, fallback):
        inherited, direct = cell
        return direct.get(name, inherited.get(fallback, "none"))

    def visible(*values):
        return "nil" not in values and any(value != "none" for value in values)

    for y, row in enumerate(rows):
        for x, cell in enumerate(row):
            if y == 0:
                top = visible(side(cell, "top", "top"))
            else:
                top = visible(side(cell, "top", "insideH"), side(rows[y - 1][x], "bottom", "insideH"))
            if x == 0:
                left = visible(side(cell, "left", "left"))
            else:
                left = visible(side(cell, "left", "insideV"), side(row[x - 1], "right", "insideV"))
            if not top or not left:
                return False
            if y == len(rows) - 1 and not visible(side(cell, "bottom", "bottom")):
                return False
            if x == len(row) - 1 and not visible(side(cell, "right", "right")):
                return False
    return True


def mark_word_grids(blocks, document, styles, word_ns):
    word = f"{{{word_ns}}}"
    word_tables = document.findall(f"./{word}body/{word}tbl")
    tables = [block for block in blocks if block["t"] == "Table"]
    if len(word_tables) != len(tables):
        return

    table_styles = {}
    default_style = ""
    if styles is not None:
        for style in styles.findall(f"./{word}style"):
            if style.get(f"{word}type") == "table":
                name = style.get(f"{word}styleId")
                table_styles[name] = style
                if style.get(f"{word}default") in {"1", "true"}:
                    default_style = name

    for source, target in zip(word_tables, tables):
        style = source.find(f"./{word}tblPr/{word}tblStyle")
        name = style.get(f"{word}val") if style is not None else default_style
        border_layers = [source.find(f"./{word}tblPr/{word}tblBorders")]
        visited = set()
        while name in table_styles and name not in visited:
            visited.add(name)
            table_style = table_styles[name]
            border_layers.append(table_style.find(f"./{word}tblPr/{word}tblBorders"))
            parent = table_style.find(f"./{word}basedOn")
            name = parent.get(f"{word}val") if parent is not None else ""

        borders = {}
        for layer in reversed(border_layers):
            borders.update(border_values(layer, word))
        if has_full_grid(source, word, borders):
            target["c"][0][1].append("vestnik-word-grid")


def format_tables(blocks, nodes):
    result = []
    for block in blocks:
        if block["t"] == "Div" and "vestnik-table-with-captions" in block["c"][0][1]:
            *captions, table = block["c"][1]
            rendered = simple_table(table, captions, nodes)
            result.extend(rendered or [raw(r"\Needspace{9\baselineskip}"), *captions, table])
        elif block["t"] == "Table":
            result.extend(simple_table(block, [], nodes) or [block])
        else:
            result.append(block)
    return result


def simple_table(table, captions, nodes):
    attributes, caption, columns, head, bodies, foot = table["c"]
    grid = "vestnik-word-grid" in attributes[1]
    attributes[1][:] = [name for name in attributes[1] if name != "vestnik-word-grid"]
    if attributes[0] or any(caption) or len(bodies) != 1 or foot[1]:
        return None
    _, row_headers, intermediate, body_rows = bodies[0]
    if row_headers or intermediate or not body_rows or not columns:
        return None

    for row in head[1] + body_rows:
        cells = row[1]
        if len(cells) != len(columns):
            return None
        for cell in cells:
            if cell[2:4] != [1, 1] or any(block["t"] not in {"Plain", "Para"} for block in cell[4]):
                return None
            if any(node.get("t") in {"Note", "RawInline", "Image", "LineBreak"} for node in nodes(cell[4])):
                return None

    align = {"AlignLeft": r"\raggedright", "AlignRight": r"\raggedleft", "AlignCenter": r"\centering"}
    fractions = [width.get("c", 0) if width["t"] == "ColWidth" else 0 for _, width in columns]
    unspecified = fractions.count(0)
    if unspecified:
        default = max(1 - sum(fractions), unspecified / len(columns)) / unspecified
        fractions = [fraction or default for fraction in fractions]
    total = sum(fractions)
    count = len(columns)
    available = rf"\dimexpr\linewidth-{2 * count}\tabcolsep-1pt"
    if grid:
        available += rf"-{count + 1}\arrayrulewidth"
    available += r"\relax"
    specification = []
    for (alignment, _), fraction in zip(columns, fractions):
        column = align.get(alignment["t"], r"\raggedright")
        specification.append(rf">{{{column}\arraybackslash}}p{{{fraction / total:.7f}{available}}}")
    spec = "|" + "|".join(specification) + "|" if grid else "".join(specification)

    horizontal = r"\hline" if grid else r"\toprule"
    header = [raw(horizontal + "\n", inline=True)]
    header.extend(row_inlines(head[1], grid))
    if head[1] and not grid:
        header.append(raw(r"\midrule", inline=True))
    body = row_inlines(body_rows, grid)
    if not grid:
        body.append(raw(r"\bottomrule", inline=True))

    command = r"\vestnikPlaceTable" if len(head[1]) + len(body_rows) <= 36 else r"\vestnikLongTable"
    return [
        raw(command + "{"),
        *captions,
        {"t": "Plain", "c": [
            raw("}{" + spec + "}{", inline=True),
            *header,
            raw("}{", inline=True),
            *body,
            raw("}", inline=True),
        ]},
    ]


def row_inlines(rows, grid):
    result = []
    for _, cells in rows:
        for index, cell in enumerate(cells):
            if index:
                result.append(raw(" & ", inline=True))
            for paragraph_index, paragraph in enumerate(cell[4]):
                if paragraph_index:
                    result.append(raw(r"\newline{} ", inline=True))
                result.append(raw(r"\hspace{0pt}", inline=True))
                result.extend(paragraph["c"])
        result.append(raw(r"\tabularnewline" + (r"\hline" if grid else "") + "\n", inline=True))
    return result

"""Strict UTF-16 <-> Unicode code-point position translation.

LSP wire positions and `symfony-lsp check --format=json` coordinates count
UTF-16 code units, while Python strings and SolidLSP internal positions count
Unicode code points. Non-BMP characters (e.g. emoji) occupy 2 UTF-16 units
but 1 code point.
"""
from __future__ import annotations

import re

from .models import Position, Range

_LINE_BREAK_RE = re.compile(r"\r\n|\r|\n")


def _line_at(text: str, line_number: int) -> str:
    if type(line_number) is not int or line_number < 0:
        raise ValueError("Position line must be a non-negative integer")
    lines = _LINE_BREAK_RE.split(text)
    if line_number >= len(lines):
        raise ValueError(f"Position line {line_number} exceeds document EOF ({len(lines)} lines)")
    return lines[line_number]


def utf16_to_codepoint(text: str, line_number: int, column: int) -> int:
    """Convert a 0-based UTF-16 code-unit column to a Python code-point offset.

    Clamps beyond-EOL columns per LSP specification and rejects split surrogate
    boundaries instead of silently shifting offsets.
    """
    if type(column) is not int or column < 0:
        raise ValueError("Position character must be a non-negative integer")
    line = _line_at(text, line_number)
    encoded = line.encode("utf-16-le")
    byte_offset = min(column * 2, len(encoded))
    try:
        return len(encoded[:byte_offset].decode("utf-16-le", errors="strict"))
    except UnicodeDecodeError as error:
        raise ValueError(
            f"UTF-16 column {column} on line {line_number} splits a surrogate pair"
        ) from error


def codepoint_to_utf16(text: str, line_number: int, column: int) -> int:
    """Convert a 0-based Python code-point column to a UTF-16 code-unit offset."""
    if type(column) is not int or column < 0:
        raise ValueError("Position character must be a non-negative integer")
    line = _line_at(text, line_number)
    return len(line[:column].encode("utf-16-le")) // 2


def convert_range_utf16_to_codepoint(
    text: str,
    start_line: int,
    start_character: int,
    end_line: int,
    end_character: int,
) -> Range:
    """Translate an end-exclusive UTF-16 range to Python code-point positions."""
    return Range(
        start=Position(
            line=start_line,
            character=utf16_to_codepoint(text, start_line, start_character),
        ),
        end=Position(
            line=end_line,
            character=utf16_to_codepoint(text, end_line, end_character),
        ),
    )

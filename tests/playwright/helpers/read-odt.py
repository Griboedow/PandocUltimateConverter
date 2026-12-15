#!/usr/bin/env python3
"""Read visible paragraph/heading text, including native ODT table headers."""

import sys
import xml.etree.ElementTree as ET
from zipfile import ZipFile


TEXT = "{urn:oasis:names:tc:opendocument:xmlns:text:1.0}"


def visible_text(node):
    parts = [node.text or ""]
    for child in node:
        if child.tag == TEXT + "s":
            parts.append(" " * int(child.get(TEXT + "c", "1")))
        elif child.tag == TEXT + "tab":
            parts.append("\t")
        elif child.tag == TEXT + "line-break":
            parts.append("\n")
        else:
            parts.append(visible_text(child))
        parts.append(child.tail or "")
    return "".join(parts)


if __name__ == "__main__":
    with ZipFile(sys.argv[1]) as archive:
        document = ET.fromstring(archive.read("content.xml"))
    print("\n".join(visible_text(node) for node in document.iter()
                    if node.tag in {TEXT + "p", TEXT + "h"}))

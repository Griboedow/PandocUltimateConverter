#!/usr/bin/env python3
"""Independent document oracles; never use Pandoc to read back its own output."""

import base64
import hashlib
from html.parser import HTMLParser
import json
from pathlib import Path
import posixpath
import re
import subprocess
import sys
from urllib.parse import unquote
import xml.etree.ElementTree as ET
from zipfile import ZipFile


class HtmlTree(HTMLParser):
    VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "wbr"}

    def __init__(self, source):
        super().__init__(convert_charrefs=True)
        self.root = ET.Element("document")
        self.stack = [self.root]
        self.feed(source)

    def handle_starttag(self, tag, attrs):
        node = ET.SubElement(self.stack[-1], tag, dict((k, v or "") for k, v in attrs))
        if tag not in self.VOID:
            self.stack.append(node)

    def handle_endtag(self, tag):
        for i in range(len(self.stack) - 1, 0, -1):
            if self.stack[i].tag == tag:
                del self.stack[i:]
                break

    def handle_data(self, data):
        parent = self.stack[-1]
        if len(parent):
            parent[-1].tail = (parent[-1].tail or "") + data
        else:
            parent.text = (parent.text or "") + data


def label(node):
    return "".join(node.itertext()).strip()


def local_tag(node):
    return node.tag.rsplit("}", 1)[-1]


class ExportChecks:
    def __init__(self, directory):
        self.directory = Path(directory)
        self.manifest = json.loads((self.directory / "manifest.json").read_text())
        self.passed = []

    def check(self, condition, message):
        if not condition:
            raise AssertionError(message)
        self.passed.append(message)
        print("PASS:", message, flush=True)

    def content(self, fmt, text):
        for expected in [self.manifest["first"], self.manifest["second"], "Alpha source chapter.",
                         "Beta destination chapter.", "Amber", "Cedar", "[[" + self.manifest["alias"] + "#Steps]]"]:
            self.check(expected in text, f"{fmt}: preserved {expected}")

    def links(self, fmt, links):
        expected = {"continue": self.manifest["second"], "back": self.manifest["first"], "section": "Steps"}
        for name, heading in expected.items():
            self.check(name in links and links[name].get("heading") == heading,
                       f"{fmt}: {name} resolves to the actual heading {heading}")
        same = self.manifest["alias_is_same"]
        for name, heading, external in [("next", self.manifest["second"], self.manifest["alias"]),
                                        (self.manifest["alias"] + "#Steps", "Steps", self.manifest["alias"] + "#Steps")]:
            self.check(name in links and (links[name].get("heading") == heading if same else
                                         unquote(links[name].get("external", "")) == external),
                       f"{fmt}: {name} obeys the actual wiki capitalization setting")

    def image(self, fmt, data):
        self.check(hashlib.sha256(data).hexdigest() == self.manifest["image_sha256"],
                   f"{fmt}: referenced image preserves original PNG bytes")

    def web(self, fmt):
        archive = ZipFile(self.directory / "output.epub") if fmt == "epub" else None
        try:
            docs = ({name: ET.fromstring(archive.read(name)) for name in archive.namelist() if name.endswith(".xhtml")}
                    if archive else {"output.html": HtmlTree((self.directory / "output.html").read_text()).root})
            anchors = {}
            for name, root in docs.items():
                for node in root.iter():
                    if node.get("id"):
                        key = (name, node.get("id"))
                        self.check(key not in anchors, f"{fmt}: unique destination {key}")
                        anchors[key] = node
            links = {}
            images = []
            for name, root in docs.items():
                for node in root.iter():
                    if local_tag(node) == "a":
                        href = unquote(node.get("href", ""))
                        entry = {"external": href}
                        if "#" in href:
                            document, fragment = href.split("#", 1)
                            target = posixpath.normpath(posixpath.join(posixpath.dirname(name), document)) if document else name
                            dest = anchors.get((target, fragment))
                            if dest is not None:
                                heading = dest if re.fullmatch("h[1-6]", local_tag(dest)) else next(
                                    (n for n in dest.iter() if re.fullmatch("h[1-6]", local_tag(n))), None)
                                entry = {"heading": label(heading) if heading is not None else None}
                        links[label(node)] = entry
                    if local_tag(node) == "img":
                        src = node.get("src", "")
                        if archive:
                            path = posixpath.normpath(posixpath.join(posixpath.dirname(name), unquote(src)))
                            images.append(archive.read(path))
                        else:
                            self.check(src.startswith("data:image/png;base64,"), "html: image is self contained")
                            images.append(base64.b64decode(src.split(",", 1)[1], validate=True))
            self.content(fmt, "\n".join(label(root) for root in docs.values()))
            self.links(fmt, links)
            self.check(len(images) == 1, f"{fmt}: one referenced embedded image")
            self.image(fmt, images[0])
            tables = [n for root in docs.values() for n in root.iter() if local_tag(n) == "table"]
            self.check(any("Amber" in label(n) and "Cedar" in label(n) for n in tables), f"{fmt}: table cells remain a table")
        finally:
            if archive:
                archive.close()

    def docx(self):
        w = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
        r = "{http://schemas.openxmlformats.org/officeDocument/2006/relationships}"
        with ZipFile(self.directory / "output.docx") as archive:
            root = ET.fromstring(archive.read("word/document.xml"))
            rels = {n.get("Id"): n.get("Target") for n in ET.fromstring(archive.read("word/_rels/document.xml.rels"))}
            nodes = list(root.iter())
            bookmarks = {}
            for i, node in enumerate(nodes):
                if node.tag == w + "bookmarkStart":
                    key = node.get(w + "name")
                    self.check(key not in bookmarks, "docx: unique bookmark " + key)
                    bookmarks[key] = next((label(n) for n in nodes[i + 1:] if n.tag == w + "t"), None)
            links = {}
            for node in root.iter(w + "hyperlink"):
                links[label(node)] = ({"heading": bookmarks.get(node.get(w + "anchor"))} if node.get(w + "anchor") else
                                      {"external": rels.get(node.get(r + "id"), "")})
            self.content("docx", " ".join(label(n) for n in root.iter(w + "t")))
            self.links("docx", links)
            embedded = [n.get(r + "embed") for n in root.iter() if local_tag(n) == "blip" and n.get(r + "embed")]
            self.check(len(embedded) == 1, "docx: one referenced embedded image")
            self.image("docx", archive.read(posixpath.normpath("word/" + rels[embedded[0]])))
            self.check(any("Amber" in label(t) and "Cedar" in label(t) for t in root.iter(w + "tbl")),
                       "docx: table cells remain a native Word table")

    def odt(self):
        t = "{urn:oasis:names:tc:opendocument:xmlns:text:1.0}"
        x = "{http://www.w3.org/1999/xlink}"
        with ZipFile(self.directory / "output.odt") as archive:
            root = ET.fromstring(archive.read("content.xml"))
            bookmarks = {}
            for heading in root.iter(t + "h"):
                for bookmark in heading.iter(t + "bookmark-start"):
                    key = bookmark.get(t + "name")
                    self.check(key not in bookmarks, "odt: unique bookmark " + key)
                    bookmarks[key] = label(heading)
            links = {}
            for node in root.iter(t + "a"):
                href = unquote(node.get(x + "href", ""))
                links[label(node)] = {"heading": bookmarks.get(href[1:])} if href.startswith("#") else {"external": href}
            self.content("odt", " ".join(root.itertext()))
            self.links("odt", links)
            images = [node.get(x + "href") for node in root.iter() if local_tag(node) == "image"]
            self.check(len(images) == 1, "odt: one referenced embedded image")
            self.image("odt", archive.read(unquote(images[0])))
            self.check(any("Amber" in label(t) and "Cedar" in label(t) for t in root.iter() if local_tag(t) == "table"),
                       "odt: table cells remain a native ODT table")

    @staticmethod
    def rtf_groups(source):
        stack, groups = [], []
        i = 0
        while i < len(source):
            if source[i] == "\\" and i + 1 < len(source) and source[i + 1] in "{}\\":
                i += 2
                continue
            if source[i] == "{":
                stack.append(i)
            elif source[i] == "}" and stack:
                start = stack.pop()
                groups.append((start, i + 1, source[start:i + 1]))
            i += 1
        if stack:
            raise AssertionError("rtf: unclosed group")
        return sorted(groups)

    @staticmethod
    def rtf_text(source):
        # The fixture has ASCII labels. Escaped braces/backslashes are preserved.
        source = source.replace("\\\\", "\x00").replace("\\{", "\x01").replace("\\}", "\x02")
        source = re.sub(r"\\[a-zA-Z]+-?\d* ?|\\\*", "", source)
        return source.replace("{", "").replace("}", "").replace("\x00", "\\").replace("\x01", "{").replace("\x02", "}").strip()

    def rtf(self):
        source = (self.directory / "output.rtf").read_text()
        groups = self.rtf_groups(source)
        bookmarks = {}
        for start, end, group in groups:
            match = re.fullmatch(r"\{\\\*\\bkmkstart ([A-Za-z][A-Za-z0-9_]{0,39})\}", group)
            if match:
                key = match[1]
                ending = "{\\*\\bkmkend " + key + "}"
                self.check(key not in bookmarks and source.count(ending) == 1, "rtf: paired unique bookmark " + key)
                bookmarks[key] = self.rtf_text(source[end:source.index(ending, end)])
        self.check(len(bookmarks) >= 3, "rtf: chapters and section have real native bookmarks")
        links = {}
        for start, end, group in groups:
            if not group.startswith("{\\field"):
                continue
            parts = self.rtf_groups(group)
            instruction = next((self.rtf_text(s) for _, _, s in parts if s.startswith("{\\*\\fldinst")), "")
            text = next((self.rtf_text(s) for _, _, s in parts if s.startswith("{\\fldrslt")), "")
            match = re.fullmatch(r'HYPERLINK\s+(\\l\s+)?"([^\"]+)"', instruction.strip())
            self.check(match is not None, "rtf: valid HYPERLINK instruction for " + text)
            if text == "continue":
                self.check(re.search(r"\\b(?:\s|\\|\})", group) is not None, "rtf: internal link retains the bold label")
            if text == "next":
                self.check(re.search(r"\\i(?:\s|\\|\})", group) is not None, "rtf: alias link retains the italic label")
            links[text] = {"heading": bookmarks.get(match[2])} if match[1] else {"external": match[2]}
        self.content("rtf", self.rtf_text(source))
        self.links("rtf", links)
        pictures = [s for _, _, s in groups if s.startswith("{\\pict")]
        self.check(len(pictures) == 1, "rtf: one embedded picture")
        png = re.search(r"\b(89504e47[0-9a-fA-F\s]+)\}", pictures[0])
        self.check(png is not None, "rtf: picture contains native PNG data")
        self.image("rtf", bytes.fromhex(png[1]))
        self.check("\\trowd" in source and source.count("\\cell}") == 4, "rtf: table cells remain native RTF cells")

    def pdf(self):
        from pypdf import PdfReader
        reader = PdfReader(self.directory / "output.pdf")
        self.content("pdf", "\n".join(page.extract_text() for page in reader.pages))
        bbox = ET.fromstring(subprocess.check_output(["pdftotext", "-bbox", str(self.directory / "output.pdf"), "-"], timeout=30))
        word_pages = [n for n in bbox.iter() if local_tag(n) == "page"]
        page_ids = {page.indirect_reference.idnum: i for i, page in enumerate(reader.pages)}
        links, image_data = {}, []
        for i, page in enumerate(reader.pages):
            height = float(page.mediabox.height)
            words = [n for n in word_pages[i].iter() if local_tag(n) == "word"]
            for ref in page.get("/Annots", []):
                annotation = ref.get_object()
                if annotation.get("/Subtype") != "/Link":
                    continue
                x1, y1, x2, y2 = map(float, annotation["/Rect"])
                text = " ".join(label(w) for w in words if x1 - 1 <= (float(w.get("xMin")) + float(w.get("xMax"))) / 2 <= x2 + 1
                                and height - y2 - 1 <= (float(w.get("yMin")) + float(w.get("yMax"))) / 2 <= height - y1 + 1)
                action = annotation.get("/A", {})
                destination = annotation.get("/Dest", action.get("/D"))
                if destination is not None:
                    if isinstance(destination, str):
                        named = reader.named_destinations[destination]
                        destination = named.dest_array
                    dest_page = page_ids.get(destination[0].idnum)
                    self.check(dest_page is not None and destination[1] == "/XYZ", "pdf: native destination exists for " + text)
                    dest_top = float(reader.pages[dest_page].mediabox.height) - float(destination[3])
                    candidates = [label(w) for w in word_pages[dest_page].iter() if local_tag(w) == "word"
                                  and abs(float(w.get("yMin")) - dest_top) <= 3
                                  and label(w) in [self.manifest["first"], self.manifest["second"], "Steps"]]
                    self.check(len(candidates) == 1, "pdf: destination lands on the actual heading for " + text)
                    links[text] = {"heading": candidates[0]}
                else:
                    links[text] = {"external": str(action.get("/URI", ""))}
            for ref in page["/Resources"].get("/XObject", {}).values():
                image = ref.get_object()
                if image.get("/Subtype") == "/Image":
                    self.check(image["/Width"] == 3 and image["/Height"] == 2 and image["/BitsPerComponent"] == 8
                               and image["/ColorSpace"] == "/DeviceRGB", "pdf: embedded image has the source dimensions and color space")
                    image_data.append(image.get_data().hex())
        self.links("pdf", links)
        self.check(image_data == [self.manifest["image_rgb"]], "pdf: embedded image preserves all original RGB pixels")

    def run(self):
        failures = {}
        for fmt in self.manifest["formats"]:
            try:
                if fmt in ("html", "epub"):
                    self.web(fmt)
                else:
                    getattr(self, fmt)()
            except Exception as error:
                failures[fmt] = f"{type(error).__name__}: {error}"
                print("FAIL:", fmt, failures[fmt], file=sys.stderr, flush=True)
        (self.directory / "verification.json").write_text(json.dumps({
            "checks": self.passed, "failures": failures, "status": "failed" if failures else "passed"
        }, indent=2) + "\n")
        return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(ExportChecks(sys.argv[1]).run())

#!/usr/bin/env python3
"""Deny Ghostscript-backed formats in the ImageMagick security policy.

ImageMagick renders the PostScript/PDF family through Ghostscript, so the
base image denies those formats. The deny covers the coder modules (which
covers every format registered under them) and, explicitly, each registered
coder name and alias, so no alias such as EPSF or EPSI slips past a rule
that only names EPS.

The packaged policy file is parsed as XML and the rules are appended to
its root element. An unexpected packaged structure therefore fails the
image build instead of silently shipping without the restrictions. After
writing, the file is re-parsed and the effective policy reported by
ImageMagick itself is checked, so the build also fails if the installed
rules do not take effect.

Usage: imagemagick-policy.py [policy.xml]
With an explicit path argument the identify check is skipped; that mode
exists for testing this script outside the image build.
"""

import subprocess
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

DEFAULT_POLICY = Path("/etc/ImageMagick-7/policy.xml")

# Coder modules that render through Ghostscript (XPS is denied with them,
# as before). Denying a module covers all formats registered under it.
MODULES = ("PS", "PS2", "PS3", "PDF", "XPS", "EPT")

# Every coder name registered under those modules, aliases included:
# EPI/EPSF/EPSI under PS, EPS2/EPS3, EPT2/EPT3, and AI/EPDF/PDFA/
# POCKETMOD under PDF. Listed explicitly so the restriction does not
# depend on module matching alone.
CODERS = (
    "AI",
    "EPDF",
    "EPI",
    "EPS",
    "EPS2",
    "EPS3",
    "EPSF",
    "EPSI",
    "EPT",
    "EPT2",
    "EPT3",
    "PDF",
    "PDFA",
    "POCKETMOD",
    "PS",
    "PS2",
    "PS3",
    "XPS",
)

RULES = [("module", name) for name in MODULES] + [
    ("coder", name) for name in CODERS
]


def fail(message):
    sys.exit(f"imagemagick-policy: {message}")


def load(path):
    try:
        tree = ET.parse(path)
    except (OSError, ET.ParseError) as error:
        fail(f"cannot parse {path}: {error}")
    root = tree.getroot()
    if root.tag != "policymap":
        fail(f"{path} root element is {root.tag!r}, expected 'policymap'")
    return tree, root


def install(path):
    tree, root = load(path)
    root.append(
        ET.Comment(
            " Deny Ghostscript-backed formats: ImageMagick renders the "
            "PS/PDF/EPS/XPS family through Ghostscript. PdfHandler calls "
            "Ghostscript directly and is unaffected. "
        )
    )
    for domain, pattern in RULES:
        # Appended last, so these rules win over any packaged rule for
        # the same domain and pattern (last matching policy wins).
        ET.SubElement(
            root,
            "policy",
            {"domain": domain, "rights": "none", "pattern": pattern},
        )
    ET.indent(tree, space="  ")
    tree.write(path, encoding="UTF-8", xml_declaration=True)


def verify_file(path):
    _, root = load(path)
    # Last matching rule wins, so keep only the final rights per rule.
    effective = {}
    for policy in root.findall("policy"):
        effective[(policy.get("domain"), policy.get("pattern"))] = policy.get(
            "rights"
        )
    for domain, pattern in RULES:
        rights = effective.get((domain, pattern))
        if rights != "none":
            fail(
                f"{path}: {domain} {pattern} has rights {rights!r}, "
                "expected 'none'"
            )


def verify_effective():
    """Check the policy ImageMagick itself reports in this image."""
    result = subprocess.run(
        ["identify", "-list", "policy"],
        capture_output=True,
        text=True,
        check=False,
    )
    print(result.stdout, end="")
    if result.returncode != 0:
        fail(f"identify -list policy failed: {result.stderr.strip()}")
    for pattern in sorted({pattern for _, pattern in RULES}):
        if f"pattern: {pattern}\n" not in result.stdout:
            fail(f"effective policy has no rule for pattern {pattern}")
    if result.stdout.count("rights: None") < len(RULES):
        fail("effective policy does not deny every installed rule")

    # Evidence for the build log: which of these formats this image
    # actually registers, and under which module.
    result = subprocess.run(
        ["identify", "-list", "format"],
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        fail(f"identify -list format failed: {result.stderr.strip()}")
    print("Ghostscript-backed formats registered in this image:")
    for line in result.stdout.splitlines():
        fields = line.split()
        if fields and fields[0].rstrip("*") in CODERS:
            print(line)


def main():
    path = Path(sys.argv[1]) if len(sys.argv) > 1 else DEFAULT_POLICY
    install(path)
    verify_file(path)
    if len(sys.argv) == 1:
        verify_effective()
    print(f"imagemagick-policy: {len(RULES)} deny rules installed in {path}")


if __name__ == "__main__":
    main()

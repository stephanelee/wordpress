"""Prepare or verify one WordPress plugin release from the repository root."""

import argparse
import hashlib
import os
from pathlib import Path
import re
import subprocess
import zipfile

PLUGINS = ("orchard-object-cache", "orchard-page-cache")
VERSION = r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)"


def fail(message):
    raise SystemExit(message)


def source_files(root):
    tracked = subprocess.check_output(["git", "ls-files", "-z", "--", str(root)])
    files = [Path(os.fsdecode(name)) for name in tracked.split(b"\0") if name]
    if not files or any(path.is_symlink() or not path.is_file() for path in files):
        fail("The plugin source must consist of tracked regular files.")
    return {path.relative_to(root.parent).as_posix(): path for path in files}


def superseded_archives(ref, folder, slug, stable):
    directory = folder / "releases"
    paths = subprocess.check_output(
        ["git", "ls-tree", "-r", "--name-only", ref, "--", str(directory)], text=True
    ).splitlines()
    retained = directory / f"{slug}-{stable}.zip"
    if str(retained) not in paths:
        fail(f"Missing previous release ZIP: {retained}")
    obsolete = []
    for path in map(Path, paths):
        match = re.fullmatch(rf"{re.escape(slug)}-({VERSION})\.zip", path.name)
        if path.parent == directory and match and path != retained:
            if tuple(map(int, match[1].split("."))) >= tuple(map(int, stable.split("."))):
                fail(f"Unexpected release ZIP newer than the stable tag: {path}")
            obsolete.append(path)
    return obsolete


def pack(archive, files):
    # Stable ordering, timestamps and permissions make the ZIP reproducible.
    temporary = archive.with_suffix(".zip.tmp")
    with zipfile.ZipFile(temporary, "w") as output:
        for name, path in sorted(files.items()):
            entry = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            output.writestr(entry, path.read_bytes(), zipfile.ZIP_DEFLATED, compresslevel=9)
    temporary.replace(archive)


def metadata(root, slug, version):
    title = slug.replace("-", " ").title()
    entries = [
        (root / (slug + ".php"), "* Version: " + version + "\n"),
        (root / "readme.txt", "Stable tag: " + version + "\n"),
        (root / "languages" / (slug + ".pot"), f"Project-Id-Version: {title} {version}\\n"),
        (Path("README.md"), f"[Download {title} {version} (ZIP)](plugins/{slug}/releases/{slug}-{version}.zip)"),
        (root.parent.parent / "README.md", f"[Download {title} {version} (ZIP)](releases/{slug}-{version}.zip)"),
    ]
    if slug == "orchard-page-cache":
        entries.append((root / "request.php", f"const ORCHARD_CACHE_RELEASE = '{version}';"))
    return entries


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("operation", choices=("prepare", "repack", "verify"))
    parser.add_argument("plugin", choices=PLUGINS)
    parser.add_argument("version")
    parser.add_argument("--notes-file", type=Path)
    parser.add_argument("--write-notes", type=Path)
    parser.add_argument("--base", help="Verify a new candidate against its PR base commit.")
    args = parser.parse_args()
    version, slug = args.version, args.plugin
    if not re.fullmatch(VERSION, version):
        fail("Use a numeric major.minor.patch version.")
    folder = Path("plugins") / slug
    root = folder / "src" / slug
    archive = folder / "releases" / f"{slug}-{version}.zip"
    readme = root / "readme.txt"
    content = readme.read_text()
    match = re.search(r"^Stable tag: (" + VERSION + r")$", content, re.M)
    if not match:
        fail("Missing stable tag in readme.txt")
    old = match[1]
    files = source_files(root)
    if args.base:
        base_readme = subprocess.check_output(["git", "show", f"{args.base}:{readme}"], text=True)
        previous = re.search(r"^Stable tag: (" + VERSION + r")$", base_readme, re.M)
        if not previous or tuple(map(int, version.split("."))) <= tuple(map(int, previous[1].split("."))):
            fail("The candidate must advance this plugin's version.")
        changed_zips = subprocess.check_output(
            ["git", "diff", "--no-renames", "--name-status", args.base, "HEAD", "--", ":(glob)plugins/*/releases/*.zip"], text=True
        ).splitlines()
        obsolete = superseded_archives(args.base, folder, slug, previous[1])
        expected = {f"A\t{archive}", *(f"D\t{path}" for path in obsolete)}
        if set(changed_zips) != expected:
            fail("Add the candidate ZIP, retain the previous ZIP unchanged, and remove only superseded ZIPs for this plugin.")
    if args.operation == "prepare":
        if tuple(map(int, version.split("."))) <= tuple(map(int, old.split("."))) or archive.exists():
            fail("Choose a version newer than the current release and an unused ZIP name.")
        obsolete = superseded_archives("HEAD", folder, slug, old)
        notes = args.notes_file.read_text().strip() if args.notes_file else ""
        if not notes or any(line.startswith("=") for line in notes.splitlines()):
            fail("Supply changelog text without section headings.")
        replacements = {}
        for (path, before), (_, after) in zip(metadata(root, slug, old), metadata(root, slug, version)):
            text = path.read_text()
            if text.count(before) != 1:
                fail(f"Expected exactly one current release reference in {path}")
            replacements[path] = text.replace(before, after)
        heading = "== Changelog ==\n"
        if content.count(heading) != 1:
            fail("Missing or ambiguous changelog section.")
        replacements[readme] = replacements[readme].replace(heading, f"{heading}\n= {version} =\n{notes}\n")
        for path, text in replacements.items():
            path.write_text(text)
    elif old != version:
        fail(f"Release version {version} differs from the stable tag {old}.")

    for path, expected in metadata(root, slug, version):
        if path.read_text().count(expected) != 1:
            fail(f"Missing or ambiguous release reference in {path}")
    changelog = readme.read_text().partition("== Changelog ==")[2].strip()
    if not changelog.startswith(f"= {version} =\n"):
        fail("The first changelog entry must describe this release.")
    notes = re.split(r"\n=+ ", changelog.split("\n", 1)[1], maxsplit=1)[0].strip()
    if not notes:
        fail("The release needs a changelog entry.")
    if args.operation != "verify":
        pack(archive, files)
    with zipfile.ZipFile(archive) as artifact:
        if sorted(artifact.namelist()) != sorted(files):
            fail("The ZIP file list differs from the tracked plugin source.")
        for name, path in files.items():
            if artifact.read(name) != path.read_bytes():
                fail(f"ZIP differs from source: {name}. Repack and rerun candidate CI.")
    if args.write_notes:
        args.write_notes.write_text(notes + "\n")
    if args.operation == "prepare":
        for path in obsolete:
            path.unlink(missing_ok=True)
    print(f"{hashlib.sha256(archive.read_bytes()).hexdigest()}  {archive}")


if __name__ == "__main__":
    main()

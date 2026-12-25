"""Check the Git index, including forced additions. Never print matched text."""
import re
import subprocess
import sys
from pathlib import PurePosixPath


def git(*args):
    return subprocess.check_output(["git", *args])


examples = {".env.example", "deploy/env/shared.env.example"}
credential = re.compile(
    rb"(?im)^[ \t]*(?:export[ \t]+)?(?:SPOTIFY_CLIENT_(?:SECRET|ID)|DB_(?:ROOT_)?PASS|"
    rb"LASTFM_(?:API_KEY|API_SECRET)|HEALTHCHECKS_\w+)[ \t]*=[ \t]*([^\r\n]*)"
)
literal = re.compile(
    rb"""(?i)(?:\b[0-9a-f]{32}\b|-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|"""
    rb"""(?:client_?secret|db_?(?:root_?)?pass(?:word)?|api_?secret|api_?key)['"]?\s*(?:=>|=|:)\s*['"](?!\$(?:\{|[A-Z_]))[^'"\r\n]+['"])"""
)

blocked = False
for row in git("ls-files", "--stage", "-z").split(b"\0"):
    if not row:
        continue
    meta, raw_path = row.split(b"\t", 1)
    mode, oid, stage = meta.split()
    path = PurePosixPath(raw_path.decode(errors="surrogateescape"))
    name = path.name.lower()
    if stage != b"0":
        sys.exit("Resolve Git conflicts before checking credentials.")
    if str(path) in examples:
        data = git("cat-file", "blob", oid)
        reject = (mode != b"100644" or literal.search(data) is not None
                  or any(m[1].strip() for m in credential.finditer(data)))
    elif (re.search(r"\.env(?:\.|$)", name) or name == "spotify-config.php"
          or name.endswith((".key", ".pem", ".p12")) or "secrets" in path.parts):
        reject = True
    elif path.suffix.lower() in {".php", ".js", ".twig", ".sh", ".yaml", ".yml", ".json"} or path.parent == PurePosixPath("bin"):
        reject = literal.search(git("cat-file", "blob", oid)) is not None
    else:
        continue
    if reject:
        print(f"Check for private configuration or literal credentials in {str(path)!r}", file=sys.stderr)
        blocked = True

sys.exit(int(blocked))

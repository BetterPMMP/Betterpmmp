#!/usr/bin/env python3
"""Plugin hub: checks submitted plugins and keeps docs/hub/plugins.json. Submitted code is only read, never run.

  python3 tools/hub.py list                      check docs/hub/plugins.json and every file in docs/hub/files
  python3 tools/hub.py phar <file>               check one .phar
  python3 tools/hub.py issue <event.json> <out>  check a submission (GitHub issue event), write the report to <out>
  python3 tools/hub.py add <issue.json>          after a review by hand: put the submission into the list
"""
import bz2, datetime, hashlib, io, json, os, re, struct, sys, tarfile, urllib.parse, urllib.request, zipfile, zlib

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
HUB = os.path.join(ROOT, "docs", "hub")
LIST = os.path.join(HUB, "plugins.json")
MAX_DOWNLOAD = 16 * 1024 * 1024
MAX_UNPACKED = 64 * 1024 * 1024
MAX_FILES = 5000
MAX_ICON = 256 * 1024
HOSTS = ("github.com", "githubusercontent.com", "poggit.pmmp.io", "gitlab.com", "codeberg.org")
ASSET_HOST = re.compile(r"github-production-[a-z0-9-]+\.s3\.amazonaws\.com")

FIELDS = {
    "Plugin name": "name", "Author": "author", "Version": "version", "Plugin file": "file", "Link to the source code": "source",
    "License": "license", "Short description (one sentence)": "summary", "Short description in German (optional)": "summary_de",
    "Full description": "description", "Full description in German (optional)": "description_de", "Category": "category",
    "Runs on": "runs", "Main plugin": "parent", "Required plugins": "requires", "Icon": "icon", "What is new?": "changes",
    "Hosting": "hosting", "Checks": "checks",
}


class Bad(Exception):
    """The submission cannot be read or used."""


class Report:
    def __init__(self):
        self.stop, self.look, self.info = [], [], []


# ---------------------------------------------------------------- reading a .phar without PHP

class Reader:
    def __init__(self, data, pos):
        self.data, self.pos = data, pos

    def take(self, n):
        if n < 0 or self.pos + n > len(self.data):
            raise Bad("The .phar is damaged (it ends too early).")
        out = self.data[self.pos:self.pos + n]
        self.pos += n
        return out

    def u32(self):
        return struct.unpack("<I", self.take(4))[0]


def inflate(raw, limit):
    d = zlib.decompressobj(-15)
    out = d.decompress(raw, limit + 1)
    if len(out) > limit or d.unconsumed_tail:
        raise Bad("A file in the .phar unpacks to more than it says.")
    return out


def unbz(raw, limit):
    out = bz2.BZ2Decompressor().decompress(raw, limit + 1)
    if len(out) > limit:
        raise Bad("A file in the .phar unpacks to more than it says.")
    return out


def read_phar(data):
    """Returns ({path: bytes}, stub)."""
    halt = re.search(rb"__HALT_COMPILER\s*\(\s*\)\s*;", data, re.I)
    if data[:4] == b"PK\x03\x04":
        return read_zip(data), b""
    if len(data) > 262 and data[257:262] == b"ustar":
        return read_tar(data), b""
    if not halt:
        raise Bad("The file is not a .phar.")
    pos = halt.end()
    end = re.compile(rb"[ \n]?\?>(\r\n|\n)?").match(data, pos)
    if end:
        pos = end.end()
    r = Reader(data, pos)
    r.u32()
    count = r.u32()
    if count > MAX_FILES:
        raise Bad(f"The .phar has more than {MAX_FILES} files.")
    r.take(2)
    r.u32()
    r.take(r.u32())
    r.take(r.u32())
    entries = []
    for _ in range(count):
        name = r.take(r.u32()).decode("utf-8", "replace")
        size, _, packed, crc, flags = (r.u32() for _ in range(5))
        r.take(r.u32())
        entries.append((name, size, packed, crc, flags))
    if sum(e[1] for e in entries) > MAX_UNPACKED:
        raise Bad("The .phar is too large when unpacked.")
    files = {}
    for name, size, packed, crc, flags in entries:
        raw = r.take(packed)
        try:
            out = inflate(raw, size) if flags & 0x1000 else unbz(raw, size) if flags & 0x2000 else raw
        except (zlib.error, OSError, EOFError, ValueError):
            raise Bad("A file in the .phar cannot be unpacked.") from None
        if len(out) != size or zlib.crc32(out) != crc:
            raise Bad("A file in the .phar is damaged (wrong checksum).")
        if not name.endswith("/"):
            files[name.lstrip("/")] = out
    return files, data[:halt.start()]


def read_zip(data):
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            infos = [i for i in z.infolist() if not i.is_dir()]
            if len(infos) > MAX_FILES or sum(i.file_size for i in infos) > MAX_UNPACKED:
                raise Bad("The archive is too large when unpacked.")
            files = {}
            for i in infos:
                with z.open(i) as f:
                    files[i.filename] = f.read(i.file_size + 1)
                if len(files[i.filename]) > i.file_size:
                    raise Bad("A file in the archive unpacks to more than it says.")
            return files
    except (zipfile.BadZipFile, RuntimeError, NotImplementedError, zlib.error, EOFError):
        raise Bad("The archive is damaged or has a password.") from None


def read_tar(data):
    files, total = {}, 0
    try:
        with tarfile.open(fileobj=io.BytesIO(data), mode="r:") as archive:
            for m in archive:
                if not m.isfile():
                    continue
                total += m.size
                if total > MAX_UNPACKED or len(files) >= MAX_FILES:
                    raise Bad("The archive is too large when unpacked.")
                files[m.name.lstrip("./")] = archive.extractfile(m).read()
    except tarfile.TarError:
        raise Bad("The archive is damaged.") from None
    return files


def plugin_file(data):
    """A submission may be a .phar or a .zip with exactly one .phar in it (GitHub only takes .zip as an attachment)."""
    if data[:4] == b"PK\x03\x04":
        files = read_zip(data)
        if "plugin.yml" not in files:
            phars = [n for n in files if n.lower().endswith(".phar") and not n.startswith("__MACOSX")]
            if len(phars) != 1:
                raise Bad("The .zip must contain exactly one .phar.")
            return files[phars[0]]
    return data


# ---------------------------------------------------------------- reading PHP code

def split_php(src):
    """Returns (code without comments and string contents, [(line, string)], [lines with backticks]). Lines stay the same."""
    code, strings, ticks = [], [], []
    i, n, line, php = 0, len(src), 1, False
    keep = lambda s: "".join(c if c == "\n" else " " for c in s)
    while i < n:
        if not php:
            m = re.compile(r"<\?(php\b|=)", re.I).search(src, i)
            j = m.end() if m else n
            code.append(keep(src[i:j]))
            line += src.count("\n", i, j)
            i, php = j, True
            continue
        c = src[i]
        two = src[i:i + 2]
        if two == "?>":
            php, j, out = False, i + 2, ";;"
        elif two == "//" or (c == "#" and two != "#["):
            m = re.compile(r"\n|\?>").search(src, i)
            j = m.start() if m else n
            out = keep(src[i:j])
        elif two == "/*":
            j = src.find("*/", i + 2)
            j = n if j < 0 else j + 2
            out = keep(src[i:j])
        elif c in "'\"`":
            j = i + 1
            while j < n and src[j] != c:
                j += 2 if src[j] == "\\" else 1
            j = min(j + 1, n)
            (ticks.append(line) if c == "`" else strings.append((line, src[i + 1:j - 1])))
            out = '"' + keep(src[i + 1:j - 1]) + '"'
        elif src.startswith("<<<", i) and (m := re.compile(r"<<<[ \t]*(['\"]?)([A-Za-z_]\w*)\1\r?\n").match(src, i)):
            e = re.compile(r"^[ \t]*" + m[2] + r"\b", re.M).search(src, m.end())
            j = e.end() if e else n
            strings.append((line, src[m.end():e.start() if e else n]))
            out = '"' + keep(src[i:j]) + '"'
        else:
            m = re.compile(r"[^'\"`#/?<]+").match(src, i)
            j = m.end() if m else i + 1
            out = src[i:j]
        code.append(out)
        line += src.count("\n", i, j)
        i = j
    return "".join(code), strings, ticks


SHELL = "exec shell_exec system passthru proc_open popen pcntl_exec pcntl_fork".split()
CALLS = {
    **{f: "starts programs on the server" for f in SHELL},
    "eval": "runs text as code", "create_function": "runs text as code", "assert": "can run text as code",
    "dl": "loads a PHP extension", "unserialize": "reads serialized data, unsafe with data from players",
    "curl_init": "connects to the internet", "curl_exec": "connects to the internet", "fsockopen": "opens a network connection",
    "stream_socket_client": "opens a network connection", "socket_connect": "opens a network connection", "mail": "sends mail",
    "gzinflate": "unpacks hidden data", "gzuncompress": "unpacks data", "str_rot13": "hides text", "convert_uudecode": "hides text",
    "phpinfo": "shows server details", "getenv": "reads environment variables", "chmod": "changes file rights",
}
CALL = re.compile(r"(?<![\w$])\\?(" + "|".join(CALLS) + r")\s*\(", re.I)
CODE = [
    (re.compile(r"\b(?:include|require)(?:_once)?\b[^;]*\$", re.I), "loads a file whose name is only known while running"),
    (re.compile(r"(?:->|::)\s*addOp\s*\(", re.I), "makes players operator"),
    (re.compile(r"\bInternet\s*::\s*\w+\s*\(", re.I), "connects to the internet"),
    (re.compile(r"\$\$\w|\$\{\s*\$"), "uses variable variables, often used to hide code"),
    (re.compile(r"\bFFI\s*::", re.I), "calls native code"),
    (re.compile(r"\bgoto\s+\w+\s*;", re.I), "uses goto, typical for obfuscated code"),
]
TEXT = [
    (re.compile(r"discord(?:app)?\.com/api/webhooks/", re.I), "contains a Discord webhook"),
    (re.compile(r"\bops\.txt\b", re.I), "names ops.txt"),
    (re.compile(r"\bserver\.properties\b", re.I), "names server.properties"),
    (re.compile(r"\bphar://", re.I), "names a phar:// path"),
    (re.compile(r"https?://(?:\d{1,3}\.){3}\d{1,3}"), "contains a web address with a plain IP"),
    (re.compile(r"(?:\\x[0-9a-f]{2}){12}", re.I), "contains text hidden as \\x codes"),
    (re.compile(r"[A-Za-z0-9+/]{400,}={0,2}"), "contains a very long encoded text"),
]
NATIVE = (".exe", ".dll", ".so", ".dylib", ".jar", ".bat", ".cmd", ".ps1", ".sh", ".vbs", ".msi")


def scan(files, rep):
    found = {}

    def hit(what, path, line):
        found.setdefault(what, []).append(f"{path}:{line}")

    for path, data in sorted(files.items()):
        low = path.lower()
        if low.endswith(NATIVE) or data[:4] == b"\x7fELF" or (data[:2] == b"MZ" and not low.endswith(".php")):
            hit("contains a program or script", path, 1)
        if low.endswith(".phar"):
            hit("contains another .phar that was not checked", path, 1)
        if not low.endswith((".php", ".inc", ".phtml")):
            if b"<?php" in data:
                hit("hides PHP code in a file with another ending", path, 1)
            continue
        code, strings, ticks = split_php(data.decode("utf-8", "replace"))
        at = lambda pos: code.count("\n", 0, pos) + 1
        for m in CALL.finditer(code):
            before = code[max(0, m.start() - 40):m.start()].rstrip()
            if before.endswith(("->", "::")) or re.search(r"\b(function|new|fn)\s*&?$", before, re.I):
                continue
            name = m[1].lower()
            hit(f"{name}() {CALLS[name]}", path, at(m.start()))
        for rx, what in CODE:
            for m in rx.finditer(code):
                hit(what, path, at(m.start()))
        for line in ticks:
            hit("backticks start programs on the server", path, line)
        for line, s in strings:
            if s.lower().lstrip("\\") in SHELL + ["eval", "assert", "create_function"]:
                hit("names a dangerous function as text", path, line)
            for rx, what in TEXT:
                if rx.search(s):
                    hit(what, path, line)
        if any(len(x) > 3000 for x in code.split("\n")):
            hit("has extremely long lines, typical for obfuscated code", path, 1)
    for what, where in found.items():
        rep.look.append((what, where))


# ---------------------------------------------------------------- checks

def plugin_id(name):
    return re.sub(r"[^a-z0-9]", "", name.lower())


def version_key(v):
    m = re.match(r"\d+(?:\.\d+)*", v)
    nums = [int(x) for x in m[0].split(".")] if m else [0]
    while len(nums) > 1 and nums[-1] == 0:
        nums.pop()
    return nums, "-" not in v


def as_list(v):
    return [str(x) for x in v] if isinstance(v, list) else [] if v is None else [str(v)]


def check_phar(data, rep):
    """Checks the .phar and returns the values of its plugin.yml."""
    import yaml
    files, stub = read_phar(data)
    rep.info.append(f"{len(files)} files, {len(data)} bytes, SHA-256 `{hashlib.sha256(data).hexdigest()}`")
    if any(".." in p.split("/") or "\\" in p or "\0" in p for p in files):
        rep.stop.append("The .phar has files with unsafe paths.")
    raw = files.get("plugin.yml")
    if raw is None:
        raise Bad("There is no plugin.yml at the top of the .phar.")
    if len(raw) > 256 * 1024:
        raise Bad("The plugin.yml is too large.")
    try:
        yml = yaml.load(raw.decode("utf-8", "replace"), Loader=yaml.BaseLoader)
    except (yaml.YAMLError, RecursionError):
        raise Bad("The plugin.yml is not valid YAML.") from None
    if not isinstance(yml, dict):
        raise Bad("The plugin.yml is empty.")
    out = {k: yml[k] if isinstance(yml.get(k), str) else "" for k in ("name", "version", "main")}
    for k, v in out.items():
        if not v:
            rep.stop.append(f"plugin.yml has no `{k}`.")
    if out["name"] and not re.fullmatch(r"[A-Za-z0-9_.-]{1,60}", out["name"]):
        rep.stop.append("The name in plugin.yml may only contain letters, digits, `_`, `.` and `-`.")
    out["api"] = as_list(yml.get("api"))
    out["depend"] = as_list(yml.get("depend"))
    majors = {a.split(".")[0] for a in out["api"]}
    if not out["api"]:
        rep.stop.append("plugin.yml has no `api`.")
    elif "5" not in majors:
        if majors & {"3", "4"}:
            rep.look.append(("is made for API 3 or 4 and only runs with plugins.legacy-api", ["plugin.yml:1"]))
        else:
            rep.stop.append("The plugin is not made for API 5.")
    if out["main"]:
        cls = out["main"].strip("\\").replace("\\", "/")
        prefix = yml.get("src-namespace-prefix")
        if isinstance(prefix, str) and prefix:
            p = prefix.strip("\\").replace("\\", "/") + "/"
            cls = cls[len(p):] if cls.startswith(p) else cls
        if f"src/{cls}.php" not in files:
            rep.stop.append("The main class from plugin.yml was not found in `src/`.")
    if stub and len(re.sub(rb"<\?php|\s", b"", stub)) > 0:
        rep.look.append(("the start of the .phar (stub) contains its own code", ["stub:1"]))
    scan(files, rep)
    return out


def allowed(url):
    u = urllib.parse.urlsplit(url)
    host = (u.hostname or "").lower()
    ok = any(host == h or host.endswith("." + h) for h in HOSTS) or ASSET_HOST.fullmatch(host)
    return u.scheme == "https" and u.port in (None, 443) and not u.username and bool(ok)


class Redirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not allowed(newurl):
            raise Bad("The link leads to a site that is not on the list.")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fetch(url, limit):
    if not allowed(url):
        raise Bad("Only https links to GitHub, GitLab, Codeberg or Poggit can be checked.")
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "plugin-hub-check"})
        with urllib.request.build_opener(Redirect).open(req, timeout=30) as r:
            data = r.read(limit + 1)
    except (OSError, ValueError):
        raise Bad("The link could not be opened.") from None
    if len(data) > limit:
        raise Bad(f"The file is larger than {limit // 1024} KB.")
    return data


def first_url(text):
    m = re.search(r"https://[^\s)\"'<>\]]+", text or "")
    return m[0] if m else ""


def png_size(data):
    if data[:8] != b"\x89PNG\r\n\x1a\n" or len(data) < 24:
        raise Bad("The icon is not a PNG.")
    return struct.unpack(">II", data[16:24])


def fields(body):
    out, pos = {}, 0
    marks = [(m.start(), m.end(), FIELDS[m[1].strip()]) for m in re.finditer(r"^### (.+?)\s*$", body, re.M) if m[1].strip() in FIELDS]
    for i, (_, end, key) in enumerate(marks):
        text = body[end:marks[i + 1][0] if i + 1 < len(marks) else len(body)].strip()
        if key not in out:
            out[key] = "" if text in ("_No response_", "None") else text
    return out


def load_list():
    with open(LIST, encoding="utf-8") as f:
        return json.load(f)


def names(text):
    return [x.strip() for x in re.split(r"[,\n]", text or "") if x.strip()]


def check_submission(issue):
    """Returns (report, fields, values of plugin.yml or None, .phar or None, icon or None)."""
    rep, f = Report(), fields((issue.get("body") or "").replace("\r\n", "\n"))
    update = issue.get("title", "").startswith("[Plugin update]")
    known = {p["id"]: p for p in load_list()["plugins"]}
    yml = phar = icon = None
    pid = plugin_id(f.get("name", ""))
    if not pid:
        rep.stop.append("The plugin name is missing.")
    elif update and pid not in known:
        rep.stop.append("This plugin is not in the list yet. Please use the form for new plugins.")
    elif not update and pid in known:
        rep.stop.append("A plugin with this name is already in the list. Please use the update form.")
    if update and pid in known:
        rep.look.append((f"check that the sender is really the author ({known[pid]['author']})", []))
    parent = plugin_id(f.get("parent", ""))
    if parent:
        if parent == pid:
            rep.stop.append("A plugin cannot be its own main plugin.")
        elif parent not in known:
            rep.stop.append("The main plugin is not in the list.")
        elif known[parent].get("parent"):
            rep.stop.append("The main plugin is an add-on itself. Please name its main plugin.")
    try:
        url = first_url(f.get("file"))
        if not url:
            raise Bad("There is no file and no link to a file.")
        phar = plugin_file(fetch(url, MAX_DOWNLOAD))
        yml = check_phar(phar, rep)
    except Bad as e:
        rep.stop.append(str(e))
    if yml:
        if yml["name"] and plugin_id(yml["name"]) != pid:
            rep.stop.append("The name in the form and in plugin.yml are different.")
        if yml["version"] != f.get("version", "").lstrip("v"):
            rep.stop.append("The version in the form and in plugin.yml are different.")
        if update and pid in known and version_key(yml["version"]) <= version_key(known[pid]["version"]):
            rep.stop.append("The version is not newer than the one in the list.")
        wanted = {plugin_id(x) for x in names(f.get("requires"))}
        for d in yml["depend"]:
            if not update and plugin_id(d) not in wanted | {parent}:
                rep.stop.append(f"plugin.yml needs {quote(d)}, but it is not under Required plugins.")
            if plugin_id(d) not in known:
                rep.look.append((f"needs {quote(d)}, which is not in the list", []))
    if not update and not first_url(f.get("source")):
        rep.stop.append("The link to the source code is missing or does not start with https.")
    if first_url(f.get("icon")):
        try:
            icon = fetch(first_url(f["icon"]), MAX_ICON)
            w, h = png_size(icon)
            if w != h or not 64 <= w <= 512:
                raise Bad("The icon must be square, 64 to 512 pixels.")
        except Bad as e:
            icon = None
            rep.stop.append("Icon: " + str(e))
    return rep, f, yml, phar, icon


# ---------------------------------------------------------------- output

def quote(text):
    """Text from a submission as a code span: no links, mentions or formatting."""
    return "`" + re.sub(r"[`\s\x00-\x1f\x7f]+", " ", str(text))[:80].strip() + "`"


def report_text(rep, yml):
    out = ["<!-- plugin-check -->", "## Automatic plugin check", ""]
    if rep.stop:
        out += ["**Please fix this, then edit your submission. The check runs again by itself.**", ""] + [f"- {s}" for s in rep.stop] + [""]
    else:
        out += ["The file and the form fit together.", ""]
    if yml:
        out += [f"Read from plugin.yml: {quote(yml['name'])} version {quote(yml['version'])}, API {quote(', '.join(yml['api']))}", ""]
    if rep.look:
        out += ["**For the reviewer.** These places are not wrong by themselves, but a person should look at them:", ""]
        for what, where in rep.look[:40]:
            out.append(f"- {what}" + (": " + ", ".join(quote(w) for w in where[:5]) + (f" and {len(where) - 5} more" if len(where) > 5 else "") if where else ""))
        out.append("")
    out += [f"- {s}" for s in rep.info]
    out += ["", "This check only reads the file and never runs it. It cannot prove that a plugin is safe. A person decides about every plugin."]
    return "\n".join(out)[:60000] + "\n"


def cmd_phar(path):
    rep = Report()
    with open(path, "rb") as f:
        yml = check_phar(plugin_file(f.read()), rep)
    print(report_text(rep, yml))
    return 1 if rep.stop else 0


def cmd_list():
    hub, errors = load_list(), []
    ids = [p["id"] for p in hub["plugins"]]
    by = {p["id"]: p for p in hub["plugins"]}
    for p in hub["plugins"]:
        say = lambda text: errors.append(f"{p['id']}: {text}")
        if not re.fullmatch(r"[a-z0-9]+", p["id"]) or ids.count(p["id"]) != 1:
            say("bad or double id")
        for c in p["categories"]:
            if c not in hub["categories"]:
                say(f"unknown category {c}")
        if p.get("parent") and (p["parent"] not in by or p["parent"] == p["id"] or by[p["parent"]].get("parent")):
            say("bad main plugin")
        if p.get("icon") and not os.path.isfile(os.path.join(HUB, p["icon"])):
            say("icon is missing")
        if p["download"].startswith("http"):
            continue
        rep = Report()
        try:
            with open(os.path.join(HUB, p["download"]), "rb") as f:
                yml = check_phar(f.read(), rep)
        except (OSError, Bad) as e:
            say(str(e))
            continue
        for s in rep.stop:
            say(s)
        if (yml["name"], yml["version"]) != (p["name"], p["version"]):
            say("name or version differs from plugin.yml")
        for d in yml["depend"]:
            if d not in [by[r]["name"] if r in by else r for r in p.get("requires", []) + [p.get("parent")]]:
                say(f"plugin.yml needs {d}, but it is not in requires")
        print(f"{p['id']}: {len(rep.look)} places to look at" + "".join(f"\n  {w}: {', '.join(x[:3])}" for w, x in rep.look))
    for e in errors:
        print("ERROR", e)
    print(f"{len(ids)} plugins, {len(errors)} errors")
    return 1 if errors else 0


def cmd_issue(event, out):
    with open(event, encoding="utf-8") as f:
        data = json.load(f)
    rep, _, yml, _, _ = check_submission(data.get("issue", data))
    with open(out, "w", encoding="utf-8") as f:
        f.write(report_text(rep, yml))
    return 0


def cmd_add(path):
    with open(path, encoding="utf-8") as f:
        data = json.load(f)
    issue = data.get("issue", data)
    rep, f, yml, phar, icon = check_submission(issue)
    print(report_text(rep, yml))
    if rep.stop:
        print("Not added.")
        return 1
    hub = load_list()
    pid = plugin_id(f["name"])
    known = {p["id"]: p for p in hub["plugins"]}
    old = known.get(pid)
    p = old if old is not None else {"id": pid, "name": yml["name"], "author": f["author"]}
    p["version"], p["api"], p["updated"] = yml["version"], ", ".join(yml["api"]), datetime.date.today().isoformat()
    if old is None:
        cats = {v[0]: k for k, v in hub["categories"].items()}
        p["categories"] = [cats.get(f.get("category"), "other")]
        p["betterpmmp_only"] = f.get("runs", "").startswith("Only")
        p["summary"] = {"en": f["summary"], "de": f.get("summary_de") or f["summary"]}
        p["description"] = {"en": f["description"], "de": f.get("description_de") or f["description"]}
        p["commands"] = []
        p["source"], p["license"] = first_url(f.get("source")), f.get("license", "")
        if f.get("parent"):
            p["parent"] = plugin_id(f["parent"])
        need = names(f.get("requires"))
    else:
        need = yml["depend"]
    p["requires"] = [plugin_id(x) if plugin_id(x) in known else x for x in need]
    if f.get("changes"):
        p["changes"] = f["changes"]
    if old is None and "[x]" not in f.get("hosting", "").lower():
        p["download"] = first_url(f["file"])
    elif old is not None and old["download"].startswith("http"):
        p["download"] = first_url(f["file"])
    else:
        p["download"] = f"files/{yml['name']}.phar"
        with open(os.path.join(HUB, p["download"]), "wb") as out:
            out.write(phar)
    if icon:
        os.makedirs(os.path.join(HUB, "icons"), exist_ok=True)
        p["icon"] = f"icons/{pid}.png"
        with open(os.path.join(HUB, p["icon"]), "wb") as out:
            out.write(icon)
    if old is None:
        hub["plugins"].append(p)
    with open(LIST, "w", encoding="utf-8") as out:
        json.dump(hub, out, ensure_ascii=False, indent=2)
        out.write("\n")
    print(f"{'Updated' if old else 'Added'} {pid}. Next: python3 tools/build-website.py docs hub")
    return 0


if __name__ == "__main__":
    a = sys.argv[1:]
    try:
        if a == ["list"]:
            sys.exit(cmd_list())
        if len(a) == 2 and a[0] == "phar":
            sys.exit(cmd_phar(a[1]))
        if len(a) == 3 and a[0] == "issue":
            sys.exit(cmd_issue(a[1], a[2]))
        if len(a) == 2 and a[0] == "add":
            sys.exit(cmd_add(a[1]))
    except Bad as e:
        sys.exit(f"ERROR {e}")
    sys.exit(__doc__)

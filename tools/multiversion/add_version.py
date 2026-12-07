#!/usr/bin/env python3
"""
Adds an older Bedrock version to BetterPMMP's multi-version support.

  python3 tools/multiversion/add_version.py <github-owner> <protocol-library-tag> <bedrock-data-tag>

Example (after BetterPMMP moved to a newer version, keep 1.26.60 clients working):
  python3 tools/multiversion/add_version.py <owner> "64.0.2+bedrock-1.26.60" "6.10.0+bedrock-1.26.60"

<github-owner> is the GitHub account that publishes the BedrockProtocol and BedrockData repositories with these
version tags (the source BetterPMMP's own libraries in vendor/betterpmmp were taken from).

It downloads the protocol library of that version file by file, puts it under
src/network/mcpe/multiversion/v<protocol> with its own namespace, stores the block list of that version in
resources/multiversion/<protocol>/, adds the classes to the Composer class map and prints the line to add to
ProtocolTranslator::SUPPORTED.
"""
import os, re, sys, urllib.request, urllib.parse, concurrent.futures

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
CURRENT = os.path.join(ROOT, "vendor", "betterpmmp", "bedrock-protocol", "src")

OWNER = ""

def fetch(repo, tag, path):
    url = "https://raw.githubusercontent.com/%s/%s/%s/%s" % (OWNER, repo, urllib.parse.quote(tag, safe=""), path)
    try:
        with urllib.request.urlopen(url, timeout=60) as r:
            return r.read()
    except Exception:
        return None

def main():
    global OWNER
    if len(sys.argv) != 4:
        print(__doc__)
        sys.exit(1)
    OWNER, tag, data_tag = sys.argv[1], sys.argv[2], sys.argv[3]
    info = fetch("BedrockProtocol", tag, "src/ProtocolInfo.php")
    if info is None:
        sys.exit("protocol library %s not found" % tag)
    protocol = int(re.search(rb"CURRENT_PROTOCOL = (\d+)", info).group(1))
    version = re.search(rb"MINECRAFT_VERSION_NETWORK = '([^']+)'", info).group(1).decode()
    ns = "v%d" % protocol
    target = os.path.join(ROOT, "src", "network", "mcpe", "multiversion", ns)
    files = []
    for root, _, names in os.walk(CURRENT):
        for n in names:
            if n.endswith(".php"):
                files.append(os.path.relpath(os.path.join(root, n), os.path.dirname(CURRENT)))
    def get(rel):
        return rel, fetch("BedrockProtocol", tag, rel)
    with concurrent.futures.ThreadPoolExecutor(16) as pool:
        results = list(pool.map(get, files))
    count = 0
    classes = {}
    for rel, data in results:
        if data is None:
            continue
        text = data.decode().replace("pocketmine\\network\\mcpe\\protocol", "pocketmine\\network\\mcpe\\multiversion\\" + ns)
        out = os.path.join(target, os.path.relpath(rel, "src"))
        os.makedirs(os.path.dirname(out), exist_ok=True)
        open(out, "w").write(text)
        count += 1
        namespace = re.search(r"^namespace ([^;]+);", text, re.M).group(1)
        for m in re.finditer(r"^(?:final |abstract |readonly )*(?:class|interface|trait|enum) (\w+)", text, re.M):
            classes[namespace + "\\" + m.group(1)] = os.path.relpath(out, ROOT)
    blocks = fetch("BedrockData", data_tag, "canonical_block_states.nbt")
    if blocks is None:
        sys.exit("block list of %s not found" % data_tag)
    res = os.path.join(ROOT, "resources", "multiversion", str(protocol))
    os.makedirs(res, exist_ok=True)
    open(os.path.join(res, "canonical_block_states.nbt"), "wb").write(blocks)
    for path, fmt in [("vendor/composer/autoload_classmap.php", "    '%s' => $baseDir . '/%s',\n"), ("vendor/composer/autoload_static.php", "        '%s' => __DIR__ . '/../..' . '/%s',\n")]:
        full = os.path.join(ROOT, path)
        s = open(full).read()
        s = re.sub(r"[ \t]*'pocketmine\\\\\\\\network\\\\\\\\mcpe\\\\\\\\multiversion\\\\\\\\%s\\\\\\\\[^\n]*\n" % ns, "", s)
        anchor = "'pocketmine\\\\network\\\\mcpe\\\\NetworkSession' =>"
        i = s.find(anchor)
        ls = s.rfind("\n", 0, i) + 1
        s = s[:ls] + "".join(fmt % (k.replace("\\", "\\\\"), v) for k, v in sorted(classes.items())) + s[ls:]
        open(full, "w").write(s)
    print("%d files, %d classes for Bedrock %s (protocol %d)" % (count, len(classes), version, protocol))
    print("Add to ProtocolTranslator::SUPPORTED:")
    print('\t\t%d => ["pocketmine\\\\network\\\\mcpe\\\\multiversion\\\\%s\\\\", "%s"],' % (protocol, ns, version))

main()

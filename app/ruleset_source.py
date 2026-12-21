"""Read public rule providers for server exits. Called by the CLI bot only."""
import base64
import collections
import ctypes
import http.client
import io
import ipaddress
import json
import os
import pathlib
import re
import resource
import signal
import socket
import ssl
import struct
import subprocess
import sys
import tempfile
import urllib.parse

MAX_FILE = 2 * 1024 * 1024
MAX_DECODED = 8 * 1024 * 1024
MAX_ITEMS = 50000


def check(ok):
    if not ok:
        raise ValueError("invalid or unsupported rules")


def download(url, own_ip):
    # No proxies or cookies. Validate every redirect and use the exact
    # address checked below for TCP, keeping the hostname for TLS and SNI.
    for _ in range(4):
        parsed = urllib.parse.urlsplit(url)
        host = parsed.hostname
        check(len(url) <= 2048 and parsed.scheme == "https" and host
              and parsed.username is None and parsed.port in (None, 443)
              and not parsed.fragment and "\\" not in url and "%" not in host)
        addresses = socket.getaddrinfo(host, 443, socket.AF_INET, socket.SOCK_STREAM)
        check(addresses)
        address = addresses[0][4][0]
        ip = ipaddress.ip_address(address)
        check(ip.is_global and not ip.is_multicast and not ip.is_reserved and address != own_ip)
        context = ssl.create_default_context()
        conn = http.client.HTTPSConnection(host, timeout=5, context=context)
        try:
            sock = socket.create_connection((address, 443), 5)
            conn.sock = context.wrap_socket(sock, server_hostname=host)
            path = urllib.parse.urlunsplit(("", "", parsed.path or "/", parsed.query, ""))
            conn.request("GET", path, headers={"User-Agent": "botlight-ruleset"})
            response = conn.getresponse()
            if response.status in (301, 302, 303, 307, 308):
                location = response.getheader("Location")
                check(location)
                url = urllib.parse.urljoin(url, location)
                continue
            check(response.status == 200 and response.getheader("Content-Encoding", "identity") == "identity")
            data = response.read(MAX_FILE + 1)
            check(0 < len(data) <= MAX_FILE)
            return data
        finally:
            conn.close()
    raise ValueError("too many redirects")


def decompress(data):
    # Alpine ships libzstd with the PHP image. Never allocate a size
    # specified in an untrusted frame header.
    zstd = ctypes.CDLL("libzstd.so.1")
    decode = zstd.ZSTD_decompress
    decode.argtypes = [ctypes.c_void_p, ctypes.c_size_t, ctypes.c_void_p, ctypes.c_size_t]
    decode.restype = ctypes.c_size_t
    out = ctypes.create_string_buffer(MAX_DECODED)
    length = decode(out, MAX_DECODED, data, len(data))
    check(0 < length <= MAX_DECODED)
    return io.BytesIO(out.raw[:length])


def read_mrs(data):
    """Mihomo MRS v1, IP ranges or the breadth-first reversed domain trie."""
    stream = decompress(data)

    def read(n):
        check(0 < n <= MAX_DECODED)
        value = stream.read(n)
        check(len(value) == n)
        return value

    def number():
        return struct.unpack(">Q", read(8))[0]

    def bit(words, index):
        # Each 64-bit word is stored big endian, starting with bit zero.
        return words[index // 8 ^ 7] & (1 << (index % 8))

    check(read(4) == b"MRS\x01")
    kind = read(1)[0]
    check(0 < number() <= MAX_ITEMS)
    extra = number()
    if extra:
        read(extra)
    check(read(1) == b"\x01")
    if kind == 1:
        ips = []
        count = number()
        check(0 < count <= MAX_ITEMS)
        for _ in range(count):
            first, last = (ipaddress.IPv6Address(read(16)) for _ in range(2))
            ips.extend(map(str, ipaddress.summarize_address_range(
                first.ipv4_mapped or first, last.ipv4_mapped or last)))
            check(len(ips) <= MAX_ITEMS)
        check(not stream.read(1))
        return {"ip_cidr": ips}
    check(kind == 0)
    leaves, edges, labels = read(number() * 8), read(number() * 8), read(number())
    check(not stream.read(1))
    queue = collections.deque([b""])
    terminal = set()
    offset = 0
    for node in range(len(labels) + 1):
        parent = queue.popleft()
        if bit(leaves, node):
            terminal.add(parent.decode("ascii"))
            check(len(terminal) <= 2 * MAX_ITEMS)
        while not bit(edges, offset + node):
            check(len(parent) < 255 and len(queue) < 2 * MAX_ITEMS)
            queue.append(bytes([labels[offset]]) + parent)
            offset += 1
    check(not queue and offset == len(labels))
    suffixes = {host[2:] for host in terminal if host.startswith("+.")}
    exact = {host for host in terminal if not host.startswith("+.")}
    # A leading dot alone matches only subdomains, +. also includes the apex.
    return {"domain": sorted(exact - suffixes),
            "domain_suffix": sorted(host if host in exact else "." + host for host in suffixes)}


def read_srs(data):
    check(data.startswith(b"SRS"))
    with tempfile.TemporaryDirectory() as folder:
        source = pathlib.Path(folder) / "in.srs"
        result = pathlib.Path(folder) / "out.json"
        source.write_bytes(data)
        subprocess.run(["sing-box", "rule-set", "decompile", "-o", result, source],
                       check=True, timeout=6, cwd=folder, stdin=subprocess.DEVNULL,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       env={"PATH": os.environ["PATH"], "GOMEMLIMIT": "96MiB", "GOMAXPROCS": "1"})
        check(result.stat().st_size <= MAX_DECODED)
        rules = json.loads(result.read_bytes())["rules"]
    # Complex or inverted conditions cannot be broadened into a list of hosts.
    merged = collections.defaultdict(list)
    for rule in rules:
        check(isinstance(rule, dict) and rule)
        for key, values in rule.items():
            check(key in ("domain", "domain_suffix", "domain_regex", "domain_keyword", "ip_cidr"))
            merged[key].extend([values] if isinstance(values, str) else values)
            check(len(merged[key]) <= MAX_ITEMS)
    return merged


def xray_matches(parts):
    # Return explicit match types, never bare host strings (substring in Xray).
    domains, networks = set(), set()
    for rules in parts:
        for kind, values in rules.items():
            for value in values:
                check(isinstance(value, str) and 0 < len(value) <= 1024 and value.isprintable())
                if kind == "ip_cidr":
                    networks.add(str(ipaddress.ip_network(value, strict=False)))
                elif kind == "domain_regex":
                    # Xray validates RE2 expressions as part of its config test.
                    domains.add("regexp:" + value)
                elif kind == "domain_keyword":
                    domains.add("keyword:" + value)
                elif kind == "domain_suffix" and value.startswith("."):
                    check(len(value) > 1)
                    domains.add("regexp:" + re.escape(value.lower()) + "$")
                else:
                    check(kind in ("domain", "domain_suffix") and re.fullmatch(r"[\w.-]+", value, re.ASCII))
                    domains.add(("full:" if kind == "domain" else "domain:") + value.lower())
    check(0 < len(domains) + len(networks) <= MAX_ITEMS)
    return {"domain": sorted(domains), "ip": sorted(networks)}


def main():
    signal.alarm(20)
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_DECODED, MAX_DECODED))
    resource.setrlimit(resource.RLIMIT_CPU, (8, 8))
    if os.getuid() == 0:
        os.setgroups([])
        os.setgid(65534)
        os.setuid(65534)
    request = json.load(sys.stdin)
    files, parts = {}, []
    behavior = None
    for kind, url in request["links"].items():
        check(kind in ("srs", "mrs"))
        data = download(url, request["ip"])
        rules = read_srs(data) if kind == "srs" else read_mrs(data)
        check(0 < sum(map(len, rules.values())) <= MAX_ITEMS)
        if kind == "mrs":
            behavior = "ipcidr" if "ip_cidr" in rules else "domain"
        files[kind] = base64.b64encode(data).decode()
        parts.append(rules)
    json.dump({"matches": xray_matches(parts), "files": files, "behavior": behavior},
              sys.stdout, separators=(",", ":"))


if __name__ == "__main__":
    try:
        main()
    except Exception:
        # Never include the requested URL, credentials or remote data in logs.
        sys.exit(1)

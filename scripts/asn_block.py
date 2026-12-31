"""Host-side ASN filter. Only fixed commands, validated prefixes and numbers reach nft."""
import concurrent.futures
import datetime as dt
import fcntl
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile
import time

DATA = Path("data")
PRIVATE = Path(".asn-block")
STATE = PRIVATE / "state.json"
STATUS = DATA / "asn-status.json"
STATS = DATA / "asn-stats.json"
TABLE = "inet botlight_asn"
LIMIT = 65536
ERRORS = (OSError, ValueError, TypeError, KeyError, AttributeError, subprocess.SubprocessError)


def read(path, limit=16 * 1024 * 1024):
    # The containers can write data/ and update/. Never follow a link or block on a FIFO.
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), "rb") as f:
        if not stat.S_ISREG(os.fstat(f.fileno()).st_mode):
            raise ValueError("not a regular file")
        data = f.read(limit + 1)
        if len(data) > limit:
            raise ValueError("file too large")
        return data


def write(path, obj):
    with tempfile.NamedTemporaryFile(dir=path.parent, mode="w", delete=False) as f:
        try:
            json.dump(obj, f, separators=(",", ":"))
            f.flush()
            os.fsync(f.fileno())
            os.replace(f.name, path)
        finally:
            Path(f.name).unlink(missing_ok=True)


def settings():
    pac = json.loads(read(DATA / "pac.json")) or {}
    config = pac.get("asnBlock", {})
    numbers = config.get("asns", [])
    if (not isinstance(numbers, list) or len(numbers) > 32 or
            not all(type(n) is int and 0 < n < 4294967295 for n in numbers)):
        raise ValueError("invalid ASN list")
    if config.get("enabled") is not True or not numbers:
        return [], "", []
    bridge = pac.get("bridge", "")
    if bridge:
        if not isinstance(bridge, str) or "%" in bridge:
            raise ValueError("invalid bridge IP")
        bridge = str(ipaddress.ip_address(bridge))
    ports = ["tcp80", "tcp443"]
    if not Path("update/oc.disabled").exists():
        ports.append("udp443")
    try:
        switches = read("update/ports", 1024).splitlines()
    except FileNotFoundError:
        switches = []
    if b"ad=1" in switches:
        ports.append("tcp853")
    if b"dnstt=1" in switches:
        ports.append("udp53")
    return sorted(set(numbers)), bridge, ports


class NoAnnouncements(ValueError):
    pass


def prefixes(number, response):
    data = response["data"]
    if response["status"] != "ok" or str(data["resource"]).upper() not in (str(number), f"AS{number}"):
        raise ValueError("unexpected RIPEstat resource")
    end = dt.datetime.fromisoformat(data["query_endtime"])
    nets = {4: [], 6: []}
    # announced-prefixes includes historical announcements within the query window.
    for entry in data["prefixes"]:
        if not any(dt.datetime.fromisoformat(t["endtime"]) >= end for t in entry["timelines"]):
            continue
        value = entry["prefix"]
        if not isinstance(value, str) or "/" not in value or "%" in value:
            raise ValueError("invalid prefix")
        net = ipaddress.ip_network(value)
        if (net.prefixlen < (8 if net.version == 4 else 12) or not net.is_global
                or net.is_multicast or net.is_reserved):
            raise ValueError("invalid public network")
        nets[net.version].append(net)
    result = [str(n) for group in nets.values() for n in ipaddress.collapse_addresses(group)]
    if not result:
        raise NoAnnouncements("no current prefixes")
    if len(result) > 50000:
        raise ValueError("oversized prefix list")
    return result


def download(number):
    try:
        raw = subprocess.check_output([
            "curl", "-qfsS", "--max-time", "12", "--max-filesize", "16777216",
            f"https://stat.ripe.net/data/announced-prefixes/data.json?resource=AS{number}"
        ], timeout=15)
        return prefixes(number, json.loads(raw))
    except NoAnnouncements:
        return []
    except ERRORS:
        return None


def refresh(cache, numbers, now):
    due = [n for n in numbers if cache.get(str(n), {}).get("next", 0) <= now]
    if not due:
        return
    with concurrent.futures.ThreadPoolExecutor(max_workers=6) as pool:
        for n, result in zip(due, pool.map(download, due)):
            entry = cache.setdefault(str(n), {})
            if result:
                entry["nets"] = result
            entry["failed"] = not result
            entry["empty"] = result == []
            entry["next"] = now + (86400 if result else 900)


def periods(now):
    adjusted = now - dt.timedelta(hours=9)
    monday = adjusted - dt.timedelta(days=adjusted.weekday())
    return "w" + monday.strftime("%Y%m%d"), "m" + now.strftime("%Y%m")


def nft(*args, commands=None):
    if commands is not None:
        subprocess.run(["nft", "-f", "-"], input="\n".join(commands) + "\n", text=True,
                       check=True, timeout=30)
        return
    raw = subprocess.check_output(["nft", "-j", *args], timeout=15)
    return json.loads(raw)["nftables"]


def objects():
    if not any(o.get("table", {}).get("family") == "inet" and
               o["table"]["name"] == "botlight_asn" for o in nft("list", "tables")):
        return None
    # Terse mode skips set elements (including unique IPs) on normal ticks.
    items = nft("-t", "list", "table", *TABLE.split())
    if not any(o.get("chain", {}).get("name") == "botlight_count" for o in items):
        raise ValueError("foreign nft table")
    result = {kind: {o[kind]["name"]: o[kind] for o in items if kind in o}
              for kind in ("chain", "counter", "set")}
    result["rules"] = sum("rule" in o for o in items)
    return result


def addresses():
    # Avoid requiring the optional nft_fib_inet module on small VPS kernels.
    links = json.loads(subprocess.check_output(["ip", "-j", "address", "show"], timeout=5))
    return sorted({str(ipaddress.ip_address(a["local"])) for link in links
                   for a in link.get("addr_info", []) if a.get("scope") == "global"})


def transaction(old, networks, bridge, ports, keys, local):
    """Replace only the selectors. Keep live counters and unique sets across refreshes."""
    prepare = []
    lines = []

    def cmd(verb, kind, value):
        lines.append(f"{verb} {kind} {TABLE} {value}")

    def rule(chain, expression):
        cmd("add", "rule", chain + " " + expression)

    if not old:
        prepare.extend([f"create table {TABLE}", f"add chain {TABLE} botlight_count", f"add chain {TABLE} sources"])
    else:
        if "inbound" in old["chain"]:
            cmd("flush", "chain", "inbound")
            if not networks:
                cmd("delete", "chain", "inbound")
        for chain in ("sources", "botlight_count"):
            cmd("flush", "chain", chain)
        for chain in old["chain"]:
            if re.fullmatch(r"detail_\d+", chain):
                cmd("flush", "chain", chain)
                cmd("delete", "chain", chain)
        for name in old["set"]:
            if re.fullmatch(r"net[46]_\d+", name):
                cmd("delete", "set", name)
    if not networks:
        return prepare, lines  # no hook while off; finish the current reports

    if not old or "inbound" not in old["chain"]:
        cmd("add", "chain", "inbound { type filter hook prerouting priority -150; policy accept; }")
    rule("inbound", 'iifname "lo" return')
    if bridge:
        family = "ip6" if ":" in bridge else "ip"
        rule("inbound", f"{family} saddr {bridge} return")
    if not local:
        raise ValueError("no local service addresses")
    for family in ("ip", "ip6"):
        targets = ", ".join(ip for ip in local if (":" in ip) == (family == "ip6"))
        if targets:
            for port in ports:
                rule("inbound", f"ct direction original {family} daddr {{ {targets} }} "
                                f"{port[:3]} dport {port[3:]} jump sources")

    def count(label, prefix="c", selected=keys):
        names = [f"{prefix}_{key}_{label}" for key in selected]
        for name in names:
            if not old or name not in old["counter"]:
                prepare.append(f"add counter {TABLE} {name}")
        return " ".join(f"counter name {name}" for name in names)

    # One bounded set per family and period, shared across all ASNs.
    for key in keys:
        for version in (4, 6):
            name = f"pairs{version}_{key}"
            if not old or name not in old["set"]:
                cmd("add", "set", f"{name} {{ type ipv{version}_addr . mark; flags dynamic; size {LIMIT}; }}")

    for number, cidrs in networks.items():
        chain = f"detail_{number}"
        cmd("add", "chain", chain)
        counters = count(f"as{number}")
        for version, family in ((4, "ip"), (6, "ip6")):
            group = [cidr for cidr in cidrs if (":" in cidr) == (version == 6)]
            if group:
                name = f"net{version}_{number}"
                cmd("add", "set", f"{name} {{ type ipv{version}_addr; flags interval; }}")
                for i in range(0, len(group), 512):
                    cmd("add", "element", name + " { " + ", ".join(group[i:i+512]) + " }")
                rule("sources", f"{family} saddr @{name} {counters} goto {chain}")
                for key in keys:
                    # nft 1.0.6 needs a typed expression in this lookup.
                    # Masking all bits gives a constant u32 without setting the packet mark.
                    pair = f"{family} saddr . (meta mark & 0 | {number})"
                    seen = f"@pairs{version}_{key}"
                    unique = count(f"{number}_ip{version}", "d", [key])
                    # Increment only on a new, successful insertion. Even if
                    # full, port counting and the unconditional drop follow.
                    rule(chain, f"{pair} != {seen} add {seen} {{ {family} saddr . {number} }} {unique}")
        for port in ports:
            rule(chain, f"{port[:3]} dport {port[3:]} {count(f'{number}_{port}', 'd')}")
        rule(chain, "goto botlight_count")
    for key in keys:
        for version, family in ((4, "ip"), (6, "ip6")):
            name = f"seen{version}_{key}"
            if not old or name not in old["set"]:
                cmd("add", "set", f"{name} {{ type ipv{version}_addr; flags dynamic; size {LIMIT}; }}")
            # A full set can fail this rule. The unconditional drop below must still run.
            rule("botlight_count", f"add @{name} {{ {family} saddr }}")
    for port in ports:
        rule("botlight_count", f"{port[:3]} dport {port[3:]} {count(port)}")
    rule("botlight_count", "drop")
    return prepare, lines


def period_start(key):
    if key[0] == "w":
        return dt.datetime.strptime(key[1:], "%Y%m%d") + dt.timedelta(hours=9)
    return dt.datetime.strptime(key[1:], "%Y%m")


def snapshot(old, key):
    """Read only a retired period's IPs. Persist aggregate counts, never IPs."""
    weekly = key[0] == "w"
    start = period_start(key)
    if weekly:
        period = f"{start:%Y-%m-%d %H:%M} – {start + dt.timedelta(days=7):%Y-%m-%d %H:%M}"
    else:
        period = start.strftime("%Y-%m")
    report = dict(weekly=weekly, period=period, packets=0, unique=0, asns={}, ports={}, partial=False)
    for name, counter in old["counter"].items():
        if not name.startswith("c_" + key + "_"):
            continue
        label = name.split("_")[-1]
        if label.startswith("as"):
            report["asns"][label.upper()] = counter["packets"]
            report["packets"] += counter["packets"]
        else:
            report["ports"][label[:3].upper() + "/" + label[3:]] = counter["packets"]
    for v in (4, 6):
        name = f"seen{v}_{key}"
        items = nft("list", "set", *TABLE.split(), name)
        size = sum(len(o.get("set", {}).get("elem", [])) for o in items)
        report["unique"] += size
        report["partial"] |= size >= LIMIT
    return report


def details(table, state, key):
    """Use only the named counters from the regular terse nft listing."""
    start = period_start(key)
    since = state.get("since", {})
    counts = {}
    seen = {"ip4": 0, "ip6": 0}
    for name, counter in table["counter"].items():
        match = re.fullmatch(rf"d_{key}_(\d+)_(ip[46]|tcp\d+|udp\d+)", name)
        if not match:
            continue
        number, field = match.groups()
        item = counts.setdefault(number, {"unique": 0, "ports": {}})
        if field in seen:
            item["unique"] += counter["packets"]
            seen[field] += counter["packets"]
        else:
            item["ports"][field[:3].upper() + "/" + field[3:]] = counter["packets"]
    partial = key in state["partial"] or max(seen.values()) >= LIMIT
    for number, item in counts.items():
        item["packets"] = table["counter"][f"c_{key}_as{number}"]["packets"]
        item["partial"] = partial or number not in since or since[number] > start.timestamp()
    return {"start": start.strftime("%Y-%m-%d %H:%M"), "asns": counts}


def publish_stats(table, state, now):
    # Separate from STATUS so totals stay readable while filtering is off,
    # without keeping the fast polling loop active or saving any source IPs.
    if not table:
        STATS.unlink(missing_ok=True)
        return
    week, month = periods(now)
    weeks = [periods(now - dt.timedelta(weeks=i))[0] for i in (2, 1)]
    stats = dict(week=details(table, state, week), month=details(table, state, month),
                 history=[state.get("weeks", {}).get(k, {}) for k in weeks])
    try:
        current = json.loads(read(STATS))
    except ERRORS:
        current = {}
    if current != stats:
        write(STATS, stats)


def retire(old, state, keys):
    # The atomic switch has already detached these counters. Save a report
    # before deleting them. Telegram delivery runs independently in service.
    retired = {name[6:] for name in old["set"] if re.fullmatch(r"seen4_(w\d{8}|m\d{6})", name)} - set(keys)
    for key in sorted(retired):
        if key not in state.get("sent", []):
            report = snapshot(old, key)
            report["partial"] |= key in state["partial"]
            if report["weekly"]:
                report["month"] = sum(c["packets"] for n, c in old["counter"].items()
                                      if n.startswith(f"c_{keys[1]}_as"))
                if not report["partial"]:
                    report["previous"] = state.get("previous")
                    # Never compare a newly added ASN's partial week to a full one.
                    state.setdefault("weeks", {})[key] = {
                        n: row["packets"] for n, row in details(old, state, key)["asns"].items()
                        if not row["partial"]
                    }
                state["previous"] = report["packets"] if not report["partial"] else None
            write(DATA / f"asn-report-{key}.json", report)
            state["sent"] = (state.get("sent", []) + [key])[-4:]
            write(STATE, state)
        deletes = [f"delete set {TABLE} seen{v}_{key}" for v in (4, 6)]
        deletes.extend(f"delete set {TABLE} pairs{v}_{key}" for v in (4, 6) if f"pairs{v}_{key}" in old["set"])
        deletes.extend(f"delete counter {TABLE} {n}" for n in old["counter"]
                       if re.fullmatch(rf"c_{key}_(as|tcp|udp)\d+|d_{key}_\d+_(ip|tcp|udp)\d+", n))
        nft(commands=deletes)
    state["partial"] = [k for k in state["partial"] if k in keys]
    if "weeks" in state:
        start = period_start(keys[0])
        keep = {periods(start - dt.timedelta(weeks=i))[0] for i in (1, 2)}
        state["weeks"] = {k: v for k, v in state["weeks"].items() if k in keep}


def timezone():
    for path in (Path(".env"), Path("override.env")):
        if path.is_file():
            for line in read(path).decode().splitlines():
                if re.fullmatch(r"TZ=[A-Za-z0-9_+/-]+", line):
                    os.environ["TZ"] = line[3:]
    time.tzset()


def apply(state, old, networks, bridge, ports, now):
    keys = periods(now)
    local = addresses() if networks else []
    # Change the selectors once on upgrade while retaining the existing totals.
    signature = hashlib.sha256(json.dumps([2, networks, bridge, ports, keys, local]).encode()).hexdigest()
    if old is None and not networks:
        return None
    since = state.get("since", {}) if old and not state.get("lost") else {}
    if (old is None or signature != state.get("signature") or bool(networks) != ("inbound" in old["chain"])
            or old["rules"] != state.get("rules")):
        # Older nft versions can hit the netlink message limit at 32 ASNs.
        # Stage only empty objects. All traffic changes still commit together.
        prepare, rules = transaction(old, networks, bridge, ports, keys, local)
        if prepare:
            nft(commands=prepare)
        try:
            nft(commands=rules)
        except subprocess.CalledProcessError:
            if old is None:
                nft(commands=["delete table " + TABLE])
            raise
        state["signature"] = signature
        old = objects()
        state["rules"] = old["rules"]
    partial = set(state.get("partial", []))
    if not networks or not state.get("active") or state.get("lost"):
        partial.update(keys)
    state["partial"] = sorted(partial)
    state["active"] = bool(networks)
    state["lost"] = False
    retire(old, state, keys)
    state["since"] = {str(n): since.get(str(n), int(now.timestamp())) for n in networks}
    if not networks and not any("seen4_" + k in old["set"] for k in keys):
        nft(commands=["delete table " + TABLE])
        return None
    return old


def tick():
    previous = read(STATE, 64 * 1024 * 1024) if STATE.exists() else b"{}"
    state = json.loads(previous)
    desired = settings()
    numbers, bridge, ports = desired
    if not numbers and not state:
        STATUS.unlink(missing_ok=True)
        STATS.unlink(missing_ok=True)
        return
    old = objects()
    if not old and state.get("active"):
        state["lost"] = True
    cache = state.get("cache", {})
    state["cache"] = {str(n): cache[str(n)] for n in numbers if str(n) in cache}
    cache = state["cache"]
    now = int(time.time())
    # Restore or rotate before waiting on a network request.
    local_time = dt.datetime.now()
    rotate = old is None or any("seen4_" + k not in old["set"] for k in periods(local_time))
    if rotate and any(e.get("nets") for e in cache.values()):
        known = {n: cache[str(n)]["nets"] for n in numbers if cache.get(str(n), {}).get("nets")}
        apply(state, old, known, bridge, ports, local_time)
        old = objects()
    refresh(cache, numbers, now)
    # A slow download must not undo a disable, deletion or a bridge change.
    if settings() != desired:
        return
    networks = {n: cache[str(n)]["nets"] for n in numbers if cache[str(n)].get("nets")}
    failed = [n for n in numbers if cache[str(n)].get("failed")]
    now_local = dt.datetime.now()
    table = apply(state, old, networks, bridge, ports, now_local)
    publish_stats(table, state, now_local)
    if not numbers and not table:
        STATE.unlink(missing_ok=True)
        STATUS.unlink(missing_ok=True)
        return
    if json.dumps(state, separators=(",", ":")).encode() != previous:
        write(STATE, state)
    status = dict(requested=numbers, active=list(networks), bridge=bridge, failed=failed,
                  empty=[n for n in failed if cache[str(n)].get("empty")])
    if not numbers:
        STATUS.unlink(missing_ok=True)
    else:
        try:
            current = json.loads(read(STATUS, 4096))
        except ERRORS:
            current = {}
        if current.pop("updated", 0) < now - 60 or current != status:
            write(STATUS, dict(updated=int(time.time()), **status))


def main():
    os.umask(0o077)
    PRIVATE.mkdir(mode=0o700, exist_ok=True)
    with (PRIVATE / "lock").open("a") as lock:
        remove = sys.argv[1:] == ["--remove"]
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | (0 if remove else fcntl.LOCK_NB))
        except BlockingIOError:
            return
        try:
            if remove:
                if objects():
                    nft(commands=["delete table " + TABLE])
                STATE.unlink(missing_ok=True)
                STATUS.unlink(missing_ok=True)
                STATS.unlink(missing_ok=True)
                return
            timezone()
            tick()
        except ERRORS:
            write(STATUS, {"updated": int(time.time()), "error": True})
            raise


if __name__ == "__main__":
    main()

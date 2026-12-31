"""Run with unshare --net. Both ends are disposable, with no external routes."""
import datetime as dt
import json
import os
from pathlib import Path
import runpy
import socket
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

asn = runpy.run_path(str(Path(__file__).resolve().parents[1] / "scripts/asn_block.py"))
run = lambda *args: subprocess.run(args, check=True)


class NetworkTest(unittest.TestCase):
    def setUp(self):
        if [name for _, name in socket.if_nameindex()] != ["lo"]:
            self.fail("Use a fresh unshare --net namespace")
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.addCleanup(os.chdir, Path.cwd())
        os.chdir(self.tmp.name)
        for directory in ("data", "update", ".asn-block"):
            Path(directory).mkdir()
        client = subprocess.Popen(["unshare", "--net", "sh", "-c", "echo ready; exec sleep 90"],
                                  stdout=subprocess.PIPE)
        self.addCleanup(client.stdout.close)
        self.addCleanup(client.wait)
        self.addCleanup(client.terminate)
        self.assertEqual(client.stdout.readline(), b"ready\n")
        self.remote = ["nsenter", "-t", str(client.pid), "-n"]
        run("ip", "link", "add", "server", "type", "veth", "peer", "name", "client")
        self.addCleanup(run, "ip", "link", "delete", "server")
        run("ip", "link", "set", "client", "netns", str(client.pid))
        for dev, host, cmd in (("server", 1, []), ("client", 2, self.remote)):
            run(*cmd, "ip", "link", "set", dev, "up")
            run(*cmd, "ip", "address", "add", f"192.0.2.{host}/24", "dev", dev)
            run(*cmd, "ip", "-6", "address", "add", f"2001:db8::{host}/64", "dev", dev, "nodad")
        run("nft", "add", "table", "inet", "unrelated")
        self.addCleanup(run, "nft", "delete", "table", "inet", "unrelated")
        self.keys = asn["periods"](dt.datetime(2027, 1, 29, 10))
        self.ports = ["tcp80", "tcp443", "udp443"]
        self.nets = {64512: ["192.0.2.0/24", "2001:db8::/32"], 64513: ["192.0.2.2/32"]}

    def send(self, port, allowed, ipv6=False, udp=True):
        addr = "2001:db8::1" if ipv6 else "192.0.2.1"
        kind = socket.SOCK_DGRAM if udp else socket.SOCK_STREAM
        with socket.socket(socket.AF_INET6 if ipv6 else socket.AF_INET, kind) as server:
            server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            server.bind((addr, port))
            if not udp:
                server.listen(1)
            run(*self.remote, sys.executable, "-IB", "-c", """
import socket, sys
host, port, kind = sys.argv[1:]
with socket.socket(socket.AF_INET6 if ':' in host else socket.AF_INET, int(kind)) as s:
    s.settimeout(.22)
    try:
        s.connect((host, int(port)))
        s.send(b'fixture')
    except TimeoutError:
        pass
""", addr, str(port), str(int(kind)))
            server.settimeout(.15)
            try:
                if udp:
                    received = server.recv(32)
                else:
                    with server.accept()[0] as connection:
                        received = connection.recv(32)
            except TimeoutError:
                received = b""
            self.assertEqual(received, b"fixture" if allowed else b"", (addr, port, kind))

    def test_asn_cards(self):
        state = {}
        week = dt.datetime(2027, 2, 1, 9)

        def update(now):
            table = asn["apply"](state, asn["objects"](), self.nets, "", self.ports, now)
            asn["publish_stats"](table, state, now)
            raw = asn["STATS"].read_text()
            self.assertNotIn("192.0.2.", raw)
            self.assertNotIn("2001:db8:", raw)
            return json.loads(raw)

        update(week - dt.timedelta(days=1))
        self.addCleanup(run, "nft", "delete", "table", "inet", "botlight_asn")
        update(week)
        self.send(443, False)
        self.send(443, False)
        self.send(80, False, ipv6=True, udp=False)
        cards = update(week)["week"]["asns"]
        # A packet matching both ASNs is attributed to the first match only.
        self.assertEqual(cards["64512"], {"packets": 3, "unique": 2, "partial": False,
                                         "ports": {"TCP/80": 1, "TCP/443": 0, "UDP/443": 2}})
        self.assertEqual((cards["64513"]["packets"], cards["64513"]["unique"]), (0, 0))
        # A change in announcement ownership must not lose either ASN's counts.
        self.nets[64512] = ["2001:db8::/32"]
        update(week)
        self.send(443, False)
        self.send(443, False)
        row = update(week)["week"]["asns"]["64513"]
        self.assertEqual((row["packets"], row["unique"], row["ports"]["UDP/443"]), (2, 1, 2))
        self.assertEqual(asn["snapshot"](asn["objects"](), "w20270201")["unique"], 2)
        update(week + dt.timedelta(weeks=1))
        self.send(443, False)
        stats = update(week + dt.timedelta(weeks=2))
        self.assertEqual(stats["history"], [{"64512": 3, "64513": 2}, {"64512": 0, "64513": 1}])
        self.assertEqual(stats["week"]["asns"]["64513"]["packets"], 0)
        self.assertEqual(stats["month"]["asns"]["64513"]["packets"], 3)
        self.nets.clear()
        self.assertEqual(update(week + dt.timedelta(weeks=2))["month"]["asns"]["64513"]["unique"], 1)

    def test_packets_and_rotation(self):
        mod = asn["tick"].__globals__
        state = {}
        apply = asn["apply"]
        objects = asn["objects"]
        first = dt.datetime(2027, 1, 29, 10)
        apply(state, None, self.nets, "", self.ports, first)
        self.send(80, False, udp=False)
        self.send(443, False, udp=False)
        self.send(443, False, ipv6=True)
        self.send(443, False, ipv6=True)
        self.send(22, True, udp=False)
        self.send(53, True)
        self.send(853, True, udp=False)
        self.assertEqual(asn["snapshot"](objects(), self.keys[0])["unique"], 2)
        self.ports += ["tcp853", "udp53"]
        apply(state, objects(), self.nets, "192.0.2.2", self.ports, first)
        self.send(80, True, udp=False)
        self.send(443, True)
        self.send(53, False, ipv6=True)
        self.send(853, False, ipv6=True, udp=False)
        apply(state, objects(), self.nets, "2001:db8::2", self.ports, first)
        self.send(443, True, ipv6=True)
        self.send(53, False)
        now = dt.datetime(2027, 2, 1, 0)
        apply(state, objects(), self.nets, "", self.ports, now)
        month = json.loads(Path("data/asn-report-m202701.json").read_text())
        self.assertEqual(month["packets"], 7)
        self.assertEqual(month["asns"], {"AS64512": 7, "AS64513": 0})
        self.assertEqual(month["ports"]["TCP/853"], 1)
        self.assertEqual(month["ports"]["UDP/53"], 2)
        self.assertEqual(month["unique"], 2)
        self.assertTrue(month["partial"])
        self.assertEqual(asn["snapshot"](objects(), "m202702")["packets"], 0)
        self.send(443, False)
        apply(state, objects(), self.nets, "", self.ports, now.replace(hour=9))
        week = json.loads(Path("data/asn-report-w20270125.json").read_text())
        self.assertEqual((week["packets"], week["month"], week["unique"]), (8, 1, 2))
        self.assertEqual(asn["snapshot"](objects(), "m202702")["packets"], 1)
        self.assertEqual(asn["snapshot"](objects(), "w20270201")["packets"], 0)
        self.send(443, False)
        apply(state, objects(), {}, "", [], now.replace(hour=10))
        self.assertNotIn("inbound", objects()["chain"])
        self.send(443, True)
        self.assertEqual(asn["snapshot"](objects(), "m202702")["packets"], 2)
        apply(state, objects(), {}, "", [], dt.datetime(2027, 3, 1, 10))
        self.assertIsNone(objects())
        # Exercise the actual host poller with a fixture instead of contacting RIPEstat.
        pac = Path("data/pac.json")
        pac.write_text('{"asnBlock":{"enabled":true,"asns":[64512]}}')
        with patch.dict(mod, download=lambda number: self.nets[number]):
            asn["tick"]()
            asn["tick"]()
        self.send(443, False)
        status = json.loads(Path("data/asn-status.json").read_text())
        self.assertEqual(status["active"], [64512])
        run("nft", "flush", "table", "inet", "botlight_asn")
        asn["tick"]()
        self.send(443, False)
        run("nft", "delete", "table", "inet", "botlight_asn")
        # A full unique-IP set must never bypass the drop rule.
        with patch.dict(mod, LIMIT=1):
            asn["tick"]()
            self.send(443, False)
            run(*self.remote, "ip", "address", "add", "192.0.2.3/24", "dev", "client")
            run(*self.remote, "ip", "route", "replace", "192.0.2.1/32", "dev", "client", "src", "192.0.2.3")
            self.send(443, False)
            key = asn["periods"](dt.datetime.now())[0]
            report = asn["snapshot"](objects(), key)
            self.assertEqual((report["packets"], report["unique"], report["partial"]), (2, 1, True))
            card = asn["details"](objects(), {"partial": [], "since": {"64512": 0}}, key)["asns"]["64512"]
            self.assertEqual((card["ports"]["UDP/443"], card["unique"], card["partial"]), (2, 1, True))
        self.assertTrue(json.loads(Path(".asn-block/state.json").read_text())["partial"])
        pac.write_text("{}")
        asn["tick"]()
        self.send(443, True)
        self.assertFalse(Path("data/asn-status.json").exists())
        with patch.object(sys, "argv", ["asn_block.py", "--remove"]):
            asn["main"]()
        self.assertIsNone(objects())
        self.assertFalse(asn["STATS"].exists())
        self.assertIn("unrelated", subprocess.check_output(["nft", "list", "tables"], text=True))


if __name__ == "__main__":
    unittest.main()

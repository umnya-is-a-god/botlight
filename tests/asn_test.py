"""Offline checks for the host worker. Network and root privileges are not required."""
import datetime as dt
import json
import os
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch, Mock

asn = runpy.run_path(str(Path(__file__).resolve().parents[1] / "scripts/asn_block.py"))["tick"].__globals__


class AsnTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.addCleanup(os.chdir, Path.cwd())
        os.chdir(tmp.name)
        for directory in ("data", "update", ".asn-block"):
            Path(directory).mkdir()
        self.pac = Path("data/pac.json")

    def test_inactive_no_requests_or_nft(self):
        unused = Mock(side_effect=AssertionError("unexpected call"))
        with patch.dict(asn, nft=unused, download=unused):
            for value in ({}, {"asns": [], "enabled": True}, {"asns": [64512], "enabled": False}):
                self.pac.write_text(json.dumps({"asnBlock": value}))
                asn["tick"]()
                self.assertFalse(asn["STATE"].exists())
                self.assertFalse(asn["STATUS"].exists())

    def test_host_input(self):
        for numbers in ([False], [True], [-1], [0], [4294967295], ["64512"], [";"], [1] * 33):
            self.pac.write_text(json.dumps({"asnBlock": {"asns": numbers, "enabled": True}}))
            with self.assertRaises(ValueError):
                asn["settings"]()
        config = {"asnBlock": {"asns": [64512], "enabled": True}, "bridge_ipv4": "192.0.2.3",
                  "bridge": "2001:db8::1"}
        self.pac.write_text(json.dumps(config))
        self.assertEqual(asn["settings"](), ([64512], "2001:db8::1", ["tcp80", "tcp443", "udp443"]))
        Path("update/oc.disabled").mkdir()
        Path("update/ports").write_text("ad=1\ndnstt=1\nssh=1\n")
        self.assertEqual(asn["settings"]()[2], ["tcp80", "tcp443", "tcp853", "udp53"])
        config["bridge"] = "2001:db8::1%bad scope"
        self.pac.write_text(json.dumps(config))
        with self.assertRaises(ValueError):
            asn["settings"]()
        self.pac.unlink()
        self.pac.symlink_to("../update/ports")
        with self.assertRaises(OSError):
            asn["settings"]()

    def test_source_data(self):
        end = "2026-02-01T04:00:00"
        def item(prefix, until=end):
            return {"prefix": prefix, "timelines": [{"endtime": until}]}
        data = {"resource": "64512", "query_endtime": end, "prefixes": [
            item("8.8.8.0/25"), item("8.8.8.128/25"), item("2606:4700::/32"),
            item("9.0.0.0/8", "2026-01-30T00:00:00")]}
        response = {"status": "ok", "data": data}
        parse = asn["prefixes"]
        self.assertEqual(parse(64512, response), ["8.8.8.0/24", "2606:4700::/32"])
        with self.assertRaises(ValueError):
            parse(64513, response)
        for prefix in ("0.0.0.0/0", "::/0", "127.0.0.0/8", "10.0.0.0/8", "8.8.8.8/24", "bad syntax"):
            data["prefixes"] = [item(prefix)]
            with self.assertRaises(ValueError):
                parse(64512, response)
        data["prefixes"] = []
        with self.assertRaises(ValueError):
            parse(64512, response)

    def test_daily_and_failed_refresh(self):
        cache = {}
        fetch = Mock(side_effect=[["192.0.2.0/24"], None, ["192.0.2.0/25"]])
        with patch.dict(asn, download=fetch):
            for timestamp in (100, 86499, 86500, 87399):
                asn["refresh"](cache, [64512], timestamp)
            self.assertEqual(fetch.call_count, 2)
            self.assertEqual(cache["64512"]["nets"], ["192.0.2.0/24"])
            self.assertTrue(cache["64512"]["failed"])
            asn["refresh"](cache, [64512], 87400)
            self.assertEqual(cache["64512"]["nets"], ["192.0.2.0/25"])
            self.assertFalse(cache["64512"]["failed"])

    def test_disable_while_downloading(self):
        def changed(number):
            self.pac.write_text("{}")
            return ["192.0.2.0/24"]
        self.pac.write_text('{"asnBlock":{"asns":[64512],"enabled":true}}')
        with patch.dict(asn, objects=lambda: None, download=changed, apply=Mock(side_effect=AssertionError)):
            asn["tick"]()
            self.assertFalse(asn["STATE"].exists())

    def test_foreign_table(self):
        listing = [{"table": {"family": "inet", "name": "botlight_asn"}}]
        call = Mock(return_value=listing)
        with patch.dict(asn, nft=call), self.assertRaises(ValueError):
            asn["objects"]()
        self.assertFalse(any(c.kwargs for c in call.call_args_list))

    def test_periods(self):
        periods = asn["periods"]
        mon = dt.datetime(2027, 2, 1, 0)
        self.assertEqual(periods(mon - dt.timedelta(seconds=1)), ("w20270125", "m202701"))
        self.assertEqual(periods(mon), ("w20270125", "m202702"))
        self.assertEqual(periods(mon.replace(hour=8, minute=59)), ("w20270125", "m202702"))
        self.assertEqual(periods(mon.replace(hour=9)), ("w20270201", "m202702"))
        self.assertEqual(periods(dt.datetime(2027, 1, 1)), ("w20261228", "m202701"))


if __name__ == "__main__":
    unittest.main()

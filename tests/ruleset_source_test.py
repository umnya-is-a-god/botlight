"""Offline test for the reader in the deployed PHP image, including privilege drop."""
import base64
import contextlib
import io
import json
import os
import pathlib
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(pathlib.Path("app").resolve() if pathlib.Path("app").is_dir() else pathlib.Path.cwd()))
import ruleset_source as rs

# Tiny fixtures built locally with mihomo convert-ruleset and sing-box rule-set compile.
DOMAINS = base64.b64decode("KLUv/QQAbQIApANNUlMBAAMBAAAAAooAAtVaqqqqqlVUBgAhZ3RyZW9uLi5ldGVsc2xwZXBtdG1hLmF4K3NlLi53K3d3BwA6hwB5oC9YVfMBy7u4Tgs1+T9w")
IPS = base64.b64decode("KLUv/QQAjQEAwoEGDtABABgFAIDPBxHN8ncezyQzya9/VaA0RAgIADhTnTeAjGAAnAShOVEFMwYHB3IcJ6s=")
SRS = base64.b64decode("U1JTAnjaYmRgYmBkYGBsYWBgYGBaBQErQBwGxqtZGuk5JUWJqfnJeXr5eqk5qTl6OQUVBbmZuYlpiRVpxamlelzF5XrlvOVsjAwQwMTCJcLIACL+Cygw8u5gQAJggf/IgAEQAAD//162Jm4=")


class Sources(unittest.TestCase):
    def test_domain_and_ip(self):
        self.assertEqual(rs.read_mrs(IPS), {"ip_cidr": ["1.0.0.0/8", "2001:db8::/32"]})
        self.assertEqual(rs.read_mrs(DOMAINS), {"domain": ["www.sample.net"], "domain_suffix": [".test.org", "example.org"]})
        with self.assertRaises(ValueError):
            rs.read_mrs(DOMAINS[:-1])

    def test_no_private_or_self(self):
        with patch.object(rs.socket, "create_connection") as connect:
            for url in ["https://127.0.0.1/a", "https://169.254.169.254/", "https://10.1.1.1/a",
                        "http://8.8.8.8/", "https://8.8.8.8:8080/a", "https://1.1.1.1/"]:
                with self.assertRaises(ValueError):
                    rs.download(url, "1.1.1.1")
            connect.assert_not_called()

    def test_unsupported(self):
        with self.assertRaises(ValueError):
            rs.xray_matches([{"process_name": ["demo"]}])
        self.assertEqual(rs.xray_matches([{"domain_regex": ["^video"]}])["domain"], ["regexp:^video"])

    def test_union(self):
        def fake(url, _ip):
            self.assertNotEqual(os.getuid(), 0)
            return SRS if url.endswith(".srs") else DOMAINS
        payload = json.dumps({"links": {"mrs": "a.mrs", "srs": "a.srs"}, "ip": ""})
        with patch.object(rs, "download", fake), patch.object(sys, "stdin", io.StringIO(payload)), contextlib.redirect_stdout(io.StringIO()) as out:
            rs.main()
        data = json.loads(out.getvalue())
        self.assertEqual(data["behavior"], "domain")
        self.assertEqual(data["matches"]["domain"], ["domain:example.org", "full:www.sample.net", r"regexp:\.suffix\.local$", r"regexp:\.test\.org$"])
        self.assertEqual(data["matches"]["ip"], ["10.20.1.0/24", "2001:db8::/32"])
        self.assertEqual(base64.b64decode(data["files"]["srs"]), SRS)


if __name__ == "__main__":
    unittest.main()

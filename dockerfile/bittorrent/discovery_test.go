// SPDX-License-Identifier: MPL-2.0
package bittorrent

import (
	"bytes"
	"testing"
)

func TestBotlightDiscovery(t *testing.T) {
	const id = "20:abcdefghij0123456789"
	const ping = "d1:ad2:id" + id + "e1:q4:ping1:t2:aa1:y1:qe"
	const connect = "\x00\x00\x04\x17\x27\x10\x19\x80\x00\x00\x00\x00abcd"
	cases := []struct {
		packet string
		match  bool
	}{
		{ping, true},
		{"d1:ad2:id" + id + "9:info_hash" + id + "4:wantl2:n4ee1:q9:get_peers1:t2:aa1:v4:ABcd1:y1:qe", true},
		{"d1:ad2:id" + id + "6:target" + id + "e1:q9:find_node1:t1:a1:y1:qe", true},
		{"d1:ad2:id" + id + "9:info_hash" + id + "4:porti1234e5:token3:abce1:q13:announce_peer1:t1:a1:y1:qe", true},
		{connect, true},
		{connect + "extra", true},
		{connect[:15], false},
		{connect[:11] + "\x01abcd", false},
		{ping + "junk", false},
		{ping[:len(ping)-1], false},
		{"d1:ad2:id" + id + "e1:q9:get_peers1:t2:aa1:y1:qe", false},
		{"d1:ad2:id" + id + "e1:q4:ping1:t2:aa1:y1:re", false},
		{"d1:ad2:id" + id + "e1:q4:ping1:t2:aa1:y1:q1:y1:qe", false},
		{"d1:ad2:id99999999999999999999:abcd" + ping, false},
		{"d1:ad2:id" + id + "e1:q4:ping1:t2:aa1:y1:q1:ai1ee", false},
		{"\x00\x01\x00\x00\x21\x12\xa4\x42abcdefghijkl", false}, // STUN
		{"\xc0\x00\x00\x00\x01\x08abcdefgh\x08ijklmnop", false}, // QUIC
		{"\x12\x34\x01\x00\x00\x01\x00\x00\x00\x00\x00\x00\x07example\x03org\x00\x00\x01\x00\x01", false},
	}
	for i, tc := range cases {
		h, err := SniffBotlightUDP([]byte(tc.packet))
		if got := err == nil && h != nil && h.Protocol() == "bittorrent"; got != tc.match {
			t.Errorf("case %d: match=%t, want %t", i, got, tc.match)
		}
	}
	for i := 0; i < len(ping); i++ {
		if dhtQuery([]byte(ping[:i])) {
			t.Errorf("accepted prefix at %d", i)
		}
	}
	if dhtQuery(bytes.Repeat([]byte("d1:ad"), 500)) {
		t.Error("nested dictionaries")
	}
}

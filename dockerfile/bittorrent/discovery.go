// SPDX-License-Identifier: MPL-2.0
// Built into the optional Xray variant only. Keep the upstream uTP sniffer.
package bittorrent

import (
	"bytes"
	"encoding/binary"
	"strconv"
)

// SniffBotlightUDP recognizes the BEP 15 tracker connect header and BEP 5
// KRPC queries. Never classify based on a port, a peer IP or a substring.
func SniffBotlightUDP(b []byte) (*SniffHeader, error) {
	if len(b) >= 16 && binary.BigEndian.Uint64(b) == 0x41727101980 && binary.BigEndian.Uint32(b[8:]) == 0 {
		return &SniffHeader{}, nil
	}
	if len(b) >= 40 && len(b) <= 4096 && b[0] == 'd' && dhtQuery(b) {
		return &SniffHeader{}, nil
	}
	return SniffUTP(b)
}

// A bounded bencode reader for query headers and their arguments. No
// unbounded recursion or unbounded allocation from datagram lengths.
type cursor []byte

func (c *cursor) take(ch byte) bool {
	if len(*c) == 0 || (*c)[0] != ch {
		return false
	}
	*c = (*c)[1:]
	return true
}

func (c *cursor) str() ([]byte, bool) {
	i := bytes.IndexByte(*c, ':')
	if i < 1 || i > 4 || (i > 1 && (*c)[0] == '0') {
		return nil, false
	}
	n := 0
	for _, v := range (*c)[:i] {
		if v < '0' || v > '9' {
			return nil, false
		}
		n = n*10 + int(v-'0')
	}
	end := i + 1 + n
	if end > len(*c) {
		return nil, false
	}
	s := (*c)[i+1 : end]
	*c = (*c)[end:]
	return s, true
}

func (c *cursor) dict(args map[string]string) (map[string]string, bool) {
	if !c.take('d') {
		return nil, false
	}
	fields := make(map[string]string)
	for !c.take('e') {
		key, ok := c.str()
		if !ok || len(key) == 0 || len(key) > 48 || len(fields) >= 32 {
			return nil, false
		}
		k := string(key)
		if _, exists := fields[k]; exists {
			return nil, false
		}
		switch {
		case k == "a" && args != nil:
			values, ok := c.dict(nil)
			if !ok {
				return nil, false
			}
			for name, value := range values {
				args[name] = value
			}
			fields[k] = ""
		case k == "want" && c.take('l'):
			for !c.take('e') {
				if _, ok := c.str(); !ok {
					return nil, false
				}
			}
			fields[k] = ""
		case c.take('i'):
			end := bytes.IndexByte(*c, 'e')
			if end < 1 || end > 20 {
				return nil, false
			}
			if _, err := strconv.ParseInt(string((*c)[:end]), 10, 64); err != nil {
				return nil, false
			}
			fields[k] = ""
			*c = (*c)[end+1:]
		default:
			v, ok := c.str()
			if !ok {
				return nil, false
			}
			fields[k] = string(v)
		}
	}
	return fields, true
}

func dhtQuery(b []byte) bool {
	c := cursor(b)
	args := make(map[string]string)
	msg, ok := c.dict(args)
	if !ok || len(c) != 0 || msg["y"] != "q" || len(msg["t"]) == 0 || len(args["id"]) != 20 {
		return false
	}
	switch msg["q"] {
	case "get_peers":
		return len(args["info_hash"]) == 20
	case "announce_peer":
		return len(args["info_hash"]) == 20 && len(args["token"]) > 0
	case "find_node", "sample_infohashes":
		return len(args["target"]) == 20
	case "ping":
		return true
	}
	return false
}

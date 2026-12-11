#!/usr/bin/env python3
"""Check public SEO contracts after deploy; no secrets or third-party APIs."""
import json
import sys
import urllib.error
import urllib.request
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from urllib.parse import urlsplit

BASE = (sys.argv[1] if len(sys.argv) > 1 else "https://hoantienshopee.online").rstrip("/")
NS = {"s": "http://www.sitemaps.org/schemas/sitemap/0.9"}

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

opener = urllib.request.build_opener(NoRedirect())

def fetch(path):
    url = BASE + path
    request = urllib.request.Request(url, headers={"User-Agent": "SEO-Smoke/1.0", "Sec-Fetch-Mode": "navigate"})
    try:
        with opener.open(request, timeout=20) as res:
            return res.status, res.headers, res.read().decode("utf-8")
    except urllib.error.HTTPError as res:
        return res.code, res.headers, res.read().decode("utf-8", errors="replace")

class Head(HTMLParser):
    def __init__(self):
        super().__init__()
        self.canonical = []
        self.meta = {}
        self.schemas = []
        self.in_schema = False
        self.schema = ""
    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "link" and attrs.get("rel") == "canonical":
            self.canonical.append(attrs.get("href"))
        if tag == "meta":
            self.meta[attrs.get("name") or attrs.get("property")] = attrs.get("content")
        if tag == "script" and attrs.get("type") == "application/ld+json":
            self.in_schema = True
            self.schema = ""
    def handle_data(self, data):
        if self.in_schema:
            self.schema += data
    def handle_endtag(self, tag):
        if tag == "script" and self.in_schema:
            self.schemas.append(json.loads(self.schema))
            self.in_schema = False

def check_public(path):
    status, headers, html = fetch(path)
    assert status == 200, (path, status)
    head = Head()
    head.feed(html)
    assert head.canonical == [BASE + path], (path, head.canonical)
    assert head.meta.get("description"), path
    assert "noindex" not in (head.meta.get("robots") or ""), path
    assert "noindex" not in headers.get("X-Robots-Tag", ""), path
    assert head.meta.get("og:url") == BASE + path, path
    return head

def check():
    for path in ["/", "/ma-giam-gia-shopee", "/san-deal-shopee", "/huong-dan", "/lich-su-gia-shopee"]:
        check_public(path)
    for old, new in [("/deals", "/san-deal-shopee"), ("/vouchers", "/ma-giam-gia-shopee")]:
        status, headers, _ = fetch(old)
        assert status == 301 and headers["Location"] == BASE + new, (old, status)
    status, headers, _ = fetch("/login")
    assert status == 200 and "noindex" in headers.get("X-Robots-Tag", "")
    status, _, robots = fetch("/robots.txt")
    assert status == 200 and "Sitemap: " + BASE + "/sitemap.xml" in robots
    status, _, xml = fetch("/sitemap.xml")
    assert status == 200
    index = ET.fromstring(xml)
    children = [n.text for n in index.findall("s:sitemap/s:loc", NS)]
    assert BASE + "/sitemap-pages.xml" in children
    for url in children:
        assert url.startswith(BASE + "/sitemap-") and url.endswith(".xml"), url
        status, _, child_xml = fetch(url[len(BASE):])
        assert status == 200
        locations = [n.text for n in ET.fromstring(child_xml).findall("s:url/s:loc", NS)]
        assert len(locations) <= 50000 and len(locations) == len(set(locations)), url
        for location in locations:
            assert location.startswith(BASE + "/"), location
            assert not urlsplit(location).query and not urlsplit(location).fragment, location
            assert not urlsplit(location).path.startswith(("/admin", "/auth", "/api", "/wallet", "/orders", "/profile", "/login", "/register")), location
    print("SEO production smoke checks passed.")

if __name__ == "__main__":
    check()

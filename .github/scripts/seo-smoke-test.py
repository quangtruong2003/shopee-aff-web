#!/usr/bin/env python3
"""Check public SEO contracts after deploy; no secrets or third-party APIs."""
import json
import sys
import urllib.error
import urllib.request
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from urllib.parse import urlsplit, urljoin
from collections import defaultdict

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
        self.links = set()
        self.titles = []
        self.in_title = False
        self.meta = {}
        self.schemas = []
        self.in_schema = False
        self.schema = ""
    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "a" and attrs.get("href"):
            self.links.add(attrs["href"])
        if tag == "title":
            self.in_title = True
        if tag == "link" and attrs.get("rel") == "canonical":
            self.canonical.append(attrs.get("href"))
        if tag == "meta":
            self.meta[attrs.get("name") or attrs.get("property")] = attrs.get("content")
        if tag == "script" and attrs.get("type") == "application/ld+json":
            self.in_schema = True
            self.schema = ""
    def handle_data(self, data):
        if self.in_title:
            self.titles.append(data)
        if self.in_schema:
            self.schema += data
    def handle_endtag(self, tag):
        if tag == "title":
            self.in_title = False
        if tag == "script" and self.in_schema:
            self.schemas.append(json.loads(self.schema))
            self.in_schema = False

def check_public(path):
    status, headers, html = fetch(path)
    assert status == 200, (path, status)
    head = Head()
    head.feed(html)
    assert head.canonical == [BASE + path], (path, head.canonical)
    assert "".join(head.titles).strip(), (path, "missing title")
    assert head.meta.get("description"), path
    assert "noindex" not in (head.meta.get("robots") or ""), path
    assert "noindex" not in headers.get("X-Robots-Tag", ""), path
    assert head.meta.get("og:url") == BASE + path, path
    return head

def check():
    for path in ["/", "/ma-giam-gia", "/san-deal", "/huong-dan", "/lich-su-gia-san-pham"]:
        check_public(path)
    legacy_routes = [
        ("/deals", "/san-deal"),
        ("/vouchers", "/ma-giam-gia"),
        ("/lich-su-gia-shopee", "/lich-su-gia-san-pham"),
        ("/ma-giam-gia-shopee", "/ma-giam-gia"),
        ("/san-deal-shopee", "/san-deal"),
        ("/check-gia-shopee", "/check-gia"),
        ("/check-hoan-tien-shopee", "/check-hoan-tien"),
    ]
    for old, new in legacy_routes:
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
    all_locations = set()
    for url in children:
        assert url.startswith(BASE + "/sitemap-") and url.endswith(".xml"), url
        status, _, child_xml = fetch(url[len(BASE):])
        assert status == 200
        locations = [n.text for n in ET.fromstring(child_xml).findall("s:url/s:loc", NS)]
        assert len(locations) <= 50000 and len(locations) == len(set(locations)), url
        for location in locations:
            assert location not in all_locations, (location, "duplicate across sitemaps")
            all_locations.add(location)
            assert location.startswith(BASE + "/"), location
            assert "shopee" not in urlsplit(location).path.lower(), location
            assert not urlsplit(location).query and not urlsplit(location).fragment, location
            assert not urlsplit(location).path.startswith(("/admin", "/auth", "/api", "/wallet", "/orders", "/profile", "/login", "/register")), location
    if "--crawl" in sys.argv[2:]:
        audit(all_locations)
    print("SEO production smoke checks passed.")

def audit(locations):
    """Bounded public crawl: no auth, forms, queries or off-origin requests."""
    limit = 60
    ordered = sorted(locations)
    # Always include the home page and fixed landing pages before dynamic URLs.
    ordered.sort(key=lambda url: (urlsplit(url).path.count("/"), url))
    sample = ordered[:limit]
    titles = defaultdict(list)
    descriptions = defaultdict(list)
    graph = {}
    for url in sample:
        head = check_public(url[len(BASE):])
        titles[" ".join("".join(head.titles).split()).casefold()].append(url)
        descriptions[" ".join(head.meta["description"].split()).casefold()].append(url)
        links = set()
        for href in head.links:
            absolute = urljoin(url, href)
            parsed = urlsplit(absolute)
            if parsed.scheme == "https" and parsed.netloc == urlsplit(BASE).netloc and not parsed.query:
                links.add(parsed._replace(fragment="").geturl())
        graph[url] = links
    errors = []
    for name, values in [("title", titles), ("description", descriptions)]:
        errors.extend(f"Duplicate {name}: {', '.join(urls)}" for urls in values.values() if len(urls) > 1)
    if len(sample) == len(locations):
        reached = set()
        pending = [BASE + "/"]
        while pending:
            url = pending.pop()
            if url in reached or url not in graph:
                continue
            reached.add(url)
            pending.extend(graph[url] & locations - reached)
        errors.extend(f"Unreachable sitemap URL from home: {url}" for url in sorted(locations - reached))
    else:
        print(f"Orphan check skipped: only {len(sample)} of {len(locations)} URLs sampled.")
    # Validate public editorial links that are not in the sitemap (e.g. removed article).
    checked = set(locations)
    for links in graph.values():
        for url in sorted(links - checked):
            path = urlsplit(url).path
            if not path.startswith(("/huong-dan/", "/lich-su-gia-san-pham/", "/ma-giam-gia/")):
                continue
            if len(checked - locations) >= limit:
                break
            checked.add(url)
            status, headers, _ = fetch(path)
            if status != 200 and not (status == 301 and headers.get("Location", "") in locations):
                errors.append(f"Broken public editorial link ({status}): {url}")
    print(f"SEO crawl checked {len(sample)}/{len(locations)} sitemap URLs and {len(checked - locations)} editorial links.")
    if errors:
        raise AssertionError("\n".join(errors))


if __name__ == "__main__":
    check()

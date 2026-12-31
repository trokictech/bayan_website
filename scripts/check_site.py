"""Check a built Simply Bayan site offline with python scripts/check_site.py _site."""

import json
import os
import re
import sys
from html import unescape
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote, urljoin, urlsplit


REQUEST_TIME = "mailto:jenny@simplybayan.com?subject=Discovery%20call%20availability"
CLIENT_AREA = "https://worthy-royalblue-yak-24.hostingersite.com/"
FREE_CALL = CLIENT_AREA + "checkout.php?flow=call"
PURCHASE = CLIENT_AREA + "checkout.php?flow=buy"
CALL_BOOKMARK = "/#discovery-call"
GUIDE_SIGNUP = "https://reach-forms.hostingerusercontent.com/form/ea9985d3-4fe5-4b19-a990-542e013109b6"
PLANS = {"heart": 1, "clarity": 3, "rooted": 6}
CHECKOUT_LINKS = {FREE_CALL, PURCHASE} | {f"{PURCHASE}&plan={count}" for count in PLANS.values()}
PRICING = "/coaching-for-women/#pricing"
REDIRECTS = {
    "/approach/": "/coaching-for-women/#in-session",
    "/faith-mindset/": "/coaching-for-women/#faith",
    "/clarity-call/": "/about/#my-story",
    "/contact/": "/#contact",
    "/sessions/": PRICING,
    "/product/heart-and-mind-session1/": "/coaching-for-women/#heart",
    "/product/the-clarity-journey1/": "/coaching-for-women/#clarity",
    "/product/rooted-in-yourself1/": "/coaching-for-women/#rooted",
    "/booking/": CALL_BOOKMARK,
    "/discovery/": CALL_BOOKMARK,
    "/client/": CLIENT_AREA,
    "/product/free-30-minute-discovery-session/": CALL_BOOKMARK,
    "/product/book-a-remaining-coaching-session/": CLIENT_AREA,
}


def files(root):
    for folder, dirs, names in os.walk(root):
        dirs[:] = [d for d in dirs if not d.startswith((".", "_"))
                   and d not in {"review", "scripts", "vendor", "node_modules"}]
        for name in names:
            path = Path(folder) / name
            yield "/" + path.relative_to(root).as_posix(), path


class Page(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.ids = set()
        self.links = set()
        self.errors = []
        self.tags = []
        self.feed(html)
        self.close()
        for tag in ("title", "description", "main", "h1"):
            if self.tags.count(tag) != 1:
                self.errors.append(f"expected one {tag}")

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        self.tags.append(tag)
        if tag == "a" and (attrs.get("href", "").startswith(CLIENT_AREA) or "data-checkout" in attrs):
            target = attrs.get("href")
            if target == CLIENT_AREA and "data-checkout" not in attrs:
                if "target" in attrs:
                    self.errors.append("client portal should open in the same tab")
            elif (target not in CHECKOUT_LINKS or "data-checkout" not in attrs or "target" in attrs
                  or attrs.get("aria-haspopup") != "dialog" or attrs.get("aria-controls") != "checkout-dialog"):
                self.errors.append("expected a preview checkout link opening the shared dialog")
        if tag == "meta" and attrs.get("name") == "description" and attrs.get("content", "").strip():
            self.tags.append("description")
        if "id" in attrs:
            if attrs["id"] in self.ids:
                self.errors.append(f"duplicate id #{attrs['id']}")
            self.ids.add(attrs["id"])
        for key in ("href", "src", "action", "poster", "cite"):
            if key in attrs:
                self.links.add(attrs[key])
        for key in ("aria-controls", "aria-labelledby", "aria-describedby", "for"):
            self.links.update("#" + value for value in attrs.get(key, "").split())


def check(output):
    source = Path(__file__).resolve().parents[1]
    routes = {url for url, _ in files(source) if url.endswith("/index.html")}
    if "/index.html" not in routes or not output.is_dir():
        sys.exit(f"Expected source pages and a built site in {output}")
    built = dict(files(output))
    pages = {}
    shared = {}
    errors = []
    for url in sorted(routes - built.keys()):
        errors.append(f"{url}: missing from build")
    for url, path in built.items():
        if not url.endswith(".html"):
            continue
        if url not in routes:
            errors.append(f"{url}: unexpected HTML page")
            continue
        html = path.read_text(encoding="utf-8")
        page = pages[url] = Page(html)
        if "{{" in html or "{%" in html or html.startswith("---"):
            page.errors.append("unrendered template")
        version = re.search(r'data-release="(\d+)"', html)
        if not version or version[1] != shared.setdefault("release", version[1]):
            page.errors.append("missing or inconsistent build version")
        else:
            assets = ["styles.css", "site.js"]
            if 'data-stories=' in html:
                assets.extend(["stories.css", "stories.js"])
            for asset in assets:
                if f"/{asset}?v={version[1]}" not in page.links:
                    page.errors.append(f"missing or stale {asset}")
        if html.count('class="button header-call"') != 1 or html.count('id="navigation"') != 1:
            page.errors.append("expected one menu and one free call button in the header")
        if 'checkout.hostinger.com' in html or '<dialog id="checkout-dialog"' not in html:
            page.errors.append("expected preview checkout without live Hostinger links")
        closing = re.search(r'<section class="section closing".*?</section>', html, re.S)
        if closing and any(f'href="{link}"' not in closing[0] for link in (FREE_CALL, PURCHASE)):
            page.errors.append("missing discovery or purchase option in the closing invitation")
        if any(urlsplit(link).path in REDIRECTS and not urlsplit(link).netloc for link in page.links):
            page.errors.append("link to a retired page")
        redirect = REDIRECTS.get(url.removesuffix("index.html"))
        if redirect and (f'content="0; url={redirect}"' not in html or redirect not in page.links):
            page.errors.append("incorrect redirect or fallback")
        if ('data-stories=' in html) != (url == "/index.html"):
            page.errors.append("only the homepage should have the story carousel")
        if url == "/index.html":
            if page.ids & {"sessions", "pricing"}:
                page.errors.append("unexpected homepage pricing section")
            intro = re.search(r'<section class="hero wrap".*?</section>', html, re.S)
            if not intro or any(f'href="{link}"' not in intro[0] for link in (FREE_CALL, PURCHASE, PRICING)):
                page.errors.append("missing homepage discovery, purchase or pricing link")
        if url == "/coaching-for-women/index.html":
            pricing = re.search(r'<section id="pricing".*?</section>', html, re.S)
            if not pricing or f'href="{CLIENT_AREA}"' not in pricing[0].rpartition("</article>")[2]:
                page.errors.append("missing client area link below the offers")
            for key, count in PLANS.items():
                offer = re.search(rf'<article id="{key}".*?</article>', html, re.S)
                label = f"Choose {count} session" + ("s" if count > 1 else "")
                if (not offer or "<details>" not in offer[0] or label not in offer[0]
                    or f'href="{PURCHASE}&plan={count}"' not in unescape(offer[0])):
                    page.errors.append(f"missing {key} package details or plan selection")
        if any(link.startswith(("https://simplybayan.com/discovery", "https://simplybayan.com/product/")) for link in page.links):
            page.errors.append("obsolete booking link")
        if url in {"/index.html", "/free-guide/index.html"}:
            if html.count(f'href="{GUIDE_SIGNUP}" data-guide-signup') != 1 or "guide-dialog" not in page.ids:
                page.errors.append("expected one guide signup and a dialog")
        if url == "/free-guide/index.html" and "/assets/free-guide.pdf" not in built:
            page.errors.append("missing PDF for the guide signup redirect")
        if url in {"/index.html", "/google-ads/index.html"} and REQUEST_TIME not in page.links:
            page.errors.append("missing discovery time request")
        if url in {"/booking/index.html", "/sessions/index.html", "/discovery/index.html"}:
            mapping = re.search(r'const fragments = (\{.*?\});', html, re.S)
            fragments = json.loads(mapping[1]) if mapping else {}
            expected = {"#discovery-request": REQUEST_TIME} if url == "/discovery/index.html" else {"#returning": CLIENT_AREA}
            if url == "/booking/index.html":
                expected.update({"#purchase": PRICING, "#request-time": REQUEST_TIME,
                                 "#booking-info": "/coaching-for-women/#questions"})
            if not expected.items() <= fragments.items():
                page.errors.append("incorrect booking bookmark destinations")
        if url.startswith("/resources/") and url != "/resources/index.html":
            if html.count('class="reading-suggestion"') != 1:
                page.errors.append("expected one related article")
        for tag, marker in (("header", "masthead"), ("footer", "wrap")):
            matches = re.findall(rf"<{tag}\b[^>]*\b{marker}\b.*?</{tag}>", html, re.S)
            if len(matches) != 1:
                page.errors.append(f"expected one shared {tag}")
                continue
            markup = re.sub(r'\s+aria-current="[^"]+"', "", matches[0])
            if '<a class="brand" href="/"' not in markup:
                page.errors.append(f"missing homepage link on {tag} logo")
            if markup.count(f'href="{FREE_CALL}"') != 1 or "Book a free call" not in markup:
                page.errors.append(f"expected one direct free call link in {tag}")
            if f'href="{PRICING}"' not in markup:
                page.errors.append(f"missing direct pricing link in {tag}")
            if tag == "footer" and not re.search(r'<a href="mailto:([^"]+)">\1</a>', markup):
                page.errors.append("missing visible email address in footer")
            if tag == "header":
                if markup.count(f'href="{CLIENT_AREA}"') != 1:
                    page.errors.append("expected one returning client shortcut in the header")
                nav = re.search(r'<nav id="navigation".*?</nav>', markup, re.S)
                if not nav or re.findall(r'href="([^"]+)"', nav[0]) != ["/about/", PRICING, "/resources/"]:
                    page.errors.append("unexpected primary navigation")
            markup = " ".join(markup.split())
            if markup != shared.setdefault(tag, markup):
                page.errors.append(f"inconsistent {tag}")
        errors.extend(f"{url}: {error}" for error in page.errors)

    links = {url: page.links for url, page in pages.items()}
    for url, path in built.items():
        if url.endswith(".css"):
            links[url] = re.findall(r"""url\(['"]?([^'")]+)""", path.read_text(encoding="utf-8"))
    for url, targets in links.items():
        for target in targets:
            ref = urlsplit(urljoin(url, target))
            if ref.scheme or ref.netloc:
                continue
            path = unquote(ref.path)
            if path.endswith("/"):
                path += "index.html"
            if path not in built:
                errors.append(f"{url}: missing target {target}")
            elif path in pages and ref.fragment and unquote(ref.fragment) not in pages[path].ids:
                errors.append(f"{url}: missing fragment {target}")

    if errors:
        sys.exit("\n".join(sorted(errors)))
    print(f"Checked {len(pages)} pages, shared layout, metadata, links, fragments and assets.")


if __name__ == "__main__":
    check(Path(sys.argv[1] if len(sys.argv) > 1 else "_site").resolve())

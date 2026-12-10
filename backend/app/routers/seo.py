"""robots.txt and sitemap.xml, for search engines (and AdSense's review).

Caddy sends /robots.txt and /sitemap.xml of the site here. Addresses in them
start with PUBLIC_URL (e.g. https://app.cardoscope.app).
"""

from xml.sax.saxutils import escape
from urllib.parse import quote

from fastapi import APIRouter
from fastapi.responses import PlainTextResponse, Response

from app.config import settings
from app.db import DbConnection

router = APIRouter(tags=["meta"])

# Pages of the app worth listing, besides one page per card.
STATIC_PAGES = ["/", "/privacy", "/terms"]


def _base() -> str:
    return settings.public_url.rstrip("/")


@router.get("/robots.txt", response_class=PlainTextResponse)
def robots() -> str:
    # /api stays allowed: search engines call it to show a card page.
    return (
        "User-agent: *\n"
        "Disallow: /account/\n"
        "Disallow: /collection\n"
        "Disallow: /search\n"
        f"\nSitemap: {_base()}/sitemap.xml\n"
    )


@router.get("/sitemap.xml")
def sitemap(conn: DbConnection) -> Response:
    """Every card page, plus the static pages (about 21,000 addresses, under the 50,000 limit)."""
    last_day = conn.execute("SELECT max(snapshot_date) FROM price_guide_runs").fetchone()
    lastmod = f"<lastmod>{last_day[0].isoformat()}</lastmod>" if last_day and last_day[0] else ""
    card_ids = [row[0] for row in conn.execute("SELECT card_id FROM cards WHERE game = 'pokemon' ORDER BY card_id")]

    base = _base()
    urls = [f"<url><loc>{escape(base + page)}</loc></url>" for page in STATIC_PAGES]
    for card_id in card_ids:
        loc = escape(base + "/card/" + quote(card_id, safe=""))
        urls.append(f"<url><loc>{loc}</loc>{lastmod}</url>")
    body = (
        '<?xml version="1.0" encoding="UTF-8"?>\n'
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n'
        + "\n".join(urls)
        + "\n</urlset>\n"
    )
    return Response(content=body, media_type="application/xml")

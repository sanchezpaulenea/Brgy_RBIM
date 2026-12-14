"""Render frontend-defense-guide.html to PDF via Playwright."""
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent
HTML = ROOT / "frontend-defense-guide.html"
PDF = ROOT.parent / "Brgy_RBIM_Frontend_Defense_Guide.pdf"


def main() -> None:
    url = HTML.as_uri()
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.goto(url, wait_until="networkidle")
        page.emulate_media(media="print")
        page.pdf(
            path=str(PDF),
            format="A4",
            print_background=True,
            margin={"top": "0mm", "bottom": "0mm", "left": "0mm", "right": "0mm"},
            display_header_footer=True,
            header_template="<div></div>",
            footer_template=(
                '<div style="font-size:8px;width:100%;text-align:center;'
                "color:#6b7a8d;font-family:Segoe UI,sans-serif;"
                'padding:4px 14mm 8mm;">'
                "Brgy RBIM Frontend Defense Guide · Happy Hallow · "
                '<span class="pageNumber"></span> / <span class="totalPages"></span>'
                "</div>"
            ),
        )
        browser.close()
    print(f"Wrote {PDF} ({PDF.stat().st_size / 1024:.1f} KB)")


if __name__ == "__main__":
    main()

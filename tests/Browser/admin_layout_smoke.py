"""Check real Laravel-rendered synthetic Admin pages in Chromium at three widths.

Run after the M21 navigation and M20 advertising feature tests have exported
fixtures. All browser requests are intercepted: no production or external data.
"""
import os
import shutil
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[2]
fixtures = Path(os.environ["ORBIT_ADMIN_UI_FIXTURES"])
assets = root / "public/assets/orbit-admin"
pages = sorted(fixtures.glob("*.html"))
assert len(pages) >= 79, f"Expected all Admin routes, found {len(pages)}"
assert (fixtures / "populated-creative.html").exists(), "Missing populated review fixture"

def respond(route):
    path = urlparse(route.request.url).path
    if path.endswith("/admin/assets/admin.css"):
        route.fulfill(path=assets / "admin.css", content_type="text/css")
    elif path.endswith("/admin/assets/admin.js"):
        route.fulfill(path=assets / "admin.js", content_type="application/javascript")
    elif path.endswith("/admin/assets/orbit-logo.png"):
        route.fulfill(path=assets / "orbit-logo.png", content_type="image/png")
    elif "/advertising/creatives/" in path and path.endswith("/preview"):
        route.fulfill(path=fixtures / "creative.png", content_type="image/png")
    else:
        route.abort()

with sync_playwright() as p:
    chrome = shutil.which("google-chrome") or shutil.which("chromium")
    assert chrome, "Chrome/Chromium is required for Admin browser smoke tests"
    browser = p.chromium.launch(executable_path=chrome, headless=True, args=["--no-sandbox"])
    failures = []
    for width in (1440, 1024, 390):
        context = browser.new_context(viewport={"width": width, "height": 900})
        context.route("**/*", respond)
        page = context.new_page()
        for fixture in pages:
            page.set_content(fixture.read_text(encoding="utf-8"), wait_until="load")
            if fixture.name == "populated-creative.html":
                page.locator(".record-card details summary").first.click()
            if fixture.name == "populated-campaign.html":
                form = page.locator("[data-quick-campaign]")
                sponsor_mode = form.locator("[data-sponsor-mode]")
                sponsor = form.locator("[data-sponsor-select]")
                creative_mode = form.locator("[data-creative-mode]")
                creative = form.locator("[data-creative-select]")
                sponsor_mode.select_option("existing")
                sponsor.select_option(index=1)
                creative_mode.select_option("existing")
                creative.select_option(index=1)
                assert creative.input_value(), "Approved creative must be selectable for its sponsor"
                assert form.locator('[data-creative-fields="new"]').is_hidden()
                sponsor_mode.select_option("new")
                assert creative_mode.input_value() == "new"
                assert form.locator('[data-sponsor-fields="new"]').is_visible()
                assert form.locator('[data-creative-fields="new"]').is_visible()
                assert form.locator('input[name="asset"]').get_attribute("required") is not None
                assert sponsor.is_disabled()
            result = page.evaluate("""() => {
                const main = document.querySelector('.content');
                if (!main) return {missing: true};
                const children = [...main.children].filter(el => el.matches('.page-heading,.panel,.stat-grid,.two-col,.form-layout,.notice,.back,.admin-guidance,footer') && el.getBoundingClientRect().height > 0);
                const gaps = children.slice(1).map((el,i) => el.getBoundingClientRect().top - children[i].getBoundingClientRect().bottom);
                const overflow = document.documentElement.scrollWidth - window.innerWidth;
                const clipped = [...document.querySelectorAll('.record-card input:not([type=hidden]),.record-card select,.record-card button,[data-quick-campaign] input:not([type=hidden]),[data-quick-campaign] select,[data-quick-campaign] button')].filter(el => {
                    const r = el.getBoundingClientRect();
                    if (!r.width || !r.height) return false;
                    const c = el.closest('.record-card,[data-quick-campaign]').getBoundingClientRect();
                    return r.left < c.left - 1 || r.right > c.right + 1;
                }).length;
                return {overflow, minGap: gaps.length ? Math.min(...gaps) : 100, clipped,
                    grid: getComputedStyle(main).display === 'grid'};
            }""")
            if result.get("missing") or not result.get("grid") or result["overflow"] > 2 or result["minGap"] < 15 or result["clipped"]:
                failures.append(f"{fixture.name} at {width}px: {result}")
        context.close()
    browser.close()
    if failures:
        raise AssertionError("\\n".join(failures))
    print(f"Checked {len(pages)} rendered Admin views at 1440, 1024 and 390px.")

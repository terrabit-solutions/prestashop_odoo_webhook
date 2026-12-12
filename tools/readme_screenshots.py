"""Screenshots of the module pages for README.md, from the local Docker shop (PrestaShop 9.0).

Usage: python tools/readme_screenshots.py [base_url]   (default http://localhost:8090)
Needs: playwright + system Chrome; the back office employee language set to English;
the module configured, with at least one delivered and one failed row in the log.
"""
import pathlib
import subprocess
import sys

from playwright.sync_api import sync_playwright

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
OUT = pathlib.Path(__file__).resolve().parent.parent / "docs" / "screenshots"
LOGIN, PASSWORD = "demo@terrabit.test", "Demo-tbodoo-2026"  # test shop of docker/docker-compose.yml
MARK = "outline: 3px solid #f08c00 !important; outline-offset: 3px; border-radius: 4px;"


def set_config(key, value):
    """Changes a module setting in the ps9 container (docker/ps_actions.php copied to /tmp)."""
    compose = pathlib.Path(__file__).resolve().parent.parent / "docker" / "docker-compose.yml"
    subprocess.run(
        ["docker", "compose", "-f", str(compose), "exec", "-T", "-u", "www-data", "ps9",
         "php", "/tmp/ps_actions.php", "set", key, value],
        check=True, capture_output=True,
    )


HIDE_HEADER = ".header-toolbar, .main-header, #header, .page-head { visibility: hidden !important; }"


def mark(page, selectors):
    for sel in selectors:
        page.locator(sel).first.evaluate(f"e => e.setAttribute('style', (e.getAttribute('style') || '') + ';{MARK}')")


with sync_playwright() as p:
    browser = p.chromium.launch(channel="chrome")
    page = browser.new_page(viewport={"width": 1400, "height": 1000}, device_scale_factor=1)
    page.goto(f"{BASE}/admin-dev/index.php")
    page.fill("input[type=email]", LOGIN)
    page.fill("input[type=password]", PASSWORD)
    page.keyboard.press("Enter")
    page.wait_for_load_state("networkidle")
    configure = f"{BASE}/admin-dev/index.php?controller=AdminModules&configure=tbodoowebhook"
    # an example address on the picture, the local test Odoo for the test ping
    set_config("TBODOO_URL", "https://erp.example.com")
    page.goto(configure)
    page.wait_for_load_state("networkidle")
    mark(page, ["input[name='TBODOO_URL']", "input[name='TBODOO_TOKEN']", "input[name='TBODOO_SECRET']"])
    page.add_style_tag(content=HIDE_HEADER)
    page.locator("form[id$='_form'] .panel").first.screenshot(path=OUT / "01_configuration.png")
    set_config("TBODOO_URL", "http://odoo.test:8097")
    page.goto(configure)
    page.wait_for_load_state("networkidle")

    page.click("button[name='submitTbOdooTest']")
    page.wait_for_load_state("networkidle")
    page.locator(".alert-success").last.scroll_into_view_if_needed()
    page.screenshot(path=OUT / "02_test_ping.png", clip={"x": 0, "y": 0, "width": 1400, "height": 420})

    page.add_style_tag(content=HIDE_HEADER)
    # the cron token of the test shop stays off the picture
    page.evaluate("""() => document.querySelectorAll('pre').forEach(
        pre => { pre.textContent = pre.textContent.replace(/token=[0-9a-f]+/, 'token=<cron token>'); })""")
    log = page.locator(".panel:has(.icon-list)").first
    mark(page, ["button[name='submitTbOdooRetryFailed']", "a[href*='tbodoo_retry=']"])
    log.screenshot(path=OUT / "03_delivery_log.png")
    page.locator(".panel:has(.icon-time)").first.screenshot(path=OUT / "04_cron.png")
    browser.close()
print("written to", OUT)

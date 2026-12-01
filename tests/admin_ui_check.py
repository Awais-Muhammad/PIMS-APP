"""Browser smoke test of the admin web panel (needs playwright + chrome). Usage: python3 tests/admin_ui_check.py http://127.0.0.1:8099 admin 'Passw0rd!x'"""
import sys, time
SFX = str(int(time.time()))[-6:]
from playwright.sync_api import sync_playwright

base, user, pw = sys.argv[1], sys.argv[2], sys.argv[3]
errors = []
with sync_playwright() as p:
    b = p.chromium.launch(executable_path="/usr/bin/google-chrome", args=["--no-sandbox"], headless=True)
    page = b.new_page(viewport={"width": 1280, "height": 900})
    page.on("pageerror", lambda e: errors.append("pageerror: %s" % e))
    page.on("console", lambda m: errors.append("console: %s" % m.text) if m.type == "error" else None)
    page.goto(base + "/admin/")
    page.fill("input[name=username]", user)
    page.fill("input[name=password]", pw)
    page.click("#loginForm button")
    page.wait_for_selector("#menu a", timeout=8000)
    items = page.eval_on_selector_all("#menu a", "els => els.map(e => [e.dataset.s, e.textContent])")
    print(len(items), "menu items")
    for screen, title in items:
        page.click('#menu a[data-s="%s"]' % screen)
        page.wait_for_timeout(350)
        txt = page.inner_text("#view")[:80].replace("\n", " ")
        bad = "Loading" in txt[:10]
        print(("SLOW " if bad else "ok   "), title, "|", txt[:50])
    # add a department through the generic form
    page.click('#menu a[data-s="resource:departments"]')
    page.wait_for_selector("#add")
    page.click("#add")
    page.fill("dialog input[name=code]", "EE" + SFX)
    page.fill("dialog input[name=name]", "Electrical Engineering " + SFX)
    page.click("dialog button.primary")
    page.wait_for_timeout(600)
    assert "Electrical Engineering " + SFX in page.inner_text("#view"), "department not listed"
    print("department created via form")
    # add a teacher through the user form (temporary password dialog)
    page.click('#menu a[data-s="users:teacher"]')
    page.wait_for_selector("#add")
    page.click("#add")
    page.fill("dialog input[name=full_name]", "Ayesha Khan")
    page.fill("dialog input[name=username]", "ayesha." + SFX)
    page.fill("dialog input[name=employee_no]", "EMP-" + SFX)
    page.wait_for_timeout(300)
    page.select_option("dialog select[name=department_id]", index=1)
    page.click("dialog button.primary")
    page.wait_for_selector("dialog code", timeout=5000)
    print("teacher created, temp password shown:", len(page.inner_text("dialog code")) >= 10)
    page.click("dialog [data-close]")
    # upload an APK through the admin UI
    import zipfile, os
    apk = "/tmp/test_app.apk"
    with zipfile.ZipFile(apk, "w") as z:
        z.writestr("AndroidManifest.xml", "x"); z.writestr("classes.dex", "y" * 3000)
    page.click('#menu a[data-s="apk_versions"]')
    page.wait_for_selector("#up")
    page.click("#up")
    page.set_input_files("dialog input[name=apk]", apk)
    page.fill("dialog input[name=version_name]", "1.0." + SFX[-3:])
    page.fill("dialog input[name=version_code]", str(int(SFX)))
    page.click("dialog button.primary")
    page.wait_for_selector("text=Publish", timeout=5000)
    page.click("button[data-a=publish]")
    page.wait_for_timeout(700)
    print("apk rows:", page.inner_text("#view")[:160].replace("\n", " "))
    # permissions matrix loads and saves
    page.click('#menu a[data-s="permissions"]')
    page.wait_for_selector("#pm table")
    page.click("#sv")
    page.wait_for_timeout(500)
    print("toast:", page.inner_text("#toast"))
    page.screenshot(path="/tmp/admin_perm.png")
    b.close()
print("JS errors:", errors if errors else "none")
sys.exit(1 if errors else 0)

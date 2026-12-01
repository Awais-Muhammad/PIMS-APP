# GitHub se APK banane ka asaan tareeqa (Roman Urdu)

**Zaroori:** pehle cPanel par server install karein (`DEPLOY_CPANEL.md`), phir APK banayein.

1. github.com par **private repository** banayen aur poora project folder upload karein (`.github` folder samet).
2. **Keystore banayen (sirf ek baar):** Windows par JDK 17 install karein, phir `scripts\windows\create_keystore.bat` chalayen. `release.keystore` aur passwords ko 2 jagah safe rakhein. **Ye file kabhi GitHub par ya WhatsApp par na dalen.** Ye kho gayi to app ka update install nahi hoga.
3. GitHub → Settings → Secrets and variables → Actions mein ye secrets banayen: `KEYSTORE_BASE64`, `KEYSTORE_PASSWORD`, `KEY_ALIAS`, `KEY_PASSWORD`, `SERVER_URL` (jaise `https://aapka-domain.com/api`).
4. GitHub → **Actions** → *Build Android APK* → **Run workflow** → Version name `1.0.0`, Version code `1`, type `release`.
5. 30-45 minute baad green tick aayega. Run kholen → **Artifacts** se APK download karein.
6. Phone par install karke test karein (login, QR scan, GPS).
7. Admin web panel (`https://aapka-domain.com/admin/`) → **APK Versions** → upload → **Publish**. Ab sab users ko app mein "Update available" nazar aayega. Ya APK seedha WhatsApp par bhej dein.
8. Har naye release par **Version code barhana lazmi hai** (1, 2, 3 ...) aur **wohi keystore** istemal karni hai.

Pehli dafa build fail ho sakti hai (ye workflow abhi chalayi nahi gayi). Aisi surat mein failed run ki laal (red) error lines copy karke mujhe bhej dein, main theek kar dunga.

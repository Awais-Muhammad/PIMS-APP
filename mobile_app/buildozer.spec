[app]
title = University
package.name = universityapp
package.domain = org.university
source.dir = .
source.include_exts = py,png,jpg,json,ttf
source.exclude_dirs = tests, bin, .git, .github, __pycache__, android_extra/res
# version / version code are patched by build scripts and GitHub Actions
version = 1.0.0
android.numeric_version = 1

requirements = python3,kivy==2.3.0,kivymd==1.2.0,pillow,requests,urllib3,charset-normalizer,idna,certifi,pyjnius,android,segno,plyer

icon.filename = %(source.dir)s/assets/icon.png
presplash.filename = %(source.dir)s/assets/presplash.png
orientation = portrait
fullscreen = 0
android.presplash_color = #1A3376

# Camera (QR scan), GPS (teacher geofence), network, notifications (Android 13+)
android.permissions = INTERNET,ACCESS_NETWORK_STATE,CAMERA,ACCESS_FINE_LOCATION,ACCESS_COARSE_LOCATION,POST_NOTIFICATIONS

android.api = 34
android.minapi = 24
android.ndk = 25b
android.archs = arm64-v8a
android.accept_sdk_license = True
android.allow_backup = False
android.release_artifact = apk
android.debug_artifact = apk

# AndroidX is required by ZXing (QR scanner) and FileProvider (opening downloaded PDFs)
android.enable_androidx = True
# kotlin-stdlib-jdk7/jdk8 are pinned to 1.8.22 on purpose: since Kotlin 1.8 they are empty stubs of kotlin-stdlib,
# and mixing 1.8.x stdlib with 1.7.x jdk7/jdk8 causes "Duplicate class kotlin.*" in checkDebugDuplicateClasses.
android.gradle_dependencies = com.journeyapps:zxing-android-embedded:4.3.0,androidx.core:core:1.12.0,com.google.firebase:firebase-messaging:23.4.1,org.jetbrains.kotlin:kotlin-stdlib-jdk7:1.8.22,org.jetbrains.kotlin:kotlin-stdlib-jdk8:1.8.22
# FileProvider + (optional) Firebase resources
android.add_resources = android_extra/res
# The FileProvider <provider> element is added to p4a's manifest template by build/prepare_p4a.sh

p4a.branch = v2024.01.21

[buildozer]
log_level = 2
warn_on_root = 1

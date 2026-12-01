"""Insert the FileProvider <provider> element into python-for-android's SDL2
AndroidManifest template (inside <application>).

Why: p4a v2024.01.21 has no option for child elements of <application>; its
`extra_manifest_application_arguments` only adds *attributes* to the <application>
tag, so putting a <provider> element there breaks manifest parsing.

usage: python build/patch_p4a_manifest.py <AndroidManifest.tmpl.xml> <provider.xml>
"""
import sys
import xml.dom.minidom

tmpl_path, provider_path = sys.argv[1], sys.argv[2]
tmpl = open(tmpl_path, encoding="utf-8").read()
provider = open(provider_path, encoding="utf-8").read().strip()

xml.dom.minidom.parseString(  # must be well-formed (raises otherwise)
    '<r xmlns:android="http://schemas.android.com/apk/res/android">' + provider + "</r>")

if "androidx.core.content.FileProvider" in tmpl:
    print("template already patched")
    sys.exit(0)
if tmpl.count("</application>") != 1:
    sys.exit("unexpected template: expected exactly one </application>")

indented = "\n".join("        " + line for line in provider.splitlines())
tmpl = tmpl.replace("    </application>", indented + "\n    </application>", 1)
open(tmpl_path, "w", encoding="utf-8").write(tmpl)
print("patched", tmpl_path)

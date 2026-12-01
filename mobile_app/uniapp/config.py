"""Static configuration. The server URL is NOT hardcoded: it comes from assets/server.json (written at build time
from the SERVER_URL secret/variable) and can be changed on the login screen (gear icon)."""
import json
import os

HERE = os.path.dirname(os.path.abspath(__file__))
ASSETS = os.path.join(os.path.dirname(HERE), "assets")
PLACEHOLDER_URL = "https://your-domain.example/api"


def default_server_url() -> str:
    env = os.environ.get("UNI_SERVER_URL")
    if env:
        return env.rstrip("/")
    try:
        with open(os.path.join(ASSETS, "server.json"), "r", encoding="utf-8") as fh:
            url = json.load(fh).get("server_url", "")
            if url:
                return url.rstrip("/")
    except (OSError, ValueError):
        pass
    return PLACEHOLDER_URL


def normalize_server_url(url: str) -> str:
    """Accept 'example.com', 'https://example.com' or 'https://example.com/api' and return the API base URL."""
    url = (url or "").strip().rstrip("/")
    if not url:
        raise ValueError("Server address is required")
    if "://" not in url:
        url = "https://" + url
    if not url.lower().startswith("https://") and os.environ.get("UNI_ALLOW_HTTP") != "1":
        raise ValueError("Only HTTPS server addresses are allowed")
    if not url.endswith("/api"):
        url += "/api"
    return url

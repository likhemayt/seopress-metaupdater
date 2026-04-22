"""
WordPress SEOPress Meta Updater (automated)
============================================
Sends your local CSV to a REST endpoint on your WordPress site (registered
by the Code Snippets plugin) which updates SEOPress meta title/description
on each post or page and returns results as JSON.

SETUP (one time):
  1. pip install requests
  2. In WP Admin: install the "Code Snippets" plugin.
  3. Snippets → Add New → paste the contents of seopress_update_meta_snippet.php
     (everything except the opening <?php tag).
  4. In that snippet, replace SHARED_TOKEN with a long random string, and paste
     the SAME string into SHARED_TOKEN below. Save & Activate the snippet.
  5. Settings → Permalinks → Save Changes (flushes REST rewrites).
  6. Edit meta_data.csv — columns: post_id, meta_title, meta_description.
  7. Run:  python wp_seopress_meta_updater.py

After that, day-to-day use is just: edit CSV → run Python. No re-uploads.
"""

import csv
import sys
import requests

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    sys.stderr.reconfigure(encoding="utf-8", errors="replace")

# ─────────────────────────────────────────────
#  CONFIG
# ─────────────────────────────────────────────
ENDPOINT_URL  = "https://YOUR-WORDPRESS-SITE.com/wp-json/seopress-updater/v1/update"
SHARED_TOKEN  = "CHANGE-ME-to-a-long-random-string-at-least-32-chars"  # Must match the snippet exactly

CSV_FILE      = "meta_data.csv"
DRY_RUN       = False  # True = preview only.  False = write to the site.
MAX_ROWS      = 1      # Safety cap for first live run. 0 = process all.
# ─────────────────────────────────────────────


def run():
    print("=" * 55)
    print("  WordPress SEOPress Meta Updater")
    print("=" * 55)
    print(f"🧪 DRY RUN" if DRY_RUN else "🚀 LIVE MODE")
    print(f"   Endpoint: {ENDPOINT_URL}")
    print(f"   CSV     : {CSV_FILE}")
    print(f"   MAX_ROWS: {'all' if MAX_ROWS == 0 else MAX_ROWS}\n")

    if SHARED_TOKEN.startswith("CHANGE-ME"):
        print("❌ SHARED_TOKEN is still the placeholder. Set it in this file AND in the Code Snippet.")
        sys.exit(1)

    try:
        with open(CSV_FILE, "rb") as f:
            files = {"csv": (CSV_FILE, f, "text/csv")}
            data  = {
                "dry_run":  "1" if DRY_RUN else "0",
                "max_rows": str(MAX_ROWS),
            }
            headers = {"X-Update-Token": SHARED_TOKEN}
            print("📡 Sending CSV to endpoint…\n")
            resp = requests.post(ENDPOINT_URL, files=files, data=data, headers=headers, timeout=120)
    except FileNotFoundError:
        print(f"❌ CSV not found: {CSV_FILE}")
        sys.exit(1)
    except requests.RequestException as e:
        print(f"❌ Network error: {e}")
        sys.exit(1)

    if resp.status_code != 200:
        print(f"❌ Endpoint returned HTTP {resp.status_code}")
        print(f"   Response: {resp.text[:500]}")
        sys.exit(1)

    try:
        payload = resp.json()
    except ValueError:
        print("❌ Endpoint did not return JSON. First 500 chars of response:")
        print(resp.text[:500])
        sys.exit(1)

    if "error" in payload:
        print(f"❌ Endpoint error: {payload['error']}")
        sys.exit(1)

    # ─── Print results ───
    for r in payload.get("results", []):
        pid     = r.get("post_id", "?")
        status  = r.get("status", "?")
        message = r.get("message", "")
        icon    = {"ok": "✅", "dry_run": "🧪", "skipped": "⚠️ ", "error": "❌"}.get(status, "•")
        ptype   = f" ({r['post_type']})" if r.get("post_type") else ""
        print(f"{icon} Post {pid}{ptype}: {status} — {message}")
        if status in ("dry_run", "ok"):
            print(f"    Title : {r.get('title', '')}")
            print(f"    Desc  : {r.get('description', '')}")

    # ─── Summary ───
    print()
    print("=" * 55)
    if payload.get("capped"):
        print(f"🛡️  Safety cap hit: processed {payload['processed']} of {payload['total_rows']} rows (MAX_ROWS={MAX_ROWS}).")
        print("   Set MAX_ROWS = 0 to process all, after you've confirmed one worked.")
    if payload.get("dry_run"):
        print(f"Dry run complete — {payload.get('processed', 0)} row(s) previewed.")
    else:
        print(f"Done!  ✅ {payload.get('success', 0)} updated   ❌ {payload.get('failed', 0)} failed")
    print("=" * 55)

    # ─── Save log ───
    log_file = "meta_update_results.csv"
    with open(log_file, "w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=["post_id", "post_type", "title", "description", "status", "message"])
        writer.writeheader()
        for r in payload.get("results", []):
            writer.writerow({k: r.get(k, "") for k in writer.fieldnames})
    print(f"📋 Results log saved to: {log_file}")


if __name__ == "__main__":
    run()

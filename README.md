# SEOPress Meta Updater

Bulk-update SEOPress meta titles and meta descriptions on a WordPress site from a local CSV file.

## Description

A small toolkit for WordPress sites using the **SEOPress** SEO plugin. You maintain your meta titles and descriptions in a spreadsheet (`meta_data.csv`), and a Python script pushes them to your WordPress site through a lightweight PHP endpoint that writes directly to the SEOPress meta keys (`_seopress_titles_title`, `_seopress_titles_desc`).

## Purpose

Editing SEO meta one post at a time in the WP admin is slow and error-prone when you have dozens or hundreds of pages to update. This tool lets you:

- Edit all your metadata in a single CSV (easy to review, diff, and keep in version control).
- Push changes to the live site in one command.
- Preview every change with a **dry run** before writing.
- Cap the number of rows processed per run (`MAX_ROWS`) as a safety net for first-time live runs.
- Get a per-row result log (`meta_update_results.csv`) with ok / skipped / error status and messages.
- Re-run as often as you want — the PHP side stays on the server, you only re-edit the CSV and re-run Python.

Authentication is a shared secret token sent in the `X-Update-Token` header, so no WP login is required for the automated flow.

## Instructions

### 1. Requirements
- A WordPress site with the **SEOPress** plugin installed and active.
- Python 3.8+ on your local machine.
- `pip install requests`

### 2. Install the server-side endpoint
Pick **one** of the two versions below (see *Versions* section) and install it on your WordPress site. Both versions expose the same behavior — they differ only in how they're deployed.

### 3. Set the shared token
In both the server-side file **and** `wp_seopress_meta_updater.py`, replace:

```
CHANGE-ME-to-a-long-random-string-at-least-32-chars
```

with the **same** long random string. Keep this string secret — anyone with it can modify meta on your site.

### 4. Point Python at your site
In `wp_seopress_meta_updater.py`, set:

```python
ENDPOINT_URL = "https://YOUR-WORDPRESS-SITE.com/wp-json/seopress-updater/v1/update"
```

(If you use the standalone PHP version, `ENDPOINT_URL` is the direct path to that PHP file on your server instead.)

### 5. Prepare the CSV
Create `meta_data.csv` next to the Python script with this header:

```csv
post_id,meta_title,meta_description
50424,Example Title | Brand,Short meta description under ~160 chars.
```

`post_id` is the numeric WordPress post/page ID.

### 6. Run it
```bash
python wp_seopress_meta_updater.py
```

Recommended first run: keep `DRY_RUN = True` and `MAX_ROWS = 1` at the top of the script. Inspect the output, then flip `DRY_RUN = False` and raise `MAX_ROWS` (or set to `0` for all rows) once you're confident.

Results are printed to the console and written to `meta_update_results.csv`.

## Versions

There are two interchangeable server-side implementations. Pick whichever fits your workflow — both register the same behavior.

### Version A — Code Snippet (recommended)
**File:** `seopress_update_meta_snippet.php`

Runs through the [Code Snippets](https://wordpress.org/plugins/code-snippets/) (or WPCode) plugin. Nothing is uploaded to the server filesystem.

- Install the Code Snippets plugin in WP Admin.
- Snippets -> Add New, paste the contents of `seopress_update_meta_snippet.php` **without** the opening `<?php` tag.
- Set `SHARED_TOKEN` inside the snippet.
- Activate the snippet.
- Settings -> Permalinks -> Save Changes (flushes REST rewrites).
- Endpoint becomes live at: `https://YOUR-SITE.com/wp-json/seopress-updater/v1/update`
- To disable: deactivate or delete the snippet.

Use this when you don't have (or don't want) SFTP access, or when you want all your custom logic managed inside WP Admin.

### Version B — Standalone PHP file
**File:** `seopress_update_meta.php`

A single PHP file you upload to the WordPress root (next to `wp-config.php`). Supports two modes:

- **API mode** — called by the Python script via HTTPS POST with `X-Update-Token`. Same flow as Version A.
- **Browser mode** — visit the file's URL while logged in as a WordPress administrator. Uses a local `meta_data.csv` sitting next to the PHP file and renders an HTML results table. Governed by the `$DRY_RUN`, `$MAX_ROWS`, `$CSV_FILE` variables at the top of the file.

Use this when you prefer file-based deployment (Git-managed theme / custom plugin directory, CI/CD, etc.) or when you want the in-browser admin preview as well as the API.

## Files

| File | Role |
| --- | --- |
| `wp_seopress_meta_updater.py` | Local CLI that reads `meta_data.csv` and POSTs it to the WP endpoint. |
| `seopress_update_meta_snippet.php` | Server-side endpoint, Code Snippets version. |
| `seopress_update_meta.php` | Server-side endpoint, standalone file version (API + browser modes). |
| `meta_data.csv` | Your input data. Not committed — create locally. |
| `meta_update_results.csv` | Per-row result log, written by the Python script. Not committed. |

## Security notes

- The shared token is the only thing protecting the endpoint — use a long random string (32+ chars) and rotate it if it ever leaks.
- The server-side file contains no hardcoded token in this repo; you must set `SHARED_TOKEN` yourself before the endpoint will accept requests.
- The endpoint only writes to `_seopress_titles_title` and `_seopress_titles_desc`. It does not modify post content, publish status, or any other field.

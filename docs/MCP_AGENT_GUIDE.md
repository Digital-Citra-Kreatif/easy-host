# Easy Host — Standard AI Agent Instructions

Drop the snippet below into your team's `CLAUDE.md`, `.cursor/rules`, or agent system instructions for fast, low-token, zero-guesswork deployments via the Easy Host MCP server.

---

```markdown
## Hosting Previews with Easy Host (MCP)

Easy Host serves **static HTML/CSS/JS** client previews (`*.demo-ku.com`). It does **not** run PHP, Node.js, or SSR backends.

### Token-saving rules
- **Skip `get_panel_info` and `list_records`** for Easy Host tasks.
- Call `easyhost_guide(topic="context")` **once** if you need workspace slugs or existing site subdomains; call `easyhost_guide` (default `topic="all"`) if you need limits or action schemas.
- If the user already named an existing `subdomain` or `site` id, call `deploy_site` directly.

### Deploy workflow
1. **Build locally first** if the project uses a bundler (Vite, Astro, Next.js static export, etc.) so a static folder contains `index.html` (e.g. `dist/`, `build/`, `out/`). Plain HTML/CSS/JS uses the folder containing `index.html`.
2. **Avoid duplicates**: when updating an existing preview, pass `site="<subdomain or id>"` to `deploy_site`. Only pass `name` (and optional `subdomain`, `workspace`, `note`) for a brand-new site.
3. **Run the returned shell command**, replacing `<BUILD_DIR>` with the folder containing `index.html`. Never upload `node_modules/`, `.git/`, or `.env`.
4. **Verify** the upload returned `{"ok":true,...}` and report the preview URL to the user. (All previews automatically serve `X-Robots-Tag: noindex` and `robots.txt` `Disallow: /`.)

### Manage sites
- **Deployment history**: `list_deployments(site="<id or subdomain>")`
- **Download ZIP**: `download_site(site="<id or subdomain>", deployment?=<id>)`
- **Actions** via `run_action(resource="sites", record=<site_id>, action=..., data=...)`:
  - `publish` (`data: {}`)
  - `unpublish` (`data: {}`) — **ask user first**
  - `clone` (`data: {name, subdomain?, workspace_id?}`)
  - `rollback` (`data: {deployment?}`)
- **Delete**: `delete_record(resource="sites", id=<site_id>)` — **ask user first**
```

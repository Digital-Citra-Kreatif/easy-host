# Easy Host — VPS Setup Guide (Ubuntu, no Docker)

Dashboard + MCP: `https://host.demo-ku.com`
Client previews: `https://<subdomain>.demo-ku.com`

---

## 1. Cloudflare DNS

In Cloudflare for `demo-ku.com`, add two `A` records pointing to your VPS IP:

- `host` → `<VPS_IP>` (DNS only / grey cloud, or proxied)
- `*` → `<VPS_IP>` (DNS only / grey cloud recommended so Caddy handles wildcard TLS cleanly)

Create a Cloudflare API token with **Zone → DNS → Edit** on `demo-ku.com` (used by Caddy for the wildcard certificate).

---

## 2. Server packages (Ubuntu 24.04)

```bash
# PHP 8.4 + extensions
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
sudo apt install -y php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-zip php8.4-gd php8.4-intl php8.4-bcmath unzip zip git mysql-server

# Composer
curl -sS https://getcomposer.org/installer | sudo php -- --install-dir=/usr/local/bin --filename=composer
```

### Caddy with Cloudflare DNS module

Download Caddy prebuilt with `github.com/caddy-dns/cloudflare` from https://caddyserver.com/download (or build with `xcaddy`), install to `/usr/bin/caddy`, and set up the systemd service:

```bash
sudo curl -fsSL "https://caddyserver.com/api/download?os=linux&arch=amd64&p=github.com%2Fcaddy-dns%2Fcloudflare" -o /usr/bin/caddy
sudo chmod +x /usr/bin/caddy
```

Put your Cloudflare token in `/etc/caddy/env` (readable only by root/caddy):

```bash
sudo mkdir -p /etc/caddy
echo 'CLOUDFLARE_API_TOKEN=your_cf_token_here' | sudo tee /etc/caddy/env >/dev/null
sudo chmod 600 /etc/caddy/env
```

Add `EnvironmentFile=/etc/caddy/env` to `/etc/systemd/system/caddy.service.d/override.conf`, then copy `deploy/Caddyfile` to `/etc/caddy/Caddyfile` and reload Caddy.

---

## 3. MySQL database

```sql
CREATE DATABASE easy_host CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'easy_host'@'localhost' IDENTIFIED BY 'strong-random-password';
GRANT ALL PRIVILEGES ON easy_host.* TO 'easy_host'@'localhost';
FLUSH PRIVILEGES;
```

---

## 4. App & storage directories

```bash
sudo mkdir -p /var/www/easy-host /srv/easyhost/sites
# Clone the repo into /var/www/easy-host, then:
cd /var/www/easy-host
composer install --no-dev --optimize-autoloader

cp .env.example .env
php artisan key:generate
```

Edit `.env` for production:

```dotenv
APP_NAME="Easy Host"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://host.demo-ku.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=easy_host
DB_USERNAME=easy_host
DB_PASSWORD=strong-random-password

# Cookie isolation (important when previews share the root domain demo-ku.com)
SESSION_COOKIE=__Host-easyhost_session
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax

EASYHOST_PREVIEW_DOMAIN=demo-ku.com
EASYHOST_PREVIEW_SCHEME=https
EASYHOST_SITES_PATH=/srv/easyhost/sites
EASYHOST_SERVE_PREVIEWS=false
```

### Permissions

PHP-FPM (`www-data`) writes to `/srv/easyhost/sites`; Caddy (`caddy`) reads it:

```bash
sudo chown -R www-data:www-data /var/www/easy-host /srv/easyhost/sites
sudo chmod -R 755 /srv/easyhost/sites
sudo usermod -aG www-data caddy
```

Raise PHP upload limits in `/etc/php/8.4/fpm/conf.d/99-easyhost.ini`:

```ini
upload_max_filesize = 110M
post_max_size = 110M
```

Then restart PHP-FPM: `sudo systemctl restart php8.4-fpm`.

---

## 5. Migrate, seed roles, create first super-admin

```bash
cd /var/www/easy-host
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan sunrice:assets
sudo -u www-data php artisan sunrice:sync-permissions
sudo -u www-data php artisan sunrice:roles
sudo -u www-data php artisan sunrice:make-admin
sudo -u www-data php artisan optimize
```

---

## 6. Queue worker & scheduler

```bash
sudo cp /var/www/easy-host/deploy/easyhost-queue.service /etc/systemd/system/
sudo systemctl enable --now easyhost-queue
```

Add the Laravel scheduler to `www-data`'s crontab (`sudo crontab -u www-data -e`):

```cron
* * * * * cd /var/www/easy-host && php artisan schedule:run >> /dev/null 2>&1
```

---

## 7. Connecting an AI agent (MCP)

1. Sign in at `https://host.demo-ku.com/admin`.
2. Create a **Workspace** and add your team members (with the `member` role).
3. Add the MCP server to their AI agent — **OAuth** handles sign-in automatically in the browser:

```bash
# Claude Code (OAuth — opens browser to approve)
claude mcp add --transport http easyhost https://host.demo-ku.com/mcp
```

Or in JSON config (Cursor / Antigravity / other OAuth-capable MCP clients):

```json
{
  "mcpServers": {
    "easyhost": {
      "url": "https://host.demo-ku.com/mcp"
    }
  }
}
```

> **Manual token alternative:** If an agent does not support MCP OAuth, open **Administration → AI access**, create a personal token (`sra_…`), and pass `"headers": { "Authorization": "Bearer sra_YOUR_TOKEN" }` (or `--header "Authorization: Bearer sra_YOUR_TOKEN"` in Claude Code). Connected OAuth agents also appear under **Administration → AI access** and can be revoked anytime.

Then ask the agent: *"Host this project using easyhost"*.

For standardized, token-saving agent instructions you can copy into `CLAUDE.md` or `.cursor/rules`, see `docs/MCP_AGENT_GUIDE.md`. Agents can also call the built-in `easyhost_guide` MCP tool at any time.

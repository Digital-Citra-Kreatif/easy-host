<?php

return [

    /*
     * Previews live at {subdomain}.{preview_domain}, e.g. acme.demo-ku.com.
     * In local development "localhost" works: acme.localhost:8000.
     */
    'preview_domain' => env('EASYHOST_PREVIEW_DOMAIN', 'demo-ku.com'),

    'preview_scheme' => env('EASYHOST_PREVIEW_SCHEME', 'https'),

    /*
     * Where site files live on disk. Caddy serves
     * {sites_path}/{subdomain}/current directly.
     */
    'sites_path' => env('EASYHOST_SITES_PATH', storage_path('app/sites')),

    /*
     * Let Laravel itself serve previews (for local development without
     * Caddy). Keep this off in production: Caddy serves the files.
     */
    'serve_previews' => (bool) env('EASYHOST_SERVE_PREVIEWS', false),

    'max_upload_mb' => (int) env('EASYHOST_MAX_UPLOAD_MB', 100),

    'max_files' => (int) env('EASYHOST_MAX_FILES', 5000),

    /* Deployments kept per site; older ones are pruned. */
    'keep_deployments' => (int) env('EASYHOST_KEEP_DEPLOYMENTS', 10),

    /* Minutes a deploy upload link / download link stays valid. */
    'link_ttl_minutes' => (int) env('EASYHOST_LINK_TTL', 15),

    /* Days a deleted (trashed) site is kept before its files are purged. */
    'purge_after_days' => (int) env('EASYHOST_PURGE_AFTER_DAYS', 30),

    /* Days an MCP OAuth access token stays valid before the agent must re-authorize. */
    'oauth_token_days' => (int) env('EASYHOST_OAUTH_TOKEN_DAYS', 90),

    'reserved_subdomains' => [
        'host', 'www', 'api', 'app', 'admin', 'mail', 'smtp', 'imap', 'pop',
        'ftp', 'ns1', 'ns2', 'mcp', 'static', 'assets', 'cdn', 'status',
        'dashboard', 'login', 'auth',
    ],

    /*
     * File extensions never accepted in an upload: anything a server could
     * execute or that changes server behaviour.
     */
    'blocked_extensions' => [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps',
        'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'jsp', 'exe',
        'dll', 'so', 'htaccess', 'htpasswd', 'env',
    ],

    /* Ignored (silently skipped) when extracting an upload. */
    'ignored_paths' => [
        '__MACOSX/', '.DS_Store', 'Thumbs.db', 'desktop.ini', '.git/', 'node_modules/',
    ],
];

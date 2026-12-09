<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Authorize {{ $client->name }} — {{ $appName }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: #f8fafc;
            color: #0f172a;
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            line-height: 1.5;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.75rem;
            box-shadow: 0 10px 25px -10px rgba(15, 23, 42, 0.08);
        }
        .brand {
            font-size: 0.8125rem;
            font-weight: 600;
            letter-spacing: 0.02em;
            color: #64748b;
            text-transform: uppercase;
            margin-bottom: 0.5rem;
        }
        h1 {
            margin: 0 0 0.5rem;
            font-size: 1.25rem;
            font-weight: 600;
            color: #0f172a;
        }
        .subtitle {
            margin: 0 0 1.25rem;
            font-size: 0.9375rem;
            color: #475569;
        }
        .meta {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 0.875rem 1rem;
            margin-bottom: 1.25rem;
            font-size: 0.875rem;
        }
        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 1rem;
            padding: 0.25rem 0;
        }
        .meta-label { color: #64748b; }
        .meta-value {
            color: #0f172a;
            font-weight: 500;
            text-align: right;
            word-break: break-all;
        }
        .permissions {
            margin: 0 0 1.25rem;
            padding-left: 1.125rem;
            font-size: 0.875rem;
            color: #334155;
        }
        .permissions li { margin-bottom: 0.35rem; }
        .toggle {
            display: flex;
            align-items: flex-start;
            gap: 0.625rem;
            padding: 0.75rem 0.875rem;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            margin-bottom: 1.25rem;
            font-size: 0.875rem;
            cursor: pointer;
        }
        .toggle input { margin-top: 0.2rem; }
        .toggle small { display: block; color: #64748b; font-size: 0.8125rem; }
        .alert {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            border-radius: 10px;
            padding: 0.875rem 1rem;
            font-size: 0.875rem;
            margin-bottom: 1.25rem;
        }
        .actions {
            display: flex;
            gap: 0.75rem;
        }
        button {
            flex: 1;
            padding: 0.65rem 1rem;
            border-radius: 9px;
            font-size: 0.9375rem;
            font-weight: 500;
            cursor: pointer;
            border: 1px solid transparent;
        }
        .btn-primary {
            background: #0f172a;
            color: #ffffff;
        }
        .btn-primary:hover { background: #1e293b; }
        .btn-secondary {
            background: #ffffff;
            color: #334155;
            border-color: #cbd5e1;
        }
        .btn-secondary:hover { background: #f8fafc; }
        .footnote {
            margin: 1rem 0 0;
            font-size: 0.75rem;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="brand">{{ $appName }} · MCP</div>
        <h1>Authorize {{ $client->name }}</h1>
        <p class="subtitle">An AI agent is requesting access to your {{ $appName }} workspaces over MCP.</p>

        <div class="meta">
            <div class="meta-row">
                <span class="meta-label">Signed in as</span>
                <span class="meta-value">{{ $user->name }} ({{ $user->email }})</span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Client</span>
                <span class="meta-value">{{ $client->name }}</span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Redirect</span>
                <span class="meta-value">{{ $redirectHost }}</span>
            </div>
        </div>

        @if ($denialReason)
            <div class="alert">{{ $denialReason }}</div>
        @else
            <ul class="permissions">
                <li>Act with your account's workspace permissions.</li>
                <li>Deploy, inspect, and manage static preview sites.</li>
                <li>All actions are logged under your name in the activity log.</li>
            </ul>
        @endif

        <form method="POST" action="{{ route('mcp.oauth.authorize.approve') }}">
            @csrf
            @foreach ($params as $key => $value)
                @if ($value !== null && $value !== '')
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endif
            @endforeach

            @if (! $denialReason)
                <label class="toggle">
                    <input type="checkbox" name="read_only" value="1">
                    <span>
                        <strong>Read-only access</strong>
                        <small>Allow viewing sites and deployments only (blocks deploying or editing).</small>
                    </span>
                </label>
            @endif

            <div class="actions">
                <button type="submit" name="decision" value="deny" class="btn-secondary">Deny</button>
                @if (! $denialReason)
                    <button type="submit" name="decision" value="approve" class="btn-primary">Approve</button>
                @endif
            </div>
        </form>

        <p class="footnote">You can revoke this connection anytime under Administration → AI access.</p>
    </div>
</body>
</html>

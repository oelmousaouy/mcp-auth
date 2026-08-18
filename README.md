# mcp-auth

Token-authenticated HTTP client for calling another Laravel service in the fleet.

The package names no host. It gives you one authenticated client per configured connection,
so the same package serves Velora today and anything else tomorrow.

```php
$response = Http::mcp()->post('/agent/gamma-agent', [
    'question'  => $customerMessage,
    'dealer_id' => $dealerId,
]);

$reply = $response->json('reply');
```

**Integrating a service with an AI coding agent?** Hand it
[docs/AGENT_SETUP.md](docs/AGENT_SETUP.md) — a step-by-step brief with a verification command
after every step.

**New here, reading it yourself?** [docs/INTEGRATION.md](docs/INTEGRATION.md) is the detailed guide: where to put
the call, a full worked example, how to test your own code against the host, queued jobs,
timeouts, and a troubleshooting table.

## Install

```json
"repositories": {
    "mcp-auth": {
        "type": "vcs",
        "url": "https://github.com/oelmousaouy/mcp-auth.git"
    }
}
```

```bash
composer require add/mcp-auth
```

The service provider is auto-discovered — there is nothing to register.

This repository is public, so nothing else is needed — `composer install` works in any
pipeline as it stands.

> **Installing from a private copy instead?** A fork or internal mirror of this package is
> private, and `composer install` then fails in any pipeline without a GitHub token that can
> read it. Set `COMPOSER_AUTH`, or run `composer config --global github-oauth.github.com
> $TOKEN` before installing. Point the `repositories` entry above at that copy's URL. Nothing
> else changes: the package name, macro and config keys stay identical, so switching between
> the public and a private version is a one-line change in composer.json.

## Configure

One host is the common case and needs two keys:

```dotenv
MCP_AUTH_URL=https://your-host.example.com/api/services
MCP_AUTH_TOKEN=vlr_...
```

Ask the host team for your token. On Velora they issue one per calling service:

```bash
php artisan velora:token:issue your-service-name
```

It is shown **once** — the host stores only its SHA-256 and cannot show it to you again.
Lost tokens are reissued, not recovered.

### More than one host

Publish the config and add a connection:

```bash
php artisan vendor:publish --tag=mcp-auth-config
```

```php
'connections' => [
    'default' => ['url' => env('MCP_AUTH_URL'), 'token' => env('MCP_AUTH_TOKEN')],
    'billing' => ['url' => env('BILLING_API_URL'), 'token' => env('BILLING_SERVICE_TOKEN')],
],
```

```php
Http::mcp('billing')->get('/invoices');
```

Each connection may override `timeout`, `connect_timeout`, `retries` and `retry_delay`.

## What the client gives you

`Http::mcp()` returns a normal Laravel `PendingRequest`, already carrying:

| | |
|---|---|
| Base URL | the connection's `url`, so you write `/agent/gamma-agent` |
| `Authorization` | `Bearer <your token>` |
| `Accept` / body | JSON both ways |
| Timeout | 60s, connect 5s — a call that runs a model takes seconds, not milliseconds |

Everything else still works: `->withHeaders()`, `->timeout()`, `->get()`, `->asForm()`.

## Identity versus data

The token identifies **your application**. Business data — `dealer_id`, `company_id`, the
customer's message — belongs in the payload.

On Velora, each agent declares its own parameters, so do not assume `dealer_id`:

```php
Http::mcp()->get('/agent');                 // agents you may call
Http::mcp()->get('/agent/gamma-agent');     // that agent's parameters
```

## Errors

| Situation | What you get |
|---|---|
| Token or URL missing | `ConfigurationException` on first call |
| Unknown connection name | `ConfigurationException` |
| 401 / 403 from the host | `AuthenticationException` |
| 422, 429, 5xx | An ordinary `Response` — inspect `->status()` |

`AuthenticationException` is separate on purpose: a rejected token is never fixed by
retrying. Catch it, alert, and ask for a new one.

```php
use Add\McpAuth\Exceptions\AuthenticationException;

try {
    $reply = Http::mcp()->post('/agent/gamma-agent', $payload)->json('reply');
} catch (AuthenticationException $e) {
    Log::critical('Service token rejected', ['connection' => $e->connection, 'status' => $e->status]);
    // fall back; do not retry
}
```

## Retries

Off by default. A read timeout does **not** mean the request failed — the host may have
answered after your client stopped listening, and retrying work that runs a model bills it
twice.

Enable it only for calls you know are cheap and idempotent:

```dotenv
MCP_AUTH_RETRIES=2
MCP_AUTH_RETRY_DELAY_MS=200
```

Even then only connection failures are retried, never a response the host actually sent.

## Rate limits

Hosts throttle per calling service. A 429 means your application is over its budget, not
that something broke — back off rather than retry immediately.

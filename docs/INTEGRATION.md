# Integration guide

For a Laravel service that needs to call a host through `mcp-auth`. Read the
[README](../README.md) first for install and configuration; this document covers what to do
with the client once it works.

- [Where to put the call](#where-to-put-the-call)
- [A complete worked example](#a-complete-worked-example)
- [Handling every failure](#handling-every-failure)
- [Testing your integration](#testing-your-integration)
- [Calling from a queued job](#calling-from-a-queued-job)
- [Timeouts and what they cost your users](#timeouts-and-what-they-cost-your-users)
- [Talking to more than one host](#talking-to-more-than-one-host)
- [Logging and observability](#logging-and-observability)
- [Troubleshooting](#troubleshooting)

---

## Where to put the call

Not in a controller. Wrap it in a class of your own, for three reasons that all show up
within a week:

1. Your tests can swap that class out, instead of faking HTTP everywhere.
2. The payload shape lives in one place when the host adds a field.
3. Retry, logging and fallback policy stop being copy-pasted.

```
Controller  →  YourHostClient (yours)  →  Http::mcp()  →  the host
```

## A complete worked example

Calling a Velora agent and getting the reply.

**`app/Services/VeloraAgents.php`**

```php
<?php

declare(strict_types=1);

namespace App\Services;

use Add\McpAuth\Exceptions\AuthenticationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class VeloraAgents
{
    /**
     * Ask an agent a question. Returns null when the host could not answer, so callers
     * decide what the customer sees instead of inheriting an exception.
     */
    public function ask(string $slug, string $question, int $dealerId): ?string
    {
        try {
            $response = Http::mcp()->post("/agent/{$slug}", [
                'question' => $question,
                'dealer_id' => $dealerId,
            ]);
        } catch (AuthenticationException $e) {
            // Our token, not the customer's problem. Loud, because no retry will fix it.
            Log::critical('mcp-auth token rejected', [
                'connection' => $e->connection,
                'status' => $e->status,
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('agent call failed', [
                'slug' => $slug,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        return $response->json('reply');
    }
}
```

**`app/Http/Controllers/ChatController.php`**

```php
public function send(Request $request, VeloraAgents $agents): JsonResponse
{
    $data = $request->validate([
        'message' => ['required', 'string', 'max:2000'],
        'dealer_id' => ['required', 'integer'],
    ]);

    $reply = $agents->ask('gamma-agent', $data['message'], $data['dealer_id']);

    if ($reply === null) {
        return response()->json(['message' => 'The assistant is unavailable right now.'], 503);
    }

    return response()->json(['reply' => $reply]);
}
```

### Discovering what an agent expects

Do not hardcode `dealer_id` for every agent — each one declares its own parameters.

```php
$agents = Http::mcp()->get('/agent')->json('agents');
// [{ slug, name, description, url }, ...]

$parameters = Http::mcp()->get('/agent/gamma-agent')->json('parameters');
// [{ key: 'dealer_id', label: 'Dealer', type: 'number', required: false, default: null }, ...]
```

Useful once, when wiring a new agent in. Do not call it on every request — the answer only
changes when someone republishes the agent.

## Handling every failure

| What happened | You get | What to do |
|---|---|---|
| `MCP_AUTH_TOKEN` or URL missing | `ConfigurationException` | Fix `.env`. Fails on first call, not at boot |
| Unknown connection name | `ConfigurationException` | Check `config/mcp-auth.php` |
| Token unknown / revoked / expired | `AuthenticationException` | Ask the host team to reissue. **Never retry** |
| 422 | `Response`, `->status() === 422` | Your payload is wrong; read `->json('message')` |
| 429 | `Response`, `->status() === 429` | You are over your rate limit. Back off |
| 5xx | `Response` | The host is unwell. Degrade, do not hammer |
| Host unreachable | `ConnectionException` | Network. Safe to retry — nothing was received |

Two of these are exceptions and the rest are responses, on purpose: a configuration or
credential problem is yours to fix and should interrupt the flow. A 422 or a 500 is
information about one call and belongs in an `if`.

```php
use Illuminate\Http\Client\ConnectionException;

try {
    $response = Http::mcp()->post('/agent/gamma-agent', $payload);
} catch (AuthenticationException $e) {
    // credentials — alert, do not retry
} catch (ConnectionException $e) {
    // never reached the host — safe to retry
}

if ($response->status() === 429) {
    // over budget; back off
}
```

## Testing your integration

The macro is built on Laravel's HTTP client, so `Http::fake()` works exactly as it does for
any other call. **You do not need a token in your test environment** as long as config is
set — but you do need it non-empty, or the client throws before faking matters.

**`tests/TestCase.php`** — give every test a usable configuration:

```php
protected function setUp(): void
{
    parent::setUp();

    config()->set('mcp-auth.connections.default.url', 'https://host.test/api/services');
    config()->set('mcp-auth.connections.default.token', 'tok_test');
}
```

### Assert what you sent

```php
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

public function test_it_sends_the_dealer_with_the_question(): void
{
    Http::fake(['*' => Http::response(['reply' => 'Voici les SUV', 'ms' => 900])]);

    $reply = app(VeloraAgents::class)->ask('gamma-agent', 'des SUV ?', 42);

    $this->assertSame('Voici les SUV', $reply);

    Http::assertSent(fn (Request $r): bool =>
        $r->url() === 'https://host.test/api/services/agent/gamma-agent'
        && $r->data() === ['question' => 'des SUV ?', 'dealer_id' => 42]
    );
}
```

### Cover the failures, not just the happy path

```php
public function test_a_rejected_token_does_not_reach_the_customer(): void
{
    Http::fake(['*' => Http::response([], 401)]);

    $this->assertNull(app(VeloraAgents::class)->ask('gamma-agent', 'hi', 1));
}

public function test_a_host_error_degrades_instead_of_throwing(): void
{
    Http::fake(['*' => Http::response([], 500)]);

    $this->assertNull(app(VeloraAgents::class)->ask('gamma-agent', 'hi', 1));
}
```

### Never let a test reach the real host

Add this to your base `TestCase`. Without it, one forgotten `Http::fake()` sends a real
request — and on an agent endpoint, that spends real money.

```php
Http::preventStrayRequests();
```

## Calling from a queued job

An agent turn takes seconds. If nothing is waiting on the answer, do not make a web request
wait for it either.

```php
final class AskAgent implements ShouldQueue
{
    public int $tries = 1;          // the host may already have done the work
    public int $timeout = 90;       // above the client's own timeout

    public function __construct(
        private readonly string $question,
        private readonly int $dealerId,
    ) {}

    public function handle(VeloraAgents $agents): void
    {
        $reply = $agents->ask('gamma-agent', $this->question, $this->dealerId);
        // persist it, broadcast it, whatever the customer is waiting on
    }
}
```

`$tries = 1` is deliberate. A retried job re-asks the agent, which runs the model again and
bills it again. If you want retries, make them conditional on a failure you know did not
reach the host.

## Timeouts and what they cost your users

Defaults: 60s read, 5s connect. That is sized for a host that calls a model, not for a
database query.

If you call from a web request, remember your own limits: `max_execution_time`, nginx's
`fastcgi_read_timeout`, and the patience of the person watching a spinner. A 60s client
timeout inside a 30s php-fpm limit means php-fpm wins and you never see the answer.

```dotenv
MCP_AUTH_TIMEOUT=25          # shorter than your own request budget
MCP_AUTH_CONNECT_TIMEOUT=3
```

## Talking to more than one host

```bash
php artisan vendor:publish --tag=mcp-auth-config
```

```php
'connections' => [
    'default' => ['url' => env('MCP_AUTH_URL'), 'token' => env('MCP_AUTH_TOKEN')],
    'billing' => [
        'url' => env('BILLING_API_URL'),
        'token' => env('BILLING_TOKEN'),
        'timeout' => 10,          // per-connection override
    ],
],
```

```php
Http::mcp('billing')->get('/invoices');
```

Each host issues its own token. One rejected token does not affect the others, and
`AuthenticationException::$connection` tells you which one refused.

## Logging and observability

Log the call, never the token. `Http::mcp()` puts it in an `Authorization` header, so
avoid dumping the whole request.

```php
Log::info('agent asked', [
    'slug' => $slug,
    'dealer_id' => $dealerId,
    'status' => $response->status(),
    'ms' => $response->json('ms'),
    'tools' => $response->json('tools_called'),
]);
```

Velora returns `ms` and `tools_called` on agent replies. An empty `tools_called` on a
question that should have searched inventory usually means the agent asked a clarifying
question instead — a prompt issue on the host, not a client one.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `ConfigurationException: No token configured` | `MCP_AUTH_TOKEN` empty, or config cached before it was set | Set it, then `php artisan config:clear` |
| `AuthenticationException` (401) | Token unknown, revoked or expired | Ask the host team to reissue |
| 404 on a path that should exist | Missing the host's prefix in `MCP_AUTH_URL` | It should end in `/api/services` for Velora |
| Double slash in the URL | Leading slash on your path **and** trailing on the base | Harmless — the client trims the base |
| `composer install` fails in CI | Installing from a private fork or mirror | Set `COMPOSER_AUTH` in the pipeline. Not needed for the public repository |
| Works in tests, 401 in production | Different token per environment | Each environment needs its own issued token |
| `Attempted request without a matching fake` | `preventStrayRequests()` with no fake | Add `Http::fake()` to that test |

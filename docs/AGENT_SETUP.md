# Brief: integrate this service with the Velora host

**This file is written for an AI coding agent working inside a consuming Laravel service.**
Follow it top to bottom. Each step has a verification command and an expected result — do
not move to the next step until the current one verifies.

If a step fails, stop and report which step and the exact error. Do not work around a
failure by changing the approach.

---

## 0. Context you need

The team runs a central host called **Velora**. It exposes AI agents over HTTP. Your service
needs to ask those agents questions and use their answers.

Authentication is a **bearer token issued per calling service**. Your service has one token
that identifies it. Business data — which dealer, which company, the customer's message —
travels in the request body, never in the token.

This package (`add/mcp-auth`) wraps that: it gives you `Http::mcp()`, a normal Laravel
`PendingRequest` already carrying the base URL, the token, JSON headers and timeouts.

**What you must NOT do:**

- Do not write your own HTTP client for this. Use `Http::mcp()`.
- Do not commit the token to git. It goes in `.env` only.
- Do not retry a 401 or 403. A rejected token is never fixed by retrying.
- Do not call the host from a test. Faking is covered in step 5.

---

## 1. Install the package

```bash
composer config repositories.mcp-auth vcs https://github.com/oelmousaouy/mcp-auth.git
```

```bash
composer require add/mcp-auth
```

The repository is public, so no credentials are needed. The service provider is
auto-discovered; do not register it manually.

**Verify:**

```bash
php artisan about --only=drivers && composer show add/mcp-auth | head -3
```

Expected: `composer show` prints the package name and a version. If it errors with "not
found", the `repositories` entry did not land in `composer.json` — check it and retry.

---

## 2. Configure the connection

Add to `.env`:

```dotenv
MCP_AUTH_URL=https://velora.addstaging.com/api/services
MCP_AUTH_TOKEN=
```

Add the same two keys to `.env.example`, with `MCP_AUTH_TOKEN=` left empty.

The token value is issued by the Velora team, from their console, and shown **once**. If you
do not have it yet, leave it empty, finish every other step, and report that the token is
outstanding. Everything except step 6 can be completed without it.

**The URL must end in `/api/services`.** That is the host's prefix for inbound service
calls. Without it every request 404s.

**Verify:**

```bash
php artisan config:clear && php artisan tinker --execute="echo config('mcp-auth.connections.default.url');"
```

Expected: the URL you set. If it prints nothing, the package config was not merged — check
that step 1 completed.

---

## 3. Write the client class

Do **not** call `Http::mcp()` from a controller. Create one class that owns the call.

Create `app/Services/VeloraAgents.php`:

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
     * Ask a Velora agent a question.
     *
     * Returns null when the host could not answer, so callers decide what the customer sees
     * instead of inheriting an exception from an HTTP client.
     */
    public function ask(string $slug, string $question, array $context = []): ?string
    {
        try {
            $response = Http::mcp()->post("/agent/{$slug}", [
                'question' => $question,
                ...$context,
            ]);
        } catch (AuthenticationException $e) {
            // Our credentials, not the customer's problem. Critical because no retry fixes it.
            Log::critical('velora token rejected', ['status' => $e->status]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('velora agent call failed', [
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

`$context` is an array because each agent declares its own parameters. Most need
`dealer_id`; do not hardcode that assumption into the signature.

**Verify:**

```bash
php artisan tinker --execute="echo get_class(app(App\Services\VeloraAgents::class));"
```

Expected: `App\Services\VeloraAgents`.

---

## 4. Call it from wherever your service needs it

Inject the class. Handle `null` — that is the "host could not answer" case, and it will
happen.

```php
public function send(Request $request, VeloraAgents $agents): JsonResponse
{
    $data = $request->validate([
        'message' => ['required', 'string', 'max:2000'],
        'dealer_id' => ['required', 'integer'],
    ]);

    $reply = $agents->ask('gamma-agent', $data['message'], ['dealer_id' => $data['dealer_id']]);

    if ($reply === null) {
        return response()->json(['message' => 'The assistant is unavailable right now.'], 503);
    }

    return response()->json(['reply' => $reply]);
}
```

If the answer is not needed within the web request, put the call in a queued job instead,
with `public int $tries = 1`. A retried job re-asks the agent, which runs the model again
and bills it again.

---

## 5. Write the tests

Two things must be true before this ships: your code is covered, and **no test can reach the
real host**.

Add to your base `tests/TestCase.php`, inside `setUp()`:

```php
Http::preventStrayRequests();

config()->set('mcp-auth.connections.default.url', 'https://host.test/api/services');
config()->set('mcp-auth.connections.default.token', 'tok_test');
```

`preventStrayRequests()` is not optional. Without it, one forgotten `Http::fake()` sends a
real request to an endpoint that runs a language model and costs money.

The token must be non-empty even in tests: the client validates configuration before faking
applies, and would throw a `ConfigurationException`.

Create `tests/Feature/VeloraAgentsTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Services\VeloraAgents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class VeloraAgentsTest extends TestCase
{
    public function test_it_sends_the_question_and_the_context(): void
    {
        Http::fake(['*' => Http::response(['reply' => 'Voici les SUV', 'ms' => 900])]);

        $reply = app(VeloraAgents::class)->ask('gamma-agent', 'des SUV ?', ['dealer_id' => 42]);

        $this->assertSame('Voici les SUV', $reply);

        Http::assertSent(fn (Request $r): bool =>
            $r->url() === 'https://host.test/api/services/agent/gamma-agent'
            && $r->data() === ['question' => 'des SUV ?', 'dealer_id' => 42]
        );
    }

    public function test_a_rejected_token_degrades_instead_of_throwing(): void
    {
        Http::fake(['*' => Http::response([], 401)]);

        $this->assertNull(app(VeloraAgents::class)->ask('gamma-agent', 'hi'));
    }

    public function test_a_host_error_degrades_too(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $this->assertNull(app(VeloraAgents::class)->ask('gamma-agent', 'hi'));
    }
}
```

**Verify:**

```bash
php artisan test tests/Feature/VeloraAgentsTest.php
```

Expected: 3 passing tests. Then run the whole suite and confirm nothing else broke:

```bash
php artisan test
```

---

## 6. Verify against the real host

Only once you have the token. Put it in `.env`, then:

```bash
php artisan config:clear
```

```bash
php artisan tinker --execute="print_r(Illuminate\Support\Facades\Http::mcp()->get('/agent')->json());"
```

Expected: a list of agents, each with `slug`, `name`, `description` and `url`.

- **401** → the token is wrong, revoked or expired. Ask the Velora team to reissue. Do not retry.
- **404** → `MCP_AUTH_URL` is missing the `/api/services` suffix.
- **Connection error** → network or wrong host.

Then ask a real question:

```bash
php artisan tinker --execute="echo Illuminate\Support\Facades\Http::mcp()->post('/agent/gamma-agent', ['question' => 'quels SUV avez-vous ?', 'dealer_id' => 1])->json('reply');"
```

Expected: a sentence from the agent. If `tools_called` in the full response is empty on an
inventory question, that is a prompt issue on the host — report it, it is not fixable here.

---

## 7. Discovering an agent's parameters

Each agent declares its own. Do not guess:

```bash
php artisan tinker --execute="print_r(Illuminate\Support\Facades\Http::mcp()->get('/agent/gamma-agent')->json('parameters'));"
```

Returns entries like `{ key: 'dealer_id', type: 'number', required: false }`. Call this once
when wiring a new agent in — not on every request. The answer only changes when someone
republishes the agent on the host.

---

## Failure reference

| Situation | You get | Action |
|---|---|---|
| `MCP_AUTH_TOKEN` empty | `ConfigurationException` on first call | Set it, `php artisan config:clear` |
| Token unknown / revoked / expired | `AuthenticationException` | Ask for a reissue. **Never retry** |
| 422 | `Response` | Your payload is wrong — read `->json('message')` |
| 429 | `Response` | Over your rate limit. Back off, do not hammer |
| 5xx | `Response` | Host is unwell. Degrade |
| Host unreachable | `ConnectionException` | Safe to retry — nothing was received |

Only auth failures are exceptions. Everything else is an ordinary response your code
inspects.

---

## Done when

- [ ] `composer show add/mcp-auth` prints a version
- [ ] `MCP_AUTH_URL` and `MCP_AUTH_TOKEN` exist in `.env`, and the keys exist in `.env.example`
- [ ] `app/Services/VeloraAgents.php` exists and resolves from the container
- [ ] `Http::preventStrayRequests()` is in the base `TestCase`
- [ ] `php artisan test` is green
- [ ] `Http::mcp()->get('/agent')` returns the agent list against the real host
- [ ] No token appears anywhere in `git diff`

Report which boxes are ticked. If the token was not available, say so explicitly rather than
marking the last two as done.

---

Full reference: [README](../README.md) and [INTEGRATION.md](INTEGRATION.md).

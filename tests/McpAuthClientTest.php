<?php

namespace Add\McpAuth\Tests;

use Add\McpAuth\Exceptions\AuthenticationException;
use Add\McpAuth\Exceptions\ConfigurationException;
use Add\McpAuth\McpAuthServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;

final class McpAuthClientTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [McpAuthServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('mcp-auth.connections.default.url', 'https://host.test/api/services');
        config()->set('mcp-auth.connections.default.token', 'tok_test');
        config()->set('mcp-auth.timeout', 60);
        config()->set('mcp-auth.connect_timeout', 5);
        config()->set('mcp-auth.retries', 0);
    }

    public function test_the_macro_is_registered(): void
    {
        $this->assertTrue(Http::hasMacro('mcp'));
    }

    /**
     * The whole point of the package: a caller writes the short path and gets an
     * authenticated, JSON-shaped request without touching a header.
     */
    public function test_it_attaches_the_token_and_the_base_url(): void
    {
        Http::fake(['*' => Http::response(['reply' => 'ok'])]);

        Http::mcp()->post('/agent/gamma-agent', ['question' => 'hi', 'dealer_id' => 1]);

        Http::assertSent(function (Request $request): bool {
            $this->assertSame('https://host.test/api/services/agent/gamma-agent', $request->url());
            $this->assertSame('Bearer tok_test', $request->header('Authorization')[0]);
            $this->assertSame('application/json', $request->header('Accept')[0]);
            $this->assertSame(['question' => 'hi', 'dealer_id' => 1], $request->data());

            return true;
        });
    }

    public function test_a_trailing_slash_on_the_base_url_does_not_double_up(): void
    {
        config()->set('mcp-auth.connections.default.url', 'https://host.test/api/services/');
        Http::fake(['*' => Http::response([])]);

        Http::mcp()->get('/agent');

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://host.test/api/services/agent');
    }

    /**
     * A missing token must be an unmissable message on first use, not a 401 discovered in
     * production three weeks later.
     */
    public function test_a_missing_token_fails_with_a_message_that_says_what_to_do(): void
    {
        config()->set('mcp-auth.connections.default.token', null);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/token:issue/');

        Http::mcp();
    }

    public function test_a_missing_url_is_refused_too(): void
    {
        config()->set('mcp-auth.connections.default.url', '');

        $this->expectException(ConfigurationException::class);

        Http::mcp();
    }

    /**
     * A rejected token is a configuration failure, not a transient one. Typed so a caller
     * does not fold it into generic retry logic against a host that will keep saying no.
     */
    public function test_a_401_becomes_a_typed_authentication_exception(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid or missing service token.'], 401)]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessageMatches('/revoked or expired/');

        Http::mcp()->get('/agent');
    }

    public function test_a_403_is_treated_the_same_way(): void
    {
        Http::fake(['*' => Http::response([], 403)]);

        $this->expectException(AuthenticationException::class);

        Http::mcp()->get('/agent');
    }

    /**
     * Only auth failures are converted. A 422 is the caller's own bad payload and must stay
     * an ordinary response the caller inspects.
     */
    public function test_a_422_is_left_alone(): void
    {
        Http::fake(['*' => Http::response(['message' => 'The question field is required.'], 422)]);

        $response = Http::mcp()->post('/agent/gamma-agent', []);

        $this->assertSame(422, $response->status());
        $this->assertSame('The question field is required.', $response->json('message'));
    }

    public function test_a_500_is_left_alone_as_well(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $this->assertSame(500, Http::mcp()->get('/agent')->status());
    }

    /**
     * Retries default to zero on purpose: a read timeout does not mean the call failed, and
     * re-sending it would run the work — and bill it — a second time.
     */
    public function test_retries_are_off_by_default(): void
    {
        $this->assertSame(0, (int) config('mcp-auth.retries'));
    }

    public function test_a_successful_call_returns_the_decoded_body(): void
    {
        Http::fake(['*' => Http::response(['reply' => 'Voici les SUV', 'ms' => 900])]);

        $response = Http::mcp()->post('/agent/gamma-agent', ['question' => 'suv ?']);

        $this->assertTrue($response->successful());
        $this->assertSame('Voici les SUV', $response->json('reply'));
    }

    /**
     * The reason the package carries no host name: a second peer is a second config entry,
     * not a second package.
     */
    public function test_a_named_connection_uses_its_own_host_and_token(): void
    {
        config()->set('mcp-auth.connections.billing', [
            'url' => 'https://billing.test/api',
            'token' => 'tok_billing',
        ]);

        Http::fake(['*' => Http::response([])]);

        Http::mcp('billing')->get('/invoices');

        Http::assertSent(function (Request $request): bool {
            $this->assertSame('https://billing.test/api/invoices', $request->url());
            $this->assertSame('Bearer tok_billing', $request->header('Authorization')[0]);

            return true;
        });
    }

    public function test_an_unknown_connection_is_refused_by_name(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/"ghost"/');

        Http::mcp('ghost');
    }

    public function test_a_connection_may_override_the_shared_timeout(): void
    {
        config()->set('mcp-auth.timeout', 60);
        config()->set('mcp-auth.connections.quick', [
            'url' => 'https://quick.test',
            'token' => 'tok',
            'timeout' => 3,
        ]);

        Http::fake(['*' => Http::response([])]);

        Http::mcp('quick')->get('/ping');

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://quick.test/ping');
    }
}

<?php

declare(strict_types=1);

namespace Add\McpAuth;

use Add\McpAuth\Exceptions\AuthenticationException;
use Add\McpAuth\Exceptions\ConfigurationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Registers Http::mcp(), a PendingRequest already carrying this application's identity
 * for a configured host.
 *
 * Host-agnostic by design: nothing here names a particular peer. One connection is the
 * common case and needs no argument; a second host is a second entry in the config.
 *
 *     Http::mcp()->post('/agent/gamma-agent', ['question' => $text]);
 *     Http::mcp('billing')->get('/invoices');
 */
final class McpAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Merged rather than required: an application that never publishes the config file
        // still gets working defaults from its .env alone.
        $this->mergeConfigFrom(__DIR__.'/../config/mcp-auth.php', 'mcp-auth');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/mcp-auth.php' => $this->app->configPath('mcp-auth.php'),
        ], 'mcp-auth-config');

        // Guarded so an application defining its own macro, or a second boot in tests, does
        // not fail on a duplicate registration.
        if (! Http::hasMacro('mcp')) {
            Http::macro('mcp', fn (?string $connection = null): PendingRequest => McpAuthServiceProvider::client($connection));
        }
    }

    /**
     * Public so a consumer can build the same client outside the macro — in a job that
     * injects the factory, for instance.
     */
    public static function client(?string $connection = null): PendingRequest
    {
        $name = $connection ?? (string) config('mcp-auth.default', 'default');
        $settings = config('mcp-auth.connections.'.$name);

        if (! is_array($settings)) {
            throw ConfigurationException::unknownConnection($name);
        }

        $url = rtrim(trim((string) ($settings['url'] ?? '')), '/');
        $token = trim((string) ($settings['token'] ?? ''));

        if ($url === '') {
            throw ConfigurationException::missingUrl($name);
        }

        if ($token === '') {
            throw ConfigurationException::missingToken($name);
        }

        $request = Http::baseUrl($url)
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout((int) ($settings['timeout'] ?? config('mcp-auth.timeout', 60)))
            ->connectTimeout((int) ($settings['connect_timeout'] ?? config('mcp-auth.connect_timeout', 5)));

        $retries = (int) ($settings['retries'] ?? config('mcp-auth.retries', 0));

        if ($retries > 0) {
            // Connection failures only. A 4xx will never succeed on a second attempt, and a
            // 5xx may correspond to work the host already did — and already billed.
            $request = $request->retry(
                $retries,
                (int) ($settings['retry_delay'] ?? config('mcp-auth.retry_delay', 200)),
                fn (Throwable $e): bool => $e instanceof ConnectionException,
                throw: false,
            );
        }

        // A rejected token is a configuration problem, not a transient one: surface it as
        // itself instead of letting it look like any other failed response.
        //
        // The callback has to throw rather than return: Response::throw() ignores what the
        // handler gives back and raises its own RequestException regardless.
        return $request->throwIf(
            fn (Response $response): bool => in_array($response->status(), [401, 403], true),
            fn (Response $response) => throw AuthenticationException::fromResponse($response, $name),
        );
    }
}

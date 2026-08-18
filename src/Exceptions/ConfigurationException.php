<?php

declare(strict_types=1);

namespace Add\McpAuth\Exceptions;

use RuntimeException;

/**
 * Thrown the first time Http::mcp() is called without a usable configuration.
 *
 * Deliberately not thrown at boot: an application that has not configured a host yet must
 * still be able to run migrations, queue workers and `composer install`, which all boot the
 * container. Failing on first use turns a silent 401 into an unmissable message, without
 * making this package a prerequisite for unrelated commands.
 */
final class ConfigurationException extends RuntimeException
{
    public static function unknownConnection(string $name): self
    {
        return new self(
            "No mcp-auth connection named \"{$name}\". Add it under "
            .'config/mcp-auth.php → connections, or publish the config with '
            .'`php artisan vendor:publish --tag=mcp-auth-config`.'
        );
    }

    public static function missingToken(string $name): self
    {
        return new self(
            "No token configured for the \"{$name}\" connection. Ask the host team to issue "
            .'one for this application — on Velora that is `php artisan velora:token:issue '
            .'<service>` — and put it in your .env.'
        );
    }

    public static function missingUrl(string $name): self
    {
        return new self(
            "No URL configured for the \"{$name}\" connection, e.g. "
            .'https://your-host.example.com/api/services'
        );
    }
}

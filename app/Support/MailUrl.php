<?php

namespace App\Support;

/**
 * Absolute addresses for emails, always on config('app.url').
 *
 * route() builds on the host of the request in progress. An email is usually sent during a request (an administrator
 * creating an account, someone asking for a reset link), so if that person had opened the site by its IP address, or
 * by an old domain, every link in the email would carry it too. Emails are read days later, on other devices, so they
 * use the one address the site is configured with (https://… in production) instead.
 */
class MailUrl
{
    /** The site's own address, without a trailing slash. */
    public static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** A named route on the configured address. */
    public static function route(string $name, array $parameters = []): string
    {
        return self::base().route($name, $parameters, false);
    }

    /** A file under public/ on the configured address. */
    public static function asset(string $path): string
    {
        return self::base().'/'.ltrim($path, '/');
    }
}

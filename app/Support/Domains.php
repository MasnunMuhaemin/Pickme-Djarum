<?php

namespace App\Support;

/** Mode subdomain (config/domains.php): domain dan awalan alamat tiap peran. */
class Domains
{
    /** Awalan alamat di mode satu domain. */
    public const PREFIX = ['participant' => 'participant', 'partner' => 'mitra', 'admin' => 'admin'];

    public static function enabled(): bool
    {
        return (bool) (config('domains.participant') && config('domains.partner') && config('domains.admin'));
    }

    /** Domain peran, atau null di mode satu domain. */
    public static function host(string $role): ?string
    {
        return self::enabled() ? config("domains.{$role}") : null;
    }

    /** Awalan route: kosong di mode subdomain. */
    public static function prefix(string $role): string
    {
        return self::enabled() ? '' : self::PREFIX[$role];
    }

    /** Awalan untuk frontend: '' di mode subdomain, mis. '/admin' di mode satu domain. */
    public static function base(string $role): string
    {
        return self::enabled() ? '' : '/'.self::PREFIX[$role];
    }

    /** Atribut grup route: domain bila mode subdomain aktif. */
    public static function group(string $role): array
    {
        return array_filter(['domain' => self::host($role)]);
    }
}

<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class Subdomains
{
    public const PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /**
     * Validation rules for a site's subdomain.
     *
     * @return list<mixed>
     */
    public static function rules(?Site $ignore = null): array
    {
        return [
            'required',
            'string',
            'max:63',
            'regex:'.self::PATTERN,
            Rule::notIn(config('easyhost.reserved_subdomains', [])),
            Rule::unique('sites', 'subdomain')->ignore($ignore?->id),
        ];
    }

    /** A free subdomain based on a name: "Acme Landing" -> "acme-landing", "acme-landing-2" … */
    public static function suggest(string $name): string
    {
        $base = Str::of($name)->lower()->slug('-')->limit(55, '')->trim('-')->value() ?: 'site';
        if (in_array($base, config('easyhost.reserved_subdomains', []), true)) {
            $base .= '-site';
        }

        $candidate = $base;
        $n = 2;
        while (Site::withTrashed()->where('subdomain', $candidate)->exists()) {
            $candidate = $base.'-'.$n++;
        }

        return $candidate;
    }
}

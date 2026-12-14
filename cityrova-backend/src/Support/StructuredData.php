<?php

declare(strict_types=1);

namespace Cityrova\Support;

/**
 * Schema.org JSON-LD for search engines and AI agents: who runs CITYROVA (Organization), the site
 * (WebSite) and the Android app (MobileApplication). The site layout prints it in a data block,
 * which the Content-Security-Policy allows because the browser never runs it.
 */
final class StructuredData
{
    /** The home page's graph. */
    public static function home(): array
    {
        $org = absolute_url('/') . '#organization';
        $playUrl = PlayStore::url();
        $support = (string) config('app.support_email');
        $organization = [
            '@type' => 'Organization',
            '@id' => $org,
            'name' => 'CITYROVA',
            'legalName' => (string) config('app.legal_entity'),
            'url' => absolute_url('/'),
            'logo' => absolute_url('/assets/img/brand/logo-on-light.png'),
            'email' => $support,
            'description' => __('site.meta_description'),
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'email' => $support,
                'url' => absolute_url('/contact'),
                'availableLanguage' => ['el', 'en'],
            ], [
                '@type' => 'ContactPoint',
                'contactType' => 'privacy',
                'email' => (string) config('app.privacy_email'),
                'availableLanguage' => ['el', 'en'],
            ]],
            'areaServed' => 'Europe',
            'sameAs' => [$playUrl],
        ];
        if (($address = trim((string) config('app.legal_address'))) !== '') {
            $organization['address'] = $address;
        }
        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $organization,
                [
                    '@type' => 'WebSite',
                    '@id' => absolute_url('/') . '#website',
                    'url' => absolute_url('/'),
                    'name' => 'CITYROVA',
                    'description' => __('site.meta_description'),
                    'inLanguage' => ['el', 'en'],
                    'publisher' => ['@id' => $org],
                ],
                [
                    '@type' => 'MobileApplication',
                    '@id' => absolute_url('/') . '#app',
                    'name' => 'CITYROVA',
                    'description' => __('site.meta_description'),
                    'operatingSystem' => 'Android',
                    'applicationCategory' => 'SocialNetworkingApplication',
                    'url' => $playUrl,
                    'installUrl' => $playUrl,
                    'inLanguage' => ['el', 'en'],
                    'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'EUR'],
                    'publisher' => ['@id' => $org],
                ],
            ],
        ];
    }

    /** A graph as the text of a <script type="application/ld+json"> block (no "</script>" can break out). */
    public static function encode(array $graph): string
    {
        return (string) json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }
}

<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/** Applies Connect options to a portal URL returned by the API. */
final class PortalUrl
{
    /**
     * Options (all optional):
     *  - theme: preset name (string) or ['preset' => 'dark'] or ['custom' => [...]] (base64 JSON themeObject)
     *  - brokers: list<string> broker ids
     *  - kind: 'broker' | 'exchange'
     *  - asset_classes / asset_types (deprecated alias): list<string>, AND-filtered
     *  - capabilities: list<string> functional capabilities
     *  - stage: list<'production'|'beta'|'alpha'>
     *  - email: prefilled sign-in email
     *  - mode: 'light' | 'dark'
     *
     * @param array<string,mixed> $options
     */
    public static function build(string $portalUrl, array $options = []): string
    {
        $parts = parse_url($portalUrl);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException("Invalid portal URL received from API: $portalUrl");
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);

        $theme = $options['theme'] ?? null;
        if (is_string($theme) && $theme !== '') {
            $query['theme'] = $theme;
        } elseif (is_array($theme)) {
            if (!empty($theme['preset'])) {
                $query['theme'] = (string) $theme['preset'];
            } elseif (!empty($theme['custom'])) {
                $query['theme'] = 'custom';
                $query['themeObject'] = base64_encode((string) json_encode($theme['custom'], JSON_UNESCAPED_SLASHES));
            }
        }
        if (!empty($options['brokers'])) {
            $query['brokers'] = base64_encode((string) json_encode(array_values($options['brokers'])));
        }
        if (!empty($options['kind'])) {
            $query['type'] = (string) $options['kind'];
        }
        $classes = self::dedupe($options['asset_classes'] ?? [], $options['asset_types'] ?? []);
        if ($classes !== []) {
            $query['asset_classes'] = implode(',', $classes);
        }
        $caps = self::dedupe($options['capabilities'] ?? []);
        if ($caps !== []) {
            $query['functional_capabilities'] = implode(',', $caps);
        }
        if (!empty($options['stage'])) {
            $query['stage'] = implode(',', $options['stage']);
        }
        if (!empty($options['email'])) {
            $query['email'] = (string) $options['email'];
        }
        if (!empty($options['mode'])) {
            $query['mode'] = (string) $options['mode'];
        }

        $url = $parts['scheme'] . '://';
        if (isset($parts['user'])) {
            $url .= $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
        }
        $url .= $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * @param array<mixed> ...$groups
     * @return list<string>
     */
    private static function dedupe(array ...$groups): array
    {
        $seen = [];
        foreach ($groups as $group) {
            foreach ($group as $value) {
                $value = is_string($value) ? trim($value) : '';
                if ($value !== '') {
                    $seen[$value] = true;
                }
            }
        }
        return array_keys($seen);
    }
}

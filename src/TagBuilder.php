<?php

declare(strict_types=1);

namespace ciphera\pulseanalytics;

/**
 * Builds the Pulse Analytics tag.
 *
 * Pure logic: no Craft services, no Yii container, no plugin settings object —
 * everything comes in as arguments and a [$url, $options] pair comes out, ready
 * for craft\web\View::registerJsFile(). That is deliberate, so the part that
 * decides what the tag says is unit-testable without a Craft bootstrap, and so
 * it can be read side by side with the same decisions in the Drupal, Joomla,
 * TYPO3, Astro, Framer and Docusaurus integrations.
 *
 * The URLs and the domain grammar are copied from those integrations rather than re-derived.
 * Pulse install surfaces disagreeing about what the tag looks like is a drift
 * bug waiting to happen.
 */
final class TagBuilder
{
    /**
     * The Pulse tracker.
     */
    public const SCRIPT_URL = 'https://js.ciphera.net/script.js';

    /**
     * A registrable hostname.
     *
     * Labels of letters, digits and hyphens, at least one dot, a letter-only
     * TLD. Deliberately strict — the value lands inside an HTML attribute that
     * Craft's own Html helper will escape, so this is the second of two guards
     * rather than the only one; it is kept anyway because a domain that cannot
     * be a hostname is a typo, and a typo is an install that reports nothing
     * and looks fine.
     */
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z]{2,63}$/';

    /**
     * The host of a self-hosted Pulse server: dot-separated labels of letters,
     * digits and hyphens.
     *
     * Looser than DOMAIN_PATTERN on purpose: a server may sit on an internal
     * name or an IPv4 address, and it does not have to be a site registered in
     * Pulse. It still cannot carry a quote, a space, a bracket or a slash.
     */
    private const SERVER_HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/';

    private function __construct()
    {
        // Static-only. No instance ever carries state.
    }

    /**
     * Lower-cases a domain and strips a scheme, path, port and trailing dot.
     *
     * Keeps "www." — the Pulse site may be registered either way and the site
     * owner can edit it.
     */
    public static function normalizeDomain(string $input): string
    {
        $value = mb_strtolower(trim($input));
        $value = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value) ?? $value;
        $value = preg_replace('#[/?\#].*$#', '', $value) ?? $value;
        $value = preg_replace('/:.*$/', '', $value) ?? $value;

        return rtrim($value, '.');
    }

    /**
     * Whether a normalised domain is a registrable hostname.
     */
    public static function isValidDomain(string $domain): bool
    {
        return $domain !== '' && preg_match(self::DOMAIN_PATTERN, $domain) === 1;
    }

    /**
     * Strips trailing slashes from a bare origin.
     */
    public static function normalizeApiOrigin(string $input): string
    {
        return rtrim(trim($input), '/');
    }

    /**
     * Whether a normalised API origin is a bare http(s) origin.
     */
    public static function isValidApiOrigin(string $origin): bool
    {
        return $origin === '' || preg_match('#^https?://#', $origin) === 1;
    }

    /**
     * Normalises the address of a self-hosted Pulse server (Community Edition).
     *
     * Accepts an https origin only: the scheme, a host and an optional port.
     * One trailing slash is dropped, and the scheme and host are lower-cased,
     * since both are case-insensitive. Anything else (http, a user name, a
     * path, a query, a fragment, a port outside 1 to 65535) is refused.
     *
     * @return string|null '' when the setting is empty (Pulse Cloud), the
     *   origin when it is valid, null when it is not.
     */
    public static function normalizeServer(string $input): ?string
    {
        $value = trim($input);
        if ($value === '') {
            return '';
        }

        if (str_ends_with($value, '/')) {
            $value = substr($value, 0, -1);
        }

        if (preg_match('#^https://([^/?\#@:\s]+)(?::([0-9]{1,5}))?$#i', $value, $matches) !== 1) {
            return null;
        }

        $host = strtolower($matches[1]);
        if (strlen($host) > 253 || preg_match(self::SERVER_HOST_PATTERN, $host) !== 1) {
            return null;
        }

        $origin = 'https://' . $host;
        if (isset($matches[2]) && $matches[2] !== '') {
            $port = (int) $matches[2];
            if ($port < 1 || $port > 65535) {
                return null;
            }
            $origin .= ':' . $port;
        }

        return $origin;
    }

    /**
     * Builds the [$url, $options] pair for the core tracker tag.
     *
     * @param string $domain The domain this site is registered under in
     *   Pulse, or '' to let the tracker auto-detect the browser's hostname.
     *   An invalid non-empty domain is dropped rather than injected, and the
     *   tag falls back to auto-detection — the same working install, one
     *   attribute short.
     * @param string $api A custom API origin, or '' for the default. Not used
     *   when a self-hosted server is set, because that server receives the
     *   events.
     * @param string $server The address of a self-hosted Pulse server, or ''
     *   for Pulse Cloud. When set, the tag loads <server>/script.js and
     *   carries data-api="<server>".
     *
     * @return array{0: string, 1: array<string, bool|string>}|null The URL and
     *   the HTML attribute options, in the shape
     *   craft\web\View::registerJsFile() and yii\helpers\Html::jsFile()
     *   expect, or null when $server is not a valid https origin. Falling back
     *   to Pulse Cloud in that case would send the visits somewhere the site
     *   owner did not choose, so no tag is built instead. The settings screen
     *   refuses such a value; only config/pulse-analytics.php can carry one.
     *   'defer' is a PHP bool on purpose: Html::renderTagAttributes() renders
     *   a bare attribute name for a true boolean value and omits the attribute
     *   entirely for false — it never writes `defer="1"`.
     */
    public static function trackerTag(string $domain, string $api = '', string $server = ''): ?array
    {
        $server = self::normalizeServer($server);
        if ($server === null) {
            return null;
        }

        $options = ['defer' => true];

        $domain = self::normalizeDomain($domain);
        if (self::isValidDomain($domain)) {
            $options['data-domain'] = $domain;
        }

        if ($server !== '') {
            $options['data-api'] = $server;

            return [$server . '/script.js', $options];
        }

        $api = self::normalizeApiOrigin($api);
        if ($api !== '' && self::isValidApiOrigin($api)) {
            $options['data-api'] = $api;
        }

        return [self::SCRIPT_URL, $options];
    }
}

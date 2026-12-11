<?php

declare(strict_types=1);

namespace ciphera\pulseanalytics\models;

use Craft;
use craft\base\Model;
use ciphera\pulseanalytics\TagBuilder;

/**
 * Pulse Analytics settings.
 *
 * Three fields: a domain (empty means auto-detect), a custom API origin and a
 * self-hosted server (empty means Pulse Cloud).
 * Scroll depth, outbound links, file downloads and interactions are decided by
 * the site's settings in Pulse, so nothing here switches them. There is no "also track administration pages" toggle here — unlike
 * those platforms, Craft's control panel is a wholly separate application
 * from the front end, and the plugin never attaches the tag there at all
 * (see Plugin::attachTrackerTag()), so there is nothing for a toggle to turn
 * on.
 *
 * Craft merges this model's attributes with `config/pulse-analytics.php` at
 * read time (per-environment overrides), so a value set in version control
 * always wins over whatever is saved in the control panel — standard Craft
 * plugin-settings behaviour, not something this class implements itself.
 */
class Settings extends Model
{
    /**
     * The domain this site is registered under in Pulse, or '' to auto-detect.
     */
    public string $domain = '';

    /**
     * A custom API origin (a bare origin, not a full URL), or '' for the
     * default.
     */
    public string $apiOrigin = '';

    /**
     * The address of a self-hosted Pulse server (Community Edition), an https
     * origin, or '' for Pulse Cloud.
     */
    public string $server = '';

    protected function defineRules(): array
    {
        return [
            [['domain', 'apiOrigin', 'server'], 'trim'],
            [['domain'], 'filter', 'filter' => [TagBuilder::class, 'normalizeDomain'], 'skipOnEmpty' => true],
            [['apiOrigin'], 'filter', 'filter' => [TagBuilder::class, 'normalizeApiOrigin'], 'skipOnEmpty' => true],
            // A valid address is stored as a clean origin. Anything else stays
            // as typed, so validateServerAttribute() can refuse it.
            [['server'], 'filter', 'filter' => static fn(string $value): string => TagBuilder::normalizeServer($value) ?? $value, 'skipOnEmpty' => true],
            [['domain'], 'validateDomainAttribute'],
            [['apiOrigin'], 'validateApiOriginAttribute'],
            [['server'], 'validateServerAttribute'],
        ];
    }

    /**
     * A mistyped domain is the one failure worth being noisy about: the tag
     * still loads, the site still works, and the dashboard stays empty
     * forever with nothing to see. So it is rejected here, at save time,
     * rather than quietly stored and silently dropped when the tag is built.
     */
    public function validateDomainAttribute(string $attribute): void
    {
        $value = (string) $this->$attribute;
        if ($value === '') {
            return;
        }

        if (!TagBuilder::isValidDomain($value)) {
            $this->addError($attribute, Craft::t(
                'pulse-analytics',
                '{value} is not a valid domain. Enter the hostname this site is registered under in Pulse, for example example.com.',
                ['value' => $value]
            ));
        }
    }

    /**
     * A server address that cannot be used would leave the site without a tag
     * (TagBuilder::trackerTag() refuses to fall back to Pulse Cloud), so it is
     * rejected here, where the site owner can still fix it.
     */
    public function validateServerAttribute(string $attribute): void
    {
        if (TagBuilder::normalizeServer((string) $this->$attribute) !== null) {
            return;
        }

        $this->addError($attribute, Craft::t(
            'pulse-analytics',
            'Enter an https address such as https://analytics.example.com. Only a port may follow the host name.'
        ));
    }

    public function validateApiOriginAttribute(string $attribute): void
    {
        $value = (string) $this->$attribute;
        if ($value === '' || TagBuilder::isValidApiOrigin($value)) {
            return;
        }

        $this->addError($attribute, Craft::t(
            'pulse-analytics',
            'The API origin must start with http:// or https://.'
        ));
    }
}

<?php

declare(strict_types=1);

namespace ciphera\pulseanalytics\tests;

use ciphera\pulseanalytics\TagBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Tests the tag builder.
 *
 * TagBuilder touches no Craft or Yii service, so these assertions run without
 * a Craft bootstrap — no database, no config, no application. What they
 * cannot prove is what craft\web\View::registerJsFile() and
 * yii\helpers\Html::jsFile() turn the returned [$url, $options] pair into once
 * Craft actually renders a page: whether 'defer' => true comes out as a bare
 * `defer`, and in what attribute ORDER. That is scripts/verify.sh's job,
 * against a real install, and it is the check that actually matters.
 *
 * (Measured directly against the installed yii2 vendor code while writing
 * this plugin, not assumed: yii\helpers\BaseHtml::renderTagAttributes()
 * reorders by a fixed $attributeOrder list that includes 'src' but not
 * 'defer' or any 'data-*' key, and Html::jsFile() sets 'src' on $options
 * AFTER this class returns it — so the shipped tag reads
 * `src="..." defer data-domain="..." data-api="..."`, not
 * `defer data-domain="..." src="..."`. Attribute order carries no meaning in
 * HTML; see README.md.)
 */
final class TagBuilderTest extends TestCase
{
    public function testNormalizeDomainStripsEverythingButTheHost(): void
    {
        self::assertSame('example.com', TagBuilder::normalizeDomain('https://example.com/docs?a=1#b'));
        self::assertSame('example.com', TagBuilder::normalizeDomain('http://example.com:8080'));
        self::assertSame('example.com', TagBuilder::normalizeDomain('  ExAmPle.COM  '));
        self::assertSame('www.example.com', TagBuilder::normalizeDomain('www.example.com.'));
    }

    public function testIsValidDomainAcceptsRegistrableHostnames(): void
    {
        self::assertTrue(TagBuilder::isValidDomain('example.com'));
        self::assertTrue(TagBuilder::isValidDomain('docs.example.co.uk'));
        self::assertTrue(TagBuilder::isValidDomain('my-site.dev'));
    }

    public function testIsValidDomainRejectsEverythingElse(): void
    {
        // A bare label, so "localhost" can never be registered as a site.
        self::assertFalse(TagBuilder::isValidDomain('localhost'));
        self::assertFalse(TagBuilder::isValidDomain('-bad.com'));
        self::assertFalse(TagBuilder::isValidDomain('example.123'));
        self::assertFalse(TagBuilder::isValidDomain(''));
        // Anything that could break out of an HTML attribute.
        self::assertFalse(TagBuilder::isValidDomain('example.com" onload="x'));
        self::assertFalse(TagBuilder::isValidDomain('example.com x'));
        self::assertFalse(TagBuilder::isValidDomain('example.com>'));
    }

    public function testTrackerTagCarriesTheDomain(): void
    {
        [$url, $options] = TagBuilder::trackerTag('example.com');

        self::assertSame(TagBuilder::SCRIPT_URL, $url);
        self::assertSame(['defer' => true, 'data-domain' => 'example.com'], $options);
    }

    public function testDeferIsBooleanTrueNotTheString(): void
    {
        [, $options] = TagBuilder::trackerTag('example.com');

        self::assertTrue($options['defer']);
        self::assertNotSame('defer', $options['defer']);
        self::assertIsBool($options['defer']);
    }

    public function testNormalisesTheDomainOnTheWayIn(): void
    {
        [, $options] = TagBuilder::trackerTag('HTTPS://Example.COM/some/path');

        self::assertSame('example.com', $options['data-domain']);
    }

    public function testOmitsDataDomainWhenThereIsNoneToUse(): void
    {
        foreach (['', '   '] as $empty) {
            [, $options] = TagBuilder::trackerTag($empty);
            self::assertArrayNotHasKey('data-domain', $options);
        }
    }

    /**
     * A domain that survived whatever set it (an imported project config, a
     * hand-edited config/pulse-analytics.php) must never reach the attribute.
     * Dropping it leaves a working install that auto-detects, which is
     * strictly better than injecting rubbish.
     */
    public function testDropsInvalidDomainRatherThanInjectingIt(): void
    {
        [$url, $options] = TagBuilder::trackerTag('bad" onload="alert(1)');

        self::assertArrayNotHasKey('data-domain', $options);
        self::assertSame(TagBuilder::SCRIPT_URL, $url);
    }

    public function testCarriesCustomApiOriginWithTrailingSlashesStripped(): void
    {
        [, $options] = TagBuilder::trackerTag('example.com', 'https://proxy.example.com//');

        self::assertSame('https://proxy.example.com', $options['data-api']);
    }

    public function testOmitsDataApiByDefault(): void
    {
        [, $options] = TagBuilder::trackerTag('example.com');

        self::assertArrayNotHasKey('data-api', $options);
    }

    public function testDropsAnApiOriginWithNoScheme(): void
    {
        [, $options] = TagBuilder::trackerTag('example.com', 'proxy.example.com');

        self::assertArrayNotHasKey('data-api', $options);
    }

    public function testThereIsNoCompanionTagAndNoDataFlagIsEmitted(): void
    {
        self::assertFalse(method_exists(TagBuilder::class, 'companionTag'));
        self::assertFalse(defined(TagBuilder::class . '::COMPANION_URL'));

        [, $options] = TagBuilder::trackerTag('example.com', 'https://proxy.example.com');
        foreach (array_keys($options) as $key) {
            self::assertDoesNotMatchRegularExpression('/^data-(no|ignore)-/', (string) $key);
        }
        self::assertSame('https://proxy.example.com', $options['data-api']);
    }

    public function testPointsAtJsCipheraNetAndNowhereElse(): void
    {
        self::assertSame('https://js.ciphera.net/script.js', TagBuilder::SCRIPT_URL);
    }

    public function testNormalizeApiOriginStripsTrailingSlashesOnly(): void
    {
        self::assertSame('https://example.com', TagBuilder::normalizeApiOrigin('  https://example.com///  '));
        self::assertSame('', TagBuilder::normalizeApiOrigin('   '));
    }

    public function testNormalizeServerAcceptsAnHttpsOrigin(): void
    {
        self::assertSame('https://analytics.example.com', TagBuilder::normalizeServer('https://analytics.example.com'));
        self::assertSame('https://analytics.example.com', TagBuilder::normalizeServer('https://analytics.example.com/'));
        self::assertSame('https://analytics.example.com:8443', TagBuilder::normalizeServer('  HTTPS://Analytics.Example.COM:8443/  '));
        self::assertSame('https://192.168.1.10', TagBuilder::normalizeServer('https://192.168.1.10'));
        self::assertSame('https://localhost:8443', TagBuilder::normalizeServer('https://localhost:8443'));
    }

    public function testNormalizeServerTreatsEmptyAsPulseCloud(): void
    {
        self::assertSame('', TagBuilder::normalizeServer(''));
        self::assertSame('', TagBuilder::normalizeServer('   '));
    }

    public function testNormalizeServerRefusesAnythingButAnHttpsOrigin(): void
    {
        $refused = [
            'http://analytics.example.com',
            'analytics.example.com',
            'ftp://analytics.example.com',
            'https://',
            'https://analytics.example.com/pulse',
            'https://analytics.example.com//',
            'https://analytics.example.com/?a=1',
            'https://analytics.example.com?a=1',
            'https://analytics.example.com#top',
            'https://user@analytics.example.com',
            'https://analytics.example.com:',
            'https://analytics.example.com:0',
            'https://analytics.example.com:65536',
            'https://-bad.example.com',
            'https://analytics..example.com',
            'https://[::1]',
            'https://analytics.example.com" onload="x',
            'https://analytics example.com',
        ];
        foreach ($refused as $value) {
            self::assertNull(TagBuilder::normalizeServer($value), $value);
        }
    }

    public function testAnEmptyServerLeavesTheTagAsItWas(): void
    {
        self::assertSame(TagBuilder::trackerTag('example.com'), TagBuilder::trackerTag('example.com', '', ''));
        self::assertSame(TagBuilder::trackerTag(''), TagBuilder::trackerTag('', '', '   '));
        self::assertSame(
            TagBuilder::trackerTag('example.com', 'https://proxy.example.com'),
            TagBuilder::trackerTag('example.com', 'https://proxy.example.com', '')
        );
    }

    public function testSelfHostedServerServesTheScriptAndReceivesTheEvents(): void
    {
        [$url, $options] = TagBuilder::trackerTag('example.com', '', 'https://analytics.example.com/');

        self::assertSame('https://analytics.example.com/script.js', $url);
        self::assertSame(
            ['defer' => true, 'data-domain' => 'example.com', 'data-api' => 'https://analytics.example.com'],
            $options
        );
    }

    public function testServerTakesPrecedenceOverCustomApiOrigin(): void
    {
        [$url, $options] = TagBuilder::trackerTag('example.com', 'https://proxy.example.com', 'https://analytics.example.com');

        self::assertSame('https://analytics.example.com/script.js', $url);
        self::assertSame('https://analytics.example.com', $options['data-api']);
    }

    /**
     * Only config/pulse-analytics.php can hold such a value, because the
     * settings screen refuses it. Sending the visits to Pulse Cloud instead
     * would send them somewhere the site owner did not choose.
     */
    public function testAnInvalidServerBuildsNoTag(): void
    {
        self::assertNull(TagBuilder::trackerTag('example.com', '', 'http://analytics.example.com'));
        self::assertNull(TagBuilder::trackerTag('example.com', '', 'https://analytics.example.com/pulse'));
    }

    public function testIsValidApiOriginAcceptsEmptyAndHttpSchemes(): void
    {
        self::assertTrue(TagBuilder::isValidApiOrigin(''));
        self::assertTrue(TagBuilder::isValidApiOrigin('https://example.com'));
        self::assertTrue(TagBuilder::isValidApiOrigin('http://example.com'));
        self::assertFalse(TagBuilder::isValidApiOrigin('ftp://example.com'));
        self::assertFalse(TagBuilder::isValidApiOrigin('example.com'));
    }
}

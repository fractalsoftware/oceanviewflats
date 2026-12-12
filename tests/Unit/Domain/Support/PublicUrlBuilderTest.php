<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Domain\Support;

use OceanViewFlats\Domain\Support\PublicUrlBuilder;
use PHPUnit\Framework\TestCase;

final class PublicUrlBuilderTest extends TestCase
{
    private PublicUrlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new PublicUrlBuilder();
    }

    public function testDefaultConstructorUsesCanonicalWwwDomain(): void
    {
        $this->assertSame('https://www.oceanviewflats.com/registry/', $this->builder->buildRegistryUrl('en'));
        $this->assertSame('https://www.oceanviewflats.com/guide/', $this->builder->buildGuideUrl('en'));
    }

    public function testBuildRegistryUrlEnglishUsesTrailingSlash(): void
    {
        $url = $this->builder->buildRegistryUrl('en', [
            'property' => '1606',
            'check_in' => '2026-10-10',
            'check_out' => '2026-10-15',
            'code' => 'res-101',
        ]);

        $this->assertSame(
            'https://www.oceanviewflats.com/registry/?property=1606&check_in=2026-10-10&check_out=2026-10-15&code=res-101',
            $url
        );
        $this->assertStringNotContainsString('/index.html', $url);
    }

    public function testBuildRegistryUrlSpanishUsesEsHtml(): void
    {
        $url = $this->builder->buildRegistryUrl('es', [
            'property' => '1707',
            'check_in' => '2026-11-01',
            'check_out' => '2026-11-05',
            'code' => 'res-202',
        ]);

        $this->assertSame(
            'https://www.oceanviewflats.com/registry/es.html?property=1707&check_in=2026-11-01&check_out=2026-11-05&code=res-202',
            $url
        );
    }

    public function testBuildRegistryUrlStripsLangQueryParameter(): void
    {
        $url = $this->builder->buildRegistryUrl('es', [
            'lang' => 'es',
            'code' => 'res-202',
        ]);

        $this->assertSame('https://www.oceanviewflats.com/registry/es.html?code=res-202', $url);
        $this->assertStringNotContainsString('lang=', $url);
    }

    public function testBuildRegistryUrlWithoutParams(): void
    {
        $url = $this->builder->buildRegistryUrl('en');
        $this->assertSame('https://www.oceanviewflats.com/registry/', $url);
        $this->assertStringNotContainsString('/index.html', $url);

        $urlEmpty = $this->builder->buildRegistryUrl('');
        $this->assertSame('https://www.oceanviewflats.com/registry/', $urlEmpty);
    }

    public function testBuildRegistryUrlSupportsOtherLanguages(): void
    {
        foreach (['es', 'fr', 'it', 'de', 'ja'] as $lang) {
            $url = $this->builder->buildRegistryUrl($lang, ['code' => "res-{$lang}"]);
            $this->assertSame("https://www.oceanviewflats.com/registry/{$lang}.html?code=res-{$lang}", $url);
        }
    }

    public function testBuildGuideUrlEnglishUsesTrailingSlash(): void
    {
        $url = $this->builder->buildGuideUrl('en', 'res-101');
        $this->assertSame('https://www.oceanviewflats.com/guide/?code=res-101', $url);
        $this->assertStringNotContainsString('/index.html', $url);
    }

    public function testBuildGuideUrlSpanishUsesEsHtml(): void
    {
        $url = $this->builder->buildGuideUrl('es', 'res-202');
        $this->assertSame('https://www.oceanviewflats.com/guide/es.html?code=res-202', $url);
    }

    public function testBuildGuideUrlSupportsAllNonEnglishLanguages(): void
    {
        foreach (['es', 'fr', 'it', 'de', 'ja'] as $lang) {
            $url = $this->builder->buildGuideUrl($lang, "res-{$lang}");
            $this->assertSame("https://www.oceanviewflats.com/guide/{$lang}.html?code=res-{$lang}", $url);
        }
    }

    public function testBuildGuideUrlWithoutCode(): void
    {
        $urlEn = $this->builder->buildGuideUrl('en');
        $this->assertSame('https://www.oceanviewflats.com/guide/', $urlEn);
        $this->assertStringNotContainsString('/index.html', $urlEn);

        $urlEs = $this->builder->buildGuideUrl('es');
        $this->assertSame('https://www.oceanviewflats.com/guide/es.html', $urlEs);
    }

    public function testCustomBaseUrlTrailingSlashNormalized(): void
    {
        $custom = new PublicUrlBuilder('http://localhost:8080/');
        $url = $custom->buildGuideUrl('es', 'test-code');
        $this->assertSame('http://localhost:8080/guide/es.html?code=test-code', $url);
    }

    public function testDefaultPublicSiteUrlConstantMatchesCanonicalWwwDomain(): void
    {
        $this->assertSame('https://www.oceanviewflats.com', PublicUrlBuilder::DEFAULT_PUBLIC_SITE_URL);
    }

    public function testRelativeGuideUrlBuildsCanonicalPathsForAllSupportedLocales(): void
    {
        $this->assertSame('guide/?code=res-101', PublicUrlBuilder::relativeGuideUrl('res-101', 'en'));
        $this->assertSame('guide/?code=res-101', PublicUrlBuilder::relativeGuideUrl('res-101'));
        $this->assertSame('guide/?code=res-101', PublicUrlBuilder::relativeGuideUrl('res-101', ''));
        $this->assertSame('guide/?code=res-101', PublicUrlBuilder::relativeGuideUrl('res-101', 'pt'));

        foreach (['es', 'fr', 'it', 'de', 'ja'] as $lang) {
            $url = PublicUrlBuilder::relativeGuideUrl("res-{$lang}", $lang);
            $this->assertSame("guide/{$lang}.html?code=res-{$lang}", $url);
        }

        $this->assertSame('guide/?code=res%20with%20spaces', PublicUrlBuilder::relativeGuideUrl(' res with spaces ', 'EN'));
        $this->assertSame('guide/', PublicUrlBuilder::relativeGuideUrl('', 'en'));
        $this->assertSame('guide/es.html', PublicUrlBuilder::relativeGuideUrl('', 'es'));
    }
}

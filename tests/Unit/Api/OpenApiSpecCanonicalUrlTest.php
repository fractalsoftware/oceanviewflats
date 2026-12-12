<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;

final class OpenApiSpecCanonicalUrlTest extends TestCase
{
    public function testGeneratedOpenApiJsonUsesCanonicalWwwUrls(): void
    {
        $jsonPath = dirname(__DIR__, 3) . '/public/api/openapi.json';
        $this->assertFileExists($jsonPath);

        $raw = (string) file_get_contents($jsonPath);
        $this->assertStringNotContainsString('https://oceanviewflats.com', $raw);

        $spec = json_decode($raw, true);
        $this->assertIsArray($spec);
        $this->assertSame('https://www.oceanviewflats.com', $spec['info']['contact']['url'] ?? null);
        $this->assertSame('https://www.oceanviewflats.com', $spec['info']['license']['url'] ?? null);

        $serverUrls = array_column($spec['servers'] ?? [], 'url');
        $this->assertContains('https://www.oceanviewflats.com/api', $serverUrls);
        $this->assertNotContains('https://oceanviewflats.com/api', $serverUrls);
    }

    public function testGeneratedOpenApiYamlUsesCanonicalWwwUrls(): void
    {
        $yamlPath = dirname(__DIR__, 3) . '/public/api/openapi.yaml';
        $this->assertFileExists($yamlPath);

        $raw = (string) file_get_contents($yamlPath);
        $this->assertStringNotContainsString('https://oceanviewflats.com', $raw);
        $this->assertStringContainsString("url: 'https://www.oceanviewflats.com'", $raw);
        $this->assertStringContainsString("url: 'https://www.oceanviewflats.com/api'", $raw);
    }
}

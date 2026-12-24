<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/public/api/utils.php';

final class ScalarParamHelperTest extends TestCase
{
    public function testReturnsDefaultWhenKeyIsMissingOrNull(): void
    {
        $this->assertSame('', ovf_get_scalar_param([], 'property_id'));
        $this->assertSame('fallback', ovf_get_scalar_param([], 'property_id', 'fallback'));
        $this->assertSame('fallback', ovf_get_scalar_param(['property_id' => null], 'property_id', 'fallback'));
    }

    public function testExtractsValidStringIntAndFloatScalars(): void
    {
        $this->assertSame('1606', ovf_get_scalar_param(['property_id' => '1606'], 'property_id'));
        $this->assertSame('1606', ovf_get_scalar_param(['property_id' => 1606], 'property_id'));
        $this->assertSame('123.45', ovf_get_scalar_param(['amount' => 123.45], 'amount'));
        $this->assertSame('', ovf_get_scalar_param(['property_id' => ''], 'property_id', 'fallback'));
    }

    public function testResolvesOrderedAliasKeysAndFallsThroughNull(): void
    {
        $this->assertSame(
            '1606',
            ovf_get_scalar_param(['property_id' => '1606', 'property' => '1707'], ['property_id', 'property'])
        );
        $this->assertSame(
            '1707',
            ovf_get_scalar_param(['property_id' => null, 'property' => '1707'], ['property_id', 'property'])
        );
        $this->assertSame(
            '1707',
            ovf_get_scalar_param(['property' => '1707'], ['property_id', 'property'])
        );
    }

    public function testReturnsNullForArrayBooleanAndObjectValues(): void
    {
        $this->assertNull(ovf_get_scalar_param(['property_id' => ['1606']], 'property_id'));
        $this->assertNull(ovf_get_scalar_param(['property_id' => []], 'property_id'));
        $this->assertNull(ovf_get_scalar_param(['property_id' => true], 'property_id'));
        $this->assertNull(ovf_get_scalar_param(['property_id' => false], 'property_id'));
        $this->assertNull(ovf_get_scalar_param(['property_id' => new \stdClass()], 'property_id'));
    }

    public function testRejectsAliasBypassWhenLaterAliasIsNonScalar(): void
    {
        $this->assertNull(
            ovf_get_scalar_param(
                ['property_id' => '1606', 'property' => ['1707']],
                ['property_id', 'property']
            )
        );
    }
}

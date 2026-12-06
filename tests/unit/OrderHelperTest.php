<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * TODO-BL24: parse_no_order() must only accept numbers that format_no_order() can
 * actually produce. Before the fix "A10000" and "B0001" both resolved to internal
 * number 110000 (two different display formats mapped to the same order), "A0000"
 * mapped onto the plain legacy number 100000, and very long input overflowed
 * (TypeError / silently clamped).
 *
 * Pure functions; no database.
 *
 * @internal
 */
final class OrderHelperTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        helper('order');
    }

    /**
     * @return array<string, array{0:int}>
     */
    public static function roundTripProvider(): array
    {
        return [
            'legacy plain 1'        => [1],
            'legacy plain 99999'    => [99999],
            'ambang itself'         => [100000],
            'first lettered'        => [100001],
            'inside block A'        => [100018],
            'last of block A'       => [109999],
            'first of block B'      => [110000], // B0000
            'second of block B'     => [110001], // B0001
            'last of block B'       => [119999], // B9999
            'first of block C'      => [120000], // C0000
            'last of block Z'       => [100000 + 10000 * 25 + 9999],  // Z9999
            'first of block AA'     => [100000 + 10000 * 26],         // AA0000
            'last of block ZZ'      => [100000 + 10000 * 701 + 9999], // ZZ9999
            'first of block AAA'    => [100000 + 10000 * 702],        // AAA0000
        ];
    }

    /**
     * @dataProvider roundTripProvider
     */
    public function testFormatThenParseReturnsTheSameNumber(int $noOrder): void
    {
        $this->assertSame($noOrder, parse_no_order(format_no_order($noOrder)));
    }

    public function testBoundaryOfBlockParsesToDifferentNumbers(): void
    {
        $this->assertSame(109999, parse_no_order('A9999'));
        $this->assertSame(110000, parse_no_order('B0000'));
        $this->assertSame(110001, parse_no_order('B0001'));
        $this->assertSame(119999, parse_no_order('B9999'));
        $this->assertSame(120000, parse_no_order('C0000'));
    }

    public function testShortFormWithoutLeadingZerosIsStillAccepted(): void
    {
        $this->assertSame(100001, parse_no_order('A1'));
        $this->assertSame(parse_no_order('A0001'), parse_no_order('A1'));
        $this->assertSame(110001, parse_no_order('B1'));
    }

    public function testCaseAndSurroundingSpacesAreTolerated(): void
    {
        $this->assertSame(100018, parse_no_order(' a0018 '));
        $this->assertSame(100001, parse_no_order('a0001'));
    }

    public function testPlainLegacyNumbersAreReturnedAsIs(): void
    {
        $this->assertSame(123, parse_no_order('123'));
        $this->assertSame(123, parse_no_order('000123'));
        $this->assertSame(100000, parse_no_order('100000'));
    }

    public function testNewBlockRuleFormatAndParse(): void
    {
        $this->assertSame('B0106', format_no_order(110106));
        $this->assertSame(110106, parse_no_order('B0106'));
        $this->assertSame('B0000', format_no_order(110000));
        $this->assertSame(110000, parse_no_order('B0000'));
        $this->assertSame('C0000', format_no_order(120000));
        $this->assertNull(parse_no_order('A0000'));
    }

    /**
     * Pemetaan migrasi Tahap 1: label LAMA -> nilai BARU (blok 10000).
     * Nilai harapan dihitung eksplisit (helper lama tidak lagi dipakai).
     */
    public function testMigrationMappingFromOldLabels(): void
    {
        $this->assertSame(110106, parse_no_order('B0106')); // 110105 (B0106) -> 110106
        $this->assertSame(110107, parse_no_order('B0107')); // 110106 (B0107) -> 110107
        $this->assertSame(110001, parse_no_order('B0001')); // 110000 (B0001) -> 110001
        $this->assertSame(100106, parse_no_order('A0106')); // 100106 (A0106) -> 100106
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'cycle number zero'          => ['A0000'],
            'cycle number above cycle'   => ['A10000'],
            'five digit after letter'    => ['B12345'],
            'letters only'               => ['ABC'],
            'digits then letters'        => ['12abc'],
            'dash inside'                => ['A-1'],
            'space inside'               => ['A 1'],
            'empty'                      => [''],
            'too many letters'           => ['ZZZZ0001'],
            'absurdly long letters'      => ['ZZZZZZZZZZZZZZZZZZZZ0001'],
            'absurdly long digits'       => ['A99999999999999999999'],
            'plain number too long'      => ['9999999999999999999999'],
        ];
    }

    /**
     * @dataProvider invalidProvider
     */
    public function testInvalidInputIsRejectedWithoutError(string $input): void
    {
        $this->assertNull(parse_no_order($input));
    }
}

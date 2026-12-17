<?php

namespace Tests\Unit\Exports;

use App\Exports\EmployeeBulkExport;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * La columna «antiguedad» del Excel de empleados (Luis 2026-12-17).
 */
class EmployeeBulkExportSeniorityTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function cases(): array
    {
        return [
            'sin fecha' => [null, ''],
            'fecha futura' => ['2026-12-30', ''],
            'mismo día' => ['2026-12-17', '0 meses'],
            'un mes' => ['2026-11-17', '1 mes'],
            'meses' => ['2026-06-15', '6 meses'],
            'un año exacto' => ['2025-12-17', '1 año'],
            'años y meses' => ['2023-10-01', '3 años 2 meses'],
        ];
    }

    #[DataProvider('cases')]
    public function test_seniority_label(?string $hire, string $expected): void
    {
        Carbon::setTestNow('2026-12-17 09:00:00');

        $date = $hire ? Carbon::parse($hire) : null;

        $this->assertSame($expected, EmployeeBulkExport::seniorityLabel($date));
    }
}

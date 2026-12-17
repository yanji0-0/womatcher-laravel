<?php

namespace Tests\Unit;

use App\Services\AcceptanceWorkbookService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class AcceptanceWorkbookServiceTest extends TestCase
{
    public function test_corrupted_workbook_is_rejected_without_leaving_a_stored_file(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->createWithContent('corrupted.xlsx', 'not an XLSX archive');

        try {
            app(AcceptanceWorkbookService::class)->store($file, 42);
            $this->fail('A corrupted workbook should be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The uploaded file is not a readable XLSX workbook.', $exception->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles('acceptance'));
    }

    public function test_expired_workbook_is_unavailable_even_when_its_file_still_exists(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('acceptance/42/expired.xlsx', 'synthetic workbook');
        $workbook = [
            'storage_path' => 'acceptance/42/expired.xlsx',
            'expires_at' => now()->subSecond()->toIso8601String(),
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This temporary workbook has expired. Upload it again.');

        app(AcceptanceWorkbookService::class)->assertAvailable($workbook);
    }

    public function test_available_workbook_can_be_deleted(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('acceptance/42/available.xlsx', 'synthetic workbook');
        $workbook = [
            'storage_path' => 'acceptance/42/available.xlsx',
            'expires_at' => now()->addMinute()->toIso8601String(),
        ];
        $service = app(AcceptanceWorkbookService::class);

        $service->assertAvailable($workbook);
        $service->delete($workbook);

        Storage::disk('local')->assertMissing('acceptance/42/available.xlsx');
    }
}

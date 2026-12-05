<?php

namespace Tests\Feature\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProcessingRequestSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_extract_returns_413_when_upload_exceeds_application_limit(): void
    {
        $this->actingAs(User::factory()->create());
        config()->set('womatcher.max_upload_kilobytes', 1024);
        $file = UploadedFile::fake()->create('oversized.pdf', 1025, 'application/pdf');

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertStatus(413)
            ->assertExactJson([
                'ok' => false,
                'error' => 'The upload exceeds the 1 MB application limit.',
                'diagnostics' => [
                    'failedRules' => ['max'],
                    'phpUploadError' => null,
                ],
            ]);
    }

    public function test_extract_returns_413_when_php_rejects_file_size_before_temporary_file_is_created(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->failedUpload('oversized.pdf', UPLOAD_ERR_INI_SIZE);

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertStatus(413)
            ->assertExactJson([
                'ok' => false,
                'error' => 'The upload exceeds the PHP upload_max_filesize limit.',
                'diagnostics' => [
                    'failedRules' => ['uploaded'],
                    'phpUploadError' => [
                        'code' => UPLOAD_ERR_INI_SIZE,
                        'name' => 'UPLOAD_ERR_INI_SIZE',
                    ],
                ],
            ]);
    }

    public function test_extract_returns_500_when_php_cannot_create_a_temporary_upload_file(): void
    {
        $this->actingAs(User::factory()->create());
        $file = $this->failedUpload('work-orders.pdf', UPLOAD_ERR_NO_TMP_DIR);

        $response = $this->post('/api/extract', ['file' => $file], ['Accept' => 'application/json']);

        $response
            ->assertInternalServerError()
            ->assertExactJson([
                'ok' => false,
                'error' => 'The server could not create a temporary upload file. Please retry the upload.',
                'diagnostics' => [
                    'failedRules' => ['uploaded'],
                    'phpUploadError' => [
                        'code' => UPLOAD_ERR_NO_TMP_DIR,
                        'name' => 'UPLOAD_ERR_NO_TMP_DIR',
                    ],
                ],
            ]);
    }

    public function test_match_returns_400_when_record_count_exceeds_application_limit(): void
    {
        $this->actingAs(User::factory()->create());
        config()->set('womatcher.max_match_records', 1);

        $response = $this->postJson('/api/match', [
            'records' => [
                ['identifier' => '7000001'],
                ['identifier' => '7000002'],
            ],
        ]);

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'No extracted records were supplied.',
            ]);
    }

    public function test_match_returns_400_for_oversized_or_unexpected_record_fields(): void
    {
        $this->actingAs(User::factory()->create());
        config()->set('womatcher.max_description_characters', 10);

        $response = $this->postJson('/api/match', [
            'records' => [[
                'identifier' => '7000001',
                'description' => str_repeat('x', 11),
                'unexpected' => '<script>alert(1)</script>',
            ]],
        ]);

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'No extracted records were supplied.',
            ]);
    }

    #[DataProvider('invalidMatchingRecordFields')]
    public function test_match_returns_400_for_invalid_nested_record_values(array $record): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->postJson('/api/match', ['records' => [$record]]);

        $response
            ->assertBadRequest()
            ->assertExactJson([
                'ok' => false,
                'error' => 'No extracted records were supplied.',
            ]);
    }

    public static function invalidMatchingRecordFields(): array
    {
        return [
            'string field type' => [['identifier' => ['invalid']]],
            'integer field type' => [['sourceRow' => '1.5']],
            'null boolean' => [['valid' => null]],
            'review reason count' => [['reviewReasons' => array_fill(0, 21, 'reason')]],
            'review reason length' => [['reviewReasons' => [str_repeat('x', 256)]]],
        ];
    }

    public function test_processing_endpoints_return_json_429_after_rate_limit_is_exhausted(): void
    {
        $this->actingAs(User::factory()->create());
        config()->set('womatcher.processing_requests_per_minute', 2);
        RateLimiter::clear(md5('work-order-processing127.0.0.10'));
        $server = ['REMOTE_ADDR' => '127.0.0.10'];

        $this->withServerVariables($server)->postJson('/api/match', ['records' => []])->assertOk();
        $this->withServerVariables($server)->postJson('/api/match', ['records' => []])->assertOk();

        $response = $this->withServerVariables($server)->postJson('/api/match', ['records' => []]);

        $response
            ->assertTooManyRequests()
            ->assertExactJson([
                'ok' => false,
                'error' => 'Too many processing requests. Please wait before trying again.',
            ]);
    }

    private function failedUpload(string $name, int $error): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'wom-upload-');
        unlink($path);

        return new UploadedFile($path, $name, 'application/pdf', $error, true);
    }
}

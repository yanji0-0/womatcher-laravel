<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AcceptanceMatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AcceptanceMatchController extends Controller
{
    public function store(Request $request, string $dataset, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }

        try {
            $validated = $request->validate(['reset_confirmations' => ['sometimes', 'boolean'], 'expected_run_id' => ['nullable', 'uuid'], 'expected_confirmation_count' => ['nullable', 'integer', 'min:0'], 'acknowledgement' => ['nullable', 'array']]);

            return response()->json(['ok' => true, 'matching' => $matching->match($metadata, (bool) ($validated['reset_confirmations'] ?? false), (int) $request->user()->id, $validated['expected_run_id'] ?? null, isset($validated['expected_confirmation_count']) ? (int) $validated['expected_confirmation_count'] : null, (array) ($validated['acknowledgement'] ?? []))]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 410);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['ok' => false, 'error' => 'Deterministic matching failed safely. The previous completed run remains available.'], 500);
        }
    }

    public function index(Request $request, string $dataset, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        $validated = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:100'], 'classification' => ['nullable', 'in:all,matched,needs_review,unmatched']]);

        try {
            $results = $matching->results($metadata, (int) ($validated['page'] ?? 1), (string) ($validated['search'] ?? ''), (string) ($validated['classification'] ?? 'all'));
            $results['data'] = array_map(fn (array $result): array => $this->withReviewer($result, $request->user()), $results['data']);

            return response()->json(['ok' => true, 'results' => $results]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], str_contains($exception->getMessage(), 'expired') ? 410 : 409);
        }
    }

    public function show(Request $request, string $dataset, string $result, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }

        try {
            $item = $matching->result($metadata, $result);

            return $item === null ? response()->json(['ok' => false, 'error' => 'The matching result is unavailable.'], 404) : response()->json(['ok' => true, 'result' => $this->withReviewer($item, $request->user())]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], str_contains($exception->getMessage(), 'expired') ? 410 : 409);
        }
    }

    public function candidates(Request $request, string $dataset, string $result, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        $validated = $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        try {
            return response()->json(['ok' => true, 'candidates' => $matching->candidates($metadata, $result, (int) ($validated['page'] ?? 1))]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], str_contains($exception->getMessage(), 'expired') ? 410 : 404);
        }
    }

    public function confirm(Request $request, string $dataset, string $result, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        $validated = $request->validate(['run_id' => ['required', 'uuid'], 'etl_record_id' => ['required', 'string', 'max:100'], 'expected_revision' => ['required', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $confirmation = $matching->confirm($metadata, $result, $validated['run_id'], $validated['etl_record_id'], (int) $validated['expected_revision'], (int) $request->user()->id, $validated['note'] ?? null);
            $confirmation['result'] = $this->withReviewer($confirmation['result'], $request->user());

            return response()->json(['ok' => true, ...$confirmation]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], str_contains($exception->getMessage(), 'expired') ? 410 : 422);
        } catch (RuntimeException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage(), 'reason' => match ($exception->getMessage()) {
                'This ETL record has already been assigned to another AIM record.' => 'etl_record_already_assigned',
                'Another matched record already uses this nonblank FlightLogNo.' => 'flight_log_number_already_assigned',
                'This result was already confirmed with another ETL record.' => 'result_already_confirmed',
                'The matching result changed. Refresh before confirming.' => 'stale_result_revision',
                'The matching run was superseded. Refresh results before confirming.' => 'superseded_matching_run',
                default => 'confirmation_conflict',
            }], 409);
        }
    }

    public function history(Request $request, string $dataset, string $result, AcceptanceMatchingService $matching): JsonResponse
    {
        $metadata = $this->owned($request, $dataset);
        if ($metadata === null) {
            return response()->json(['ok' => false, 'error' => 'The dataset is unavailable.'], 404);
        }
        try {
            $history = $matching->history($metadata, $result);
            $reviewers = User::query()->whereIn('id', array_unique(array_filter(array_column($history, 'user_id'))))->pluck('name', 'id');
            $history = array_map(fn (array $event): array => [...$event, 'reviewer_display_name' => $reviewers->get($event['user_id'], 'Former or unavailable user')], $history);

            return response()->json(['ok' => true, 'history' => $history]);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['ok' => false, 'error' => $exception->getMessage()], str_contains($exception->getMessage(), 'expired') ? 410 : 404);
        }
    }

    /** @return array<string, mixed>|null */
    private function owned(Request $request, string $identifier): ?array
    {
        $dataset = $request->session()->get('acceptance.dataset');

        return is_array($dataset) && $dataset['id'] === $identifier && $dataset['owner_id'] === $request->user()->id ? $dataset : null;
    }

    /** @param array<string, mixed> $result */
    private function withReviewer(array $result, User $currentUser): array
    {
        if (is_array($result['confirmation'] ?? null)) {
            $result['confirmation']['reviewer_display_name'] = (int) $result['confirmation']['confirmed_by'] === (int) $currentUser->id ? $currentUser->name : User::query()->find($result['confirmation']['confirmed_by'])?->name ?? 'Former or unavailable user';
        }

        return $result;
    }
}

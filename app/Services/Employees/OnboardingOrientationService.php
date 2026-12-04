<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingOrientationService
{
    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OrganizationAudit $audit,
    ) {}

    public function show(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        if (! $this->isMediaAvailable()) {
            return [
                'configured' => false, 'content_version' => null, 'duration_seconds' => null,
                'max_playback_rate' => (float) config('onboarding.orientation_max_playback_rate', 2.0),
                'position_seconds' => 0, 'verified_position_seconds' => 0,
                'completed_at_utc' => null, 'content_url' => null,
            ];
        }
        $config = $this->configuration();
        $progress = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
            ->where('content_version', $config['version'])->first();

        return [
            'configured' => true, 'content_version' => $config['version'],
            'player_provider' => $config['provider'],
            'duration_seconds' => $config['duration'], 'max_playback_rate' => $config['max_rate'],
            'playback_session_id' => $progress?->tracking_state === 'server_tracked' ? $progress->playback_session_id : null,
            'next_event_sequence' => $progress?->tracking_state === 'server_tracked' ? (int) $progress->last_event_sequence + 1 : 1,
            'position_seconds' => $progress?->tracking_state === 'server_tracked' ? (int) $progress->last_position_seconds : 0,
            'verified_position_seconds' => $progress?->tracking_state === 'server_tracked' ? (int) $progress->watched_seconds : 0,
            'completed_at_utc' => $progress?->tracking_state === 'server_tracked' ? $progress->completed_at_utc : null,
            'content_url' => $config['provider'] === 'youtube'
                ? $this->youtubeEmbedUrl((string) $config['youtube_id'])
                : route('api.v1.onboarding.orientation.content'),
        ];
    }

    public function content(User $actor): string
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        $config = $this->configuration();
        if (! $this->mediaAvailable()) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ($config['provider'] === 'youtube') {
            throw new ServiceUnavailableHttpException(null, 'Use the configured orientation player URL.');
        }
        $disk = Storage::disk('private');
        $path = $disk->path($config['key']);
        if (! $this->hasExpectedVideoHeader($path, $config['key'])
            || ! hash_equals($config['sha256'], hash_file('sha256', $path))) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content integrity verification failed.');
        }

        return $path;
    }

    /** @param array<string, mixed> $input */
    public function recordProgress(User $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['position_seconds', 'session_id', 'event_id', 'sequence']) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only the playback session, event, sequence and current position.']);
        }
        $data = Validator::make($input, [
            'position_seconds' => ['required', 'integer', 'min:0'],
            'session_id' => ['sometimes', 'nullable', 'uuid'],
            'event_id' => ['required', 'uuid'],
            'sequence' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ])->validate();
        $config = $this->configuration();
        if (! $this->mediaAvailable()) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ((int) $data['position_seconds'] > $config['duration']) {
            throw ValidationException::withMessages(['position_seconds' => 'Position must be inside the configured video duration.']);
        }

        return DB::transaction(function () use ($actor, $data, $config): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->onboarding->assertEditable($user, $employee);
            $this->assertSequenceReady($employee);
            $now = CarbonImmutable::now('UTC');
            $progress = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])->lockForUpdate()->first();
            $position = (int) $data['position_seconds'];
            $eventId = strtolower((string) $data['event_id']);
            $sequence = (int) $data['sequence'];
            $sessionId = isset($data['session_id']) && is_string($data['session_id'])
                ? strtolower($data['session_id']) : null;

            if ($progress?->tracking_state === 'server_tracked'
                && $sequence === (int) $progress->last_event_sequence
                && hash_equals((string) $progress->last_event_id, $eventId)) {
                if ($sessionId !== null && ! hash_equals((string) $progress->playback_session_id, $sessionId)) {
                    throw new ConflictHttpException('The playback session changed. Reload the orientation player.');
                }
                if ($position !== (int) $progress->last_position_seconds) {
                    throw new ConflictHttpException('A repeated playback event cannot change its saved position.');
                }

                return $this->progressRepresentation($progress, $config['version']);
            }

            if ($progress === null || $progress->tracking_state !== 'server_tracked') {
                if ($position !== 0 || $sequence !== 1 || $sessionId !== null) {
                    throw ValidationException::withMessages(['position_seconds' => 'Start a fresh verified session at the beginning of the approved video.']);
                }
                $sessionId = (string) Str::uuid();
                $state = [
                    'last_position_seconds' => 0, 'watched_seconds' => 0,
                    'playback_session_id' => $sessionId, 'last_event_id' => $eventId,
                    'last_event_sequence' => $sequence, 'tracking_state' => 'server_tracked',
                    'last_watched_at_utc' => $now, 'completed_at_utc' => null, 'updated_at' => $now,
                ];
                if ($progress === null) {
                    DB::table('employee_orientation_video_progress')->insert($state + [
                        'employee_id' => $employee->id, 'content_version' => $config['version'],
                        'duration_seconds' => $config['duration'], 'created_at' => $now,
                    ]);
                } else {
                    DB::table('employee_orientation_video_progress')->where('id', $progress->id)->update($state);
                }
                $maximum = 0;
                $completedAt = null;
            } else {
                if ((int) $progress->duration_seconds !== $config['duration']) {
                    throw new ConflictHttpException('Orientation content changed. Reload onboarding before continuing.');
                }
                if ($sessionId === null || ! hash_equals((string) $progress->playback_session_id, $sessionId)) {
                    throw new ConflictHttpException('Another playback session owns this progress. Resume the saved session.');
                }
                $lastSequence = (int) $progress->last_event_sequence;
                if ($sequence <= $lastSequence || $sequence !== $lastSequence + 1) {
                    throw new ConflictHttpException('Playback events must arrive once and in order. Reload saved progress.');
                }
                $previous = (int) $progress->last_position_seconds;
                $maximum = (int) $progress->watched_seconds;
                if ($position > $previous) {
                    $lastAt = CarbonImmutable::parse($progress->last_watched_at_utc, 'UTC');
                    if ($lastAt->greaterThan($now)) {
                        throw new ConflictHttpException('Orientation progress is inconsistent. Reload before continuing.');
                    }
                    $elapsed = min($config['max_heartbeat'], max(0, (int) $lastAt->diffInSeconds($now, true)));
                    $allowedAdvance = (int) floor($elapsed * $config['max_rate']);
                    if ($position - $previous > $allowedAdvance) {
                        throw ValidationException::withMessages(['position_seconds' => 'Video progress advanced faster than server time allows.']);
                    }
                    $maximum = max($maximum, $position);
                } elseif ($position < $previous && $position > $maximum) {
                    throw ValidationException::withMessages(['position_seconds' => 'Replays may only seek within already verified portions.']);
                }
                $completedAt = $maximum >= $config['duration'] && $position === $config['duration']
                    ? ($progress->completed_at_utc ?? $now) : $progress->completed_at_utc;
                DB::table('employee_orientation_video_progress')->where('id', $progress->id)->update([
                    'last_position_seconds' => $position, 'watched_seconds' => $maximum,
                    'last_event_id' => $eventId, 'last_event_sequence' => $sequence,
                    'last_watched_at_utc' => $now, 'completed_at_utc' => $completedAt, 'updated_at' => $now,
                ]);
                $sessionId = (string) $progress->playback_session_id;
            }

            $this->audit->record($user, 'onboarding.orientation_progress_recorded', 'employee', (int) $employee->id, null, [
                'content_version' => $config['version'], 'position_seconds' => $position,
                'verified_position_seconds' => $maximum, 'sequence' => $sequence,
                'completed' => $maximum >= $config['duration'] && $position === $config['duration'],
            ]);

            return [
                'session_id' => $sessionId, 'event_id' => $eventId, 'next_event_sequence' => $sequence + 1,
                'content_version' => $config['version'], 'position_seconds' => $position,
                'verified_position_seconds' => $maximum,
                'completed' => $maximum >= $config['duration'] && $position === $config['duration'],
                'completed_at_utc' => $completedAt,
            ];
        }, 3);
    }

    private function progressRepresentation(object $progress, string $version): array
    {
        return [
            'session_id' => (string) $progress->playback_session_id,
            'event_id' => (string) $progress->last_event_id,
            'next_event_sequence' => (int) $progress->last_event_sequence + 1,
            'content_version' => $version,
            'position_seconds' => (int) $progress->last_position_seconds,
            'verified_position_seconds' => (int) $progress->watched_seconds,
            'completed' => $progress->completed_at_utc !== null,
            'completed_at_utc' => $progress->completed_at_utc,
        ];
    }

    public function isMediaAvailable(): bool
    {
        try {
            return $this->mediaAvailable();
        } catch (\Throwable) {
            return false;
        }
    }

    private function mediaAvailable(): bool
    {
        $config = $this->configuration();
        if ($config['provider'] === 'youtube') {
            return true;
        }
        if (! is_string($config['key']) || $config['key'] === '' || ! is_string($config['sha256'])
            || preg_match('/^[a-f0-9]{64}$/D', $config['sha256']) !== 1) {
            return false;
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($config['key'])) {
            return false;
        }
        $path = $disk->path($config['key']);
        if (! is_file($path)) {
            return false;
        }
        if (! $this->hasExpectedVideoHeader($path, $config['key'])) {
            return false;
        }
        $cacheKey = 'onboarding.orientation.integrity.'.hash('sha256', implode('|', [
            $config['version'], $config['sha256'], (string) filesize($path), (string) filemtime($path),
        ]));

        return Cache::remember($cacheKey, now()->addMinute(), static fn (): bool => hash_equals($config['sha256'], hash_file('sha256', $path)));
    }

    private function assertSequenceReady(Employee $employee): void
    {
        $record = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
            ->orderByDesc('submission_version')->first();
        if ($record === null || ! in_array($record->status, ['in_progress', 'correction_required'], true)) {
            throw ValidationException::withMessages(['stage' => 'Submit the employee profile and policy acknowledgements before orientation.']);
        }
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->pluck('id');
        if ($policies->isEmpty() || DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
            ->whereIn('policy_document_id', $policies)->count() !== $policies->count()) {
            throw ValidationException::withMessages(['stage' => 'Read and accept every current policy before orientation.']);
        }
    }

    private function hasExpectedVideoHeader(string $path, string $key): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $header = fread($handle, 12);
        } finally {
            fclose($handle);
        }

        return str_ends_with(strtolower($key), '.mp4')
            ? is_string($header) && strlen($header) >= 8 && substr($header, 4, 4) === 'ftyp'
            : is_string($header) && str_starts_with($header, "\x1A\x45\xDF\xA3");
    }

    /** @return array{provider: string, version: string, duration: int, max_rate: float, max_heartbeat: int, key: ?string, sha256: ?string, youtube_id: ?string} */
    private function configuration(): array
    {
        $provider = config('onboarding.orientation_provider', 'private_file');
        $version = config('onboarding.orientation_version');
        $duration = (int) config('onboarding.orientation_duration_seconds', 0);
        $key = config('onboarding.orientation_storage_key');
        $sha = config('onboarding.orientation_sha256');
        $youtubeId = config('onboarding.orientation_youtube_video_id');
        $maxRate = (float) config('onboarding.orientation_max_playback_rate', 2.0);
        if (! is_string($version) || $version === '' || strlen($version) > 64 || $duration < 1
            || ! is_finite($maxRate) || $maxRate < 1.0 || $maxRate > 2.0
            || ! in_array($provider, ['private_file', 'youtube'], true)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }

        if ($provider === 'youtube' && (! is_string($youtubeId) || preg_match('/^[A-Za-z0-9_-]{11}$/D', $youtubeId) !== 1)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ($provider === 'private_file' && (config('onboarding.orientation_storage_disk') !== 'private'
            || ! is_string($key) || preg_match('#^orientation/[A-Za-z0-9_-]+\.(mp4|webm)$#D', $key) !== 1)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }

        return [
            'provider' => $provider, 'version' => $version, 'duration' => $duration,
            'max_rate' => $maxRate,
            'max_heartbeat' => (int) config('onboarding.orientation_max_heartbeat_seconds', 30),
            'key' => is_string($key) ? $key : null, 'sha256' => is_string($sha) ? strtolower($sha) : null,
            'youtube_id' => is_string($youtubeId) ? $youtubeId : null,
        ];
    }

    private function youtubeEmbedUrl(string $videoId): string
    {
        $parameters = [
            'rel' => '0', 'modestbranding' => '1', 'enablejsapi' => '1',
            'controls' => '0', 'disablekb' => '1', 'fs' => '0', 'playsinline' => '1',
        ];
        $origin = config('app.url');
        if (is_string($origin) && filter_var($origin, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($origin, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $parameters['origin'] = rtrim($origin, '/');
        }

        return 'https://www.youtube.com/embed/'.$videoId.'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}

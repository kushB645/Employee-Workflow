<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingPolicyService
{
    private const TYPES = [
        'offer_letter', 'nda', 'privacy_policy', 'employee_handbook', 'code_of_conduct',
        'leave_policy', 'attendance_tcr_policy', 'it_asset_usage_policy', 'disciplinary_policy',
    ];

    public function __construct(
        private readonly EmployeeDocumentValidator $validator,
        private readonly DocumentMalwareScanner $scanner,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly WorkspaceContext $workspace,
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OrganizationAudit $audit,
    ) {}

    public function current(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->orderBy('policy_type')->orderBy('version')->get();
        $accepted = DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
            ->whereIn('policy_document_id', $policies->pluck('id'))->pluck('policy_document_id')->map(fn ($id): int => (int) $id)->all();

        return ['policies' => $policies->map(fn (object $policy): array => [
            'id' => (int) $policy->id, 'policy_type' => $policy->policy_type, 'version' => $policy->version,
            'title' => $policy->title, 'sha256' => $policy->sha256, 'mandatory' => (bool) $policy->mandatory,
            'accepted' => in_array((int) $policy->id, $accepted, true),
            'content_url' => route('api.v1.onboarding.policies.content', ['policy' => $policy->id]),
        ])->all()];
    }

    public function content(User $actor, int $policyId): string
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $policy = $this->currentPublishedPolicy($policyId);

        return $this->verifiedPath($policy);
    }

    /** @return array{policy_id: int, accepted: bool, accepted_at_utc: string} */
    public function accept(User $actor, int $policyId, array $input): array
    {
        if (array_diff(array_keys($input), ['scroll_acknowledged']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the scroll acknowledgement.']);
        }
        Validator::make($input, ['scroll_acknowledged' => ['required', 'accepted']])->validate();

        return DB::transaction(function () use ($actor, $policyId): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->onboarding->assertEditable($user, $employee);
            $policy = DB::table('policy_documents')->where('id', $policyId)->lockForUpdate()->first();
            if ($policy === null || $policy->status !== 'published' || $policy->effective_from_utc === null
                || CarbonImmutable::parse($policy->effective_from_utc, 'UTC')->greaterThan(CarbonImmutable::now('UTC'))
                || ($policy->retired_at_utc !== null && CarbonImmutable::parse($policy->retired_at_utc, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC')))) {
                throw new NotFoundHttpException;
            }
            $this->verifiedPath($policy);
            $existing = DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
                ->where('policy_document_id', $policyId)->lockForUpdate()->first();
            if ($existing !== null) {
                return ['policy_id' => $policyId, 'accepted' => true, 'accepted_at_utc' => (string) $existing->accepted_at_utc];
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('employee_policy_acceptances')->insert([
                'employee_id' => $employee->id, 'policy_document_id' => $policyId,
                'scrolled_to_end_at_utc' => $now, 'accepted_at_utc' => $now,
                'evidence' => json_encode([
                    'source' => 'authenticated_onboarding_client',
                    'policy_sha256' => $policy->sha256,
                    'scroll_acknowledged' => true,
                    'limitation' => 'Client acknowledgement records the action; it does not prove comprehension or guarantee physical scrolling.',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($user, 'onboarding.policy_accepted', 'employee', (int) $employee->id, null, [
                'policy_document_id' => $policyId, 'policy_type' => $policy->policy_type, 'version' => $policy->version,
                'policy_sha256' => $policy->sha256,
            ]);

            return ['policy_id' => $policyId, 'accepted' => true, 'accepted_at_utc' => $now->toISOString()];
        }, 3);
    }

    public function upload(User $actor, array $input, UploadedFile $file): array
    {
        $this->assertPolicyManager($actor);
        $data = Validator::make($input, [
            'policy_type' => ['required', 'string', Rule::in(self::TYPES)],
            'version' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D'],
            'title' => ['required', 'string', 'max:190'],
            'mandatory' => ['required', 'boolean'],
        ])->validate();
        $info = $this->validator->inspect($file);
        if ($info['extension'] !== 'pdf' || $info['mime'] !== 'application/pdf') {
            throw ValidationException::withMessages(['file' => 'Policy and offer documents must be PDF files.']);
        }
        $key = 'onboarding/policies/'.Str::uuid().'.pdf';
        $disk = Storage::disk('private');
        $stored = false;
        try {
            $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
            if (! $stored) {
                throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
            }
            $path = $disk->path($key);
            $this->scanner->assertClean($path);
            if (! hash_equals($info['hash'], hash_file('sha256', $path))) {
                throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
            }
            $policyId = DB::transaction(function () use ($actor, $data, $key, $info): int {
                $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertPolicyManager($user);
                if (DB::table('policy_documents')->where('policy_type', $data['policy_type'])
                    ->where('version', $data['version'])->exists()) {
                    throw new ConflictHttpException('This policy version already exists. Upload a new version identifier.');
                }
                $id = DB::table('policy_documents')->insertGetId([
                    'policy_type' => $data['policy_type'], 'version' => $data['version'], 'title' => trim($data['title']),
                    'storage_disk' => 'private', 'storage_key' => $key, 'sha256' => $info['hash'],
                    'mandatory' => (bool) $data['mandatory'], 'status' => 'draft', 'published_by_user_id' => null,
                    'effective_from_utc' => null, 'retired_at_utc' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($user, 'onboarding.policy_uploaded', 'policy_document', (int) $id, null, [
                    'policy_type' => $data['policy_type'], 'version' => $data['version'], 'sha256' => $info['hash'],
                ]);

                return (int) $id;
            }, 3);

            return ['id' => $policyId, 'status' => 'draft', 'policy_type' => $data['policy_type'], 'version' => $data['version']];
        } catch (\Throwable $exception) {
            if ($stored) {
                try {
                    $disk->delete($key);
                } catch (\Throwable) {
                    // A failed compensation is reconciled operationally without logging private paths.
                }
            }
            if ($exception instanceof ValidationException || $exception instanceof HttpException) {
                throw $exception;
            }
            throw new ServiceUnavailableHttpException(null, 'Policy document upload could not be completed.');
        }
    }

    public function publish(User $actor, int $policyId): array
    {
        return DB::transaction(function () use ($actor, $policyId): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertPolicyManager($user);
            $target = DB::table('policy_documents')->where('id', $policyId)->first();
            if ($target === null) {
                throw new NotFoundHttpException;
            }
            // Lock a stable row for this policy type so two HR publishers cannot make different versions current at once.
            DB::table('policy_documents')->where('policy_type', $target->policy_type)->orderBy('id')->lockForUpdate()->first();
            $policy = DB::table('policy_documents')->where('id', $policyId)->lockForUpdate()->first();
            if ($policy === null || $policy->status !== 'draft') {
                throw ValidationException::withMessages(['policy' => 'Only an unpublished draft can be published.']);
            }
            $this->verifiedPath($policy);
            $now = CarbonImmutable::now('UTC');
            DB::table('policy_documents')->where('policy_type', $policy->policy_type)->where('status', 'published')
                ->update(['status' => 'retired', 'retired_at_utc' => $now, 'updated_at' => $now]);
            DB::table('policy_documents')->where('id', $policyId)->update([
                'status' => 'published', 'published_by_user_id' => $user->id,
                'effective_from_utc' => $now, 'retired_at_utc' => null, 'updated_at' => $now,
            ]);
            $this->audit->record($user, 'onboarding.policy_published', 'policy_document', $policyId, null, [
                'policy_type' => $policy->policy_type, 'version' => $policy->version, 'sha256' => $policy->sha256,
            ]);

            return ['id' => $policyId, 'status' => 'published', 'effective_from_utc' => $now->toISOString()];
        }, 3);
    }

    private function currentPublishedPolicy(int $id): object
    {
        $now = CarbonImmutable::now('UTC');
        $policy = DB::table('policy_documents')->where('id', $id)->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))->first();
        if ($policy === null) {
            throw new NotFoundHttpException;
        }

        return $policy;
    }

    private function verifiedPath(object $policy): string
    {
        if ($policy->storage_disk !== 'private'
            || preg_match('#^onboarding/policies/[a-f0-9-]{36}\.pdf$#D', $policy->storage_key) !== 1) {
            throw new NotFoundHttpException;
        }
        try {
            $disk = Storage::disk('private');
            if (! $disk->exists($policy->storage_key)) {
                throw new NotFoundHttpException;
            }
            $path = $disk->path($policy->storage_key);
            if (! is_file($path) || ! is_string($policy->sha256)
                || ! hash_equals($policy->sha256, hash_file('sha256', $path))) {
                throw new ServiceUnavailableHttpException(null, 'Policy document integrity verification failed.');
            }

            return $path;
        } catch (NotFoundHttpException|ServiceUnavailableHttpException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
        }
    }

    private function assertPolicyManager(User $actor): void
    {
        abort_unless(in_array($this->workspace->activeRoleName($actor), ['HR', 'Admin'], true)
            && $this->authorization->hasPermission($actor, 'employees.provision'), 403);
    }
}

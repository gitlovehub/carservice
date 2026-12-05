<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Employee;
use App\Models\Service;
use App\Models\Specialty;
use App\Models\TechnicianProfile;
use App\Services\TechnicianScheduleService;
use App\Support\GarageDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminTechnicianSpecialtyController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Specialty::query()->orderBy('name')->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->saveSpecialty($request, new Specialty);
    }

    public function update(Request $request, string $specialty): JsonResponse
    {
        return $this->saveSpecialty($request, Specialty::query()->findOrFail($specialty));
    }

    public function profile(string $employee): JsonResponse
    {
        return response()->json(['data' => $this->profileData($this->technician(Employee::query()->findOrFail($employee)))]);
    }

    public function updateProfile(Request $request, string $employee): JsonResponse
    {
        $input = $request->validate([
            'revision' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'is_available' => ['required', 'boolean'],
            'level' => ['required', Rule::in(TechnicianProfile::LEVELS)],
            'experience_years' => ['present', 'nullable', 'integer', 'between:0,80'],
            'specialties' => ['present', 'array', 'list', 'max:100'],
            'specialties.*' => ['required', 'array:id,level'],
            'specialties.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'specialties.*.level' => ['present', 'nullable', Rule::in(TechnicianProfile::LEVELS)],
        ]);

        $data = DB::transaction(function () use ($employee, $input): array {
            $profile = $this->technician(Employee::query()->lockForUpdate()->findOrFail($employee));
            $profile = TechnicianProfile::query()->lockForUpdate()->findOrFail($profile->id);
            abort_unless(hash_equals($this->profileData($profile)['revision'], $input['revision']), 409);
            $this->syncSpecialties($profile->specialties(), $input['specialties'], 'level', 'specialties');
            $profile->update([
                'level' => $input['level'],
                'experience_years' => $input['experience_years'],
                'is_available' => $input['is_available'],
            ]);

            return $this->profileData($profile);
        });

        return response()->json(['data' => $data]);
    }

    public function requirements(string $service): JsonResponse
    {
        return response()->json(['data' => $this->requirementData(Service::query()->findOrFail($service))]);
    }

    public function updateRequirements(Request $request, string $service): JsonResponse
    {
        $input = $request->validate([
            'revision' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'configured' => ['required', 'boolean'],
            'requirements' => ['present', 'array', 'list', 'max:100'],
            'requirements.*' => ['required', 'array:id,minimum_level'],
            'requirements.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'requirements.*.minimum_level' => ['required', Rule::in(TechnicianProfile::LEVELS)],
        ]);

        if (! $input['configured'] && $input['requirements'] !== []) {
            throw ValidationException::withMessages(['requirements' => 'Chỉ chọn chuyên môn khi dịch vụ đã được cấu hình.']);
        }

        $data = DB::transaction(function () use ($service, $input): array {
            $service = Service::query()->lockForUpdate()->findOrFail($service);
            abort_unless(hash_equals($this->requirementData($service)['revision'], $input['revision']), 409);
            $this->syncSpecialties($service->specialtyRequirements(), $input['requirements'], 'minimum_level', 'requirements');
            $service->specialty_requirements_configured = $input['configured'];
            $service->save();

            return $this->requirementData($service);
        });

        return response()->json(['data' => $data]);
    }

    public function schedule(Request $request, string $employee, TechnicianScheduleService $calendar): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $this->day($input['from']);
        $to = $this->day($input['to']);
        if ($to > $from->addDays(30)) {
            throw ValidationException::withMessages(['to' => 'Chỉ có thể xem tối đa 31 ngày mỗi lần.']);
        }

        return response()->json(['data' => $calendar->days($this->technician(Employee::query()->findOrFail($employee)), $from, $to)]);
    }

    public function updateSchedule(Request $request, string $employee, TechnicianScheduleService $calendar): JsonResponse
    {
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'revision' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],

            'mode' => ['required', Rule::in(['DEFAULT', 'SHIFT', 'OFF'])],
            'shift_start' => ['required_if:mode,SHIFT', 'prohibited_unless:mode,SHIFT', 'nullable', 'date_format:H:i'],
            'shift_end' => ['required_if:mode,SHIFT', 'prohibited_unless:mode,SHIFT', 'nullable', 'date_format:H:i', 'after:shift_start'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $day = $this->day($input['date']);

        $updated = DB::transaction(function () use ($employee, $calendar, $input, $day): array {
            $profile = $this->technician(Employee::query()->lockForUpdate()->findOrFail($employee));
            $window = $calendar->days($profile, $day, $day)[0];
            abort_unless(hash_equals($window['revision'], $input['revision']), 409);
            if ($input['mode'] === 'SHIFT' && ($window['garage_start'] === null
                || $input['shift_start'] < $window['garage_start'] || $input['shift_end'] > $window['garage_end'])) {
                throw ValidationException::withMessages(['shift_start' => 'Ca phải nằm trong giờ mở cửa của gara và không rơi vào ngày gara nghỉ.']);
            }

            $profile->schedules()->updateOrCreate(['work_date' => $input['date']], [
                'shift_start' => $input['shift_start'] ?? null,
                'shift_end' => $input['shift_end'] ?? null,
                'is_off' => $input['mode'] === 'OFF',
                'note' => $input['note'] ?? null,
            ]);

            return $calendar->days($profile, $day, $day)[0];
        });

        return response()->json(['data' => $updated]);
    }

    private function saveSpecialty(Request $request, Specialty $specialty): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'is_active' => ['required', 'boolean'],
        ]);
        $name = Specialty::normalizeName($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Nhập tên chuyên môn.']);
        }

        $creating = ! $specialty->exists;
        try {
            $specialty->fill([
                'name' => $name,
                'normalized_name' => Specialty::nameKey($name),
                'is_active' => $data['is_active'],
            ])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Tên chuyên môn đã tồn tại.']);
        }

        return response()->json(['data' => $specialty], $creating ? 201 : 200);
    }

    private function technician(Employee $employee): TechnicianProfile
    {
        abort_unless($employee->account?->role === Account::ROLE_TECHNICIAN, 404);

        return $employee->technicianProfile()->firstOrFail();
    }

    private function profileData(TechnicianProfile $profile): array
    {
        $employee = $profile->employee;

        return $this->withRevision([
            'employee_id' => $employee->id,
            'name' => $employee->full_name,
            'level' => $profile->level,
            'experience_years' => $profile->experience_years,
            'legacy_specialty' => $profile->specialty,
            'account_status' => $employee->account?->status,
            'employee_status' => $employee->status,
            'is_available' => $profile->is_available,
            'specialties' => $profile->specialties()->orderBy('name')->orderBy('specialties.id')->get()->map(fn (Specialty $specialty) => [
                ...$specialty->only(['id', 'name', 'is_active']),
                'level' => $specialty->pivot->level,
                'effective_level' => $specialty->pivot->level ?? $profile->level,
            ]),
        ]);
    }

    private function requirementData(Service $service): array
    {
        return $this->withRevision([
            'service_id' => $service->id,
            'configured' => (bool) $service->specialty_requirements_configured,
            'requirements' => $service->specialtyRequirements()->orderBy('name')->orderBy('specialties.id')->get()->map(fn (Specialty $specialty) => [
                ...$specialty->only(['id', 'name', 'is_active']),
                'minimum_level' => $specialty->pivot->minimum_level,
            ]),
        ]);
    }

    private function withRevision(array $data): array
    {
        return [...$data, 'revision' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR))];
    }

    private function syncSpecialties(BelongsToMany $relation, array $items, string $levelField, string $field): void
    {
        $ids = array_map('intval', array_column($items, 'id'));
        $existing = $relation->allRelatedIds()->map(fn ($id) => (int) $id)->all();
        $catalog = Specialty::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $pivot = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            if (! $catalog->has($id) || (! $catalog[$id]->is_active && ! in_array($id, $existing, true))) {
                throw ValidationException::withMessages([$field => 'Chuyên môn không tồn tại hoặc đã ngừng sử dụng.']);
            }
            $pivot[$id] = [$levelField => $item[$levelField]];
        }
        $relation->sync($pivot);
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, GarageDay::TIMEZONE);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Service;
use App\Models\TechnicianProfile;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminTechnicianSpecialtyTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/admin';

    public function test_admin_manages_catalog_and_legacy_mapping_and_staff_updates_preserve_profile(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $profile = $this->technician();
        $employee = $profile->employee;
        $uri = self::API.'/staff/'.$employee->id.'/technician-profile';
        $this->getJson($uri)->assertOk()->assertJsonPath('data.legacy_specialty', 'Unmapped legacy value')
            ->assertJsonPath('data.experience_years', null)->assertJsonCount(0, 'data.specialties');

        $engine = $this->newSpecialty('Động cơ diesel');
        $electrical = $this->newSpecialty('Điện');
        $this->postJson(self::API.'/specialties', ['name' => '  ĐỘNG   CƠ  DIESEL  ', 'is_active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $payload = ['level' => 'SENIOR', 'experience_years' => 7, 'is_available' => true, 'specialties' => [
            ['id' => $engine, 'level' => 'EXPERT'], ['id' => $electrical, 'level' => null],
        ]];
        $this->updateResource($uri, $payload)->assertOk()->assertJsonPath('data.level', 'SENIOR')
            ->assertJsonPath('data.experience_years', 7)->assertJsonCount(2, 'data.specialties')
            ->assertJsonFragment(['id' => $engine, 'level' => 'EXPERT', 'effective_level' => 'EXPERT'])
            ->assertJsonFragment(['id' => $electrical, 'level' => null, 'effective_level' => 'SENIOR'])
            ->assertJsonPath('data.is_available', true);

        $this->patchJson(self::API.'/staff/'.$employee->id, [
            'name' => 'Updated technician', 'phone' => '0912345678', 'email' => $employee->account->email,
            'role' => Account::ROLE_TECHNICIAN, 'status' => 'ACTIVE',
        ])->assertOk()->assertJsonPath('data.specialty', 'Unmapped legacy value')->assertJsonPath('data.level', 'SENIOR')
            ->assertJsonPath('data.experience_years', 7)->assertJsonCount(2, 'data.specialties');
        $this->getJson(self::API.'/staff?specialty_id='.$engine.'&level=SENIOR&search=Updated')
            ->assertOk()->assertJsonPath('data.0.id', $employee->id)->assertJsonCount(1, 'data');
        $this->getJson(self::API.'/staff?specialty_id='.$engine.'&level=JUNIOR')->assertOk()->assertJsonCount(0, 'data');

        $this->patchJson(self::API.'/specialties/'.$engine, ['name' => 'Động cơ diesel', 'is_active' => false])->assertOk();
        $this->updateResource($uri, $payload)->assertOk()->assertJsonFragment(['id' => $engine, 'is_active' => false]);
        $other = $this->technician();
        $this->updateResource(self::API.'/staff/'.$other->employee_id.'/technician-profile', $payload)->assertUnprocessable();
        $this->assertDatabaseHas('specialty_technician_profile', ['technician_profile_id' => $profile->id, 'specialty_id' => $engine]);
        $this->assertDatabaseMissing('specialty_technician_profile', ['technician_profile_id' => $other->id]);
        $this->updateResource($uri, [...$payload, 'experience_years' => 0])->assertOk()->assertJsonPath('data.experience_years', 0);
        $this->updateResource($uri, [...$payload, 'experience_years' => null])->assertOk()->assertJsonPath('data.experience_years', null);
        $this->updateResource($uri, [...$payload, 'experience_years' => -1])->assertUnprocessable()->assertJsonValidationErrors('experience_years');
        $this->updateResource($uri, [...$payload, 'experience_years' => 81,
            'specialties' => [...$payload['specialties'], ['id' => $engine, 'level' => null]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['experience_years', 'specialties.0.id']);
    }

    public function test_service_requirements_distinguish_unconfigured_and_none_and_preserve_inactive_links(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $service = Service::factory()->create();
        $uri = self::API.'/services/'.$service->id.'/specialty-requirements';
        $id = $this->newSpecialty('Điều hòa');
        $this->getJson($uri)->assertOk()->assertJsonPath('data.configured', false)->assertJsonCount(0, 'data.requirements');
        $this->updateResource($uri, ['configured' => true, 'requirements' => []])
            ->assertOk()->assertJsonPath('data.configured', true)->assertJsonCount(0, 'data.requirements');
        $second = $this->newSpecialty('Hiệu chỉnh cảm biến');
        $payload = ['configured' => true, 'requirements' => [
            ['id' => $id, 'minimum_level' => 'SENIOR'], ['id' => $second, 'minimum_level' => 'EXPERT'],
        ]];
        $this->updateResource($uri, $payload)->assertOk()->assertJsonCount(2, 'data.requirements')
            ->assertJsonFragment(['id' => $id, 'minimum_level' => 'SENIOR'])
            ->assertJsonFragment(['id' => $second, 'minimum_level' => 'EXPERT']);
        $this->patchJson(self::API.'/specialties/'.$id, ['name' => 'Điều hòa', 'is_active' => false])->assertOk();
        $this->getJson($uri)->assertOk()->assertJsonFragment(['id' => $id, 'is_active' => false]);
        $this->updateResource($uri, $payload)->assertOk();
        $this->updateResource($uri, [...$payload, 'configured' => false])->assertUnprocessable()->assertJsonValidationErrors('requirements');
        $this->updateResource($uri, ['configured' => true, 'requirements' => [['id' => 99999, 'minimum_level' => 'JUNIOR']]])
            ->assertUnprocessable()->assertJsonValidationErrors('requirements');
        $this->assertDatabaseHas('service_specialty', ['service_id' => $service->id, 'specialty_id' => $id, 'minimum_level' => 'SENIOR']);
        $this->assertDatabaseHas('service_specialty', ['service_id' => $service->id, 'specialty_id' => $second, 'minimum_level' => 'EXPERT']);
    }

    public function test_schedule_integrates_garage_hours_closures_holidays_and_existing_overrides(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $id = $this->technician()->employee_id;
        $uri = self::API.'/staff/'.$id.'/schedule';
        $monday = WorkingHour::query()->create(['day_of_week' => 1, 'open_time' => '08:00', 'close_time' => '17:00', 'is_active' => true]);
        WorkingHour::query()->create(['day_of_week' => 2, 'open_time' => '08:00', 'close_time' => '17:00', 'is_active' => true]);
        Holiday::query()->create(['holiday_date' => '2026-12-08', 'reason' => 'Garage holiday']);

        $this->getJson($uri.'?from=2026-12-07&to=2026-12-09')->assertOk()
            ->assertJsonPath('data.0.effective_start', '08:00')->assertJsonPath('data.0.mode', 'DEFAULT')
            ->assertJsonPath('data.1.garage_holiday', true)->assertJsonPath('data.1.effective_start', null)
            ->assertJsonPath('data.2.garage_start', null);
        $days = $this->getJson($uri.'?from=2026-12-07&to=2026-12-08')->assertOk()->json('data');
        $shift = ['date' => '2026-12-07', 'mode' => 'SHIFT', 'shift_start' => '09:00', 'shift_end' => '16:00'];
        $revision = $days[0]['revision'];
        $this->updateResource($uri, [...$shift, 'revision' => $revision, 'shift_end' => '09:00'])->assertUnprocessable();
        $this->updateResource($uri, [...$shift, 'revision' => $revision, 'shift_end' => '08:59'])->assertUnprocessable();
        $this->updateResource($uri, [...$shift, 'revision' => $revision, 'shift_start' => '07:00'])->assertUnprocessable();
        $this->updateResource($uri, [...$shift, 'date' => '2026-12-08', 'revision' => $days[1]['revision']])->assertUnprocessable();
        $savedRevision = $this->updateResource($uri, [...$shift, 'revision' => $revision])
            ->assertOk()->assertJsonPath('data.effective_start', '09:00')->json('data.revision');
        $this->updateResource($uri, [...$shift, 'revision' => $revision, 'shift_end' => '15:00'])->assertConflict();
        $monday->update(['open_time' => '10:00']);
        $this->getJson($uri.'?from=2026-12-07&to=2026-12-07')->assertOk()
            ->assertJsonPath('data.0.shift_start', '09:00')->assertJsonPath('data.0.effective_start', '10:00');
        $monday->update(['open_time' => '16:00']);
        $this->getJson($uri.'?from=2026-12-07&to=2026-12-07')->assertOk()
            ->assertJsonPath('data.0.mode', 'SHIFT')->assertJsonPath('data.0.effective_start', null)
            ->assertJsonPath('data.0.effective_end', null);
        $offRevision = $this->updateResource($uri, ['date' => '2026-12-07', 'mode' => 'OFF', 'note' => 'Nghỉ phép', 'revision' => $savedRevision])
            ->assertOk()->assertJsonPath('data.effective_start', null)->assertJsonPath('data.mode', 'OFF')->json('data.revision');
        $this->updateResource($uri, ['date' => '2026-12-07', 'mode' => 'DEFAULT', 'revision' => $offRevision])
            ->assertOk()->assertJsonPath('data.effective_start', '16:00')->assertJsonPath('data.mode', 'DEFAULT');
        $this->getJson($uri.'?from=2026-12-28&to=2027-01-03')->assertOk()
            ->assertJsonCount(7, 'data')->assertJsonPath('data.4.date', '2027-01-01');
        $this->assertDatabaseCount('technician_schedules', 1);
        $this->getJson($uri.'?from=2026-12-01&to=2027-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_default_catalog_and_vietnamese_unicode_names(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $this->getJson(self::API.'/specialties')->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonFragment(['name' => 'Động cơ', 'is_active' => true]);
        $this->postJson(self::API.'/specialties', [
            'name' => "  ĐO\u{0323}\u{0302}NG   CO\u{031B}  ", 'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->newSpecialty('Dong co');
        $this->assertDatabaseHas('specialties', ['name' => 'Dong co']);
    }

    public function test_routes_require_active_admin_and_profile_requires_technician_role(): void
    {
        $id = $this->technician()->employee_id;
        $service = Service::factory()->create();
        $paths = ['specialties', "staff/{$id}/technician-profile", "staff/{$id}/schedule?from=2026-12-07&to=2026-12-07", "services/{$service->id}/specialty-requirements"];
        $this->getJson(self::API.'/specialties')->assertUnauthorized();
        $this->getJson(self::API.'/staff/99999/technician-profile')->assertUnauthorized();
        foreach ([Account::factory()->advisor(), Account::factory()->technician(), Account::factory()->customer(), Account::factory()->admin()->state(['status' => Account::STATUS_LOCKED])] as $factory) {
            $this->actingAs($factory->create());
            foreach ($paths as $path) {
                $this->getJson(self::API.'/'.$path)->assertForbidden();
            }
            $this->getJson(self::API.'/staff/99999/technician-profile')->assertForbidden();
            $this->patchJson(self::API.'/specialties/99999', [])->assertForbidden();
            $this->postJson(self::API.'/specialties', ['name' => 'Forbidden', 'is_active' => true])->assertForbidden();
            $this->putJson(self::API."/staff/{$id}/technician-profile", [])->assertForbidden();
            $this->putJson(self::API."/staff/{$id}/schedule", [])->assertForbidden();
            $this->putJson(self::API."/services/{$service->id}/specialty-requirements", [])->assertForbidden();
        }
        $this->actingAs(Account::factory()->admin()->create());
        $advisor = Employee::factory()->create(['account_id' => Account::factory()->advisor()->create()->id]);
        $this->getJson(self::API.'/staff/'.$advisor->id.'/technician-profile')->assertNotFound();
    }

    public function test_migration_rolls_back_only_its_own_schema_and_preserves_existing_data(): void
    {
        $profile = $this->technician();
        $service = Service::factory()->create();
        $profile->schedules()->create(['work_date' => '2026-12-07', 'is_off' => true]);
        $migration = require database_path('migrations/2026_12_05_000001_add_technician_specialty_management.php');

        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('specialties'));
            $this->assertFalse(Schema::hasTable('service_specialty'));
            $this->assertFalse(Schema::hasTable('specialty_technician_profile'));
            $this->assertFalse(Schema::hasColumn('technician_profiles', 'experience_years'));
            $this->assertFalse(Schema::hasColumn('services', 'specialty_requirements_configured'));
            $this->assertDatabaseHas('technician_profiles', ['id' => $profile->id, 'specialty' => 'Unmapped legacy value']);
            $this->assertDatabaseHas('services', ['id' => $service->id]);
            $this->assertDatabaseHas('technician_schedules', ['technician_id' => $profile->id, 'work_date' => '2026-12-07']);
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('specialty_technician_profile'));
        $this->assertDatabaseCount('specialties', 6);
        $this->assertDatabaseHas('technician_profiles', ['id' => $profile->id, 'experience_years' => null]);
    }

    public function test_profile_and_requirements_reject_stale_updates_and_allow_availability_edits(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $profile = $this->technician();
        $staffUri = self::API.'/staff/'.$profile->employee_id.'/technician-profile';
        $staffRevision = $this->getJson($staffUri)->assertOk()->json('data.revision');
        $staff = [
            'revision' => $staffRevision, 'is_available' => false, 'level' => 'JUNIOR',
            'experience_years' => 0, 'specialties' => [],
        ];
        $this->putJson($staffUri, $staff)->assertOk()->assertJsonPath('data.is_available', false)
            ->assertJsonPath('data.account_status', 'ACTIVE');
        $this->putJson($staffUri, [...$staff, 'is_available' => true])->assertConflict();
        $this->assertFalse($profile->fresh()->is_available);
        $this->putJson($staffUri, array_diff_key($staff, ['revision' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('revision');

        $employee = $profile->employee;
        $this->patchJson(self::API.'/staff/'.$employee->id, [
            'name' => 'QA profile', 'phone' => '0912345678', 'email' => $employee->account->email,
            'role' => Account::ROLE_TECHNICIAN, 'status' => 'ACTIVE',
        ])->assertOk();
        $this->assertFalse($profile->fresh()->is_available);

        $serviceUri = self::API.'/services/'.Service::factory()->create()->id.'/specialty-requirements';
        $serviceRevision = $this->getJson($serviceUri)->assertOk()->json('data.revision');
        $this->putJson($serviceUri, ['revision' => $serviceRevision, 'configured' => true, 'requirements' => []])->assertOk();
        $this->putJson($serviceUri, ['revision' => $serviceRevision, 'configured' => false, 'requirements' => []])->assertConflict();
        $this->getJson($serviceUri)->assertOk()->assertJsonPath('data.configured', true);
    }

    private function updateResource(string $uri, array $payload): TestResponse
    {
        if (! array_key_exists('revision', $payload)) {
            $payload['revision'] = $this->getJson($uri)->assertOk()->json('data.revision');
        }

        return $this->putJson($uri, $payload);
    }

    private function technician(): TechnicianProfile
    {
        $employee = Employee::factory()->create(['account_id' => Account::factory()->technician()->create()->id]);

        return TechnicianProfile::factory()->create(['employee_id' => $employee->id, 'specialty' => 'Unmapped legacy value']);
    }

    private function newSpecialty(string $name): int
    {
        return $this->postJson(self::API.'/specialties', ['name' => $name, 'is_active' => true])->assertCreated()->json('data.id');
    }
}

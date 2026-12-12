<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Part;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\Specialty;
use App\Models\TechnicianProfile;
use App\Models\Vehicle;
use App\Models\WorkingHour;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment;
use App\Models\WorkItemAssignmentEvent;
use App\Services\RepairOrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WorkItemStaffingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(1, 0));
        WorkingHour::query()->create(['day_of_week' => 1, 'open_time' => '08:00', 'close_time' => '17:00', 'is_active' => true]);
    }

    public function test_matching_separates_exclusions_and_uses_effective_skill_and_null_experience(): void
    {
        $this->actingAs(Account::factory()->advisor()->create());
        $service = $this->service();
        $skill = Specialty::query()->firstOrFail();
        $service->specialtyRequirements()->attach($skill, ['minimum_level' => 'SENIOR']);
        $item = $this->item($service);
        $qualified = $this->technician(['level' => 'JUNIOR']);
        $qualified->specialties()->attach($skill, ['level' => 'EXPERT']);
        $fallback = $this->technician(['level' => 'SENIOR', 'experience_years' => 3]);
        $fallback->specialties()->attach($skill);
        $weak = $this->technician(['level' => 'EXPERT']);
        $weak->specialties()->attach($skill, ['level' => 'JUNIOR']);
        $missing = $this->technician();
        $off = $this->technician();
        $off->specialties()->attach($skill, ['level' => 'EXPERT']);
        $off->schedules()->create(['work_date' => '2026-12-07', 'is_off' => true]);
        $unavailable = $this->technician(['is_available' => false]);
        $inactiveAccount = $this->technician();
        $inactiveAccount->employee->account->update(['status' => Account::STATUS_LOCKED]);
        $inactiveEmployee = $this->technician();
        $inactiveEmployee->employee->update(['status' => 'INACTIVE']);
        $wrongRole = $this->technician();
        $wrongRole->employee->account->update(['role' => Account::ROLE_ADVISOR]);

        $result = $this->getJson($this->url($item).'/candidates?role=LEAD&planned_start=2026-12-07T09%3A00')
            ->assertOk()->assertJsonPath('planned_end', '2026-12-07T02:30:00+00:00')
            ->assertJsonPath('eligible.0.technician_id', $qualified->id)
            ->assertJsonPath('eligible.0.experience_years', null)->assertJsonPath('eligible.0.components.skill', 45)
            ->assertJsonPath('eligible.0.components.experience', 0)
            ->assertJsonPath('eligible.1.technician_id', $fallback->id)->json();
        $this->assertEqualsCanonicalizing(
            [$weak->id, $missing->id, $off->id, $unavailable->id, $inactiveAccount->id, $inactiveEmployee->id, $wrongRole->id],
            array_column($result['excluded'], 'technician_id'),
        );

        $this->getJson($this->url($item).'/candidates?role=LEAD&planned_start=2026-12-07T17%3A00')->assertOk()->assertJsonCount(0, 'eligible');
        Holiday::query()->create(['holiday_date' => '2026-12-07', 'reason' => 'QA holiday']);
        $this->postJson($this->url($item), $this->payload($qualified))->assertConflict();
    }

    public function test_service_requirement_states_and_explicit_duration(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $item = $this->item($this->service(false), null);
        $tech = $this->technician();
        $body = $this->payload($tech);
        $this->getJson($this->url($item).'/candidates?role=LEAD&planned_start=2026-12-07T09%3A00')->assertUnprocessable();
        $this->postJson($this->url($item), $body)->assertConflict();
        $item->service->forceFill(['specialty_requirements_configured' => true])->save();
        $retired = Specialty::query()->firstOrFail();
        $item->service->specialtyRequirements()->attach($retired, ['minimum_level' => 'JUNIOR']);
        $retired->update(['is_active' => false]);
        $this->postJson($this->url($item), $body)->assertConflict();
        $item->service->specialtyRequirements()->detach();
        $this->postJson($this->url($item), $body)->assertCreated()->assertJsonPath('data.technician_id', $tech->id);
    }

    public function test_conflicts_adjacent_windows_retries_and_assignment_history(): void
    {
        $this->actingAs(Account::factory()->advisor()->create());
        $first = $this->item($this->service());
        $second = $this->item($first->service);
        $lead = $this->technician();
        $assistant = $this->technician();
        $next = $this->technician();
        $headers = ['Idempotency-Key' => 'work-item-phase4-retry'];
        $body = $this->payload($lead);
        $created = $this->postJson($this->url($first), $body, $headers)->assertCreated()->json('data.id');
        $this->postJson($this->url($first), $body, $headers)->assertCreated()->assertJsonPath('data.id', $created);
        $this->assertDatabaseCount('work_item_assignments', 1);
        $this->postJson($this->url($first), $this->payload($next))->assertConflict();
        $this->postJson($this->url($second), $body)->assertConflict();
        $this->postJson($this->url($second), [...$body, 'planned_start' => '2026-12-07T10:00', 'planned_end' => '2026-12-07T11:00'])->assertCreated();
        $this->postJson($this->url($first), [...$body, 'role' => 'ASSISTANT'])->assertConflict();
        $this->postJson($this->url($first), [...$this->payload($assistant), 'role' => 'ASSISTANT'])->assertCreated();
        $this->postJson($this->url($first), [...$this->payload($next), 'replace_id' => $created])->assertUnprocessable();
        $replacement = $this->postJson($this->url($first), [...$this->payload($next), 'replace_id' => $created, 'note' => 'QA change'])
            ->assertCreated()->json('data.id');
        $this->assertSame($next->id, $first->fresh()->technician_id);
        $this->assertDatabaseHas('work_item_assignments', ['id' => $created, 'status' => 'REPLACED']);
        $this->deleteJson($this->url($first).'/'.$replacement, ['reason' => 'QA cancellation'])->assertOk();
        $this->assertNull($first->fresh()->technician_id);
        $this->getJson($this->url($first).'/history')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.event_type', 'CANCELLED')->assertJsonPath('data.0.reason', 'QA cancellation')
            ->assertJsonPath('data.2.event_type', 'REPLACED');
    }

    public function test_permissions_and_actual_work_are_scoped_to_lead_and_participating_helpers(): void
    {
        $advisor = Account::factory()->advisor()->create();
        $this->actingAs($advisor);
        $item = $this->item($this->service());
        $lead = $this->technician();
        $helper = $this->technician();
        $unused = $this->technician();
        $unfinished = $this->technician();
        $outsider = $this->technician();
        $leadAssignment = $this->postJson($this->url($item), $this->payload($lead))->assertCreated()->json('data.id');
        $help = $this->postJson($this->url($item), [...$this->payload($helper), 'role' => 'ASSISTANT'])->assertCreated()->json('data.id');
        $unusedId = $this->postJson($this->url($item), [...$this->payload($unused), 'role' => 'ASSISTANT'])->assertCreated()->json('data.id');
        $unfinishedId = $this->postJson($this->url($item), [...$this->payload($unfinished), 'role' => 'ASSISTANT'])->assertCreated()->json('data.id');

        $this->actingAs(Account::factory()->customer()->create())->getJson($this->url($item))->assertForbidden();
        $this->actingAs($outsider->employee->account)->getJson($this->url($item))->assertForbidden();
        $this->actingAs($helper->employee->account)->getJson($this->url($item))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.assigned_by');
        $this->patchJson('/api/work-items/'.$item->id.'/status', ['status' => 'IN_PROGRESS'])->assertForbidden();
        $this->patchJson($this->url($item).'/'.$unusedId.'/participation', ['action' => 'start'])->assertNotFound();
        $this->getJson($this->url($item).'/history')->assertForbidden();
        $part = Part::query()->create(['sku' => 'QA-STOCK-41', 'name' => 'QA part', 'unit' => 'cái']);
        $partsUri = '/api/repair-orders/'.$item->repair_order_id.'/used-parts';
        $partInput = ['work_item_id' => $item->id, 'part_id' => $part->id, 'quantity' => 1];
        $this->postJson($partsUri, $partInput)->assertForbidden();
        $leadAccount = $lead->employee->account;
        $leadAccount->update(['status' => Account::STATUS_LOCKED]);
        $this->actingAs($leadAccount)->getJson($this->url($item))->assertForbidden();
        $leadAccount->update(['status' => Account::STATUS_ACTIVE]);

        $this->actingAs($lead->employee->account)->patchJson('/api/work-items/'.$item->id.'/status', ['status' => 'IN_PROGRESS'])->assertOk();
        $this->actingAs($helper->employee->account)->patchJson($this->url($item).'/'.$help.'/participation', ['action' => 'start'])->assertOk();
        // The actor now reaches stock validation, which rejects an unapproved part.
        $this->postJson($partsUri, $partInput)->assertUnprocessable();
        $this->patchJson($this->url($item).'/'.$help.'/participation', ['action' => 'finish'])->assertOk();
        $this->postJson($partsUri, $partInput)->assertForbidden();
        $this->actingAs($unfinished->employee->account)->patchJson($this->url($item).'/'.$unfinishedId.'/participation', ['action' => 'start'])->assertOk();
        $this->travel(5)->minutes();
        $this->actingAs($lead->employee->account)->patchJson('/api/work-items/'.$item->id.'/status', ['status' => 'COMPLETED'])->assertOk();
        $released = WorkItemAssignment::query()->findOrFail($unfinishedId);
        $this->assertSame('RELEASED', $released->status);
        $this->assertSame(300, $released->ended_at->timestamp - $released->started_at->timestamp);
        $this->assertDatabaseHas('work_item_assignments', ['id' => $leadAssignment, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('work_item_assignments', ['id' => $help, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('work_item_assignments', ['id' => $unusedId, 'status' => 'RELEASED', 'started_at' => null]);
        $this->assertSame($lead->id, $item->fresh()->technician_id);
        $this->getJson('/api/repair-orders/'.$item->repair_order_id.'/work-items')->assertOk()->assertJsonCount(1);
    }

    public function test_overrun_blocks_next_start_and_closing_order_releases_reservations(): void
    {
        $advisor = Account::factory()->advisor()->create();
        $this->actingAs($advisor);
        $first = $this->item($this->service());
        $second = $this->item($first->service);
        $tech = $this->technician();
        $this->postJson($this->url($first), $this->payload($tech))->assertCreated();
        $this->postJson($this->url($second), [...$this->payload($tech), 'planned_start' => '2026-12-07T10:00', 'planned_end' => '2026-12-07T11:00'])->assertCreated();
        $this->patchJson('/api/work-items/'.$first->id.'/status', ['status' => 'IN_PROGRESS'])->assertOk();
        $overlapsActual = $this->item($first->service);
        $this->postJson($this->url($overlapsActual), [...$this->payload($tech), 'planned_start' => '2026-12-07T08:00', 'planned_end' => '2026-12-07T09:00'])
            ->assertConflict();
        $this->travelTo(now()->setTime(3, 5));
        $this->getJson($this->url($first))->assertOk()->assertJsonPath('data.0.overrun', true)
            ->assertJsonPath('data.0.next_planned_start', '2026-12-07T03:00:00+00:00');
        $this->patchJson('/api/work-items/'.$second->id.'/status', ['status' => 'IN_PROGRESS'])->assertConflict();
        app(RepairOrderService::class)->closeRepairOrder($first->repairOrder, 'OTHER', 'QA close', $advisor);
        $this->assertDatabaseHas('work_item_assignments', ['work_item_id' => $first->id, 'status' => 'CANCELLED']);
        $this->patchJson('/api/work-items/'.$second->id.'/status', ['status' => 'IN_PROGRESS'])->assertOk();
    }

    public function test_replacement_preserves_real_participation_and_requires_new_lead_to_start(): void
    {
        $this->actingAs(Account::factory()->advisor()->create());
        $item = $this->item($this->service());
        $lead = $this->technician();
        $next = $this->technician();
        $helper = $this->technician();
        $uri = $this->url($item);
        $status = '/api/work-items/'.$item->id.'/status';
        $id = $this->postJson($uri, $this->payload($lead))->assertCreated()->json('data.id');
        $helperId = $this->postJson($uri, [...$this->payload($helper), 'role' => 'ASSISTANT'])->assertCreated()->json('data.id');
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertOk();
        $this->patchJson($uri.'/'.$helperId.'/participation', ['action' => 'start'])->assertOk();

        $this->travel(15)->minutes();
        $newId = $this->postJson($uri, [...$this->payload($next), 'replace_id' => $id, 'note' => 'QA substitution'])
            ->assertCreated()->json('data.id');
        $old = WorkItemAssignment::query()->findOrFail($id);
        $this->assertSame('REPLACED', $old->status);
        $this->assertSame(900, $old->ended_at->timestamp - $old->started_at->timestamp);
        $this->assertDatabaseHas('work_item_assignments', ['id' => $helperId, 'status' => 'IN_PROGRESS']);
        $this->patchJson($status, ['status' => 'COMPLETED'])->assertConflict();

        $next->update(['is_available' => false]);
        $this->patchJson($uri.'/'.$newId.'/participation', ['action' => 'start'])->assertConflict();
        $this->assertDatabaseHas('work_item_assignments', ['id' => $newId, 'started_at' => null]);
        $this->deleteJson($uri.'/'.$newId, ['reason' => 'QA withdrawal'])->assertOk();
        $this->assertDatabaseHas('work_item_assignments', ['id' => $newId, 'started_at' => null, 'ended_at' => null]);
        $this->patchJson($status, ['status' => 'COMPLETED'])->assertConflict();
        $this->patchJson($uri.'/'.$helperId.'/participation', ['action' => 'finish'])->assertOk();
    }

    public function test_start_rechecks_calendar_requirements_and_scope_without_revoking_running_work(): void
    {
        $advisor = Account::factory()->advisor()->create();
        $this->actingAs($advisor);
        $service = $this->service();
        $item = $this->item($service);
        $lead = $this->technician();
        $uri = $this->url($item);
        $status = '/api/work-items/'.$item->id.'/status';
        $id = $this->postJson($uri, $this->payload($lead))->assertCreated()->json('data.id');
        $this->actingAs(Account::factory()->advisor()->create())->getJson($uri)->assertForbidden();
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertForbidden();

        $this->actingAs($lead->employee->account)->getJson('/api/repair-orders/'.$item->repair_order_id)->assertForbidden();
        $this->getJson('/api/repair-orders/'.$item->repair_order_id.'/work-items')->assertOk()->assertJsonCount(1);
        $this->actingAs($advisor);
        $lead->employee->update(['status' => 'INACTIVE']);
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertConflict();
        $lead->employee->update(['status' => 'ACTIVE']);
        $schedule = $lead->schedules()->create(['work_date' => '2026-12-07', 'is_off' => true]);
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertConflict();
        $schedule->update(['is_off' => false, 'shift_start' => '09:00', 'shift_end' => '17:00']);
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertConflict();
        $this->travel(70)->minutes();
        $skill = Specialty::query()->firstOrFail();
        $service->specialtyRequirements()->attach($skill, ['minimum_level' => 'SENIOR']);
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertConflict();
        $lead->specialties()->attach($skill, ['level' => 'EXPERT']);
        $this->patchJson($status, ['status' => 'IN_PROGRESS'])->assertOk();
        $lead->update(['is_available' => false]);
        $this->patchJson($uri.'/'.$id.'/participation', ['action' => 'start'])->assertOk();
        $this->patchJson($status, ['status' => 'COMPLETED'])->assertOk();
        $this->getJson($uri.'/history')->assertOk()->assertJsonPath('data.2.new_values.service_id', $service->id);
    }

    public function test_history_paginates_reschedules_and_keeps_original_names(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $item = $this->item($this->service());
        $lead = $this->technician();
        $lead->employee->update(['full_name' => 'QA original name']);
        $uri = $this->url($item);
        $body = $this->payload($lead);
        $first = $this->postJson($uri, $body)->assertCreated()->json('data.id');
        $id = $first;
        for ($i = 0; $i < 8; $i++) {
            $id = $this->postJson($uri, [...$body, 'replace_id' => $id, 'note' => 'QA reschedule'])
                ->assertCreated()->json('data.id');
        }
        $this->patchJson('/api/work-items/'.$item->id.'/status', ['status' => 'IN_PROGRESS', 'lead_assignment_id' => $first])
            ->assertConflict();
        $this->assertDatabaseHas('work_item_assignments', ['id' => $id, 'started_at' => null, 'ended_at' => null]);
        $lead->employee->update(['full_name' => 'QA renamed']);
        $this->getJson($uri.'/history')->assertOk()->assertJsonPath('last_page', 2)->assertJsonCount(15, 'data');
        $this->getJson($uri.'/history?page=2')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.technician_name', 'QA original name')->assertJsonPath('data.0.new_values.ended_at', null);
    }

    public function test_failed_event_rolls_back_assignment_and_idempotency_log(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $item = $this->item($this->service());
        $profile = $this->technician();
        WorkItemAssignmentEvent::creating(static function (): void {
            throw new \RuntimeException('QA rollback event');
        });

        $this->postJson($this->url($item), $this->payload($profile), ['Idempotency-Key' => 'qa-failed-event'])->assertServerError();
        $this->assertDatabaseCount('work_item_assignments', 0);
        $this->assertDatabaseCount('work_item_assignment_events', 0);
        $this->assertDatabaseMissing('idempotency_keys', ['idempotency_key' => 'qa-failed-event']);
        $this->assertNull($item->fresh()->technician_id);
    }

    public function test_atomic_idempotency_replays_only_same_payload(): void
    {
        $this->actingAs(Account::factory()->advisor()->create());
        $item = $this->item($this->service());
        $tech = $this->technician();
        $uri = $this->url($item);
        $headers = ['Idempotency-Key' => 'assignment-review-atomic'];
        $body = $this->payload($tech);
        $assigned = $this->postJson($uri, $body, $headers)->assertCreated()->json('data.id');
        $this->postJson($uri, [...$body, 'note' => 'Changed payload'], $headers)->assertConflict();
        $this->postJson($uri, $body, $headers)->assertCreated()->assertJsonPath('data.id', $assigned);
        $this->assertDatabaseCount('work_item_assignments', 1);
        $this->assertDatabaseCount('work_item_assignment_events', 1);
    }

    public function test_database_guards_and_rollback_keep_legacy_projection(): void
    {
        $legacy = $this->technician();
        $item = $this->item($this->service());
        $item->update(['technician_id' => $legacy->id]);
        $this->actingAs(Account::factory()->admin()->create())->getJson($this->url($item))->assertOk()
            ->assertJsonPath('legacy_technician', $legacy->employee->full_name)->assertJsonCount(0, 'data');

        $write = [
            'technician_id' => $legacy->id, 'role' => WorkItemAssignment::LEAD, 'status' => WorkItemAssignment::ASSIGNED,
            'planned_start' => now(), 'planned_end' => now()->addHour(), 'assigned_at' => now(),
        ];
        $first = $item->staffAssignments()->create($write);
        $other = $this->technician();
        foreach ([['technician_id' => $other->id], ['role' => WorkItemAssignment::ASSISTANT]] as $change) {
            try {
                $item->staffAssignments()->create([...$write, ...$change]);
                $this->fail('The active uniqueness constraint must reject the row.');
            } catch (UniqueConstraintViolationException) {
                $this->assertDatabaseCount('work_item_assignments', 1);
            }
        }
        $first->update(['status' => WorkItemAssignment::CANCELLED]);
        $item->staffAssignments()->create($write);

        $migration = require database_path('migrations/2026_12_06_000001_create_work_item_assignment_tables.php');
        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('work_item_assignments'));
            $this->assertFalse(Schema::hasTable('work_item_assignment_events'));
            $this->assertDatabaseHas('work_items', ['id' => $item->id, 'technician_id' => $legacy->id]);
            $this->assertTrue(Schema::hasTable('assignments'));
        } finally {
            $migration->up();
        }
    }

    private function technician(array $values = []): TechnicianProfile
    {
        $account = Account::factory()->technician()->create();
        $employee = Employee::factory()->create(['account_id' => $account->id, 'status' => 'ACTIVE']);

        return TechnicianProfile::factory()->create(['employee_id' => $employee->id, 'is_available' => true, ...$values]);
    }

    private function service(bool $configured = true): Service
    {
        $service = Service::factory()->create();
        $service->forceFill(['specialty_requirements_configured' => $configured])->save();

        return $service;
    }

    private function item(Service $service, ?int $minutes = 30): WorkItem
    {
        $customer = Customer::factory()->create();
        $account = auth()->user();
        $advisor = $account?->role === Account::ROLE_ADVISOR
            ? ($account->employee ?? Employee::factory()->create(['account_id' => $account->id]))
            : Employee::factory()->create();
        if ($account?->role === Account::ROLE_ADVISOR) {
            $account->setRelation('employee', $advisor);
        }
        $order = RepairOrder::query()->create([
            'repair_order_code' => fake()->unique()->regexify('QA-[A-Z0-9]{10}'),
            'customer_id' => $customer->id, 'vehicle_id' => Vehicle::factory()->create(['customer_id' => $customer->id])->id,
            'advisor_id' => $advisor->id, 'status' => RepairOrder::IN_PROGRESS,
        ]);

        return $order->workItems()->create(['service_id' => $service->id, 'description' => 'QA item', 'standard_minutes' => $minutes]);
    }

    private function payload(TechnicianProfile $profile): array
    {
        return ['role' => 'LEAD', 'technician_id' => $profile->id, 'planned_start' => '2026-12-07T09:00', 'planned_end' => '2026-12-07T10:00'];
    }

    private function url(WorkItem $item): string
    {
        return '/api/work-items/'.$item->id.'/staff-assignments';
    }
}

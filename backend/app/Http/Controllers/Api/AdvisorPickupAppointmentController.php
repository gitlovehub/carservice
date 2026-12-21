<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\VehicleReadyForPickupMail;
use App\Models\GarageSetting;
use App\Models\RepairOrder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AdvisorPickupAppointmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = RepairOrder::query()
            ->readyForPickup()
            ->with(['customer.account:id,email,email_verified_at', 'vehicle.model.brand', 'vehicle.trim'])
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('repair_order_code', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($customer) => $customer
                            ->where('full_name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%"))
                        ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('license_plate', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20)
            ->through(function (RepairOrder $order): RepairOrder {
                $order->setAttribute('customer_confirmation_email', $order->customer?->confirmationEmail());

                return $order;
            });

        return response()->json($orders);
    }

    public function updateSchedule(Request $request, RepairOrder $repairOrder): JsonResponse
    {
        $this->authorize('update', $repairOrder);
        $schedule = $request->validate([
            'pickup_scheduled_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'pickup_scheduled_time' => ['required', 'date_format:H:i'],
        ]);
        $this->ensureReadyForPickup($repairOrder);

        $this->ensurePickupTimeIsFuture($schedule['pickup_scheduled_date'], $schedule['pickup_scheduled_time']);

        $changed = $repairOrder->pickup_scheduled_date?->format('Y-m-d') !== $schedule['pickup_scheduled_date']
            || substr((string) $repairOrder->pickup_scheduled_time, 0, 5) !== $schedule['pickup_scheduled_time'];
        $repairOrder->fill($schedule);
        if ($changed) {
            $repairOrder->pickup_email_sent_at = null;
        }
        $repairOrder->save();

        return response()->json([
            'pickup_scheduled_date' => $repairOrder->pickup_scheduled_date?->format('Y-m-d'),
            'pickup_scheduled_time' => substr((string) $repairOrder->pickup_scheduled_time, 0, 5),
            'pickup_email_sent_at' => $repairOrder->pickup_email_sent_at,
        ]);
    }

    public function deleteSchedule(RepairOrder $repairOrder): JsonResponse
    {
        $this->authorize('update', $repairOrder);
        $this->ensureReadyForPickup($repairOrder);

        $repairOrder->fill([
            'pickup_scheduled_date' => null,
            'pickup_scheduled_time' => null,
            'pickup_email_sent_at' => null,
        ])->save();

        return response()->json(['message' => 'Đã xóa lịch hẹn nhận xe.']);
    }

    public function sendReadyEmail(RepairOrder $repairOrder): JsonResponse
    {
        $this->authorize('update', $repairOrder);
        $this->ensureReadyForPickup($repairOrder);
        $repairOrder->loadMissing('customer.account:id,email,email_verified_at', 'vehicle.model.brand', 'vehicle.trim');

        if (! $repairOrder->pickup_scheduled_date || ! $repairOrder->pickup_scheduled_time) {
            throw ValidationException::withMessages([
                'pickup_schedule' => 'Vui lòng thêm lịch hẹn nhận xe trước khi gửi email.',
            ]);
        }
        $this->ensurePickupTimeIsFuture(
            $repairOrder->pickup_scheduled_date->format('Y-m-d'),
            substr((string) $repairOrder->pickup_scheduled_time, 0, 5),
        );

        $email = $repairOrder->customer?->confirmationEmail();
        if (! $email) {
            throw ValidationException::withMessages([
                'customer_email' => 'Khách hàng chưa có email đã xác minh để nhận thông báo.',
            ]);
        }

        $garage = GarageSetting::current();
        $address = implode(', ', array_filter([
            $garage?->address_line,
            $garage?->ward,
            $garage?->district,
            $garage?->province,
        ]));
        if ($address === '') {
            throw ValidationException::withMessages([
                'garage_address' => 'Vui lòng cập nhật địa chỉ gara trước khi gửi email.',
            ]);
        }

        Mail::to($email)->send(new VehicleReadyForPickupMail($repairOrder, $address));
        $repairOrder->pickup_email_sent_at = now();
        $repairOrder->save();

        return response()->json([
            'message' => 'Đã gửi email thông báo xe sẵn sàng nhận.',
            'pickup_email_sent_at' => $repairOrder->pickup_email_sent_at,
        ]);
    }

    private function ensureReadyForPickup(RepairOrder $repairOrder): void
    {
        if (! RepairOrder::query()->readyForPickup()->whereKey($repairOrder->id)->exists()) {
            throw ValidationException::withMessages([
                'repair_order' => 'Phiếu chưa đủ điều kiện để hẹn hoặc thông báo nhận xe.',
            ]);
        }
    }

    private function ensurePickupTimeIsFuture(string $date, string $time): void
    {
        $scheduledAt = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$time, config('app.timezone'));
        if ($scheduledAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'pickup_scheduled_time' => 'Thời gian hẹn nhận xe phải ở tương lai.',
            ]);
        }
    }
}

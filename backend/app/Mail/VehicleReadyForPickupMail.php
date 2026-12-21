<?php

namespace App\Mail;

use App\Models\RepairOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class VehicleReadyForPickupMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public RepairOrder $repairOrder,
        public string $garageAddress,
    ) {
        $this->repairOrder->loadMissing('customer', 'vehicle.model.brand', 'vehicle.trim');
    }

    public function build(): self
    {
        return $this->subject('Xe của bạn đã sửa xong - CarService')
            ->view('emails.vehicle-ready-for-pickup')
            ->with([
                'customerName' => $this->repairOrder->customer?->full_name ?? 'Quý khách',
                'repairOrderCode' => $this->repairOrder->repair_order_code,
                'vehicleName' => implode(' ', array_filter([
                    $this->repairOrder->vehicle?->model?->brand?->name,
                    $this->repairOrder->vehicle?->model?->name,
                    $this->repairOrder->vehicle?->trim?->name ?: $this->repairOrder->vehicle?->variant,
                ])) ?: 'Xe của bạn',
                'pickupDate' => $this->repairOrder->pickup_scheduled_date?->format('d/m/Y'),
                'pickupTime' => substr((string) $this->repairOrder->pickup_scheduled_time, 0, 5),
                'garageAddress' => $this->garageAddress,
            ]);
    }
}

<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class DeliveryOrderResource extends JsonResource
{
    /**
     * Cliente del pedido. `previous_balance` solo viaja cuando el reparto lo calculó
     * (GET /deliveries/{id}, ver Delivery::previousBalancesByCustomer).
     *
     * @param \App\Models\Customer $customer
     * @return array
     */
    protected function customerPayload($customer): array
    {
        $payload = [
            'id' => $customer->id,
            'name' => $customer->name,
            'address' => $customer->address,
            'cellphone' => $customer->cellphone,
            'current_balance' => (float) ($customer->current_balance ?? 0),
            'neighborhood' => optional($customer->neighborhood)->name,
            'zone' => optional(optional($customer->neighborhood)->zone)->name,
        ];
        if (array_key_exists('previous_balance', $customer->getAttributes())) {
            $payload['previous_balance'] = (float) $customer->getAttribute('previous_balance');
        }

        return $payload;
    }

    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'delivery_id' => $this->delivery_id,
            'order_id' => $this->order_id,
            'order' => $this->when($this->relationLoaded('order'), function () {
                return $this->order ? [
                    'id' => $this->order->id,
                    'date' => $this->order->date,
                    'total' => $this->order->total,
                    'customer' => $this->order->relationLoaded('customer') && $this->order->customer ? $this->customerPayload($this->order->customer) : null,
                ] : null;
            }),
            'sequence' => $this->sequence,
            'delivery_status' => $this->delivery_status,
            'collected_amount' => (float) ($this->collected_amount ?? 0),
            'payment_method' => $this->payment_method,
            'payment_reference' => $this->payment_reference,
            'observations' => $this->observations,
            'payments' => $this->when($this->relationLoaded('payments'), function () {
                return $this->payments->map(function ($payment) {
                    return [
                        'id' => $payment->id,
                        'payment_method' => $payment->payment_method,
                        'amount' => (float) $payment->amount,
                        'payment_reference' => $payment->payment_reference,
                    ];
                })->values();
            }),
            'delivered_at' => $this->delivered_at ? $this->delivered_at->toDateTimeString() : null,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at ? $this->created_at->toDateTimeString() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toDateTimeString() : null,
        ];
    }
}

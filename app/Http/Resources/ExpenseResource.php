<?php

namespace App\Http\Resources;

use App\Models\Enums\ExpenseCategory;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Expense */
class ExpenseResource extends JsonResource
{
    public function toArray($request)
    {
        $delivery = $this->relationLoaded('delivery') ? $this->delivery : null;
        $user = $this->relationLoaded('user') ? $this->user : null;

        return [
            'id' => $this->id,
            'date' => $this->date ? $this->date->format('Y-m-d') : null,
            'amount' => (float) $this->amount,
            'category' => $this->category,
            'category_label' => ExpenseCategory::label((string) $this->category),
            'payment_method' => $this->payment_method,
            'notes' => $this->notes,
            'delivery_id' => $this->delivery_id !== null ? (int) $this->delivery_id : null,
            'delivery' => $delivery ? [
                'id' => (int) $delivery->id,
                'date' => $delivery->delivery_date ? $delivery->delivery_date->format('Y-m-d') : null,
            ] : null,
            'user' => $user ? [
                'id' => (int) $user->id,
                'name' => $user->name,
            ] : null,
            'created_at' => $this->created_at ? $this->created_at->toDateTimeString() : null,
        ];
    }
}

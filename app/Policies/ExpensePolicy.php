<?php

namespace App\Policies;

use App\Models\Delivery;
use App\Models\Enums\DeliveryStatus;
use App\Models\Expense;
use App\Models\User;

/**
 * Permisos del módulo de gastos (ver docs/module/gastos/index.md).
 *
 * Gasto de reparto (delivery_id):
 *   - reparto cerrado: solo admin (role_id 1);
 *   - reparto no cerrado: encargado con el reparto en curso, o privilegiados [1, 3, 4]
 *     (mismo criterio que DeliveryPolicy de gastos).
 * Gasto general (sin reparto): crear, editar y borrar, admin y administración [1, 4].
 * Listado: admin, ventas y administración [1, 2, 4] (mismo criterio que el dashboard de finanzas).
 */
class ExpensePolicy
{
    /** Privilegiados para gastos de reparto no cerrado (admin, repartidor, administración). */
    protected static function privilegedRoles(): array
    {
        return [1, 3, 4];
    }

    public function viewAny(User $user)
    {
        return in_array((int) $user->role_id, [1, 2, 4], true);
    }

    /**
     * Crear un gasto en el reparto dado (o general si es null).
     */
    public function create(User $user, ?Delivery $delivery = null)
    {
        return $this->canWrite($user, $delivery);
    }

    public function update(User $user, Expense $expense)
    {
        return $this->canWrite($user, $expense->delivery);
    }

    public function delete(User $user, Expense $expense)
    {
        return $this->canWrite($user, $expense->delivery);
    }

    protected function canWrite(User $user, ?Delivery $delivery): bool
    {
        $roleId = (int) $user->role_id;

        if ($delivery === null) {
            return in_array($roleId, [1, 4], true);
        }

        if ($delivery->status === DeliveryStatus::CLOSED) {
            return $roleId === 1;
        }

        if ($delivery->status === DeliveryStatus::IN_PROGRESS && (int) $delivery->owner_user_id === (int) $user->id) {
            return true;
        }

        return in_array($roleId, self::privilegedRoles(), true);
    }
}

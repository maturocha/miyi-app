<?php

namespace App\Models\Enums;

/**
 * Categorías de gasto (expenses.category). Las keys son fijas: el front las usa
 * como valor; las labels son las que se muestran.
 * Native PHP enums require PHP 8.1+; this project targets PHP 7.4.7.
 */
class ExpenseCategory
{
    const FUEL = 'fuel';
    const TOLLS = 'tolls';
    const TRAVEL = 'travel';
    const VEHICLE_MAINTENANCE = 'vehicle_maintenance';
    const MAINTENANCE = 'maintenance';
    const UTILITIES = 'utilities';
    const SALARIES = 'salaries';
    const RENT = 'rent';
    const TAXES = 'taxes';
    const BANK_FEES = 'bank_fees';
    const SUPPLIES = 'supplies';
    const OTHER = 'other';

    /**
     * Key => label, en el orden en que se muestran.
     *
     * @return array<string,string>
     */
    public static function labels(): array
    {
        return [
            self::FUEL => 'Combustible',
            self::TOLLS => 'Peajes y estacionamiento',
            self::TRAVEL => 'Viáticos',
            self::VEHICLE_MAINTENANCE => 'Mantenimiento de vehículo',
            self::MAINTENANCE => 'Mantenimiento (local y equipos)',
            self::UTILITIES => 'Servicios (luz, internet, teléfono, agua)',
            self::SALARIES => 'Sueldos y jornales',
            self::RENT => 'Alquiler',
            self::TAXES => 'Impuestos y tasas',
            self::BANK_FEES => 'Comisiones bancarias y de cobro',
            self::SUPPLIES => 'Insumos y embalaje',
            self::OTHER => 'Otros',
        ];
    }

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::labels());
    }

    public static function label(string $key): ?string
    {
        return self::labels()[$key] ?? null;
    }
}

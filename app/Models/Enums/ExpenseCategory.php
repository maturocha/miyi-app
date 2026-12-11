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
    const UTILITIES = 'utilities';
    const STAFF = 'staff';
    const ACCOUNTING = 'accounting';
    const SOFTWARE = 'software';
    const TAXES = 'taxes';
    const BANK_FEES = 'bank_fees';
    const INSURANCE = 'insurance';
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
            self::TOLLS => 'Peajes y cochera',
            self::TRAVEL => 'Viáticos',
            self::VEHICLE_MAINTENANCE => 'Mantenimiento de vehículos',
            self::UTILITIES => 'Servicios (luz, internet, teléfono, agua)',
            self::STAFF => 'Personal (sueldos y changas)',
            self::ACCOUNTING => 'Contador y honorarios',
            self::SOFTWARE => 'Sistemas y software',
            self::TAXES => 'Impuestos (monotributo, IIBB, patentes)',
            self::BANK_FEES => 'Comisiones bancarias y Mercado Pago',
            self::INSURANCE => 'Seguros',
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
